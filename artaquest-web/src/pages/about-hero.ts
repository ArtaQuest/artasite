export const ABOUT_HERO_ASSETS = {
  /** Flip to false after committing the real hero assets from https://www.instagram.com/p/DejbNmGAGrg/. */
  isPlaceholder: true,
  src1600Webp: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-1600.webp",
  src3200Webp: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-3200.webp",
  src1600Jpg: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-1600.jpg",
  width: 1600,
  height: 1067,
  sizes: "(max-width: 767px) 100vw, 340px",
  alt: "Arash Ashrafnejad, founder of ArtaQuest.",
  caption: "Arash Ashrafnejad · Founder, ArtaQuest Foundation",
  fallbackWidth: 540,
  fallbackHeight: 938,
  fallbackAlt:
    "ArtaQuest's founder, Arash Ashrafnejad, running a 10 km road race in the rain, bib number 2490.",
  fallbackCaption: "Enjoying the race in the rain — Montréal, Canada, 2024",
} as const;

export type AboutHeroConfig = {
  readonly isPlaceholder: boolean;
  readonly src1600Webp: string;
  readonly src3200Webp: string;
  readonly src1600Jpg: string;
  readonly width: number;
  readonly height: number;
  readonly sizes: string;
  readonly alt: string;
  readonly caption: string;
  readonly fallbackWidth: number;
  readonly fallbackHeight: number;
  readonly fallbackAlt: string;
  readonly fallbackCaption: string;
};

export type ResolvedAboutHero =
  | {
      mode: "picture";
      src: string;
      srcSet: string;
      sizes: string;
      width: number;
      height: number;
      alt: string;
      caption: string;
      aspectClass: string;
    }
  | {
      mode: "fallback";
      src: string;
      width: number;
      height: number;
      alt: string;
      caption: string;
      aspectClass: string;
    };

export function buildAboutHeroSrcSet(
  assets: Pick<AboutHeroConfig, "src1600Webp" | "src3200Webp"> = ABOUT_HERO_ASSETS,
): string {
  return `${assets.src1600Webp} 1600w, ${assets.src3200Webp} 3200w`;
}

export function resolveAboutHero(
  assets: AboutHeroConfig,
  fallbackSrc: string,
  failed = false,
): ResolvedAboutHero {
  if (assets.isPlaceholder || failed) {
    return {
      mode: "fallback",
      src: fallbackSrc,
      width: assets.fallbackWidth,
      height: assets.fallbackHeight,
      alt: assets.fallbackAlt,
      caption: assets.fallbackCaption,
      aspectClass: "aspect-[4/5] object-top",
    };
  }

  return {
    mode: "picture",
    src: assets.src1600Jpg,
    srcSet: buildAboutHeroSrcSet(assets),
    sizes: assets.sizes,
    width: assets.width,
    height: assets.height,
    alt: assets.alt,
    caption: assets.caption,
    aspectClass: "aspect-[3/2] object-center",
  };
}
