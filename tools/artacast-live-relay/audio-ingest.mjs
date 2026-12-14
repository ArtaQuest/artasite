/**
 * Channel 2 receiver (`RawLegReceiver`) for /audio WebSocket connections on artacast-relay.
 *
 * Phase 2b implementation:
 *   - Validates per-participant sealed tickets ({r, uid, role, e, kind:"raw-audio"}).
 *   - Negotiates codec ("opus" via OggOpus -> ffmpeg, or "webm-opus" via WebM -> ffmpeg).
 *   - Runs decoded 48 kHz mono PCM through supervised `audio_enhancer_worker.py` (per-speaker DF3/RNNoise/stub).
 *   - Orders and aligns per-speaker frames via `SpeakerJitterBuffer` (sampleOffset/seq + PLC).
 *   - Levels (-50 dBFS gate, slow -18 LUFS leveler, >2-speaker -3 dB ducking) and mixes via `AudioBusMixer`.
 *   - Estimates A/V sync offset against the host's decoded WebM audio (`AvSyncEstimator`) with confidence gating.
 *   - Feeds ffmpeg `pipe:4` with automatic clickless fallback to host WebM audio and hysteresis recovery.
 *   - Exposes `/healthz` audio status without leaking secrets or tickets.
 */

import { spawn } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { openTicket } from "./ticket.mjs";
import { audioFilter } from "./encode.mjs";
import {
  AUDIO_HEADER_BYTES,
  AudioBusMixer,
  AvSyncEstimator,
  FRAME_BYTES,
  FRAME_MS,
  FRAME_SAMPLES,
  FrameDelayLine,
  OggOpusMuxer,
  SAMPLE_RATE,
  SpeakerJitterBuffer,
  crossfadePcm,
  parseAudioFrame,
} from "./audio-mixer.mjs";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const WORKER_SCRIPT = path.join(HERE, "audio_enhancer_worker.py");
const SUPPORTED_CODECS = new Set(["opus", "webm-opus"]);

export function validateRawAudioTicket(ticket, secret, nowSec = Date.now() / 1000) {
  if (!secret || String(secret).trim().length === 0) return { ok: false, reason: "missing-secret" };
  const tk = openTicket(ticket, secret);
  if (!tk) return { ok: false, reason: "invalid-ticket" };
  if (tk.kind !== "raw-audio") return { ok: false, reason: "wrong-ticket-kind" };
  if (!(Number(tk.e) > nowSec)) return { ok: false, reason: "expired-ticket" };
  if (!(Number(tk.r) > 0) || !(Number(tk.uid) > 0)) return { ok: false, reason: "missing-ids" };
  if (tk.role !== "host" && tk.role !== "guest") return { ok: false, reason: "invalid-role" };
  return { ok: true, reqId: Number(tk.r), uid: Number(tk.uid), role: tk.role };
}

/**
 * Spawns an ffmpeg subprocess that decodes either raw Opus packets (wrapped in OggOpus) or
 * MediaRecorder `audio/webm;codecs=opus` chunks into 48 kHz mono s16le PCM frames.
 */
export function createFfmpegOpusDecoder({ codec = "opus", ffmpeg = process.env.FFMPEG || "ffmpeg", onPcm, onError }) {
  const muxer = codec === "opus" ? new OggOpusMuxer({ sampleRate: SAMPLE_RATE, channels: 1 }) : null;
  const inputFmt = codec === "opus" ? "ogg" : "webm";
  const proc = spawn(ffmpeg, [
    "-hide_banner", "-loglevel", "error",
    "-f", inputFmt, "-i", "pipe:0",
    "-vn", "-f", "s16le", "-ar", String(SAMPLE_RATE), "-ac", "1", "pipe:1",
  ], { stdio: ["pipe", "pipe", "pipe"] });

  let pcmCarry = Buffer.alloc(0);
  const metaQueue = []; // [{ seq, sampleOffset }]
  let closed = false;

  proc.stdout.on("data", (chunk) => {
    pcmCarry = pcmCarry.length ? Buffer.concat([pcmCarry, chunk]) : chunk;
    while (pcmCarry.length >= FRAME_BYTES) {
      const frame = pcmCarry.subarray(0, FRAME_BYTES);
      pcmCarry = pcmCarry.subarray(FRAME_BYTES);
      const meta = metaQueue.shift() || { seq: 0, sampleOffset: -1 };
      onPcm(frame, meta);
    }
  });
  proc.stdin.on("error", () => { /* decoder exited */ });
  proc.on("error", (err) => { if (!closed) onError?.(err); });
  proc.on("exit", (code) => {
    if (!closed && code !== 0 && code !== null) onError?.(new Error(`decoder-exit-${code}`));
  });

  return {
    write(payload, meta) {
      if (closed || !proc.stdin || proc.stdin.destroyed || !proc.stdin.writable) return false;
      metaQueue.push(meta);
      if (metaQueue.length > 256) metaQueue.shift();
      const wire = muxer ? muxer.wrapPacket(payload, FRAME_SAMPLES) : payload;
      try {
        proc.stdin.write(wire);
        return true;
      } catch {
        return false;
      }
    },
    close() {
      if (closed) return;
      closed = true;
      try { proc.stdin.end(); } catch { /* ignore */ }
      try { proc.kill("SIGTERM"); } catch { /* ignore */ }
    },
  };
}

export function createAudioIngestManager(opts = {}) {
  const env = opts.env || process.env;
  const secret = String(opts.secret || "").trim();
  const enabled = String(env.CAST_AUDIO_ENHANCER_ENABLED || "0") === "1";
  const backend = String(env.CAST_AUDIO_ENHANCER_BACKEND || "stub");
  const maxSpeakers = Number(env.CAST_AUDIO_MAX_SPEAKERS || 3);
  const rtfLimit = Number(env.CAST_AUDIO_RTF_LIMIT || 0.85);
  const maxQueueMs = Number(opts.maxQueueMs ?? env.CAST_AUDIO_MAX_QUEUE_MS ?? 200);
  const legStaleMs = Number(opts.legStaleMs ?? env.CAST_AUDIO_LEG_STALE_MS ?? 1500);
  const recoveryHoldMs = Number(opts.recoveryHoldMs ?? env.CAST_AUDIO_RECOVERY_HOLD_MS ?? 5000);
  const avSyncCheckIntervalMs = Number(opts.avSyncCheckIntervalMs ?? 30000);
  const requireAvSync = opts.requireAvSync ?? false;
  const helloTimeoutMs = Number(opts.helloTimeoutMs ?? 5000);
  const maxConnections = Number(opts.maxConnections ?? 32);
  const maxConnectionsPerIp = Number(opts.maxConnectionsPerIp ?? 4);
  const maxFrameBytes = Number(opts.maxFrameBytes ?? 32 * 1024);
  const maxBytesPerSec = Number(opts.maxBytesPerSec ?? 64 * 1024);
  const maxFramesPerSec = Number(opts.maxFramesPerSec ?? 120);
  const pythonBin = opts.python || env.PYTHON || "python3";
  const ffmpegBin = opts.ffmpeg || env.FFMPEG || "ffmpeg";
  const decoderFactory = opts.decoderFactory || createFfmpegOpusDecoder;
  const nowFn = opts.now || (() => Date.now());

  // reqId -> Map<uid, legState>
  const sessions = new Map();
  // reqId -> broadcastState ({ pipe4, timer, mixer, avSync, delayLine, webmTap, webmQueue, lastOut, usingFallback, lastSyncCheckAt })
  const broadcasts = new Map();
  const connectionsByIp = new Map();

  let activeConnections = 0;
  let activeBackend = backend;
  let enhancerRtf = 0;
  let queueMs = 0;
  let avSyncOffsetMs = 0;
  let avSyncConfidence = 0;
  let fallbackActive = !enabled;
  let fallbackReason = enabled ? null : "feature-flag-off";
  let healthySince = 0;
  let enhancerCrashed = false;
  let worker = null;
  let workerOutCarry = Buffer.alloc(0);
  let workerErrCarry = "";
  let workerRestarts = 0;
  let lastWorkerRestartAt = 0;
  // (speakerKey -> { reqId, uid, metaQueue })
  const speakerRoutes = new Map();
  let nextSpeakerKey = 1;

  function setFallback(reason) {
    fallbackActive = true;
    fallbackReason = reason;
    healthySince = 0;
  }

  function evaluateHealth(now = nowFn(), { reqId = null } = {}) {
    if (!enabled) {
      setFallback("feature-flag-off");
      return;
    }
    if (enhancerCrashed) {
      setFallback("enhancer-crash");
      return;
    }
    if (enhancerRtf > rtfLimit) {
      setFallback(`rtf-overrun:${enhancerRtf.toFixed(2)}`);
      return;
    }
    if (queueMs > maxQueueMs) {
      setFallback(`queue-overrun:${Math.round(queueMs)}ms`);
      return;
    }

    if (reqId !== null) {
      const legs = sessions.get(reqId);
      if (!legs || legs.size === 0) {
        setFallback("no-raw-legs");
        return;
      }
      for (const leg of legs.values()) {
        if (now - leg.lastAt > legStaleMs) {
          setFallback(`stale-leg:${leg.uid}`);
          return;
        }
      }
      if (requireAvSync && avSyncConfidence < 0.35) {
        setFallback("av-sync-low-confidence");
        return;
      }
    }

    // Recovery hysteresis: require safety margin + sustained hold before leaving fallback.
    if (fallbackActive) {
      const rtfRecovered = enhancerRtf <= rtfLimit * 0.85;
      const queueRecovered = queueMs <= maxQueueMs * 0.5;
      const syncRecovered = !requireAvSync || avSyncConfidence >= 0.45;
      if (rtfRecovered && queueRecovered && syncRecovered) {
        if (!healthySince) healthySince = now;
        if (now - healthySince >= recoveryHoldMs) {
          fallbackActive = false;
          fallbackReason = null;
          healthySince = 0;
        }
      } else {
        healthySince = 0;
      }
    }
  }

  function ensureEnhancerWorker() {
    if (opts.directEnhance) return null;
    if (worker && !worker.killed && worker.exitCode === null) return worker;
    const now = nowFn();
    if (now - lastWorkerRestartAt < 2000 && workerRestarts >= 3) return null;
    if (now - lastWorkerRestartAt > 60000) workerRestarts = 0;
    lastWorkerRestartAt = now;
    workerRestarts++;

    const proc = opts.enhancerProcessFactory
      ? opts.enhancerProcessFactory({ pythonBin, workerScript: WORKER_SCRIPT, env, backend })
      : spawn(pythonBin, [WORKER_SCRIPT], {
        env: { ...env, CAST_AUDIO_ENHANCER_BACKEND: backend },
        stdio: ["pipe", "pipe", "pipe"],
      });

    worker = proc;
    workerOutCarry = Buffer.alloc(0);
    workerErrCarry = "";

    proc.stdout.on("data", (chunk) => {
      workerOutCarry = workerOutCarry.length ? Buffer.concat([workerOutCarry, chunk]) : chunk;
      while (workerOutCarry.length >= AUDIO_HEADER_BYTES) {
        const spkKey = workerOutCarry.readUInt32LE(0);
        const seq = workerOutCarry.readUInt32LE(4);
        const nbytes = workerOutCarry.readUInt32LE(8);
        if (workerOutCarry.length < AUDIO_HEADER_BYTES + nbytes) break;
        const pcm = workerOutCarry.subarray(AUDIO_HEADER_BYTES, AUDIO_HEADER_BYTES + nbytes);
        workerOutCarry = workerOutCarry.subarray(AUDIO_HEADER_BYTES + nbytes);
        deliverEnhancedPcm(spkKey, seq, pcm);
      }
    });

    proc.stderr.on("data", (d) => {
      workerErrCarry += String(d);
      let nl;
      while ((nl = workerErrCarry.indexOf("\n")) >= 0) {
        const line = workerErrCarry.slice(0, nl).trim();
        workerErrCarry = workerErrCarry.slice(nl + 1);
        if (!line) continue;
        try {
          const ev = JSON.parse(line);
          if (ev.event === "ready" && ev.backend) {
            activeBackend = String(ev.backend);
            enhancerCrashed = false;
          } else if (ev.event === "fallback" && ev.to) {
            activeBackend = String(ev.to);
          } else if (ev.event === "telemetry" && typeof ev.rtf === "number") {
            if (ev.backend) activeBackend = String(ev.backend);
            updateEnhancerTelemetry({ rtf: ev.rtf, qMs: computeMaxQueueMs() });
          }
        } catch { /* ignore non-JSON stderr */ }
      }
    });

    proc.stdin?.on("error", () => { /* worker exited */ });
    proc.on("error", () => {
      if (worker === proc) {
        worker = null;
        enhancerCrashed = true;
        setFallback("enhancer-crash");
      }
    });
    proc.on("exit", (code) => {
      if (worker === proc) {
        worker = null;
        if (code !== 0 && code !== null) {
          enhancerCrashed = true;
          setFallback("enhancer-crash");
        }
      }
    });
    return proc;
  }

  function deliverEnhancedPcm(spkKey, seq, pcm) {
    const route = speakerRoutes.get(spkKey);
    if (!route) return;
    const leg = sessions.get(route.reqId)?.get(route.uid);
    if (!leg) return;
    const meta = route.metaQueue.shift() || { seq, sampleOffset: seq * FRAME_SAMPLES };
    leg.jitter.push({ seq: meta.seq, sampleOffset: meta.sampleOffset, pcm, now: nowFn() });
    queueMs = computeMaxQueueMs();
  }

  function submitToEnhancer(leg, pcm, meta) {
    if (opts.directEnhance) {
      const enhanced = opts.directEnhance(leg.speakerKey, pcm);
      leg.jitter.push({ seq: meta.seq, sampleOffset: meta.sampleOffset, pcm: enhanced, now: nowFn() });
      queueMs = computeMaxQueueMs();
      return;
    }
    const proc = ensureEnhancerWorker();
    if (!proc || !proc.stdin || proc.stdin.destroyed || !proc.stdin.writable) {
      setFallback("enhancer-crash");
      return;
    }
    const route = speakerRoutes.get(leg.speakerKey);
    if (route) {
      route.metaQueue.push(meta);
      if (route.metaQueue.length > 256) route.metaQueue.shift();
    }
    const hdr = Buffer.alloc(AUDIO_HEADER_BYTES);
    hdr.writeUInt32LE(leg.speakerKey >>> 0, 0);
    hdr.writeUInt32LE(meta.seq >>> 0, 4);
    hdr.writeUInt32LE(pcm.length >>> 0, 8);
    try {
      proc.stdin.write(Buffer.concat([hdr, pcm]));
    } catch {
      enhancerCrashed = true;
      setFallback("enhancer-crash");
    }
  }

  function computeMaxQueueMs() {
    let maxQ = 0;
    for (const legs of sessions.values()) {
      for (const leg of legs.values()) {
        const q = leg.jitter.getQueueMs();
        if (q > maxQ) maxQ = q;
      }
    }
    return maxQ;
  }

  function cleanupLeg(leg) {
    if (leg.decoder) {
      try { leg.decoder.close(); } catch { /* ignore */ }
      leg.decoder = null;
    }
    speakerRoutes.delete(leg.speakerKey);
    const bc = broadcasts.get(leg.reqId);
    if (bc) bc.mixer.removeSpeaker(leg.uid);
  }

  function handleConnection(ws, req = null) {
    if (!enabled) {
      ws.send(JSON.stringify({ t: "error", message: "Server raw audio is disabled." }));
      ws.close(1008, "disabled");
      return;
    }
    if (!secret) {
      ws.send(JSON.stringify({ t: "error", message: "Server raw audio is not configured." }));
      ws.close(1011, "missing-secret");
      return;
    }

    const ip = String(req?.headers?.["x-forwarded-for"] || req?.socket?.remoteAddress || "unknown").split(",")[0].trim();
    const ipCount = connectionsByIp.get(ip) || 0;
    if (activeConnections >= maxConnections || ipCount >= maxConnectionsPerIp) {
      ws.send(JSON.stringify({ t: "error", message: "too-many-connections" }));
      ws.close(1013, "too-many-connections");
      return;
    }
    activeConnections++;
    connectionsByIp.set(ip, ipCount + 1);

    let authed = null;
    let closed = false;
    const helloTimer = setTimeout(() => {
      if (!authed && !closed) {
        try { ws.send(JSON.stringify({ t: "error", message: "hello-timeout" })); } catch { /* ignore */ }
        ws.close(1008, "hello-timeout");
      }
    }, helloTimeoutMs);
    if (typeof helloTimer.unref === "function") helloTimer.unref();

    ws.on("message", (data, isBinary) => {
      if (!isBinary) {
        if (authed) return;
        let m;
        try { m = JSON.parse(String(data)); } catch { ws.close(1008, "bad-hello"); return; }
        if (m?.t !== "hello" || m?.kind !== "raw-audio") { ws.close(1008, "bad-hello"); return; }
        const codec = m.codec ? String(m.codec) : "opus";
        if (!SUPPORTED_CODECS.has(codec)) {
          ws.send(JSON.stringify({ t: "error", message: `unsupported-codec:${codec}` }));
          ws.close(1008, "unsupported-codec");
          return;
        }
        const sampleRate = m.sampleRate !== undefined ? Number(m.sampleRate) : SAMPLE_RATE;
        const channels = m.channels !== undefined ? Number(m.channels) : 1;
        if (sampleRate !== SAMPLE_RATE) {
          ws.send(JSON.stringify({ t: "error", message: `unsupported-sample-rate:${sampleRate}` }));
          ws.close(1008, "unsupported-sample-rate");
          return;
        }
        if (channels !== 1) {
          ws.send(JSON.stringify({ t: "error", message: `unsupported-channels:${channels}` }));
          ws.close(1008, "unsupported-channels");
          return;
        }
        const rawLegMode = m.rawLegMode === "none" ? "none" : "aec";

        const v = validateRawAudioTicket(m.ticket, secret);
        if (!v.ok) {
          ws.send(JSON.stringify({ t: "error", message: v.reason }));
          ws.close(1008, v.reason);
          return;
        }
        let legs = sessions.get(v.reqId);
        if (!legs) { legs = new Map(); sessions.set(v.reqId, legs); }
        if (!legs.has(v.uid) && legs.size >= maxSpeakers) {
          ws.send(JSON.stringify({ t: "error", message: "max-speakers-reached" }));
          ws.close(1013, "full");
          return;
        }
        clearTimeout(helloTimer);
        const prev = legs.get(v.uid);
        const now = nowFn();
        authed = v;
        const speakerKey = nextSpeakerKey++;
        const leg = {
          ws,
          reqId: v.reqId,
          uid: v.uid,
          role: v.role,
          codec,
          rawLegMode,
          speakerKey,
          frames: 0,
          bytes: 0,
          malformedFrames: 0,
          lastAt: now,
          winStart: now,
          winBytes: 0,
          winFrames: 0,
          decoder: null,
          jitter: new SpeakerJitterBuffer({ maxDepthMs: maxQueueMs }),
        };
        speakerRoutes.set(speakerKey, { reqId: v.reqId, uid: v.uid, metaQueue: [] });
        legs.set(v.uid, leg);
        if (prev && prev.ws && prev.ws !== ws) {
          cleanupLeg(prev);
          try { prev.ws.close(1000, "replaced"); } catch { /* ignore */ }
        }
        ws.send(JSON.stringify({ t: "ready", backend: activeBackend, role: v.role }));
        return;
      }
      if (!authed) { ws.close(1008, "unauthenticated"); return; }
      const len = data?.length ?? data?.byteLength ?? 0;
      if (len > maxFrameBytes) {
        ws.close(1009, "frame-too-large");
        return;
      }
      const leg = sessions.get(authed.reqId)?.get(authed.uid);
      if (leg && leg.ws === ws) {
        const now = nowFn();
        if (now - leg.winStart >= 1000) {
          leg.winStart = now;
          leg.winBytes = 0;
          leg.winFrames = 0;
        }
        leg.winFrames++;
        leg.winBytes += len;
        if (leg.winFrames > maxFramesPerSec || leg.winBytes > maxBytesPerSec) {
          ws.close(1008, "rate-limited");
          return;
        }
        leg.frames++;
        leg.bytes += len;
        leg.lastAt = now;

        const parsed = parseAudioFrame(data);
        if (!parsed || parsed.payloadLen === 0) {
          leg.malformedFrames++;
          return;
        }
        if (!leg.decoder) {
          try {
            leg.decoder = decoderFactory({
              codec: leg.codec,
              ffmpeg: ffmpegBin,
              onPcm: (pcm, meta) => submitToEnhancer(leg, pcm, meta),
              onError: () => setFallback(`decoder-error:${leg.uid}`),
            });
          } catch {
            setFallback(`decoder-unavailable:${leg.uid}`);
            return;
          }
        }
        leg.decoder.write(parsed.payload, { seq: parsed.seq, sampleOffset: parsed.sampleOffset });
      }
    });

    ws.on("close", () => {
      if (closed) return;
      closed = true;
      clearTimeout(helloTimer);
      activeConnections = Math.max(0, activeConnections - 1);
      const nextIp = (connectionsByIp.get(ip) || 1) - 1;
      if (nextIp <= 0) connectionsByIp.delete(ip);
      else connectionsByIp.set(ip, nextIp);
      if (!authed) return;
      const legs = sessions.get(authed.reqId);
      const current = legs?.get(authed.uid);
      if (current && current.ws === ws) {
        cleanupLeg(current);
        legs.delete(authed.uid);
      }
      if (legs && legs.size === 0) sessions.delete(authed.reqId);
    });
  }

  function _startHostWebmTap(bc) {
    if (bc.webmTap || opts.disableHostWebmTap) return;
    const proc = spawn(ffmpegBin, [
      "-hide_banner", "-loglevel", "error",
      "-i", "pipe:0",
      "-vn",
      "-af", audioFilter(env),
      "-f", "s16le", "-ar", String(SAMPLE_RATE), "-ac", "1", "pipe:1",
    ], { stdio: ["pipe", "pipe", "ignore"] });
    let carry = Buffer.alloc(0);
    proc.stdout.on("data", (chunk) => {
      carry = carry.length ? Buffer.concat([carry, chunk]) : chunk;
      while (carry.length >= FRAME_BYTES) {
        const frame = carry.subarray(0, FRAME_BYTES);
        carry = carry.subarray(FRAME_BYTES);
        bc.avSync.pushHostWebmPcm(frame);
        bc.webmQueue.push(frame);
        if (bc.webmQueue.length > 50) bc.webmQueue.shift(); // cap 1 s of fallback buffer
      }
    });
    proc.stdin.on("error", () => { /* closed */ });
    proc.on("error", () => { if (bc.webmTap === proc) bc.webmTap = null; });
    proc.on("exit", () => { if (bc.webmTap === proc) bc.webmTap = null; });
    bc.webmTap = proc;
  }

  function ingestHostWebm(reqId, webmChunk) {
    if (!enabled) return;
    const bc = broadcasts.get(reqId);
    if (!bc) return;
    if (!bc.webmTap) _startHostWebmTap(bc);
    if (bc.webmTap && bc.webmTap.stdin && !bc.webmTap.stdin.destroyed && bc.webmTap.stdin.writable) {
      try { bc.webmTap.stdin.write(webmChunk); } catch { /* ignore */ }
    }
  }

  function pushHostWebmPcm(reqId, pcm) {
    const bc = broadcasts.get(reqId);
    if (!bc) return;
    bc.avSync.pushHostWebmPcm(pcm);
    bc.webmQueue.push(pcm);
    if (bc.webmQueue.length > 50) bc.webmQueue.shift();
  }

  function stepBroadcast(reqId, now = nowFn()) {
    const bc = broadcasts.get(reqId);
    if (!bc) return null;
    const legs = sessions.get(reqId);
    const speakerFrames = [];
    if (legs) {
      for (const leg of legs.values()) {
        const popped = leg.jitter.pop();
        if (popped.primed) {
          speakerFrames.push({ uid: leg.uid, pcm: popped.pcm });
          if (leg.role === "host") {
            bc.avSync.pushRawPcm(popped.pcm);
          }
        }
      }
    }

    if (now - bc.lastSyncCheckAt >= (bc.avSync.initialized ? avSyncCheckIntervalMs : 2000)) {
      bc.lastSyncCheckAt = now;
      const est = bc.avSync.estimate();
      avSyncOffsetMs = est.offsetMs;
      avSyncConfidence = est.confidence;
      if (est.locked) {
        bc.delayLine.setDelayMs(Math.max(0, est.offsetMs));
      }
    }

    queueMs = computeMaxQueueMs();
    evaluateHealth(now, { reqId });

    const { pcm: rawMixed } = bc.mixer.mixFrame(speakerFrames);
    const alignedMix = bc.delayLine.pushAndPop(rawMixed);
    const hostFallback = bc.webmQueue.shift() || Buffer.alloc(FRAME_BYTES);

    const wantFallback = fallbackActive || speakerFrames.length === 0;
    let outFrame = wantFallback ? hostFallback : alignedMix;
    if (wantFallback !== bc.usingFallback && bc.lastOut) {
      outFrame = crossfadePcm(bc.lastOut, outFrame);
    }
    bc.usingFallback = wantFallback;
    bc.lastOut = outFrame;

    if (bc.pipe4 && !bc.pipe4.destroyed && bc.pipe4.writable) {
      try { bc.pipe4.write(outFrame); } catch { /* ffmpeg closed */ }
    }
    return { pcm: outFrame, usingFallback: wantFallback };
  }

  function attachBroadcast(reqId, pipe4Stream, { startTimer = true } = {}) {
    detachBroadcast(reqId);
    const bc = {
      reqId,
      pipe4: pipe4Stream || null,
      mixer: new AudioBusMixer(),
      avSync: new AvSyncEstimator(),
      delayLine: new FrameDelayLine(2000),
      webmTap: null,
      webmQueue: [],
      lastOut: null,
      usingFallback: true,
      lastSyncCheckAt: 0,
      timer: null,
    };
    broadcasts.set(reqId, bc);
    if (startTimer) {
      bc.timer = setInterval(() => stepBroadcast(reqId), FRAME_MS);
      if (typeof bc.timer.unref === "function") bc.timer.unref();
    }
    return bc;
  }

  function detachBroadcast(reqId) {
    const bc = broadcasts.get(reqId);
    if (!bc) return;
    if (bc.timer) clearInterval(bc.timer);
    if (bc.webmTap) {
      try { bc.webmTap.stdin.end(); } catch { /* ignore */ }
      try { bc.webmTap.kill("SIGTERM"); } catch { /* ignore */ }
      bc.webmTap = null;
    }
    broadcasts.delete(reqId);
  }

  function updateEnhancerTelemetry({ rtf = 0, qMs = 0, now = nowFn() }) {
    enhancerRtf = rtf;
    queueMs = qMs;
    if (!enabled) {
      setFallback("feature-flag-off");
    } else if (rtf > rtfLimit) {
      setFallback(`rtf-overrun:${rtf.toFixed(2)}`);
    } else if (qMs > maxQueueMs) {
      setFallback(`queue-overrun:${Math.round(qMs)}ms`);
    } else if (!fallbackActive) {
      fallbackReason = null;
    } else {
      evaluateHealth(now);
    }
  }

  function getHealthz() {
    const now = nowFn();
    let rawLegs = 0;
    const legs = [];
    for (const [reqId, map] of sessions.entries()) {
      for (const leg of map.values()) {
        rawLegs++;
        legs.push({
          reqId,
          uid: leg.uid,
          role: leg.role,
          codec: leg.codec,
          rawLegMode: leg.rawLegMode,
          frames: leg.frames,
          staleMs: Math.max(0, now - leg.lastAt),
          queueMs: leg.jitter.getQueueMs(),
          underruns: leg.jitter.underruns,
        });
      }
    }
    return {
      enabled,
      backend,
      activeBackend,
      rawLegs,
      legs,
      enhancerRtf,
      queueMs,
      fallbackActive,
      fallbackReason,
      avSyncOffsetMs,
      avSyncConfidence,
    };
  }

  function close() {
    for (const reqId of [...broadcasts.keys()]) detachBroadcast(reqId);
    for (const legs of sessions.values()) {
      for (const leg of legs.values()) cleanupLeg(leg);
    }
    sessions.clear();
    if (worker) {
      try { worker.stdin?.end(); } catch { /* ignore */ }
      try { worker.kill("SIGTERM"); } catch { /* ignore */ }
      worker = null;
    }
  }

  return {
    isEnabled: () => enabled,
    handleConnection,
    attachBroadcast,
    detachBroadcast,
    ingestHostWebm,
    pushHostWebmPcm,
    stepBroadcast,
    updateEnhancerTelemetry,
    getHealthz,
    close,
  };
}
