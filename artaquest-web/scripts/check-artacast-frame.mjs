#!/usr/bin/env node
// Build-time guard for ArtaCast's frame, thumbnail and channel-art code (src/lib/cast-brand.ts,
// episode-frame.ts, the recorder, scripts/artacast-brand).
//
// What it holds, and why each matters:
//   • NO FIGURE: ArtaCast carries no mascot (Arta's decision, 2026-12-07) — none of its code draws or
//     steers the stick figure, and the orbit mark is what brands the frame and the thumbnail.
//   • The motion ceiling (ARTA.md §3, still the site's rule for anything that moves): reveals move
//     ≤ min(640 px/s·dt, 12 px) per painted frame; nothing flashes faster than 2 Hz — including the
//     card's accent-bar pulse, which glows ONCE per new segment and never loops.
//   • The card: space-3 fill, an inner border, a 6 px accent bar — Yang for today's topic, Yin for a
//     question. Windows exactly 16:9, the stack centred top to bottom.
//   • The thumbnail keeps YouTube's duration-badge corner clear, its honour pill keeps purple to the star.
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
writeFileSync(entry, `export * from ${JSON.stringify(join(web, "src/lib/cast-brand.ts"))};\nexport { ACADEMIC, THUMB_ACADEMIC, segmentCue, FRAME_W, FRAME_H, THUMB_W, THUMB_H } from ${JSON.stringify(join(web, "src/lib/episode-frame.ts"))};\nexport { SAFE } from ${JSON.stringify(join(web, "src/generated/arta/rig/arta.ts"))};\n`);
execFileSync(join(web, "node_modules/.bin/rolldown"), [entry, "--format", "esm", "--file", join(tmp, "out.mjs")], { cwd: web, stdio: "pipe" });
const M = await import(pathToFileURL(join(tmp, "out.mjs")).href);

let bad = 0, n = 0;
const check = (ok, what) => { n++; if (!ok) { bad++; console.log(`FAIL ${what}`); } };

// ── 1. no figure anywhere in ArtaCast ───────────────────────────────────────────────────────────
const FILES = ["src/lib/cast-brand.ts", "src/lib/episode-frame.ts", "src/components/cast/EpisodeRecorder.tsx", "src/components/cast/CastPreview.tsx", "scripts/artacast-brand/render.ts"];
for (const f of FILES) {
  const src = readFileSync(join(web, f), "utf8").replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, "");
  check(!/\b(drawArta|artaJoints|ArtaDirector|skeleton|footDrop|artaGround|artaCue)\b|generated\/arta\/rig\/arta"[^\n]*\b(point|stand|skeleton|RIG)\b/.test(src), `${f}: no stick figure is drawn or steered`);
}
check(!("ArtaDirector" in M) && !("drawArta" in M) && !("artaJoints" in M), "cast-brand exports no figure API");
{
  const src = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  const fr = src.slice(src.indexOf("function drawAcademicFrame("), src.indexOf("export function drawEpisodeFrame"));
  check(/orbitMark\(/.test(fr) && fr.indexOf("orbitMark(") < fr.indexOf("wordmark("), "frame: the orbit mark sits before the wordmark in the top bar");
}

// ── 1b. the segment pulse: once per new segment, never a loop, never a flash ────────────────────
{
  check(M.segmentCue("", "T") === "t:T" && M.segmentCue("Q?", "T") === "q:Q?" && M.segmentCue("", "") === "", "segmentCue: a question wins, else the topic, else nothing");
  const p = new M.CuePulse(false);
  let peaks = 0, prev = 0, rising = false, worstRate = 0;
  const dt = 1 / 30;
  for (let i = 0; i < 30 * 12; i++) {
    const v = p.step(dt, "t:topic");
    if (v > prev) rising = true; else if (rising && v < prev) { peaks++; rising = false; }
    worstRate = Math.max(worstRate, Math.abs(v - prev) / dt); prev = v;
  }
  check(peaks === 1 && prev === 0, `one segment → exactly one pulse in 12 s, then rest (${peaks})`);
  check(worstRate <= 4 + 1e-6, `pulse brightness changes at ${worstRate.toFixed(2)}/s (≤ 4/s, so ≤ 2 Hz)`);
  // a host hammering the question button: the glow still never completes on→off→on in < 0.5 s
  const s2 = new M.CuePulse(false);
  let last = 0, worst2 = 0;
  for (let i = 0; i < 30 * 10; i++) { const v = s2.step(dt, `q:${Math.floor(i / 7)}`); worst2 = Math.max(worst2, Math.abs(v - last) / dt); last = v; }
  check(worst2 <= 4 + 1e-6, `cues changing every 0.23 s: the glow still changes at ≤ 4/s (${worst2.toFixed(2)}/s), so ≤ 2 Hz`);
  const r = new M.CuePulse(true);
  let any = 0; for (let i = 0; i < 60; i++) any = Math.max(any, r.step(dt, "t:x"));
  check(any === 0, "prefers-reduced-motion: no pulse");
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

// ── 3. the frame's layout and the card ─────────────────────────────────────────────────────────
{
  const L = M.ACADEMIC, P = L.plate;
  check(P.h <= 180 && L.win.w / L.win.h > 1.776 && L.win.w / L.win.h < 1.779, "card ≤ 180 px; windows exactly 16:9");
  check(L.win.xb + L.win.w <= M.FRAME_W - 32 && L.top + L.win.h < P.y, "windows inside the frame and above the card");
  // vertical rhythm: the header's cap line to the top ≈ the card's bottom to the bottom
  const topM = L.head - 38, botM = M.FRAME_H - P.y - P.h, mid = P.y - (L.top + L.win.h);
  check(Math.abs(topM - botM) <= 6, `top margin ${topM} ≈ bottom margin ${botM} (±6)`);
  check(mid >= 40 && mid <= 80, `windows → card gap ${mid} px (40–80)`);
  check(L.accent.w === 6 && L.accent.topic === M.C.yang && L.accent.question === M.C.yin, "accent bar: 6 px, Yang for the topic, Yin for a question");
  const src = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  const fr = src.slice(src.indexOf("function drawAcademicFrame("), src.indexOf("export function drawEpisodeFrame"));
  check(/fillStyle = C\.space3;\s*roundRect\(ctx, P\.x, P\.y, P\.w, P\.h/.test(fr) && /CARD_EDGE; ctx\.lineWidth = 1/.test(fr), "card: space-3 fill with a 1 px inner border");
  // the thumbnail: the bottom-right belongs to YouTube's duration badge; the brand corner is the
  // top-right; purple only on the pill's star
  const T = M.THUMB_ACADEMIC;
  const thumb = src.slice(src.indexOf("function drawAcademicThumbnail"), src.indexOf("export function drawThumbnail"));
  check(/badgeZone\.y - 20 - block/.test(thumb) && /badgeZone: \{ x: 1110, y: 640 \}/.test(src), "thumbnail: the stack ends above the duration badge (x ≥ 1110, y ≥ 640)");
  check(T.mark.y + T.mark.d / 2 < T.badgeZone.y - 200 && T.mark.x + T.mark.d / 2 <= M.THUMB_W - 24, "thumbnail: the orbit mark is in the top-right corner, far from the badge");
  check(!/createLinearGradient|rgba\(13,13,15/.test(thumb), "thumbnail: no feathered vignette on the portrait");
  check(/honourPill\([^)]*"outline"\)/.test(thumb) && /\[38, 34\], \(px\) => `700/.test(thumb), "thumbnail: outline honour pill; name line Inter Bold 38");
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
