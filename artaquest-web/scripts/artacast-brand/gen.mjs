#!/usr/bin/env node
// Render the ArtaCast channel art and sample frames.
//
//   node scripts/artacast-brand/gen.mjs [--out <dir>] [--guest <img>] [--host <img>]
//
// Bundles render.ts (which imports the app's own src/lib/cast-brand.ts and episode-frame.ts, and
// Arta's vendored rig) with rolldown, draws every asset on a canvas in headless Chrome over the
// DevTools protocol (Node's built-in WebSocket — no puppeteer), and writes PNGs. Fonts: Montserrat
// and Inter must be installed locally (the site loads the same families from Google Fonts).
// --host defaults to Arash's real photo in src/assets/founder.webp (never a generated face).
// Not part of the build: the PNGs it writes to public/artacast/brand/ are committed.
import { execFileSync, spawn } from "node:child_process";
import { mkdirSync, readFileSync, writeFileSync, existsSync, mkdtempSync } from "node:fs";
import { dirname, join, resolve, extname } from "node:path";
import { fileURLToPath } from "node:url";
import { tmpdir } from "node:os";

const here = dirname(fileURLToPath(import.meta.url));
const web = resolve(here, "../..");
const arg = (k, d) => { const i = process.argv.indexOf(k); return i > 0 ? process.argv[i + 1] : d; };
const out = resolve(arg("--out", join(web, "public/artacast/brand")));
const defaultHost = join(web, "src/assets/founder.webp");
const guest = arg("--guest", ""), host = arg("--host", defaultHost);
if (!host || !existsSync(host)) { console.error(`host portrait not found: ${host || "(empty)"}`); process.exit(1); }
mkdirSync(out, { recursive: true });

const tmp = mkdtempSync(join(tmpdir(), "artacast-brand-"));
execFileSync(join(web, "node_modules/.bin/rolldown"), [join(here, "render.ts"), "--format", "iife", "--name", "AC", "--file", join(tmp, "render.js")], { cwd: web, stdio: "inherit" });
const js = readFileSync(join(tmp, "render.js"), "utf8");
const mimeOf = (p) => { const e = extname(p).toLowerCase(); return e === ".png" ? "png" : e === ".webp" ? "webp" : "jpeg"; };
const dataUrl = (p) => p && existsSync(p) ? `data:image/${mimeOf(p)};base64,${readFileSync(p).toString("base64")}` : "";
writeFileSync(join(tmp, "index.html"), `<!doctype html><meta charset="utf-8"><body style="margin:0;background:#000"><script>${js}</script>`);

const chrome = process.env.CHROME || ["/usr/bin/google-chrome", "/usr/bin/chromium", "/usr/bin/chromium-browser"].find(existsSync);
if (!chrome) { console.error("no Chrome found (set CHROME)"); process.exit(1); }
const port = 9300 + Math.floor(Math.random() * 500);
const proc = spawn(chrome, ["--headless=new", "--no-sandbox", "--disable-gpu", `--remote-debugging-port=${port}`, `--user-data-dir=${join(tmp, "prof")}`, "--force-device-scale-factor=1", `file://${join(tmp, "index.html")}`], { stdio: "ignore" });
let page;
for (let i = 0; i < 60 && !page; i++) {
  await new Promise((r) => setTimeout(r, 250));
  try { page = (await (await fetch(`http://127.0.0.1:${port}/json`)).json()).find((t) => t.type === "page"); } catch { /* not yet */ }
}
const ws = new WebSocket(page.webSocketDebuggerUrl);
await new Promise((r) => ws.addEventListener("open", r, { once: true }));
let id = 0; const pending = new Map();
ws.addEventListener("message", (e) => { const m = JSON.parse(e.data); if (pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); } });
const send = (method, params) => new Promise((r) => { const i = ++id; pending.set(i, r); ws.send(JSON.stringify({ id: i, method, params })); });
const evaluate = async (expr) => {
  const m = await send("Runtime.evaluate", { expression: expr, awaitPromise: true, returnByValue: true });
  if (m.result?.exceptionDetails) throw new Error(JSON.stringify(m.result.exceptionDetails).slice(0, 800));
  return m.result.result.value;
};
await evaluate(`(async()=>{ for (const f of ["800 100px Montserrat","700 100px Montserrat","600 100px Inter","500 100px Inter"]) await document.fonts.load(f); return document.fonts.check("800 100px Montserrat"); })()`);
await evaluate(`window.img = (u) => new Promise((r) => { if (!u) return r(null); const i = new Image(); i.onload = () => r(i); i.onerror = () => r(null); i.src = u; })`);
const hostLoaded = await evaluate(`(async()=>{ window.G = await img(${JSON.stringify(dataUrl(guest))}); window.H = await img(${JSON.stringify(dataUrl(host))}); return Boolean(window.H && window.H.naturalWidth > 0); })()`);
if (!hostLoaded) { console.error(`failed to load host portrait: ${host}`); ws.close(); proc.kill(); process.exit(1); }

const jobs = [
  ["artacast-banner-2560x1440.png", 2560, 1440, "AC.banner(ctx, false, window.H)"],
  ["artacast-banner-2560x1440-safe-area.png", 2560, 1440, "AC.banner(ctx, true, window.H)"],
  ["artacast-avatar-3000.png", 3000, 3000, "AC.avatar(ctx, 3000)"],
  ["artacast-avatar-800.png", 800, 800, "AC.avatar(ctx, 800)"],
  ["artacast-avatar-3000-circle-check.png", 3000, 3000, "AC.avatar(ctx, 3000, true)"],
  ["artacast-thumbnail-template-1280x720.png", 1280, 720, "AC.thumbnail(ctx, AC.TEMPLATE, null)"],
  ["artacast-thumbnail-sample-1280x720.png", 1280, 720, "AC.thumbnail(ctx, AC.SAMPLE, window.G)"],
  ["artacast-frame-sample-topic-1920x1080.png", 1920, 1080, "AC.frame(ctx, window.G, window.H, '', 1.3)"],
  ["artacast-frame-sample-question-1920x1080.png", 1920, 1080, "AC.frame(ctx, window.G, window.H, 'What did you change in your first year that made the biggest difference to your GPA?', 1.3, 'Mehmet Yılmaz')"],
];
const only = arg("--only", "");
for (const [name, w, h, call] of jobs) {
  if (only && !name.includes(only)) continue;
  const [b64, purple, metrics, zone] = await evaluate(`(()=>{ const c = document.createElement("canvas"); c.width=${w}; c.height=${h}; const ctx = c.getContext("2d"); const metrics = (${call}) || null;
    // Rare purple's budget (Orbit v2: <= 5% of a surface): count pixels whose hue is the rare one
    const d = ctx.getImageData(0, 0, c.width, c.height).data; let p = 0;
    for (let i = 0; i < d.length; i += 4) { const r = d[i], g = d[i+1], b = d[i+2]; if (b > 140 && r > 90 && g < r - 40 && g < b - 80 && r < b) p++; }
    // YouTube's duration badge covers the thumbnail's bottom-right: that zone (x > 1040, y > 600) must be bare ground
    let zone = 0;
    if (${JSON.stringify(name.includes("thumbnail"))}) { const z = ctx.getImageData(1040, 600, 240, 120).data; for (let i = 0; i < z.length; i += 4) zone = Math.max(zone, z[i], z[i+1], z[i+2]); }
    return [c.toDataURL("image/png").split(",")[1], p / (c.width * c.height), metrics, zone]; })()`);
  writeFileSync(join(out, name), Buffer.from(b64, "base64"));
  const pct = (purple * 100).toFixed(2);
  if (purple > 0.05 && !name.includes("check") && !name.includes("safe")) { console.error(`  ✗ ${name}: Rare purple covers ${pct}% (> 5%)`); process.exitCode = 1; }
  else console.log(`  ✓ ${name}  (purple ${pct}%)`);
  if (metrics && "headSize" in metrics) {
    const ok = metrics.headRight <= 1280 - 80;
    console.log(`    ${ok ? "✓" : "✗"} thumbnail: headline ${metrics.headSize} px, right edge x=${metrics.headRight.toFixed(0)} (${(1280 - metrics.headRight).toFixed(0)} px margin, ≥ 80)`);
    if (!ok) process.exitCode = 1;
  }
  if (name.includes("thumbnail")) {
    const ok = zone <= 40;
    console.log(`    ${ok ? "✓" : "✗"} thumbnail: the duration-badge corner (x>1040, y>600) is bare ground (brightest channel ${zone} ≤ 40)`);
    if (!ok) process.exitCode = 1;
  }
  // The banner reports its own layout: the lockup + real host portrait centred in the safe area,
  // the broad subtitle big enough to read on a 375 px phone and flush with the wordmark, the arcs framing it.
  if (metrics && "markGap" in metrics) {
    const m = metrics, ok = m.hasHost && m.inSafe && m.arcsOk && m.arcClear >= 40 && m.markGap === 36 && Math.abs(m.subtitleFlush) <= 3 && Math.abs(m.marginLeft - m.marginRight) <= 2 && Math.abs(m.marginTop - m.marginBottom) <= 12 && m.subtitlePx >= 11.5;
    console.log(`    ${ok ? "✓" : "✗"} banner: lockup margins L/R ${m.marginLeft.toFixed(0)} / ${m.marginRight.toFixed(0)} px, T/B ${m.marginTop.toFixed(0)} / ${m.marginBottom.toFixed(0)} px; host=${m.hasHost}; subtitle "${m.subtitle}" at ${m.subtitleTracking.toFixed(3)} em tracking, right edge ${m.subtitleFlush.toFixed(1)} px from the wordmark's, ${m.subtitlePx.toFixed(1)} px on a 375 px phone; arcs ok: ${m.arcsOk}, ${m.arcClear.toFixed(0)} px clear of the lockup`);
    if (!ok) process.exitCode = 1;
  }
}
ws.close(); proc.kill();
