/**
 * Per-member LTR and RTL profile name resolution (issue #338).
 *
 * Mirrors `AQ\ProfileNames` and `AQ\I18n::RTL` on the backend:
 *   - Every profile has at most two names: an LTR name (`name_ltr`) and an optional RTL name (`name_rtl`).
 *   - On LTR languages, always render the LTR name verbatim.
 *   - On RTL languages (`RTL_LANGS`), render the RTL name verbatim when non-empty; otherwise fall back
 *     to the LTR name unchanged.
 *   - Names are never machine-translated or transliterated: callers mark rendered names and any
 *     name-bearing attributes with `data-ay-skip="1"` (and profile document titles with
 *     `data-ay-skip-title="1"`).
 */

/** Max character length for LTR/RTL profile names — mirrors AQ\ProfileNames::MAX_LEN. */
export const PROFILE_NAME_MAX = 80;

/** Canonical RTL language set — mirrors AQ\I18n::RTL and AQ\ProfileNames::RTL_LANGS. */
export const RTL_LANGS = [
  "ar",
  "he",
  "fa",
  "ur",
  "ps",
  "sd",
  "ckb",
  "dv",
  "ug",
  "yi",
] as const;

const RTL_SET: ReadonlySet<string> = new Set(RTL_LANGS);

/** Whether a language code (or BCP-47 tag like `fa-IR`, `ar_EG`) is in the RTL set. */
export function isRtlLang(lang?: string | null): boolean {
  if (typeof lang !== "string") return false;
  const base = lang.trim().toLowerCase().split(/[-_]/)[0] || "";
  return base !== "" && RTL_SET.has(base);
}

/** Current active UI language code (safe in non-browser / Node test environments). */
export function activeProfileLang(): string {
  if (typeof window !== "undefined") {
    const cfg = (window as unknown as { AQ_I18N?: { current?: string } }).AQ_I18N;
    if (cfg?.current && typeof cfg.current === "string") {
      return cfg.current.trim().toLowerCase();
    }
  }
  if (typeof document !== "undefined" && document.documentElement?.lang) {
    return document.documentElement.lang.trim().toLowerCase();
  }
  return "en";
}

export type ProfileNameInput = {
  nameLtr?: string | null;
  nameRtl?: string | null;
  name_ltr?: string | null;
  name_rtl?: string | null;
  fullName?: string | null;
  full_name?: string | null;
  name?: string | null;
  slug?: string | null;
};

function trimStr(v: string | null | undefined): string {
  return typeof v === "string" ? v.trim() : "";
}

/** Pick the untranslated profile name for the active (or specified) language direction. */
export function resolveProfileName(
  input: ProfileNameInput | null | undefined,
  lang?: string | null,
  fallback = "",
): string {
  if (!input) return fallback;
  const ltr =
    trimStr(input.nameLtr) ||
    trimStr(input.name_ltr) ||
    trimStr(input.fullName) ||
    trimStr(input.full_name) ||
    trimStr(input.name) ||
    trimStr(input.slug) ||
    fallback;
  const rtl = trimStr(input.nameRtl) || trimStr(input.name_rtl);
  const code = lang != null ? lang : activeProfileLang();
  if (isRtlLang(code) && rtl) {
    return rtl;
  }
  return ltr;
}

/** Resolved text direction (`"rtl"` only when an RTL language renders a non-empty RTL name). */
export function profileNameDir(
  input: ProfileNameInput | null | undefined,
  lang?: string | null,
): "ltr" | "rtl" {
  if (!input) return "ltr";
  const rtl = trimStr(input.nameRtl) || trimStr(input.name_rtl);
  const code = lang != null ? lang : activeProfileLang();
  return isRtlLang(code) && rtl ? "rtl" : "ltr";
}

export type ProfileNamesPatch = {
  ltrDirty: boolean;
  rtlDirty: boolean;
  namesDirty: boolean;
  nameLtr?: string;
  nameRtl?: string;
};

/**
 * Compute independent dirty flags and optional save fields for the LTR/RTL name editor (#345).
 *
 * Each field is included only when its trimmed value differs from its saved baseline, so saving
 * only `aq_name_rtl` never persists the fallback LTR value into `aq_name_ltr` (and vice versa).
 */
export function profileNamesPatch(
  draftLtr: string,
  draftRtl: string,
  savedLtr: string,
  savedRtl: string,
): ProfileNamesPatch {
  const nextLtr = draftLtr.trim();
  const nextRtl = draftRtl.trim();
  const baseLtr = savedLtr.trim();
  const baseRtl = savedRtl.trim();
  const ltrDirty = nextLtr !== baseLtr;
  const rtlDirty = nextRtl !== baseRtl;
  return {
    ltrDirty,
    rtlDirty,
    namesDirty: ltrDirty || rtlDirty,
    nameLtr: ltrDirty ? nextLtr : undefined,
    nameRtl: rtlDirty ? nextRtl : undefined,
  };
}
