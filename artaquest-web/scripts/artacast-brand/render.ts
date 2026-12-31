/**
 * ArtaCast channel art + sample frames, drawn with the SAME code the live frame uses
 * (src/lib/cast-brand.ts, src/lib/episode-frame.ts). No mascot figure anywhere: the show's mark is
 * the abstract orbit mark (Arta's decision, 2026-12-07). Bundled and run in headless Chrome by
 * gen.mjs; nothing here ships in the app.
 */
import { C, BODY, DISPLAY, CuePulse, cosmos, markReach, orbitMark, wordmark } from "../../src/lib/cast-brand";
import { segmentCue, THUMB_H, THUMB_W, FRAME_H, FRAME_W, drawEpisodeFrame, drawThumbnail, episodeRows, type EpisodeSpec } from "../../src/lib/episode-frame";

/** Banner type sizes, and the scale a 375 px-wide phone shows the 1546 px safe area at. */
export const BANNER_TYPE = { mark: 192, gap: 36, wordmark: 144, tracking: -0.02, kern: 0, subtitle: 48, subWeight: 600, subGap: 20, subInk: "#E6E6EC", phoneScale: 375 / 1546 } as const;
/** Broad channel subtitles (no school or city framing): primary if flush at ≥ −0.01 em, else fallback. */
export const BANNER_SUBTITLES = ["Live Conversations & Ideas", "Conversations & Big Ideas"] as const;
/** Real host portrait slot inside the 1546×423 safe area (feathered into cosmos; never a generated face). */
export const BANNER_HOST = { w: 240, gap: 36, featherL: 72, featherR: 48, focusX: 0.5, focusY: 0.22, backlightR: 170, backlightA: 0.22 } as const;
/** YouTube's crop bands on the 2560×1440 banner: mobile+all 1546×423, tablet 1855×423, desktop 2560×423. */
export const BANNER_BANDS = { mobile: { w: 1546, h: 423 }, tablet: { w: 1855, h: 423 }, desktop: { w: 2560, h: 423 } } as const;
/** The orbit arcs. `inner`: three concentric ellipses CONTAINED in the 1546×423 mobile safe area
 *  (the outermost 1440 wide — tips at x = 560 / 2000, 53 px inside the edge — and ≤ 180 px tall),
 *  2 px at 22% white, with a 12 px Yang node at x = 600 and a 12 px Yin node at x = 1960 (clear of
 *  the lockup + host portrait). `wings`: very faint 1 px arcs in the desktop wings only (x < 500,
 *  x > 2060), clear of the bottom-right 360×64 corner of the desktop strip where YouTube puts the
 *  channel links. */
export const BANNER_ARCS = {
  inner: { rings: [[640, 120], [680, 150], [720, 180]], stroke: 2, alpha: 0.22, node: 12, glow: 28, glowAlpha: 0.35, nodeX: 680 },
  wings: { rings: [[900, 150], [1020, 180], [1140, 210]], stroke: 1, color: "#26262C", limits: [500, 2060] },
} as const;

export type BannerMetrics = {
  subtitlePx: number; subtitle: string; subtitleTracking: number; subtitleFlush: number; markGap: number;
  marginLeft: number; marginRight: number; marginTop: number; marginBottom: number; inSafe: boolean;
  hasHost: boolean;
  /** every inner ring and node sits inside the mobile safe area with breathing room, the wing arcs
   *  keep out of the desktop strip's bottom-right link corner, and the arcs + nodes stay clear of the lockup */
  arcsOk: boolean; arcClear: number;
};

function imageSize(img: CanvasImageSource): [number, number] {
  const el = img as HTMLImageElement;
  if (typeof el.naturalWidth === "number" && el.naturalWidth > 0) return [el.naturalWidth, el.naturalHeight];
  const cv = img as HTMLCanvasElement;
  if (typeof cv.width === "number" && cv.width > 0) return [cv.width, cv.height];
  return [1, 1];
}

/** Real host photo graded in Orbit v2 (warm Yang key, cool Yin screen backlight) and feathered
 *  seamlessly into #0D0D0F cosmos on all four edges inside the 1546×423 safe strip. */
function drawBannerHost(ctx: CanvasRenderingContext2D, host: CanvasImageSource, x: number, y: number, w: number, h: number): void {
  const H = BANNER_HOST;
  const [sw, sh] = imageSize(host);
  const s = Math.max(w / sw, h / sh);
  const dw = sw * s, dh = sh * s;
  ctx.save();
  ctx.beginPath(); ctx.rect(x, y, w, h); ctx.clip();
  // real photo, cover-fitted with upper-center focus so face and eyes stay framed
  ctx.filter = "contrast(1.12) saturate(1.04)";
  ctx.drawImage(host, x + (w - dw) * H.focusX, y + (h - dh) * H.focusY, dw, dh);
  ctx.filter = "none";
  // subtle warm Yang key light
  ctx.save();
  ctx.globalCompositeOperation = "soft-light";
  const key = ctx.createRadialGradient(x + w * 0.42, y + h * 0.34, 0, x + w * 0.42, y + h * 0.34, w * 0.85);
  key.addColorStop(0, "rgba(255,166,66,0.45)"); key.addColorStop(1, "rgba(255,166,66,0)");
  ctx.fillStyle = key; ctx.fillRect(x, y, w, h);
  ctx.restore();
  // cool Yin backlight via screen compositing AFTER drawImage so opaque photos do not occlude it
  ctx.save();
  ctx.globalCompositeOperation = "screen";
  const bl = ctx.createRadialGradient(x + w * 0.52, y + h * 0.34, 0, x + w * 0.52, y + h * 0.34, H.backlightR);
  bl.addColorStop(0, `rgba(66,166,255,${H.backlightA})`); bl.addColorStop(1, "rgba(66,166,255,0)");
  ctx.fillStyle = bl; ctx.fillRect(x, y, w, h);
  ctx.restore();
  // feather left, right, top and bottom to full cosmos #0D0D0F opacity so no box seams appear
  const fL = ctx.createLinearGradient(x, 0, x + H.featherL, 0);
  fL.addColorStop(0, "rgba(13,13,15,1)"); fL.addColorStop(1, "rgba(13,13,15,0)");
  ctx.fillStyle = fL; ctx.fillRect(x, y, H.featherL, h);
  const fR = ctx.createLinearGradient(x + w - H.featherR, 0, x + w, 0);
  fR.addColorStop(0, "rgba(13,13,15,0)"); fR.addColorStop(1, "rgba(13,13,15,1)");
  ctx.fillStyle = fR; ctx.fillRect(x + w - H.featherR, y, H.featherR, h);
  const fT = ctx.createLinearGradient(0, y, 0, y + 28);
  fT.addColorStop(0, "rgba(13,13,15,1)"); fT.addColorStop(1, "rgba(13,13,15,0)");
  ctx.fillStyle = fT; ctx.fillRect(x, y, w, 28);
  const fB = ctx.createLinearGradient(0, y + h - 36, 0, y + h);
  fB.addColorStop(0, "rgba(13,13,15,0)"); fB.addColorStop(1, "rgba(13,13,15,1)");
  ctx.fillStyle = fB; ctx.fillRect(x, y + h - 36, w, 36);
  ctx.restore();
}

/** The orbit arcs: the inner set (inside the mobile safe area, left and right of the lockup, each
 *  fading out over its last 60 px so it never ends on a hard cut) with a Yang node on the left and
 *  a Yin node on the right and a soft glow each, and the faint wing set. `lx`/`rx` are the lockup's
 *  clear edges. Returns the nodes' positions and whether the wing arcs avoid the link corner. */
function orbitArcs(ctx: CanvasRenderingContext2D, W: number, H: number, lx: number, rx: number): { nodes: number[][]; wingsClear: boolean } {
  const cx = W / 2, cy = H / 2, I = BANNER_ARCS.inner, Wg = BANNER_ARCS.wings;
  // the wings first: only outside x 500…2060, and never in the strip's bottom-right 360×64 corner
  ctx.save();
  ctx.beginPath(); ctx.rect(0, 0, Wg.limits[0], H); ctx.rect(Wg.limits[1], 0, W - Wg.limits[1], H); ctx.clip();
  ctx.strokeStyle = Wg.color; ctx.lineWidth = Wg.stroke;
  for (const [a, b] of Wg.rings) { ctx.beginPath(); ctx.ellipse(cx, cy, a, b, 0, 0, Math.PI * 2); ctx.stroke(); }
  ctx.restore();
  let wingsClear = true;
  for (const [a, b] of Wg.rings) for (let x = W - 360; x <= W; x += 4) { const dx = x - cx; if (Math.abs(dx) < a && cy + b * Math.sqrt(1 - (dx / a) ** 2) >= cy + 212 - 64 && x >= Wg.limits[1]) wingsClear = false; }
  // the inner set
  ctx.save();
  ctx.beginPath(); ctx.rect(0, 0, lx, H); ctx.rect(rx, 0, W - rx, H); ctx.clip();
  const fade = ctx.createLinearGradient(0, 0, W, 0), c = (a: number) => `rgba(255,255,255,${a})`;
  fade.addColorStop(0, c(I.alpha)); fade.addColorStop((lx - 60) / W, c(I.alpha)); fade.addColorStop(lx / W, c(0));
  fade.addColorStop(rx / W, c(0)); fade.addColorStop((rx + 60) / W, c(I.alpha)); fade.addColorStop(1, c(I.alpha));
  ctx.strokeStyle = fade; ctx.lineWidth = I.stroke;
  for (const [a, b] of I.rings) { ctx.beginPath(); ctx.ellipse(cx, cy, a, b, 0, 0, Math.PI * 2); ctx.stroke(); }
  const [ra, rb] = I.rings[I.rings.length - 1];
  const tt = Math.acos(I.nodeX / ra); // the outer ring at x = cx ∓ nodeX
  const nodes = [[cx - I.nodeX, cy - rb * Math.sin(tt)], [cx + I.nodeX, cy + rb * Math.sin(tt)]];
  [C.yang, C.yin].forEach((col, i) => {
    const [x, y] = nodes[i];
    const g = ctx.createRadialGradient(x, y, 0, x, y, I.glow);
    const rgb = i === 0 ? "255,166,66" : "66,166,255";
    g.addColorStop(0, `rgba(${rgb},${I.glowAlpha})`); g.addColorStop(1, `rgba(${rgb},0)`);
    ctx.fillStyle = g; ctx.beginPath(); ctx.arc(x, y, I.glow, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = col; ctx.beginPath(); ctx.arc(x, y, I.node / 2, 0, Math.PI * 2); ctx.fill();
  });
  ctx.restore();
  return { nodes, wingsClear };
}

/** YouTube banner 2560×1440: one lockup (192 px orbit mark, 36 px gap, 144 px ArtaCast wordmark
 *  over a broad 48 px subtitle with no school or city names) paired with Arash's real portrait
 *  (feathered into cosmos) inside the 1546×423 safe area every device shows. No URL. */
export function banner(ctx: CanvasRenderingContext2D, showSafe = false, host: CanvasImageSource | null = null): BannerMetrics {
  const W = 2560, H = 1440, SW = BANNER_BANDS.mobile.w, SH = BANNER_BANDS.mobile.h, sx = (W - SW) / 2, sy = (H - SH) / 2;
  const T = BANNER_TYPE;
  const ls = (px: number) => { (ctx as unknown as { letterSpacing: string }).letterSpacing = `${px.toFixed(3)}px`; };
  cosmos(ctx, W, H);
  ctx.font = `800 ${T.wordmark}px ${DISPLAY}`;
  ls(T.tracking * T.wordmark);
  const w0 = ctx.measureText("ArtaCast").width - T.kern * T.wordmark;
  ls(0);
  // the subtitle: flush with the wordmark's right edge by tracking (−0.01 … +0.04 em), the full
  // line if that holds, else the short one
  ctx.font = `${T.subWeight} ${T.subtitle}px ${BODY}`;
  let sub: string = BANNER_SUBTITLES[1], track = 0;
  const fit = (t: string) => (w0 - 4 - ctx.measureText(t).width) / (t.length - 1) / T.subtitle; // em
  for (const t of BANNER_SUBTITLES) { const e = fit(t); if (e >= -0.01 && e <= 0.04) { sub = t; track = e; break; } }
  if (track === 0 && sub === BANNER_SUBTITLES[1]) track = Math.max(-0.01, Math.min(0.04, fit(sub)));
  ls(track * T.subtitle);
  const w1 = ctx.measureText(sub).width + track * T.subtitle * -1; // ink width: no trailing space
  ls(0);
  const textW = Math.max(w0, w1);
  const capW = T.wordmark * 0.7, subCap = T.subtitle * 0.73;
  const textH = capW + T.subGap + subCap;
  const lockupW = T.mark + T.gap + textW;
  const hasHost = Boolean(host);
  const groupW = hasHost ? lockupW + BANNER_HOST.gap + BANNER_HOST.w : lockupW;
  const gx = sx + (SW - groupW) / 2;
  const tx = gx + T.mark + T.gap;
  const cy = sy + SH / 2;
  const lx = gx - 56, rx = gx + groupW + 56;
  const arcs = orbitArcs(ctx, W, H, lx, rx);
  if (host) drawBannerHost(ctx, host, gx + lockupW + BANNER_HOST.gap, sy, BANNER_HOST.w, SH);
  orbitMark(ctx, gx + T.mark / 2, cy, T.mark);
  const top = cy - textH / 2;
  wordmark(ctx, tx - 4, top + capW, T.wordmark, "left", T.tracking, T.kern);
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  ctx.fillStyle = T.subInk;
  ctx.font = `${T.subWeight} ${T.subtitle}px ${BODY}`;
  ls(track * T.subtitle);
  ctx.fillText(sub, tx, top + capW + T.subGap + subCap);
  ls(0);
  if (showSafe) {
    ctx.save(); ctx.lineWidth = 4;
    // desktop 2560×423: horizontal crop guides across the full width
    ctx.setLineDash([]); ctx.strokeStyle = "#ffd23b";
    for (const y of [Math.floor(sy), Math.ceil(sy + SH)]) { ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(W, y); ctx.stroke(); }
    // tablet 1855×423: vertical guides
    ctx.setLineDash([16, 12]); ctx.strokeStyle = "#3bd2ff";
    const tl = Math.floor((W - BANNER_BANDS.tablet.w) / 2);
    for (const x of [tl, W - tl]) { ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, H); ctx.stroke(); }
    // mobile + all devices 1546×423
    ctx.setLineDash([16, 12]); ctx.strokeStyle = "#ff3b3b";
    ctx.strokeRect(sx, sy, SW, SH);
    ctx.setLineDash([]); ctx.fillStyle = "#ffd23b"; ctx.font = `600 28px ${BODY}`; ctx.textAlign = "left";
    ctx.fillText(`desktop 2560×423 · y=${Math.floor(sy)}…${Math.ceil(sy + SH)}`, 24, sy - 14);
    ctx.fillStyle = "#3bd2ff"; ctx.fillText(`tablet x=${tl}`, tl + 12, sy - 52);
    ctx.fillStyle = "#ff3b3b"; ctx.fillText("mobile + all 1546×423", sx + 12, sy + SH + 40);
    ctx.restore();
  }
  const groupTop = Math.min(top, cy - T.mark / 2), groupBot = Math.max(top + textH, cy + T.mark / 2);
  const mL = gx - sx, mR = sx + SW - (gx + groupW);
  const [n0, n1] = arcs.nodes;
  const I = BANNER_ARCS.inner;
  const tipL = W / 2 - Math.max(...I.rings.map((r) => r[0])), tipR = W / 2 + Math.max(...I.rings.map((r) => r[0]));
  const ryMax = Math.max(...I.rings.map((r) => r[1]));
  // everything inside the 1546×423 area with ≥ 40 px (sides) / 24 px (top, bottom) of breathing room,
  // glows included, and both Yang/Yin nodes clear of the lockup clip [lx, rx]
  const inner = tipL >= sx + 40 && tipR <= sx + SW - 40 && ryMax <= SH / 2 - 24
    && n0[0] - I.glow >= sx + 40 && n1[0] + I.glow <= sx + SW - 40
    && n0[0] + I.glow <= lx && n1[0] - I.glow >= rx
    && [n0, n1].every((n) => n[1] - I.glow >= sy && n[1] + I.glow <= sy + SH);
  const leftReach = tipL;
  return {
    subtitlePx: T.subtitle * T.phoneScale, subtitle: sub, subtitleTracking: track, subtitleFlush: (tx + w1) - (tx - 4 + w0), markGap: T.gap, arcsOk: inner && arcs.wingsClear,
    arcClear: lx >= leftReach ? 56 : 0,
    marginLeft: mL, marginRight: mR, marginTop: groupTop - sy, marginBottom: sy + SH - groupBot,
    inSafe: mL >= 40 && mR >= 40 && groupTop >= sy + 24 && groupBot <= sy + SH - 24,
    hasHost,
  };
}

/** Square avatar / podcast cover at `S` px (designed on 800): the orbit mark alone — the Yin ring
 *  with its gap, the solid Yang core at the exact centre, the Rare star in the gap — on a radial
 *  fill, space-2 at the centre to space-1 at the circle's edge. No outer ring (it sat on the crop
 *  boundary and clipped unevenly), no corner glows, no text, no figure. The mark's ring ink is
 *  67% of the square (536/800); the circle crop clears every pixel of ink. */
export function avatar(ctx: CanvasRenderingContext2D, S: number, showSafe = false) {
  const k = S / 800;
  const g = ctx.createRadialGradient(S / 2, S / 2, 0, S / 2, S / 2, S / 2);
  g.addColorStop(0, C.space2); g.addColorStop(1, C.space1);
  ctx.fillStyle = C.space1; ctx.fillRect(0, 0, S, S);
  ctx.fillStyle = g; ctx.fillRect(0, 0, S, S);
  orbitMark(ctx, S / 2 + AVATAR_NUDGE[0] * k, S / 2 + AVATAR_NUDGE[1] * k, AVATAR_MARK * k);
  if (showSafe) {
    ctx.save(); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 3 * k; ctx.setLineDash([12 * k, 8 * k]);
    ctx.beginPath(); ctx.arc(S / 2, S / 2, S / 2, 0, Math.PI * 2); ctx.stroke();
    ctx.strokeStyle = "#ffd23b"; ctx.beginPath(); ctx.arc(S / 2, S / 2, markReach(AVATAR_MARK * k) + Math.hypot(AVATAR_NUDGE[0], AVATAR_NUDGE[1]) * k, 0, Math.PI * 2); ctx.stroke();
    ctx.restore();
  }
}
/** The mark's nominal width (ring + star box) on the 800 px avatar: 658 — the ring's ink is 536. */
export const AVATAR_MARK = 658;
/** The optical centring shift on the 800 px avatar, px (right, up): the ink's mass sat at (−13.6, +12.5) from
 *  the centre (measured), so the mark moves (+14, −10). The mark itself is unchanged. */
export const AVATAR_NUDGE: readonly [number, number] = [14, -10];

const sampleSpec = (name: string, dept: string, honor: string, topic: string): EpisodeSpec => ({
  meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", host_name: "Arash Ashrafnejad",
  a: { uid: 3, name, subtitle: "", born: "", place: "", photo: "", rows: [] },
  b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] },
  guest: { university: "Bilkent University", department: dept, honor, level: "4th year", topic, line: "" },
});

export const TEMPLATE = sampleSpec("Guest Full Name", "Department", "high_honor", "Setup line. Second line. The hook.");
export const SAMPLE = sampleSpec("Elif Demir", "Computer Science", "high_honor", "4 finals. 1 week. Zero burnout.");

export function thumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, photo: CanvasImageSource | null) {
  return drawThumbnail(ctx, spec, photo, null);
}

/** A sample live frame: `question` on air or not, `t` s after its segment began (the accent bar's
 *  one-time pulse stepped by the real CuePulse). */
export function frame(ctx: CanvasRenderingContext2D, guest: CanvasImageSource | null, host: CanvasImageSource | null, question: string, t: number, askedBy = "") {
  const p = new CuePulse(false);
  const cue = segmentCue(question, SAMPLE.guest?.topic || "");
  let pulse = p.step(0, cue);
  for (let i = 0; i < Math.round(t * 30); i++) pulse = p.step(1 / 30, cue);
  drawEpisodeFrame(ctx, SAMPLE, episodeRows(SAMPLE), {
    a: guest, b: null, host, cursorA: 0, cursorB: -1, names: true, question, questionK: question ? 1 : 0, namesK: 1, pulse, askedBy,
  });
}

export const SIZES = { banner: [2560, 1440], frame: [FRAME_W, FRAME_H], thumb: [THUMB_W, THUMB_H] } as const;
