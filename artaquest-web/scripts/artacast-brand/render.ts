/**
 * ArtaCast channel art + sample frames, drawn with the SAME code the live frame uses
 * (src/lib/cast-brand.ts, src/lib/episode-frame.ts). No mascot figure anywhere: the show's mark is
 * the abstract orbit mark (Arta's decision, 2026-12-07). Bundled and run in headless Chrome by
 * gen.mjs; nothing here ships in the app.
 */
import { C, BODY, DISPLAY, CuePulse, cosmos, orbitMark, wordmark } from "../../src/lib/cast-brand";
import { segmentCue, THUMB_H, THUMB_W, FRAME_H, FRAME_W, drawEpisodeFrame, drawThumbnail, episodeRows, type EpisodeSpec } from "../../src/lib/episode-frame";

/** Banner type sizes (round 5), and the scale a 375 px-wide phone shows the 1546 px safe area at. */
export const BANNER_TYPE = { mark: 260, gap: 48, wordmark: 132, tracking: -0.02, kern: 0.015, subtitle: 48, subGap: 18, phoneScale: 375 / 1546 } as const;
/** YouTube's crop bands on the 2560×1440 banner: mobile+all 1546×423, tablet 1855×423, desktop 2560×423. */
export const BANNER_BANDS = { mobile: { w: 1546, h: 423 }, tablet: { w: 1855, h: 423 }, desktop: { w: 2560, h: 423 } } as const;

export type BannerMetrics = {
  subtitlePx: number; markGap: number; marginLeft: number; marginRight: number; marginTop: number; marginBottom: number; inSafe: boolean;
  /** the arcs and dots stay in the desktop wings (x < 507 or x > 2053) */
  arcsInWings: boolean;
};

/** The desktop-wing orbit arcs: three thin concentric ellipses (a 6° tilt) in space-3, clipped to
 *  the wings outside the 1546 px mobile core, with one 6 px Yang and one 6 px Yin orbital dot. */
function wingArcs(ctx: CanvasRenderingContext2D, W: number, H: number, sx: number, SW: number): boolean {
  const cx = W / 2, cy = H / 2, tilt = -6 * Math.PI / 180;
  const rings = [[1000, 240], [1130, 271], [1260, 302]] as const;
  ctx.save();
  ctx.beginPath(); ctx.rect(0, 0, sx, H); ctx.rect(sx + SW, 0, W - sx - SW, H); ctx.clip();
  ctx.strokeStyle = C.space3; ctx.lineWidth = 1.5;
  for (const [rx, ry] of rings) { ctx.beginPath(); ctx.ellipse(cx, cy, rx, ry, tilt, 0, Math.PI * 2); ctx.stroke(); }
  // an orbital dot on the middle ring at the left wing, one on the outer ring at the right wing
  const at = (rx: number, ry: number, th: number) => [cx + rx * Math.cos(th) * Math.cos(tilt) - ry * Math.sin(th) * Math.sin(tilt), cy + rx * Math.cos(th) * Math.sin(tilt) + ry * Math.sin(th) * Math.cos(tilt)];
  const d1 = at(1130, 271, Math.PI * 0.93), d2 = at(1260, 302, -Math.PI * 0.06);
  ctx.fillStyle = C.yang; ctx.beginPath(); ctx.arc(d1[0], d1[1], 3, 0, Math.PI * 2); ctx.fill();
  ctx.fillStyle = C.yin; ctx.beginPath(); ctx.arc(d2[0], d2[1], 3, 0, Math.PI * 2); ctx.fill();
  ctx.restore();
  return (d1[0] < sx || d1[0] > sx + SW) && (d2[0] < sx || d2[0] > sx + SW);
}

/** YouTube banner 2560×1440: ONE lockup — a 260 px orbit mark, a 48 px gap, then the ArtaCast
 *  wordmark (132 px, −0.02 em, a–C kerned −15) over the subtitle (Inter Medium 48, #E4E4EA, 18 px
 *  under the wordmark's baseline) — centred in the 1546×423 safe area every device shows. No URL
 *  (YouTube's own link row sits under the banner). Thin orbit arcs fill the desktop wings so a wide
 *  screen does not show a logo on a blank slide. */
export function banner(ctx: CanvasRenderingContext2D, showSafe = false): BannerMetrics {
  const W = 2560, H = 1440, SW = BANNER_BANDS.mobile.w, SH = BANNER_BANDS.mobile.h, sx = (W - SW) / 2, sy = (H - SH) / 2;
  const T = BANNER_TYPE;
  cosmos(ctx, W, H);
  const arcsInWings = wingArcs(ctx, W, H, sx, SW);
  const sub = "Bilkent Honor & High Honor Interviews";
  ctx.font = `800 ${T.wordmark}px ${DISPLAY}`;
  (ctx as unknown as { letterSpacing: string }).letterSpacing = `${(T.tracking * T.wordmark).toFixed(2)}px`;
  const w0 = ctx.measureText("ArtaCast").width - T.kern * T.wordmark;
  (ctx as unknown as { letterSpacing: string }).letterSpacing = "0px";
  ctx.font = `500 ${T.subtitle}px ${BODY}`;
  const w1 = ctx.measureText(sub).width;
  const textW = Math.max(w0, w1);
  // text block: the wordmark's cap top to the subtitle's baseline (Montserrat caps ≈ 0.70 em,
  // Inter's ≈ 0.73 em); the subtitle's cap top sits subGap under the wordmark's baseline
  const capW = T.wordmark * 0.7, subCap = T.subtitle * 0.73;
  const textH = capW + T.subGap + subCap;
  const groupW = T.mark + T.gap + textW;
  const gx = sx + (SW - groupW) / 2;
  const tx = gx + T.mark + T.gap;
  const cy = sy + SH / 2;
  orbitMark(ctx, gx + T.mark / 2, cy, T.mark);
  const top = cy - textH / 2;
  wordmark(ctx, tx - 4, top + capW, T.wordmark, "left", T.tracking, T.kern);
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  ctx.fillStyle = "#E4E4EA";
  ctx.font = `500 ${T.subtitle}px ${BODY}`;
  ctx.fillText(sub, tx, top + capW + T.subGap + subCap);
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
  return {
    subtitlePx: T.subtitle * T.phoneScale, markGap: T.gap, arcsInWings,
    marginLeft: mL, marginRight: mR, marginTop: groupTop - sy, marginBottom: sy + SH - groupBot,
    inSafe: mL >= 40 && mR >= 40 && groupTop >= sy + 24 && groupBot <= sy + SH - 24,
  };
}

/** Square avatar / podcast cover at `S` px (designed on 800): the orbit mark alone — the Yin ring
 *  with its gap, the solid Yang core, the Rare star in the gap — 71% across (568/800) on flat
 *  space-2, so it matches the weight of neighbouring avatars at 98 and 36 px and the circle crop
 *  never touches it; an 8 px space-3 ring at r=396 holds the circle on YouTube's dark mode. No
 *  corner glows (they only band under JPEG), no text, no figure. */
export function avatar(ctx: CanvasRenderingContext2D, S: number, showSafe = false) {
  const k = S / 800;
  ctx.fillStyle = C.space2;
  ctx.fillRect(0, 0, S, S);
  ctx.strokeStyle = C.space3; ctx.lineWidth = 8 * k;
  ctx.beginPath(); ctx.arc(S / 2, S / 2, 396 * k, 0, Math.PI * 2); ctx.stroke();
  orbitMark(ctx, S / 2, S / 2, AVATAR_MARK * k, [AVATAR_STAR_NUDGE[0] * k, AVATAR_STAR_NUDGE[1] * k]);
  if (showSafe) {
    ctx.save(); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 3 * k; ctx.setLineDash([12 * k, 8 * k]);
    ctx.beginPath(); ctx.arc(S / 2, S / 2, S / 2, 0, Math.PI * 2); ctx.stroke();
    ctx.strokeStyle = "#ffd23b"; ctx.beginPath(); ctx.arc(S / 2, S / 2, AVATAR_MARK * k / 2, 0, Math.PI * 2); ctx.stroke();
    ctx.restore();
  }
}
/** The mark's width on the 800 px avatar: 71%. */
export const AVATAR_MARK = 568;
/** The star's optical nudge on the 800 px avatar, px (right, down). Round 4 asked for +6, −4 to
 *  equalise the gaps to the two ring caps — but measured on the render the star is already
 *  symmetric about the gap's bisector (top tip → ring 108.1 px, right tip → ring 108.3 px), and
 *  the nudge makes it 114.8 vs 113.5. So it stays [0, 0]; the hook is kept for a future change. */
export const AVATAR_STAR_NUDGE: readonly [number, number] = [0, 0];

const sampleSpec = (name: string, dept: string, honor: string, topic: string): EpisodeSpec => ({
  meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", host_name: "Arash Ashrafnejad",
  a: { uid: 3, name, subtitle: "", born: "", place: "", photo: "", rows: [] },
  b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] },
  guest: { university: "Bilkent University", department: dept, honor, level: "4th year", topic, line: "" },
});

export const TEMPLATE = sampleSpec("Guest Full Name", "Department", "high_honor", "Setup line. Second line. The hook.");
export const SAMPLE = sampleSpec("Elif Demir", "Computer Science", "high_honor", "4 finals. 1 week. Zero burnout.");

export function thumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, photo: CanvasImageSource | null) {
  drawThumbnail(ctx, spec, photo, null);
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
