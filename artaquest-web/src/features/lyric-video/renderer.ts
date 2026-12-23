/**
 * Audio-reactive HTML5 Canvas renderer for the Lyric Video Producer (#323).
 * Renders dark-fantasy backdrop (or uploaded artwork), 64-point animated lightning traces,
 * Axis Color System glow, and lowered & centered lower-third lyric typography (88% default).
 */

import {
  SONG_LIGHTNING_TRACES,
  getTrackPalette,
  type LightningTrace,
} from "./config.ts";
import { findActiveLyric, type LyricCue } from "./lyrics.ts";

export interface RenderFrameOptions {
  trackId: number;
  currentTime: number;
  clockSec: number;
  bassEnergy: number;
  lyrics: readonly LyricCue[];
  lyricY: number;
  bgImage: HTMLImageElement | null;
  titleOverlay?: string;
}

function hexToRgba(hex: string, alpha: number): string {
  const h = hex.replace("#", "");
  if (h.length !== 6) return `rgba(255,255,255,${alpha})`;
  const r = parseInt(h.slice(0, 2), 16);
  const g = parseInt(h.slice(2, 4), 16);
  const b = parseInt(h.slice(4, 6), 16);
  return `rgba(${r},${g},${b},${Math.max(0, Math.min(1, alpha))})`;
}

function drawTraceBolt(
  ctx: CanvasRenderingContext2D,
  pts: [number, number][],
  W: number,
  H: number,
  color: string,
  coreColor: string,
  bass: number,
  surgeHead: number,
) {
  if (pts.length < 2) return;
  const scale = W / 1280;
  const mapped = pts.map(([nx, ny], idx) => {
    const jitter = Math.sin(surgeHead * 18 + idx * 1.9) * (0.9 + bass * 2.4) * scale;
    return [nx * W + jitter, ny * H] as const;
  });

  ctx.save();
  ctx.lineCap = "round";
  ctx.lineJoin = "round";

  // Outer ionized glow
  ctx.strokeStyle = hexToRgba(color, 0.32 + bass * 0.28);
  ctx.lineWidth = (5.2 + bass * 3.5) * scale;
  ctx.beginPath();
  ctx.moveTo(mapped[0][0], mapped[0][1]);
  for (let i = 1; i < mapped.length; i++) ctx.lineTo(mapped[i][0], mapped[i][1]);
  ctx.stroke();

  // Bright core
  ctx.strokeStyle = hexToRgba(coreColor, 0.82 + bass * 0.16);
  ctx.lineWidth = (1.6 + bass * 1.1) * scale;
  ctx.beginPath();
  ctx.moveTo(mapped[0][0], mapped[0][1]);
  for (let i = 1; i < mapped.length; i++) ctx.lineTo(mapped[i][0], mapped[i][1]);
  ctx.stroke();

  // Traveling surge segment
  const headIdx = Math.min(mapped.length - 1, Math.floor(surgeHead * mapped.length));
  const tailIdx = Math.max(0, headIdx - Math.max(4, Math.floor(mapped.length * 0.22)));
  if (headIdx > tailIdx) {
    ctx.strokeStyle = "#ffffff";
    ctx.shadowColor = color;
    ctx.shadowBlur = 18 * scale;
    ctx.lineWidth = (2.8 + bass * 2.2) * scale;
    ctx.beginPath();
    ctx.moveTo(mapped[tailIdx][0], mapped[tailIdx][1]);
    for (let i = tailIdx + 1; i <= headIdx; i++) ctx.lineTo(mapped[i][0], mapped[i][1]);
    ctx.stroke();
  }
  ctx.restore();
}

export function renderLyricFrame(
  ctx: CanvasRenderingContext2D,
  W: number,
  H: number,
  opts: RenderFrameOptions,
): void {
  const palette = getTrackPalette(opts.trackId);
  const trace: LightningTrace | undefined = SONG_LIGHTNING_TRACES[opts.trackId];
  const bass = Math.max(0, Math.min(1, opts.bassEnergy));
  const scale = W / 1280;

  // 1. Dark cosmos background or user-supplied artwork
  ctx.save();
  ctx.fillStyle = "#0d0d0f";
  ctx.fillRect(0, 0, W, H);

  if (opts.bgImage && opts.bgImage.complete && opts.bgImage.naturalWidth > 0) {
    const zoom = 1.02 + bass * 0.04;
    const sc = Math.max(W / opts.bgImage.naturalWidth, H / opts.bgImage.naturalHeight) * zoom;
    const dw = opts.bgImage.naturalWidth * sc;
    const dh = opts.bgImage.naturalHeight * sc;
    ctx.drawImage(opts.bgImage, (W - dw) / 2, (H - dh) / 2, dw, dh);
  } else {
    const bgGrad = ctx.createLinearGradient(0, 0, W, 0);
    bgGrad.addColorStop(0, hexToRgba(palette.leftColor, 0.28 + bass * 0.14));
    bgGrad.addColorStop(0.5, "#111116");
    bgGrad.addColorStop(1, hexToRgba(palette.rightColor, 0.28 + bass * 0.14));
    ctx.fillStyle = bgGrad;
    ctx.fillRect(0, 0, W, H);
  }
  ctx.restore();

  // 2. 64-point pixel-traced animated lightning
  if (trace) {
    const lCol = trace.leftColor ?? palette.leftColor;
    const rCol = trace.rightColor ?? palette.rightColor;
    const lCore = trace.leftCore ?? "#fdf5ff";
    const rCore = trace.rightCore ?? "#f0fbff";
    const pSurge = (opts.clockSec * 1.15) % 1;
    const bSurge = (opts.clockSec * 1.15 + 0.5) % 1;

    drawTraceBolt(ctx, trace.purple, W, H, lCol, lCore, bass, pSurge);
    drawTraceBolt(ctx, trace.blue, W, H, rCol, rCore, bass, bSurge);

    // Clash focal flare
    const fx = trace.clash[0] * W;
    const fy = trace.clash[1] * H;
    const r = (42 + bass * 58) * scale;
    const flare = ctx.createRadialGradient(fx, fy, 0, fx, fy, r);
    flare.addColorStop(0, `rgba(255,255,255,${0.55 + bass * 0.4})`);
    flare.addColorStop(0.35, hexToRgba(palette.centerColor, 0.45 + bass * 0.3));
    flare.addColorStop(1, "rgba(0,0,0,0)");
    ctx.fillStyle = flare;
    ctx.fillRect(fx - r, fy - r, r * 2, r * 2);
  }

  // 3. Lower vignette for high-contrast lower-third lyrics
  const vig = ctx.createLinearGradient(0, H * 0.52, 0, H);
  vig.addColorStop(0, "rgba(0,0,0,0)");
  vig.addColorStop(0.6, "rgba(10,10,14,0.62)");
  vig.addColorStop(1, "rgba(6,6,8,0.92)");
  ctx.fillStyle = vig;
  ctx.fillRect(0, H * 0.52, W, H * 0.48);

  // 4. Optional title overlay (for thumbnail exports)
  if (opts.titleOverlay) {
    ctx.save();
    ctx.font = `800 ${Math.round(44 * scale)}px Montserrat, Inter, sans-serif`;
    ctx.textAlign = "center";
    ctx.textBaseline = "middle";
    ctx.fillStyle = "#f4f4f5";
    ctx.shadowColor = "rgba(0,0,0,0.85)";
    ctx.shadowBlur = 16 * scale;
    ctx.fillText(opts.titleOverlay, W / 2, H * 0.16, W * 0.88);
    ctx.restore();
  }

  // 5. Lowered & centered lower-third lyric typography (88% default)
  const active = findActiveLyric(opts.lyrics, opts.currentTime);
  if (!active) return;

  const { cue, nextTime } = active;
  const elapsed = Math.max(0, opts.currentTime - cue.time);
  const fadeIn = Math.min(1, elapsed / 0.22);
  const remaining = Math.max(0, nextTime - opts.currentTime);
  const fadeOut = remaining < 0.2 ? remaining / 0.2 : 1;
  const alpha = Math.max(0, Math.min(1, fadeIn * fadeOut));

  const yPos = H * (Math.max(50, Math.min(95, opts.lyricY)) / 100);
  const fontSize = Math.round((cue.chorus ? 44 : 36) * scale);

  ctx.save();
  ctx.globalAlpha = alpha;
  ctx.font = `${cue.chorus ? 700 : 600} ${fontSize}px ${palette.fontFamily}`;
  ctx.textBaseline = "middle";
  ctx.lineJoin = "round";
  ctx.lineWidth = Math.max(2, 3 * scale);
  ctx.strokeStyle = "rgba(10,10,14,0.82)";

  if (cue.align === "split" && cue.text.includes("|")) {
    const [leftText, rightText] = cue.text.split("|").map((s) => s.trim());
    ctx.textAlign = "center";
    ctx.fillStyle = palette.leftColor;
    ctx.strokeText(leftText, W * 0.28, yPos, W * 0.42);
    ctx.fillText(leftText, W * 0.28, yPos, W * 0.42);
    ctx.fillStyle = palette.rightColor;
    ctx.strokeText(rightText, W * 0.72, yPos, W * 0.42);
    ctx.fillText(rightText, W * 0.72, yPos, W * 0.42);
  } else {
    ctx.textAlign = cue.align === "left" ? "left" : cue.align === "right" ? "right" : "center";
    const xPos = cue.align === "left" ? W * 0.08 : cue.align === "right" ? W * 0.92 : W * 0.5;
    if (cue.chorus) {
      ctx.shadowColor = hexToRgba(palette.chorusGlow, 0.85);
      ctx.shadowBlur = 22 * scale;
    } else {
      ctx.shadowColor = "rgba(0,0,0,0.85)";
      ctx.shadowBlur = 12 * scale;
    }
    ctx.fillStyle = "#f4f4f5";
    ctx.strokeText(cue.text, xPos, yPos, W * 0.86);
    ctx.fillText(cue.text, xPos, yPos, W * 0.86);
  }
  ctx.restore();
}
