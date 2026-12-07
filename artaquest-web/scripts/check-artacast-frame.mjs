#!/usr/bin/env node
// Build-time guard for ArtaCast's frame and Arta on it (src/lib/cast-brand.ts, episode-frame.ts).
//
// What it holds, and why each matters:
//   • ARTA.md §3, the motion-safety ceiling: no drawn point moves more than min(640 px/s·dt, 12 px)
//     per PAINTED frame — checked for Arta's director at 30 fps (the stream) and 120 Hz, through a
//     storm of questions going on and off air, and for the arrow's flight.
//   • ≤ 2 Hz: a plate toggled every frame still cannot complete on→off→on faster than 0.5 s.
//   • Arta's feet on a visible border: the soles sit exactly on the plate's lid (and the
//     thumbnail's ledge), and the figure never reaches into a window or the text column.
//   • YouTube's loudness target in the finishing script (−14 LUFS, −1 dBTP), and the live encode
//     numbers set in 1.25.48 (browser→relay 8 Mbit/s, relay→YouTube 10 Mbit/s CBR, 1080p30).
// Pure node: the TS is bundled with the rolldown the build already installs.
import { execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const web = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const tmp = mkdtempSync(join(tmpdir(), "aq-castframe-"));
const entry = join(tmp, "entry.ts");
writeFileSync(entry, `export * from ${JSON.stringify(join(web, "src/lib/cast-brand.ts"))};\nexport { ACADEMIC, THUMB_ACADEMIC, FRAME_W, FRAME_H, THUMB_W, THUMB_H } from ${JSON.stringify(join(web, "src/lib/episode-frame.ts"))};\nexport { SAFE } from ${JSON.stringify(join(web, "src/generated/arta/rig/arta.ts"))};\n`);
execFileSync(join(web, "node_modules/.bin/rolldown"), [entry, "--format", "esm", "--file", join(tmp, "out.mjs")], { cwd: web, stdio: "pipe" });
const M = await import(pathToFileURL(join(tmp, "out.mjs")).href);

let bad = 0, n = 0;
const check = (ok, what) => { n++; if (!ok) { bad++; console.log(`FAIL ${what}`); } };

// ── 1. Arta's director under the ceiling ────────────────────────────────────────────────────────
for (const fps of [30, 60, 120]) {
  const d = new M.ArtaDirector(M.ACADEMIC.arta.h, M.ACADEMIC.arta.aimDeg, false, M.ACADEMIC.arta.facing);
  let worst = 0;
  const dt = 1 / fps;
  for (let i = 0; i < fps * 40; i++) {
    // a question on, swapped, cleared, re-asked — at irregular moments, plus a dropped frame now and then
    const sec = i / fps;
    const q = sec % 7 < 3 ? "first" : sec % 11 < 6 ? "second question" : "";
    const step = i % 97 === 0 ? dt * 3 : dt;
    d.step(step, q);
    const budget = M.motionBudget(Math.min(step, 0.25));
    worst = Math.max(worst, d.moved / budget);
  }
  check(worst <= 1 + 1e-6, `Arta at ${fps} fps moved ${worst.toFixed(3)}× its per-frame budget`);
}
// the director actually aims (and comes back) — a director that never moves passes the ceiling trivially
{
  const d = new M.ArtaDirector(120, 70, false, -1);
  let aimed = false, arrow = false;
  for (let i = 0; i < 30 * 4; i++) { const r = d.step(1 / 30, "q"); aimed ||= r.aiming; arrow ||= !!r.arrow; }
  const after = d.step(1 / 30, "q");
  check(aimed && arrow && !after.aiming, "Arta aims at a new question, fires one arrow, and stops aiming after 2.6 s");
  check(d.pose.face === -1, "facing is exactly ±1 (intent is never an easing value)");
}
// the arrow's ease-out flight stays inside the ceiling at the stream's 30 fps
{
  const reach = M.ACADEMIC.arrowReach;
  check(reach <= M.arrowReachMax(30) + 1e-9, `arrow reach ${reach} ≤ ${M.arrowReachMax(30)} at 30 fps`);
  let prev = 0, worst = 0;
  for (let f = 1; f <= 15; f++) { const u = Math.min(1, f / 30 / 0.5); const t = reach * (u * (2 - u)); worst = Math.max(worst, t - prev); prev = t; }
  check(worst <= M.SAFE.MAX_PX_PER_FRAME + 1e-9, `arrow moves ${worst.toFixed(2)} px in a frame (≤ 12)`);
}

// ── 2. reveals: motion budget and the 2 Hz flash ceiling ────────────────────────────────────────
{
  const dt = 1 / 30;
  let k = 0, worstMove = 0, worstRate = 0;
  for (let i = 0; i < 300; i++) { const next = M.revealStep(k, i % 2 ? 1 : 0.0, dt); worstMove = Math.max(worstMove, Math.abs(next - k) * 24); worstRate = Math.max(worstRate, Math.abs(next - k) / dt); k = next; }
  check(worstMove <= M.motionBudget(dt) + 1e-9, `a lower-third slides ${worstMove.toFixed(2)} px in a frame`);
  check(worstRate <= 4 + 1e-9, `opacity changes at ${worstRate.toFixed(2)}/s (≤ 4/s, so on→off→on ≥ 0.5 s, ≤ 2 Hz)`);
  let t = 0, v = 0; while (v < 1 && t < 5) { v = M.revealStep(v, 1, dt); t += dt; }
  check(v === 1 && t <= 1.0, `a reveal settles (took ${t.toFixed(2)} s)`);
}

// ── 3. feet on the lid, body in the clear ───────────────────────────────────────────────────────
{
  const L = M.ACADEMIC, P = L.plate;
  const ax = P.x + L.arta.x;
  const textRight = L.text + (P.w - (L.text - P.x) - 220);
  for (const [name, pose] of [["stand", { ...M.stand(), face: -1 }], ["point", { ...M.point(L.arta.aimDeg, 1), face: -1 }]]) {
    const j = M.artaJoints(pose, ax, P.y, L.arta.h);
    const ys = j.filter((_, i) => i % 2), xs = j.filter((_, i) => !(i % 2));
    const r = 20 * M.artaScale(L.arta.h) + L.arta.h * M.ARTA_WEIGHT;
    check(Math.abs(Math.max(...ys) - P.y) < 0.5, `${name}: soles on the plate's lid (${Math.max(...ys).toFixed(2)} vs ${P.y})`);
    check(Math.min(...ys) - r > L.top + L.win.h + 4, `${name}: Arta clears the windows`);
    check(Math.min(...xs) - r > textRight && Math.max(...xs) + r < M.FRAME_W - 8, `${name}: Arta clears the text column and the frame edge`);
  }
  const T = M.THUMB_ACADEMIC;
  const tj = M.artaJoints({ ...M.point(T.arta.aimDeg, 1), face: -1 }, T.right - 40, T.ledgeY, T.arta.h);
  const tys = tj.filter((_, i) => i % 2), txs = tj.filter((_, i) => !(i % 2));
  check(Math.abs(Math.max(...tys) - T.ledgeY) < 0.5 && Math.max(...txs) < M.THUMB_W - 8 && Math.min(...tys) > 300, "thumbnail: Arta on its ledge, inside the frame, below the name");
}

// ── 4. numbers other changes must not regress ───────────────────────────────────────────────────
{
  const fin = readFileSync(join(web, "../wp-content/plugins/aquest/data/artacast-finish.py"), "utf8");
  check(/loudnorm=I=-14:TP=-1(\.0)?:LRA=11/.test(fin), "finishing: loudnorm targets −14 LUFS / −1 dBTP / LRA 11");
  const live = readFileSync(join(web, "src/lib/cast-live.ts"), "utf8");
  check(/8_?000_?000/.test(live), "browser → relay: 8 Mbit/s video");
  const enc = readFileSync(join(web, "../tools/artacast-live-relay/encode.mjs"), "utf8");
  check(/VIDEO_KBPS = Number\([^)]*\|\|\s*10_?000\)/.test(enc), "relay → YouTube: 10 Mbit/s");
  const fr = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  check(/FRAME_W = 1920/.test(fr) && /FRAME_H = 1080/.test(fr), "the composite is 1920×1080");
}

if (bad) { console.log(`check-artacast-frame: ${bad} of ${n} failed`); process.exit(1); }
console.log(`check-artacast-frame: ${n} checks passed`);
