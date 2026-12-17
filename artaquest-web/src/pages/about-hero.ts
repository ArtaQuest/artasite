export const ABOUT_HERO_ASSETS = {
  isPlaceholder: false,
  src680Webp: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-680.webp",
  src1400Webp: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-1400.webp",
  src1400Jpg: "/wp-content/themes/artaquest-theme/assets/about/founder-hero-1400.jpg",
  width: 1400,
  height: 2306,
  sizes: "(max-width: 767px) 100vw, 340px",
  alt: "Arash Ashrafnejad on the first-place podium holding the trophy, with the second- and third-place runners.",
  caption: "Arash Ashrafnejad · Founder, ArtaQuest Foundation",
  fallbackWidth: 540,
  fallbackHeight: 938,
  fallbackAlt:
    "ArtaQuest's founder, Arash Ashrafnejad, running a 10 km road race in the rain, bib number 2490.",
  fallbackCaption: "Enjoying the race in the rain — Montréal, Canada, 2024",
} as const;

export type AboutHeroConfig = {
  readonly isPlaceholder: boolean;
  readonly src680Webp: string;
  readonly src1400Webp: string;
  readonly src1400Jpg: string;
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
  assets: Pick<AboutHeroConfig, "src680Webp" | "src1400Webp"> = ABOUT_HERO_ASSETS,
): string {
  return `${assets.src680Webp} 680w, ${assets.src1400Webp} 1400w`;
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
    src: assets.src1400Jpg,
    srcSet: buildAboutHeroSrcSet(assets),
    sizes: assets.sizes,
    width: assets.width,
    height: assets.height,
    alt: assets.alt,
    caption: assets.caption,
    aspectClass: "h-auto aspect-[1400/2306] object-center",
  };
}
