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
//   • The frame (round 6): 48 px margins, two 900×506 windows (exactly 16:9) with a 24 px gutter,
//     ONE 176 px card (space-2, space-3 border, 5 px accent bar — Yang topic, Yin question, widening
//     once on a segment change, no glow behind text) ending well above y=960, YouTube's controls.
//   • Lower-thirds: one frosted rounded pill per speaker (padding 18/32/18/24, 12% hairline, 12 px
//     blur), Yang bar for the guest, Yin for the host; the honour is a tinted purple pill, 18 px.
//   • The question card: 46 px Montserrat Bold within 1580 px, ≤ 2 lines; "AUDIENCE QUESTION ·
//     Asked by <name>" ONLY when the Q&A has a real display name; the topic card's tag only from
//     real guest data.
//   • The thumbnail: portrait feathered 490→575, a purple-outline honour badge (≤ 2 words), the
//     hook in Yang with ≥ 80 px to the right edge, a light guest line ending before x=1020, the
//     orbit mark top-right, nothing in YouTube's duration-badge corner.
//   • The banner: 260 px mark, 46 px gap, 152 px wordmark, 52 px subtitle flush with it, no URL,
//     visible orbit arcs; the avatar: ring ink 536/800 on a radial fill, no outer ring.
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
writeFileSync(entry, `export * from ${JSON.stringify(join(web, "src/lib/cast-brand.ts"))};\nexport { ACADEMIC, THUMB_ACADEMIC, segmentCue, askerOf, questionLines, initialsOf, episodeTag, splitHook, cardCopy, drawEpisodeFrame, drawThumbnail, episodeRows, FRAME_W, FRAME_H, THUMB_W, THUMB_H } from ${JSON.stringify(join(web, "src/lib/episode-frame.ts"))};\nexport { BANNER_TYPE, BANNER_BANDS, AVATAR_MARK, BANNER_ARCS, BANNER_SUBTITLES } from ${JSON.stringify(join(web, "scripts/artacast-brand/render.ts"))};\nexport { SAFE } from ${JSON.stringify(join(web, "src/generated/arta/rig/arta.ts"))};\n`);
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
  check(L.band.y0 === 36 && L.band.y1 === 84, "header band is y 36–84");
  check(W.w === 900 && W.h === 506 && Math.abs(W.w / W.h - 16 / 9) < 0.002, "windows 900×506: 16:9 (±0.002)");
  check(W.xa === 48 && W.xb === W.xa + W.w + 24 && W.xb + W.w === M.FRAME_W - 48, "48 px outer margins, 24 px centre gutter");
  check(W.xa === P.x && P.x + P.w === M.FRAME_W - 48, "the card shares the windows' 48 px margins");
  check(L.top === 156 && L.top + W.h === 662 && L.top >= L.band.y1 + 24, "windows at y 156–662, clear of the header");
  check(P.h === 176 && P.y === 710 && P.y + P.h === 886, `the card is 176 px tall at y ${P.y}–${P.y + P.h}`);
  check(P.y + P.h <= L.limit - 60 && L.limit === 960, `the card ends at y=${P.y + P.h}, ≥ 60 px above 960 (YouTube's player controls)`);
  const mid = P.y - (L.top + W.h);
  check(mid >= 40 && mid <= 80, `windows → card gap ${mid} px (40–80)`);
  check(L.accent.w === 5 && L.accent.topic === M.C.yang && L.accent.question === M.C.yin, "accent bar: 5 px, Yang for the topic, Yin for a question");
  check(PL.r === 10 && PL.bar === 4 && PL.inset === 20 && PL.name === 34 && PL.role === 26 && PL.honour === 18 && PL.blur === 12 && PL.edge === "rgba(255,255,255,0.12)" && PL.padT === 18 && PL.padR === 32 && PL.padB === 18 && PL.padL === 24 && PL.roleInk === "#D4D4D8", "lower-third pill: r10, 12% hairline, 12 px blur, 4 px bar, 34/26 type, 18 px honour, padding 18/32/18/24");
  check(PL.guest === M.C.yang && PL.host === M.C.yin && PL.guest !== PL.host, "lower-third bar: Yang for the guest, Yin for the host");
  check(TY.label === 24 && TY.topic[0] === 52 && TY.question === 46 && TY.questionMax === 1580 && TY.asker === 22 && TY.askerInk === "#A1A1AA", "card type: label 24, topic 52, question 46 within 1580, asker 22 #A1A1AA");
  check(L.urlInk === "#A1A1AA" && L.uniInk === "#B4B4BC" && ratio(L.urlInk, "#0D0D0F") >= 7 && ratio(L.uniInk, "#0D0D0F") >= 7, `header: URL ${ratio(L.urlInk, "#0D0D0F").toFixed(1)}:1, university ${ratio(L.uniInk, "#0D0D0F").toFixed(1)}:1 on the cosmos (≥ 7)`);
  // secondary lower-third text, worst case: the translucent pill over a WHITE picture (blur keeps it near the mean)
  {
    const m = /rgba\(13,13,15,([\d.]+)\)/.exec(PL.fill), al = Number(m[1]);
    const bg = "#" + [13, 13, 15].map((v, i) => Math.round(v * al + 255 * (1 - al)).toString(16).padStart(2, "0")).join("");
    check(ratio(PL.roleInk, bg) >= 4.5 && ratio("#FFFFFF", bg) >= 7, `lower-third over a white picture: role ${ratio(PL.roleInk, bg).toFixed(1)}:1 (≥ 4.5), name ${ratio("#FFFFFF", bg).toFixed(1)}:1 (≥ 7)`);
  }
  const src = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  const fr = src.slice(src.indexOf("function drawAcademicFrame("), src.indexOf("export function drawEpisodeFrame"));
  check(/fillStyle = C\.space2;\s*roundRect\(ctx, P\.x, P\.y, P\.w, P\.h/.test(fr) && /strokeStyle = C\.space3; ctx\.lineWidth = 1/.test(fr), "card: space-2 fill with a 1 px space-3 border");
  check(!/createRadialGradient|createLinearGradient/.test(fr), "card: no glow gradient anywhere behind the text");
  check(/L\.accent\.w \+ L\.accent\.pulse \* glow/.test(fr) && L.accent.pulse <= 12, "segment cue: the accent bar widens once (≤ 12 px), not a glow");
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
  // the topic card's tag: only from real guest data
  check(M.episodeTag(spec.guest) === "BILKENT CS" && M.episodeTag({ ...spec.guest, department: "" }) === "" && M.episodeTag({ ...spec.guest, university: "" }) === "" && M.episodeTag(undefined) === "", "episode tag: \"BILKENT CS\" from the guest's university and department; none without both");
  check(draw({}).includes("BILKENT CS") && !draw({}, { ...spec, guest: { ...spec.guest, department: "" } }).includes("BILKENT CS"), "topic card: the tag shows with real data and hides without it");
  // the card's copy: one line when it fits, else two (never three); the question is 46 px, 2 lines
  const ctx = recorder().ctx;
  const one = M.cardCopy(ctx, "Short topic", 1000, (px) => `700 ${px}px x`, [52, 48], [44, 40, 36]);
  const two = M.cardCopy(ctx, "word ".repeat(70).trim(), 1000, (px) => `700 ${px}px x`, [52, 48], [44, 40, 36]);
  check(one.lines.length === 1 && one.size === 52 && two.lines.length === 2 && two.lines[1].endsWith("…"), "card copy: one line at 52 when it fits, else two lines (ellipsised), never three");
  const qctx = recorder(20).ctx; // 20 px a character: an 88-character question is 1760 px — it must wrap, at 46
  const q = M.questionLines(qctx, "What did you change in your first year that made the biggest difference to your GPA?", 1707);
  check(q.size === 46 && q.lines.length === 2 && q.lh === Math.round(46 * 1.22) && q.lines.every((l) => l.length * 20 <= TY.questionMax), "question: 46 px, line-height 1.22, wrapped to 2 lines within 1580 px");
  // a card with two lines of the question still fits the 176 px card with room to spare
  const need = TY.label * 0.7 + 18 + 46 * 0.72 + Math.round(46 * 1.22) + 46 * 0.18;
  check(need <= P.h - 2 * 20, `two-line question needs ${need.toFixed(0)} px of the card's ${P.h} (≥ 20 px clear above and below)`);
}

// ── 3b. the thumbnail ───────────────────────────────────────────────────────────────────────────
{
  const T = M.THUMB_ACADEMIC;
  const src = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  const thumb = src.slice(src.indexOf("function drawAcademicThumbnail"), src.indexOf("/** What the academic thumbnail reports"));
  check(T.photoW === 575 && T.feather.from === 490 && T.feather.to === 575 && /createLinearGradient\(T\.feather\.from, 0, T\.feather\.to, 0\)/.test(thumb) && /rgba\(13,13,15,0\)/.test(thumb) && /rgba\(13,13,15,1\)/.test(thumb), "thumbnail: the portrait feathers into #0D0D0F from x=490 to x=575");
  check(!/T\.bar|6 px Yang bar/.test(thumb.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, "")), "thumbnail: no orange divider bar");
  check(T.col === 616 && T.right === M.THUMB_W - 80 && T.guestMax <= 1020 && T.badgeZone.x >= 1040 && T.badgeZone.y >= 600, "thumbnail: text from x=616 with ≥ 80 px right margin, guest line ends before x=1020, badge zone x>1040, y>600");
  check(T.mark.d === 40 && T.mark.x === 1196 && T.mark.y === 44 && T.mark.alpha === 0.85 && T.mark.x + T.mark.d <= M.THUMB_W - 24 && /orbitMark\(/.test(thumb) && T.glow.r === 500 && T.glow.a === 0.06, "thumbnail: 40 px orbit mark at (1196, 44), 85%; a 6% Yin glow, 500 px");
  check(/honourBadge\(/.test(thumb) && !/honourPill\(|wordmark\(/.test(thumb) && /BADGE = 32/.test(thumb), "thumbnail: the honour badge (32 px); no pill, no wordmark");
  check(/px = 94; px >= 62/.test(thumb) && /f\.size \* 1\.06/.test(thumb) && /-0\.02 \* px/.test(thumb) && /500 40px/.test(thumb) && /#C8CAD0/.test(thumb), "thumbnail: headline ≤ 94 px at 1.06, tracked −0.02 em; guest line Inter Medium 40 #C8CAD0");
  check(ratio("#C8CAD0", "#0D0D0F") >= 10, `guest line ${ratio("#C8CAD0", "#0D0D0F").toFixed(1)}:1 on the cosmos (was ≈ 5.7 in #888C94)`);
  check(/gradedPortrait/.test(thumb) && !/grayscale/.test(src.slice(src.indexOf("function gradedPortrait"), src.indexOf("export function splitHook"))) && /contrast\(1\.15\)/.test(src) && /rgba\(255,166,66/.test(src) && /rgba\(66,166,255/.test(src), "thumbnail: colour portrait, contrast +15%, warm Yang key and cool Yin rim");
  const brand = readFileSync(join(web, "src/lib/cast-brand.ts"), "utf8");
  const badge = brand.slice(brand.indexOf("export function honourBadge"), brand.indexOf("export function pillWidth"));
  check(/fillStyle = C\.space3;/.test(badge) && /strokeStyle = C\.rare; ctx\.lineWidth = 2/.test(badge) && /STAR = 20/.test(badge) && /0\.04 \* size/.test(badge) && /fillStyle = "#FFFFFF"/.test(badge) && /slice\(0, 2\)/.test(badge) && !/fillStyle = C\.yang/.test(badge), "badge: space-3, 2 px #A642FF border, 20 px star, white text +0.04 em, two words at most — no orange");
  const r = recorder(20); // 20 px a character: the long department line must be shortened
  const spec = { meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", a: { uid: 3, name: "Elif Demir", subtitle: "", born: "", place: "", photo: "", rows: [] }, b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] }, guest: { university: "Bilkent University", department: "Computer Science", honor: "high_honor", level: "", topic: "4 finals. 1 week. Zero burnout.", line: "" } };
  const info = M.drawThumbnail(r.ctx, spec, null, null);
  const t = r.texts.map((x) => x.text);
  check(t.includes("HIGH HONOR") && t.includes("Elif Demir · CS") && t.includes("Zero") && !t.some((x) => /BILKENT|artaquest/i.test(x)), "thumbnail copy: badge, headline words, \"Elif Demir · CS\"; no URL, no university pill");
  check(info && info.headRight <= M.THUMB_W - 80, `thumbnail: the headline's right edge x=${info && info.headRight.toFixed(0)} leaves ≥ 80 px`);
  const hook = r.texts.filter((x) => x.fill === M.C.yang).map((x) => x.text).join(" ");
  check(/Zero burnout\./.test(hook) && !/finals|week|HONOR/.test(hook), "thumbnail: only the hook (\"Zero burnout.\") is Yang");
  check(M.splitHook("4 finals. 1 week. Zero burnout.").hookFrom === 4 && M.splitHook("Four finals in one week, zero burnout").hookFrom === 5 && M.splitHook("Zero burnout in finals week").hookFrom === 3 && M.splitHook("Burnout").hookFrom === 0, "splitHook: the last clause, else the last two words, is the hook");
}

// ── 3c. the channel art's numbers ───────────────────────────────────────────────────────────────
{
  const B = M.BANNER_TYPE, bands = M.BANNER_BANDS, A = M.BANNER_ARCS;
  check(B.mark === 260 && B.gap === 46 && B.wordmark === 152 && B.subtitle === 52 && B.subGap === 24 && B.tracking === -0.02, "banner: 260 px mark, 46 px gap, 152 px wordmark at −0.02 em, 52 px subtitle 24 px below");
  check(bands.mobile.w === 1546 && bands.mobile.h === 423 && bands.tablet.w === 1855 && bands.desktop.w === 2560, "banner: YouTube's crop bands are 1546 / 1855 / 2560 × 423");
  check(M.BANNER_SUBTITLES[1] === "Bilkent Honor & High Honor", "banner: the short subtitle \"Bilkent Honor & High Honor\" is the fallback");
  const rs = readFileSync(join(web, "scripts/artacast-brand/render.ts"), "utf8");
  const ban = rs.slice(rs.indexOf("export function banner("), rs.indexOf("/** Square avatar"));
  check(!/artaquest\.com/.test(ban.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, "")) && /#E4E4E7/.test(ban), "banner: no URL; subtitle #E4E4E7");
  check(/Math\.floor\(sy\), Math\.ceil\(sy \+ SH\)/.test(ban) && /Math\.floor\(\(W - BANNER_BANDS\.tablet\.w\) \/ 2\)/.test(ban), "safe-area guides: desktop y=508 / 932, tablet x=352 / 2208");
  check(A.rings.length === 3 && A.stroke === 2 && A.alpha === 0.15 && A.node === 12 && A.glow === 28 && A.glowAlpha === 0.35, "banner arcs: three 2 px arcs at 15%, 12 px nodes with a 28 px glow at 35%");
  const tips = A.rings.map((r) => 1280 - r[0]).concat(A.rings.map((r) => 1280 + r[0]));
  check(tips.every((x) => (x >= 420 && x <= 680) || (x >= 1880 && x <= 2140)) && A.rings.every((r) => r[1] <= 211), "banner arcs: their tips pass through x 420–680 / 1880–2140, inside the y 508–932 strip");
  // the avatar: ring ink 536/800 (67%, up from 58%), the circle crop clears all ink, no outer ring
  const ink = (M.MARK.ring + M.MARK.stroke / 2) * M.AVATAR_MARK;
  check(Math.abs(ink - 536) <= 2 && M.AVATAR_MARK >= 568, `avatar: the ring's ink is ${ink.toFixed(0)}/800 (${(ink / 8).toFixed(0)}%, was 58%); nominal mark ${M.AVATAR_MARK} ≥ 568 (71%)`);
  check(M.markReach(M.AVATAR_MARK) <= 400 * 0.8, `avatar: all ink within ${M.markReach(M.AVATAR_MARK).toFixed(0)} px of centre (circle radius 400; ≥ 80 px clear)`);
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
