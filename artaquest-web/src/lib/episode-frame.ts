import type { CastRow, CastSide } from "./api";
import { timelineRows } from "./cast-frame";
import { C, aimDir, arrowReachMax, cosmos, drawArta, honourPill, ledge, point, wordmark, wrapN, type Arrow, type Pose } from "./cast-brand";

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
  /** Academic show: Arta's pose this frame, from an ArtaDirector the caller steps once per frame. */
  arta?: { pose: Pose; arrow: Arrow | null } | null;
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

/** The academic frame's geometry, exported so the test can check that Arta's feet are on the
 *  plate's lid and nothing it draws reaches a window or a line of text. */
export const ACADEMIC = {
  top: 150, win: { w: 912, h: 513, xa: 32, xb: 976 },
  plate: { x: 32, y: 800, w: FRAME_W - 64, h: 248 },
  text: 72,
  /** Arta at the plate's RIGHT end, facing back into the text it points at */
  arta: { x: FRAME_W - 64 - 96, h: 124, aimDeg: 70, facing: -1 as const },
  /** how far the arrow may fly at 30 fps inside the motion ceiling, kept short of the text */
  arrowReach: Math.min(80, arrowReachMax(30)),
} as const;

/** The academic lower-third: the name on one plate, the department under it, the honour as a
 *  Rare-purple award pill beside the department. `k` (0..1) slides it up 24 px and fades it in. */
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
  ctx.font = `600 36px ${BODY}`;
  sub = (sub || "").trim();
  const pillW = honour ? (() => { ctx.save(); ctx.font = `800 22px ${DISPLAY}`; const w = ctx.measureText(honour.toUpperCase()).width + 22 * 0.7 * 2 + 22 * 0.9; ctx.restore(); return w; })() : 0;
  const subMax = Math.max(0, ww - 10 - 44 - (pillW ? pillW + 16 : 0));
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
    let x = left + 8;
    if (sub) {
      ctx.fillStyle = C.plate;
      ctx.fillRect(x, top, 20 + subW + 24, subH);
      ctx.save();
      ctx.beginPath(); ctx.rect(x, top, 20 + subW + 24, subH); ctx.clip();
      ctx.fillStyle = C.ink1;
      ctx.font = `600 36px ${BODY}`;
      ctx.fillText(sub, x + 20, top + 40);
      ctx.restore();
      x += 20 + subW + 24 + 12;
    }
    if (honour) {
      ctx.fillStyle = C.plate;
      roundRect(ctx, x - 4, top + 4, pillW + 8, subH - 8, (subH - 8) / 2); ctx.fill();
      honourPill(ctx, honour, x, top + (subH - 22 * 1.75) / 2, 22);
    }
  }
  ctx.restore();
}

/** The honour as it airs — Bilkent's own words, a proper noun ("High Honor"), from the server's
 *  `line` ("Department · High Honor") or the raw key. */
export function honourLabel(g: EpisodeSpec["guest"]): string {
  const h = (g?.honor || "").trim();
  if (h === "high_honor") return "High Honor";
  if (h === "honor") return "Honor";
  return h;
}

/**
 * THE ACADEMIC FRAME (Orbit v2) — the cosmos; the wordmark and the university over two windows of
 * the kit's size (guest left, host right); each lower-third a name plate, the department and — for
 * the guest — the honour as a purple award pill; under the windows ONE fixed plate that carries
 * today's topic, or the audience question the host puts on air. Arta stands on that plate's lid
 * (its feet on a visible border, body in the clear, blocking nothing) and aims at a question when
 * it goes on air. Soft corners (16), Montserrat for display, Inter for reading.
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
  const w = wordmark(ctx, 32, 98, 52);
  const uni = (g?.university || "").trim();
  if (uni) {
    ctx.textAlign = "left";
    ctx.fillStyle = C.ink3;
    ctx.fillRect(32 + w + 24, 66, 2, 36);
    ctx.fillStyle = C.ink2;
    ctx.font = `600 32px ${BODY}`;
    ctx.fillText(uni, 32 + w + 50, 96);
  }
  ctx.textAlign = "right";
  ctx.fillStyle = C.ink3;
  ctx.font = `600 28px ${BODY}`;
  ctx.fillText("youtube.com/@artafather", FRAME_W - 32, 96);
  ctx.textAlign = "left";
  // the plate: fixed in place, so the ledge Arta stands on never moves
  const P = L.plate;
  ctx.save();
  ctx.fillStyle = C.space2;
  roundRect(ctx, P.x, P.y, P.w, P.h, 16); ctx.fill();
  ctx.strokeStyle = C.line; ctx.lineWidth = 2; ctx.stroke();
  ctx.restore();
  ledge(ctx, P.x + 16, P.x + P.w - 16, P.y, 3, "#3A3A44");
  const q = (input.question || "").trim();
  const qk = input.questionK ?? (q ? 1 : 0);
  const topic = (g?.topic || "").trim();
  const label = (t: string, color: string) => {
    ctx.font = `800 26px ${DISPLAY}`;
    ctx.fillStyle = color;
    ctx.fillText(t, L.text, P.y + 56);
  };
  if (topic && qk < 1) {
    ctx.save();
    ctx.globalAlpha = 1 - qk;
    label("TODAY’S TOPIC", C.yangInk);
    ctx.fillStyle = C.ink1;
    ctx.font = `700 48px ${DISPLAY}`;
    wrapN(ctx, topic, P.w - (L.text - P.x) - 220, 2).forEach((l, i) => ctx.fillText(l, L.text, P.y + 122 + i * 60));
    ctx.restore();
  }
  if (q && qk > 0) {
    ctx.save();
    ctx.globalAlpha = qk;
    label("AUDIENCE QUESTION", C.yangInk);
    ctx.fillStyle = C.ink1;
    ctx.font = `600 42px ${BODY}`;
    wrapN(ctx, q, P.w - (L.text - P.x) - 220, 3).forEach((l, i) => ctx.fillText(l, L.text, P.y + 114 + i * 54));
    ctx.restore();
  }
  // Arta, on the lid, left of the text column
  const arta = input.arta;
  if (arta) drawArta(ctx, arta.pose, P.x + L.arta.x, P.y, L.arta.h, { arrow: arta.arrow ? { ...arta.arrow, reach: L.arrowReach } : null });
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

/** The academic thumbnail's geometry (exported for the test and the channel-art template). */
export const THUMB_ACADEMIC = { photoW: 500, col: 556, right: THUMB_W - 44, ledgeY: 640, arta: { h: 184, aimDeg: 112 } } as const;

/**
 * THE ACADEMIC THUMBNAIL (Orbit v2). The guest's portrait fills the left, desaturated, fading into
 * the cosmos; on the right the wordmark, the honour as a purple award pill, the guest's NAME (the
 * hook), the department in blue, the topic, and along the bottom a ledge with Arta standing at its
 * end, aiming back at the name with one arrow in flight. Every text slot wraps and ellipsises
 * rather than overflowing, so the same drawing is the template and the finished thumbnail.
 */
function drawAcademicThumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, a: CanvasImageSource | null): void {
  const T = THUMB_ACADEMIC, g = spec.guest;
  cosmos(ctx, THUMB_W, THUMB_H);
  ctx.save();
  ctx.beginPath(); ctx.rect(0, 0, T.photoW, THUMB_H); ctx.clip();
  ctx.fillStyle = WINDOW; ctx.fillRect(0, 0, T.photoW, THUMB_H);
  if (a) { ctx.filter = "grayscale(1) contrast(1.05)"; coverInto(ctx, a, 0, 0, T.photoW, THUMB_H, 0.5, 0.3); ctx.filter = "none"; }
  else { const bw = 760, bh = bw * 513 / 912; bust(ctx, (T.photoW - bw) / 2, THUMB_H - bh, bw, bh); }
  const fade = ctx.createLinearGradient(T.photoW - 140, 0, T.photoW, 0);
  fade.addColorStop(0, "rgba(13,13,15,0)"); fade.addColorStop(1, "rgba(13,13,15,1)");
  ctx.fillStyle = fade; ctx.fillRect(T.photoW - 140, 0, 140, THUMB_H);
  ctx.restore();
  const x = T.col, max = T.right - x;
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  wordmark(ctx, x, 92, 46);
  let y = 124;
  const hon = honourLabel(g);
  let px = x;
  if (hon) px += honourPill(ctx, hon, x, y, 24) + 16;
  const uni = (g?.university || "").replace(/ University$/i, "").trim();
  if (uni) { ctx.fillStyle = C.ink2; ctx.font = `700 26px ${DISPLAY}`; ctx.textBaseline = "middle"; ctx.fillText(uni.toUpperCase(), px, y + 21 + 1); ctx.textBaseline = "alphabetic"; }
  y += 42 + 78;
  ctx.fillStyle = C.ink1;
  ctx.font = `800 76px ${DISPLAY}`;
  let nameLines = wrapN(ctx, (spec.a.name || "").trim() || "Guest", max, 2);
  if (nameLines.length > 1 || ctx.measureText(nameLines[0]).width > max) { ctx.font = `800 64px ${DISPLAY}`; nameLines = wrapN(ctx, (spec.a.name || "").trim(), max, 2); }
  const nlh = ctx.font.startsWith("800 64") ? 70 : 82;
  for (const l of nameLines) { ctx.fillText(l, x, y); y += nlh; }
  y += 6;
  ctx.fillStyle = C.yinInk;
  ctx.font = `700 36px ${DISPLAY}`;
  for (const l of wrapN(ctx, g?.department || "", max, 1)) { ctx.fillText(l, x, y); y += 52; }
  y += 6;
  ctx.fillStyle = C.ink2;
  ctx.font = `600 32px ${BODY}`;
  const topic = (g?.topic || "").trim();
  const room = 3;
  for (const l of wrapN(ctx, topic ? `“${topic}”` : "", max - 120, room)) { ctx.fillText(l, x, y); y += 42; }
  // the ledge, Arta at its end facing back into the column, and the channel under it
  ledge(ctx, x, T.right, T.ledgeY, 3, "#3A3A44");
  const pose = { ...point(T.arta.aimDeg, 1), face: -1 };
  drawArta(ctx, pose, T.right - 40, T.ledgeY, T.arta.h, { arrow: { age: 0.32, dir: aimDir(T.arta.aimDeg, -1), reach: 90 } });
  ctx.fillStyle = C.ink3;
  ctx.font = `600 24px ${BODY}`;
  ctx.fillText("LIVE ON YOUTUBE  ·  @artafather", x, T.ledgeY + 44);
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
