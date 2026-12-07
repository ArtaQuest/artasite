/**
 * ArtaCast channel art + sample frames, drawn with the SAME code the live frame uses
 * (src/lib/cast-brand.ts, src/lib/episode-frame.ts) and Arta from the vendored rig.
 * Bundled and run in headless Chrome by gen.mjs; nothing here ships in the app.
 */
import { C, BODY, DISPLAY, cosmos, drawArta, ledge, point, stand, star, wordmark, ArtaDirector, artaJoints } from "../../src/lib/cast-brand";
import { ACADEMIC, artaCue, THUMB_H, THUMB_W, FRAME_H, FRAME_W, drawEpisodeFrame, drawThumbnail, episodeRows, type EpisodeSpec } from "../../src/lib/episode-frame";

/** The orbital motif, as on the ArtaQuest banner: faint concentric rings (space-2/space-3, out to
 *  the edge of a TV canvas), one gold arc with its node, one blue arc with its node, and the mark's
 *  purple star node — all centred on (cx, cy). Arcs/nodes stay within `rMax`. */
function orbitSystem(ctx: CanvasRenderingContext2D, cx: number, cy: number, rMax: number, k: number, faintTo: number) {
  ctx.save();
  // faint rings first, out to the whole canvas
  for (let r = rMax * 0.42, i = 0; r < faintTo; r += rMax * 0.42, i++) {
    ctx.strokeStyle = i < 3 ? C.space3 : C.space2;
    ctx.lineWidth = 3 * k;
    ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.stroke();
  }
  const rG = rMax * 0.62, rB = rMax * 0.94;
  ctx.lineCap = "round";
  ctx.lineWidth = 10 * k;
  ctx.strokeStyle = C.yang;
  ctx.beginPath(); ctx.arc(cx, cy, rG, -Math.PI * 0.95, -Math.PI * 0.35); ctx.stroke();
  ctx.strokeStyle = C.yin;
  ctx.beginPath(); ctx.arc(cx, cy, rB, Math.PI * 0.05, Math.PI * 0.75); ctx.stroke();
  const node = (r: number, a: number, col: string, s: number) => { ctx.fillStyle = col; ctx.beginPath(); ctx.arc(cx + r * Math.cos(a), cy + r * Math.sin(a), s, 0, Math.PI * 2); ctx.fill(); };
  node(rG, -Math.PI * 0.35, C.yang, 18 * k);
  node(rB, Math.PI * 0.75, C.yin, 16 * k);
  ctx.restore();
  star(ctx, cx + rB * Math.cos(-Math.PI / 4), cy + rB * Math.sin(-Math.PI / 4), 34 * k, C.rare);
}

/** The orbit system's visible extent around its centre (arcs, nodes, star — not the faint rings,
 *  which run to the canvas edge by design), for a given rMax. */
export function orbitExtent(rMax: number): { left: number; right: number; top: number; bottom: number } {
  const rB = rMax * 0.94, rG = rMax * 0.62, k = 1;
  const pts: [number, number, number][] = [];
  for (let a = Math.PI * 0.05; a <= Math.PI * 0.75 + 1e-9; a += 0.01) pts.push([rB * Math.cos(a), rB * Math.sin(a), 5 * k]);
  for (let a = -Math.PI * 0.95; a <= -Math.PI * 0.35 + 1e-9; a += 0.01) pts.push([rG * Math.cos(a), rG * Math.sin(a), 5 * k]);
  pts.push([rG * Math.cos(-Math.PI * 0.35), rG * Math.sin(-Math.PI * 0.35), 18 * k]);
  pts.push([rB * Math.cos(Math.PI * 0.75), rB * Math.sin(Math.PI * 0.75), 16 * k]);
  pts.push([rB * Math.cos(-Math.PI / 4), rB * Math.sin(-Math.PI / 4), 34 * k]);
  return {
    left: Math.min(...pts.map(([x, , r]) => x - r)), right: Math.max(...pts.map(([x, , r]) => x + r)),
    top: Math.min(...pts.map(([, y, r]) => y - r)), bottom: Math.max(...pts.map(([, y, r]) => y + r)),
  };
}

export type BannerMetrics = { textRight: number; orbitLeft: number; clearance: number; marginLeft: number; marginRight: number; inSafe: boolean };

/** YouTube banner 2560×1440. Everything that must read — Arta, the name, the lines AND the orbit
 *  motif — sits inside the 1546×423 safe area, so a phone sees the whole idea; the faint rings run
 *  on to the edges for TV. The left and right margins inside the safe area are equal. */
export function banner(ctx: CanvasRenderingContext2D, showSafe = false): BannerMetrics {
  const W = 2560, H = 1440, sx = (W - 1546) / 2, sy = (H - 423) / 2;
  cosmos(ctx, W, H);
  // Arta first, to know its left margin; the orbit then takes the same margin on the right
  const ground = sy + 423 - 44, ax = sx + 88, aH = 300;
  const pose = point(104, 1);
  const lw = aH * (4.5 / 132);
  const aj = artaJoints(pose, ax, ground, aH);
  const artaLeft = Math.min(...aj.filter((_, i) => !(i % 2)), aj[aj.length - 2] - 20 * (aH / 218)) - lw / 2;
  const margin = artaLeft - sx;
  const rMax = 158;
  const ext = orbitExtent(rMax);
  const ocx = sx + 1546 - margin - ext.right, ocy = H / 2;
  orbitSystem(ctx, ocx, ocy, rMax, 1, 2200);
  const tx = sx + 244;
  ledge(ctx, sx + 30, tx + 760, ground, 4, "#3A3A44");
  drawArta(ctx, pose, ax, ground, aH, { arrow: { age: 0.34, dir: -((104 - 90) * Math.PI) / 180, reach: 64 } });
  wordmark(ctx, tx, sy + 178, 150);
  ctx.textAlign = "left";
  ctx.textBaseline = "alphabetic";
  ctx.fillStyle = C.ink1;
  ctx.font = `600 50px ${BODY}`;
  const t1 = "Bilkent Honor & High Honor Interviews";
  ctx.fillText(t1, tx + 6, sy + 262);
  const w1 = ctx.measureText(t1).width;
  ctx.fillStyle = C.yang;
  ctx.font = `600 38px ${BODY}`;
  const t2 = "Live on YouTube  •  artaquest.com/artacast";
  ctx.fillText(t2, tx + 6, sy + 326);
  const w2 = ctx.measureText(t2).width;
  ctx.font = `800 150px ${DISPLAY}`;
  const w0 = ctx.measureText("ArtaCast").width;
  const textRight = tx + 6 + Math.max(w0 - 6, w1, w2);
  if (showSafe) {
    ctx.save(); ctx.setLineDash([16, 12]); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 4;
    ctx.strokeRect(sx, sy, 1546, 423);
    ctx.strokeStyle = "#ffd23b"; ctx.strokeRect((W - 2048) / 2, (H - 1152) / 2, 2048, 1152); // tablet
    ctx.restore();
  }
  const orbitLeft = ocx + ext.left;
  return {
    textRight, orbitLeft, clearance: orbitLeft - textRight, marginLeft: margin, marginRight: sx + 1546 - (ocx + ext.right),
    inSafe: ocy + ext.top >= sy && ocy + ext.bottom <= sy + 423 && artaLeft >= sx,
  };
}

/** Square avatar / podcast cover at `S` px (designed on 800). No text and no arrow — at 98 px and
 *  36 px neither reads; the cover is Arta, the blue orbit and the purple star, all inside a 110/800
 *  margin so the circle crop never clips. Arta aims at the star: the signature, pointing at what
 *  matters. */
export function avatar(ctx: CanvasRenderingContext2D, S: number, showSafe = false) {
  // the group is centred optically: everything moves 40/800 down from the canvas centre, which
  // evens the space above the arc with the space below the ledge
  const k = S / 800, cx = S / 2, dy = 40 * k, cy = S / 2 + dy;
  cosmos(ctx, S, S);
  const r = 290 * k, sw = 44 * k;
  const starA = -Math.PI / 4 + Math.PI * 2;   // 45°, top-right
  // the arc is CUT around the star rather than painted over: a 46 px gap plus the round cap's own
  // radius on each side, so both cut ends are round and nothing bites a crescent out of the blue
  const gap = 2 * Math.asin((46 * k) / (2 * r)) + (sw / 2) / r;
  ctx.save();
  ctx.lineCap = "round";
  ctx.lineWidth = sw;
  ctx.strokeStyle = C.yin;
  ctx.beginPath(); ctx.arc(cx, cy, r, Math.PI * 0.76, starA - gap); ctx.stroke();
  ctx.beginPath(); ctx.arc(cx, cy, r, starA + gap, Math.PI * 2.24); ctx.stroke();
  ctx.restore();
  const starX = cx + r * Math.cos(starA), starY = cy + r * Math.sin(starA);
  star(ctx, starX, starY, 54 * k, C.rare);
  const ground = 600 * k + dy, h = 410 * k, hipX = 350 * k;
  ledge(ctx, 286 * k, 514 * k, ground + 15 * k, 14 * k, "#4A4A55");
  const sh = artaJoints(point(120, 1), hipX, ground, h);
  // toward the star, but no higher than 108°: at this weight a steeper arm crowds the head
  // (ARTA.md §6, clearance) — the forearm still reads as aiming at it
  const deg = Math.min(108, (Math.atan2(starX - sh[2], starY - sh[3]) * 180) / Math.PI);
  drawArta(ctx, point(deg, 1), hipX, ground, h, { weight: 30 / (410 * (4.5 / 132)) });
  if (showSafe) {
    ctx.save(); ctx.strokeStyle = "#ff3b3b"; ctx.lineWidth = 3 * k; ctx.setLineDash([12 * k, 8 * k]);
    ctx.beginPath(); ctx.arc(cx, cy, S / 2, 0, Math.PI * 2); ctx.stroke();
    ctx.strokeStyle = "#ffd23b"; ctx.beginPath(); ctx.arc(S / 2, S / 2, S / 2 - 110 * k, 0, Math.PI * 2); ctx.stroke();
    ctx.restore();
  }
}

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

/** A sample live frame: `question` on air or not, Arta stepped by a real director for `t` s. */
export function frame(ctx: CanvasRenderingContext2D, guest: CanvasImageSource | null, host: CanvasImageSource | null, question: string, t: number) {
  const d = new ArtaDirector(ACADEMIC.arta.h, ACADEMIC.arta.aimDeg, false, ACADEMIC.arta.facing);
  const cue = artaCue(question, SAMPLE.guest?.topic || "");
  let a = d.step(1 / 30, "");
  for (let i = 0; i < Math.round(t * 30); i++) a = d.step(1 / 30, cue);
  drawEpisodeFrame(ctx, SAMPLE, episodeRows(SAMPLE), {
    a: guest, b: null, host, cursorA: 0, cursorB: -1, names: true, question, questionK: question ? 1 : 0, namesK: 1,
    arta: { pose: a.pose, arrow: a.arrow },
  });
}

export const SIZES = { banner: [2560, 1440], frame: [FRAME_W, FRAME_H], thumb: [THUMB_W, THUMB_H] } as const;
export { stand, artaJoints };
