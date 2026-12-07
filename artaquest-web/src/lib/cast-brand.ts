import { SAFE } from "../generated/arta/rig/arta";

/**
 * ARTACAST'S LOOK, AS CODE — one place for the palette, the type, the wordmark and the orbit mark, shared by
 * the live/recorded frame (lib/episode-frame.ts), the thumbnail drawn at Stop, and the channel art
 * (scripts/artacast-brand). Pure Canvas 2D; no React, no DOM beyond the context it is handed.
 *
 * The look is the site's Orbit v2 brand (index.css, theme assets/brand/README.md, 2026-12-04): Yang
 * orange #FFA642 (the why), Yin blue #42A6FF (the how), Rare purple #A642FF only for awards and
 * milestones (≤5% of any surface), on the neutral dark-grey cosmos; Montserrat display, Inter body;
 * soft geometry; the orbital motif.
 *
 * ArtaCast carries NO mascot figure. That is a deliberate departure from artalife ARTA.md (Arta in
 * every composition), decided by Arta on 2026-12-07: the show's mark is the abstract orbit mark
 * below. ARTA.md's motion ceiling still applies to everything that moves here: nothing moves more
 * than min(640 px/s·dt, 12 px) per painted frame, and nothing flashes faster than 2 Hz.
 */

// ── palette (Orbit v2) ─────────────────────────────────────────────────────────────────────────
export const C = {
  space1: "#0D0D0F", space2: "#161619", space3: "#202024", line: "#2A2A31",
  ink1: "#F4F4F5", ink2: "#A6A8B0", ink3: "#8B8E98",
  yang: "#FFA642", yin: "#42A6FF", rare: "#A642FF",
  yangInk: "#FFB866", yinInk: "#6EB9FF", rareInk: "#D19EFF", rareLight: "#C685FF",
  /** a plate laid over a picture: space-2 at 92% (round 1 — reads as the site's raised panel) */
  plate: "rgba(22,22,25,0.92)",
} as const;
export const DISPLAY = 'Montserrat, "Helvetica Neue", Arial, sans-serif';
export const BODY = 'Inter, "Helvetica Neue", Arial, sans-serif';

/** The site's canvas: the cosmos with the two faint brand glows index.css paints behind <body>.
 *  With the glows it is painted ONCE per size and then copied: the two full-frame radial gradients
 *  were the single most expensive thing in a live frame (≈ 6 of 10.6 ms per 1080p frame on a
 *  software-rendered canvas, measured in Chrome), and the background never changes. Same pixels. */
export function cosmos(ctx: CanvasRenderingContext2D, w: number, h: number, glows = true): void {
  const bg = glows ? cosmosLayer(w, h) : null;
  if (bg) { ctx.drawImage(bg, 0, 0, w, h); return; }
  paintCosmos(ctx, w, h, glows);
}

const cosmosCache = new Map<string, HTMLCanvasElement | OffscreenCanvas>();

/** The painted cosmos (with glows) at w×h, cached (a few sizes at most: the frame, the thumbnail,
 *  the banner). Null where no canvas can be made (then the caller paints directly). */
export function cosmosLayer(w: number, h: number): HTMLCanvasElement | OffscreenCanvas | null {
  const key = `${w}x${h}`;
  const hit = cosmosCache.get(key);
  if (hit) return hit;
  let c: HTMLCanvasElement | OffscreenCanvas | null = null;
  try {
    if (typeof OffscreenCanvas === "function") c = new OffscreenCanvas(w, h);
    else if (typeof document !== "undefined") { const e = document.createElement("canvas"); e.width = w; e.height = h; c = e; }
  } catch { c = null; }
  const cx = c?.getContext("2d") as CanvasRenderingContext2D | null | undefined;
  if (!c || !cx) return null;
  paintCosmos(cx, w, h, true);
  if (cosmosCache.size >= 4) cosmosCache.delete(cosmosCache.keys().next().value as string);
  cosmosCache.set(key, c);
  return c;
}

function paintCosmos(ctx: CanvasRenderingContext2D, w: number, h: number, glows: boolean): void {
  ctx.fillStyle = C.space1;
  ctx.fillRect(0, 0, w, h);
  if (!glows) return;
  const glow = (cx: number, cy: number, r: number, rgb: string, a: number) => {
    const g = ctx.createRadialGradient(cx, cy, 0, cx, cy, r);
    g.addColorStop(0, `rgba(${rgb},${a})`);
    g.addColorStop(1, `rgba(${rgb},0)`);
    ctx.fillStyle = g;
    ctx.fillRect(0, 0, w, h);
  };
  glow(w * 1.0, -h * 0.1, Math.max(w, h) * 0.8, "66,166,255", 0.08);
  glow(-w * 0.1, h * 1.1, Math.max(w, h) * 0.7, "255,166,66", 0.06);
}

export function roundRect(ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number, r: number) {
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.arcTo(x + w, y, x + w, y + h, r);
  ctx.arcTo(x + w, y + h, x, y + h, r);
  ctx.arcTo(x, y + h, x, y, r);
  ctx.arcTo(x, y, x + w, y, r);
  ctx.closePath();
}

/** "ArtaCast" the way the lockup sets "ArtaQuest": Arta in yang, the rest in yin, Montserrat 800.
 *  Returns the width drawn. `align` is where `x` sits. `tracking` is letter-spacing in em (the
 *  banner sets -0.02), `kern` pulls "Cast" towards "Arta" by that many em (the banner: 0.015, the
 *  a–C pair). Both default to 0, so the live frame's wordmark is unchanged. */
export function wordmark(ctx: CanvasRenderingContext2D, x: number, y: number, size: number, align: "left" | "center" | "right" = "left", tracking = 0, kern = 0): number {
  ctx.save();
  ctx.font = `800 ${size}px ${DISPLAY}`;
  ctx.textBaseline = "alphabetic";
  ctx.textAlign = "left";
  (ctx as unknown as { letterSpacing: string }).letterSpacing = `${(tracking * size).toFixed(2)}px`;
  const wa = ctx.measureText("Arta").width, wc = ctx.measureText("Cast").width;
  const w = wa + wc - kern * size;
  const x0 = align === "left" ? x : align === "center" ? x - w / 2 : x - w;
  ctx.fillStyle = C.yang; ctx.fillText("Arta", x0, y);
  ctx.fillStyle = C.yin; ctx.fillText("Cast", x0 + wa - kern * size, y);
  ctx.restore();
  return w;
}

/** The honour as an award, on the live lower-third: a tinted pill — Rare purple at 18% over the
 *  plate with a 1 px Rare border, white bold text, and purple ONLY on the star. The text sits on
 *  a near-black tint, so it reads at 11:1+ (a solid #A642FF pill with white text was 4.35:1, under
 *  AA, and pulled the eye off the guest's face). Returns the width; `y` is the pill's top. */
export function honourPill(ctx: CanvasRenderingContext2D, label: string, x: number, y: number, size: number): number {
  const t = label.trim().toUpperCase();
  if (!t) return 0;
  ctx.save();
  ctx.font = `800 ${size}px ${DISPLAY}`;
  ctx.textBaseline = "middle";
  ctx.textAlign = "left";
  const w = pillWidth(ctx, t, size), h = size * 1.6, padX = size * 0.78;
  ctx.fillStyle = "rgba(166,66,255,0.18)";
  roundRect(ctx, x, y, w, h, h / 2); ctx.fill();
  ctx.strokeStyle = C.rare; ctx.lineWidth = 1;
  roundRect(ctx, x + 0.5, y + 0.5, w - 1, h - 1, h / 2 - 0.5); ctx.stroke();
  star(ctx, x + padX + size * 0.3, y + h / 2, size * 0.36, C.rare);
  ctx.fillStyle = "#FFFFFF";
  ctx.fillText(t, x + padX + size * 0.9, y + h / 2 + size * 0.04);
  ctx.restore();
  return w;
}

/** The honour on the thumbnail, the SAME semantics as the stream frames' pill but built to survive
 *  168×94: a FILLED #3B1A5E badge with a 2.5 px Rare-purple border, white Montserrat 800 text
 *  (+0.06 em) and a 24 px Rare star, two words at most; padding 10/22, radius 10. Purple stays the
 *  rare accent and the Yang headline stays the thumbnail's one focal colour. `y` is the badge's
 *  top; returns its width and height. */
export function honourBadge(ctx: CanvasRenderingContext2D, label: string, x: number, y: number, size: number): { w: number; h: number } {
  const t = label.trim().toUpperCase().split(/\s+/).slice(0, 2).join(" ");
  if (!t) return { w: 0, h: 0 };
  ctx.save();
  ctx.font = `800 ${size}px ${DISPLAY}`;
  (ctx as unknown as { letterSpacing: string }).letterSpacing = `${(0.06 * size).toFixed(2)}px`;
  ctx.textBaseline = "alphabetic";
  ctx.textAlign = "left";
  const STAR = 24, padL = 22, gap = 14, padR = 22;
  const w = padL + STAR + gap + ctx.measureText(t).width + padR, h = 54;
  ctx.fillStyle = "#3B1A5E";
  roundRect(ctx, x, y, w, h, 10); ctx.fill();
  ctx.strokeStyle = C.rare; ctx.lineWidth = 2.5;
  roundRect(ctx, x + 1.25, y + 1.25, w - 2.5, h - 2.5, 9); ctx.stroke();
  star(ctx, x + padL + STAR / 2, y + h / 2, STAR / 2, C.rare);
  ctx.fillStyle = "#FFFFFF";
  ctx.fillText(t, x + padL + STAR + gap, y + h / 2 + size * 0.35);
  ctx.restore();
  return { w, h };
}

/** The width honourPill() will draw for `label` at `size` (measured in Montserrat 800). */
export function pillWidth(ctx: CanvasRenderingContext2D, label: string, size: number): number {
  ctx.save();
  ctx.font = `800 ${size}px ${DISPLAY}`;
  const w = ctx.measureText(label.trim().toUpperCase()).width + size * 0.78 * 2 + size * 0.9;
  ctx.restore();
  return w;
}

/** Wrap at the largest size in `sizes` that fits in `n` lines; the last size ellipsises. */
export function fitLines(ctx: CanvasRenderingContext2D, text: string, max: number, n: number, sizes: number[], font: (px: number) => string): { size: number; lines: string[] } {
  for (const px of sizes) {
    ctx.font = font(px);
    const l = wrap(ctx, text, max);
    if (l.length <= n && l.every((x) => ctx.measureText(x).width <= max)) return { size: px, lines: l };
  }
  const px = sizes[sizes.length - 1];
  ctx.font = font(px);
  return { size: px, lines: wrapN(ctx, text, max, n) };
}

/** The four-pointed orbital star of the ArtaQuest mark (brand-kit STAR_D), centred at cx,cy. */
export function star(ctx: CanvasRenderingContext2D, cx: number, cy: number, r: number, fill: string) {
  const k = r / 8.2;
  const pts = [[0, -8.2], [2.5, -2.5], [8.2, 0], [2.5, 2.5], [0, 8.2], [-2.5, 2.5], [-8.2, 0], [-2.5, -2.5]];
  ctx.save();
  ctx.beginPath();
  pts.forEach(([px, py], i) => (i ? ctx.lineTo(cx + px * k, cy + py * k) : ctx.moveTo(cx + px * k, cy + py * k)));
  ctx.closePath();
  ctx.fillStyle = fill; ctx.fill();
  ctx.restore();
}

/** Greedy word wrap at a pixel width in the current font; a word wider than the line stands alone. */
export function wrap(ctx: CanvasRenderingContext2D, text: string, max: number): string[] {
  const words = (text || "").split(/\s+/).filter(Boolean);
  const lines: string[] = [];
  let cur = "";
  for (const w of words) {
    const t = cur ? `${cur} ${w}` : w;
    if (ctx.measureText(t).width <= max || !cur) cur = t;
    else { lines.push(cur); cur = w; }
  }
  if (cur) lines.push(cur);
  return lines;
}

/** Wrap into at most `n` lines; the last one carries an ellipsis if text was left over. */
export function wrapN(ctx: CanvasRenderingContext2D, text: string, max: number, n: number): string[] {
  const all = wrap(ctx, text, max);
  if (all.length <= n) return all;
  const out = all.slice(0, n);
  let last = out[n - 1];
  while (last && ctx.measureText(last + "…").width > max) last = last.replace(/\s*\S+$/, "");
  out[n - 1] = (last || out[n - 1]) + "…";
  return out;
}

// ── the orbit mark ──────────────────────────────────────────────────────────────────────────────

/** The gap between the star and the ring's two caps, as a fraction of the radius R. */
const STARPAD = 0.095;

/** The orbit mark's geometry, as fractions of its radius R (half its overall width): a Yin ring
 *  broken by a gap at 45° (top-right), a solid Yang core, and the Rare star sitting in the gap.
 *  Heavy on purpose — the ring stroke is 0.27 R so the mark still reads as a ring at 36 px. The
 *  star is 28% smaller than round 4's (0.3 → 0.217: the mark grew 16% and the star 15% smaller in
 *  absolute size), its gap to the ring caps 8 px wider (round 6). */
export const MARK = { ring: 0.68, stroke: 0.27, core: 0.34, star: 0.217, starAt: -Math.PI / 4, starPad: STARPAD } as const;

/** Draw the orbit mark centred at (cx, cy), `d` px across (ring, core and star all fit in d×d).
 *  `starNudge` moves the star by that many px (the avatar's optical correction; default none). */
export function orbitMark(ctx: CanvasRenderingContext2D, cx: number, cy: number, d: number, starNudge: readonly [number, number] = [0, 0]): void {
  const R = d / 2, M = MARK;
  const r = M.ring * R, sw = M.stroke * R, sr = M.star * R;
  // the star centre is pushed out along the gap so its tips reach the mark's edge, not past it
  const sd = R - sr;
  const gap = 2 * Math.asin(Math.min(1, (sr + M.starPad * R) / (2 * r))) + (sw / 2) / r;
  ctx.save();
  ctx.lineCap = "round";
  ctx.lineWidth = sw;
  ctx.strokeStyle = C.yin;
  ctx.beginPath(); ctx.arc(cx, cy, r, M.starAt + gap, M.starAt + Math.PI * 2 - gap); ctx.stroke();
  ctx.fillStyle = C.yang;
  ctx.beginPath(); ctx.arc(cx, cy, M.core * R, 0, Math.PI * 2); ctx.fill();
  ctx.restore();
  star(ctx, cx + sd * Math.cos(M.starAt) + starNudge[0], cy + sd * Math.sin(M.starAt) + starNudge[1], sr, C.rare);
}

// ── motion, held to the ceiling ─────────────────────────────────────────────────────────────────

/** The per-painted-frame motion budget in px (ARTA.md §3): computed once per PAINTED frame. */
export const motionBudget = (dt: number) => Math.min(SAFE.MAX_PX_PER_SEC * dt, SAFE.MAX_PX_PER_FRAME);

/**
 * Ease a 0..1 reveal (a lower-third, the question plate) toward its target. It eases like a
 * gesture (k = 11) but the plate's `travel` px of slide is held to the motion budget, and opacity
 * may change by at most dt/0.25 per frame — so an on/off/on cycle takes ≥ 0.5 s, i.e. ≤ 2 Hz
 * however fast the host toggles.
 */
export function revealStep(cur: number, target: number, dt: number, travel = 24): number {
  if (dt <= 0) return cur;
  let d = (target - cur) * (1 - Math.exp(-11 * dt));
  const cap = Math.min(travel > 0 ? motionBudget(dt) / travel : Infinity, dt / 0.25);
  if (Math.abs(d) > cap) d = Math.sign(d) * cap;
  const next = cur + d;
  return Math.abs(target - next) < 0.002 ? target : next;
}

/**
 * The segment cue: when the card's segment changes (today's topic appears, or a new question goes
 * on air), its left accent bar glows ONCE — up over 0.4 s, back down over 1.2 s — and then rests.
 * That is the cue the mascot's aim used to give. One rise and one fall per new cue, so it cannot
 * flash faster than 2 Hz however often the host switches; reduced motion = no pulse.
 */
export class CuePulse {
  private cue = "";
  private since = Infinity;
  private level = 0;
  private readonly reduced: boolean;
  constructor(reduced = false) { this.reduced = reduced; }
  static readonly RISE = 0.4;
  static readonly FALL = 1.2;
  /** Advance by `dt` seconds with the card's current segment key; returns the glow, 0..1. */
  step(dt: number, cue: string): number {
    if (cue !== this.cue) { this.cue = cue; this.since = cue ? 0 : Infinity; }
    else this.since += Math.max(0, dt);
    const t = this.since, R = CuePulse.RISE, F = CuePulse.FALL;
    let env = 0;
    if (!this.reduced && Number.isFinite(t)) {
      if (t < R) { const u = t / R; env = u * u * (3 - 2 * u); }
      else if (t < R + F) { const u = 1 - (t - R) / F; env = u * u * (3 - 2 * u); }
    }
    // the glow itself never changes faster than 4/s, so a cue that restarts mid-pulse eases on
    // from where it is instead of jumping — the 2 Hz flash ceiling holds however fast cues come
    const cap = 4 * Math.max(0, dt);
    this.level += Math.max(-cap, Math.min(cap, env - this.level));
    return this.level;
  }
}

/** How far the mark's ink reaches from its centre, in px, for a mark `d` across: the ring's outer
 *  edge or the star's far tip, whichever is greater. The avatar's circle crop must stay outside it. */
export function markReach(d: number): number {
  const R = d / 2, M = MARK, sr = M.star * R, sd = R - sr;
  const cx = sd * Math.cos(M.starAt), cy = sd * Math.sin(M.starAt);
  const tip = Math.max(Math.hypot(cx + sr, cy), Math.hypot(cx - sr, cy), Math.hypot(cx, cy + sr), Math.hypot(cx, cy - sr));
  return Math.max((M.ring + M.stroke / 2) * R, tip);
}
