// node bench.mjs <recording.webm|mkv> [seconds] — the relay under a REAL load, end to end.
//
// Replays a recording of the host's browser (MediaRecorder output: the composed episode frame with
// its overlays, the cameras and the voices) in real time, in 500 ms chunks like LiveSender, over
// the WebSocket into THIS relay (server.mjs, the production encode from encode.mjs), which pushes
// RTMP to a local listener standing in for YouTube. Measures what decides whether the stream is
// right on air:
//
//   · speed      frames out per second of wall time (must hold 30, i.e. ≥ 1.0×)
//   · dropped    frames the stand-in did not get, against the frames the recording holds
//   · CPU        the relay's ffmpeg, as a share of ALL cores (and the machine as a whole)
//   · latency    when a frame reaches the stand-in minus when its chunk left the "browser"
//   · colour     the stream's tags (BT.709, limited range, yuv420p)
//
// Prints one JSON line. Not part of `npm test` (it needs a recording and minutes of wall time);
// run it on the relay's VM after changing encode.mjs or the VM size — see docs/ARTACAST.md.
import { spawn, execFileSync } from "node:child_process";
import { readFileSync, readdirSync } from "node:fs";
import http from "node:http";
import { createServer } from "node:net";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import WebSocket from "ws";
import { sealTicket } from "./ticket.mjs";

const here = path.dirname(fileURLToPath(import.meta.url));
const src = process.argv[2];
const secs = Number(process.argv[3] || 0);
if (!src) { console.error("usage: node bench.mjs <recording.webm> [seconds]"); process.exit(2); }
const FF = process.env.FFMPEG || "ffmpeg";
const SECRET = "bench-secret-".repeat(4);
const freePort = () => new Promise((r) => { const s = createServer(); s.listen(0, "127.0.0.1", () => { const p = s.address().port; s.close(() => r(p)); }); });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const HZ = 100; // USER_HZ on Linux
const cpuOf = (pid) => { try { const f = readFileSync(`/proc/${pid}/stat`, "utf8").split(") ")[1].split(" "); return (Number(f[11]) + Number(f[12])) / HZ; } catch { return null; } };
const machine = () => { const l = readFileSync("/proc/stat", "utf8").split("\n")[0].trim().split(/\s+/).slice(1).map(Number); return { idle: l[3] + l[4], all: l.reduce((a, b) => a + b, 0) }; };
// the relay's ffmpeg: the child of the relay process whose command is ffmpeg (/proc, no procps needed)
const childFfmpeg = (ppid) => {
  for (const d of readdirSync("/proc")) {
    if (!/^\d+$/.test(d)) continue;
    try {
      const st = readFileSync(`/proc/${d}/stat`, "utf8");
      if (Number(st.split(") ")[1].split(" ")[1]) === ppid && /\(ffmpeg\)/.test(st)) return Number(d);
    } catch { /* gone */ }
  }
  return 0;
};

const [PORT, RTMP] = [await freePort(), await freePort()];
const wp = http.createServer((req, res) => {
  const chunks = [];
  req.on("data", (c) => chunks.push(c));
  req.on("end", () => {
    res.writeHead(200, { "content-type": "application/json", "cache-control": "no-store" });
    res.end(JSON.stringify({ ok: true, request_id: 1, broadcast_id: "bench", stream_id: "bench", rtmps_url: `rtmp://127.0.0.1:${RTMP}/live2/bench` }));
  });
});
await new Promise((r) => wp.listen(0, "127.0.0.1", r));
const WP_API_BASE = `http://127.0.0.1:${wp.address().port}/wp-json/aq/v1`;
const frames = Number(execFileSync("ffprobe", ["-v", "error", "-select_streams", "v:0", "-count_packets", "-show_entries", "stream=nb_read_packets", "-of", "csv=p=0", ...(secs ? ["-read_intervals", `%+${secs}`] : []), src], { encoding: "utf8" }).trim().split("\n")[0]) || 0;

// the stand-in for YouTube: one line per frame (showinfo), stamped on arrival
const sink = spawn(FF, ["-hide_banner", "-loglevel", "info", "-listen", "1", "-timeout", "60", "-i", `rtmp://127.0.0.1:${RTMP}/live2/bench`, "-map", "0:v", "-vf", "showinfo", "-f", "null", "-"], { stdio: ["ignore", "ignore", "pipe"] });
const arrivals = []; let sinkHead = ""; let buf = "";
sink.stderr.on("data", (d) => {
  const now = performance.now(); buf += String(d);
  const lines = buf.split("\n"); buf = lines.pop();
  for (const l of lines) {
    const m = /\] n:\s*\d+ pts:\s*-?\d+ pts_time:(-?[\d.]+)/.exec(l);
    if (m) arrivals.push([now, Number(m[1])]); else if (sinkHead.length < 8000) sinkHead += l + "\n";
  }
});
const relay = spawn(process.execPath, [path.join(here, "server.mjs")], { env: { ...process.env, PORT: String(PORT), CAST_LIVE_RELAY_SECRET: SECRET, WP_API_BASE, ALLOWED_TARGET_HOSTS: "127.0.0.1" }, stdio: ["ignore", "pipe", "pipe"] });
let relayLog = ""; relay.stdout.on("data", (d) => { relayLog += d; }); relay.stderr.on("data", (d) => { relayLog += d; });
for (let i = 0; i < 50 && !/live relay on/.test(relayLog); i++) await sleep(100);

// the "browser": the recording, paced in real time, 500 ms chunks, video/audio copied untouched
const pace = spawn(FF, ["-hide_banner", "-loglevel", "error", "-re", "-i", src, ...(secs ? ["-t", String(secs)] : []), "-map", "0", "-c", "copy",
  "-f", "matroska", "-live", "1", "-cluster_time_limit", "500", "-flush_packets", "1", "pipe:1"], { stdio: ["ignore", "pipe", "inherit"] });
const ws = new WebSocket(`ws://127.0.0.1:${PORT}/ingest`);
await new Promise((r) => ws.on("open", r));
ws.send(JSON.stringify({ t: "hello", ticket: sealTicket({ r: 1, e: Math.floor(Date.now() / 1000) + 3600 }, SECRET), mime: "video/webm;codecs=h264,opus" }));
await new Promise((r) => ws.on("message", (d) => { if (JSON.parse(String(d)).t === "ready") r(); }));
let t0 = 0; let pending = [];
pace.stdout.on("data", (d) => { if (!t0) t0 = performance.now(); pending.push(d); });
const flush = setInterval(() => { if (pending.length && ws.readyState === ws.OPEN) { ws.send(Buffer.concat(pending)); pending = []; } }, 500);

// CPU, once a second, of the relay's ffmpeg and of the machine
const ncpu = os.cpus().length; const samples = []; let ffpid = 0; let last = null;
const cpuTimer = setInterval(() => {
  ffpid = ffpid || childFfmpeg(relay.pid); if (!ffpid) return;
  const c = cpuOf(ffpid), m = machine(), t = performance.now();
  if (last && c != null) samples.push({ enc: (c - last.c) / ((t - last.t) / 1000) / ncpu * 100, all: (1 - (m.idle - last.m.idle) / (m.all - last.m.all)) * 100 });
  if (c != null) last = { c, m, t };
}, 1000);
await new Promise((r) => pace.on("exit", r));
await sleep(600); clearInterval(flush); if (pending.length) ws.send(Buffer.concat(pending));
const tEnd = performance.now();
await sleep(1500); ws.close(1000, "end");
await new Promise((r) => { const t = setTimeout(r, 20000); sink.on("exit", () => { clearTimeout(t); r(); }); });
clearInterval(cpuTimer); relay.kill("SIGTERM"); try { sink.kill("SIGKILL"); } catch { /* gone */ }

const pct = (a, q) => { const s = [...a].sort((x, y) => x - y); return s.length ? s[Math.min(s.length - 1, Math.floor(s.length * q))] : 0; };
const steady = samples.slice(3); // the first seconds are ffmpeg starting up
const p0 = arrivals.length ? arrivals[0][1] : 0;
const lat = arrivals.map(([at, pts]) => (at - t0) / 1000 - (pts - p0)).slice(30);
const wall = arrivals.length > 60 ? (arrivals[arrivals.length - 1][0] - arrivals[30][0]) / 1000 : 0;
const tags = /Video: h264 \(High\)[^\n]*?(yuvj?420p\([^)]*\))/.exec(sinkHead)?.[1] || "";
const out = {
  ffmpeg: execFileSync(FF, ["-version"], { encoding: "utf8" }).split("\n")[0].split(" ").slice(0, 3).join(" "),
  preset: process.env.X264_PRESET || "(default)", cpus: ncpu,
  recording_frames: frames, received: arrivals.length,
  speed: wall ? Math.round(((arrivals.length - 31) / wall / 30) * 1000) / 1000 : 0,
  fps_out: wall ? Math.round(((arrivals.length - 31) / wall) * 10) / 10 : 0,
  enc_cpu_pct: { mean: Math.round(steady.reduce((a, s) => a + s.enc, 0) / Math.max(1, steady.length)), p95: Math.round(pct(steady.map((s) => s.enc), 0.95)) },
  machine_cpu_pct: { mean: Math.round(steady.reduce((a, s) => a + s.all, 0) / Math.max(1, steady.length)), p95: Math.round(pct(steady.map((s) => s.all), 0.95)) },
  latency_ms: { p50: Math.round(pct(lat, 0.5) * 1000), p95: Math.round(pct(lat, 0.95) * 1000), max: Math.round(pct(lat, 1) * 1000) },
  tail_ms: arrivals.length ? Math.round(arrivals[arrivals.length - 1][0] - tEnd) : null,
  colour: tags,
  errors: (relayLog.match(/ffmpeg: .*/g) || []).filter((l) => !/Queue input is backward|Non-monotonic DTS/.test(l)).slice(0, 5),
};
console.log(JSON.stringify(out));
process.exit(0);
