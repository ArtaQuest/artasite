# ArtaCast brand assets

Generated — **do not hand-edit**. Re-run (needs local Montserrat + Inter and Chrome):

```bash
cd artaquest-web && node scripts/artacast-brand/gen.mjs
```

Everything is drawn by `scripts/artacast-brand/render.ts` with the SAME code the live frame uses
(`src/lib/cast-brand.ts`, `src/lib/episode-frame.ts`). The mark is the abstract orbit mark
(`orbitMark()`); ArtaCast has no mascot figure (Arta's decision, 2026-12-07).

| File | Use |
|---|---|
| `artacast-banner-2560x1440.png` | YouTube channel banner. The whole lockup (mark, wordmark, two lines) sits inside the 1546×423 safe area |
| `artacast-banner-2560x1440-safe-area.png` | The same with the safe area (red) and the tablet area (yellow) marked — a check, not for upload |
| `artacast-avatar-3000.png` / `-800.png` | Square podcast cover; YouTube profile picture — the orbit mark, inside the inscribed circle |
| `artacast-thumbnail-template-1280x720.png` | The episode thumbnail with its four slots: guest name, department, honour, topic |
| `artacast-thumbnail-sample-1280x720.png`, `artacast-frame-sample-*.png` | Placeholder renders of the thumbnail and the live 1920×1080 frame |

The thumbnail the host's browser makes at Stop is the same drawing (`drawThumbnail`), filled in.
