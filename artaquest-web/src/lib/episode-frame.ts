import type { CastRow, CastSide } from "./api";
import { timelineRows } from "./cast-frame";
import { C, cosmos, fitLines, honourPill, orbitMark, pillWidth, wordmark, wrapN } from "./cast-brand";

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

/** The card's inner border: a step lighter than the brand line grey, so it shows on space-3. */
const CARD_EDGE = "#34343C";
const hexA = (hex: string, a: number) => `rgba(${parseInt(hex.slice(1, 3), 16)},${parseInt(hex.slice(3, 5), 16)},${parseInt(hex.slice(5, 7), 16)},${a})`;

/** The academic frame's geometry, exported for the test and the channel-art renderer. */
export const ACADEMIC = {
  /** header baseline, then the two windows — the kit's 912×513 (exactly 16:9, and as wide as two
   *  side-by-side windows can be in 1920 with 32 px margins and gutter). With no figure standing
   *  between the windows and the card, the stack is centred: 128 px above the header's cap line,
   *  56 px between the windows and the card, 129 px under the card. */
  head: 166, top: 206, win: { w: 912, h: 513, xa: 32, xb: 976 },
  /** the card under the windows: 176 tall, fixed */
  plate: { x: 32, y: 775, w: FRAME_W - 64, h: 176 },
  text: 76,
  /** the card's left accent bar: Yang for today's topic, Yin for an audience question */
  accent: { w: 6, topic: C.yang, question: C.yin },
  /** the orbit mark beside the wordmark in the top bar */
  mark: { d: 54 },
} as const;

/** The card's segment key: the question on air, else today's topic. A change of it is a new
 *  segment, so the accent bar pulses once (CuePulse) — it never loops. */
export function segmentCue(question: string, topic: string): string {
  const q = (question || "").trim();
  if (q) return `q:${q}`;
  const t = (topic || "").trim();
  return t ? `t:${t}` : "";
}

/** The academic lower-third: the name on one plate, the department under it, the honour as a solid
 *  Rare-purple pill beside the department. `k` (0..1) slides it up 24 px and fades it in. */
function academicLowerThird(ctx: CanvasRenderingContext2D, name: string, sub: string, honour: string, wx: number, wy: number, ww: number, wh: number, k: number) {
  name = (name || "").trim();
  if (!name || k <= 0) return;
  ctx.save();
  ctx.globalAlpha = k;
  const dy = (1 - k) * 24;
  const MAX = ww - 64;
  ctx.font = `700 56px ${DISPLAY}`;
  let size = 56, lh = 62;
  let lines = [name];
  if (ctx.measureText(name).width > MAX) { size = 44; lh = 50; ctx.font = `700 44px ${DISPLAY}`; lines = wrapN(ctx, name, MAX, 2); }
  const nameW = Math.max(...lines.map((l) => ctx.measureText(l).width));
  const nameH = 12 + lines.length * lh + 8;
  sub = (sub || "").trim();
  const pillW = honour ? pillWidth(ctx, honour, 22) : 0;
  ctx.font = `600 36px ${BODY}`;
  const subMax = Math.max(0, ww - 10 - 44 - (pillW ? pillW + 28 : 0));
  const subW = sub ? Math.min(ctx.measureText(sub).width, subMax) : 0;
  const subH = sub || honour ? 56 : 0;
  const gap = subH ? 6 : 0;
  const total = nameH + gap + subH;
  const left = wx + 16, bottom = wy + wh - 16 + dy;
  ctx.fillStyle = BLUE;
  ctx.fillRect(left, bottom - total, 8, total);
  ctx.fillStyle = C.plate;
  ctx.fillRect(left + 8, bottom - total, 20 + nameW + 24, nameH);
  ctx.fillStyle = C.ink1;
  ctx.font = `700 ${size}px ${DISPLAY}`;
  ctx.textBaseline = "alphabetic";
  ctx.textAlign = "left";
  lines.forEach((l, i) => ctx.fillText(l, left + 28, bottom - total + 12 + lh * i + lh * 0.78));
  if (subH) {
    const top = bottom - subH;
    // department and pill share ONE plate, so the pill never floats over the picture
    const plateW = 20 + subW + (sub && honour ? 16 : 0) + pillW + 24;
    ctx.fillStyle = C.plate;
    ctx.fillRect(left + 8, top, plateW, subH);
    let x = left + 28;
    if (sub) {
      ctx.save();
      ctx.beginPath(); ctx.rect(x, top, subW, subH); ctx.clip();
      ctx.fillStyle = C.ink1;
      ctx.font = `600 36px ${BODY}`;
      ctx.fillText(sub, x, top + 40);
      ctx.restore();
      x += subW + 16;
    }
    if (honour) honourPill(ctx, honour, x, top + (subH - 22 * 1.75) / 2, 22);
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

/** The on-air question's type: two lines at 40 px, else three at 30 px, else ellipsised. */
export function questionLines(ctx: CanvasRenderingContext2D, q: string, max: number): { size: number; lh: number; lines: string[] } {
  const f = fitLines(ctx, q, max, 2, [40, 36], (px) => `600 ${px}px ${BODY}`);
  if (f.lines.length <= 2 && !f.lines.join("").endsWith("…")) return { size: f.size, lh: f.size === 40 ? 50 : 46, lines: f.lines };
  ctx.font = `600 30px ${BODY}`;
  return { size: 30, lh: 36, lines: wrapN(ctx, q, max, 3) };
}

/**
 * THE ACADEMIC FRAME (Orbit v2) — the cosmos; the wordmark and the university over two 16:9
 * windows (guest left, host right); each lower-third a name plate and a department plate, the
 * guest's carrying the honour as a solid purple pill; under the windows ONE fixed 176 px card with
 * today's topic, or the audience question the host puts on air, marked by a left accent bar
 * (Yang = topic, Yin = question) that glows once when the segment changes. No mascot figure: the
 * orbit mark sits beside the wordmark in the top bar (Arta's decision, 2026-12-07). The site URL, not the channel handle, is the call to
 * action — the viewer is already on the channel.
 */
function drawAcademicFrame(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, input: FrameInput): void {
  const L = ACADEMIC, top = L.top, g = spec.guest;
  for (const [src, x] of [[input.a, L.win.xa], [input.host, L.win.xb]] as [CanvasImageSource | null, number][]) {
    window_(ctx, src, x, top, L.win.w, L.win.h);
    ctx.save(); ctx.strokeStyle = C.line; ctx.lineWidth = 2; roundRect(ctx, x, top, L.win.w, L.win.h, 16); ctx.stroke(); ctx.restore();
  }
  const nk = input.namesK ?? (input.names ? 1 : 0);
  academicLowerThird(ctx, spec.a.name, g?.department || "", honourLabel(g), L.win.xa, top, L.win.w, L.win.h, nk);
  if (spec.host_name) academicLowerThird(ctx, spec.host_name, "Host", "", L.win.xb, top, L.win.w, L.win.h, nk);
  // the show line above the windows
  ctx.textBaseline = "alphabetic";
  orbitMark(ctx, 32 + L.mark.d / 2, L.head - 19, L.mark.d);
  const wx = 32 + L.mark.d + 14;
  const w = wordmark(ctx, wx, L.head, 52) + wx - 32;
  const uni = (g?.university || "").trim();
  if (uni) {
    ctx.textAlign = "left";
    ctx.fillStyle = C.ink3;
    ctx.fillRect(32 + w + 24, L.head - 32, 2, 36);
    ctx.fillStyle = C.ink2;
    ctx.font = `600 32px ${BODY}`;
    ctx.fillText(uni, 32 + w + 50, L.head - 2);
  }
  ctx.textAlign = "right";
  ctx.fillStyle = C.ink3;
  ctx.font = `500 24px ${BODY}`;
  ctx.fillText("artaquest.com/artacast", FRAME_W - 32, L.head - 4);
  ctx.textAlign = "left";
  const P = L.plate;
  // the card: space-3 with a 1 px inner border a step lighter than the line grey, so it reads as
  // a raised panel on the cosmos instead of a flat patch
  ctx.save();
  ctx.fillStyle = C.space3;
  roundRect(ctx, P.x, P.y, P.w, P.h, 16); ctx.fill();
  ctx.strokeStyle = CARD_EDGE; ctx.lineWidth = 1;
  roundRect(ctx, P.x + 0.5, P.y + 0.5, P.w - 1, P.h - 1, 15.5); ctx.stroke();
  ctx.restore();
  const q = (input.question || "").trim();
  const qk = input.questionK ?? (q ? 1 : 0);
  const topic = (g?.topic || "").trim();
  const max = P.w - (L.text - P.x) - 48;
  // the accent bar marks the segment: Yang while today's topic shows, Yin under a question,
  // cross-faded with the card's text; a one-time glow (input.pulse) is the segment-change cue
  if (topic || q) {
    ctx.save();
    roundRect(ctx, P.x, P.y, P.w, P.h, 16); ctx.clip();
    const glow = Math.max(0, Math.min(1, input.pulse ?? 0));
    const bar = (col: string, a: number) => {
      if (a <= 0) return;
      ctx.globalAlpha = a;
      ctx.fillStyle = col;
      ctx.fillRect(P.x, P.y, L.accent.w, P.h);
      if (glow > 0) {
        const gr = ctx.createLinearGradient(P.x + L.accent.w, 0, P.x + 96, 0);
        gr.addColorStop(0, hexA(col, 0.3 * glow)); gr.addColorStop(1, hexA(col, 0));
        ctx.fillStyle = gr; ctx.fillRect(P.x + L.accent.w, P.y, 90, P.h);
      }
    };
    bar(L.accent.topic, topic ? 1 - qk : 0);
    bar(L.accent.question, q ? qk : 0);
    ctx.restore();
  }
  const label = (t: string, col: string) => {
    ctx.font = `800 24px ${DISPLAY}`;
    ctx.fillStyle = col;
    ctx.fillText(t, L.text, P.y + 46);
  };
  if (topic && qk < 1) {
    ctx.save();
    ctx.globalAlpha = 1 - qk;
    label("TODAY’S TOPIC", C.yangInk);
    ctx.fillStyle = C.ink1;
    const f = fitLines(ctx, topic, max, 2, [44, 38], (px) => `700 ${px}px ${DISPLAY}`);
    f.lines.forEach((l, i) => ctx.fillText(l, L.text, P.y + 46 + 10 + f.size + i * (f.size + 10)));
    ctx.restore();
  }
  if (q && qk > 0) {
    ctx.save();
    ctx.globalAlpha = qk;
    label("AUDIENCE QUESTION", C.yinInk);
    ctx.fillStyle = C.ink1;
    const f = questionLines(ctx, q, max);
    ctx.font = `600 ${f.size}px ${BODY}`;
    f.lines.forEach((l, i) => ctx.fillText(l, L.text, P.y + 46 + 8 + f.size + i * f.lh));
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
 *  bottom-right corner is kept EMPTY: YouTube's duration badge covers about x 1130–1265, y 655–705. */
export const THUMB_ACADEMIC = { photoW: 470, cut: 36, col: 532, right: THUMB_W - 44, badgeZone: { x: 1110, y: 640 }, mark: { x: 1196, y: 84, d: 88 } } as const;

/**
 * THE ACADEMIC THUMBNAIL (Orbit v2, round 1). The hook is primary: the topic as a white
 * Montserrat 800 headline (84 px, stepping down to keep ≤ 3 lines), legible at 168×94. Above it the
 * honour + university as a solid purple pill; under it the guest's name and department in yang.
 * The portrait fills the left, desaturated, with a soft orange rim light where it meets the cosmos.
 * No wordmark, no mascot and nothing in the bottom-right, where YouTube draws the duration.
 */
function drawAcademicThumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, a: CanvasImageSource | null): void {
  const T = THUMB_ACADEMIC, g = spec.guest;
  cosmos(ctx, THUMB_W, THUMB_H);
  // the portrait: a crisp diagonal cut (no feathered vignette eating the hair), desaturated, with
  // a 4 px Yang edge along the cut to separate it from the cosmos
  const cutTop = T.photoW + T.cut, cutBot = T.photoW - T.cut;
  ctx.save();
  ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(cutTop, 0); ctx.lineTo(cutBot, THUMB_H); ctx.lineTo(0, THUMB_H); ctx.closePath(); ctx.clip();
  ctx.fillStyle = WINDOW; ctx.fillRect(0, 0, cutTop, THUMB_H);
  if (a) { ctx.filter = "grayscale(1) contrast(1.06)"; coverInto(ctx, a, 0, 0, cutTop, THUMB_H, 0.5, 0.3); ctx.filter = "none"; }
  else { const bw = 720, bh = bw * 513 / 912; bust(ctx, (T.photoW - bw) / 2, THUMB_H - bh, bw, bh); }
  ctx.restore();
  ctx.save();
  ctx.strokeStyle = C.yang; ctx.lineWidth = 4;
  ctx.beginPath(); ctx.moveTo(cutTop, -4); ctx.lineTo(cutBot, THUMB_H + 4); ctx.stroke();
  ctx.restore();
  // the brand corner: the orbit mark top-right, the corner YouTube leaves alone (the duration
  // badge is bottom-right). Big enough to be a colour-shape in the feed at 168×94, never text.
  orbitMark(ctx, T.mark.x, T.mark.y, T.mark.d);
  const x = T.col, max = T.right - x;
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  const hon = honourLabel(g);
  const uni = (g?.university || "").replace(/ University$/i, "").trim();
  const badge = [hon, uni].filter(Boolean).join(" · ");
  const topic = (g?.topic || "").trim() || (spec.a.name || "").trim();
  const f = fitLines(ctx, topic, max, 3, [84, 76, 68, 60], (px) => `800 ${px}px ${DISPLAY}`);
  const lh = Math.round(f.size * 1.08);
  const who = [(spec.a.name || "").trim(), (g?.department || "").trim()].filter(Boolean).join(" · ");
  const w = fitLines(ctx, who, max, 2, [38, 34], (px) => `700 ${px}px ${BODY}`);
  // the stack, centred vertically — but never reaching down into the duration badge's rows
  const badgeH = badge ? 30 * 1.75 + 30 : 0;
  const block = badgeH + f.lines.length * lh + 34 + w.lines.length * (w.size + 10);
  let y = Math.max(48, Math.min((THUMB_H - block) / 2, T.badgeZone.y - 20 - block));
  if (badge) { honourPill(ctx, badge, x, y, 30, "outline"); y += badgeH; }
  ctx.fillStyle = "#FFFFFF";
  ctx.font = `800 ${f.size}px ${DISPLAY}`;
  y += f.size * 0.86;
  for (const l of f.lines) { ctx.fillText(l, x, y); y += lh; }
  y += 22 - lh + w.size + 26;
  ctx.fillStyle = C.yang;
  ctx.font = `700 ${w.size}px ${BODY}`;
  for (const l of w.lines) { ctx.fillText(l, x, y); y += w.size + 10; }
}

export function drawThumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, a: CanvasImageSource | null, b: CanvasImageSource | null, now = new Date()): void {
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.globalAlpha = 1;
  ctx.filter = "none";
  ctx.fillStyle = SPACE;
  ctx.fillRect(0, 0, THUMB_W, THUMB_H);
  if (isAcademicSpec(spec)) { drawAcademicThumbnail(ctx, spec, a); return; }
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
  const A = new Path2D("M43.33 21.21L56.52 21.21L90.61 96.67L78.18 96.67L66.52 70.3L33.48 70.3L22.73 96.67L9.09 96.67Z");
  const Ahole = new Path2D("M50 34.55L38.57 59.3L61.43 59.3Z");
  ctx.lineWidth = 11.66; ctx.strokeStyle = BLUE;
  ctx.beginPath(); ctx.arc(50, 50, 41.6, 0, Math.PI * 2); ctx.stroke();
  // the moat: the A's outline, 7 wide, in the ground colour, cuts the ring
  ctx.lineWidth = 7; ctx.lineJoin = "round"; ctx.strokeStyle = SPACE; ctx.stroke(A);
  ctx.fillStyle = SPACE; ctx.fill(A);
  ctx.fillStyle = GOLD; ctx.fill(A);
  ctx.fillStyle = SPACE; ctx.fill(Ahole);
  ctx.restore();
}
