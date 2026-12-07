import { RIG, SAFE, footDrop, point, skeleton, stand, type Pose } from "../generated/arta/rig/arta";

/**
 * ARTACAST'S LOOK, AS CODE — one place for the palette, the type, the wordmark and Arta, shared by
 * the live/recorded frame (lib/episode-frame.ts), the thumbnail drawn at Stop, and the channel art
 * (scripts/artacast-brand). Pure Canvas 2D; no React, no DOM beyond the context it is handed.
 *
 * The rules come from two places, and the newer one wins where they differ:
 *   • the site's Orbit v2 brand (index.css, theme assets/brand/README.md, 2026-12-04): Yang orange
 *     #FFA642 (the why), Yin blue #42A6FF (the how), Rare purple #A642FF only for awards and
 *     milestones (≤5% of any surface), on the neutral dark-grey cosmos; Montserrat display, Inter
 *     body; soft geometry; the orbital motif.
 *   • artalife ARTA.md, the mascot's guide: Arta is a FACELESS stick figure in the site's gold
 *     (`--color-arta`), anything it wields is blue (`--color-arta-tool`); it never blocks, its feet
 *     are on a visible border, it points at what matters and fires a SHORT arrow; and nothing drawn
 *     moves more than min(640 px/s·dt, 12 px) per painted frame or flashes faster than 2 Hz.
 *
 * Arta is drawn from the vendored rig (`skeleton()` over the pose library) — never hand-drawn.
 */

// ── palette (Orbit v2) ─────────────────────────────────────────────────────────────────────────
export const C = {
  space1: "#0D0D0F", space2: "#161619", space3: "#202024", line: "#2A2A31",
  ink1: "#F4F4F5", ink2: "#A6A8B0", ink3: "#8B8E98",
  yang: "#FFA642", yin: "#42A6FF", rare: "#A642FF",
  yangInk: "#FFB866", yinInk: "#6EB9FF", rareInk: "#D19EFF", rareLight: "#C685FF",
  /** Arta's line and its tools (index.css --color-arta / --color-arta-tool). */
  arta: "#FFA642", artaTool: "#7AC2FF",
  /** a plate laid over a picture: space-2 at 92% (round 1 — reads as the site's raised panel) */
  plate: "rgba(22,22,25,0.92)",
} as const;
export const DISPLAY = 'Montserrat, "Helvetica Neue", Arial, sans-serif';
export const BODY = 'Inter, "Helvetica Neue", Arial, sans-serif';

/** The site's canvas: the cosmos with the two faint brand glows index.css paints behind <body>. */
export function cosmos(ctx: CanvasRenderingContext2D, w: number, h: number): void {
  ctx.fillStyle = C.space1;
  ctx.fillRect(0, 0, w, h);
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
 *  Returns the width drawn. `align` is where `x` sits. */
export function wordmark(ctx: CanvasRenderingContext2D, x: number, y: number, size: number, align: "left" | "center" | "right" = "left"): number {
  ctx.save();
  ctx.font = `800 ${size}px ${DISPLAY}`;
  ctx.textBaseline = "alphabetic";
  ctx.textAlign = "left";
  const wa = ctx.measureText("Arta").width, wc = ctx.measureText("Cast").width;
  const w = wa + wc;
  const x0 = align === "left" ? x : align === "center" ? x - w / 2 : x - w;
  ctx.fillStyle = C.yang; ctx.fillText("Arta", x0, y);
  ctx.fillStyle = C.yin; ctx.fillText("Cast", x0 + wa, y);
  ctx.restore();
  return w;
}

/** The honour as an award: a SOLID Rare-purple pill with white bold text and the mark's star.
 *  White on #A642FF is ~4.3:1 — above the 3:1 WCAG floor for large/bold text, and the pill is only
 *  ever set bold at ≥ 22 px. Solid so it holds its contrast over a moving picture. Returns the width;
 *  `y` is the pill's top. */
export function honourPill(ctx: CanvasRenderingContext2D, label: string, x: number, y: number, size: number): number {
  const t = label.trim().toUpperCase();
  if (!t) return 0;
  ctx.save();
  ctx.font = `800 ${size}px ${DISPLAY}`;
  ctx.textBaseline = "middle";
  ctx.textAlign = "left";
  const w = pillWidth(ctx, t, size), h = size * 1.75, padX = size * 0.7;
  ctx.fillStyle = C.rare;
  roundRect(ctx, x, y, w, h, h / 2); ctx.fill();
  star(ctx, x + padX + size * 0.3, y + h / 2, size * 0.36, "#FFFFFF");
  ctx.fillStyle = "#FFFFFF";
  ctx.fillText(t, x + padX + size * 0.9, y + h / 2 + size * 0.04);
  ctx.restore();
  return w;
}

/** The width honourPill() will draw for `label` at `size` (measured in Montserrat 800). */
export function pillWidth(ctx: CanvasRenderingContext2D, label: string, size: number): number {
  ctx.save();
  ctx.font = `800 ${size}px ${DISPLAY}`;
  const w = ctx.measureText(label.trim().toUpperCase()).width + size * 0.7 * 2 + size * 0.9;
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

// ── Arta ────────────────────────────────────────────────────────────────────────────────────────

/** Body weight relative to height: the mascot's 4.5 CSS px at its ~132 px figure (Arta.tsx). */
export const ARTA_WEIGHT = 4.5 / 132;
/** World units → pixels for a figure `height` px tall, crown to sole. */
export const artaScale = (height: number) => height / RIG.HEIGHT;

/** Where a pose's drawn joints are, in pixels, standing with its soles on `ground` and its hip at
 *  `x`. Read from the rig's own `skeleton()` so the geometry is the rig's, not a copy. */
export function artaJoints(pose: Pose, x: number, ground: number, height: number): number[] {
  const s = artaScale(height);
  const p = { ...pose, x: 0, y: -footDrop(pose) };
  const sk = skeleton(p);
  const out: number[] = [];
  for (const d of [sk.torso, sk.armL, sk.armR, sk.legL, sk.legR]) {
    const n = d.match(/-?\d+(?:\.\d+)?/g)?.map(Number) || [];
    for (let i = 0; i + 1 < n.length; i += 2) out.push(x + n[i] * s, ground + n[i + 1] * s);
  }
  out.push(x + sk.head.cx * s, ground + sk.head.cy * s);
  return out;
}

export type Arrow = { age: number; dir: number; reach: number };

/** The screen direction (radians from +x, y down) a forearm aimed at `deg` points, facing `f`. */
export const aimDir = (deg: number, f: number) => Math.atan2(Math.cos((deg * Math.PI) / 180), f * Math.sin((deg * Math.PI) / 180));

/**
 * Draw Arta: gold, round caps, no face, soles exactly on `ground`. `weight` multiplies the body
 * line (1 = the mascot's). An arrow, if given, is the rig's short shaft in flight: ease-out over
 * 0.5 s, fading out from 1.1 s, `dir` in radians from +x, `reach` in px.
 */
export function drawArta(ctx: CanvasRenderingContext2D, pose: Pose, x: number, ground: number, height: number, opts: { weight?: number; arrow?: Arrow | null; color?: string } = {}): void {
  const s = artaScale(height);
  const lw = height * ARTA_WEIGHT * (opts.weight ?? 1);
  const p = { ...pose, x: 0, y: -footDrop(pose) };
  const sk = skeleton(p);
  ctx.save();
  ctx.translate(x, ground);
  ctx.scale(s, s);
  ctx.lineCap = "round";
  ctx.lineJoin = "round";
  ctx.lineWidth = lw / s;
  ctx.strokeStyle = opts.color || C.arta;
  for (const d of [sk.torso, sk.armL, sk.legL, sk.armR, sk.legR]) ctx.stroke(new Path2D(d));
  ctx.beginPath(); ctx.arc(sk.head.cx, sk.head.cy, sk.head.r, 0, Math.PI * 2); ctx.stroke();
  ctx.restore();
  const a = opts.arrow;
  if (a && a.age >= 0 && a.age < 1.7) {
    const hx = x + sk.hand.x * s, hy = ground + sk.hand.y * s;
    const ux = Math.cos(a.dir), uy = Math.sin(a.dir);
    const shaft = Math.min(58 * s, a.reach * 0.4);
    const u = Math.min(1, a.age / 0.5);
    const t0 = 22 * s + Math.max(0, a.reach - shaft - 22 * s) * (u * (2 - u));
    const ax = hx + ux * t0, ay = hy + uy * t0, bx = ax + ux * shaft, by = ay + uy * shaft;
    const px = -uy, py = ux, b = 13 * s, w = 8 * s;
    const fade = Math.min(1, a.age / 0.12) * (1 - Math.max(0, Math.min(1, (a.age - 1.1) / 0.6)));
    ctx.save();
    ctx.globalAlpha *= 0.85 * fade;
    ctx.strokeStyle = C.artaTool;
    ctx.lineWidth = lw * (2.5 / 4.5);
    ctx.lineCap = "round"; ctx.lineJoin = "round";
    ctx.beginPath();
    ctx.moveTo(ax, ay); ctx.lineTo(bx, by);
    ctx.moveTo(bx - ux * b + px * w, by - uy * b + py * w); ctx.lineTo(bx, by); ctx.lineTo(bx - ux * b - px * w, by - uy * b - py * w);
    ctx.stroke();
    ctx.restore();
  }
}

/** A ledge for Arta to stand on — a visible border is the rule, never thin air. */
export function ledge(ctx: CanvasRenderingContext2D, x1: number, x2: number, y: number, width = 2, color: string = C.line) {
  ctx.save();
  ctx.strokeStyle = color; ctx.lineWidth = width; ctx.lineCap = "round";
  ctx.beginPath(); ctx.moveTo(x1, y); ctx.lineTo(x2, y); ctx.stroke();
  ctx.restore();
}

// ── motion, held to the ceiling ─────────────────────────────────────────────────────────────────

/** The per-painted-frame motion budget in px (ARTA.md §3): computed once per PAINTED frame. */
export const motionBudget = (dt: number) => Math.min(SAFE.MAX_PX_PER_SEC * dt, SAFE.MAX_PX_PER_FRAME);

/** The farthest an arrow may fly at `fps` and stay inside the ceiling: its ease-out flight
 *  t·(2−t) over 0.5 s peaks at 4·reach px/s on its first frame. */
export const arrowReachMax = (fps: number) => Math.min(SAFE.MAX_PX_PER_FRAME * fps, SAFE.MAX_PX_PER_SEC) * 0.5 / 2;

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

/** The rig's FOLLOW rates (shoulder leads, elbow trails, head last); legs are not dragged. */
const FOLLOW = { tilt: 0.7, shoulder: 0.85, elbow: 0.55 } as const;
const lerp = (a: number, b: number, u: number) => a + (b - a) * u;
function blendPose(a: Pose, b: Pose, u: number): Pose {
  const t = 1 - Math.pow(1 - u, FOLLOW.tilt), s = 1 - Math.pow(1 - u, FOLLOW.shoulder), e = 1 - Math.pow(1 - u, FOLLOW.elbow);
  return {
    x: lerp(a.x, b.x, u), y: lerp(a.y, b.y, u), lean: lerp(a.lean, b.lean, u), tilt: lerp(a.tilt, b.tilt, t),
    sq: lerp(a.sq, b.sq, u), bre: lerp(a.bre, b.bre, u), face: lerp(a.face, b.face, u),
    la: [lerp(a.la[0], b.la[0], s), lerp(a.la[1], b.la[1], e)], ra: [lerp(a.ra[0], b.ra[0], s), lerp(a.ra[1], b.ra[1], e)],
    ll: [lerp(a.ll[0], b.ll[0], u), lerp(a.ll[1], b.ll[1], u)], rl: [lerp(a.rl[0], b.rl[0], u), lerp(a.rl[1], b.rl[1], u)],
  };
}
const spread = (a: number[], b: number[]) => {
  let w = 0;
  for (let i = 0; i + 1 < a.length; i += 2) w = Math.max(w, Math.hypot(b[i] - a[i], b[i + 1] - a[i + 1]));
  return w;
};

/**
 * Arta on the episode frame. It stands on the lid of the plate under the windows and does one
 * thing: when the host puts an audience question on air it NOTICES (a 0.3 s reaction delay), aims
 * at the question for 2.6 s and fires one short arrow — the signature gesture, answering the
 * question the viewer already has. Otherwise it rests and breathes. It never moves for anything
 * else (it reacts, never interrupts), and every painted frame is held to the motion ceiling.
 */
export class ArtaDirector {
  pose: Pose = stand();
  t = 0;
  private lastQ = "";
  private aimAt = -1;
  /** the largest single-point move the last step painted, px — for the test, and for honesty */
  moved = 0;
  readonly height: number;
  readonly aimDeg: number;
  readonly reduced: boolean;
  /** which way Arta faces on its ledge: 1 = toward +x, −1 = toward −x (ARTA.md: exactly ±1) */
  readonly facing: 1 | -1;
  constructor(height: number, aimDeg = 72, reduced = false, facing: 1 | -1 = 1) {
    this.height = height; this.aimDeg = aimDeg; this.reduced = reduced; this.facing = facing;
    this.pose = { ...stand(), face: facing };
  }

  /** One PAINTED frame. Returns the pose to draw and the arrow, if one is in flight. */
  step(dt: number, question: string): { pose: Pose; arrow: Arrow | null; aiming: boolean } {
    dt = Math.max(0, Math.min(dt, 0.25));
    this.t += dt;
    const q = (question || "").trim();
    if (q && q !== this.lastQ) this.aimAt = this.t + 0.3;
    if (!q) this.aimAt = -1;
    this.lastQ = q;
    const since = this.aimAt >= 0 ? this.t - this.aimAt : -1;
    const aiming = since >= 0 && since < 2.6;
    // `face` scales every horizontal offset (the rig's turn), so the aim is posed facing +x and
    // then given the facing — never point(deg, −1), whose face stays 1 and would turn Arta.
    const want = aiming ? { ...point(this.aimDeg, 1), face: this.facing } : { ...stand(), face: this.facing };
    // A rest pose must still move: the breath lengthens the spine, never the legs.
    if (!aiming) want.bre = 1 + 0.012 * Math.sin(2 * Math.PI * 0.42 * this.t);
    if (this.reduced) { this.pose = want; this.moved = 0; }
    else {
      const before = artaJoints(this.pose, 0, 0, this.height);
      let u = 1 - Math.exp(-11 * dt);
      let next = blendPose(this.pose, want, u);
      const moved = spread(before, artaJoints(next, 0, 0, this.height));
      const budget = motionBudget(dt);
      if (moved > budget && moved > 0) {
        // The follow rates make displacement non-linear in u, so a single proportional scale can
        // overshoot by a few per cent: bisect for the largest u that fits the budget.
        let lo = 0, hi = u;
        for (let i = 0; i < 18; i++) {
          const mid = (lo + hi) / 2;
          if (spread(before, artaJoints(blendPose(this.pose, want, mid), 0, 0, this.height)) <= budget) lo = mid; else hi = mid;
        }
        u = lo; next = blendPose(this.pose, want, u);
      }
      this.moved = spread(before, artaJoints(next, 0, 0, this.height));
      this.pose = next;
    }
    const age = since - 0.25;
    const arrow = aiming && age >= 0 && age < 1.7 ? { age, dir: aimDir(this.aimDeg, this.facing), reach: 0 } : null;
    return { pose: this.pose, arrow, aiming };
  }
}

export { point, stand };
export type { Pose };
