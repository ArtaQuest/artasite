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
//   • The frame (final pass): 96 px header, two 904×580 windows on 44 px margins with a 24 px gutter,
//     ONE 200 px card (space-2, space-3 border, an INSET rounded 4 px accent bar — 12 px from the left,
//     16 px from the top and bottom — Yang topic, Yin question, widening once on a segment change, no
//     glow behind text) ending 44 px above y=960, YouTube's controls.
//   • Lower-thirds: one frosted pill per speaker that hugs its content (24 px right padding, ≈ 88 px
//     tall, 12% hairline, 12 px blur) with an inset rounded bar, Yang guest / Yin host; the honour is a
//     tinted purple pill, 18 px. The header names the pool ("Bilkent Honor & High Honor"), not
//     "Bilkent University": ArtaCast is not an official Bilkent show.
//   • The question card: 46 px Montserrat Bold within 1580 px, ≤ 2 lines, a 28 px icon; "AUDIENCE
//     QUESTION · Asked by <name>" ONLY when the Q&A has a real display name.
//   • The thumbnail: portrait feathered 440→610, a FILLED #3B1A5E honour badge with a 2.5 px purple
//     stroke, the hook in Yang with ≥ 80 px to the right edge; no corner icon, no byline (the guest's
//     name goes in the YouTube title); nothing in YouTube's duration-badge corner.
//   • The banner: 192 px mark, 36 px gap, 144 px wordmark, 48 px SemiBold broad subtitle (no school or
//     city names) flush with it, real host portrait (src/assets/founder.webp, never a generated face)
//     feathered to full cosmos on all edges, no URL, orbit arcs and dots INSIDE the mobile safe area
//     and clear of the lockup; the avatar: ring ink 536/800 on a radial fill, optically centred
//     (+14, −10), no outer ring.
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
writeFileSync(entry, `export * from ${JSON.stringify(join(web, "src/lib/cast-brand.ts"))};\nexport { ACADEMIC, THUMB_ACADEMIC, segmentCue, askerOf, questionLines, showLine, splitHook, cardCopy, drawEpisodeFrame, drawThumbnail, episodeRows, FRAME_W, FRAME_H, THUMB_W, THUMB_H } from ${JSON.stringify(join(web, "src/lib/episode-frame.ts"))};\nexport { banner, BANNER_TYPE, BANNER_BANDS, BANNER_HOST, AVATAR_MARK, BANNER_ARCS, BANNER_SUBTITLES, AVATAR_NUDGE } from ${JSON.stringify(join(web, "scripts/artacast-brand/render.ts"))};\nexport { SAFE } from ${JSON.stringify(join(web, "src/generated/arta/rig/arta.ts"))};\n`);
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

// ── 3. the frame's layout, the lower-thirds and the card ────────────────────────────────────────
const lum = (hex) => { const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
// A recording canvas context: every method a no-op, measureText `cw` px per character, and every
// fillText kept — so the test can see WHAT the frame writes without a browser.
const recorder = (cw = 10) => {
  const texts = [];
  const target = { canvas: { width: 1920, height: 1080 } };
  const ctx = new Proxy(target, {
    get: (t, k) => {
      if (k === "fillText") return (text, x, y) => { texts.push({ text, x, y, font: t.font, fill: t.fillStyle, align: t.textAlign }); };
      if (k === "measureText") return (text) => ({ width: String(text).length * cw });
      if (k === "createLinearGradient" || k === "createRadialGradient") return () => ({ addColorStop() {} });
      if (k in t) return t[k];
      return () => undefined;
    },
    set: (t, k, v) => { t[k] = v; return true; },
  });
  return { ctx, texts };
};
{
  const L = M.ACADEMIC, P = L.plate, W = L.win, PL = L.pill, TY = L.type;
  check(L.band.y0 === 0 && L.band.y1 === 96, "header band is y 0–96");
  check(W.w === 904 && W.h === 580, "windows 904×580");
  check(W.xa === 44 && W.xb === W.xa + W.w + 24 && W.xb + W.w === M.FRAME_W - 44, "44 px outer margins, 24 px centre gutter");
  check(W.xa === P.x && P.x + P.w === M.FRAME_W - 44, "the card shares the windows' 44 px margins");
  check(L.top === 112 && L.top + W.h === 692 && L.top >= L.band.y1 + 16, "windows at y 112–692, clear of the header");
  check(P.h === 200 && P.y === 716 && P.y + P.h === 916, `the card is 200 px tall at y ${P.y}–${P.y + P.h}`);
  check(P.y + P.h <= L.limit - 40 && L.limit === 960, `the card ends at y=${P.y + P.h}, ≥ 40 px above 960 (YouTube's player controls)`);
  const mid = P.y - (L.top + W.h);
  check(mid >= 16 && mid <= 40, `windows → card gap ${mid} px (16–40)`);
  check(L.accent.w === 4 && L.accent.inX === 12 && L.accent.inY === 16 && L.accent.topic === M.C.yang && L.accent.question === M.C.yin, "card accent bar: 4 px, inset 12 / 16, Yang for the topic, Yin for a question");
  check(PL.r === 10 && PL.bar.w === 4 && PL.bar.inX === 12 && PL.bar.inY === 16 && PL.inset === 16 && PL.name === 32 && PL.role === 24 && PL.honour === 18 && PL.blur === 12 && PL.edge === "rgba(255,255,255,0.12)" && PL.padR === 24 && PL.roleInk === "#D4D4D8", "lower-third pill: r10, 12% hairline, 12 px blur, inset 4 px bar (12 / 16), 32/24 type, 18 px honour, 24 px right padding");
  check(PL.guest === M.C.yang && PL.host === M.C.yin && PL.guest !== PL.host, "lower-third bar: Yang for the guest, Yin for the host");
  check(TY.label === 24 && TY.topic[0] === 52 && TY.question === 46 && TY.questionMax === 1580 && TY.asker === 22 && TY.askerInk === "#B8B8C2" && TY.icon === 28, "card type: label 24, topic 52, question 46 within 1580, asker 22 #B8B8C2, 28 px icon");
  check(L.urlInk === "#B8B8C2" && L.uniInk === "#B8B8C2" && ratio(L.urlInk, "#0D0D0F") >= 7 && ratio(L.uniInk, "#0D0D0F") >= 7, `header: URL ${ratio(L.urlInk, "#0D0D0F").toFixed(1)}:1, university ${ratio(L.uniInk, "#0D0D0F").toFixed(1)}:1 on the cosmos (≥ 7)`);
  // secondary lower-third text, worst case: the translucent pill over a WHITE picture (blur keeps it near the mean)
  {
    const m = /rgba\(13,13,15,([\d.]+)\)/.exec(PL.fill), al = Number(m[1]);
    const bg = "#" + [13, 13, 15].map((v) => Math.round(v * al + 255 * (1 - al)).toString(16).padStart(2, "0")).join("");
    check(ratio(PL.roleInk, bg) >= 4.5 && ratio("#FFFFFF", bg) >= 7, `lower-third over a white picture: role ${ratio(PL.roleInk, bg).toFixed(1)}:1 (≥ 4.5), name ${ratio("#FFFFFF", bg).toFixed(1)}:1 (≥ 7)`);
  }
  const src = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  const fr = src.slice(src.indexOf("function drawAcademicFrame("), src.indexOf("export function drawEpisodeFrame"));
  check(/fillStyle = C\.space2;\s*roundRect\(ctx, P\.x, P\.y, P\.w, P\.h/.test(fr) && /strokeStyle = C\.space3; ctx\.lineWidth = 1/.test(fr), "card: space-2 fill with a 1 px space-3 border");
  check(!/createRadialGradient|createLinearGradient/.test(fr), "card: no glow gradient anywhere behind the text");
  check(/L\.accent\.w \+ L\.accent\.pulse \* glow/.test(fr) && /roundRect\(ctx, P\.x \+ L\.accent\.inX, P\.y \+ L\.accent\.inY/.test(fr) && L.accent.pulse <= 12, "segment cue: the inset accent bar widens once (≤ 12 px), not a glow");
  check(/ctx\.filter = `blur\(\$\{ACADEMIC\.pill\.blur\}px\)`/.test(src) && /blurBehind\(ctx, src,/.test(src), "lower-third: the picture behind it is blurred 12 px (sampled to the pill only)");
  // the honour pill: tinted purple, white text on a near-black tint ≥ 7:1 (WCAG AA needs 4.5)
  const brand = readFileSync(join(web, "src/lib/cast-brand.ts"), "utf8");
  const pill = brand.slice(brand.indexOf("export function honourPill"), brand.indexOf("export function honourBadge"));
  check(/rgba\(166,66,255,0\.18\)/.test(pill) && /strokeStyle = C\.rare; ctx\.lineWidth = 1/.test(pill) && /fillStyle = "#FFFFFF";\s*ctx\.fillText/.test(pill), "honour pill: purple 18% fill, 1 px #A642FF border, white text");
  const tint = (c, bg, a) => c.map((v, i) => v * a + bg[i] * (1 - a));
  const under = tint([166, 66, 255], tint([13, 13, 15], [255, 255, 255], 0.74), 0.18); // worst case: plate over a white picture
  const hex = "#" + under.map((v) => Math.round(v).toString(16).padStart(2, "0")).join("");
  check(ratio("#FFFFFF", hex) >= 4.5, `honour pill text ${ratio("#FFFFFF", hex).toFixed(1)}:1 on its tint even over a white picture (≥ 4.5)`);
  // the asker slot: from the Q&A's display name, hidden without one, never invented
  check(M.askerOf("") === "" && M.askerOf(undefined) === "" && M.askerOf("  ") === "" && M.askerOf("Member") === "" && M.askerOf("Mehmet Yılmaz") === "Mehmet Yılmaz", "askerOf: a real name shows; empty or the server's placeholder \"Member\" hides");
  const spec = { meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", host_name: "Host Name", a: { uid: 3, name: "Guest Name", subtitle: "", born: "", place: "", photo: "", rows: [] }, b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] }, guest: { university: "Bilkent University", department: "Computer Science", honor: "high_honor", level: "", topic: "A topic", line: "" } };
  const draw = (extra, sp = spec) => { const r = recorder(); M.drawEpisodeFrame(r.ctx, sp, M.episodeRows(sp), { a: null, b: null, host: null, cursorA: 0, cursorB: -1, names: true, namesK: 1, ...extra }); return r.texts.map((t) => t.text); };
  const withName = draw({ question: "Why?", questionK: 1, askedBy: "Mehmet Yılmaz" });
  const noName = draw({ question: "Why?", questionK: 1 });
  const member = draw({ question: "Why?", questionK: 1, askedBy: "Member" });
  const onTopic = draw({ askedBy: "Mehmet Yılmaz" });
  check(withName.includes("AUDIENCE QUESTION") && withName.includes("·  Asked by Mehmet Yılmaz"), "question card: \"AUDIENCE QUESTION ·  Asked by <name>\" on the left when the Q&A has the name");
  check(!noName.some((t) => /Asked by/i.test(t)) && !member.some((t) => /Asked by/i.test(t)) && noName.includes("Why?"), "question card: no name (or \"Member\") hides the slot and the card still draws");
  check(!onTopic.some((t) => /Asked by/i.test(t)), "topic card never shows an asker");
  // the asker line is drawn right after the label (left), not pinned to the card's right edge
  {
    const r = recorder(); M.drawEpisodeFrame(r.ctx, spec, M.episodeRows(spec), { a: null, b: null, host: null, cursorA: 0, cursorB: -1, names: false, namesK: 0, question: "Why?", questionK: 1, askedBy: "Mehmet Yılmaz" });
    const lab = r.texts.find((t) => t.text === "AUDIENCE QUESTION"), by = r.texts.find((t) => /Asked by/.test(t.text));
    check(by && lab && by.align !== "right" && by.x > lab.x && by.x - lab.x < 400 && by.y === lab.y, `asker sits ${by ? (by.x - lab.x).toFixed(0) : "?"} px right of the label on its baseline`);
  }
  // the header's show line: the pool the guests come from, never "Bilkent University" alone
  check(M.showLine(spec.guest) === "Bilkent Honor & High Honor" && M.showLine({ ...spec.guest, university: "" }) === "" && M.showLine(undefined) === "", "header line: \"Bilkent Honor & High Honor\" from the guest's university; none without one");
  check(draw({}).includes("Bilkent Honor & High Honor") && !draw({}).some((t) => /BILKENT CS|Bilkent University/.test(t)), "header: \"Bilkent Honor & High Honor\" (not an official-affiliation claim); no BILKENT CS tag");
  // the card's copy: one line when it fits, else two (never three); the question is 46 px, 2 lines
  const ctx = recorder().ctx;
  const one = M.cardCopy(ctx, "Short topic", 1000, (px) => `700 ${px}px x`, [52, 48], [44, 40, 36]);
  const two = M.cardCopy(ctx, "word ".repeat(70).trim(), 1000, (px) => `700 ${px}px x`, [52, 48], [44, 40, 36]);
  check(one.lines.length === 1 && one.size === 52 && two.lines.length === 2 && two.lines[1].endsWith("…"), "card copy: one line at 52 when it fits, else two lines (ellipsised), never three");
  const qctx = recorder(20).ctx; // 20 px a character: an 88-character question is 1760 px — it must wrap, at 46
  const q = M.questionLines(qctx, "What did you change in your first year that made the biggest difference to your GPA?", 1707);
  check(q.size === 46 && q.lines.length === 2 && q.lh === Math.round(46 * 1.22) && q.lines.every((l) => l.length * 20 <= TY.questionMax), "question: 46 px, line-height 1.22, wrapped to 2 lines within 1580 px");
  // a card with two lines of the question still fits the 200 px card with room to spare
  const need = TY.label * 0.7 + 18 + 46 * 0.72 + Math.round(46 * 1.22) + 46 * 0.18;
  check(need <= P.h - 2 * 30, `two-line question needs ${need.toFixed(0)} px of the card's ${P.h} (≥ 30 px clear above and below)`);
}

// ── 3b. the thumbnail ───────────────────────────────────────────────────────────────────────────
{
  const T = M.THUMB_ACADEMIC;
  const src = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  const thumb = src.slice(src.indexOf("function drawAcademicThumbnail"), src.indexOf("/** What the academic thumbnail reports"));
  check(T.photoW === 610 && T.feather.from === 440 && T.feather.to === 610 && /createLinearGradient\(T\.feather\.from, 0, T\.feather\.to, 0\)/.test(thumb) && /rgba\(13,13,15,0\)/.test(thumb) && /rgba\(13,13,15,1\)/.test(thumb), "thumbnail: the portrait feathers into #0D0D0F from x=440 to x=610");
  check(!/T\.bar|6 px Yang bar/.test(thumb.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, "")), "thumbnail: no orange divider bar");
  check(T.col === 610 && T.right === M.THUMB_W - 80 && T.badgeZone.x >= 1040 && T.badgeZone.y >= 600, "thumbnail: text from x=610 with ≥ 80 px right margin, badge zone x>1040, y>600");
  check(!/orbitMark\(|guestLine|initialsOf|Elif/.test(thumb) && !/guestLine|initialsOf|episodeTag/.test(src) && !("mark" in T), "thumbnail: no corner icon and no byline (the guest's name goes in the YouTube title)");
  check(/honourBadge\(/.test(thumb) && !/honourPill\(|wordmark\(/.test(thumb) && /BADGE = 34/.test(thumb), "thumbnail: the honour badge (34 px text); no pill, no wordmark");
  check(/px = 120; px >= 62/.test(thumb) && /f\.size \* 1\.04/.test(thumb) && /-0\.02 \* px/.test(thumb), "thumbnail: headline as large as the column allows (≤ 120 px), tracked −0.02 em");
  check(/gradedPortrait/.test(thumb) && !/grayscale/.test(src.slice(src.indexOf("function gradedPortrait"), src.indexOf("export function splitHook"))) && /contrast\(1\.15\)/.test(src) && /rgba\(255,166,66/.test(src) && /rgba\(66,166,255/.test(src) && /globalCompositeOperation = "screen"/.test(src) && T.backlight.r === 250 && T.backlight.a === 0.22, "thumbnail: colour portrait, contrast +15%, warm Yang key, a Yin backlight (500 px, 22%) and a faint warm rim — separation from the dark panel");
  const brand = readFileSync(join(web, "src/lib/cast-brand.ts"), "utf8");
  const badge = brand.slice(brand.indexOf("export function honourBadge"), brand.indexOf("export function pillWidth"));
  check(/fillStyle = "#3B1A5E"/.test(badge) && /strokeStyle = C\.rare; ctx\.lineWidth = 2\.5/.test(badge) && /STAR = 24/.test(badge) && /fillStyle = "#FFFFFF"/.test(badge) && /slice\(0, 2\)/.test(badge) && !/fillStyle = C\.yang/.test(badge), "badge: filled #3B1A5E, 2.5 px #A642FF stroke, white text, two words at most — no orange");
  check(ratio("#FFFFFF", "#3B1A5E") >= 10, `badge text ${ratio("#FFFFFF", "#3B1A5E").toFixed(1)}:1 on #3B1A5E (≥ 10)`);
  const r = recorder(20); // 20 px a character: the long department line must be shortened
  const spec = { meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", a: { uid: 3, name: "Elif Demir", subtitle: "", born: "", place: "", photo: "", rows: [] }, b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] }, guest: { university: "Bilkent University", department: "Computer Science", honor: "high_honor", level: "", topic: "4 finals. 1 week. Zero burnout.", line: "" } };
  const info = M.drawThumbnail(r.ctx, spec, null, null);
  const t = r.texts.map((x) => x.text);
  check(t.includes("HIGH HONOR") && t.includes("Zero") && !t.some((x) => /BILKENT|artaquest|Elif|·/i.test(x)), "thumbnail copy: badge and headline words only — no byline, no URL, no university pill");
  check(info && info.headRight <= M.THUMB_W - 80, `thumbnail: the headline's right edge x=${info && info.headRight.toFixed(0)} leaves ≥ 80 px`);
  const hook = r.texts.filter((x) => x.fill === M.C.yang).map((x) => x.text).join(" ");
  check(/Zero burnout\./.test(hook) && !/finals|week|HONOR/.test(hook), "thumbnail: only the hook (\"Zero burnout.\") is Yang");
  check(M.splitHook("4 finals. 1 week. Zero burnout.").hookFrom === 4 && M.splitHook("Four finals in one week, zero burnout").hookFrom === 5 && M.splitHook("Zero burnout in finals week").hookFrom === 3 && M.splitHook("Burnout").hookFrom === 0, "splitHook: the last clause, else the last two words, is the hook");
}

// ── 3c. the channel art's numbers ───────────────────────────────────────────────────────────────
{
  const B = M.BANNER_TYPE, bands = M.BANNER_BANDS, A = M.BANNER_ARCS, H = M.BANNER_HOST;
  check(B.mark === 192 && B.gap === 36 && B.wordmark === 144 && B.subtitle === 48 && B.subWeight === 600 && B.subGap === 20 && B.tracking === -0.02 && B.kern === 0, "banner: 192 px mark, 36 px gap, 144 px wordmark at −0.02 em (natural a–C kerning), 48 px SemiBold subtitle 20 px below");
  check(bands.mobile.w === 1546 && bands.mobile.h === 423 && bands.tablet.w === 1855 && bands.desktop.w === 2560, "banner: YouTube's crop bands are 1546 / 1855 / 2560 × 423");
  check(!/bilkent|university|school|college|ankara|istanbul|montr[eé]al|tehran/i.test(M.BANNER_SUBTITLES.join(" ")), "banner: broad subtitle wording with no school or city names");
  check(M.BANNER_SUBTITLES[0] === "Live Conversations & Ideas" && M.BANNER_SUBTITLES[1] === "Conversations & Big Ideas", "banner: broad primary and fallback subtitles");
  check(H.w === 240 && H.gap === 36 && H.featherL >= 60 && H.featherR >= 40, "banner host slot: real portrait 240 px wide, 36 px gap, feathered into cosmos");
  const rs = readFileSync(join(web, "scripts/artacast-brand/render.ts"), "utf8");
  const hostFn = rs.slice(rs.indexOf("function drawBannerHost("), rs.indexOf("function orbitArcs("));
  check(hostFn.indexOf("ctx.drawImage(host") >= 0 && hostFn.indexOf('globalCompositeOperation = "screen"') > hostFn.indexOf("ctx.drawImage(host"), "drawBannerHost: Yin backlight applied via screen compositing AFTER drawImage");
  check(!/rgba\(13,13,15,0\.9[0-9]\)/.test(hostFn) && (hostFn.match(/rgba\(13,13,15,1\)/g) || []).length >= 4, "drawBannerHost: all four edges feather to full #0D0D0F opacity (no TV seam)");
  const ban = rs.slice(rs.indexOf("export function banner("), rs.indexOf("/** Square avatar"));
  check(!/artaquest\.com/.test(ban.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, "")) && /subInk/.test(ban) && B.subInk === "#E6E6EC", "banner: no URL; subtitle #E6E6EC");
  check(/drawBannerHost\(ctx, host/.test(ban), "banner: draws supplied real host photo inside the safe area");
  check(/Math\.floor\(sy\), Math\.ceil\(sy \+ SH\)/.test(ban) && /Math\.floor\(\(W - BANNER_BANDS\.tablet\.w\) \/ 2\)/.test(ban), "safe-area guides: desktop y=508 / 932, tablet x=352 / 2208");
  const gen = readFileSync(join(web, "scripts/artacast-brand/gen.mjs"), "utf8");
  check(/src\/assets\/founder\.webp/.test(gen) && /AC\.banner\(ctx, false, window\.H\)/.test(gen) && /m\.hasHost/.test(gen) && /!hostLoaded/.test(gen), "gen.mjs: defaults --host to founder.webp, fails loudly if host fails to load, and requires m.hasHost");
  const I = A.inner, WG = A.wings;
  check(I.rings.length === 3 && I.stroke === 2 && I.alpha >= 0.2 && I.alpha <= 0.25 && I.node === 12 && I.glow === 28 && I.glowAlpha === 0.35, "banner arcs: three 2 px arcs at 22%, 12 px nodes with a 28 px glow at 35%");
  const tips = I.rings.map((r) => 1280 - r[0]).concat(I.rings.map((r) => 1280 + r[0]));
  check(tips.every((x) => x >= 507 + 40 && x <= 2053 - 40) && I.rings.every((r) => r[1] <= 212 - 24), "banner arcs: every inner ring tip is ≥ 40 px inside the 1546×423 mobile area (x 507–2053), ≤ 188 px tall of its 212");
  check(WG.stroke === 1 && WG.limits[0] <= 507 && WG.limits[1] >= 2053 && /^#2[0-8]/.test(WG.color), "banner wings: 1 px #26262C arcs only outside the mobile area (x < 500, x > 2060) — very faint");
  // runtime check of banner() with a font-aware mock canvas recorder so inSafe, arcsOk, hasHost, and flush math run in CI
  {
    const ops = [];
    const bTarget = { canvas: { width: 2560, height: 1440 }, font: "", letterSpacing: "0px", globalCompositeOperation: "source-over" };
    const bCtx = new Proxy(bTarget, {
      get: (t, k) => {
        if (k === "measureText") return (text) => {
          const px = Number(/(\d+(?:\.\d+)?)px/.exec(t.font)?.[1] || 48);
          const ls = Number(/(-?\d+(?:\.\d+)?)px/.exec(t.letterSpacing)?.[1] || 0);
          const factor = /Montserrat/.test(t.font) ? 0.58 : 0.50;
          return { width: String(text).length * (px * factor + ls) };
        };
        if (k === "drawImage") return (img) => { ops.push({ op: "drawImage", img, gco: t.globalCompositeOperation }); };
        if (k === "fillRect") return () => { ops.push({ op: "fillRect", gco: t.globalCompositeOperation }); };
        if (k === "createLinearGradient" || k === "createRadialGradient") return () => ({ addColorStop() {} });
        if (k in t) return t[k];
        return () => undefined;
      },
      set: (t, k, v) => { t[k] = v; return true; },
    });
    const mockHost = { naturalWidth: 540, naturalHeight: 938 };
    const bm = M.banner(bCtx, false, mockHost);
    const drawIdx = ops.findIndex((o) => o.op === "drawImage" && o.img === mockHost);
    const screenIdx = ops.findIndex((o, i) => i > drawIdx && o.op === "fillRect" && o.gco === "screen");
    check(bm.hasHost && bm.inSafe && bm.arcsOk && bm.arcClear >= 40, `banner runtime: hasHost=${bm.hasHost}, inSafe=${bm.inSafe}, arcsOk=${bm.arcsOk}, arcClear=${bm.arcClear}`);
    check(Math.abs(bm.subtitleFlush) <= 3 && Math.abs(bm.marginLeft - bm.marginRight) <= 2 && bm.subtitlePx >= 11.5, `banner runtime: flush=${bm.subtitleFlush.toFixed(2)} px, L/R=${bm.marginLeft.toFixed(0)}/${bm.marginRight.toFixed(0)}, phone=${bm.subtitlePx.toFixed(1)} px`);
    check(drawIdx >= 0 && screenIdx > drawIdx, "banner runtime: host photo drawn before screen-composited Yin backlight");
  }
  // the avatar: ring ink 536/800 (67%, up from 58%), the circle crop clears all ink, no outer ring
  const ink = (M.MARK.ring + M.MARK.stroke / 2) * M.AVATAR_MARK;
  check(Math.abs(ink - 536) <= 2 && M.AVATAR_MARK >= 568, `avatar: the ring's ink is ${ink.toFixed(0)}/800 (${(ink / 8).toFixed(0)}%, was 58%); nominal mark ${M.AVATAR_MARK} ≥ 568 (71%)`);
  check(M.markReach(M.AVATAR_MARK) + Math.hypot(...M.AVATAR_NUDGE) <= 400 - 60, `avatar: all ink within ${(M.markReach(M.AVATAR_MARK) + Math.hypot(...M.AVATAR_NUDGE)).toFixed(0)} px of the canvas centre, nudge included (circle radius 400; ≥ 60 px clear)`);
  check(M.AVATAR_NUDGE[0] === 14 && M.AVATAR_NUDGE[1] === -10 && /AVATAR_NUDGE\[0\] \* k/.test(rs), "avatar: optically centred — the mark moves +14 right, −10 up (the ink's mass was measured at −13.6, +12.5 off centre)");
  const sr = M.MARK.star * (M.AVATAR_MARK / 2);
  check(sr * 2 <= 168 * 0.86 && M.MARK.star === 0.217, `avatar: the star is ${(sr * 2).toFixed(0)} px across (was 168; −15%)`);
  const av = rs.slice(rs.indexOf("export function avatar("), rs.indexOf("export const AVATAR_MARK"));
  check(/createRadialGradient/.test(av) && /addColorStop\(0, C\.space2\)/.test(av) && /addColorStop\(1, C\.space1\)/.test(av) && !/cosmos\(/.test(av) && !/396/.test(av) && !/lineWidth = 8/.test(av), "avatar: radial #161619 → #0D0D0F, no outer ring, no corner glows");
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
