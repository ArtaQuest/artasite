/**
 * Profile cover resolution (issue #322).
 *
 * Every member profile renders a 3:1 cover band (`aspect-[3/1] max-h-60 w-full`).
 * Members without a custom uploaded banner display the bundled "YOU CAN" default
 * cover image served from `artaquest-web/public/default-profile-banner.jpg`
 * (never hotlinked to any individual user's upload URL). The gold→blue gradient
 * stays painted underneath as a zero-CLS CSS fallback while loading or on error.
 */

export const DEFAULT_PROFILE_BANNER_FILENAME = "default-profile-banner.jpg";

export const PROFILE_COVER_CONTAINER_CLASS = "relative aspect-[3/1] max-h-60 w-full";

export const PROFILE_COVER_SKELETON_CLASS =
  "aspect-[3/1] max-h-60 w-full animate-pulse bg-veil/[0.06]";

export type ResolvedProfileCover = {
  readonly src: string;
  readonly hasCustomBanner: boolean;
  readonly showRemoveButton: boolean;
  readonly actionLabel: "Change cover";
};

export function defaultProfileBannerUrl(baseUrl = "/"): string {
  const trimmed = baseUrl.trim();
  const normalized = !trimmed ? "/" : trimmed.endsWith("/") ? trimmed : `${trimmed}/`;
  return `${normalized}${DEFAULT_PROFILE_BANNER_FILENAME}`;
}

export function resolveProfileCover(
  banner: string | null | undefined,
  baseUrl = "/",
): ResolvedProfileCover {
  const custom = typeof banner === "string" ? banner.trim() : "";
  const hasCustomBanner = custom.length > 0;
  return {
    src: hasCustomBanner ? custom : defaultProfileBannerUrl(baseUrl),
    hasCustomBanner,
    showRemoveButton: hasCustomBanner,
    actionLabel: "Change cover",
  };
}
