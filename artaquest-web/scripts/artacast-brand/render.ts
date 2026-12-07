/**
 * ArtaCast channel art + sample frames, drawn with the SAME code the live frame uses
 * (src/lib/cast-brand.ts, src/lib/episode-frame.ts). No mascot figure anywhere: the show's mark is
 * the abstract orbit mark (Arta's decision, 2026-12-07). Bundled and run in headless Chrome by
 * gen.mjs; nothing here ships in the app.
 */
import { C, BODY, DISPLAY, CuePulse, cosmos, markReach, orbitMark, wordmark } from "../../src/lib/cast-brand";
import { segmentCue, THUMB_H, THUMB_W, FRAME_H, FRAME_W, drawEpisodeFrame, drawThumbnail, episodeRows, type EpisodeSpec } from "../../src/lib/episode-frame";

/** Banner type sizes (round 6), and the scale a 375 px-wide phone shows the 1546 px safe area at. */
export const BANNER_TYPE = { mark: 260, gap: 46, wordmark: 152, tracking: -0.02, kern: 0.015, subtitle: 52, subGap: 24, phoneScale: 375 / 1546 } as const;
/** The subtitle: the full line if it can sit flush under the wordmark at ≥ −0.01 em tracking, else the short one. */
export const BANNER_SUBTITLES = ["Bilkent Honor & High Honor Interviews", "Bilkent Honor & High Honor"] as const;
/** YouTube's crop bands on the 2560×1440 banner: mobile+all 1546×423, tablet 1855×423, desktop 2560×423. */
export const BANNER_BANDS = { mobile: { w: 1546, h: 423 }, tablet: { w: 1855, h: 423 }, desktop: { w: 2560, h: 423 } } as const;
/** The orbit arcs: three concentric ellipses on the banner's centre whose tips reach x = 680, 550
 *  and 420 (left) and 1880, 2010 and 2140 (right), all inside the desktop strip y 508–932. */
export const BANNER_ARCS = { rings: [[600, 150], [730, 180], [860, 210]], stroke: 2, alpha: 0.15, node: 12, glow: 28, glowAlpha: 0.35 } as const;

export type BannerMetrics = {
  subtitlePx: number; subtitle: string; subtitleTracking: number; subtitleFlush: number; markGap: number;
  marginLeft: number; marginRight: number; marginTop: number; marginBottom: number; inSafe: boolean;
  /** the arcs stay in y 508–932, their nodes sit in x 420–680 / 1880–2140, and they keep clear of the lockup */
  arcsOk: boolean; arcClear: number;
};

/** The orbit arcs, left and right of the lockup: thin white arcs at 15%, a 12 px Yang node on the
 *  left and a Yin one on the right, each with a soft 28 px glow. Clipped to x < `lx` and x > `rx`
 *  so they never touch the lockup. Returns the nodes' positions. */
function orbitArcs(ctx: CanvasRenderingContext2D, W: number, H: number, lx: number, rx: number): { nodes: number[][]; ymin: number; ymax: number } {
  const cx = W / 2, cy = H / 2, A = BANNER_ARCS;
  ctx.save();
  ctx.beginPath(); ctx.rect(0, 0, lx, H); ctx.rect(rx, 0, W - rx, H); ctx.clip();
  // the arcs fade out over their last 60 px before the lockup instead of ending on a hard cut
  const fade = ctx.createLinearGradient(0, 0, W, 0), c = (a: number) => `rgba(255,255,255,${a})`;
  fade.addColorStop(0, c(A.alpha)); fade.addColorStop((lx - 60) / W, c(A.alpha)); fade.addColorStop(lx / W, c(0));
  fade.addColorStop(rx / W, c(0)); fade.addColorStop((rx + 60) / W, c(A.alpha)); fade.addColorStop(1, c(A.alpha));
  ctx.strokeStyle = fade; ctx.lineWidth = A.stroke;
  for (const [a, b] of A.rings) { ctx.beginPath(); ctx.ellipse(cx, cy, a, b, 0, 0, Math.PI * 2); ctx.stroke(); }
  const at = (ring: number, t: number) => [cx + A.rings[ring][0] * Math.cos(t), cy + A.rings[ring][1] * Math.sin(t)];
  const nodes = [at(1, Math.PI + 0.45), at(2, 0.5)];
  [C.yang, C.yin].forEach((col, i) => {
    const [x, y] = nodes[i];
    const g = ctx.createRadialGradient(x, y, 0, x, y, A.glow);
    const rgb = i === 0 ? "255,166,66" : "66,166,255";
    g.addColorStop(0, `rgba(${rgb},${A.glowAlpha})`); g.addColorStop(1, `rgba(${rgb},0)`);
    ctx.fillStyle = g; ctx.beginPath(); ctx.arc(x, y, A.glow, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = col; ctx.beginPath(); ctx.arc(x, y, A.node / 2, 0, Math.PI * 2); ctx.fill();
  });
  ctx.restore();
  const ys = A.rings.map(([, b]) => b);
  return { nodes, ymin: cy - Math.max(...ys), ymax: cy + Math.max(...ys) };
}

/** YouTube banner 2560×1440: ONE lockup — a 260 px orbit mark, a 46 px gap, then the ArtaCast
 *  wordmark (152 px, −0.02 em, a–C kerned) over the subtitle (Inter Medium 52, #E4E4E7, 24 px under
 *  the wordmark's baseline) whose right edge is flush with the wordmark's — centred in the 1546×423
 *  safe area every device shows. No URL. Visible orbit arcs at 15% frame the lockup on desktop and
 *  tablet. */
export function banner(ctx: CanvasRenderingContext2D, showSafe = false): BannerMetrics {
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
  ctx.font = `500 ${T.subtitle}px ${BODY}`;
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
  const groupW = T.mark + T.gap + textW;
  const gx = sx + (SW - groupW) / 2;
  const tx = gx + T.mark + T.gap;
  const cy = sy + SH / 2;
  const arcs = orbitArcs(ctx, W, H, gx - 56, gx + groupW + 56);
  orbitMark(ctx, gx + T.mark / 2, cy, T.mark);
  const top = cy - textH / 2;
  wordmark(ctx, tx - 4, top + capW, T.wordmark, "left", T.tracking, T.kern);
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  ctx.fillStyle = "#E4E4E7";
  ctx.font = `500 ${T.subtitle}px ${BODY}`;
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
  const A = BANNER_ARCS;
  const nodesOk = n0[0] >= 420 && n0[0] <= 680 && n1[0] >= 1880 && n1[0] <= 2140 && [n0, n1].every((n) => n[1] >= sy && n[1] <= sy + SH);
  const leftReach = W / 2 - A.rings[0][0]; // the innermost tip: x = 680
  return {
    subtitlePx: T.subtitle * T.phoneScale, subtitle: sub, subtitleTracking: track, subtitleFlush: (tx + w1) - (tx - 4 + w0), markGap: T.gap, arcsOk: nodesOk && arcs.ymin >= sy && arcs.ymax <= sy + SH,
    arcClear: gx - leftReach,
    marginLeft: mL, marginRight: mR, marginTop: groupTop - sy, marginBottom: sy + SH - groupBot,
    inSafe: mL >= 40 && mR >= 40 && groupTop >= sy + 24 && groupBot <= sy + SH - 24,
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
  orbitMark(ctx, S / 2, S / 2, AVATAR_MARK * k);
  if (showSafe) {
    ctx.save(); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 3 * k; ctx.setLineDash([12 * k, 8 * k]);
    ctx.beginPath(); ctx.arc(S / 2, S / 2, S / 2, 0, Math.PI * 2); ctx.stroke();
    ctx.strokeStyle = "#ffd23b"; ctx.beginPath(); ctx.arc(S / 2, S / 2, markReach(AVATAR_MARK * k), 0, Math.PI * 2); ctx.stroke();
    ctx.restore();
  }
}
/** The mark's nominal width (ring + star box) on the 800 px avatar: 658 — the ring's ink is 536. */
export const AVATAR_MARK = 658;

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
