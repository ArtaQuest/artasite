// ArtaCast Live relay — see README.md.
//
// The host's browser opens a WebSocket here, sends {"t":"hello","ticket":…,"mime":…}, waits for
// {"t":"ready"}, then streams WebM chunks (MediaRecorder output). Each connection gets one ffmpeg
// that re-encodes to H.264/AAC (constant keyframe interval, as YouTube requires) and pushes FLV
// over RTMPS to the ingest address sealed inside the ticket. The stream key is never logged.
//
// {"t":"selftest","ticket":…} (ticket payload {s:"selftest",e}) instead runs selftest.mjs — a
// short synthetic 1080p30 encode to a local RTMP listener — and answers {"t":"selftest",ok,…}.
// WordPress asks for it before every episode. Refused while a real stream is on.
import http from "node:http";
import fs from "node:fs";
import os from "node:os";
import { spawn, spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { WebSocketServer } from "ws";
import { openTicket, targetAllowed } from "./ticket.mjs";
import { ffmpegArgs, webmColour, withNeonCOverlay } from "./encode.mjs";
import { selfTest } from "./selftest.mjs";
// This process serves the live encode, the optional pace-meter PNG overlay, and the post-show finish job.
import { countWords, WpmTracker } from "./wpm.mjs";
import { SpeakerStatsTracker } from "./neonCStats.mjs";
import {
  ensureOverlayFifo,
  openOverlayFifoWriter,
  paceOverlayEnabled,
  startOverlayPump,
} from "./neonCOverlayGenerator.mjs";
import { handleFinishRequest, hasActiveFinish, stopFinishJobs } from "./finish-job.mjs";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PYTHON = process.env.PYTHON || "python3";
const ASR_SCRIPT = path.join(HERE, "asr_worker.py");
const ASR_AVAILABLE = String(process.env.ASR_ENABLED || "1") !== "0"
  && spawnSync(PYTHON, [ASR_SCRIPT, "--check"], { stdio: "ignore" }).status === 0;
const POSTPROC_TAG = String(process.env.AUDIO_POSTPROC || "1") === "0"
  ? "bt709"
  : "bt709+denoise+eq+comp+limiter";

const PORT = Number(process.env.PORT || 8790);
const SECRET = process.env.CAST_LIVE_RELAY_SECRET || "";
const FFMPEG = process.env.FFMPEG || "ffmpeg";
const MAX_STREAMS = Number(process.env.MAX_STREAMS || 3);
const ORIGINS = (process.env.ALLOWED_ORIGINS || "https://artaquest.com,https://www.artaquest.com").split(",").map((s) => s.trim()).filter(Boolean);
const TARGETS = (process.env.ALLOWED_TARGET_HOSTS || "youtube.com").split(",").map((s) => s.trim().toLowerCase()).filter(Boolean);
const MAX_CHUNK = 8 * 1024 * 1024;
// The self-test's local RTMP listener (127.0.0.1 only). Tests pass a free port so parallel runs never collide.
const SELFTEST_PORT = Number(process.env.SELFTEST_RTMP_PORT || 19351);

if (SECRET.length < 32) {
  console.error("CAST_LIVE_RELAY_SECRET must be set (32+ characters, the same value as in the WordPress vault).");
  process.exit(1);
}

const log = (...a) => console.log(new Date().toISOString(), ...a);
/** Never print a stream key: rtmps://host/app/<key> → rtmps://host/app/••• */
const redact = (url) => String(url).replace(/(rtmps?:\/\/[^/]+\/[^/]+\/).+$/i, "$1•••");

/** request id → the live session, so a reconnect for the same episode replaces the old one. */
const sessions = new Map();
let selftesting = false;

const server = http.createServer((req, res) => {
  const pathOnly = String(req.url || "/").split("?")[0];
  if (pathOnly === "/healthz") {
    res.writeHead(200, { "content-type": "application/json", "cache-control": "no-store" });
    res.end(JSON.stringify({
      ok: true, streams: sessions.size, max: MAX_STREAMS, selftest: selftesting,
      postproc: POSTPROC_TAG, asr: ASR_AVAILABLE, finishing: hasActiveFinish(),
    }));
    return;
  }
  // Post-show CPU finish: transcript, chapters, audiograms, YouTube metadata (finish-job.mjs).
  if (pathOnly === "/finish" || pathOnly.startsWith("/finish/")) {
    handleFinishRequest(req, res, { secret: SECRET, activeStreams: () => sessions.size }).catch((err) => {
      log("finish:", err && err.message ? err.message : err);
      if (!res.headersSent) {
        res.writeHead(500, { "content-type": "application/json" });
        res.end(JSON.stringify({ ok: false, error: "finish_failed" }));
      } else {
        try { res.end(); } catch { /* closed */ }
      }
    });
    return;
  }
  res.writeHead(404); res.end();
});

const wss = new WebSocketServer({
  server, path: "/ingest", maxPayload: MAX_CHUNK,
  verifyClient: ({ origin }) => !origin || ORIGINS.includes(origin) || ORIGINS.includes("*"),
});

wss.on("connection", (ws, req) => {
  const ip = req.headers["x-forwarded-for"] || req.socket.remoteAddress;
  let ff = null;
  let asr = null;
  let rid = 0;
  let target = ""; // the ingest, once the ticket is accepted
  let bytes = 0, lastBytes = 0, lastAt = Date.now();
  let statsTimer = null;
  let overlayStop = null;
  let overlayPath = "";
  let overlayHost = null;
  const overlayT0 = { at: 0 };
  const overlayNow = () => Date.now() - overlayT0.at;
  const wpm = new WpmTracker();
  const say = (o) => { try { ws.send(JSON.stringify(o)); } catch { /* closed */ } };
  const bail = (message) => { say({ t: "error", message }); try { ws.close(1011, message.slice(0, 120)); } catch { /* closed */ } };
  const hello = setTimeout(() => bail("No ticket within 10 seconds."), 10000);

  const end = () => {
    clearTimeout(hello);
    if (statsTimer) clearInterval(statsTimer);
    if (overlayStop) { overlayStop(); overlayStop = null; }
    else if (overlayPath) { try { fs.unlinkSync(overlayPath); } catch { /* already gone */ } overlayPath = ""; }
    if (asr) { try { asr.stdin.end(); } catch { /* gone */ } const a = asr; setTimeout(() => { try { a.kill("SIGTERM"); } catch { /* gone */ } }, 1500); asr = null; }
    if (ff) { try { ff.stdin.end(); } catch { /* gone */ } const p = ff; setTimeout(() => { try { p.kill("SIGINT"); } catch { /* gone */ } }, 4000); ff = null; }
    if (rid && sessions.get(rid)?.ws === ws) sessions.delete(rid);
  };

  ws.on("message", (data, isBinary) => {
    if (!isBinary) {
      if (ff || target) return; // one hello per connection
      let m;
      try { m = JSON.parse(String(data)); } catch { bail("Bad hello."); return; }
      if (m?.t === "selftest") {
        const st = openTicket(m.ticket, SECRET);
        if (!st || st.s !== "selftest") { bail("This ticket is not valid — press Go live again."); return; }
        if (!(Number(st.e) > Date.now() / 1000)) { bail("This ticket has expired — press Go live again."); return; }
        if (sessions.size > 0) { bail("A stream is live — the self-test does not run now."); return; }
        if (selftesting) { bail("A self-test is already running."); return; }
        clearTimeout(hello);
        selftesting = true;
        log(`self-test from ${ip}: start`);
        selfTest({ ffmpeg: FFMPEG, port: SELFTEST_PORT }).then((r) => {
          selftesting = false;
          log(`self-test: ${r.ok ? "pass" : "FAIL"} — ${r.frames}/${r.expected} frames, encode ${r.encode_s}s for ${r.seconds}s (${r.note})`);
          say({ t: "selftest", ...r });
          try { ws.close(1000, "done"); } catch { /* closed */ }
        });
        return;
      }
      if (m?.t !== "hello") { bail("Bad hello."); return; }
      const tk = openTicket(m.ticket, SECRET);
      if (!tk || typeof tk.u !== "string") { bail("This ticket is not valid — press Go live again."); return; }
      if (!(Number(tk.e) > Date.now() / 1000)) { bail("This ticket has expired — press Go live again."); return; }
      if (!targetAllowed(tk.u, TARGETS)) { bail("This ticket names an ingest the relay does not forward to."); return; }
      rid = Number(tk.r) || 0;
      const prev = sessions.get(rid);
      if (prev) { log(`request ${rid}: replaced by a new connection`); try { prev.ws.close(1000, "replaced"); } catch { /* gone */ } }
      if (!prev && sessions.size >= MAX_STREAMS) { bail("The relay is at capacity — try again in a minute."); return; }
      clearTimeout(hello);
      log(`request ${rid}: start from ${ip} → ${redact(tk.u)} (${String(m.mime || "").slice(0, 40)})`);
      // ffmpeg starts on the FIRST chunk, not now: that chunk carries the WebM header, whose Colour
      // element says the picture's range (encode.mjs webmColour) — the one thing ffmpeg's VP8
      // decoder cannot tell. MediaRecorder sends it within 500 ms of "ready".
      target = tk.u;
      sessions.set(rid, { ws, ff: null, at: Date.now() });
      statsTimer = setInterval(() => {
        const now = Date.now();
        const snap = wpm.snapshot(now);
        say({
          t: "stats",
          kbps: ((bytes - lastBytes) * 8) / Math.max(1, now - lastAt),
          s: Math.round((now - (sessions.get(rid)?.at || now)) / 1000),
          postproc: POSTPROC_TAG,
          wpm: snap.wpm,
          wpm_avg: snap.wpm_avg,
        });
        lastBytes = bytes; lastAt = now;
      }, 5000);
      say({ t: "ready", postproc: POSTPROC_TAG, asr: ASR_AVAILABLE });
      return;
    }
    if (!target) { bail("Send the ticket first."); return; }
    if (!ff) {
      const colour = webmColour(data);
      log(`request ${rid}: picture ${colour.range || "range unsaid"}${colour.matrix ? `, ${colour.matrix}` : ""} → BT.709 limited (${POSTPROC_TAG}, asr=${ASR_AVAILABLE})`);
      if (ASR_AVAILABLE) {
        try {
          asr = spawn(PYTHON, [ASR_SCRIPT], { stdio: ["pipe", "pipe", "ignore"] });
          asr.stdin.on("error", () => { /* worker exited — stream continues */ });
          let lineBuf = "";
          asr.stdout.on("data", (chunk) => {
            lineBuf += String(chunk);
            let nl;
            while ((nl = lineBuf.indexOf("\n")) >= 0) {
              const line = lineBuf.slice(0, nl).trim();
              lineBuf = lineBuf.slice(nl + 1);
              if (!line) continue;
              try {
                const ev = JSON.parse(line);
                if (typeof ev.text === "string" && ev.text.trim()) {
                  const spanMs = Math.max(800, Math.round(((Number(ev.end_s) || 0) - (Number(ev.start_s) || 0)) * 1000));
                  const snap = wpm.ingest(ev.text, !!ev.final, Date.now(), spanMs);
                  if (overlayHost && ev.final) {
                    const words = countWords(ev.text);
                    // Arrival time on the relay's monotonic clock. start_s is behind that clock
                    // once the 1 Hz pump has ticked, and the tracker would drop it as out of order.
                    if (words > 0) overlayHost.pushWord(overlayNow(), words);
                  }
                  say({ t: "transcript", text: ev.text, final: !!ev.final, start_s: ev.start_s, end_s: ev.end_s, wpm: snap.wpm, wpm_avg: snap.wpm_avg });
                }
              } catch { /* ignore malformed line */ }
            }
          });
          asr.on("error", () => { asr = null; });
          asr.on("exit", () => { asr = null; });
        } catch {
          asr = null;
        }
      }
      const useAsrPipe = !!asr;
      const overlayOn = paceOverlayEnabled(process.env);
      let ffArgs = ffmpegArgs(target, process.env, colour, { asrPipe: useAsrPipe });
      if (overlayOn) {
        const dir = process.env.NEON_C_OVERLAY_DIR || (fs.existsSync("/dev/shm") ? "/dev/shm" : os.tmpdir());
        const candidate = path.join(dir, `neon_c_overlay_${rid}.pipe`);
        try {
          ensureOverlayFifo(candidate);
          ffArgs = withNeonCOverlay(ffArgs, candidate);
          overlayPath = candidate;
        } catch (err) {
          log(`request ${rid}: pace overlay off (${err instanceof Error ? err.message : err})`);
          overlayPath = "";
        }
      }
      ff = spawn(FFMPEG, ffArgs, {
        stdio: useAsrPipe ? ["pipe", "ignore", "pipe", "pipe"] : ["pipe", "ignore", "pipe"],
      });
      if (overlayPath) {
        const hostTracker = new SpeakerStatsTracker("host");
        const guestTracker = new SpeakerStatsTracker("guest");
        overlayHost = hostTracker;
        overlayT0.at = Date.now();
        const pipe = overlayPath;
        const mineOverlay = ff;
        openOverlayFifoWriter(pipe).then((stream) => {
          if (ff !== mineOverlay) {
            try { stream.end(); } catch { /* replaced */ }
            return;
          }
          const stopPump = startOverlayPump(stream, hostTracker, guestTracker, overlayNow);
          overlayStop = () => {
            stopPump();
            try { stream.end(); } catch { /* closed */ }
            try { fs.unlinkSync(pipe); } catch { /* already gone */ }
            if (overlayPath === pipe) overlayPath = "";
          };
        }).catch((err) => {
          log(`request ${rid}: pace overlay pipe (${err instanceof Error ? err.message : err})`);
        });
      }
      if (useAsrPipe && ff.stdio[3]) {
        // Always drain pipe:3 inside Node so an ASR worker exit can never backpressure or EPIPE ffmpeg.
        ff.stdio[3].on("data", (pcm) => {
          if (asr && asr.stdin && !asr.stdin.destroyed && asr.stdin.writable) {
            try { asr.stdin.write(pcm); } catch { /* drop PCM, keep YouTube live */ }
          }
        });
        ff.stdio[3].on("error", () => { /* closed */ });
      }
      const s = sessions.get(rid); if (s?.ws === ws) s.ff = ff;
      const mine = ff;
      ff.stderr.on("data", (d) => { const t = String(d).trim(); if (t) log(`request ${rid}: ffmpeg: ${redact(t).slice(0, 300)}`); });
      ff.stdin.on("error", () => { /* ffmpeg went away; its exit says why */ });
      ff.on("exit", (code, sig) => {
        log(`request ${rid}: ffmpeg exited (${code ?? sig})`);
        if (ff === mine && ws.readyState === ws.OPEN) bail(code === 0 ? "The stream ended." : "The relay lost the connection to YouTube.");
      });
    }
    bytes += data.length;
    if (!ff.stdin.write(data)) {
      // ffmpeg is behind; let the socket's own buffering absorb a moment of it.
      ws.pause?.();
      ff.stdin.once("drain", () => ws.resume?.());
    }
  });
  ws.on("close", () => { if (rid) log(`request ${rid}: closed`); end(); });
  ws.on("error", () => end());
});

server.listen(PORT, () => log(`ArtaCast live relay on :${server.address().port} (origins: ${ORIGINS.join(", ")}; targets: ${TARGETS.join(", ")})`));

for (const sig of ["SIGINT", "SIGTERM"]) {
  process.on(sig, () => {
    log(`${sig}: closing ${sessions.size} stream(s)`);
    stopFinishJobs();
    for (const { ws } of sessions.values()) { try { ws.close(1001, "relay restarting"); } catch { /* gone */ } }
    setTimeout(() => process.exit(0), 1500);
  });
}
