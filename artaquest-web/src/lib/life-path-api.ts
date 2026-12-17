/**
 * Self-contained REST client for AQ\LifePath (/wp-json/aq/v1/life-path).
 */
import type { LifePathPayload, LifePathPoint, LifePathVisibility } from "./life-path";

const BASE = "/wp-json/aq/v1";

function restNonce(): string {
  return (
    (typeof window !== "undefined" && (window as unknown as { AQ_WP_NONCE?: string }).AQ_WP_NONCE) || ""
  );
}

export type LifePathResponse = {
  ok: boolean;
  user_id?: number;
  birth_date?: string;
  life_path: LifePathPayload | null;
  error?: string;
  message?: string;
};

/** Read a member's life path (or the signed-in member's own when `user` is omitted). */
export async function getLifePath(user?: string | number): Promise<LifePathResponse | null> {
  try {
    const qs = user !== undefined && user !== "" ? `?user=${encodeURIComponent(String(user))}` : "";
    const nonce = restNonce();
    const r = await fetch(`${BASE}/life-path${qs}`, {
      credentials: "include",
      headers: nonce ? { "X-WP-Nonce": nonce } : {},
    });
    if (!r.ok) return null;
    return (await r.json()) as LifePathResponse;
  } catch {
    return null;
  }
}

/** Save the signed-in member's life path (points + visibility). */
export async function saveLifePath(payload: {
  points: LifePathPoint[];
  visibility: LifePathVisibility;
}): Promise<LifePathResponse> {
  const nonce = restNonce();
  const r = await fetch(`${BASE}/life-path`, {
    method: "POST",
    credentials: "include",
    headers: {
      "Content-Type": "application/json",
      ...(nonce ? { "X-WP-Nonce": nonce } : {}),
    },
    body: JSON.stringify(payload),
  });
  const j = (await r.json().catch(() => ({}))) as LifePathResponse;
  if (!r.ok) {
    return {
      ok: false,
      life_path: null,
      error: j.error || "save_failed",
      message: j.message || "Could not save life path.",
    };
  }
  return j;
}
