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
//   • The card (round 5): 132 px, space-2 with a space-3 border, a 5 px accent bar — Yang for today's
//     topic, Yin for a question — that WIDENS once on a segment change (no glow behind the text),
//     ending above y=960. Windows 928×522, exactly 16:9, 24 px margins, 16 px gutter.
//   • Lower-thirds: one rounded pill per speaker, Yang bar for the guest, Yin for the host; the
//     honour is a tinted purple pill (white text ≥ 7:1). The question card shows "asked by" ONLY
//     when the Q&A has a real display name.
//   • The thumbnail: portrait 560 px behind a 6 px Yang bar, a filled badge of ≤ 2 words, the guest
//     line ending before x=1020, nothing in YouTube's duration-badge corner, no corner icon.
//   • The banner: 260 px mark, 48 px gap, 132 px wordmark, 48 px subtitle, no URL; the avatar's
//     mark is 71% of the square on space-2.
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
writeFileSync(entry, `export * from ${JSON.stringify(join(web, "src/lib/cast-brand.ts"))};\nexport { ACADEMIC, THUMB_ACADEMIC, segmentCue, askerOf, splitHook, cardCopy, drawEpisodeFrame, drawThumbnail, episodeRows, FRAME_W, FRAME_H, THUMB_W, THUMB_H } from ${JSON.stringify(join(web, "src/lib/episode-frame.ts"))};\nexport { BANNER_TYPE, BANNER_BANDS, AVATAR_MARK, AVATAR_STAR_NUDGE } from ${JSON.stringify(join(web, "scripts/artacast-brand/render.ts"))};\nexport { SAFE } from ${JSON.stringify(join(web, "src/generated/arta/rig/arta.ts"))};\n`);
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
  const L = M.ACADEMIC, P = L.plate, W = L.win, PL = L.pill;
  check(L.band.y0 === 36 && L.band.y1 === 84, "header band is y 36–84");
  check(W.w === 928 && W.h === 522 && W.w / W.h > 1.776 && W.w / W.h < 1.779, "windows 928×522: exactly 16:9");
  check(W.xa === 24 && W.xb === W.xa + W.w + 16 && W.xb + W.w === M.FRAME_W - 24, "24 px outer margins, 16 px centre gutter");
  check(L.top >= L.band.y1 + 24 && L.top + W.h < P.y, "windows sit below the header and above the card");
  check(P.h === 132, `the card is 132 px tall (${P.h})`);
  check(P.y + P.h <= L.limit && L.limit === 960, `the card ends at y=${P.y + P.h}, above 960 (YouTube's scrubber)`);
  const mid = P.y - (L.top + W.h);
  check(mid >= 40 && mid <= 80, `windows → card gap ${mid} px (40–80)`);
  check(L.accent.w === 5 && L.accent.topic === M.C.yang && L.accent.question === M.C.yin, "accent bar: 5 px, Yang for the topic, Yin for a question");
  check(PL.r === 10 && PL.bar === 4 && PL.inset === 20 && PL.name === 34 && PL.role === 22 && PL.fill === "rgba(13,13,15,0.84)" && PL.edge === "rgba(255,255,255,0.08)" && PL.padT === 14 && PL.padL === 18 && PL.padR === 20, "lower-third pill: r10, 84% near-black, 1 px hairline, 4 px bar, 34/22 type, 14/20/14/18 padding");
  check(PL.guest === M.C.yang && PL.host === M.C.yin && PL.guest !== PL.host, "lower-third bar: Yang for the guest, Yin for the host");
  check(L.urlInk === "#9A9AA6" && ratio("#9A9AA6", "#0D0D0F") >= 6.9, `header URL #9A9AA6 is ${ratio("#9A9AA6", "#0D0D0F").toFixed(2)}:1 on the cosmos (AA needs 4.5; was ≈ 3.5)`);
  const src = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  const fr = src.slice(src.indexOf("function drawAcademicFrame("), src.indexOf("export function drawEpisodeFrame"));
  check(/fillStyle = C\.space2;\s*roundRect\(ctx, P\.x, P\.y, P\.w, P\.h/.test(fr) && /strokeStyle = C\.space3; ctx\.lineWidth = 1/.test(fr), "card: space-2 fill with a 1 px space-3 border");
  check(!/createRadialGradient|createLinearGradient/.test(fr), "card: no glow gradient anywhere behind the text");
  check(/L\.accent\.w \+ L\.accent\.pulse \* glow/.test(fr) && L.accent.pulse <= 12, "segment cue: the accent bar widens once (≤ 12 px), not a glow");
  // the honour pill: tinted purple, white text on a near-black tint ≥ 7:1 (WCAG AA needs 4.5)
  const brand = readFileSync(join(web, "src/lib/cast-brand.ts"), "utf8");
  const pill = brand.slice(brand.indexOf("export function honourPill"), brand.indexOf("export function honourBadge"));
  check(/rgba\(166,66,255,0\.18\)/.test(pill) && /strokeStyle = C\.rare; ctx\.lineWidth = 1/.test(pill) && /fillStyle = "#FFFFFF";\s*ctx\.fillText/.test(pill), "honour pill: purple 18% fill, 1 px #A642FF border, white text");
  const tint = (c, bg, a) => c.map((v, i) => v * a + bg[i] * (1 - a));
  const under = tint([166, 66, 255], tint([13, 13, 15], [90, 90, 90], 0.84), 0.18); // worst case: plate over a mid-grey picture
  const hex = "#" + under.map((v) => Math.round(v).toString(16).padStart(2, "0")).join("");
  check(ratio("#FFFFFF", hex) >= 7, `honour pill text ${ratio("#FFFFFF", hex).toFixed(1)}:1 on its tint over a mid-grey picture (≥ 7)`);
  // the asker slot: from the Q&A's display name, hidden without one, never invented
  check(M.askerOf("") === "" && M.askerOf(undefined) === "" && M.askerOf("  ") === "" && M.askerOf("Member") === "" && M.askerOf("Mehmet Yılmaz") === "Mehmet Yılmaz", "askerOf: a real name shows; empty or the server's placeholder \"Member\" hides");
  const spec = { meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", host_name: "Host Name", a: { uid: 3, name: "Guest Name", subtitle: "", born: "", place: "", photo: "", rows: [] }, b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] }, guest: { university: "Bilkent University", department: "Computer Science", honor: "high_honor", level: "", topic: "A topic", line: "" } };
  const draw = (extra) => { const r = recorder(); M.drawEpisodeFrame(r.ctx, spec, M.episodeRows(spec), { a: null, b: null, host: null, cursorA: 0, cursorB: -1, names: true, namesK: 1, ...extra }); return r.texts.map((t) => t.text); };
  const withName = draw({ question: "Why?", questionK: 1, askedBy: "Mehmet Yılmaz" });
  const noName = draw({ question: "Why?", questionK: 1 });
  const member = draw({ question: "Why?", questionK: 1, askedBy: "Member" });
  const onTopic = draw({ askedBy: "Mehmet Yılmaz" });
  check(withName.includes("asked by Mehmet Yılmaz") && withName.includes("AUDIENCE QUESTION"), "question card: \"asked by <name>\" shows when the Q&A has the name");
  check(!noName.some((t) => /asked by/.test(t)) && !member.some((t) => /asked by/.test(t)) && noName.includes("Why?"), "question card: no name (or \"Member\") hides the slot and the card still draws");
  check(!onTopic.some((t) => /asked by/.test(t)), "topic card never shows an asker");
  // the card's copy: one line when it fits, else two (never three)
  const ctx = recorder().ctx;
  const one = M.cardCopy(ctx, "Short topic", 1000, (px) => `700 ${px}px x`, [44, 40], [36, 34, 32]);
  const two = M.cardCopy(ctx, "word ".repeat(70).trim(), 1000, (px) => `700 ${px}px x`, [44, 40], [36, 34, 32]);
  check(one.lines.length === 1 && one.size === 44 && two.lines.length === 2 && two.lines[1].endsWith("…"), "card copy: one line at 44 when it fits, else two lines (ellipsised), never three");
  // a card with two lines of copy still fits the 132 px card with room to spare
  const need = 14 + 14 + 36 * 0.72 + Math.round(36 * 1.18) + 36 * 0.18;
  check(need <= P.h - 2 * 12, `two-line copy needs ${need.toFixed(0)} px of the card's ${P.h} (≥ 12 px clear above and below)`);
}

// ── 3b. the thumbnail ───────────────────────────────────────────────────────────────────────────
{
  const T = M.THUMB_ACADEMIC;
  const src = readFileSync(join(web, "src/lib/episode-frame.ts"), "utf8");
  const thumb = src.slice(src.indexOf("function drawAcademicThumbnail"), src.indexOf("export function drawThumbnail"));
  check(T.photoW === 560 && T.photoW / M.THUMB_W > 0.43 && T.photoW / M.THUMB_W < 0.45, "thumbnail: the portrait is 560 px (44%)");
  check(T.bar.x === 560 && T.bar.w === 6 && /fillStyle = C\.yang; ctx\.fillRect\(T\.bar\.x, 0, T\.bar\.w, THUMB_H\)/.test(thumb), "thumbnail: a vertical 6 px Yang bar at x=560");
  check(T.col === 610 && T.guestMax <= 1020 && T.badgeZone.x >= 1040 && T.badgeZone.y >= 600, "thumbnail: text from x=610, guest line ends before x=1020, badge zone x>1040, y>600");
  check(/honourBadge\(/.test(thumb) && !/orbitMark\(|honourPill\(|wordmark\(/.test(thumb), "thumbnail: a filled badge; no corner icon, no outline pill, no wordmark");
  check(/BADGE = 36/.test(thumb) && /\[120, 112, 104, 96, 88, 80, 72, 64\]/.test(thumb) && /f\.size \* 1\.02/.test(thumb) && /-0\.02 \* px/.test(thumb) && /600 48px/.test(thumb) && /#A0A0AC/.test(thumb), "thumbnail: badge 36 px; headline 120→80 px at 1.02, tracked −0.02 em; guest line Inter 600 48 #A0A0AC");
  check(/gradedPortrait/.test(thumb) && !/grayscale/.test(src.slice(src.indexOf("function gradedPortrait"), src.indexOf("export function splitHook"))) && /contrast\(1\.15\)/.test(src) && /rgba\(255,166,66/.test(src) && /rgba\(66,166,255/.test(src), "thumbnail: colour portrait, contrast +15%, warm Yang key and cool Yin rim");
  const brand = readFileSync(join(web, "src/lib/cast-brand.ts"), "utf8");
  const badge = brand.slice(brand.indexOf("export function honourBadge"), brand.indexOf("export function pillWidth"));
  check(/fillStyle = C\.yang;/.test(badge) && /fillStyle = C\.space1;/.test(badge) && /slice\(0, 2\)/.test(badge), "badge: filled Yang, space-1 text, two words at most");
  const r = recorder(20); // 20 px a character: the long department line must be shortened
  const spec = { meet_id: 1, host_id: 2, married_y: 0, title: "", kind: "academic", a: { uid: 3, name: "Elif Demir", subtitle: "", born: "", place: "", photo: "", rows: [] }, b: { uid: 0, name: "", subtitle: "", born: "", place: "", photo: "", rows: [] }, guest: { university: "Bilkent University", department: "Computer Science", honor: "high_honor", level: "", topic: "4 finals. 1 week. Zero burnout.", line: "" } };
  M.drawThumbnail(r.ctx, spec, null, null);
  const t = r.texts.map((x) => x.text);
  check(t.includes("HIGH HONOR") && t.includes("Elif Demir · CS") && t.includes("Zero") && !t.some((x) => /BILKENT|artaquest/i.test(x)), "thumbnail copy: badge, headline words, \"Elif Demir · CS\"; no URL, no university pill");
  const hook = r.texts.filter((x) => x.fill === M.C.yang).map((x) => x.text).join(" ");
  check(/Zero burnout\./.test(hook) && !/finals|week/.test(hook), "thumbnail: only the hook (\"Zero burnout.\") is Yang");
  // splitHook: the last clause is the hook; no punctuation → the last two words
  check(M.splitHook("4 finals. 1 week. Zero burnout.").hookFrom === 4 && M.splitHook("Four finals in one week, zero burnout").hookFrom === 5 && M.splitHook("Zero burnout in finals week").hookFrom === 3 && M.splitHook("Burnout").hookFrom === 0, "splitHook: the last clause, else the last two words, is the hook");
}

// ── 3c. the channel art's numbers ───────────────────────────────────────────────────────────────
{
  const B = M.BANNER_TYPE, bands = M.BANNER_BANDS;
  check(B.mark === 260 && B.gap === 48 && B.wordmark === 132 && B.subtitle === 48 && B.subGap === 18 && B.tracking === -0.02, "banner: 260 px mark, 48 px gap, 132 px wordmark at −0.02 em, 48 px subtitle 18 px below");
  check(bands.mobile.w === 1546 && bands.mobile.h === 423 && bands.tablet.w === 1855 && bands.desktop.w === 2560, "banner: YouTube's crop bands are 1546 / 1855 / 2560 × 423");
  const rs = readFileSync(join(web, "scripts/artacast-brand/render.ts"), "utf8");
  const ban = rs.slice(rs.indexOf("export function banner("), rs.indexOf("/** Square avatar"));
  check(!/artaquest\.com/.test(ban.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, "")), "banner: no URL");
  check(/Math\.floor\(sy\), Math\.ceil\(sy \+ SH\)/.test(ban) && /Math\.floor\(\(W - BANNER_BANDS\.tablet\.w\) \/ 2\)/.test(ban), "safe-area guides: desktop y=508 / 932, tablet x=352 / 2208");
  check(/rings = \[\[1000, 240\], \[1130, 271\], \[1260, 302\]\]/.test(rs) && /lineWidth = 1\.5/.test(rs) && /strokeStyle = C\.space3/.test(rs) && /ctx\.rect\(0, 0, sx, H\); ctx\.rect\(sx \+ SW/.test(rs), "banner wings: three 1.5 px space-3 arcs, clipped to the wings");
  check(Math.abs(M.AVATAR_MARK / 800 - 0.71) < 0.001, `avatar: the mark is ${(M.AVATAR_MARK / 8).toFixed(0)}% of the square (71%)`);
  const av = rs.slice(rs.indexOf("export function avatar("), rs.indexOf("export const AVATAR_MARK"));
  check(/fillStyle = C\.space2/.test(av) && !/cosmos\(/.test(av) && /396 \* k/.test(av) && /lineWidth = 8 \* k/.test(av), "avatar: flat space-2, no corner glows, an 8 px space-3 ring at r=396");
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
