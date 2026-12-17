# About Page Hero Assets (`wp-content/themes/artaquest-theme/assets/about/`)

Asset directory for issue `#197` (`https://www.instagram.com/p/DejbNmGAGrg/`).
Until the supplied photo is committed here, `/about/` renders the bundled `founder.webp` portrait directly without requesting missing files.

To activate the new hero photo:

1. Commit the three optimized files in this directory:
   - `founder-hero-1600.webp` (1600px wide)
   - `founder-hero-3200.webp` (2x retina 3200px wide)
   - `founder-hero-1600.jpg` (1600px wide JPEG fallback)
2. Flip `isPlaceholder: false` (one-line change) in `artaquest-web/src/pages/about-hero.ts`.

Do not hotlink Instagram URLs directly.
