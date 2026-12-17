// ArtaCast Live relay — see README.md.
//
// The host's browser opens a WebSocket here, sends {"t":"hello","ticket":…,"mime":…}, waits for
// {"t":"ready"}, then streams WebM chunks (MediaRecorder output). Each connection gets one ffmpeg
// that re-encodes to H.264/AAC (constant keyframe interval, as YouTube requires) and pushes FLV
// over RTMPS to the ingest address WordPress returns for this episode. The stream key is never
// logged and never sealed into the browser ticket.
//
import { createAudioIngestManager } from "./audio-ingest.mjs";
// {"t":"selftest","ticket":…} (ticket payload {s:"selftest",e}) instead runs selftest.mjs — a
// short synthetic 1080p30 encode to a local RTMP listener — and answers {"t":"selftest",ok,…}.
// WordPress asks for it before every episode. Refused while a real stream is on.
import http from "node:http";
import fs from "node:fs";
import crypto from "node:crypto";
import os from "node:os";
import { spawn, spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { WebSocketServer } from "ws";
import { openTicket, targetAllowed } from "./ticket.mjs";
import { ffmpegArgs, webmColour, withNeonCOverlay } from "./encode.mjs";
import { selfTest } from "./selftest.mjs";
// This process serves the live encode, the optional pace-meter PNG overlay, and the post-show finish job.
import { PUSH_MS, WpmTracker, normalizeWordTimestamps } from "./wpm.mjs";
import {
  ensureOverlayFifo,
  openOverlayFifoWriter,
  paceOverlayEnabled,
  preflightOverlayCanvas,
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
const WP_API_BASE = (process.env.WP_API_BASE || "https://artaquest.com/wp-json/aq/v1").replace(/\/+$/, "");
const isDirectRun = process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);
const MAX_STREAMS = Number(process.env.MAX_STREAMS || 3);
const ORIGINS = (process.env.ALLOWED_ORIGINS || "https://artaquest.com,https://www.artaquest.com").split(",").map((s) => s.trim()).filter(Boolean);
const TARGETS = (process.env.ALLOWED_TARGET_HOSTS || "youtube.com").split(",").map((s) => s.trim().toLowerCase()).filter(Boolean);
const MAX_CHUNK = 8 * 1024 * 1024;
// The self-test's local RTMP listener (127.0.0.1 only). Tests pass a free port so parallel runs never collide.
const SELFTEST_PORT = Number(process.env.SELFTEST_RTMP_PORT || 19351);

if (isDirectRun && SECRET.length < 32) {
  console.error("CAST_LIVE_RELAY_SECRET must be set (32+ characters, the same value as in the WordPress vault).");
  process.exit(1);
}

const log = (...a) => console.log(new Date().toISOString(), ...a);
/** Never print a stream key: rtmps://host/app/<key> → rtmps://host/app/••• — every URL in the text,
 *  on any line (ffmpeg stderr arrives in multi-line chunks), and never across whitespace. */
export const redact = (text) => String(text).replace(/(rtmps?:\/\/[^\s/]+\/[^\s/]+\/)\S+/gi, "$1•••");

/** Constant-time check for Authorization: Bearer <CAST_LIVE_RELAY_SECRET> on WS upgrade headers. */
export function hasValidBearerAuth(authHeader, secret = SECRET) {
  if (!secret || secret.length < 32 || typeof authHeader !== "string") return false;
  const m = authHeader.trim().match(/^Bearer\s+(.+)$/i);
  if (!m) return false;
  const a = Buffer.from(m[1].trim(), "utf8");
  const b = Buffer.from(secret, "utf8");
  return a.length === b.length && crypto.timingSafeEqual(a, b);
}

/** Normalize an expected-speaker count or UID list; returns null when unknown (fail-safe). */
export function resolveExpectedSpeakers(input) {
  if (input === null || input === undefined || input === "") return null;
  if (Array.isArray(input)) {
    if (input.length === 0) return null;
    const nums = input.map(Number);
    if (nums.some((n) => !Number.isInteger(n) || n <= 0)) return null;
    return [...new Set(nums)];
  }
  const n = Math.floor(Number(input));
  return Number.isFinite(n) && n >= 1 ? n : null;
}

/** Process one JSON event from asr_worker.py, updating the pace tracker and returning the WS transcript payload. */
export function handleAsrEvent(ev, wpm, nowMs = Date.now()) {
  if (!ev || typeof ev.text !== "string" || !ev.text.trim()) return null;
  const startS = Number(ev.start_s);
  const endS = Number(ev.end_s);
  const spanMs = Math.max(800, Math.round(((Number.isFinite(endS) ? endS : 0) - (Number.isFinite(startS) ? startS : 0)) * 1000));
  const words = normalizeWordTimestamps(ev.words);
  const segEndS = Number.isFinite(endS) ? endS : null;
  const snap = wpm.ingest(ev.text, !!ev.final, nowMs, spanMs, words, segEndS);
  const msg = {
    t: "transcript",
    text: ev.text,
    final: !!ev.final,
    start_s: ev.start_s,
    end_s: ev.end_s,
    wpm: snap.wpm,
    wpm_avg: snap.wpm_avg,
    mean: snap.mean,
    std: snap.std,
    meanZone: snap.meanZone,
    stdZone: snap.stdZone,
    bins: snap.bins,
  };
  if (words !== null) msg.words = words;
  return msg;
}

/** Fetch the RTMPS ingest URL from WordPress using the relay secret (no stream key in browser tickets). */
export async function fetchIngestUrl({ requestId, meetId, wpApiBase = WP_API_BASE, secret = SECRET, fetchImpl = fetch }) {
  if (!secret || secret.length < 32) throw new Error("CAST_LIVE_RELAY_SECRET not configured");
  const payload = requestId ? { id: Number(requestId) } : { meet: Number(meetId) };
  const res = await fetchImpl(`${wpApiBase}/artacast/live/ingest`, {
    method: "POST",
    headers: {
      Authorization: `Bearer ${secret}`,
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify(payload),
  });
  const body = await res.json().catch(() => ({}));
  if (!res.ok || !body?.rtmps_url) {
    throw new Error(`WP ingest fetch failed (${res.status}): ${body?.message || body?.error || "unknown"}`);
  }
  const expectedSpeakers = resolveExpectedSpeakers(
    body.expected_speaker_uids ?? body.participant_uids ?? body.expected_speakers
  );
  return {
    rtmpsUrl: String(body.rtmps_url),
    requestId: Number(body.request_id) || 0,
    roomId: Number(body.room_id) || 0,
    broadcastId: String(body.broadcast_id || ""),
    streamId: String(body.stream_id || ""),
    expectedSpeakers,
  };
}

/** Fire-and-forget authoritative WPM snapshot push to WordPress RoomWpm.php. Never throws. */
export async function pushWpmSnapshot({ roomId, snapshot, wpApiBase = WP_API_BASE, secret = SECRET, fetchImpl = fetch, timeoutMs = 1200 }) {
  if (!roomId || roomId <= 0 || !secret || secret.length < 32) return false;
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), timeoutMs);
  if (typeof timer.unref === "function") timer.unref();
  try {
    const res = await fetchImpl(`${wpApiBase}/rooms/${Number(roomId)}/wpm-push`, {
      method: "POST",
      headers: {
        Authorization: `Bearer ${secret}`,
        "Content-Type": "application/json",
        Accept: "application/json",
      },
      body: JSON.stringify(snapshot),
      signal: ctrl.signal,
    });
    return !!res?.ok;
  } catch {
    return false;
  } finally {
    clearTimeout(timer);
  }
}

/** request id → the live session, so a reconnect for the same episode replaces the old one. */
const _sessions = new Map();
let selftesting = false;

const server = http.createServer((req, res) => {
  const pathOnly = String(req.url || "/").split("?")[0];
  if (pathOnly === "/healthz") {
    res.writeHead(200, { "content-type": "application/json", "cache-control": "no-store" });
    res.end(JSON.stringify({
      ok: true, streams: _sessions.size, max: MAX_STREAMS, selftest: selftesting,
      postproc: POSTPROC_TAG, asr: ASR_AVAILABLE, finishing: hasActiveFinish(),
      audio: _audioIngest.getHealthz(),
    }));
    return;
  }
  // Post-show CPU finish: transcript, chapters, audiograms, YouTube metadata (finish-job.mjs).
  if (pathOnly === "/finish" || pathOnly.startsWith("/finish/")) {
    handleFinishRequest(req, res, { secret: SECRET, activeStreams: () => _sessions.size }).catch((err) => {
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

const originOk = (origin) => !origin || ORIGINS.includes(origin) || ORIGINS.includes("*");
const audioOriginOk = (origin) => Boolean(origin) && (ORIGINS.includes(origin) || ORIGINS.includes("*"));
const wss = new WebSocketServer({ noServer: true, maxPayload: MAX_CHUNK });
const audioWss = new WebSocketServer({ noServer: true, maxPayload: 32 * 1024 });
const _audioIngest = createAudioIngestManager({ env: process.env, secret: SECRET });
audioWss.on("connection", (ws, req) => _audioIngest.handleConnection(ws, req));

server.on("upgrade", (req, socket, head) => {
  const pathname = new URL(req.url || "/", "http://localhost").pathname;
  if (pathname === "/ingest") {
    if (!originOk(req.headers.origin)) { socket.destroy(); return; }
    wss.handleUpgrade(req, socket, head, (ws) => wss.emit("connection", ws, req));
  } else if (pathname === "/audio") {
    if (!audioOriginOk(req.headers.origin)) { socket.destroy(); return; }
    audioWss.handleUpgrade(req, socket, head, (ws) => audioWss.emit("connection", ws, req));
  } else {
    socket.destroy();
  }
});

export function attachIngestConnection(ws, req, deps = {}) {
  const relaySecret = deps.secret ?? SECRET;
  const relayEnv = deps.env ?? process.env;
  const checkOverlayCanvas = deps.preflightOverlayCanvas ?? preflightOverlayCanvas;
  const fetchIngest = deps.fetchIngestUrl ?? fetchIngestUrl;
  const audioIngest = deps.audioIngest ?? _audioIngest;
  const sessions = deps.sessions ?? _sessions;
  const targets = deps.targets ?? TARGETS;
  const maxStreams = deps.maxStreams ?? MAX_STREAMS;
  const spawnFn = deps.spawn ?? spawn;
  const ip = req.headers["x-forwarded-for"] || req.socket.remoteAddress;
  const bearerAuthed = hasValidBearerAuth(req.headers.authorization, relaySecret);
  let ff = null;
  let asr = null;
  let rid = 0;
  let roomId = 0;
  let expectedSpeakers = null;
  let target = ""; // the ingest, once WordPress has handed it over
  let handshaking = false;
  let bytes = 0, lastBytes = 0, lastAt = Date.now();
  let statsTimer = null;
  let lastWpmWarnAt = 0;
  let overlayStop = null;
  let overlayAbort = null;
  let overlayPath = "";
  const wpm = new WpmTracker();
  const say = (o) => { try { ws.send(JSON.stringify(o)); } catch { /* closed */ } };
  const bail = (message) => { say({ t: "error", message }); try { ws.close(1011, message.slice(0, 120)); } catch { /* closed */ } };
  const hello = setTimeout(() => bail("No ticket within 10 seconds."), 10000);

  const end = () => {
    clearTimeout(hello);
    if (statsTimer) clearInterval(statsTimer);
    if (overlayAbort) { overlayAbort.abort(); overlayAbort = null; }
    if (overlayStop) { overlayStop(); overlayStop = null; }
    else if (overlayPath) { try { fs.unlinkSync(overlayPath); } catch { /* already gone */ } overlayPath = ""; }
    if (asr) { try { asr.stdin.end(); } catch { /* gone */ } const a = asr; setTimeout(() => { try { a.kill("SIGTERM"); } catch { /* gone */ } }, 1500); asr = null; }
    if (rid && sessions.get(rid)?.ws === ws) audioIngest.detachBroadcast(rid);
    if (ff) { try { ff.stdin.end(); } catch { /* gone */ } const p = ff; setTimeout(() => { try { p.kill("SIGINT"); } catch { /* gone */ } }, 4000); ff = null; }
    if (rid && sessions.get(rid)?.ws === ws) sessions.delete(rid);
  };

  ws.on("message", async (data, isBinary) => {
    if (!isBinary) {
      if ((ff || target || handshaking) && data.length > 4096) return;
      let m;
      try { m = JSON.parse(String(data)); } catch {
        if (ff || target || handshaking) return;
        bail("Bad hello.");
        return;
      }
      if (m?.t === "speakers") {
        if (!target || !rid || sessions.get(rid)?.ws !== ws) return;
        const raw = m.expected_speaker_uids ?? m.expectedSpeakerUids
          ?? m.expected_speakers ?? m.expectedSpeakers ?? m.expected;
        expectedSpeakers = resolveExpectedSpeakers(raw);
        audioIngest.setExpectedSpeakers(rid, expectedSpeakers);
        return;
      }
      if (ff || target || handshaking) return; // one hello per connection
      if (m?.t === "selftest") {
        const st = openTicket(m.ticket, relaySecret);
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
      let reqId = 0;
      let meetId = 0;
      if (m.ticket) {
        const tk = openTicket(m.ticket, relaySecret);
        if (!tk) { bail("This ticket is not valid — press Go live again."); return; }
        if (!(Number(tk.e) > Date.now() / 1000)) { bail("This ticket has expired — press Go live again."); return; }
        // Pre-show secret probe from CastRelay::run_checks(): r === 0 with a disallowed target or mime === "check".
        // Answer "does not forward" only after authenticating and validating expiry, without fetching ingest or spawning ffmpeg.
        if (tk.r === 0 && ((typeof tk.u === "string" && tk.u.length > 0 && !targetAllowed(tk.u, targets)) || m.mime === "check")) {
          bail("This relay does not forward to that address.");
          return;
        }
        if (!(Number(tk.r) > 0)) { bail("This ticket is not valid — press Go live again."); return; }
        reqId = Number(tk.r);
      } else if (bearerAuthed && (Number(m.request_id) > 0 || Number(m.meet_id) > 0)) {
        reqId = Number(m.request_id) || 0;
        meetId = Number(m.meet_id) || 0;
      } else {
        bail("Valid ticket or Bearer relay secret required.");
        return;
      }
      handshaking = true;
      let resolved;
      try {
        resolved = await fetchIngest({ requestId: reqId, meetId });
      } catch {
        handshaking = false;
        bail("Could not fetch YouTube ingest URL from WordPress.");
        return;
      }
      if (ws.readyState !== ws.OPEN) { handshaking = false; return; }
      if (!targetAllowed(resolved.rtmpsUrl, targets)) { handshaking = false; bail("WordPress returned an ingest the relay does not forward to."); return; }
      rid = resolved.requestId || reqId;
      roomId = resolved.roomId || 0;
      const helloExpected = resolveExpectedSpeakers(
        m.expected_speaker_uids ?? m.expectedSpeakerUids ?? m.expected_speakers ?? m.expectedSpeakers
      );
      expectedSpeakers = resolved.expectedSpeakers ?? helloExpected ?? null;
      const prev = sessions.get(rid);
      if (prev) { log(`request ${rid}: replaced by a new connection`); try { prev.ws.close(1000, "replaced"); } catch { /* gone */ } }
      if (!prev && sessions.size >= maxStreams) { handshaking = false; bail("The relay is at capacity — try again in a minute."); return; }
      clearTimeout(hello);
      log(`request ${rid}: start from ${ip} → ${redact(resolved.rtmpsUrl)} (${String(m.mime || "").slice(0, 40)})`);
      // ffmpeg starts on the FIRST chunk, not now: that chunk carries the WebM header, whose Colour
      // element says the picture's range (encode.mjs webmColour) — the one thing ffmpeg's VP8
      // decoder cannot tell. MediaRecorder sends it within 500 ms of "ready".
      target = resolved.rtmpsUrl;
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
          mean: snap.mean,
          std: snap.std,
          meanZone: snap.meanZone,
          stdZone: snap.stdZone,
          bins: snap.bins,
        });
        if (roomId > 0) {
          pushWpmSnapshot({ roomId, snapshot: snap }).then((pushed) => {
            if (!pushed && now - lastWpmWarnAt > 30_000) {
              lastWpmWarnAt = now;
              log(`request ${rid}: wpm-push to room ${roomId} failed (stream unaffected)`);
            }
          });
        }
        lastBytes = bytes; lastAt = now;
      }, PUSH_MS);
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
                const msg = handleAsrEvent(ev, wpm, Date.now());
                if (msg) say(msg);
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
      const useServerAudio = audioIngest.isEnabled();
      const overlayOn = paceOverlayEnabled(relayEnv);
      let ffArgs = ffmpegArgs(target, relayEnv, colour, { asrPipe: useAsrPipe, serverAudioPipe: useServerAudio });
      if (overlayOn) {
        const preflight = checkOverlayCanvas();
        if (!preflight.ok) {
          log(`request ${rid}: pace overlay disabled — canvas preflight failed (${preflight.reason}); falling back to non-overlay pipeline`);
          overlayPath = "";
        } else {
          const dir = relayEnv.NEON_C_OVERLAY_DIR || (fs.existsSync("/dev/shm") ? "/dev/shm" : os.tmpdir());
          const candidate = path.join(dir, `neon_c_overlay_${rid}_${crypto.randomBytes(4).toString("hex")}.pipe`);
          try {
            ensureOverlayFifo(candidate);
            ffArgs = withNeonCOverlay(ffArgs, candidate);
            overlayPath = candidate;
          } catch (err) {
            try { fs.unlinkSync(candidate); } catch { /* not created */ }
            log(`request ${rid}: pace overlay off (${err instanceof Error ? err.message : err})`);
            overlayPath = "";
          }
        }
      }
      const ffStdio = useServerAudio
        ? (useAsrPipe ? ["pipe", "ignore", "pipe", "pipe", "pipe"] : ["pipe", "ignore", "pipe", "ignore", "pipe"])
        : (useAsrPipe ? ["pipe", "ignore", "pipe", "pipe"] : ["pipe", "ignore", "pipe"]);
      ff = spawnFn(FFMPEG, ffArgs, { stdio: ffStdio });
      if (useServerAudio && ff.stdio[4]) {
        ff.stdio[4].on("error", () => { /* closed */ });
        audioIngest.attachBroadcast(rid, ff.stdio[4], { expectedSpeakers });
      }
      if (overlayPath) {
        const pipe = overlayPath;
        const mineOverlay = ff;
        const abortCtrl = new AbortController();
        overlayAbort = abortCtrl;
        ff.once("exit", () => abortCtrl.abort());
        openOverlayFifoWriter(pipe, { signal: abortCtrl.signal }).then((stream) => {
          if (ff !== mineOverlay || abortCtrl.signal.aborted) {
            try { stream.end(); } catch { /* replaced */ }
            return;
          }
          const stopPump = startOverlayPump(stream, wpm, () => Date.now());
          overlayStop = () => {
            stopPump();
            try { stream.end(); } catch { /* closed */ }
            try { fs.unlinkSync(pipe); } catch { /* already gone */ }
            if (overlayPath === pipe) overlayPath = "";
          };
        }).catch((err) => {
          if (err && err.code === "ABORT_ERR") return;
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
    if (audioIngest.isEnabled()) audioIngest.ingestHostWebm(rid, data);
    if (!ff.stdin.write(data)) {
      // ffmpeg is behind; let the socket's own buffering absorb a moment of it.
      ws.pause?.();
      ff.stdin.once("drain", () => ws.resume?.());
    }
  });
  ws.on("close", () => { if (rid) log(`request ${rid}: closed`); end(); });
  ws.on("error", () => end());
}

wss.on("connection", (ws, req) => attachIngestConnection(ws, req));

if (!isDirectRun) {
  // Importers (the relay's own unit tests) must not bind a port or hold the event loop open.
  server.unref();
}

if (isDirectRun) {
  server.listen(PORT, () => log(`ArtaCast live relay on :${server.address().port} (origins: ${ORIGINS.join(", ")}; targets: ${TARGETS.join(", ")})`));

  for (const sig of ["SIGINT", "SIGTERM"]) {
    process.on(sig, () => {
      log(`${sig}: closing ${_sessions.size} stream(s)`);
      stopFinishJobs();
      _audioIngest.close();
      for (const { ws } of _sessions.values()) { try { ws.close(1001, "relay restarting"); } catch { /* gone */ } }
      setTimeout(() => process.exit(0), 1500);
    });
  }
}
