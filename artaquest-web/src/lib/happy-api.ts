/**
 * Happy score REST client (issue #365).
 * Lives in its own module to avoid merge conflicts with sibling PRs touching `lib/api.ts`.
 */
import {
  HAPPY_UPDATED_EVENT,
  normalizeHappyLeaderboard,
  type HappyLeaderboardItem,
  type HappyStatus,
  type HappyUpdatedDetail,
} from "../components/happy-ring";
import { fetchWithNonceRetry } from "./nonce";

const BASE = "/wp-json/aq/v1";

export type HappyLeaderboardResponse = {
  items: HappyLeaderboardItem[];
};

export async function getHappyLeaderboard(limit = 50): Promise<HappyLeaderboardResponse> {
  const capped = Math.max(1, Math.min(100, Math.round(limit)));
  const res = await fetch(`${BASE}/happy/leaderboard?limit=${capped}`, {
    credentials: "same-origin",
    headers: { Accept: "application/json" },
  });
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    throw new Error((data && typeof data.message === "string" && data.message) || `HTTP ${res.status}`);
  }
  const rawItems = Array.isArray(data?.items) ? (data.items as HappyLeaderboardItem[]) : [];
  return { items: normalizeHappyLeaderboard(rawItems) };
}

export type HappyOptOutResponse = {
  happy_score: number | null;
  happy_status: HappyStatus;
};

export async function setHappyOptOut(optOut: boolean): Promise<HappyOptOutResponse> {
  const res = await fetchWithNonceRetry(
    `${BASE}/profile/happy`,
    { method: "POST", body: JSON.stringify({ opt_out: optOut }) },
    { "Content-Type": "application/json", Accept: "application/json" },
  );
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    throw new Error((data && typeof data.message === "string" && data.message) || `HTTP ${res.status}`);
  }

  const score =
    typeof data?.happy_score === "number" && Number.isFinite(data.happy_score)
      ? data.happy_score
      : null;
  const status: HappyStatus =
    typeof data?.happy_status === "string"
      ? (data.happy_status as HappyStatus)
      : optOut
        ? "opted_out"
        : "unscored";

  if (typeof window !== "undefined") {
    const aqUser = (window as unknown as { AQ_USER?: Record<string, unknown> }).AQ_USER;
    if (aqUser && typeof aqUser === "object") {
      aqUser.happy_score = score;
      aqUser.happy_status = status;
    }
    const detail: HappyUpdatedDetail = { score, status };
    window.dispatchEvent(new CustomEvent<HappyUpdatedDetail>(HAPPY_UPDATED_EVENT, { detail }));
  }

  return { happy_score: score, happy_status: status };
}
