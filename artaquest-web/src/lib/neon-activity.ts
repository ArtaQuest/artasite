import { aqFetch } from "./offline/fetch";
import { ApiError, refreshNonce, restNonce } from "./api";
import type { NeonActivitySnapshot, NeonRange } from "./neon-activity-utils";

const BASE = "/wp-json/aq/v1";

/**
 * Fetch Admin-only Neon MCP activity telemetry for the Dev Dashboard.
 * Uses the same cookie + X-WP-Nonce (with single stale-nonce retry) contract as api.ts.
 */
export async function fetchNeonActivity(range: NeonRange = "24h"): Promise<NeonActivitySnapshot> {
  const path = "/studio/neon-activity";
  const url = `${BASE}${path}?range=${encodeURIComponent(range)}`;
  const attempt = (n: string) =>
    aqFetch(url, {
      credentials: "include",
      headers: n ? { "X-WP-Nonce": n } : {},
    });

  let r = await attempt(restNonce());
  if (r.status === 403 && restNonce()) {
    const j = (await r.clone().json().catch(() => null)) as { code?: string } | null;
    if (j?.code === "rest_cookie_invalid_nonce") {
      const fresh = await refreshNonce();
      if (fresh) r = await attempt(fresh);
    }
  }
  if (!r.ok) {
    const j = (await r.json().catch(() => ({}))) as { message?: string };
    throw new ApiError(path, r.status, j.message);
  }
  return r.json();
}
