/**
 * Typed REST client for Auto-Publish status, earnings, and admin overview (#357).
 *
 * Mirrors `api.ts` / `feed-hide-api.ts` nonce handling (single refresh-and-retry on
 * `rest_cookie_invalid_nonce`) against `/wp-json/aq/v1/autopublish/*`.
 */
import { aqFetch } from "./offline/fetch";
import { ApiError, refreshNonce, restNonce } from "./api";
import type {
  AutoPublishAdminResponse,
  AutoPublishMineResponse,
  AutoPublishPreflightResponse,
  AutoPublishToggleResponse,
} from "./autopublish";

const BASE = "/wp-json/aq/v1";

async function apSend(path: string, init: RequestInit = {}, headers: Record<string, string> = {}): Promise<Response> {
  const attempt = (n: string) =>
    aqFetch(`${BASE}${path}`, {
      ...init,
      credentials: "include",
      headers: n ? { ...headers, "X-WP-Nonce": n } : headers,
    });
  let r = await attempt(restNonce());
  if (r.status === 403 && restNonce()) {
    const probe = (await r.clone().json().catch(() => null)) as { code?: string } | null;
    if (probe?.code === "rest_cookie_invalid_nonce") {
      const fresh = await refreshNonce();
      if (fresh) r = await attempt(fresh);
    }
  }
  return r;
}

async function apGet<T>(path: string, params?: Record<string, string | number>): Promise<T> {
  const qs = params
    ? "?" + new URLSearchParams(Object.entries(params).map(([k, v]) => [k, String(v)])).toString()
    : "";
  const r = await apSend(`${path}${qs}`);
  const j = (await r.json().catch(() => ({}))) as { message?: string };
  if (!r.ok) {
    throw new ApiError(path, r.status, j.message || "Auto-publish request failed.");
  }
  return j as T;
}

async function apPost<T>(path: string, body: Record<string, unknown>): Promise<T> {
  const r = await apSend(
    path,
    { method: "POST", body: JSON.stringify(body) },
    { "Content-Type": "application/json" },
  );
  const j = (await r.json().catch(() => ({}))) as { message?: string };
  if (!r.ok) {
    throw new ApiError(path, r.status, j.message || "Auto-publish update failed.");
  }
  return j as T;
}

export const AutoPublishApi = {
  mine(params?: { kind?: string; item_id?: number; limit?: number }): Promise<AutoPublishMineResponse> {
    const q: Record<string, string | number> = {};
    if (params?.kind) q.kind = params.kind;
    if (params?.item_id && params.item_id > 0) q.item_id = params.item_id;
    if (params?.limit && params.limit > 0) q.limit = params.limit;
    return apGet<AutoPublishMineResponse>("/autopublish/mine", Object.keys(q).length ? q : undefined);
  },

  admin(): Promise<AutoPublishAdminResponse> {
    return apGet<AutoPublishAdminResponse>("/autopublish/admin");
  },

  toggle(enabled: boolean): Promise<AutoPublishToggleResponse> {
    return apPost<AutoPublishToggleResponse>("/autopublish/admin/toggle", { enabled });
  },

  preflight(): Promise<AutoPublishPreflightResponse> {
    return apGet<AutoPublishPreflightResponse>("/autopublish/admin/preflight");
  },
};
