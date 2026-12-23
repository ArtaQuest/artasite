/**
 * Per-member profile ad button helpers (issue #336).
 *
 * Mirrors `AQ\ProfileAd` on the backend: only non-empty labels (capped at 40 chars)
 * paired with valid `http://` or `https://` URLs with a non-empty host render a
 * button in the profile header, opening in a new tab with `rel="noopener noreferrer sponsored"`.
 */

export const AD_LABEL_MAX = 40;
export const AD_URL_MAX = 500;
export const PROFILE_AD_REL = "noopener noreferrer sponsored";

export type ProfileAdButton = {
  readonly label: string;
  readonly url: string;
};

function hasControlOrSpace(s: string): boolean {
  for (let i = 0; i < s.length; i++) {
    const c = s.charCodeAt(i);
    if (c <= 0x20 || c === 0x7f) return true;
  }
  return false;
}

export function isValidProfileAdUrl(raw: string | null | undefined): boolean {
  const s = typeof raw === "string" ? raw.trim() : "";
  if (!s || s.length > AD_URL_MAX || hasControlOrSpace(s)) return false;
  if (!/^https?:\/\//i.test(s)) return false;
  try {
    const parsed = new URL(s);
    return (parsed.protocol === "http:" || parsed.protocol === "https:") && parsed.hostname.length > 0;
  } catch {
    return false;
  }
}

export function resolveProfileAd(
  label: string | null | undefined,
  url: string | null | undefined,
): ProfileAdButton | null {
  const cleanLabel = typeof label === "string" ? label.trim().slice(0, AD_LABEL_MAX).trim() : "";
  const cleanUrl = typeof url === "string" ? url.trim() : "";
  if (!cleanLabel || !isValidProfileAdUrl(cleanUrl)) return null;
  return { label: cleanLabel, url: cleanUrl };
}

export function validateProfileAdDraft(label: string, url: string): string | null {
  const l = label.trim();
  const u = url.trim();
  if (!l && !u) return null;
  if (!l || !u) {
    return "Enter both a button label and URL, or leave both blank to hide it.";
  }
  if (!isValidProfileAdUrl(u)) {
    return "Ad button URL must be a valid http:// or https:// link.";
  }
  return null;
}
