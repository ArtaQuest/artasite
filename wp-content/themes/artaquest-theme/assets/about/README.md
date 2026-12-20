# About Page Hero Assets (`wp-content/themes/artaquest-theme/assets/about/`)

Asset directory for issue `#197` (`https://www.instagram.com/p/DejbNmGAGrg/`).

Shipped portrait hero files (centered on the owner's right eye, all three podium winners in frame):

- `founder-hero-680.webp` (680×1120 — 1x for the 340px desktop column)
- `founder-hero-1400.webp` (1400×2306 — 2x / high-DPI WebP)
- `founder-hero-1400.jpg` (1400×2306 — JPEG fallback and `og:image`)

Referenced by `artaquest-web/src/pages/about-hero.ts` (`680w, 1400w` srcset, `width: 1400`, `height: 2306`) and preloaded on `/about/`. Do not hotlink Instagram URLs directly.
