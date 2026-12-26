/**
 * Self-contained passwordless-auth client for the sign-in page.
 *
 * Talks to the backend /auth/* routes directly (own fetch; deliberately NO nonce — see postAuth) so
 * the SIGN-IN path has no dependency on modules that other work may be refactoring — the login page
 * keeps working regardless. signOut() is the one exception: it is a real authenticated mutation, so
 * it borrows the API client's nonce (lib/api.ts) rather than keeping a second copy that could go
 * stale on its own — one nonce, one refresh, for the whole app.
 *
 * NO CAPTCHA, by decision (operator, 2026-07-31): "we are bot friendly. just ensure rate limiting is
 * implemented." Abuse is bounded on the server, where it can actually be counted — per-address and
 * per-IP limits on requesting a code, and a hard cap on how many sign-in emails an address can be
 * sent per hour. A client-side humanity test never bounded any of that; it only made the first
 * interaction slower and, on a filtered network, impossible.
 */

import { refreshNonce, restNonce } from "./api";
import {
  normalizeFollowRecommendations,
  normalizeProfileClaimMeta,
  type FollowRecommendation,
  type ProfileClaimMeta,
} from "../pages/profile-claim";

const BASE = "/wp-json/aq/v1";

export type AuthResult = {
  ok?: boolean; error?: string; message?: string;
  redirect?: string; expires_in?: number; cooldown?: number;
  /** HTTP status of the reply; 0 when the request never completed. A 429 from WP.com's EDGE arrives
   *  as an HTML page, so there is no `message` to show and every failure would otherwise look
   *  identical — and get the same "try again", which is false comfort when retrying cannot help. */
  status?: number;
};

/**
 * NO X-WP-NONCE HERE, deliberately — it can only ever turn a success into a failure.
 *
 * All three sign-in routes are declared 'public' (Rest::ROUTES), so the nonce buys nothing. But WP
 * core's rest_cookie_check_errors refuses a request whose nonce is PRESENT AND INVALID before
 * dispatch, for any route, while a request with NO nonce is simply treated as logged-out and runs
 * normally. The nonce is baked into the shell's window.AQ_WP_NONCE and /login/ is served from
 * WP.com's edge cache — so the value is shared between visitors and ages with the cache entry, not
 * with the person. Past a tick (nonce_life is 86400, so 12-24h) every sign-in became 403 "Cookie
 * check failed", shown raw, with resend reusing the same dead nonce; only a hard reload recovered.
 * Any long-lived tab could reach that state, since client-side routing to /login/ never re-reads
 * the shell. Sending none at all is immune to the whole class, refresh or no refresh.
 *
 * Reproduced on prod 2026-07-31: the same POST answers 403 rest_cookie_invalid_nonce with a bogus
 * nonce header and 400 bad_email without it.
 *
 * signOut() below keeps its nonce — /auth/logout is a real authenticated mutation — and repairs a
 * stale one through the API client's shared refresh.
 */
async function postAuth(path: string, body: Record<string, unknown>): Promise<AuthResult> {
  try {
    const r = await fetch(`${BASE}${path}`, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(body),
      // Bounded, like every signOut() call below. A hung request surfaces the catch's "Network
      // error. Please try again." instead of freezing the button on "Sending code…".
      signal: AbortSignal.timeout(15000),
    });
    const j = (await r.json().catch(() => ({}))) as AuthResult;
    if (!r.ok) return { ok: false, status: r.status, error: j.error, message: j.message };
    return { ...j, status: r.status };
  } catch {
    return { ok: false, status: 0, message: "Network error. Please try again." };
  }
}

// ── Passwordless sign-in ────────────────────────────────────────────────────────────────────────
export function requestLoginCode(email: string): Promise<AuthResult> {
  // Nothing runs before this call any more. It used to await a Google reCAPTCHA token first — the
  // one unbounded await in the sign-in path, and on a network where www.google.com is blackholed
  // rather than refused it never settled, so the button sat on "Sending code…" for ever. The
  // operator's call (2026-07-31) settles it: this platform is bot-friendly and ships a Developer
  // API, so proving humanity was the wrong question. Abuse is bounded server-side by rate limits.
  return postAuth("/auth/request-code", { email });
}
export function verifyLoginCode(email: string, code: string, redirect = "/"): Promise<AuthResult> {
  return postAuth("/auth/verify-code", { email, code, redirect });
}
export function googleSignIn(credential: string, redirect = "/"): Promise<AuthResult> {
  return postAuth("/auth/google", { credential, redirect });
}

// ── Sign out (ticket #42 — immediate, no WP confirmation interstitial) ────────────────────────────
/** The visitor's locale-prefixed homepage ("/" for English) — where sign-out lands. */
function homePath(): string {
  if (typeof window === "undefined") return "/";
  const lang = ((window as unknown as { AQ_I18N?: { current?: string } }).AQ_I18N?.current || "en").toLowerCase().split("-")[0];
  return !lang || lang === "en" ? "/" : `/${lang}/`;
}
/** The classic nonce-carrying WP logout URL — the last-resort fallback only. */
function logoutUrl(): string {
  if (typeof window === "undefined") return "/wp-login.php?action=logout";
  return (window as unknown as { AQ_LOGOUT_URL?: string }).AQ_LOGOUT_URL || "/wp-login.php?action=logout";
}

/**
 * Sign this device out NOW and land on the homepage. Primary path is POST /auth/logout
 * (wp_logout() server-side — session token destroyed, cookies cleared), which authenticates
 * with the live session cookie + REST nonce instead of the `log-out` nonce baked into the
 * shell HTML — that baked nonce goes stale (the PWA service worker caches the shell, and
 * nonces only live 12–24h), which is what made wp-login.php?action=logout stop at the
 * "Do you really want to log out?" confirmation page (ticket #42). If the page's REST nonce
 * is itself stale, fetch a fresh one and retry once — through refreshNonce() (core's admin-ajax
 * `rest-nonce`, the same refresh wp-auth-check uses), which lives in lib/api.ts so there is ONE
 * implementation and the whole app adopts the new value. Only when the API is truly unreachable
 * fall back to navigating the classic logout URL — worst case WP asks to confirm, never a dead
 * end. Every request is time-bounded so a hung network can't strand the click.
 */
export async function signOut(): Promise<void> {
  const logout = (nonce: string) =>
    fetch(`${BASE}/auth/logout`, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json", ...(nonce ? { "X-WP-Nonce": nonce } : {}) },
      body: "{}",
      signal: AbortSignal.timeout(8000),
    });
  try {
    let r = await logout(restNonce());
    if (!r.ok) {
      const fresh = await refreshNonce();
      if (!fresh) throw new Error("nonce");
      r = await logout(fresh);
      // With a definitely-fresh nonce, 401/403 means this device holds no live session
      // (signed out in another tab / expired) — already the desired end state: go home.
      if (!r.ok && r.status !== 401 && r.status !== 403) throw new Error(String(r.status));
    }
    window.location.assign(homePath());
  } catch {
    window.location.assign(logoutUrl());
  }
}

// ── First-paint identity helpers (server-injected window globals) ─────────────────────────────────
export function googleClientId(): string {
  if (typeof window === "undefined") return "";
  return (window as unknown as { AQ_GOOGLE_CLIENT_ID?: string }).AQ_GOOGLE_CLIENT_ID || "";
}
export function currentUser(): { name: string; avatar: string; slug?: string; country?: string } | null {
  if (typeof window === "undefined") return null;
  return (window as unknown as { AQ_USER?: { name: string; avatar: string; slug?: string; country?: string } }).AQ_USER ?? null;
}
export function isLoggedIn(): boolean {
  if (typeof window === "undefined") return false;
  const v = (window as unknown as { AQ_LOGGED_IN?: boolean }).AQ_LOGGED_IN;
  return v === undefined ? true : !!v;
}

// ── Unclaimed profile & Instagram claim helpers (#384) ───────────────────────────────────────────
async function fetchWithFreshNonce(
  path: string,
  init: RequestInit = {},
): Promise<Response> {
  const attempt = (n: string) =>
    fetch(`${BASE}${path}`, {
      ...init,
      credentials: "include",
      headers: {
        ...(init.headers as Record<string, string> | undefined),
        ...(n ? { "X-WP-Nonce": n } : {}),
      },
      signal: init.signal ?? AbortSignal.timeout(15000),
    });
  const n = restNonce();
  const r = await attempt(n);
  if (r.status !== 403 || !n) return r;
  const j = (await r.clone().json().catch(() => null)) as { code?: string } | null;
  if (j?.code !== "rest_cookie_invalid_nonce") return r;
  const fresh = await refreshNonce();
  return fresh ? attempt(fresh) : r;
}

/** Read `claim_status`, `ig_handle`, and `ig_url` for a profile slug without modifying shared wp.ts. */
export async function getProfileClaimMeta(slug: string): Promise<ProfileClaimMeta | null> {
  if (!slug.trim()) return null;
  try {
    const r = await fetch(`${BASE}/profile?slug=${encodeURIComponent(slug)}`, {
      credentials: "include",
      signal: AbortSignal.timeout(10000),
    });
    if (!r.ok) return null;
    const j = (await r.json().catch(() => null)) as Record<string, unknown> | null;
    return normalizeProfileClaimMeta(j);
  } catch {
    return null;
  }
}

/** Fetch imported Instagram connections and recommended people to follow after claiming/signing in. */
export async function getInstagramFollowRecommendations(): Promise<FollowRecommendation[]> {
  try {
    const r = await fetchWithFreshNonce("/follow/recommendations?source=instagram", {
      method: "GET",
    });
    if (!r.ok) return [];
    const j = await r.json().catch(() => null);
    return normalizeFollowRecommendations(j);
  } catch {
    return [];
  }
}

export type ClaimDeleteResult = {
  ok: boolean;
  archived?: boolean;
  redirect?: string;
  message?: string;
};

/**
 * Immediate KVKK-compliant deletion for a claimed/signed-in account.
 * Tries `POST /wp-json/aq/v1/account/delete` first, falling back to `DELETE /wp-json/aq/v1/account`
 * if the route is registered under HTTP DELETE.
 */
export async function deleteClaimedAccount(): Promise<ClaimDeleteResult> {
  const parse = async (r: Response): Promise<ClaimDeleteResult> => {
    const j = (await r.json().catch(() => ({}))) as {
      ok?: boolean;
      archived?: boolean;
      redirect?: string;
      message?: string;
      error?: string;
    };
    if (!r.ok || j.ok === false) {
      return {
        ok: false,
        message: j.message || "Could not delete your account right now. Please try again.",
      };
    }
    return {
      ok: true,
      archived: Boolean(j.archived),
      redirect: typeof j.redirect === "string" && j.redirect ? j.redirect : homePath(),
    };
  };

  try {
    let r = await fetchWithFreshNonce("/account/delete", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ confirm: "DELETE" }),
    });
    if (r.status === 404 || r.status === 405) {
      r = await fetchWithFreshNonce("/account", {
        method: "DELETE",
        headers: { "Content-Type": "application/json" },
      });
    }
    return await parse(r);
  } catch {
    return {
      ok: false,
      message: "Network error while deleting your account. Please try again.",
    };
  }
}
