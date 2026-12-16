export const ABOUT_HERO_ASSETS = {
  /** Placeholder asset path until Instagram post https://www.instagram.com/p/DejbNmGAGrg/ is supplied directly. */
  src1600Webp: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-1600.webp",
  /** Placeholder 2x asset path until Instagram post https://www.instagram.com/p/DejbNmGAGrg/ is supplied directly. */
  src3200Webp: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-3200.webp",
  /** Placeholder JPEG fallback path until Instagram post https://www.instagram.com/p/DejbNmGAGrg/ is supplied directly. */
  src1600Jpg: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-1600.jpg",
  width: 1600,
  height: 1067,
  sizes: "(max-width: 767px) 100vw, (max-width: 1279px) 60vw, 720px",
  alt: "Arash Ashrafnejad, founder of ArtaQuest, in a hero portrait for the About page (placeholder asset until Instagram post DejbNmGAGrg is supplied).",
  caption: "Arash Ashrafnejad · Placeholder hero asset pending Instagram post DejbNmGAGrg",
  isPlaceholder: true,
} as const;

export function buildAboutHeroSrcSet(
  assets: Pick<typeof ABOUT_HERO_ASSETS, "src1600Webp" | "src3200Webp"> = ABOUT_HERO_ASSETS,
): string {
  return `${assets.src1600Webp} 1600w, ${assets.src3200Webp} 3200w`;
}
