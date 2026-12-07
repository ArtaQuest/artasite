/**
 * ArtaCast channel art + sample frames, drawn with the SAME code the live frame uses
 * (src/lib/cast-brand.ts, src/lib/episode-frame.ts) and Arta from the vendored rig.
 * Bundled and run in headless Chrome by gen.mjs; nothing here ships in the app.
 */
import { C, DISPLAY, BODY, cosmos, drawArta, ledge, point, stand, star, wordmark, ArtaDirector, artaJoints } from "../../src/lib/cast-brand";
import { ACADEMIC, THUMB_H, THUMB_W, FRAME_H, FRAME_W, drawEpisodeFrame, drawThumbnail, episodeRows, type EpisodeSpec } from "../../src/lib/episode-frame";

/** The orbital motif: thin concentric rings with one gold and one blue arc, a rare star node. */
function orbits(ctx: CanvasRenderingContext2D, cx: number, cy: number, r0: number, n: number, gap: number, scale: number) {
  ctx.save();
  ctx.lineWidth = 2 * scale;
  for (let i = 0; i < n; i++) {
    ctx.strokeStyle = `rgba(166,168,176,${0.10 - i * 0.015})`;
    ctx.beginPath(); ctx.arc(cx, cy, r0 + i * gap, 0, Math.PI * 2); ctx.stroke();
  }
  ctx.lineCap = "round";
  ctx.lineWidth = 4 * scale;
  ctx.strokeStyle = "rgba(255,166,66,0.55)";
  ctx.beginPath(); ctx.arc(cx, cy, r0 + gap, -Math.PI * 0.62, -Math.PI * 0.30); ctx.stroke();
  ctx.strokeStyle = "rgba(66,166,255,0.55)";
  ctx.beginPath(); ctx.arc(cx, cy, r0 + 2 * gap, Math.PI * 0.30, Math.PI * 0.62); ctx.stroke();
  const node = (r: number, a: number, col: string, s: number) => { ctx.fillStyle = col; ctx.beginPath(); ctx.arc(cx + r * Math.cos(a), cy + r * Math.sin(a), s, 0, Math.PI * 2); ctx.fill(); };
  node(r0 + gap, -Math.PI * 0.30, C.yang, 9 * scale);
  node(r0 + 2 * gap, Math.PI * 0.62, C.yin, 8 * scale);
  star(ctx, cx + (r0 + 3 * gap) * Math.cos(-Math.PI * 0.18), cy + (r0 + 3 * gap) * Math.sin(-Math.PI * 0.18), 16 * scale, C.rare);
  ctx.restore();
}

/** YouTube banner 2560×1440; everything that must read sits in the 1546×423 safe area. */
export function banner(ctx: CanvasRenderingContext2D, showSafe = false) {
  const W = 2560, H = 1440, sx = (W - 1546) / 2, sy = (H - 423) / 2;
  cosmos(ctx, W, H);
  orbits(ctx, W / 2, H / 2, 330, 6, 150, 1.6);
  // Arta on its ledge at the safe area's left, aiming up at the show's name
  const ground = sy + 423 - 46, ax = sx + 150;
  ledge(ctx, sx + 40, sx + 1546 - 40, ground, 4, "#3A3A44");
  drawArta(ctx, point(104, 1), ax, ground, 300, { arrow: { age: 0.34, dir: -((104 - 90) * Math.PI) / 180, reach: 150 } });
  const tx = sx + 380;
  wordmark(ctx, tx, sy + 180, 160);
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  ctx.fillStyle = C.ink1;
  ctx.font = `700 46px ${DISPLAY}`;
  ctx.fillText("Interviews with Bilkent’s Honor & High Honor students", tx + 6, sy + 258);
  ctx.fillStyle = C.ink2;
  ctx.font = `500 36px ${BODY}`;
  ctx.fillText("Live on YouTube  ·  the audience asks the questions", tx + 6, sy + 316);
  ctx.fillStyle = C.yangInk;
  ctx.font = `700 30px ${DISPLAY}`;
  ctx.textAlign = "right";
  ctx.fillText("artaquest.com/artacast", sx + 1546 - 40, ground + 40);
  if (showSafe) {
    ctx.save(); ctx.setLineDash([16, 12]); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 4;
    ctx.strokeRect(sx, sy, 1546, 423);
    ctx.strokeStyle = "#ffd23b"; ctx.strokeRect((W - 2048) / 2, (H - 1152) / 2, 2048, 1152); // tablet
    ctx.restore();
  }
}

/** Square avatar / podcast cover at `S` px; everything inside the inscribed circle. */
export function avatar(ctx: CanvasRenderingContext2D, S: number, showSafe = false) {
  const k = S / 3000;
  cosmos(ctx, S, S);
  ctx.save();
  // the mark's ring, in blue — the tool colour — around the figure
  ctx.lineWidth = 120 * k;
  ctx.strokeStyle = C.yin;
  ctx.beginPath(); ctx.arc(S / 2, S * 0.44, 1080 * k, Math.PI * 0.80, Math.PI * 2.20); ctx.stroke();
  ctx.restore();
  star(ctx, S / 2 + 1080 * k * Math.cos(-Math.PI * 0.25), S * 0.44 + 1080 * k * Math.sin(-Math.PI * 0.25), 150 * k, C.rare);
  const ground = S * 0.70;
  ledge(ctx, S * 0.26, S * 0.74, ground, 34 * k, "#4A4A55");
  drawArta(ctx, point(108, 1), S * 0.46, ground, 1250 * k, { weight: 1.55, arrow: { age: 0.34, dir: -((108 - 90) * Math.PI) / 180, reach: 520 * k } });
  wordmark(ctx, S / 2, S * 0.835, 360 * k, "center");
  if (showSafe) {
    ctx.save(); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 8 * k; ctx.setLineDash([30 * k, 20 * k]);
    ctx.beginPath(); ctx.arc(S / 2, S / 2, S / 2, 0, Math.PI * 2); ctx.stroke(); ctx.restore();
  }
}

const sampleSpec = (name: string, dept: string, honor: string, topic: string): EpisodeSpec => ({
  meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", host_name: "Arash Ashrafnejad",
  a: { uid: 3, name, subtitle: "", born: "", place: "", photo: "", rows: [] },
  b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] },
  guest: { university: "Bilkent University", department: dept, honor, level: "4th year", topic, line: "" },
});

export const TEMPLATE = sampleSpec("Guest Full Name", "Department of the Guest", "high_honor", "The interview’s topic, in the guest’s own words — up to three lines");
export const SAMPLE = sampleSpec("Elif Demir", "Computer Engineering", "high_honor", "How I study for four finals in one week without burning out");

export function thumbnail(ctx: CanvasRenderingContext2D, spec: EpisodeSpec, photo: CanvasImageSource | null) {
  drawThumbnail(ctx, spec, photo, null);
}

/** A sample live frame: `question` on air or not, Arta stepped by a real director for `t` s. */
export function frame(ctx: CanvasRenderingContext2D, guest: CanvasImageSource | null, host: CanvasImageSource | null, question: string, t: number) {
  const d = new ArtaDirector(ACADEMIC.arta.h, ACADEMIC.arta.aimDeg, false, ACADEMIC.arta.facing);
  let a = d.step(1 / 30, "");
  for (let i = 0; i < Math.round(t * 30); i++) a = d.step(1 / 30, question);
  drawEpisodeFrame(ctx, SAMPLE, episodeRows(SAMPLE), {
    a: guest, b: null, host, cursorA: 0, cursorB: -1, names: true, question, questionK: question ? 1 : 0, namesK: 1,
    arta: { pose: a.pose, arrow: a.arrow },
  });
}

export const SIZES = { banner: [2560, 1440], frame: [FRAME_W, FRAME_H], thumb: [THUMB_W, THUMB_H] } as const;
export { stand, artaJoints };
