/**
 * ArtaCast channel art + sample frames, drawn with the SAME code the live frame uses
 * (src/lib/cast-brand.ts, src/lib/episode-frame.ts). No mascot figure anywhere: the show's mark is
 * the abstract orbit mark (Arta's decision, 2026-12-07). Bundled and run in headless Chrome by
 * gen.mjs; nothing here ships in the app.
 */
import { C, BODY, DISPLAY, CuePulse, cosmos, orbitMark, wordmark } from "../../src/lib/cast-brand";
import { segmentCue, THUMB_H, THUMB_W, FRAME_H, FRAME_W, drawEpisodeFrame, drawThumbnail, episodeRows, type EpisodeSpec } from "../../src/lib/episode-frame";

/** Banner type sizes, and the scale a 375 px-wide phone shows the 1546 px safe area at. */
export const BANNER_TYPE = { wordmark: 150, tagline: 54, url: 40, phoneScale: 375 / 1546 } as const;

export type BannerMetrics = {
  taglinePx: number; urlPx: number; markGap: number; marginLeft: number; marginRight: number; marginTop: number; marginBottom: number; inSafe: boolean;
};

/** YouTube banner 2560×1440: ONE lockup — the orbit mark beside the wordmark, the tagline and the
 *  address — centred in the 1546×423 safe area that every device shows, and nothing else. Two
 *  lines under the wordmark only (the "Live on YouTube •" prefix went: the viewer is on YouTube),
 *  sized for a 375 px phone. No faint background rings: YouTube's compression turned them to mush. */
export function banner(ctx: CanvasRenderingContext2D, showSafe = false): BannerMetrics {
  const W = 2560, H = 1440, SW = 1546, SH = 423, sx = (W - SW) / 2, sy = (H - SH) / 2;
  const T = BANNER_TYPE;
  cosmos(ctx, W, H);
  const t1 = "Bilkent Honor & High Honor Interviews", t2 = "artaquest.com/artacast";
  ctx.font = `800 ${T.wordmark}px ${DISPLAY}`;
  const w0 = ctx.measureText("ArtaCast").width;
  ctx.font = `600 ${T.tagline}px ${BODY}`;
  const w1 = ctx.measureText(t1).width;
  ctx.font = `600 ${T.url}px ${BODY}`;
  const w2 = ctx.measureText(t2).width;
  const textW = Math.max(w0, w1, w2);
  // the text block, top of the wordmark's caps to the address's baseline: caps ≈ 0.72 em
  const capW = T.wordmark * 0.72, g1 = 78, g2 = 66;
  const textH = capW + g1 + g2;
  const markD = 250, gap = 64;
  const groupW = markD + gap + textW;
  const gx = sx + (SW - groupW) / 2;
  const tx = gx + markD + gap;
  // centre the GROUP (mark or text, whichever is taller, plus the address's descender) vertically
  const desc = T.url * 0.25, gH = Math.max(textH + desc, markD), gOff = Math.max(0, (markD - textH) / 2);
  const top = sy + (SH - gH) / 2 + gOff;
  orbitMark(ctx, gx + markD / 2, top + textH / 2, markD);
  wordmark(ctx, tx - 6, top + capW, T.wordmark);
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  ctx.fillStyle = C.ink1;
  ctx.font = `600 ${T.tagline}px ${BODY}`;
  ctx.fillText(t1, tx, top + capW + g1);
  ctx.fillStyle = C.yang;
  ctx.font = `600 ${T.url}px ${BODY}`;
  ctx.fillText(t2, tx, top + capW + g1 + g2);
  if (showSafe) {
    ctx.save(); ctx.setLineDash([16, 12]); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 4;
    ctx.strokeRect(sx, sy, SW, SH);
    ctx.strokeStyle = "#ffd23b"; ctx.strokeRect((W - 2048) / 2, (H - 1152) / 2, 2048, 1152); // tablet
    ctx.restore();
  }
  const groupTop = Math.min(top, top + textH / 2 - markD / 2), groupBot = Math.max(top + textH + T.url * 0.25, top + textH / 2 + markD / 2);
  const mL = gx - sx, mR = sx + SW - (gx + groupW);
  return {
    taglinePx: T.tagline * T.phoneScale, urlPx: T.url * T.phoneScale, markGap: gap,
    marginLeft: mL, marginRight: mR, marginTop: groupTop - sy, marginBottom: sy + SH - groupBot,
    inSafe: mL >= 40 && mR >= 40 && groupTop >= sy + 24 && groupBot <= sy + SH - 24,
  };
}

/** Square avatar / podcast cover at `S` px (designed on 800): the orbit mark alone — the Yin ring
 *  with its gap, the solid Yang core, the Rare star in the gap — 600/800 across, so the circle crop
 *  never touches it and the ring still reads at 36 px. No text, no figure. */
export function avatar(ctx: CanvasRenderingContext2D, S: number, showSafe = false) {
  const k = S / 800;
  cosmos(ctx, S, S);
  orbitMark(ctx, S / 2, S / 2, AVATAR_MARK * k);
  if (showSafe) {
    ctx.save(); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 3 * k; ctx.setLineDash([12 * k, 8 * k]);
    ctx.beginPath(); ctx.arc(S / 2, S / 2, S / 2, 0, Math.PI * 2); ctx.stroke();
    ctx.strokeStyle = "#ffd23b"; ctx.beginPath(); ctx.arc(S / 2, S / 2, AVATAR_MARK * k / 2, 0, Math.PI * 2); ctx.stroke();
    ctx.restore();
  }
}
/** The mark's width on the 800 px avatar. */
export const AVATAR_MARK = 600;

const sampleSpec = (name: string, dept: string, honor: string, topic: string): EpisodeSpec => ({
  meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", host_name: "Arash Ashrafnejad",
  a: { uid: 3, name, subtitle: "", born: "", place: "", photo: "", rows: [] },
  b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] },
  guest: { university: "Bilkent University", department: dept, honor, level: "4th year", topic, line: "" },
});

export const TEMPLATE = sampleSpec("Guest Full Name", "Department", "high_honor", "The hook: the topic in up to three lines");
export const SAMPLE = sampleSpec("Elif Demir", "Computer Engineering", "high_honor", "Four finals in one week, zero burnout");

export function thumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, photo: CanvasImageSource | null) {
  drawThumbnail(ctx, spec, photo, null);
}

/** A sample live frame: `question` on air or not, `t` s after its segment began (the accent bar's
 *  one-time pulse stepped by the real CuePulse). */
export function frame(ctx: CanvasRenderingContext2D, guest: CanvasImageSource | null, host: CanvasImageSource | null, question: string, t: number) {
  const p = new CuePulse(false);
  const cue = segmentCue(question, SAMPLE.guest?.topic || "");
  let pulse = p.step(0, cue);
  for (let i = 0; i < Math.round(t * 30); i++) pulse = p.step(1 / 30, cue);
  drawEpisodeFrame(ctx, SAMPLE, episodeRows(SAMPLE), {
    a: guest, b: null, host, cursorA: 0, cursorB: -1, names: true, question, questionK: question ? 1 : 0, namesK: 1, pulse,
  });
}

export const SIZES = { banner: [2560, 1440], frame: [FRAME_W, FRAME_H], thumb: [THUMB_W, THUMB_H] } as const;
