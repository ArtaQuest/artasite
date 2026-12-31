/**
 * Shared WordPress REST nonce state, single-flight refresh, and 403 retry helper (#527).
 *
 * Kept free of browser/offline-fetch imports so Node unit tests (`happy-score.test.ts`,
 * `face-embed.test.ts`, `nonce.test.ts`) can import it directly under `node --test`.
 *
 * Why dynamic + refresh-on-403: WP REST nonces roll every 12-24h (`nonce_life` = 86400s) and
 * edge-cached shells carry aged values. WordPress's `rest_cookie_check_errors` rejects any
 * request carrying an invalid `X-WP-Nonce` BEFORE dispatch (403 `rest_cookie_invalid_nonce`),
 * even on public GETs. Reading dynamically and refreshing once repairs the tab in place and
 * syncs `window.AQ_WP_NONCE` so every module stays on the live nonce.
 */

export type FetchLike = (url: string, init?: RequestInit) => Promise<Response>;

type NonceWindow = { AQ_WP_NONCE?: string };

let nonce =
  (typeof window !== "undefined" && (window as unknown as NonceWindow).AQ_WP_NONCE) || "";

/** The live REST nonce. Reads `window.AQ_WP_NONCE` dynamically when present so runtime updates stay visible. */
export function restNonce(): string {
  if (typeof window !== "undefined") {
    const w = (window as unknown as NonceWindow).AQ_WP_NONCE;
    if (typeof w === "string") return w;
  }
  return nonce;
}

/** The in-flight refresh, shared so a burst of stale calls mints ONE new nonce, not one each. */
let refreshing: Promise<string> | null = null;

/**
 * Fetch a live REST nonce (core's admin-ajax `rest-nonce` - the same refresh wp-auth-check uses),
 * sync both module state and `window.AQ_WP_NONCE`, and adopt it for every later call.
 * Returns "" when the refresh fails or answers something that is not a 10-hex nonce.
 * Time-bounded so a hung network cannot strand callers.
 */
export function refreshNonce(): Promise<string> {
  if (refreshing) return refreshing;
  refreshing = (async () => {
    try {
      const r = await fetch("/wp-admin/admin-ajax.php?action=rest-nonce", {
        credentials: "include",
        signal: AbortSignal.timeout(8000),
      });
      const v = (await r.text()).trim();
      if (!r.ok || !/^[a-f0-9]{10}$/i.test(v)) return "";
      nonce = v;
      if (typeof window !== "undefined") {
        (window as unknown as NonceWindow).AQ_WP_NONCE = v;
      }
      return v;
    } catch {
      return "";
    } finally {
      refreshing = null;
    }
  })();
  return refreshing;
}

/**
 * Execute one REST request carrying the live `X-WP-Nonce` with a SINGLE refresh-and-retry
 * on WordPress core's pre-dispatch 403 `{"code":"rest_cookie_invalid_nonce"}`.
 *
 * Every other 403 (a real permission refusal) is returned untouched with its body still readable.
 */
export async function fetchWithNonceRetry(
  url: string,
  init: RequestInit = {},
  headers: Record<string, string> = {},
  fetchFn: FetchLike = fetch,
): Promise<Response> {
  const current = restNonce();
  const attempt = (n: string) =>
    fetchFn(url, {
      ...init,
      credentials: init.credentials ?? "include",
      headers: n ? { ...headers, "X-WP-Nonce": n } : headers,
    });
  const r = await attempt(current);
  if (r.status !== 403 || !current) return r;
  // clone() - the caller still has to read this body when the refusal turns out not to be the nonce.
  const j = (await r.clone().json().catch(() => null)) as { code?: string } | null;
  if (j?.code !== "rest_cookie_invalid_nonce") return r;
  const fresh = await refreshNonce();
  return fresh ? attempt(fresh) : r;
}
