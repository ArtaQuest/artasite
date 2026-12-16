# ArtaCast brand assets

Generated — **do not hand-edit**. Re-run (needs local Montserrat + Inter and Chrome):

```bash
cd artaquest-web && node scripts/artacast-brand/gen.mjs
```

Everything is drawn by `scripts/artacast-brand/render.ts` with the SAME code the live frame uses
(`src/lib/cast-brand.ts`, `src/lib/episode-frame.ts`). The mark is the abstract orbit mark
(`orbitMark()`); ArtaCast has no mascot figure (Arta's decision, 2026-12-07). The banner uses
broad wording (no school or city names) and defaults `--host` to Arash's real photo
(`src/assets/founder.webp`, never a generated face).

| File | Use |
|---|---|
| `artacast-banner-2560x1440.png` | YouTube channel banner. The lockup (192 px mark, 144 px wordmark, broad 48 px subtitle; no URL, no school/city names) and Arash's real portrait (240 px wide, feathered to full `#0D0D0F` cosmos on all edges) sit inside the 1546×423 safe area; the orbit arcs and Yang/Yin nodes sit clear of the lockup inside the safe area, with very faint arcs in the desktop wings |
| `artacast-banner-2560x1440-safe-area.png` | The same with YouTube's crops marked: desktop y = 508 / 932 (yellow), tablet x = 352 / 2208 (cyan), mobile + all 1546×423 (red) — a check, not for upload |
| `artacast-avatar-3000.png` / `-800.png` | Square podcast cover; YouTube profile picture — the orbit mark (ring ink 67%, optically centred) on a radial fill, inside the inscribed circle |
| `artacast-thumbnail-template-1280x720.png` | The episode thumbnail with its slots: honour badge and topic (the last clause in Yang) — no byline, the guest's name goes in the YouTube title; the portrait is a colour photo per episode, feathered into the ground |
| `artacast-thumbnail-sample-1280x720.png`, `artacast-frame-sample-*.png` | Placeholder renders of the thumbnail and the live 1920×1080 frame |

The thumbnail the host's browser makes at Stop is the same drawing (`drawThumbnail`), filled in.
