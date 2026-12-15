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
 *   - Enforces per-broadcast expectedSpeakers gating so a host-only leg can never silence a guest on air.
 *   - Exposes `/healthz` audio status without leaking secrets, tickets, reqId, or uid.
 */

import { spawn } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { openTicket } from "./ticket.mjs";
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
 * Maintains monotonic seq/sampleOffset cursors so multi-frame webm-opus chunks advance cleanly.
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
  let seqCursor = -1;
  let sampleCursor = -FRAME_SAMPLES;
  let closed = false;

  proc.stdout.on("data", (chunk) => {
    pcmCarry = pcmCarry.length ? Buffer.concat([pcmCarry, chunk]) : chunk;
    while (pcmCarry.length >= FRAME_BYTES) {
      const frame = pcmCarry.subarray(0, FRAME_BYTES);
      pcmCarry = pcmCarry.subarray(FRAME_BYTES);
      const queued = metaQueue.shift();
      if (queued && Number.isFinite(queued.sampleOffset) && queued.sampleOffset >= 0 && queued.sampleOffset > sampleCursor) {
        sampleCursor = queued.sampleOffset;
        seqCursor = Number.isFinite(queued.seq) ? queued.seq : Math.round(sampleCursor / FRAME_SAMPLES);
      } else {
        seqCursor += 1;
        sampleCursor += FRAME_SAMPLES;
      }
      onPcm(frame, { seq: seqCursor, sampleOffset: sampleCursor });
    }
  });
  proc.stdin.on("error", () => { /* decoder exited */ });
  proc.on("error", (err) => { if (!closed) onError?.(err); });
  proc.on("exit", (code, signal) => {
    if (!closed && (code !== 0 || signal)) onError?.(new Error(`decoder-exit-${signal || code}`));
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

function normalizeExpectedSpeakers(expected) {
  if (expected === null || expected === undefined || expected === "") {
    return { expectedSpeakers: null, expectedSpeakerUids: null };
  }
  if (Array.isArray(expected) || expected instanceof Set) {
    const arr = [...expected];
    if (arr.length === 0) {
      return { expectedSpeakers: null, expectedSpeakerUids: null };
    }
    const nums = arr.map(Number);
    if (nums.some((n) => !Number.isInteger(n) || n <= 0)) {
      return { expectedSpeakers: null, expectedSpeakerUids: null };
    }
    const uids = new Set(nums);
    return { expectedSpeakers: uids.size, expectedSpeakerUids: uids };
  }
  const n = Math.floor(Number(expected));
  if (Number.isFinite(n) && n >= 1) {
    return { expectedSpeakers: n, expectedSpeakerUids: null };
  }
  return { expectedSpeakers: null, expectedSpeakerUids: null };
}

export function createAudioIngestManager(opts = {}) {
  const env = opts.env || process.env;
  const secret = String(opts.secret || "").trim();
  const enabled = String(env.CAST_AUDIO_ENHANCER_ENABLED || "0") === "1";
  const backend = String(env.CAST_AUDIO_ENHANCER_BACKEND || "stub");
  const maxSpeakers = Math.max(1, Number(env.CAST_AUDIO_MAX_SPEAKERS || 3));
  const maxStreams = Math.max(1, Number(opts.maxStreams ?? env.MAX_STREAMS ?? 1));
  const rtfLimit = Number(env.CAST_AUDIO_RTF_LIMIT || 0.85);
  const rtfGate = Number(opts.rtfGate ?? env.CAST_AUDIO_RTF_GATE ?? 0.65);
  const rtfRecoverThreshold = Number(
    opts.rtfRecoverThreshold ?? env.CAST_AUDIO_RTF_RECOVER ?? (rtfGate * 0.75)
  );
  const maxQueueMs = Number(opts.maxQueueMs ?? env.CAST_AUDIO_MAX_QUEUE_MS ?? 200);
  const legStaleMs = Number(opts.legStaleMs ?? env.CAST_AUDIO_LEG_STALE_MS ?? 1500);
  const recoveryHoldMs = Number(opts.recoveryHoldMs ?? env.CAST_AUDIO_RECOVERY_HOLD_MS ?? 5000);
  const loadGuardCooldownMs = Number(
    opts.loadGuardCooldownMs ?? env.CAST_AUDIO_LOAD_GUARD_COOLDOWN_MS ?? 2000
  );
  const loadGuardRecoveryHoldMs = Number(
    opts.loadGuardRecoveryHoldMs ?? env.CAST_AUDIO_LOAD_GUARD_RECOVERY_HOLD_MS ?? recoveryHoldMs
  );
  const loadGuardMaxRecoveryHoldMs = Number(
    opts.loadGuardMaxRecoveryHoldMs ?? env.CAST_AUDIO_LOAD_GUARD_MAX_RECOVERY_HOLD_MS ?? Math.max(60000, loadGuardRecoveryHoldMs)
  );
  const loadGuardStableResetMs = Number(
    opts.loadGuardStableResetMs ?? env.CAST_AUDIO_LOAD_GUARD_STABLE_RESET_MS ?? 30000
  );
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
  // reqId -> per-broadcast state (isolated fallback, A/V sync, mixer, delay line, expectedSpeakers)
  const broadcasts = new Map();
  const connectionsByIp = new Map();

  // Process-wide shared worker & telemetry state
  let activeConnections = 0;
  let activeBackend = backend;
  let enhancerRtf = 0;
  let globalQueueMs = 0;
  let lastDegradeAt = 0;
  let lastPromoteAt = 0;
  let lastPerLegRtf = 0;
  let loadGuardEffectiveHoldMs = loadGuardRecoveryHoldMs;
  let loadGuardHealthySince = 0;
  let lastTelemetryAt = 0;
  let enhancerCrashed = false;
  let enhancerCrashReason = null;
  let closing = false;
  let worker = null;
  let workerOutCarry = Buffer.alloc(0);
  let workerErrCarry = "";
  let workerRestarts = 0;
  let lastWorkerRestartAt = 0;
  // (speakerKey -> { reqId, uid, metaQueue })
  const speakerRoutes = new Map();
  let nextSpeakerKey = 1;

  function evaluateAdaptiveLoadGuard(now = nowFn(), effectiveRtf = enhancerRtf) {
    if (!enabled) return;
    const enhancedLegs = [];
    const passThroughLegs = [];
    for (const legs of sessions.values()) {
      for (const leg of legs.values()) {
        if (leg.enhanceMode === "pass-through") passThroughLegs.push(leg);
        else enhancedLegs.push(leg);
      }
    }

    if (enhancedLegs.length > 0) {
      lastPerLegRtf = effectiveRtf / enhancedLegs.length;
    }

    if (
      effectiveRtf <= rtfGate &&
      lastPromoteAt > 0 &&
      enhancedLegs.length > 0 &&
      now - lastPromoteAt >= loadGuardStableResetMs
    ) {
      loadGuardEffectiveHoldMs = loadGuardRecoveryHoldMs;
      lastPromoteAt = 0;
    }

    if (effectiveRtf > rtfGate) {
      loadGuardHealthySince = 0;
      if (enhancedLegs.length > 0 && (lastDegradeAt === 0 || now - lastDegradeAt >= loadGuardCooldownMs)) {
        // Lowest priority first: guest legs before host; most recently joined guest first.
        enhancedLegs.sort((a, b) => {
          const pa = a.role === "host" ? 0 : 1;
          const pb = b.role === "host" ? 0 : 1;
          if (pb !== pa) return pb - pa;
          return b.speakerKey - a.speakerKey;
        });
        enhancedLegs[0].enhanceMode = "pass-through";
        lastDegradeAt = now;
        if (lastPromoteAt > 0 && now - lastPromoteAt <= 2 * loadGuardCooldownMs) {
          loadGuardEffectiveHoldMs = Math.min(loadGuardMaxRecoveryHoldMs, loadGuardEffectiveHoldMs * 2);
        }
        lastPromoteAt = 0;
        if (enhancedLegs.length === 1) {
          // Last enhanced leg just degraded: seed recovery hold now so all-pass-through probes after 1 hold.
          loadGuardHealthySince = now;
        }
      }
      return;
    }

    const hasHeadroom = enhancedLegs.length === 0
      ? effectiveRtf <= rtfRecoverThreshold
      : (effectiveRtf <= rtfRecoverThreshold && effectiveRtf + lastPerLegRtf <= rtfRecoverThreshold);

    if (passThroughLegs.length > 0 && hasHeadroom) {
      if (!loadGuardHealthySince) {
        loadGuardHealthySince = now;
      } else if (now - loadGuardHealthySince >= loadGuardEffectiveHoldMs) {
        // Highest priority first: host before guest legs; earliest joined guest first.
        passThroughLegs.sort((a, b) => {
          const pa = a.role === "host" ? 0 : 1;
          const pb = b.role === "host" ? 0 : 1;
          if (pa !== pb) return pa - pb;
          return a.speakerKey - b.speakerKey;
        });
        passThroughLegs[0].enhanceMode = "enhanced";
        loadGuardHealthySince = 0;
        lastPromoteAt = now;
      }
    } else {
      // Hysteresis deadband or insufficient per-leg headroom: hold steady without flapping.
      loadGuardHealthySince = 0;
    }
  }

  function setBroadcastFallback(bc, reason) {
    bc.fallbackActive = true;
    bc.fallbackReason = reason;
    bc.healthySince = 0;
  }

  function computeBroadcastQueueMs(reqId) {
    let maxQ = 0;
    const legs = sessions.get(reqId);
    if (legs) {
      for (const leg of legs.values()) {
        const q = leg.jitter.getQueueMs();
        if (q > maxQ) maxQ = q;
      }
    }
    return maxQ;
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

  function evaluateBroadcastHealth(bc, now = nowFn()) {
    if (!enabled) {
      setBroadcastFallback(bc, "feature-flag-off");
      return;
    }
    if (enhancerCrashed) {
      setBroadcastFallback(bc, enhancerCrashReason || "enhancer-crash");
      return;
    }
    if (enhancerRtf > rtfLimit) {
      setBroadcastFallback(bc, `rtf-overrun:${enhancerRtf.toFixed(2)}`);
      return;
    }
    const bcQueueMs = computeBroadcastQueueMs(bc.reqId);
    bc.queueMs = bcQueueMs;
    if (bcQueueMs > maxQueueMs) {
      setBroadcastFallback(bc, `queue-overrun:${Math.round(bcQueueMs)}ms`);
      return;
    }

    const legs = sessions.get(bc.reqId);
    if (!legs || legs.size === 0) {
      setBroadcastFallback(bc, "no-raw-legs");
      return;
    }

    let freshLegs = 0;
    for (const leg of legs.values()) {
      if (leg.decoderError) {
        setBroadcastFallback(bc, leg.decoderError);
        return;
      }
      if (now - leg.lastAt > legStaleMs) {
        setBroadcastFallback(bc, `stale-leg:${leg.role}`);
        return;
      }
      freshLegs++;
    }

    // Never switch off fallback unless all expected speakers have fresh raw legs.
    if (bc.expectedSpeakers === null || !(bc.expectedSpeakers >= 1)) {
      setBroadcastFallback(bc, "missing-speaker-leg");
      return;
    }
    if (bc.expectedSpeakerUids) {
      for (const uid of bc.expectedSpeakerUids) {
        const leg = legs.get(uid);
        if (!leg || now - leg.lastAt > legStaleMs) {
          setBroadcastFallback(bc, "missing-speaker-leg");
          return;
        }
      }
    }
    if (freshLegs < bc.expectedSpeakers) {
      setBroadcastFallback(bc, "missing-speaker-leg");
      return;
    }

    if (requireAvSync && bc.avSyncConfidence < 0.35) {
      setBroadcastFallback(bc, "av-sync-low-confidence");
      return;
    }

    // Recovery hysteresis: require safety margin + sustained hold before leaving fallback.
    if (bc.fallbackActive) {
      const rtfRecovered = enhancerRtf <= rtfLimit * 0.85;
      const queueRecovered = bcQueueMs <= maxQueueMs * 0.5;
      const syncRecovered = !requireAvSync || bc.avSyncConfidence >= 0.45;
      if (rtfRecovered && queueRecovered && syncRecovered) {
        if (!bc.healthySince) bc.healthySince = now;
        if (now - bc.healthySince >= recoveryHoldMs) {
          bc.fallbackActive = false;
          bc.fallbackReason = null;
          bc.healthySince = 0;
        }
      } else {
        bc.healthySince = 0;
      }
    }
  }

  function clearAllRouteMetaQueues() {
    for (const route of speakerRoutes.values()) {
      route.metaQueue.length = 0;
    }
  }

  function tripGlobalEnhancerCrash(reason) {
    enhancerCrashed = true;
    enhancerCrashReason = reason;
    for (const bc of broadcasts.values()) {
      setBroadcastFallback(bc, reason);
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

    const workerMaxSpeakers = Math.max(maxSpeakers, maxSpeakers * maxStreams);
    const workerEnv = {
      ...env,
      CAST_AUDIO_ENHANCER_BACKEND: backend,
      CAST_AUDIO_MAX_SPEAKERS: String(workerMaxSpeakers),
    };
    const proc = opts.enhancerProcessFactory
      ? opts.enhancerProcessFactory({ pythonBin, workerScript: WORKER_SCRIPT, env: workerEnv, backend })
      : spawn(pythonBin, [WORKER_SCRIPT], {
        env: workerEnv,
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
            enhancerCrashReason = null;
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
        clearAllRouteMetaQueues();
        if (!closing) tripGlobalEnhancerCrash("enhancer-crash");
      }
    });
    proc.on("exit", (code, signal) => {
      if (worker === proc) {
        worker = null;
        clearAllRouteMetaQueues();
        if (!closing && (code !== 0 || signal)) {
          tripGlobalEnhancerCrash(`enhancer-crash:${signal || code}`);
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
    globalQueueMs = computeMaxQueueMs();
  }

  function submitToEnhancer(leg, pcm, meta) {
    if (leg.enhanceMode === "pass-through") {
      leg.jitter.push({ seq: meta.seq, sampleOffset: meta.sampleOffset, pcm, now: nowFn() });
      globalQueueMs = computeMaxQueueMs();
      return;
    }
    if (opts.directEnhance) {
      const enhanced = opts.directEnhance(leg.speakerKey, pcm);
      leg.jitter.push({ seq: meta.seq, sampleOffset: meta.sampleOffset, pcm: enhanced, now: nowFn() });
      globalQueueMs = computeMaxQueueMs();
      return;
    }
    const proc = ensureEnhancerWorker();
    if (!proc || !proc.stdin || proc.stdin.destroyed || !proc.stdin.writable) {
      tripGlobalEnhancerCrash(enhancerCrashReason || "enhancer-crash");
      return;
    }
    // Backpressure protection: drop frame and trip broadcast fallback instead of unbounded buffering.
    if (proc.stdin.writableNeedDrain) {
      const bc = broadcasts.get(leg.reqId);
      if (bc) setBroadcastFallback(bc, "enhancer-backpressure");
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
      const ok = proc.stdin.write(Buffer.concat([hdr, pcm]));
      if (!ok) {
        const bc = broadcasts.get(leg.reqId);
        if (bc) setBroadcastFallback(bc, "enhancer-backpressure");
      }
    } catch {
      tripGlobalEnhancerCrash("enhancer-crash");
    }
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
        const rawCodec = m.codec ? String(m.codec) : "opus";
        const safeCodec = rawCodec.slice(0, 32);
        if (!SUPPORTED_CODECS.has(rawCodec)) {
          ws.send(JSON.stringify({ t: "error", message: `unsupported-codec:${safeCodec}` }));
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
          codec: rawCodec,
          rawLegMode,
          enhanceMode: enabled ? "enhanced" : "pass-through",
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
              onError: () => {
                leg.decoderError = `decoder-error:${leg.role}`;
                const bc = broadcasts.get(leg.reqId);
                if (bc) {
                  setBroadcastFallback(bc, leg.decoderError);
                }
              },
            });
          } catch {
            leg.decoderError = `decoder-unavailable:${leg.role}`;
            const bc = broadcasts.get(leg.reqId);
            if (bc) {
              setBroadcastFallback(bc, leg.decoderError);
            }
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
    if (bc.webmTap || bc.webmTapFailed || opts.disableHostWebmTap) return;
    const proc = spawn(ffmpegBin, [
      "-hide_banner", "-loglevel", "error",
      "-i", "pipe:0",
      "-vn",
      "-f", "s16le", "-ar", String(SAMPLE_RATE), "-ac", "1", "pipe:1",
    ], { stdio: ["pipe", "pipe", "ignore"] });
    let carry = Buffer.alloc(0);
    proc.stdout.on("data", (chunk) => {
      carry = carry.length ? Buffer.concat([carry, chunk]) : chunk;
      const frames = [];
      while (carry.length >= FRAME_BYTES) {
        frames.push(carry.subarray(0, FRAME_BYTES));
        carry = carry.subarray(FRAME_BYTES);
      }
      if (frames.length > 0) {
        const now = nowFn();
        for (let i = 0; i < frames.length; i++) {
          const frame = frames[i];
          const ts = now - (frames.length - 1 - i) * FRAME_MS;
          bc.avSync.pushHostWebmPcm(frame, ts);
          bc.webmQueue.push(frame);
          if (bc.webmQueue.length > 50) bc.webmQueue.shift(); // cap 1 s of fallback buffer
        }
      }
    });
    proc.stdin.on("error", () => { /* closed */ });
    proc.on("error", () => {
      if (bc.webmTap === proc) {
        bc.webmTap = null;
        bc.webmTapFailed = true;
        console.warn("[audio-ingest] host webmTap error; fallback audio disabled for broadcast");
      }
    });
    proc.on("exit", () => {
      if (bc.webmTap === proc) {
        bc.webmTap = null;
        bc.webmTapFailed = true;
        console.warn("[audio-ingest] host webmTap exited; fallback audio disabled for broadcast");
      }
    });
    bc.webmTap = proc;
  }

  function ingestHostWebm(reqId, webmChunk) {
    if (!enabled) return;
    const bc = broadcasts.get(reqId);
    if (!bc || bc.webmTapFailed) return;
    if (!bc.webmTap) _startHostWebmTap(bc);
    if (bc.webmTap && bc.webmTap.stdin && !bc.webmTap.stdin.destroyed && bc.webmTap.stdin.writable) {
      if (bc.webmTap.stdin.writableNeedDrain) {
        if (!bc.webmTapBackpressureWarned) {
          bc.webmTapBackpressureWarned = true;
          console.warn("[audio-ingest] host webmTap backpressure; dropping WebM chunk");
        }
        return;
      }
      try { bc.webmTap.stdin.write(webmChunk); } catch { /* ignore */ }
    }
  }

  function pushHostWebmPcm(reqId, pcm, nowMs = null) {
    const bc = broadcasts.get(reqId);
    if (!bc) return;
    bc.avSync.pushHostWebmPcm(pcm, nowMs);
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
            bc.avSync.pushRawPcm(popped.pcm, now);
          }
        }
      }
    }

    if (now - bc.lastSyncCheckAt >= (bc.avSync.initialized ? avSyncCheckIntervalMs : 2000)) {
      bc.lastSyncCheckAt = now;
      const est = bc.avSync.estimate();
      bc.avSyncOffsetMs = est.offsetMs;
      bc.avSyncConfidence = est.confidence;
      if (est.locked) {
        bc.delayLine.setDelayMs(Math.max(0, est.offsetMs));
      }
    }

    globalQueueMs = computeMaxQueueMs();
    if (enabled && lastTelemetryAt > 0) {
      let anyEnhanced = false;
      let anyPassThrough = false;
      for (const map of sessions.values()) {
        for (const leg of map.values()) {
          if (leg.enhanceMode === "pass-through") anyPassThrough = true;
          else anyEnhanced = true;
        }
      }
      if (!anyEnhanced && anyPassThrough) {
        enhancerRtf = 0;
        evaluateAdaptiveLoadGuard(now, 0);
      }
    }
    evaluateBroadcastHealth(bc, now);

    const { pcm: rawMixed } = bc.mixer.mixFrame(speakerFrames);
    const alignedMix = bc.delayLine.pushAndPop(rawMixed);
    const hostFallback = bc.webmQueue.shift() || Buffer.alloc(FRAME_BYTES);

    const wantFallback = bc.fallbackActive || speakerFrames.length === 0;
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

  function setExpectedSpeakers(reqId, expected) {
    const bc = broadcasts.get(reqId);
    if (!bc) return false;
    const norm = normalizeExpectedSpeakers(expected);
    bc.expectedSpeakers = norm.expectedSpeakers;
    bc.expectedSpeakerUids = norm.expectedSpeakerUids;
    evaluateBroadcastHealth(bc, nowFn());
    return true;
  }

  function attachBroadcast(reqId, pipe4Stream, { startTimer = true, expectedSpeakers = null } = {}) {
    detachBroadcast(reqId);
    const norm = normalizeExpectedSpeakers(expectedSpeakers);
    const bc = {
      reqId,
      pipe4: pipe4Stream || null,
      mixer: new AudioBusMixer(),
      avSync: new AvSyncEstimator(),
      delayLine: new FrameDelayLine(2000),
      webmTap: null,
      webmTapFailed: false,
      webmTapBackpressureWarned: false,
      webmQueue: [],
      lastOut: null,
      usingFallback: true,
      lastSyncCheckAt: 0,
      fallbackActive: !enabled,
      fallbackReason: enabled ? null : "feature-flag-off",
      healthySince: 0,
      avSyncOffsetMs: 0,
      avSyncConfidence: 0,
      queueMs: 0,
      expectedSpeakers: norm.expectedSpeakers,
      expectedSpeakerUids: norm.expectedSpeakerUids,
      nextTickAt: 0,
      timer: null,
    };
    broadcasts.set(reqId, bc);
    if (startTimer) {
      bc.nextTickAt = nowFn() + FRAME_MS;
      const tick = () => {
        if (broadcasts.get(reqId) !== bc) return;
        stepBroadcast(reqId);
        if (broadcasts.get(reqId) !== bc) return;
        const now = nowFn();
        bc.nextTickAt += FRAME_MS;
        if (bc.nextTickAt < now - 200) bc.nextTickAt = now + FRAME_MS;
        bc.timer = setTimeout(tick, Math.max(0, bc.nextTickAt - now));
        if (typeof bc.timer.unref === "function") bc.timer.unref();
      };
      bc.timer = setTimeout(tick, FRAME_MS);
      if (typeof bc.timer.unref === "function") bc.timer.unref();
    }
    return bc;
  }

  function detachBroadcast(reqId) {
    const bc = broadcasts.get(reqId);
    if (!bc) return;
    if (bc.timer) clearTimeout(bc.timer);
    if (bc.webmTap) {
      const tap = bc.webmTap;
      bc.webmTap = null;
      try { tap.stdin.end(); } catch { /* ignore */ }
      try { tap.kill("SIGTERM"); } catch { /* ignore */ }
    }
    if (bc.pipe4) {
      try { bc.pipe4.end(); } catch { /* ignore */ }
      bc.pipe4 = null;
    }
    broadcasts.delete(reqId);
  }

  function updateEnhancerTelemetry({ rtf = 0, qMs = 0, now = nowFn() }) {
    enhancerRtf = rtf;
    globalQueueMs = qMs;
    lastTelemetryAt = now;
    evaluateAdaptiveLoadGuard(now, enhancerRtf);
    for (const bc of broadcasts.values()) {
      evaluateBroadcastHealth(bc, now);
    }
  }

  function getHealthz() {
    const now = nowFn();
    let rawLegs = 0;
    const legs = [];
    for (const map of sessions.values()) {
      for (const leg of map.values()) {
        rawLegs++;
        legs.push({
          role: leg.role,
          codec: leg.codec,
          rawLegMode: leg.rawLegMode,
          mode: leg.enhanceMode,
          frames: leg.frames,
          staleMs: Math.max(0, now - leg.lastAt),
          queueMs: leg.jitter.getQueueMs(),
          underruns: leg.jitter.underruns,
        });
      }
    }

    const broadcastSummaries = [];
    let anyBcFallback = false;
    let firstBcFallbackReason = null;
    let repOffsetMs = 0;
    let repConfidence = 0;
    let hasRepSync = false;

    for (const bc of broadcasts.values()) {
      const bcLegs = sessions.get(bc.reqId)?.size || 0;
      broadcastSummaries.push({
        fallbackActive: bc.fallbackActive,
        fallbackReason: bc.fallbackReason,
        avSyncOffsetMs: bc.avSyncOffsetMs,
        avSyncConfidence: bc.avSyncConfidence,
        queueMs: bc.queueMs,
        expectedSpeakers: bc.expectedSpeakers,
        rawLegs: bcLegs,
        webmTapFailed: bc.webmTapFailed,
      });
      if (bc.fallbackActive && !anyBcFallback) {
        anyBcFallback = true;
        firstBcFallbackReason = bc.fallbackReason;
      }
      if (!hasRepSync) {
        repOffsetMs = bc.avSyncOffsetMs;
        repConfidence = bc.avSyncConfidence;
        hasRepSync = true;
      }
    }

    let aggFallbackActive = false;
    let aggFallbackReason = null;
    if (!enabled) {
      aggFallbackActive = true;
      aggFallbackReason = "feature-flag-off";
    } else if (enhancerCrashed) {
      aggFallbackActive = true;
      aggFallbackReason = enhancerCrashReason || "enhancer-crash";
    } else if (enhancerRtf > rtfLimit) {
      aggFallbackActive = true;
      aggFallbackReason = `rtf-overrun:${enhancerRtf.toFixed(2)}`;
    } else if (broadcasts.size > 0) {
      aggFallbackActive = anyBcFallback;
      aggFallbackReason = firstBcFallbackReason;
    } else if (globalQueueMs > maxQueueMs) {
      aggFallbackActive = true;
      aggFallbackReason = `queue-overrun:${Math.round(globalQueueMs)}ms`;
    }

    return {
      enabled,
      backend,
      activeBackend,
      rawLegs,
      legs,
      broadcasts: broadcastSummaries,
      enhancerRtf,
      queueMs: globalQueueMs,
      fallbackActive: aggFallbackActive,
      fallbackReason: aggFallbackReason,
      avSyncOffsetMs: repOffsetMs,
      avSyncConfidence: repConfidence,
    };
  }

  function close() {
    closing = true;
    for (const reqId of [...broadcasts.keys()]) detachBroadcast(reqId);
    for (const legs of sessions.values()) {
      for (const leg of legs.values()) cleanupLeg(leg);
    }
    sessions.clear();
    speakerRoutes.clear();
    if (worker) {
      const proc = worker;
      worker = null;
      try { proc.stdin?.end(); } catch { /* ignore */ }
      try { proc.kill("SIGTERM"); } catch { /* ignore */ }
    }
  }

  return {
    isEnabled: () => enabled,
    handleConnection,
    attachBroadcast,
    detachBroadcast,
    setExpectedSpeakers,
    ingestHostWebm,
    pushHostWebmPcm,
    stepBroadcast,
    updateEnhancerTelemetry,
    getHealthz,
    close,
  };
}
