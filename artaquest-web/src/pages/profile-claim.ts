/**
 * Pure helpers for unclaimed Instagram profiles, OAuth claim/login URLs,
 * callback query parsing, post-claim DOB validation, KVKK deletion gating,
 * and follow recommendation normalization (#384).
 */

export type ClaimStatus = "unclaimed" | "claimed";

export type ProfileClaimMeta = {
  claimStatus: ClaimStatus;
  igHandle: string | null;
  igUrl: string | null;
};

export type ClaimCallbackState =
  | { kind: "none" }
  | { kind: "success"; source: "claim" | "login" }
  | { kind: "error"; code: string; message: string };

export type FollowRecommendation = {
  id: number;
  slug: string;
  name: string;
  nameLtr?: string;
  nameRtl?: string;
  avatar: string;
  verified?: boolean;
  igHandle?: string;
  reason?: string;
  isFollowing?: boolean;
};

export const IG_AUTH_START_PATH = "/wp-json/aq/v1/auth/instagram/start";

const CLAIM_ERROR_MESSAGES: Record<string, string> = {
  mismatch:
    "That Instagram account does not match this profile. Sign in with the matching Instagram handle to claim it.",
  already_claimed:
    "This profile has already been claimed. Sign in with the account that owns it.",
  cancelled:
    "Instagram sign-in was cancelled before finishing. You can try again whenever you are ready.",
  unavailable:
    "Instagram sign-in is temporarily unavailable. Please try again in a few minutes.",
};

export function normalizeProfileClaimMeta(
  raw: Record<string, unknown> | null | undefined,
): ProfileClaimMeta {
  if (!raw || typeof raw !== "object") {
    return { claimStatus: "claimed", igHandle: null, igUrl: null };
  }
  const statusRaw = raw.claim_status ?? raw.claimStatus;
  const claimStatus: ClaimStatus =
    typeof statusRaw === "string" && statusRaw.trim().toLowerCase() === "unclaimed"
      ? "unclaimed"
      : "claimed";

  const handleRaw = raw.ig_handle ?? raw.igHandle;
  const igHandle =
    typeof handleRaw === "string" && handleRaw.trim()
      ? handleRaw.trim().replace(/^@+/, "")
      : null;

  const urlRaw = raw.ig_url ?? raw.igUrl;
  const igUrl =
    typeof urlRaw === "string" && /^https?:\/\//i.test(urlRaw.trim())
      ? urlRaw.trim()
      : null;

  return { claimStatus, igHandle, igUrl };
}

export function isUnclaimedProfile(
  meta: { claimStatus?: string | null; claim_status?: string | null } | null | undefined,
): boolean {
  if (!meta) return false;
  const s = meta.claimStatus ?? meta.claim_status;
  return typeof s === "string" && s.trim().toLowerCase() === "unclaimed";
}

/**
 * Build the Instagram OAuth start URL. When `claimHandle` is non-empty, appends
 * `?claim=<encoded>` while preserving dots and underscores in Instagram handles
 * (e.g. `bdr.emirhan`, `ahmett_emre_`, `_emretezcan`).
 */
export function buildInstagramAuthUrl(claimHandle?: string | null): string {
  const clean = typeof claimHandle === "string" ? claimHandle.trim().replace(/^@+/, "") : "";
  if (!clean) return IG_AUTH_START_PATH;
  return `${IG_AUTH_START_PATH}?claim=${encodeURIComponent(clean)}`;
}

/** Build a safe `/u/<slug>/` path that encodes dots, underscores, and special chars cleanly. */
export function buildProfilePath(slug: string): string {
  const clean = slug.trim();
  return clean ? `/u/${encodeURIComponent(clean)}/` : "/";
}

/** Parse `?claim=success`, `?ig_login=success`, or `?claim_error=<code>` from a location search string. */
export function parseClaimCallback(search: string): ClaimCallbackState {
  const sp = new URLSearchParams(search.startsWith("?") ? search : `?${search}`);
  const errCode = (sp.get("claim_error") || "").trim().toLowerCase();
  if (errCode) {
    return {
      kind: "error",
      code: errCode,
      message:
        CLAIM_ERROR_MESSAGES[errCode] ||
        "We could not complete Instagram verification. Please try again.",
    };
  }
  const claim = (sp.get("claim") || "").trim().toLowerCase();
  if (claim === "success") {
    return { kind: "success", source: "claim" };
  }
  const igLogin = (sp.get("ig_login") || "").trim().toLowerCase();
  if (igLogin === "success" || igLogin === "1") {
    return { kind: "success", source: "login" };
  }
  return { kind: "none" };
}

/**
 * Auth and ownership gate for rendering post-claim / post-Instagram-login onboarding.
 * Prevents URL query spoofing (`?claim=success` on another member's profile or while signed out)
 * from showing DOB/KVKK-delete actions for the wrong account.
 */
export function canRenderClaimOnboarding(opts: {
  callback: ClaimCallbackState;
  loggedIn: boolean;
  isOwn: boolean;
  requireOwn: boolean;
}): boolean {
  if (opts.callback.kind !== "success") return false;
  if (!opts.loggedIn) return false;
  if (opts.requireOwn && !opts.isOwn) return false;
  return true;
}

/** Restrict post-delete redirects to safe relative paths (blocks protocol-relative/external URLs). */
export function safeClaimRedirect(raw: unknown, fallback = "/"): string {
  if (typeof raw !== "string") return fallback;
  const trimmed = raw.trim();
  if (trimmed.startsWith("/") && !trimmed.startsWith("//") && !trimmed.startsWith("/\\")) {
    return trimmed;
  }
  return fallback;
}

/** Validate a required YYYY-MM-DD Date of Birth (real calendar date, age 13–120). */
export function validateClaimDob(
  dob: string,
  now: Date = new Date(),
): { ok: true; value: string } | { ok: false; message: string } {
  const trimmed = dob.trim();
  if (!trimmed) {
    return { ok: false, message: "Enter your date of birth to finish setting up your account." };
  }
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(trimmed);
  if (!m) {
    return { ok: false, message: "Use the YYYY-MM-DD format for your date of birth." };
  }
  const year = Number(m[1]);
  const month = Number(m[2]);
  const day = Number(m[3]);
  const dt = new Date(Date.UTC(year, month - 1, day));
  if (
    dt.getUTCFullYear() !== year ||
    dt.getUTCMonth() !== month - 1 ||
    dt.getUTCDate() !== day
  ) {
    return { ok: false, message: "Enter a valid calendar date." };
  }

  const todayY = now.getUTCFullYear();
  const todayM = now.getUTCMonth() + 1;
  const todayD = now.getUTCDate();
  if (
    year > todayY ||
    (year === todayY && (month > todayM || (month === todayM && day > todayD)))
  ) {
    return { ok: false, message: "Date of birth cannot be in the future." };
  }

  let age = todayY - year;
  if (todayM < month || (todayM === month && todayD < day)) age -= 1;
  if (age < 13) {
    return { ok: false, message: "You must be at least 13 years old to hold an ArtaQuest account." };
  }
  if (age > 120) {
    return { ok: false, message: "Enter a valid birth year." };
  }
  return { ok: true, value: trimmed };
}

/** Guard for the irreversible KVKK account deletion confirmation input. */
export function canSubmitClaimDelete(confirmText: string): boolean {
  return confirmText.trim().toUpperCase() === "DELETE";
}

/** Normalize the payload from `GET /wp-json/aq/v1/follow/recommendations?source=instagram`. */
export function normalizeFollowRecommendations(raw: unknown): FollowRecommendation[] {
  let list: unknown[] = [];
  if (Array.isArray(raw)) {
    list = raw;
  } else if (raw && typeof raw === "object") {
    const obj = raw as Record<string, unknown>;
    if (Array.isArray(obj.items)) list = obj.items;
    else if (Array.isArray(obj.recommendations)) list = obj.recommendations;
  }

  const seen = new Set<number>();
  const out: FollowRecommendation[] = [];
  for (const item of list) {
    if (!item || typeof item !== "object") continue;
    const r = item as Record<string, unknown>;
    const id = Number(r.id ?? r.user_id ?? 0);
    if (!Number.isInteger(id) || id <= 0 || seen.has(id)) continue;
    const slug = typeof r.slug === "string" ? r.slug.trim() : "";
    const name =
      typeof r.name === "string" && r.name.trim()
        ? r.name.trim()
        : typeof r.display_name === "string" && r.display_name.trim()
          ? r.display_name.trim()
          : slug;
    if (!name && !slug) continue;
    seen.add(id);
    out.push({
      id,
      slug,
      name,
      nameLtr: typeof r.nameLtr === "string" ? r.nameLtr : typeof r.name_ltr === "string" ? r.name_ltr : undefined,
      nameRtl: typeof r.nameRtl === "string" ? r.nameRtl : typeof r.name_rtl === "string" ? r.name_rtl : undefined,
      avatar: typeof r.avatar === "string" ? r.avatar : "",
      verified: Boolean(r.verified),
      igHandle:
        typeof r.ig_handle === "string" && r.ig_handle.trim()
          ? r.ig_handle.trim().replace(/^@+/, "")
          : typeof r.igHandle === "string" && r.igHandle.trim()
            ? r.igHandle.trim().replace(/^@+/, "")
            : undefined,
      reason: typeof r.reason === "string" && r.reason.trim() ? r.reason.trim() : undefined,
      isFollowing: Boolean(r.isFollowing ?? r.is_following),
    });
  }
  return out;
}
