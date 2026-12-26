/**
 * Pure helpers for the profile-picture happy ring and happy leaderboard (issue #365).
 * Kept in a plain .ts module (no JSX) so unit tests run directly under `node --test`
 * and `HappyRing.tsx` only exports React components for react-refresh.
 */

export type HappyStatus = "scored" | "no_face" | "unscored" | "opted_out";

export type HappyProps = {
  happyScore?: number | null;
  happyStatus?: string | null;
};

/** Dispatched on `window` when the signed-in member's happy score or opt-out state changes. */
export const HAPPY_UPDATED_EVENT = "aq:happy-updated";

/** Strict open-interval upper cap so a happy score can never reach or display 100%. */
export const HAPPY_SCORE_MAX = 99.9999;
const HAPPY_DISPLAY_MAX = 99.99;

export type HappyUpdatedDetail = {
  score: number | null;
  status: HappyStatus;
};

/**
 * Clamp a continuous float happy score into `[0, 99.9999]` (strictly `< 100`),
 * preserving full floating-point precision for tie-free leaderboard ranking.
 */
export function clampHappyScore(score: number): number {
  if (!Number.isFinite(score) || score <= 0) return 0;
  return Math.min(HAPPY_SCORE_MAX, score);
}

/**
 * True only when the avatar carries an active scored happy value.
 * Never returns true for `null`, `undefined`, `NaN`, `"no_face"`, `"unscored"`, or `"opted_out"`
 * so an unscored member is never rendered as `0%`.
 */
export function isHappyScored(
  score: number | null | undefined,
  status?: string | null,
): score is number {
  if (typeof score !== "number" || !Number.isFinite(score)) return false;
  if (status != null && status !== "" && status !== "scored") return false;
  return true;
}

/**
 * Extract `{ happyScore, happyStatus }` from any API payload (snake_case or camelCase)
 * without requiring edits to shared types in `lib/api.ts`.
 * Returns `{}` when neither field is present so call sites keep legacy `<Avatar>` markup.
 */
export function happyProps(source: unknown): HappyProps {
  if (!source || typeof source !== "object") return {};
  const rec = source as Record<string, unknown>;
  const rawScore = "happy_score" in rec ? rec.happy_score : rec.happyScore;
  const rawStatus = "happy_status" in rec ? rec.happy_status : rec.happyStatus;
  const out: HappyProps = {};
  if (typeof rawScore === "number" && Number.isFinite(rawScore)) {
    out.happyScore = rawScore;
  } else if (rawScore === null) {
    out.happyScore = null;
  }
  if (typeof rawStatus === "string" && rawStatus !== "") {
    out.happyStatus = rawStatus;
  }
  return out;
}

export type HappyRingGeometry = {
  viewBox: number;
  cx: number;
  cy: number;
  radius: number;
  strokeWidth: number;
  circumference: number;
  arcLength: number;
  dashOffset: number;
  clampedScore: number;
};

/** Compute SVG circle geometry for a happy ring arc starting at 12 o'clock. */
export function happyRingGeometry(
  score: number,
  radius = 46,
  strokeWidth = 7,
): HappyRingGeometry {
  const clampedScore = clampHappyScore(score);
  const circumference = 2 * Math.PI * radius;
  const arcLength = (clampedScore / 100) * circumference;
  const dashOffset = circumference - arcLength;
  return {
    viewBox: 100,
    cx: 50,
    cy: 50,
    radius,
    strokeWidth,
    circumference,
    arcLength,
    dashOffset,
    clampedScore,
  };
}

/** Active UI locale, safe in both browser and Node unit-test environments. */
export function currentUiLocale(): string {
  if (typeof window !== "undefined") {
    const w = window as unknown as { AQ_I18N?: { current?: string } };
    if (w.AQ_I18N?.current) return w.AQ_I18N.current;
  }
  if (typeof document !== "undefined" && document.documentElement?.lang) {
    return document.documentElement.lang;
  }
  return "en";
}

/**
 * Locale-formatted 2-decimal percentage strictly below 100% (e.g. "73.46%", "99.80%", never "100.00%").
 */
export function formatHappyPercent(score: number, locale?: string): string {
  const clamped = clampHappyScore(score);
  const displayPct = Math.min(HAPPY_DISPLAY_MAX, Math.round(clamped * 100) / 100);
  try {
    return new Intl.NumberFormat(locale || currentUiLocale(), {
      style: "percent",
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(displayPct / 100);
  } catch {
    return `${displayPct.toFixed(2)}%`;
  }
}

/** Accessible label & tooltip text for a scored happy ring. */
export function happyScoreAriaLabel(score: number, locale?: string): string {
  return `Happy score ${formatHappyPercent(score, locale)}`;
}

export type HappyLeaderboardItem = {
  rank: number;
  id: number;
  name: string;
  name_ltr?: string;
  name_rtl?: string;
  slug: string;
  avatar: string;
  happy_score: number | null;
  happy_status: HappyStatus | string;
};

/**
 * Filter to scored members and sort deterministically by full float `happy_score DESC, id ASC`
 * (matching the backend contract), preserving full float precision and assigning sequential 1-based ranks.
 */
export function normalizeHappyLeaderboard(
  items: readonly HappyLeaderboardItem[] | null | undefined,
): HappyLeaderboardItem[] {
  if (!items || items.length === 0) return [];
  return items
    .filter((item) => isHappyScored(item.happy_score, item.happy_status))
    .map((item) => ({
      ...item,
      happy_score: clampHappyScore(item.happy_score as number),
      happy_status: "scored" as HappyStatus,
    }))
    .sort((a, b) => {
      const diff = (b.happy_score as number) - (a.happy_score as number);
      return diff !== 0 ? diff : a.id - b.id;
    })
    .map((item, idx) => ({ ...item, rank: idx + 1 }));
}
