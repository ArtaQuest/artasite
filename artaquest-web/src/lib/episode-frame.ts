import type { CastRow, CastSide } from "./api";
import { timelineRows } from "./cast-frame";
import { C, cosmos, fitLines, honourBadge, honourPill, orbitMark, pillWidth, wordmark, wrapN } from "./cast-brand";

/**
 * THE EPISODE FRAME, DRAWN ON A CANVAS — the YouTube kit's Main board (1920×1080) as pixels.
 *
 * components/cast/CastPreview.tsx draws the same board as DOM for the couple's live preview. This
 * is the same geometry drawn with Canvas 2D, because a canvas is the only thing a browser can turn
 * into a video track (`captureStream`) and hand to MediaRecorder. The two must agree: every number
 * here is the kit's — windows 912×513 at (32,18) and (976,18), the host 640×360 at (640,625), the
 * lower-third's 10px blue bar and two hugging black-80% plates, the two timelines on 6px rails at
 * the frame's outer edges with 64px rows, both lists on one top. No mark airs on the interview
 * frame. Two colours only. Pure: no React, no DOM beyond the canvas it is handed, so it can be
 * exercised in a test page with synthetic video.
 */

export const FRAME_W = 1920;
export const FRAME_H = 1080;

export type EpisodeSpec = {
  meet_id: number;
  host_id: number;
  a: CastSide & { uid: number };
  b: CastSide & { uid: number };
  married_y: number;
  title: string;
  /** 'academic' = the interview show (one guest + the host); absent/'couple' = the earlier format. */
  kind?: "academic" | "couple";
  guest?: { university: string; department: string; honor: string; level: string; topic: string; line: string };
  host_name?: string;
  request_id?: number;
  live_key?: string;
};

export const isAcademicSpec = (spec: EpisodeSpec) => spec.kind === "academic";

/** What the compositor is told each frame: which video element carries which window, and the
 *  chapter each timeline has reached. */
export type FrameInput = {
  a: CanvasImageSource | null;
  b: CanvasImageSource | null;
  host: CanvasImageSource | null;
  /** Index of the current row on each rail — the gold reaches this far, the cursor sits here. */
  cursorA: number;
  cursorB: number;
  /** Whose turn the story is on — that rail's current row is bright; the other's is merely reached. */
  active?: "a" | "b" | null;
  /** Lower-thirds shown or hidden (they come in on a guest's first words and leave later). */
  names: boolean;
  /** Academic show: the audience question the host has put ON AIR ('' = none). */
  question?: string;
  /** Academic show: how far the lower-thirds / the question have come in, 0..1 (cast-brand
   *  revealStep — eased, held to the motion ceiling). Absent = fully in/out per `names`/`question`. */
  namesK?: number;
  questionK?: number;
  /** Academic show: the card's accent-bar glow this frame, 0..1, from a CuePulse the caller steps
   *  once per frame with segmentCue() — the one-time cue when the segment changes. */
  pulse?: number;
  /** Academic show: who asked the question on air — the asker's display name from the Q&A
   *  (CastQuestion.name). Shown only when it is a real name; absent/empty hides the slot. */
  askedBy?: string;
};

const INK1 = "#F4F4F5", INK2 = "#A6A8B0", INK3 = "#8B8E98";
// Orbit v2: the neutral cosmos (index.css space-1 / space-3), not the old navy.
const SPACE = C.space1, WINDOW = C.space3, GOLD = C.yang, BLUE = C.yin;
const DISPLAY = 'Montserrat, "Helvetica Neue", Arial, sans-serif';
const BODY = 'Inter, "Helvetica Neue", Arial, sans-serif';

/** Ask the browser to have the two faces ready before the first frame is drawn — a frame drawn in
 *  a fallback face and re-drawn in Montserrat a second later is a visible flicker on the record. */
export async function warmFonts(): Promise<void> {
  const f = (document as unknown as { fonts?: { load: (s: string) => Promise<unknown> } }).fonts;
  if (!f) return;
  await Promise.all([
    f.load("800 60px Montserrat"), f.load("700 60px Montserrat"), f.load("700 32px Montserrat"), f.load("600 44px Inter"), f.load("500 28px Inter"),
  ]).catch(() => undefined);
}

function roundRect(ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number, r: number) {
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.arcTo(x + w, y, x + w, y + h, r);
  ctx.arcTo(x + w, y + h, x, y + h, r);
  ctx.arcTo(x, y + h, x, y, r);
  ctx.arcTo(x, y, x + w, y, r);
  ctx.closePath();
}

/** The natural size of whatever is being drawn, so a 4:3 camera can be COVER-fitted. */
function sizeOf(src: CanvasImageSource): [number, number] {
  const v = src as HTMLVideoElement;
  if (typeof v.videoWidth === "number" && v.videoWidth > 0) return [v.videoWidth, v.videoHeight];
  const c = src as HTMLCanvasElement;
  if (typeof c.width === "number" && c.width > 0) return [c.width, c.height];
  const i = src as HTMLImageElement;
  return [i.naturalWidth || 16, i.naturalHeight || 9];
}

/** The kit's placeholder bust, for a window whose feed has not arrived. */
function bust(ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number) {
  const s = w / 912;
  ctx.save();
  ctx.translate(x, y);
  ctx.scale(s, s * (h / w) / (513 / 912));
  ctx.fillStyle = INK3;
  ctx.globalAlpha = 0.25;
  ctx.beginPath(); ctx.ellipse(456, 235, 105, 140, 0, 0, Math.PI * 2); ctx.fill();
  ctx.beginPath();
  ctx.moveTo(416, 360); ctx.lineTo(496, 360); ctx.lineTo(496, 410);
  ctx.bezierCurveTo(540, 450, 760, 470, 820, 513); ctx.lineTo(92, 513);
  ctx.bezierCurveTo(152, 470, 372, 450, 416, 410); ctx.closePath(); ctx.fill();
  ctx.restore();
}

/** One window: rounded, clipped, the feed COVER-fitted (a 16:9 feed fills it exactly, which is
 *  the kit's "no crop"; a phone held upright is centred and cropped rather than letterboxed). */
function window_(ctx: CanvasRenderingContext2D, src: CanvasImageSource | null, x: number, y: number, w: number, h: number) {
  ctx.save();
  roundRect(ctx, x, y, w, h, 16);
  ctx.clip();
  ctx.fillStyle = WINDOW;
  ctx.fillRect(x, y, w, h);
  if (src) {
    const [sw, sh] = sizeOf(src);
    const s = Math.max(w / sw, h / sh);
    const dw = sw * s, dh = sh * s;
    try { ctx.drawImage(src, x + (w - dw) / 2, y + (h - dh) / 2, dw, dh); } catch { bust(ctx, x, y, w, h); }
  } else {
    bust(ctx, x, y, w, h);
  }
  ctx.restore();
}

/** Greedy word wrap at a pixel width; a single word wider than the line stands alone. */
function wrap(ctx: CanvasRenderingContext2D, text: string, max: number): string[] {
  const words = text.split(/\s+/).filter(Boolean);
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

/**
 * The lower-third, flush to a window's bottom-left. The name is set at 60/64 on one line when it
 * fits the 858px maximum, else at 48/52 and wrapped; the subtitle is one line at 44/48 and is
 * clipped rather than wrapped (the couple is told it is one line). Both plates hug their text.
 */
function lowerThird(ctx: CanvasRenderingContext2D, side: CastSide, wx: number, wy: number, ww: number, wh: number) {
  const name = (side.name || "").trim();
  if (!name) return;
  const sub = (side.subtitle || "").trim();
  const MAX = 858;
  ctx.font = `700 60px ${DISPLAY}`;
  let size = 60, lh = 64;
  let lines = [name];
  if (ctx.measureText(name).width > MAX) {
    size = 48; lh = 52;
    ctx.font = `700 48px ${DISPLAY}`;
    lines = wrap(ctx, name, MAX);
  }
  const nameW = Math.max(...lines.map((l) => ctx.measureText(l).width));
  const nameH = 10 + lines.length * lh + 10;
  ctx.font = `600 44px ${BODY}`;
  const subW = sub ? Math.min(ctx.measureText(sub).width, ww - 10 - 44) : 0;
  const subH = sub ? 6 + 48 + 6 : 0;
  const gap = sub ? 6 : 0;
  const total = nameH + gap + subH;
  const left = wx, bottom = wy + wh;
  // the bar, full height through the gap
  ctx.fillStyle = BLUE;
  ctx.fillRect(left, bottom - total, 10, total);
  // name plate
  ctx.fillStyle = "rgba(0,0,0,0.80)";
  ctx.fillRect(left + 10, bottom - total, 20 + nameW + 24, nameH);
  ctx.fillStyle = INK1;
  ctx.font = `700 ${size}px ${DISPLAY}`;
  ctx.textBaseline = "alphabetic";
  ctx.textAlign = "left";
  lines.forEach((l, i) => ctx.fillText(l, left + 10 + 20, bottom - total + 10 + lh * i + lh * 0.78));
  if (sub) {
    const top = bottom - subH;
    ctx.fillStyle = "rgba(0,0,0,0.80)";
    ctx.fillRect(left + 10, top, 20 + subW + 24, subH);
    ctx.save();
    ctx.beginPath(); ctx.rect(left + 10, top, 20 + subW + 24, subH); ctx.clip();
    ctx.fillStyle = INK1;
    ctx.font = `600 44px ${BODY}`;
    ctx.fillText(sub, left + 10 + 20, top + 6 + 48 * 0.76);
    ctx.restore();
  }
}

/** One spouse's timeline: his reads left to right from the left rail, hers right to left from
 *  the right rail. The rail is gold as far as the cursor, ink-3 ahead; the cursor's tick is 34. */
function timeline(ctx: CanvasRenderingContext2D, rows: CastRow[], right: boolean, top: number, cursor: number, active: boolean) {
  const n = rows.length;
  if (!n) return;
  const x0 = right ? 1312 : 32;
  const railX = right ? x0 + 576 - 9 - 6 : x0 + 9;
  // The cursor may sit BETWEEN rows while it slides: the gold rail follows it exactly, the ticks
  // and the ink change over at the halfway point. Below zero the rail has not been reached yet.
  const cur = Math.max(-1, Math.min(n - 1, cursor));
  const at = Math.round(cur);
  ctx.fillStyle = INK3;
  ctx.fillRect(railX, top + 32, 6, Math.max(0, (n - 1) * 64));
  ctx.fillStyle = GOLD;
  ctx.fillRect(railX, top + 32, 6, Math.max(0, cur) * 64);
  rows.forEach((r, i) => {
    const y = top + i * 64;
    const past = i < at, now = i === at;
    const tickW = now && active ? 34 : 24;
    ctx.fillStyle = i <= at ? GOLD : INK3;
    ctx.fillRect(right ? x0 + 576 - tickW : x0, y + 29, tickW, 6);
    const color = now ? (active ? INK1 : INK2) : past ? INK2 : INK3;
    ctx.fillStyle = color;
    ctx.textBaseline = "middle";
    ctx.font = `700 32px ${DISPLAY}`;
    const yearW = ctx.measureText(String(r.y)).width;
    ctx.font = `500 28px ${BODY}`;
    const labW = ctx.measureText(r.l).width;
    if (!right) {
      ctx.textAlign = "left";
      ctx.font = `700 32px ${DISPLAY}`; ctx.fillText(String(r.y), x0 + 40, y + 32);
      ctx.font = `500 28px ${BODY}`; ctx.fillText(r.l, x0 + 40 + yearW + 16, y + 32);
    } else {
      ctx.textAlign = "right";
      ctx.font = `700 32px ${DISPLAY}`; ctx.fillText(String(r.y), x0 + 576 - 40, y + 32);
      ctx.font = `500 28px ${BODY}`; ctx.fillText(r.l, x0 + 576 - 40 - yearW - 16, y + 32);
      void labW;
    }
  });
}

/** The rows each rail shows, and where their shared top sits — computed once per spec. */
export function episodeRows(spec: EpisodeSpec): { a: CastRow[]; b: CastRow[]; top: number } {
  const a = timelineRows(spec.a, spec.married_y);
  const b = timelineRows(spec.b, spec.married_y);
  const most = Math.max(a.length, b.length, 1);
  return { a, b, top: Math.round(549 + (513 - most * 64) / 2) };
}


/** The academic frame's geometry, exported for the test and the channel-art renderer (Orbit v2,
 *  final pass). A 96 px header (content centred on y=48); two 904×580 camera windows on 44 px
 *  outer margins with a 24 px gutter at y 112–692 (a 16:9 feed is cover-cropped about 12% off its
 *  sides — faces are central); ONE 200 px card at y 716–916, 44 px above y=960 where YouTube's
 *  player controls (the bottom 120 px) begin. */
export const ACADEMIC = {
  /** header band, its baseline, then the two windows */
  band: { y0: 0, y1: 96 }, head: 66, top: 112, win: { w: 904, h: 580, xa: 44, xb: 972 },
  /** the card under the windows: 200 tall, fixed, space-2 with a 1 px space-3 border */
  plate: { x: 44, y: 716, w: FRAME_W - 88, h: 200 },
  /** the card's text column: the accent bar sits 12 px in, 4 px wide; the text starts 48 px in */
  text: 44 + 48, pad: 32, limit: 960,
  /** the card's accent bar: an inset rounded pill (4 px wide, radius 999, 12 px from the left and
   *  16 px from the top and bottom, so the card's corner radius never pinches it) — Yang for
   *  today's topic, Yin for an audience question. The segment cue widens it by `pulse` px at its
   *  peak, once (CuePulse) — never a glow behind the text. */
  accent: { w: 4, pulse: 6, inX: 12, inY: 16, topic: C.yang, question: C.yin },
  /** the card's type: the label, the topic headline, the question (Montserrat Bold 46, ≤ 2 lines
   *  within 1580 px), and the asker */
  type: { label: 24, topic: [52, 48], topic2: [44, 40, 36], question: 46, questionMax: 1580, asker: 22, askerInk: "#B8B8C2", icon: 28 },
  /** the orbit mark beside the wordmark in the top bar */
  mark: { d: 48 },
  /** the lower-third pill, inside its window: it hugs its content (24 px right padding), is about
   *  88 px tall, and sits 16 px from the window's bottom-left. Its accent bar is an inset rounded
   *  pill like the card's. A 12 px backdrop blur and a 12% white hairline. */
  pill: { r: 10, inset: 16, padT: 10, padR: 24, padB: 10, padL: 28, bar: { w: 4, inX: 12, inY: 16 }, name: 32, role: 24, honour: 18, blur: 12, fill: "rgba(13,13,15,0.74)", edge: "rgba(255,255,255,0.12)", roleInk: "#D4D4D8", guest: C.yang, host: C.yin },
  /** the header: the URL and the show's line, both #B8B8C2 */
  urlInk: "#B8B8C2", uniInk: "#B8B8C2",
} as const;

/** The header's show line. The university is the guest's own, and ArtaCast is not Bilkent's: the
 *  line names the pool the guests come from — "Bilkent Honor & High Honor" — and never "Bilkent
 *  University" alone, which would read as an official affiliation. '' with no university. */
export function showLine(g: EpisodeSpec["guest"]): string {
  const uni = (g?.university || "").replace(/ University$/i, "").trim();
  return uni ? `${uni} Honor & High Honor` : "";
}

/** The card's segment key: the question on air, else today's topic. A change of it is a new
 *  segment, so the accent bar pulses once (CuePulse) — it never loops. */
export function segmentCue(question: string, topic: string): string {
  const q = (question || "").trim();
  if (q) return `q:${q}`;
  const t = (topic || "").trim();
  return t ? `t:${t}` : "";
}

/** Re-draw the camera picture behind a lower-third, blurred 12 px, so the pill is frosted glass
 *  instead of a dark patch. Only the pill's own rectangle (plus the blur's reach) is sampled from
 *  the source, so the cost is the pill's size, not the window's. A browser without canvas
 *  `filter` (older Safari) simply skips it and the pill's translucent fill stands alone. */
function blurBehind(ctx: CanvasRenderingContext2D, src: CanvasImageSource | null, wx: number, wy: number, ww: number, wh: number, x: number, y: number, w: number, h: number, r: number): void {
  if (!src) return;
  const [sw, sh] = sizeOf(src);
  const s = Math.max(ww / sw, wh / sh), dw = sw * s, dh = sh * s;
  const ox = wx + (ww - dw) / 2, oy = wy + (wh - dh) / 2, m = 24;
  const x0 = Math.max(wx, x - m), y0 = Math.max(wy, y - m), x1 = Math.min(wx + ww, x + w + m), y1 = Math.min(wy + wh, y + h + m);
  ctx.save();
  roundRect(ctx, x, y, w, h, r); ctx.clip();
  ctx.filter = `blur(${ACADEMIC.pill.blur}px)`;
  try { ctx.drawImage(src, (x0 - ox) / s, (y0 - oy) / s, (x1 - x0) / s, (y1 - y0) / s, x0, y0, x1 - x0, y1 - y0); } catch { /* a feed not ready: the fill alone */ }
  ctx.restore();
}

/** The academic lower-third: ONE rounded pill per speaker that hugs its content (r 10, near-black 74%
 *  over a 12 px blur of the picture, a 1 px 12% white hairline, 24 px right padding, about 88 px
 *  tall) 16 px from its window's bottom-left, with an inset rounded accent bar — Yang for the guest,
 *  Yin for the host — the name in Montserrat Bold 32 over the role in Inter Medium 24, which
 *  carries the honour as a tinted pill (18 px text) beside the department. `k` (0..1) slides it up
 *  24 px and fades it in. */
function academicLowerThird(ctx: CanvasRenderingContext2D, src: CanvasImageSource | null, name: string, sub: string, honour: string, bar: string, wx: number, wy: number, ww: number, wh: number, k: number) {
  name = (name || "").trim();
  if (!name || k <= 0) return;
  const P = ACADEMIC.pill;
  ctx.save();
  ctx.globalAlpha = k;
  const dy = (1 - k) * 24;
  const MAX = ww - 2 * P.inset - P.padL - P.padR;
  ctx.font = `700 ${P.name}px ${DISPLAY}`;
  let size: number = P.name, lh = 36;
  let lines = [name];
  if (ctx.measureText(name).width > MAX) { size = 28; lh = 32; ctx.font = `700 28px ${DISPLAY}`; lines = wrapN(ctx, name, MAX, 2); }
  const nameW = Math.max(...lines.map((l) => ctx.measureText(l).width));
  sub = (sub || "").trim();
  const PILL = P.honour, pillH = PILL * 1.6;
  const pillW = honour ? pillWidth(ctx, honour, PILL) : 0;
  ctx.font = `500 ${P.role}px ${BODY}`;
  const subMax = Math.max(0, MAX - (pillW ? pillW + 16 : 0));
  const subW = sub ? Math.min(ctx.measureText(sub).width, subMax) : 0;
  const roleH = sub || honour ? 30 : 0;
  const contentH = lines.length * lh + (roleH ? 2 + roleH : 0);
  const contentW = Math.max(nameW, subW + (sub && honour ? 16 : 0) + pillW);
  const boxH = P.padT + contentH + P.padB, boxW = P.padL + contentW + P.padR;
  const x = wx + P.inset, y = wy + wh - P.inset - boxH + dy;
  blurBehind(ctx, src, wx, wy, ww, wh, x, y, boxW, boxH, P.r);
  ctx.fillStyle = P.fill;
  roundRect(ctx, x, y, boxW, boxH, P.r); ctx.fill();
  ctx.strokeStyle = P.edge; ctx.lineWidth = 1;
  roundRect(ctx, x + 0.5, y + 0.5, boxW - 1, boxH - 1, P.r - 0.5); ctx.stroke();
  // the accent bar: an inset rounded pill, so the corner radius never clips it to a point
  ctx.fillStyle = bar;
  roundRect(ctx, x + P.bar.inX, y + P.bar.inY, P.bar.w, boxH - 2 * P.bar.inY, P.bar.w / 2); ctx.fill();
  const tx = x + P.padL;
  ctx.textBaseline = "alphabetic";
  ctx.textAlign = "left";
  ctx.fillStyle = C.ink1;
  ctx.font = `700 ${size}px ${DISPLAY}`;
  lines.forEach((l, i) => ctx.fillText(l, tx, y + P.padT + lh * i + lh / 2 + size * 0.35));
  if (roleH) {
    const top = y + P.padT + lines.length * lh + 2;
    let px = tx;
    if (sub) {
      ctx.save();
      ctx.beginPath(); ctx.rect(tx, top, subW + 2, roleH); ctx.clip();
      ctx.fillStyle = P.roleInk;
      ctx.font = `500 ${P.role}px ${BODY}`;
      ctx.fillText(sub, tx, top + roleH / 2 + P.role * 0.35);
      ctx.restore();
      px += subW + 16;
    }
    if (honour) honourPill(ctx, honour, px, top + (roleH - pillH) / 2, PILL);
  }
  ctx.restore();
}

/** The honour as it airs — Bilkent's own words, a proper noun ("High Honor"). */
export function honourLabel(g: EpisodeSpec["guest"]): string {
  const h = (g?.honor || "").trim();
  if (h === "high_honor") return "High Honor";
  if (h === "honor") return "Honor";
  return h;
}

/** The card's copy: one line at the first size in `one` that fits, else two lines at the first of
 *  `two` that fits, else two lines ellipsised at the last. `lh` is `lhK` × the size. */
export function cardCopy(ctx: CanvasRenderingContext2D, text: string, max: number, font: (px: number) => string, one: readonly number[], two: readonly number[], lhK = 1.18): { size: number; lh: number; lines: string[] } {
  for (const px of one) {
    ctx.font = font(px);
    if (ctx.measureText(text).width <= max) return { size: px, lh: Math.round(px * lhK), lines: [text] };
  }
  const f = fitLines(ctx, text, max, 2, [...two], font);
  return { size: f.size, lh: Math.round(f.size * lhK), lines: f.lines };
}

/** The on-air question's type: Montserrat Bold 46 at line-height 1.22, one line if it fits and
 *  otherwise wrapped to two within 1580 px; a very long one steps down (42 → 30) and is
 *  ellipsised on its second line rather than running to three. */
export function questionLines(ctx: CanvasRenderingContext2D, q: string, max: number): { size: number; lh: number; lines: string[] } {
  const m = Math.min(max, ACADEMIC.type.questionMax);
  return cardCopy(ctx, q, m, (px) => `700 ${px}px ${DISPLAY}`, [ACADEMIC.type.question], [ACADEMIC.type.question, 42, 38, 34, 30], 1.22);
}

/** The asker line for the question card: the display name from the Q&A, or '' to hide the slot.
 *  The server falls back to the placeholder "Member" when a card has no name — that is not an
 *  asker, so it hides too. Never invents one. */
export function askerOf(name: string | undefined | null): string {
  const n = (name || "").replace(/\s+/g, " ").trim().slice(0, 40);
  return !n || /^member$/i.test(n) ? "" : n;
}

/**
 * THE ACADEMIC FRAME (Orbit v2, round 6) — the cosmos; the wordmark and the university in a slim
 * header over two 16:9 windows (guest left, host right) on 48 px margins; each lower-third ONE
 * frosted rounded pill, the guest's carrying the honour as a tinted purple pill; under the windows
 * ONE fixed 176 px card with today's topic, or the audience question the host puts on air with who
 * asked it (when the Q&A has a name), marked by a left accent bar (Yang = topic, Yin = question)
 * that widens once when the segment changes. No mascot figure: the orbit mark sits beside the
 * wordmark in the top bar (Arta's decision, 2026-12-07). The site URL, not the channel handle, is
 * the call to action — the viewer is already on the channel.
 */
function drawAcademicFrame(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, input: FrameInput): void {
  const L = ACADEMIC, top = L.top, g = spec.guest, T = L.type;
  for (const [src, x] of [[input.a, L.win.xa], [input.host, L.win.xb]] as [CanvasImageSource | null, number][]) {
    window_(ctx, src, x, top, L.win.w, L.win.h);
    ctx.save(); ctx.strokeStyle = C.line; ctx.lineWidth = 2; roundRect(ctx, x, top, L.win.w, L.win.h, 16); ctx.stroke(); ctx.restore();
  }
  const nk = input.namesK ?? (input.names ? 1 : 0);
  academicLowerThird(ctx, input.a, spec.a.name, g?.department || "", honourLabel(g), L.pill.guest, L.win.xa, top, L.win.w, L.win.h, nk);
  if (spec.host_name) academicLowerThird(ctx, input.host, spec.host_name, "Host", "", L.pill.host, L.win.xb, top, L.win.w, L.win.h, nk);
  // the show line above the windows, in the 36–84 band
  const M0 = L.win.xa;
  ctx.textBaseline = "alphabetic";
  orbitMark(ctx, M0 + L.mark.d / 2, (L.band.y0 + L.band.y1) / 2, L.mark.d);
  const wx = M0 + L.mark.d + 14;
  const w = wordmark(ctx, wx, L.head, 52) + wx - M0;
  const uni = showLine(g);
  if (uni) {
    ctx.textAlign = "left";
    ctx.fillStyle = C.ink3;
    ctx.fillRect(M0 + w + 24, L.head - 34, 2, 36);
    ctx.fillStyle = L.uniInk;
    ctx.font = `500 26px ${BODY}`;
    ctx.fillText(uni, M0 + w + 50, L.head - 5);
  }
  ctx.textAlign = "right";
  ctx.fillStyle = L.urlInk;
  ctx.font = `500 24px ${BODY}`;
  ctx.fillText("artaquest.com/artacast", FRAME_W - M0, L.head - 6);
  ctx.textAlign = "left";
  const P = L.plate;
  // the card: space-2 with a 1 px space-3 border — a raised panel on the cosmos. No glow anywhere
  // behind the text.
  ctx.save();
  ctx.fillStyle = C.space2;
  roundRect(ctx, P.x, P.y, P.w, P.h, 16); ctx.fill();
  ctx.strokeStyle = C.space3; ctx.lineWidth = 1;
  roundRect(ctx, P.x + 0.5, P.y + 0.5, P.w - 1, P.h - 1, 15.5); ctx.stroke();
  ctx.restore();
  const q = (input.question || "").trim();
  const qk = input.questionK ?? (q ? 1 : 0);
  const topic = (g?.topic || "").trim();
  const asker = askerOf(input.askedBy);
  const max = P.w - (L.text - P.x) - L.pad;
  // the accent bar marks the segment: Yang while today's topic shows, Yin under a question,
  // cross-faded with the card's text; a one-time widening (input.pulse) is the segment-change cue
  if (topic || q) {
    ctx.save();
    const glow = Math.max(0, Math.min(1, input.pulse ?? 0));
    const bar = (col: string, a: number) => {
      if (a <= 0) return;
      ctx.globalAlpha = a;
      ctx.fillStyle = col;
      // an inset rounded pill: 12 px from the left, 16 px from the top and bottom, radius 999
      const bw = L.accent.w + L.accent.pulse * glow;
      roundRect(ctx, P.x + L.accent.inX, P.y + L.accent.inY, bw, P.h - 2 * L.accent.inY, bw / 2); ctx.fill();
    };
    bar(L.accent.topic, topic ? 1 - qk : 0);
    bar(L.accent.question, q ? qk : 0);
    ctx.restore();
  }
  // eyebrow + copy, the block centred vertically in the card
  const CAP = T.label * 0.7, GAP = 18;
  const spacing = (px: number) => { (ctx as unknown as { letterSpacing: string }).letterSpacing = `${px}px`; };
  const card = (eyebrow: string, ink: string, f: { size: number; lh: number; lines: string[] }, copyFont: string, icon: "topic" | "question", by: string) => {
    const block = CAP + GAP + f.size * 0.72 + (f.lines.length - 1) * f.lh + f.size * 0.18;
    const t0 = P.y + (P.h - block) / 2;
    const eb = t0 + CAP;
    // the leading icon, centred on the eyebrow's cap height
    const ic = eb - CAP / 2;
    if (icon === "topic") {
      ctx.fillStyle = L.accent.topic;
      ctx.beginPath(); ctx.arc(L.text + 11, ic, 10, 0, Math.PI * 2); ctx.fill();
    } else {
      // the question bubble, 28 px wide with a bold "?" cut in
      const I = T.icon, bx = L.text, by = ic - 12;
      ctx.fillStyle = L.accent.question;
      roundRect(ctx, bx, by, I, 22, 7); ctx.fill();
      ctx.beginPath(); ctx.moveTo(bx + 6, by + 20); ctx.lineTo(bx + 6, by + 29); ctx.lineTo(bx + 15, by + 20); ctx.closePath(); ctx.fill();
      ctx.fillStyle = C.space1; ctx.font = `800 18px ${DISPLAY}`; ctx.textAlign = "center"; ctx.textBaseline = "middle";
      ctx.fillText("?", bx + I / 2, by + 11.5);
      ctx.textBaseline = "alphabetic"; ctx.textAlign = "left";
    }
    ctx.font = `700 ${T.label}px ${DISPLAY}`;
    ctx.fillStyle = ink;
    spacing(1.6);
    const ex = L.text + T.icon + 14;
    ctx.fillText(eyebrow, ex, eb);
    const ew = ctx.measureText(eyebrow).width;
    spacing(0);
    if (by) {
      // "AUDIENCE QUESTION · Asked by <name>" — the attribution sits beside the label it belongs to
      ctx.save();
      ctx.font = `500 ${T.asker}px ${BODY}`;
      ctx.fillStyle = T.askerInk;
      let t = `·  Asked by ${by}`;
      while (t.length > 14 && ctx.measureText(t).width > max - 40 - ew - 24) t = t.slice(0, -2) + "…";
      ctx.fillText(t, ex + ew + 14, eb);
      ctx.restore();
    }
    ctx.fillStyle = C.ink1;
    ctx.font = copyFont;
    f.lines.forEach((l, i) => ctx.fillText(l, L.text, eb + GAP + f.size * 0.72 + i * f.lh));
  };
  if (topic && qk < 1) {
    ctx.save();
    ctx.globalAlpha = 1 - qk;
    const f = cardCopy(ctx, topic, max, (px) => `700 ${px}px ${DISPLAY}`, T.topic, T.topic2);
    card("TODAY’S TOPIC", C.yangInk, f, `700 ${f.size}px ${DISPLAY}`, "topic", "");
    ctx.restore();
  }
  if (q && qk > 0) {
    ctx.save();
    ctx.globalAlpha = qk;
    const f = questionLines(ctx, q, max);
    card("AUDIENCE QUESTION", C.yin, f, `700 ${f.size}px ${DISPLAY}`, "question", asker);
    ctx.restore();
  }
}

/** Draw one whole frame. Call at the recording's frame rate. */
export function drawEpisodeFrame(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, rows: ReturnType<typeof episodeRows>, input: FrameInput): void {
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  if (isAcademicSpec(spec)) {
    ctx.globalAlpha = 1;
    cosmos(ctx, FRAME_W, FRAME_H);
    drawAcademicFrame(ctx, spec, input);
    return;
  }
  ctx.globalAlpha = 1;
  ctx.fillStyle = SPACE;
  ctx.fillRect(0, 0, FRAME_W, FRAME_H);
  window_(ctx, input.a, 32, 18, 912, 513);
  window_(ctx, input.b, 976, 18, 912, 513);
  window_(ctx, input.host, 640, 625, 640, 360);
  if (input.names) {
    lowerThird(ctx, spec.a, 32, 18, 912, 513);
    lowerThird(ctx, spec.b, 976, 18, 912, 513);
  }
  timeline(ctx, rows.a, false, rows.top, input.cursorA, input.active !== "b");
  timeline(ctx, rows.b, true, rows.top, input.cursorB, input.active === "b");
}

/** The container/codec MediaRecorder will write, best first: H.264 + AAC in MP4 is what every
 *  editor and YouTube take without a remux; VP9/Opus in WebM is what YouTube also accepts directly. */
export function pickRecordingType(): { mime: string; ext: string; label: string } | null {
  const MR = (globalThis as unknown as { MediaRecorder?: { isTypeSupported?: (t: string) => boolean } }).MediaRecorder;
  if (!MR?.isTypeSupported) return null;
  const tries: [string, string, string][] = [
    ["video/mp4;codecs=avc1.640028,mp4a.40.2", "mp4", "MP4 · H.264 High + AAC"],
    ["video/mp4;codecs=avc1.4d0028,mp4a.40.2", "mp4", "MP4 · H.264 Main + AAC"],
    ["video/mp4;codecs=avc1,mp4a.40.2", "mp4", "MP4 · H.264 + AAC"],
    ["video/mp4;codecs=avc1,opus", "mp4", "MP4 · H.264 + Opus"],
    ["video/mp4", "mp4", "MP4"],
    ["video/webm;codecs=vp9,opus", "webm", "WebM · VP9 + Opus"],
    ["video/webm;codecs=vp8,opus", "webm", "WebM · VP8 + Opus"],
    ["video/webm", "webm", "WebM"],
  ];
  for (const [mime, ext, label] of tries) {
    try { if (MR.isTypeSupported(mime)) return { mime, ext, label }; } catch { /* next */ }
  }
  return null;
}

/** A file name an editor can read at a glance. */
export function recordingName(spec: EpisodeSpec, ext: string, when = new Date()): string {
  const clean = (s: string) => (s || "").normalize("NFKD").replace(/[^\w]+/g, "-").replace(/^-+|-+$/g, "").slice(0, 24) || "guest";
  const d = `${when.getFullYear()}-${String(when.getMonth() + 1).padStart(2, "0")}-${String(when.getDate()).padStart(2, "0")}`;
  if (isAcademicSpec(spec)) return `ArtaCast-${clean(spec.a.name)}-${d}.${ext}`;
  return `ArtaCast-${clean(spec.a.name)}-${clean(spec.b.name)}-${d}.${ext}`;
}

/* ── THE THUMBNAIL, 1280 × 720 — the kit's Thumbnail board as pixels ──────────────────────────────
   The two portraits either side, desaturated, each face bleeding off its own outer edge; the hook
   (the years married) on the bare ground between them, over the mark. Drawn once at Stop and
   uploaded beside the recording, so the release bundle is complete. */

export const THUMB_W = 1280;
export const THUMB_H = 720;

/** Load the two portraits for the thumbnail. A photo that will not load leaves its crop empty —
 *  the hook and the mark still make a thumbnail. */
export function loadPortraits(spec: EpisodeSpec): Promise<[HTMLImageElement | null, HTMLImageElement | null]> {
  const one = (url: string) => new Promise<HTMLImageElement | null>((resolve) => {
    if (!url) { resolve(null); return; }
    const i = new Image();
    i.crossOrigin = "anonymous";
    i.onload = () => resolve(i);
    i.onerror = () => resolve(null);
    i.src = url;
    window.setTimeout(() => resolve(i.complete && i.naturalWidth > 0 ? i : null), 8000);
  });
  return Promise.all([one(spec.a.photo), isAcademicSpec(spec) ? Promise.resolve(null) : one(spec.b.photo)]);
}

function coverInto(ctx: CanvasRenderingContext2D, img: CanvasImageSource, x: number, y: number, w: number, h: number, fx: number, fy: number) {
  const [sw, sh] = sizeOf(img);
  const s = Math.max(w / sw, h / sh);
  const dw = sw * s, dh = sh * s;
  ctx.drawImage(img, x + (w - dw) * fx, y + (h - dh) * fy, dw, dh);
}

/** The academic thumbnail's geometry (exported for the test and the channel-art template). The
 *  portrait runs to x=610 and FEATHERS into the cosmos from x=440 (a 170 px mask: the earlier 85 px
 *  one cut through the shoulder). The text column starts at 610 and keeps ≥ 80 px to the right
 *  edge. YouTube's duration badge covers about x 1060–1260, y 615–700: nothing is set below y=600
 *  in x>1040. There is no corner icon and no byline — the guest's name goes in the YouTube title. */
export const THUMB_ACADEMIC = { photoW: 610, feather: { from: 440, to: 610 }, col: 610, right: THUMB_W - 80, badgeZone: { x: 1040, y: 600 }, glow: { r: 500, a: 0.06 }, backlight: { a: 0.22, r: 250 }, rim: { a: 0.07 } } as const;

/** The portrait in colour, graded: contrast +15%, a warm Yang key light on the face and a cool
 *  Yin rim along the bar. The real guest photo is supplied per episode. */
function gradedPortrait(ctx: CanvasRenderingContext2D, img: CanvasImageSource, w: number, h: number): void {
  ctx.filter = "contrast(1.15) saturate(1.05)";
  coverInto(ctx, img, 0, 0, w, h, 0.5, 0.3);
  ctx.filter = "none";
  ctx.save();
  ctx.globalCompositeOperation = "soft-light";
  const key = ctx.createRadialGradient(w * 0.42, h * 0.36, 0, w * 0.42, h * 0.36, w * 0.7);
  key.addColorStop(0, "rgba(255,166,66,0.55)"); key.addColorStop(1, "rgba(255,166,66,0)");
  ctx.fillStyle = key; ctx.fillRect(0, 0, w, h);
  const rim = ctx.createLinearGradient(w, 0, w - 150, 0);
  rim.addColorStop(0, "rgba(66,166,255,0.7)"); rim.addColorStop(1, "rgba(66,166,255,0)");
  ctx.fillStyle = rim; ctx.fillRect(0, 0, w, h);
  ctx.restore();
  // subject separation (no mask is available for a supplied photo, so it is a grade, not a cut-out):
  // a cool Yin backlight lifting the ground behind the head, and a thin warm Yang rim pass along the
  // side that meets the dark panel — the dark hair and sweater no longer melt into the fade
  ctx.save();
  ctx.globalCompositeOperation = "screen";
  const T = THUMB_ACADEMIC;
  const bl = ctx.createRadialGradient(w * 0.5, h * 0.3, 0, w * 0.5, h * 0.3, T.backlight.r);
  bl.addColorStop(0, `rgba(66,166,255,${T.backlight.a})`); bl.addColorStop(1, "rgba(66,166,255,0)");
  ctx.fillStyle = bl; ctx.fillRect(0, 0, w, h);
  const rl = ctx.createLinearGradient(T.feather.from - 140, 0, T.feather.from + 120, 0);
  rl.addColorStop(0, "rgba(255,166,66,0)"); rl.addColorStop(0.55, `rgba(255,166,66,${T.rim.a})`); rl.addColorStop(1, "rgba(255,166,66,0)");
  ctx.fillStyle = rl; ctx.fillRect(0, 0, w, h);
  ctx.restore();
}

/** Split a topic into the setup and the hook: the last clause (after , ; : . ! ? — –) is the hook,
 *  or with no punctuation the last two words. Returns the clauses and the index of the first hook
 *  word. */
export function splitHook(topic: string): { clauses: string[]; hookFrom: number } {
  const t = (topic || "").replace(/\s+/g, " ").trim();
  const clauses = (t.match(/[^,;:.!?—–]+[,;:.!?—–]*/g) || [t]).map((c) => c.trim()).filter(Boolean);
  const n = t.split(" ").filter(Boolean).length;
  if (clauses.length >= 2) return { clauses, hookFrom: n - clauses[clauses.length - 1].split(" ").length };
  return { clauses, hookFrom: n >= 3 ? n - 2 : n >= 2 ? n - 1 : 0 };
}

/**
 * THE ACADEMIC THUMBNAIL (Orbit v2, final pass): five to seven words, built for 168×94. A graded
 * colour portrait (to x=610) feathers into the cosmos from x=440. In the text column from x=610:
 * the honour as a FILLED badge (#3B1A5E, 2.5 px #A642FF stroke, ✦, white Montserrat 800 34 px —
 * purple is the rare accent, the headline owns Yang) and the topic as a 2–3 line Montserrat 800
 * headline tracked −0.02 em with the hook in Yang, as large as the column allows. No corner icon,
 * no byline (the guest's name is in the YouTube title), no URL, no wordmark, no mascot, and nothing
 * in the bottom-right where YouTube draws the duration.
 */
function drawAcademicThumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, a: CanvasImageSource | null): ThumbInfo {
  const T = THUMB_ACADEMIC, g = spec.guest;
  cosmos(ctx, THUMB_W, THUMB_H);
  // a faint Yin glow behind the dark panel's top-right
  const gl = ctx.createRadialGradient(THUMB_W, 0, 0, THUMB_W, 0, T.glow.r);
  gl.addColorStop(0, `rgba(66,166,255,${T.glow.a})`); gl.addColorStop(1, "rgba(66,166,255,0)");
  ctx.fillStyle = gl; ctx.fillRect(0, 0, THUMB_W, THUMB_H);
  ctx.save();
  ctx.beginPath(); ctx.rect(0, 0, T.photoW, THUMB_H); ctx.clip();
  ctx.fillStyle = WINDOW; ctx.fillRect(0, 0, T.photoW, THUMB_H);
  if (a) gradedPortrait(ctx, a, T.photoW, THUMB_H);
  else { const bw = 700, bh = bw * 513 / 912; bust(ctx, (T.photoW - bw) / 2 - 40, THUMB_H - bh, bw, bh); }
  // the feather: clear at x=440, the cosmos's own #0D0D0F by x=610
  const fe = ctx.createLinearGradient(T.feather.from, 0, T.feather.to, 0);
  fe.addColorStop(0, "rgba(13,13,15,0)"); fe.addColorStop(1, "rgba(13,13,15,1)");
  ctx.fillStyle = fe; ctx.fillRect(T.feather.from, 0, T.feather.to - T.feather.from + 1, THUMB_H);
  ctx.restore();
  const x = T.col, max = T.right - x;
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  const hon = honourLabel(g);
  const topic = (g?.topic || "").trim() || (spec.a.name || "").trim();
  // the headline: each clause on its own line when 2–3 clauses fit at ≥ 72 px, else a plain wrap;
  // sizes step down 2 px from 120 — the largest that keeps the 80 px right margin wins
  const SIZES: number[] = []; for (let px = 120; px >= 62; px -= 2) SIZES.push(px);
  // tracked −0.02 em like the wordmark
  const setSpacing = (px: number) => { (ctx as unknown as { letterSpacing: string }).letterSpacing = `${(-0.02 * px).toFixed(2)}px`; };
  const headFont = (px: number) => { setSpacing(px); return `800 ${px}px ${DISPLAY}`; };
  const sh = splitHook(topic);
  let f: { size: number; lines: string[] } | null = null;
  if (sh.clauses.length >= 2 && sh.clauses.length <= 3) {
    for (const px of SIZES) {
      if (px < 72) break;
      ctx.font = headFont(px);
      if (sh.clauses.every((c) => ctx.measureText(c).width <= max)) { f = { size: px, lines: sh.clauses }; break; }
    }
  }
  if (!f) f = fitLines(ctx, topic, max, 3, SIZES, headFont);
  const lh = Math.round(f.size * 1.04);
  (ctx as unknown as { letterSpacing: string }).letterSpacing = "0px";
  const BADGE = 34, badgeH = hon ? 54 : 0;
  const headH = f.size * 0.72 + (f.lines.length - 1) * lh;
  const block = (badgeH ? badgeH + 36 : 0) + headH;
  // centred vertically, but the headline's last baseline stays above y=600 (the badge zone)
  let y = Math.max(40, Math.min((THUMB_H - block) / 2, T.badgeZone.y - block));
  if (hon) { honourBadge(ctx, hon, x, y, BADGE); y += badgeH + 36; }
  let base = y + f.size * 0.72, wi = 0;
  ctx.font = headFont(f.size);
  for (const l of f.lines) {
    let px = x;
    for (const word of l.split(" ")) {
      ctx.fillStyle = wi >= sh.hookFrom ? C.yang : "#FFFFFF";
      ctx.fillText(word, px, base);
      px += ctx.measureText(word + " ").width;
      wi++;
    }
    base += lh;
  }
  (ctx as unknown as { letterSpacing: string }).letterSpacing = "0px";
  return { headSize: f.size, headRight: Math.max(...f.lines.map((l) => { ctx.font = headFont(f.size); const w = ctx.measureText(l).width; (ctx as unknown as { letterSpacing: string }).letterSpacing = "0px"; return x + w; })) };
}

/** What the academic thumbnail reports about itself: its headline size and right edge, in px. */
export type ThumbInfo = { headSize: number; headRight: number };

export function drawThumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, a: CanvasImageSource | null, b: CanvasImageSource | null, now = new Date()): ThumbInfo | void {
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.globalAlpha = 1;
  ctx.filter = "none";
  ctx.fillStyle = SPACE;
  ctx.fillRect(0, 0, THUMB_W, THUMB_H);
  if (isAcademicSpec(spec)) return drawAcademicThumbnail(ctx, spec, a);
  // the two crops, 380 × 720, desaturated
  for (const [img, x, fx] of [[a, 0, 0.6], [b, 900, 0.4]] as [CanvasImageSource | null, number, number][]) {
    ctx.save();
    ctx.beginPath(); ctx.rect(x, 0, 380, 720); ctx.clip();
    ctx.fillStyle = WINDOW; ctx.fillRect(x, 0, 380, 720);
    if (img) { ctx.filter = "grayscale(1)"; coverInto(ctx, img, x, 0, 380, 720, fx, 0.3); ctx.filter = "none"; }
    else bust(ctx, x, 0, 380, 720);
    ctx.restore();
  }
  // the hook column
  const years = spec.married_y > 0 ? now.getUTCFullYear() - spec.married_y : 0;
  const lines = years >= 1 ? [String(years), years === 1 ? "YEAR" : "YEARS", "MARRIED"] : spec.married_y > 0 ? ["JUST", "GOT", "MARRIED"] : ["HOW", "WE", "STAYED"];
  ctx.fillStyle = INK1;
  ctx.textAlign = "center";
  ctx.textBaseline = "alphabetic";
  ctx.font = `800 92px ${DISPLAY}`;
  let y = 36 + 90 * 0.8;
  for (const l of lines) { ctx.fillText(l, 640, y); y += 90; }
  // who they are
  const first = (n: string) => (n || "").trim().split(/\s+/)[0] || "";
  const who = [first(spec.a.name), first(spec.b.name)].filter(Boolean).join(" & ").toUpperCase();
  ctx.fillStyle = INK2;
  ctx.font = `700 30px ${DISPLAY}`;
  y = 36 + 90 * 3 + 14 + 30 * 0.8;
  if (who) {
    // never truncated: a long pair wraps onto a second line
    const parts = wrap(ctx, who, 480);
    for (const p of parts) { ctx.fillText(p, 640, y); y += 36; }
  }
  // the mark, 250 px, centred, 28 px under the name
  const size = 250, mx = 640 - size / 2, my = y - 30 * 0.8 + 28;
  const s = size / 118;
  ctx.save();
  ctx.translate(mx, my); ctx.scale(s, s); ctx.translate(9, 9);
  const A = new Path2D("M43.4 21.21L56.6 21.21L90.75 96.67L77.75 96.67L66.52 70.3L33.48 70.3L22.25 96.67L9.25 96.67Z");
  const Ahole = new Path2D("M50 34.55L38.57 59.3L61.43 59.3Z");
  const ringGrad = ctx.createLinearGradient(2.57, 50, 97.43, 50);
  ringGrad.addColorStop(0, C.rare);
  ringGrad.addColorStop(1, BLUE);
  ctx.lineWidth = 11.66; ctx.strokeStyle = ringGrad;
  ctx.beginPath(); ctx.arc(50, 50, 41.6, 0, Math.PI * 2); ctx.stroke();
  // the moat: the A's outline, 7 wide, in the ground colour, cuts the ring
  ctx.lineWidth = 7; ctx.lineJoin = "round"; ctx.strokeStyle = SPACE; ctx.stroke(A);
  ctx.fillStyle = SPACE; ctx.fill(A);
  ctx.fillStyle = GOLD; ctx.fill(A);
  ctx.fillStyle = SPACE; ctx.fill(Ahole);
  ctx.restore();
}
