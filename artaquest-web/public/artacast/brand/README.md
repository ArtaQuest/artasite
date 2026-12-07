# ArtaCast brand assets

Generated — **do not hand-edit**. Re-run (needs local Montserrat + Inter and Chrome):

```bash
cd artaquest-web && node scripts/artacast-brand/gen.mjs
```

Everything is drawn by `scripts/artacast-brand/render.ts` with the SAME code the live frame uses
(`src/lib/cast-brand.ts`, `src/lib/episode-frame.ts`), and Arta comes from the vendored rig
(`src/generated/arta`) — the poses are `point()` / `stand()` from the pose library, not drawings.

| File | Use |
|---|---|
| `artacast-banner-2560x1440.png` | YouTube channel banner. Text and Arta sit inside the 1546×423 safe area |
| `artacast-banner-2560x1440-safe-area.png` | The same with the safe area (red) and the tablet area (yellow) marked — a check, not for upload |
| `artacast-avatar-3000.png` / `-800.png` | Square podcast cover; YouTube profile picture (everything inside the inscribed circle) |
| `artacast-thumbnail-template-1280x720.png` | The episode thumbnail with its four slots: guest name, department, honour, topic |
| `artacast-thumbnail-sample-1280x720.png`, `artacast-frame-sample-*.png` | Placeholder renders of the thumbnail and the live 1920×1080 frame |

The thumbnail the host's browser makes at Stop is the same drawing (`drawThumbnail`), filled in.
