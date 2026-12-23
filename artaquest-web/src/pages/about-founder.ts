import { resolveProfileName } from "../lib/profile-names.ts";

export const FOUNDER_BYLINE_ENDPOINT = "/wp-json/aq/v1/about/founder";

export const FOUNDER_BYLINE_FALLBACK = {
  name: "Arash Ashrafnejad",
  url: "/u/artafather/",
} as const;

export type FounderBylinePayload = {
  found?: boolean;
  name?: string;
  name_ltr?: string;
  name_rtl?: string;
  avatar?: string;
  url?: string;
};

export type ResolvedFounderByline = {
  name: string;
  nameLtr: string;
  nameRtl: string;
  avatar: string;
  url: string;
  isLive: boolean;
};

export function isSafeProfilePath(url: string): boolean {
  return /^\/u\/[^/?#\s]+\/?$/.test(url);
}

export function isSafeAvatarUrl(url: string): boolean {
  return /^(?:https?:\/\/|\/(?!\/))/.test(url);
}

export function resolveFounderByline(
  payload: FounderBylinePayload | null | undefined,
  fallbackAvatar: string,
  avatarFailed = false,
  lang?: string,
): ResolvedFounderByline {
  if (!payload || !payload.found) {
    const nameLtr = FOUNDER_BYLINE_FALLBACK.name;
    return {
      name: resolveProfileName({ nameLtr, nameRtl: "" }, lang, FOUNDER_BYLINE_FALLBACK.name),
      nameLtr,
      nameRtl: "",
      avatar: fallbackAvatar,
      url: FOUNDER_BYLINE_FALLBACK.url,
      isLive: false,
    };
  }

  const rawName = typeof payload.name === "string" ? payload.name.trim() : "";
  const rawLtr = typeof payload.name_ltr === "string" ? payload.name_ltr.trim() : "";
  const rawRtl = typeof payload.name_rtl === "string" ? payload.name_rtl.trim() : "";
  const rawUrl = typeof payload.url === "string" ? payload.url.trim() : "";
  const rawAvatar = typeof payload.avatar === "string" ? payload.avatar.trim() : "";
  const nameLtr = rawLtr || rawName || FOUNDER_BYLINE_FALLBACK.name;
  const nameRtl = rawRtl;

  return {
    name: resolveProfileName({ nameLtr, nameRtl }, lang, FOUNDER_BYLINE_FALLBACK.name),
    nameLtr,
    nameRtl,
    avatar: !avatarFailed && rawAvatar && isSafeAvatarUrl(rawAvatar) ? rawAvatar : fallbackAvatar,
    url: rawUrl && isSafeProfilePath(rawUrl) ? rawUrl : FOUNDER_BYLINE_FALLBACK.url,
    isLive: true,
  };
}

export async function fetchFounderByline(signal?: AbortSignal): Promise<FounderBylinePayload | null> {
  try {
    const res = await fetch(FOUNDER_BYLINE_ENDPOINT, {
      credentials: "same-origin",
      signal,
    });
    if (!res.ok) return null;
    const data: unknown = await res.json();
    if (!data || typeof data !== "object") return null;
    return data as FounderBylinePayload;
  } catch {
    return null;
  }
}
