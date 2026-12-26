/**
 * REST client for Auto-Publish creator status/earnings and admin operations (#357).
 *
 * Mirrors `api.ts`'s `send()` nonce handling (single refresh-and-retry on
 * `rest_cookie_invalid_nonce`) against:
 *   - GET  /wp-json/aq/v1/autopublish/mine
 *   - GET  /wp-json/aq/v1/autopublish/admin
 *   - POST /wp-json/aq/v1/autopublish/admin/toggle
 */
import { aqFetch } from "./offline/fetch";
import { ApiError, refreshNonce, restNonce } from "./api";
import type {
  AutoPublishAdminResponse,
  AutoPublishMineResponse,
  AutoPublishToggleResponse,
} from "./autopublish";

const BASE = "/wp-json/aq/v1";

async function sendWithNonce(
  url: string,
  init: RequestInit = {},
  headers: Record<string, string> = {},
): Promise<Response> {
  const attempt = (n: string) =>
    aqFetch(url, {
      ...init,
      credentials: "include",
      headers: n ? { ...headers, "X-WP-Nonce": n } : headers,
    });
  const current = restNonce();
  const r = await attempt(current);
  if (r.status !== 403 || !current) return r;
  const probe = (await r.clone().json().catch(() => null)) as { code?: string } | null;
  if (probe?.code !== "rest_cookie_invalid_nonce") return r;
  const fresh = await refreshNonce();
  return fresh ? attempt(fresh) : r;
}

async function getJson<T>(path: string, params?: Record<string, string | number>): Promise<T> {
  const qs = params
    ? "?" + new URLSearchParams(Object.entries(params).map(([k, v]) => [k, String(v)])).toString()
    : "";
  const r = await sendWithNonce(`${BASE}${path}${qs}`);
  const j = (await r.json().catch(() => ({}))) as { message?: string };
  if (!r.ok) throw new ApiError(path, r.status, j.message || "Request failed.");
  return j as T;
}

async function postJson<T>(path: string, body: Record<string, unknown>): Promise<T> {
  const r = await sendWithNonce(
    `${BASE}${path}`,
    { method: "POST", body: JSON.stringify(body) },
    { "Content-Type": "application/json" },
  );
  const j = (await r.json().catch(() => ({}))) as { message?: string };
  if (!r.ok) throw new ApiError(path, r.status, j.message || "Request failed.");
  return j as T;
}

export const AutoPublishApi = {
  mine(opts?: { kind?: string; item_id?: number; limit?: number }): Promise<AutoPublishMineResponse> {
    const p: Record<string, string | number> = {};
    if (opts?.kind) p.kind = opts.kind;
    if (opts?.item_id) p.item_id = opts.item_id;
    if (opts?.limit) p.limit = opts.limit;
    return getJson<AutoPublishMineResponse>("/autopublish/mine", Object.keys(p).length ? p : undefined);
  },
  admin(): Promise<AutoPublishAdminResponse> {
    return getJson<AutoPublishAdminResponse>("/autopublish/admin");
  },
  toggle(enabled: boolean): Promise<AutoPublishToggleResponse> {
    return postJson<AutoPublishToggleResponse>("/autopublish/admin/toggle", { enabled });
  },
};
