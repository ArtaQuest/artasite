import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { EventEmitter } from "node:events";
import path from "node:path";
import { PassThrough } from "node:stream";
import { fileURLToPath } from "node:url";
import { createAudioIngestManager, createFfmpegOpusDecoder, validateRawAudioTicket } from "./audio-ingest.mjs";
import {
  AudioBusMixer,
  AvSyncEstimator,
  FRAME_BYTES,
  FRAME_SAMPLES,
  OggOpusMuxer,
  SpeakerJitterBuffer,
  parseAudioFrame,
} from "./audio-mixer.mjs";
import { audioFilter, audioFilterEnhanced, ffmpegArgs, findInputIndex, withNeonCOverlay } from "./encode.mjs";
import { attachIngestConnection, fetchIngestUrl, resolveExpectedSpeakers } from "./server.mjs";
import { sealTicket } from "./ticket.mjs";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const SECRET = "test-only-ephemeral-secret";

function makeWs() {
  const ws = new EventEmitter();
  ws.OPEN = 1;
  ws.readyState = 1;
  ws.sent = [];
  ws.closed = null;
  ws.send = (d) => ws.sent.push(JSON.parse(d));
  ws.close = (code = 1000, reason = "") => {
    ws.readyState = 3;
    ws.closed = { code, reason };
    ws.emit("close");
  };
  return ws;
}

function packFrame(seq, sampleOffset, payload) {
  const hdr = Buffer.alloc(12);
  hdr.writeUInt32LE(seq >>> 0, 0);
  hdr.writeUInt32LE(sampleOffset >>> 0, 4);
  hdr.writeUInt32LE(payload.length >>> 0, 8);
  return Buffer.concat([hdr, payload]);
}

function makeTonePcm(amp, freq = 440, samples = FRAME_SAMPLES) {
  const buf = Buffer.alloc(samples * 2);
  for (let i = 0; i < samples; i++) {
    const v = Math.round(Math.sin((2 * Math.PI * freq * i) / 48000) * amp);
    buf.writeInt16LE(Math.max(-32768, Math.min(32767, v)), i * 2);
  }
  return buf;
}

function makeConstPcm(sampleVal, samples = FRAME_SAMPLES) {
  const buf = Buffer.alloc(samples * 2);
  const clamped = Math.max(-32768, Math.min(32767, Math.round(sampleVal)));
  for (let i = 0; i < samples; i++) buf.writeInt16LE(clamped, i * 2);
  return buf;
}

function pcmRms(buf) {
  const n = buf.length >> 1;
  let sum = 0;
  for (let i = 0; i < n; i++) {
    const v = buf.readInt16LE(i * 2) / 32768;
    sum += v * v;
  }
  return Math.sqrt(sum / Math.max(1, n));
}

// 1. Ticket validation (including empty-secret fail-closed)
const good = sealTicket({ r: 10, uid: 2, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
assert.deepEqual(validateRawAudioTicket(good, SECRET), { ok: true, reqId: 10, uid: 2, role: "guest" });
assert.equal(validateRawAudioTicket(good, "").ok, false);

const wrongKind = sealTicket({ r: 10, uid: 2, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "video" }, SECRET);
assert.equal(validateRawAudioTicket(wrongKind, SECRET).ok, false);

// 2. Default-OFF flag rejects /audio cleanly and reports fallbackActive=true
const offMgr = createAudioIngestManager({ env: {}, secret: SECRET });
assert.equal(offMgr.getHealthz().enabled, false);
assert.equal(offMgr.getHealthz().fallbackActive, true);

// 2b. Empty secret fails closed even when flag is enabled
const noSecretMgr = createAudioIngestManager({ env: { CAST_AUDIO_ENHANCER_ENABLED: "1" }, secret: "" });
const wsNoSec = makeWs();
noSecretMgr.handleConnection(wsNoSec);
assert.equal(wsNoSec.closed?.reason, "missing-secret");

// 3. Enabled manager accepts valid hello, tracks rawLegs, handles reconnect without deleting new leg, and triggers fallback on RTF overrun
const onMgr = createAudioIngestManager({
  env: { CAST_AUDIO_ENHANCER_ENABLED: "1", CAST_AUDIO_RTF_LIMIT: "0.85" },
  secret: SECRET,
  maxFramesPerSec: 3,
});
const ws1 = makeWs();
onMgr.handleConnection(ws1);
ws1.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: good }), false);
assert.equal(ws1.sent[0].t, "ready");
assert.equal(onMgr.getHealthz().rawLegs, 1);

// Reconnect for same (reqId, uid): ws1 is closed, and ws1's close must NOT evict ws2
const ws2 = makeWs();
onMgr.handleConnection(ws2);
ws2.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: good }), false);
assert.equal(ws2.sent[0].t, "ready");
assert.equal(ws1.closed?.reason, "replaced");
assert.equal(onMgr.getHealthz().rawLegs, 1);

// Per-leg rate limit closes abusive sender
for (let i = 0; i < 4; i++) ws2.emit("message", Buffer.alloc(64), true);
assert.equal(ws2.closed?.reason, "rate-limited");
assert.equal(onMgr.getHealthz().rawLegs, 0);

onMgr.updateEnhancerTelemetry({ rtf: 0.92, qMs: 40 });
assert.equal(onMgr.getHealthz().fallbackActive, true);
assert.match(onMgr.getHealthz().fallbackReason, /rtf-overrun/);

// 3b. Unauthenticated hello timeout
const timeoutMgr = createAudioIngestManager({
  env: { CAST_AUDIO_ENHANCER_ENABLED: "1" },
  secret: SECRET,
  helloTimeoutMs: 25,
});
const wsSlow = makeWs();
timeoutMgr.handleConnection(wsSlow);
await new Promise((r) => setTimeout(r, 60));
assert.equal(wsSlow.closed?.reason, "hello-timeout");

// 3c. Codec negotiation rejects unsupported codec cleanly at hello and caps echoed codec length (SHOULD 5)
const codecMgr = createAudioIngestManager({ env: { CAST_AUDIO_ENHANCER_ENABLED: "1" }, secret: SECRET });
const wsBadCodec = makeWs();
codecMgr.handleConnection(wsBadCodec);
const longCodec = "aac-" + "x".repeat(200);
wsBadCodec.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: good, codec: longCodec, sampleRate: 48000, channels: 1 }), false);
assert.equal(wsBadCodec.sent[0].t, "error");
assert.match(wsBadCodec.sent[0].message, /^unsupported-codec:aac-x+/);
assert.ok(wsBadCodec.sent[0].message.length <= "unsupported-codec:".length + 32, "echoed codec must be capped at 32 chars");
assert.equal(wsBadCodec.closed?.code, 1008);

// 4. Binary frame parser & OggOpus muxer sanity
const validPacked = packFrame(7, 7 * FRAME_SAMPLES, Buffer.from([1, 2, 3, 4]));
const parsed = parseAudioFrame(validPacked);
assert.equal(parsed.seq, 7);
assert.equal(parsed.sampleOffset, 7 * FRAME_SAMPLES);
assert.equal(parsed.payloadLen, 4);
assert.equal(parseAudioFrame(Buffer.alloc(8)), null);
assert.equal(parseAudioFrame(Buffer.concat([validPacked, Buffer.from([9])])), null);

const muxer = new OggOpusMuxer();
const page1 = muxer.wrapPacket(Buffer.from([0xf8, 0xff, 0xfe]));
assert.equal(page1.subarray(0, 4).toString("ascii"), "OggS");
assert.ok(page1.includes(Buffer.from("OpusHead")));
assert.ok(page1.includes(Buffer.from("OpusTags")));

// 5. Jitter buffer: out-of-order reorder, duplicate suppression, PLC gap concealment
{
  const jb = new SpeakerJitterBuffer({ targetDepthMs: 40, maxDepthMs: 120 });
  const f0 = makeTonePcm(4000, 440);
  const f1 = makeTonePcm(8000, 440);
  const f3 = makeTonePcm(12000, 440);
  // Arrive out of order: slot 1 then slot 0 then duplicate slot 0 then slot 3 (gap at slot 2)
  jb.push({ seq: 1, sampleOffset: 1 * FRAME_SAMPLES, pcm: f1 });
  assert.equal(jb.pop().primed, false);
  jb.push({ seq: 0, sampleOffset: 0, pcm: f0 });
  assert.equal(jb.push({ seq: 0, sampleOffset: 0, pcm: f0 }), false); // duplicate dropped
  jb.push({ seq: 3, sampleOffset: 3 * FRAME_SAMPLES, pcm: f3 });

  const p0 = jb.pop();
  assert.equal(p0.primed, true);
  assert.equal(p0.concealed, false);
  assert.deepEqual(p0.pcm, f0);

  const p1 = jb.pop();
  assert.deepEqual(p1.pcm, f1);

  const p2 = jb.pop(); // slot 2 missing -> PLC attenuated decay of f1
  assert.equal(p2.concealed, true);
  assert.ok(pcmRms(p2.pcm) > 0 && pcmRms(p2.pcm) < pcmRms(f1));

  const p3 = jb.pop();
  assert.equal(p3.concealed, false);
  assert.deepEqual(p3.pcm, f3);
}

// 5b. Jitter buffer re-primes cleanly after a >3-frame stall + client encoder restart (SHOULD 2)
{
  const jb = new SpeakerJitterBuffer({ targetDepthMs: 40, maxDepthMs: 120 });
  const tone = makeTonePcm(6000, 440);
  jb.push({ seq: 10, sampleOffset: 10 * FRAME_SAMPLES, pcm: tone });
  jb.push({ seq: 11, sampleOffset: 11 * FRAME_SAMPLES, pcm: tone });
  assert.equal(jb.pop().concealed, false);
  assert.equal(jb.pop().concealed, false);
  // 4 consecutive underruns -> stall resets priming so restarted sampleOffset=0 is accepted
  for (let i = 0; i < 4; i++) jb.pop();
  assert.equal(jb.primed, false);
  assert.equal(jb.push({ seq: 0, sampleOffset: 0, pcm: tone }), true);
  assert.equal(jb.push({ seq: 1, sampleOffset: FRAME_SAMPLES, pcm: tone }), true);
  assert.equal(jb.droppedLate, 0);
  const resumed = jb.pop();
  assert.equal(resumed.primed, true);
  assert.equal(resumed.concealed, false);
  assert.deepEqual(resumed.pcm, tone);
}

// 6. AudioBusMixer: -50 dBFS noise gate, -18 LUFS leveler (max +12 dB), >2-speaker -3 dB ducking
{
  const mixer = new AudioBusMixer();
  // Quiet floor (-65 dBFS -> amp ~18) should be gated out
  const quiet = makeTonePcm(18, 440);
  const gated = mixer.mixFrame([{ uid: 1, pcm: quiet }]);
  assert.equal(gated.activeSpeakers, 0);
  assert.ok(pcmRms(gated.pcm) < 1e-4);

  // Quiet speech (-34 dBFS -> amp ~650) gets boosted toward -18 LUFS (capped at +12 dB)
  const quietVoice = makeTonePcm(650, 440);
  let lastMixed = null;
  for (let i = 0; i < 40; i++) {
    lastMixed = mixer.mixFrame([{ uid: 2, pcm: quietVoice }]);
  }
  assert.ok(pcmRms(lastMixed.pcm) > pcmRms(quietVoice) * 2.0, "slow leveler boosts quiet speech");

  // >2 concurrent speakers triggers overlap ducking
  const m3 = new AudioBusMixer();
  const s1 = makeTonePcm(6000, 300);
  const s2 = makeTonePcm(6000, 500);
  const s3 = makeTonePcm(6000, 700);
  const res3 = m3.mixFrame([{ uid: 1, pcm: s1 }, { uid: 2, pcm: s2 }, { uid: 3, pcm: s3 }]);
  assert.equal(res3.activeSpeakers, 3);
  assert.equal(res3.ducked, true);
}

// 6b. AudioBusMixer soft-clipper is continuous and monotonic across the 0.92 knee (MUST 8)
{
  const runKnee = (targetLevel) => {
    const m = new AudioBusMixer({ targetLufs: 0, maxBoostDb: 0, maxCutDb: 0 });
    // Pre-open gate to 1.0 by seeding state directly for an exact amplitude probe.
    m.speakerState.set(1, { envDb: 0, gainLin: 1.0, gateLin: 1.0 });
    // Two identical half-amplitude speakers sum to targetLevel without leveler cut.
    const half = makeConstPcm(Math.round((targetLevel / 2) * 32768));
    m.speakerState.set(2, { envDb: 0, gainLin: 1.0, gateLin: 1.0 });
    const res = m.mixFrame([{ uid: 1, pcm: half }, { uid: 2, pcm: half }]);
    return res.pcm.readInt16LE(0) / 32767;
  };
  const yLow = runKnee(0.919);
  const yHigh = runKnee(0.921);
  const yHot = runKnee(1.5);
  assert.ok(yHigh >= yLow, `soft-clipper must be monotonic across 0.92: ${yLow} -> ${yHigh}`);
  assert.ok(Math.abs(yHigh - yLow) < 0.01, `soft-clipper must be continuous across 0.92: ${yLow} -> ${yHigh}`);
  assert.ok(yHot > yHigh && yHot <= 1.0, `soft-clipper must saturate smoothly below 1.0: ${yHot}`);
}

// 7. AvSyncEstimator: clap/tone burst skew test (<= +-45 ms error) and low-confidence rejection
{
  const est = new AvSyncEstimator();
  const silence = Buffer.alloc(FRAME_BYTES);
  const clap = makeTonePcm(16000, 1000);
  // Inject a 120 ms (6 frames) delay on host WebM relative to Channel 2 raw leg
  for (let f = 0; f < 100; f++) {
    const rawFrame = (f === 20 || f === 21 || f === 55 || f === 56) ? clap : silence;
    const webmFrame = (f === 26 || f === 27 || f === 61 || f === 62) ? clap : silence;
    est.pushRawPcm(rawFrame);
    est.pushHostWebmPcm(webmFrame);
  }
  const r = est.estimate();
  assert.equal(r.locked, true);
  assert.ok(r.confidence >= 0.35, `expected high confidence, got ${r.confidence}`);
  assert.ok(Math.abs(r.offsetMs - 120) <= 45, `expected offset near 120 ms, got ${r.offsetMs}`);

  // Constant silence has 0 confidence -> unlocked
  const estLow = new AvSyncEstimator();
  for (let f = 0; f < 60; f++) {
    estLow.pushRawPcm(silence);
    estLow.pushHostWebmPcm(silence);
  }
  assert.equal(estLow.estimate().locked, false);
}

// 7b. AvSyncEstimator: timestamp-aligned 500 ms MediaRecorder bursts vs 20 ms raw ticks (SHOULD 1)
{
  const est = new AvSyncEstimator();
  const silence = Buffer.alloc(FRAME_BYTES);
  const clap = makeTonePcm(16000, 1000);
  const baseMs = 100000;
  // Push raw frames at 20 ms ticks; push WebM frames in 500 ms (25-frame) bursts with 140 ms lag.
  const webmFrames = [];
  for (let f = 0; f < 100; f++) {
    const tMs = baseMs + f * 20;
    const rawFrame = (f === 15 || f === 16 || f === 38 || f === 39 || f === 70 || f === 71) ? clap : silence;
    const webmFrame = (f === 22 || f === 23 || f === 45 || f === 46 || f === 77 || f === 78) ? clap : silence;
    est.pushRawPcm(rawFrame, tMs);
    webmFrames.push({ frame: webmFrame, tMs });
    if (webmFrames.length === 25) {
      for (const item of webmFrames) est.pushHostWebmPcm(item.frame, item.tMs);
      webmFrames.length = 0;
    }
  }
  const r = est.estimate();
  assert.equal(r.locked, true);
  assert.ok(Math.abs(r.offsetMs - 140) <= 45, `expected burst-aligned offset near 140 ms, got ${r.offsetMs}`);
}

// 8. Multi-speaker mix + automatic fallback to host WebM audio + hysteresis recovery + /healthz privacy (SHOULD 5)
{
  let fakeNow = 10000;
  const hostTicket = sealTicket({ r: 77, uid: 1, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const guestTicket = sealTicket({ r: 77, uid: 2, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const pipe4 = new PassThrough();
  const written = [];
  pipe4.on("data", (chunk) => written.push(chunk));

  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1", CAST_AUDIO_RTF_LIMIT: "0.85" },
    secret: SECRET,
    now: () => fakeNow,
    legStaleMs: 1500,
    recoveryHoldMs: 2000,
    disableHostWebmTap: true,
    directEnhance: (_spk, pcm) => pcm,
    decoderFactory: ({ onPcm }) => ({
      write(payload, meta) { onPcm(payload, meta); return true; },
      close() {},
    }),
  });

  mgr.attachBroadcast(77, pipe4, { startTimer: false, expectedSpeakers: 2 });
  const wsHost = makeWs();
  const wsGuest = makeWs();
  mgr.handleConnection(wsHost);
  mgr.handleConnection(wsGuest);
  wsHost.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: hostTicket, codec: "opus" }), false);
  wsGuest.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: guestTicket, codec: "webm-opus" }), false);

  const hostPcm = makeTonePcm(5000, 300);
  const guestPcm = makeTonePcm(5000, 600);
  const fallbackPcm = makeTonePcm(9000, 1000);

  // Prime jitter buffers (3 frames = 60 ms)
  for (let i = 0; i < 4; i++) {
    wsHost.emit("message", packFrame(i, i * FRAME_SAMPLES, hostPcm), true);
    wsGuest.emit("message", packFrame(i, i * FRAME_SAMPLES, guestPcm), true);
    mgr.pushHostWebmPcm(77, fallbackPcm, fakeNow);
  }

  // Healthy step -> uses enhanced Channel 2 mix (not fallback)
  const stepOk = mgr.stepBroadcast(77, fakeNow);
  assert.equal(stepOk.usingFallback, false);
  assert.ok(pcmRms(stepOk.pcm) > 0);
  assert.ok(written.length >= 1);

  // RTF overrun -> immediate fallback to host WebM audio
  mgr.updateEnhancerTelemetry({ rtf: 0.95, qMs: 40, now: fakeNow });
  const stepFb = mgr.stepBroadcast(77, fakeNow);
  assert.equal(stepFb.usingFallback, true);
  assert.equal(mgr.getHealthz().fallbackActive, true);
  assert.match(mgr.getHealthz().fallbackReason, /rtf-overrun/);

  // Recovery hysteresis: good RTF at t+500 ms stays in fallback until recoveryHoldMs (2000 ms) elapses
  fakeNow += 500;
  mgr.updateEnhancerTelemetry({ rtf: 0.30, qMs: 20, now: fakeNow });
  assert.equal(mgr.getHealthz().fallbackActive, true, "hysteresis holds fallback before recoveryHoldMs");
  fakeNow += 2100;
  // Refresh legs so they aren't stale
  wsHost.emit("message", packFrame(4, 4 * FRAME_SAMPLES, hostPcm), true);
  wsGuest.emit("message", packFrame(4, 4 * FRAME_SAMPLES, guestPcm), true);
  mgr.updateEnhancerTelemetry({ rtf: 0.30, qMs: 20, now: fakeNow });
  assert.equal(mgr.getHealthz().fallbackActive, false, "recovers after sustained healthy hold");

  // Stale leg (> legStaleMs = 1500 ms) triggers automatic fallback within 2.5 s budget
  fakeNow += 1600;
  mgr.pushHostWebmPcm(77, fallbackPcm, fakeNow);
  const stepStale = mgr.stepBroadcast(77, fakeNow);
  assert.equal(stepStale.usingFallback, true);
  assert.match(mgr.getHealthz().fallbackReason, /stale-leg/);

  // /healthz exposes structured audio telemetry and NEVER leaks secret, ticket, reqId, or uid (SHOULD 5)
  const hz = mgr.getHealthz();
  const hzJson = JSON.stringify(hz);
  assert.equal(hz.enabled, true);
  assert.equal(hz.rawLegs, 2);
  assert.equal(hz.legs.length, 2);
  assert.ok(!("reqId" in hz.legs[0]), "/healthz leg must not expose reqId");
  assert.ok(!("uid" in hz.legs[0]), "/healthz leg must not expose uid");
  assert.ok(!hzJson.includes('"reqId"'), "/healthz must not expose reqId anywhere");
  assert.ok(!hzJson.includes('"uid"'), "/healthz must not expose uid anywhere");
  assert.ok(!hzJson.includes(SECRET), "/healthz never leaks secret");
  assert.ok(!hzJson.includes(hostTicket), "/healthz never leaks ticket");

  mgr.close();
}

// 8b. Real ffmpeg WebM-Opus multi-frame decode -> SpeakerJitterBuffer pops ALL frames cleanly (MUST 4)
if (spawnSync("ffmpeg", ["-version"]).status === 0) {
  const gen = spawnSync("ffmpeg", [
    "-hide_banner", "-loglevel", "error",
    "-f", "lavfi", "-i", "sine=frequency=440:sample_rate=48000",
    "-t", "0.3", "-c:a", "libopus", "-ac", "1", "-ar", "48000", "-f", "webm", "pipe:1",
  ], { maxBuffer: 4 * 1024 * 1024 });
  assert.equal(gen.status, 0);

  const jb = new SpeakerJitterBuffer({ targetDepthMs: 60, maxDepthMs: 600 });
  const metas = [];
  const dec = createFfmpegOpusDecoder({
    codec: "webm-opus",
    onPcm: (pcm, meta) => {
      metas.push(meta);
      jb.push({ seq: meta.seq, sampleOffset: meta.sampleOffset, pcm });
    },
  });
  dec.write(gen.stdout, { seq: 0, sampleOffset: 0 });
  await new Promise((r) => setTimeout(r, 350));
  dec.close();

  assert.ok(metas.length >= 10, `expected >=10 decoded 20 ms frames from 300 ms WebM-Opus, got ${metas.length}`);
  for (let i = 1; i < metas.length; i++) {
    assert.equal(metas[i].sampleOffset, metas[i - 1].sampleOffset + FRAME_SAMPLES, "sampleOffset must advance monotonically");
    assert.equal(metas[i].seq, metas[i - 1].seq + 1, "seq must advance monotonically");
  }
  assert.equal(jb.droppedLate, 0, "multi-frame webm-opus chunk must not drop frames as late/duplicate");
  let poppedCount = 0;
  while (true) {
    const p = jb.pop();
    if (!p.primed || p.concealed) break;
    assert.equal(p.pcm.length, FRAME_BYTES);
    poppedCount++;
  }
  assert.equal(poppedCount, metas.length, `all ${metas.length} decoded frames must pop cleanly from SpeakerJitterBuffer`);
}

// 8c. Host-only leg must NEVER silence a guest whose leg is missing or disconnected (MUST 6)
{
  let fakeNow = 20000;
  const hostTicket = sealTicket({ r: 91, uid: 10, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const guestTicket = sealTicket({ r: 91, uid: 11, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1" },
    secret: SECRET,
    now: () => fakeNow,
    recoveryHoldMs: 1000,
    disableHostWebmTap: true,
    directEnhance: (_spk, pcm) => pcm,
    decoderFactory: ({ onPcm }) => ({ write(p, m) { onPcm(p, m); return true; }, close() {} }),
  });

  // Unknown expectedSpeakers -> fail-safe fallback even with fresh host leg
  mgr.attachBroadcast(91, new PassThrough(), { startTimer: false });
  const wsHost = makeWs();
  mgr.handleConnection(wsHost);
  wsHost.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: hostTicket }), false);
  const hostPcm = makeTonePcm(5000, 300);
  const guestPcm = makeTonePcm(5000, 600);
  const webmPcm = makeTonePcm(8000, 900);
  for (let i = 0; i < 4; i++) {
    wsHost.emit("message", packFrame(i, i * FRAME_SAMPLES, hostPcm), true);
    mgr.pushHostWebmPcm(91, webmPcm, fakeNow);
  }
  let res = mgr.stepBroadcast(91, fakeNow);
  assert.equal(res.usingFallback, true, "unknown expectedSpeakers must stay on host WebM fallback");
  assert.equal(mgr.getHealthz().fallbackReason, "missing-speaker-leg");

  // Room reports 2 speakers; only host connected -> still fallback
  mgr.setExpectedSpeakers(91, [10, 11]);
  res = mgr.stepBroadcast(91, fakeNow);
  assert.equal(res.usingFallback, true, "host-only leg with 2 expected speakers must stay on fallback");
  assert.equal(mgr.getHealthz().fallbackReason, "missing-speaker-leg");

  // Guest connects and primes -> recovers after recoveryHoldMs
  const wsGuest = makeWs();
  mgr.handleConnection(wsGuest);
  wsGuest.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: guestTicket }), false);
  for (let i = 0; i < 4; i++) {
    wsGuest.emit("message", packFrame(i, i * FRAME_SAMPLES, guestPcm), true);
  }
  mgr.stepBroadcast(91, fakeNow); // starts healthySince
  fakeNow += 1100;
  wsHost.emit("message", packFrame(4, 4 * FRAME_SAMPLES, hostPcm), true);
  wsGuest.emit("message", packFrame(4, 4 * FRAME_SAMPLES, guestPcm), true);
  res = mgr.stepBroadcast(91, fakeNow);
  assert.equal(res.usingFallback, false, "both expected speakers fresh -> leaves fallback");

  // Guest disconnects cleanly -> immediately returns to fallback so guest in host WebM is not silenced
  wsGuest.close(1000, "bye");
  mgr.pushHostWebmPcm(91, webmPcm, fakeNow);
  res = mgr.stepBroadcast(91, fakeNow);
  assert.equal(res.usingFallback, true, "guest disconnect must immediately trip fallback");
  assert.equal(mgr.getHealthz().fallbackReason, "missing-speaker-leg");

  mgr.close();
}

// 8d. Multi-broadcast isolation: fault on broadcast A must not force broadcast B into fallback (MUST 7)
{
  let fakeNow = 30000;
  const tktA = sealTicket({ r: 101, uid: 1, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const tktB = sealTicket({ r: 202, uid: 2, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1", MAX_STREAMS: "2" },
    secret: SECRET,
    now: () => fakeNow,
    legStaleMs: 1000,
    disableHostWebmTap: true,
    directEnhance: (_spk, pcm) => pcm,
    decoderFactory: ({ onPcm }) => ({ write(p, m) { onPcm(p, m); return true; }, close() {} }),
  });

  mgr.attachBroadcast(101, new PassThrough(), { startTimer: false, expectedSpeakers: 1 });
  mgr.attachBroadcast(202, new PassThrough(), { startTimer: false, expectedSpeakers: 1 });
  const wsA = makeWs();
  const wsB = makeWs();
  mgr.handleConnection(wsA);
  mgr.handleConnection(wsB);
  wsA.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: tktA }), false);
  wsB.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: tktB }), false);

  const tone = makeTonePcm(5000, 440);
  for (let i = 0; i < 4; i++) {
    wsA.emit("message", packFrame(i, i * FRAME_SAMPLES, tone), true);
    wsB.emit("message", packFrame(i, i * FRAME_SAMPLES, tone), true);
  }
  assert.equal(mgr.stepBroadcast(101, fakeNow).usingFallback, false);
  assert.equal(mgr.stepBroadcast(202, fakeNow).usingFallback, false);

  // Advance clock past legStaleMs; refresh ONLY broadcast B.
  fakeNow += 1200;
  wsB.emit("message", packFrame(4, 4 * FRAME_SAMPLES, tone), true);
  const resA = mgr.stepBroadcast(101, fakeNow);
  const resB = mgr.stepBroadcast(202, fakeNow);
  assert.equal(resA.usingFallback, true, "stale broadcast A must enter fallback");
  assert.equal(resB.usingFallback, false, "healthy broadcast B must stay off fallback");
  assert.equal(mgr.getHealthz().broadcasts.length, 2);

  mgr.close();
}

// 8e. Enhancer worker killed by SIGKILL (OOM) sets fallbackActive=true (MUST 9) & sizes maxSpeakers (SHOULD 6)
{
  let spawnedEnv = null;
  let fakeProc = null;
  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1", CAST_AUDIO_MAX_SPEAKERS: "3", MAX_STREAMS: "2" },
    secret: SECRET,
    disableHostWebmTap: true,
    decoderFactory: ({ onPcm }) => ({ write(p, m) { onPcm(p, m); return true; }, close() {} }),
    enhancerProcessFactory: ({ env }) => {
      spawnedEnv = env;
      fakeProc = new EventEmitter();
      fakeProc.killed = false;
      fakeProc.exitCode = null;
      fakeProc.stdin = new PassThrough();
      fakeProc.stdout = new PassThrough();
      fakeProc.stderr = new PassThrough();
      fakeProc.kill = () => { fakeProc.killed = true; };
      return fakeProc;
    },
  });

  const tkt = sealTicket({ r: 303, uid: 1, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  mgr.attachBroadcast(303, new PassThrough(), { startTimer: false, expectedSpeakers: 1 });
  const ws = makeWs();
  mgr.handleConnection(ws);
  ws.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: tkt }), false);
  ws.emit("message", packFrame(0, 0, makeTonePcm(4000, 440)), true);

  assert.ok(fakeProc, "enhancer worker should have been spawned");
  assert.equal(spawnedEnv.CAST_AUDIO_MAX_SPEAKERS, "6", "worker max speakers should scale by MAX_STREAMS");

  // Simulate OOM SIGKILL (code === null, signal === "SIGKILL")
  fakeProc.emit("exit", null, "SIGKILL");
  const hz = mgr.getHealthz();
  assert.equal(hz.fallbackActive, true, "SIGKILL must trigger fallback");
  assert.equal(hz.fallbackReason, "enhancer-crash:SIGKILL");

  mgr.close();
}

// 8f. bench-audio.mjs reports aggregate wall-clock RTF (MUST 5) and excludedProductionLoads (SHOULD 4)
{
  const run = spawnSync(process.execPath, [
    path.join(HERE, "bench-audio.mjs"),
    "--speakers", "3",
    "--seconds", "1",
    "--backend", "stub",
  ], { encoding: "utf8" });
  assert.equal(run.status, 0, `bench-audio stub run failed: ${run.stderr}`);
  const report = JSON.parse(run.stdout.trim());
  assert.equal(report.verdict, "GO");
  assert.equal(report.speakers, 3);
  assert.ok(Math.abs(report.rtf - report.elapsedSec / report.seconds) < 0.01, "rtf must be aggregate elapsedSec / seconds");
  assert.ok(Math.abs(report.rtfPerSpeaker - report.rtf / 3) < 0.005, "rtfPerSpeaker must be rtf / speakers");
  assert.ok(Array.isArray(report.excludedProductionLoads) && report.excludedProductionLoads.includes("faster-whisper-asr"));
}

// 8g. bench-audio.mjs returns structured NO-GO JSON instead of crashing with uncaught EPIPE on early worker exit
{
  const run = spawnSync(process.execPath, [
    path.join(HERE, "bench-audio.mjs"),
    "--speakers", "3",
    "--seconds", "5",
    "--backend", "stub",
  ], {
    encoding: "utf8",
    // Passing Node as PYTHON makes audio_enhancer_worker.py fail immediately at startup.
    env: { ...process.env, PYTHON: process.execPath },
  });
  assert.equal(run.status, 1, `expected exit 1 NO-GO on early worker exit, got ${run.status}: ${run.stderr}`);
  assert.doesNotMatch(run.stderr, /Error: write EPIPE|Unhandled 'error' event/, `unexpected uncaught EPIPE: ${run.stderr}`);
  const report = JSON.parse(run.stdout.trim());
  assert.equal(report.verdict, "NO-GO");
  assert.ok(report.reasons.some((r) => r.startsWith("worker-exit-")), `expected worker-exit reason, got ${JSON.stringify(report.reasons)}`);
}

// 9. encode.mjs: dynamic pipe:4 input index (SHOULD 3) + byte-identical default
{
  assert.match(audioFilter(), /afftdn/);
  assert.doesNotMatch(audioFilterEnhanced(), /afftdn/);

  // Default (flag off): no pipe:4, maps 0:a:0?
  const argsDefault = ffmpegArgs("rtmps://example.invalid/live", {}, {});
  assert.equal(findInputIndex(argsDefault, "pipe:0"), 0);
  assert.equal(findInputIndex(argsDefault, "pipe:4"), -1);
  assert.ok(!argsDefault.includes("pipe:4"));
  const defMapAt = argsDefault.indexOf("-map");
  assert.equal(argsDefault[defMapAt + 1], "0:v:0");
  assert.equal(argsDefault[defMapAt + 3], "0:a:0?");

  // serverAudioPipe alone: pipe:4 is input 1 -> maps 1:a:0
  const argsEnhanced = ffmpegArgs("rtmps://example.invalid/live", {}, {}, { serverAudioPipe: true });
  assert.equal(findInputIndex(argsEnhanced, "pipe:4"), 1);
  assert.ok(argsEnhanced.includes("1:a:0"));

  // serverAudioPipe + withNeonCOverlay: overlay inserts at index 1, shifting pipe:4 to index 2 -> maps 2:a:0!
  const argsOverlay = withNeonCOverlay(argsEnhanced, "/dev/shm/neon_c_overlay_1.pipe");
  assert.equal(findInputIndex(argsOverlay, "pipe:0"), 0);
  assert.equal(findInputIndex(argsOverlay, "/dev/shm/neon_c_overlay_1.pipe"), 1);
  assert.equal(findInputIndex(argsOverlay, "pipe:4"), 2);
  assert.ok(argsOverlay.includes("2:a:0"), "overlay shifts pipe:4 to input 2 and remaps audio to 2:a:0");
  assert.ok(!argsOverlay.includes("1:a:0"), "stale 1:a:0 mapping must not remain after overlay insert");

  // serverAudioPipe + asrPipe + withNeonCOverlay: ASR tee keeps 0:a:0?, YouTube audio maps 2:a:0
  const argsAll = withNeonCOverlay(
    ffmpegArgs("rtmps://example.invalid/live", {}, {}, { asrPipe: true, serverAudioPipe: true }),
    "/dev/shm/neon_c_overlay_2.pipe",
  );
  assert.equal(findInputIndex(argsAll, "pipe:4"), 2);
  assert.ok(argsAll.includes("pipe:3"));
  assert.ok(argsAll.includes("0:a:0?"));
  assert.ok(argsAll.includes("2:a:0"));
}

// 10. server.mjs resolveExpectedSpeakers & fetchIngestUrl behavioral tests (MUST 4 + SHOULD)
{
  assert.equal(resolveExpectedSpeakers(null), null);
  assert.equal(resolveExpectedSpeakers(undefined), null);
  assert.equal(resolveExpectedSpeakers(""), null);
  assert.equal(resolveExpectedSpeakers(0), null);
  assert.equal(resolveExpectedSpeakers(-2), null);
  assert.equal(resolveExpectedSpeakers("not-a-number"), null);
  assert.equal(resolveExpectedSpeakers([]), null);
  assert.equal(resolveExpectedSpeakers(2), 2);
  assert.equal(resolveExpectedSpeakers("3"), 3);
  assert.deepEqual(resolveExpectedSpeakers([101, 102, 101]), [101, 102]);
  // Any invalid entry in an array must fail safe to null (never silently shrink expected speakers).
  assert.equal(resolveExpectedSpeakers([101, "bad"]), null);
  assert.equal(resolveExpectedSpeakers([101, 0]), null);
  assert.equal(resolveExpectedSpeakers([101, -5]), null);
  assert.equal(resolveExpectedSpeakers([101, 1.5]), null);
  assert.equal(resolveExpectedSpeakers([101, null]), null);

  const serverSecret = "0123456789abcdef0123456789abcdef";
  const makeFetch = (payload) => async () => ({
    ok: true,
    status: 200,
    json: async () => payload,
  });

  const rUids = await fetchIngestUrl({
    requestId: 501,
    secret: serverSecret,
    fetchImpl: makeFetch({
      rtmps_url: "rtmps://a.rtmp.youtube.com/live2/stream-key",
      request_id: 501,
      room_id: 9,
      expected_speaker_uids: [10, 11, 10],
    }),
  });
  assert.deepEqual(rUids.expectedSpeakers, [10, 11]);

  const rCount = await fetchIngestUrl({
    requestId: 502,
    secret: serverSecret,
    fetchImpl: makeFetch({
      rtmps_url: "rtmps://a.rtmp.youtube.com/live2/stream-key",
      request_id: 502,
      expected_speakers: 2,
    }),
  });
  assert.equal(rCount.expectedSpeakers, 2);

  const rBad = await fetchIngestUrl({
    requestId: 503,
    secret: serverSecret,
    fetchImpl: makeFetch({
      rtmps_url: "rtmps://a.rtmp.youtube.com/live2/stream-key",
      request_id: 503,
      expected_speaker_uids: [10, "bad"],
    }),
  });
  assert.equal(rBad.expectedSpeakers, null);

  const rMissing = await fetchIngestUrl({
    requestId: 504,
    secret: serverSecret,
    fetchImpl: makeFetch({
      rtmps_url: "rtmps://a.rtmp.youtube.com/live2/stream-key",
      request_id: 504,
    }),
  });
  assert.equal(rMissing.expectedSpeakers, null);
}

// 11. server.mjs {"t":"speakers"} updates, oversized control-frame guard, and stale-connection guards
{
  const serverSecret = "0123456789abcdef0123456789abcdef";
  const prevEnvExpected = process.env.CAST_AUDIO_EXPECTED_SPEAKERS;
  process.env.CAST_AUDIO_EXPECTED_SPEAKERS = "1";
  const sessions = new Map();
  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1" },
    secret: serverSecret,
    disableHostWebmTap: true,
    directEnhance: (_spk, pcm) => pcm,
    decoderFactory: ({ onPcm }) => ({ write(p, m) { onPcm(p, m); return true; }, close() {} }),
  });

  const makeAsyncCloseWs = () => {
    const ws = new EventEmitter();
    ws.OPEN = 1;
    ws.readyState = 1;
    ws.sent = [];
    ws.closed = null;
    ws.send = (d) => ws.sent.push(JSON.parse(d));
    ws.close = (code = 1000, reason = "") => {
      ws.readyState = 3;
      ws.closed = { code, reason };
    };
    return ws;
  };

  try {
    const req = { headers: {}, socket: { remoteAddress: "127.0.0.1" } };
    const ticket = sealTicket({ r: 601, e: Math.floor(Date.now() / 1000) + 120 }, serverSecret);
    const mockFetchIngest = async () => ({
      rtmpsUrl: "rtmps://a.rtmp.youtube.com/live2/test-key",
      requestId: 601,
      roomId: 0,
      broadcastId: "",
      streamId: "",
      expectedSpeakers: null,
    });

    const mockSpawn = () => {
      const proc = new EventEmitter();
      proc.stdin = new PassThrough();
      proc.stderr = new PassThrough();
      proc.stdio = [null, null, null, null, new PassThrough()];
      proc.kill = () => {};
      return proc;
    };

    const ws1 = makeAsyncCloseWs();
    attachIngestConnection(ws1, req, {
      secret: serverSecret,
      fetchIngestUrl: mockFetchIngest,
      audioIngest: mgr,
      sessions,
      targets: ["youtube.com"],
      spawn: mockSpawn,
    });
    ws1.emit("message", JSON.stringify({ t: "hello", ticket }), false);
    await new Promise((r) => setImmediate(r));
    assert.equal(ws1.sent.at(-1)?.t, "ready");
    assert.equal(sessions.get(601)?.ws, ws1);

    // First binary chunk triggers attachIngestConnection -> attachBroadcast with null expectedSpeakers
    // (CAST_AUDIO_EXPECTED_SPEAKERS=1 env must NOT override)
    ws1.emit("message", Buffer.from([0x1a, 0x45, 0xdf, 0xa3]), true);
    assert.equal(mgr.getHealthz().broadcasts.length, 1);
    assert.equal(mgr.getHealthz().broadcasts[0].expectedSpeakers, null);

    // {"t":"speakers"} updates expectedSpeakers on the active broadcast
    ws1.emit("message", JSON.stringify({ t: "speakers", expected_speaker_uids: [10, 11, 12] }), false);
    assert.equal(mgr.getHealthz().broadcasts[0].expectedSpeakers, 3);

    // Invalid array in {"t":"speakers"} fails safe to null
    ws1.emit("message", JSON.stringify({ t: "speakers", expected_speaker_uids: [10, "bad"] }), false);
    assert.equal(mgr.getHealthz().broadcasts[0].expectedSpeakers, null);

    // Restore valid speakers
    ws1.emit("message", JSON.stringify({ t: "speakers", expected_speaker_uids: [10, 11] }), false);
    assert.equal(mgr.getHealthz().broadcasts[0].expectedSpeakers, 2);

    // Oversized post-hello non-binary frame (> 4096 B) is ignored without closing or erroring
    ws1.emit("message", "{" + "x".repeat(5000), false);
    assert.equal(ws1.closed, null);
    assert.equal(mgr.getHealthz().broadcasts[0].expectedSpeakers, 2);

    // Replacement connection ws2 takes over rid=601
    const ws2 = makeAsyncCloseWs();
    attachIngestConnection(ws2, req, {
      secret: serverSecret,
      fetchIngestUrl: mockFetchIngest,
      audioIngest: mgr,
      sessions,
      targets: ["youtube.com"],
      spawn: mockSpawn,
    });
    ws2.emit("message", JSON.stringify({ t: "hello", ticket }), false);
    await new Promise((r) => setImmediate(r));
    assert.equal(ws2.sent.at(-1)?.t, "ready");
    assert.equal(sessions.get(601)?.ws, ws2);
    assert.equal(ws1.closed?.reason, "replaced");

    // Stale ws1 draining a {"t":"speakers"} message must NOT mutate ws2's broadcast
    ws1.emit("message", JSON.stringify({ t: "speakers", expected_speakers: 1 }), false);
    assert.equal(mgr.getHealthz().broadcasts[0].expectedSpeakers, 2);

    // Stale ws1 closing must NOT detach ws2's broadcast
    ws1.emit("close");
    assert.equal(mgr.getHealthz().broadcasts.length, 1);

    // Active ws2 closing DOES detach the broadcast
    ws2.emit("close");
    assert.equal(mgr.getHealthz().broadcasts.length, 0);

    // WP ingest response carrying expected_speaker_uids [host, guest] flows through fetchIngestUrl -> attachIngestConnection
    const ticket602 = sealTicket({ r: 602, e: Math.floor(Date.now() / 1000) + 120 }, serverSecret);
    const ws3 = makeAsyncCloseWs();
    attachIngestConnection(ws3, req, {
      secret: serverSecret,
      fetchIngestUrl: (args) => fetchIngestUrl({
        ...args,
        secret: serverSecret,
        fetchImpl: async () => ({
          ok: true,
          status: 200,
          json: async () => ({
            ok: true,
            request_id: 602,
            room_id: 0,
            rtmps_url: "rtmps://a.rtmp.youtube.com/live2/test-key",
            expected_speaker_uids: [10, 11],
          }),
        }),
      }),
      audioIngest: mgr,
      sessions,
      targets: ["youtube.com"],
      spawn: mockSpawn,
    });
    ws3.emit("message", JSON.stringify({ t: "hello", ticket: ticket602 }), false);
    await new Promise((r) => setImmediate(r));
    assert.equal(ws3.sent.at(-1)?.t, "ready");
    ws3.emit("message", Buffer.from([0x1a, 0x45, 0xdf, 0xa3]), true);
    assert.equal(mgr.getHealthz().broadcasts[0].expectedSpeakers, 2);
    ws3.emit("close");
    assert.equal(mgr.getHealthz().broadcasts.length, 0);

    // Invalid expected_speaker_uids from WP still fails safe to null through attachIngestConnection
    const ticket603 = sealTicket({ r: 603, e: Math.floor(Date.now() / 1000) + 120 }, serverSecret);
    const ws4 = makeAsyncCloseWs();
    attachIngestConnection(ws4, req, {
      secret: serverSecret,
      fetchIngestUrl: (args) => fetchIngestUrl({
        ...args,
        secret: serverSecret,
        fetchImpl: async () => ({
          ok: true,
          status: 200,
          json: async () => ({
            ok: true,
            request_id: 603,
            room_id: 0,
            rtmps_url: "rtmps://a.rtmp.youtube.com/live2/test-key",
            expected_speaker_uids: [10, "bad"],
          }),
        }),
      }),
      audioIngest: mgr,
      sessions,
      targets: ["youtube.com"],
      spawn: mockSpawn,
    });
    ws4.emit("message", JSON.stringify({ t: "hello", ticket: ticket603 }), false);
    await new Promise((r) => setImmediate(r));
    assert.equal(ws4.sent.at(-1)?.t, "ready");
    ws4.emit("message", Buffer.from([0x1a, 0x45, 0xdf, 0xa3]), true);
    assert.equal(mgr.getHealthz().broadcasts[0].expectedSpeakers, null);
    ws4.emit("close");
    assert.equal(mgr.getHealthz().broadcasts.length, 0);
  } finally {
    mgr.close();
    if (prevEnvExpected === undefined) delete process.env.CAST_AUDIO_EXPECTED_SPEAKERS;
    else process.env.CAST_AUDIO_EXPECTED_SPEAKERS = prevEnvExpected;
  }
}

// 12. Per-leg decoderError clears when faulted leg reconnects (round-2 SHOULD 1) & webmTapFailed in healthz (SHOULD 3)
{
  let fakeNow = 30000;
  const hostTicket = sealTicket({ r: 95, uid: 10, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const guestTicket = sealTicket({ r: 95, uid: 11, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const decoders = [];
  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1" },
    secret: SECRET,
    now: () => fakeNow,
    recoveryHoldMs: 500,
    disableHostWebmTap: true,
    directEnhance: (_spk, pcm) => pcm,
    decoderFactory: ({ onPcm, onError }) => {
      const dec = {
        onError,
        write(p, m) { onPcm(p, m); return true; },
        close() {},
      };
      decoders.push(dec);
      return dec;
    },
  });

  mgr.attachBroadcast(95, new PassThrough(), { startTimer: false, expectedSpeakers: [10, 11] });
  assert.equal(mgr.getHealthz().broadcasts[0].webmTapFailed, false, "healthz broadcast summary exposes webmTapFailed");

  const wsHost = makeWs();
  const wsGuest1 = makeWs();
  mgr.handleConnection(wsHost);
  mgr.handleConnection(wsGuest1);
  wsHost.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: hostTicket }), false);
  wsGuest1.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: guestTicket }), false);

  const hostPcm = makeTonePcm(4000, 300);
  const guestPcm = makeTonePcm(4000, 600);
  for (let i = 0; i < 4; i++) {
    wsHost.emit("message", packFrame(i, i * FRAME_SAMPLES, hostPcm), true);
    wsGuest1.emit("message", packFrame(i, i * FRAME_SAMPLES, guestPcm), true);
  }
  mgr.stepBroadcast(95, fakeNow);
  fakeNow += 600;
  wsHost.emit("message", packFrame(4, 4 * FRAME_SAMPLES, hostPcm), true);
  wsGuest1.emit("message", packFrame(4, 4 * FRAME_SAMPLES, guestPcm), true);
  let res = mgr.stepBroadcast(95, fakeNow);
  assert.equal(res.usingFallback, false, "healthy host + guest should leave fallback");

  // Trigger decoderError on guest's decoder -> trips fallback
  const guestDecoder1 = decoders[1];
  guestDecoder1.onError();
  res = mgr.stepBroadcast(95, fakeNow);
  assert.equal(res.usingFallback, true, "guest decoder error must trip fallback");
  assert.equal(mgr.getHealthz().fallbackReason, "decoder-error:guest");

  // Guest reconnects with a fresh WS -> new leg has no decoderError, broadcast recovers after recoveryHoldMs
  const wsGuest2 = makeWs();
  mgr.handleConnection(wsGuest2);
  wsGuest2.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: guestTicket }), false);
  for (let i = 0; i < 4; i++) {
    wsGuest2.emit("message", packFrame(i, i * FRAME_SAMPLES, guestPcm), true);
  }
  wsHost.emit("message", packFrame(5, 5 * FRAME_SAMPLES, hostPcm), true);
  mgr.stepBroadcast(95, fakeNow); // starts healthySince
  fakeNow += 600;
  wsHost.emit("message", packFrame(6, 6 * FRAME_SAMPLES, hostPcm), true);
  wsGuest2.emit("message", packFrame(4, 4 * FRAME_SAMPLES, guestPcm), true);
  res = mgr.stepBroadcast(95, fakeNow);
  assert.equal(res.usingFallback, false, "reconnecting faulted guest leg must clear decoderError and recover");
  assert.equal(mgr.getHealthz().fallbackReason, null);
  mgr.close();
}

// 13. Adaptive load guard: degrade order (guests before host), pass-through (not silence), recovery hysteresis, healthz mode
{
  let fakeNow = 40000;
  const hostTicket = sealTicket({ r: 96, uid: 10, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const guest1Ticket = sealTicket({ r: 96, uid: 11, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const guest2Ticket = sealTicket({ r: 96, uid: 12, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);

  const enhancedKeys = [];
  const peakAbs = (pcm) => {
    let peak = 0;
    for (let i = 0; i < pcm.length; i += 2) {
      const v = Math.abs(pcm.readInt16LE(i));
      if (v > peak) peak = v;
    }
    return peak;
  };

  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1", CAST_AUDIO_RTF_LIMIT: "0.85" },
    secret: SECRET,
    now: () => fakeNow,
    rtfGate: 0.65,
    rtfRecoverThreshold: 0.48,
    loadGuardCooldownMs: 2000,
    loadGuardRecoveryHoldMs: 5000,
    recoveryHoldMs: 500,
    disableHostWebmTap: true,
    directEnhance: (spkKey, pcm) => {
      enhancedKeys.push(spkKey);
      return Buffer.alloc(pcm.length);
    },
    decoderFactory: ({ onPcm }) => ({ write(p, m) { onPcm(p, m); return true; }, close() {} }),
  });

  mgr.attachBroadcast(96, new PassThrough(), { startTimer: false, expectedSpeakers: [10, 11, 12] });
  const wsHost = makeWs();
  const wsG1 = makeWs();
  const wsG2 = makeWs();
  mgr.handleConnection(wsHost);
  mgr.handleConnection(wsG1);
  mgr.handleConnection(wsG2);
  wsHost.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: hostTicket }), false);
  wsG1.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: guest1Ticket }), false);
  wsG2.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: guest2Ticket }), false);

  const legModes = () => mgr.getHealthz().legs.map((l) => `${l.role}:${l.mode}`);
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced", "guest:enhanced"]);

  const silence = Buffer.alloc(FRAME_BYTES);
  const loudGuest2 = makeTonePcm(6000, 500);
  for (let i = 0; i < 4; i++) {
    wsHost.emit("message", packFrame(i, i * FRAME_SAMPLES, silence), true);
    wsG1.emit("message", packFrame(i, i * FRAME_SAMPLES, silence), true);
    wsG2.emit("message", packFrame(i, i * FRAME_SAMPLES, loudGuest2), true);
  }
  mgr.stepBroadcast(96, fakeNow);
  fakeNow += 600;
  wsHost.emit("message", packFrame(4, 4 * FRAME_SAMPLES, silence), true);
  wsG1.emit("message", packFrame(4, 4 * FRAME_SAMPLES, silence), true);
  wsG2.emit("message", packFrame(4, 4 * FRAME_SAMPLES, loudGuest2), true);
  let res = mgr.stepBroadcast(96, fakeNow);
  assert.equal(res.usingFallback, false);

  // RTF exceeds 0.65 gate (but below 0.85 hard limit): degrades lowest-priority guest (guest 2) to pass-through
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced", "guest:pass-through"]);

  // Degraded guest 2 must bypass directEnhance and pass through raw PCM (NOT silence)
  enhancedKeys.length = 0;
  for (let i = 5; i < 10; i++) {
    wsHost.emit("message", packFrame(i, i * FRAME_SAMPLES, silence), true);
    wsG1.emit("message", packFrame(i, i * FRAME_SAMPLES, silence), true);
    wsG2.emit("message", packFrame(i, i * FRAME_SAMPLES, loudGuest2), true);
    res = mgr.stepBroadcast(96, fakeNow);
  }
  assert.equal(res.usingFallback, false, "adaptive load guard keeps Channel 2 active without fallback");
  assert.equal(enhancedKeys.includes(3), false, "degraded guest 2 must not be sent to enhancer");
  assert.equal(enhancedKeys.includes(1), true, "host remains enhanced");
  assert.equal(enhancedKeys.includes(2), true, "guest 1 remains enhanced");
  assert.ok(peakAbs(res.pcm) > 500, `degraded guest 2 must pass through raw audio, not silence (got peak ${peakAbs(res.pcm)})`);

  // Within cooldown (500 ms < 2000 ms), another high-RTF sample does not degrade guest 1 yet
  fakeNow += 500;
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced", "guest:pass-through"]);

  // After cooldown, guest 1 degrades next (still before host)
  fakeNow += 1600;
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through", "guest:pass-through"]);

  // After another cooldown, host degrades last
  fakeNow += 2100;
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:pass-through", "guest:pass-through", "guest:pass-through"]);

  // Hysteresis deadband (0.48 < 0.55 <= 0.65): holds steady, no flapping
  fakeNow += 6000;
  mgr.updateEnhancerTelemetry({ rtf: 0.55, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:pass-through", "guest:pass-through", "guest:pass-through"]);

  // Headroom returns (0.40 <= 0.48): requires sustained hold (5000 ms) before restoring host first
  mgr.updateEnhancerTelemetry({ rtf: 0.40, qMs: 20, now: fakeNow });
  fakeNow += 3000;
  mgr.updateEnhancerTelemetry({ rtf: 0.40, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:pass-through", "guest:pass-through", "guest:pass-through"]);

  fakeNow += 2100;
  mgr.updateEnhancerTelemetry({ rtf: 0.40, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through", "guest:pass-through"]);

  // Next recovery hold restores guest 1, then guest 2 when per-leg headroom allows (effectiveRtf + lastPerLegRtf <= 0.48)
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 20, now: fakeNow });
  fakeNow += 5100;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced", "guest:pass-through"]);

  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 20, now: fakeNow });
  fakeNow += 5100;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 20, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced", "guest:enhanced"]);

  mgr.close();
}

// 14. Adaptive load guard anti-flapping: per-leg headroom check, exponential backoff, and stability reset
{
  let fakeNow = 50000;
  const hostTicket = sealTicket({ r: 97, uid: 10, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const guestTicket = sealTicket({ r: 97, uid: 11, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);

  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1", CAST_AUDIO_RTF_LIMIT: "0.85" },
    secret: SECRET,
    now: () => fakeNow,
    rtfGate: 0.65,
    rtfRecoverThreshold: 0.48,
    loadGuardCooldownMs: 2000,
    loadGuardRecoveryHoldMs: 5000,
    loadGuardMaxRecoveryHoldMs: 60000,
    loadGuardStableResetMs: 30000,
    disableHostWebmTap: true,
    directEnhance: (_spk, pcm) => pcm,
    decoderFactory: ({ onPcm }) => ({ write(p, m) { onPcm(p, m); return true; }, close() {} }),
  });

  const wsHost = makeWs();
  const wsGuest = makeWs();
  mgr.handleConnection(wsHost);
  mgr.handleConnection(wsGuest);
  wsHost.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: hostTicket }), false);
  wsGuest.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: guestTicket }), false);
  const legModes = () => mgr.getHealthz().legs.map((l) => `${l.role}:${l.mode}`);

  // 2 enhanced legs breach rtfGate -> guest degrades to pass-through
  mgr.updateEnhancerTelemetry({ rtf: 0.70, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"]);

  // Flapping scenario: 1 enhanced leg sits at 0.38 <= 0.48, but adding a 2nd leg would reach ~0.76 > 0.48 -> must NOT promote
  for (let i = 0; i < 6; i++) {
    fakeNow += 5000;
    mgr.updateEnhancerTelemetry({ rtf: 0.38, qMs: 10, now: fakeNow });
    assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"], "insufficient per-leg headroom must prevent flapping");
  }

  // Headroom opens (0.20 + 0.20 = 0.40 <= 0.48) -> promotes after 1x hold (5000 ms)
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  fakeNow += 5100;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced"]);

  // Rapid degradation within 2 * loadGuardCooldownMs (1000 ms <= 4000 ms) doubles effective hold to 10000 ms
  fakeNow += 1000;
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"]);

  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  fakeNow += 5100;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"], "backed-off hold (10000 ms) must not promote at 5100 ms");
  fakeNow += 5000;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced"], "promotes after backed-off 10000 ms hold");

  // Second rapid degrade -> effective hold doubles to 20000 ms
  fakeNow += 1000;
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"]);

  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  fakeNow += 15000;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"], "backed-off hold (20000 ms) must not promote at 15000 ms");
  fakeNow += 5100;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced"]);

  // Third and fourth rapid degrades -> 40000 ms, then capped at 60000 ms
  fakeNow += 1000;
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 10, now: fakeNow });
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  fakeNow += 40100;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced"]);

  fakeNow += 1000;
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 10, now: fakeNow });
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  fakeNow += 55000;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"], "capped 60000 ms hold must not promote at 55000 ms");
  fakeNow += 5100;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced"], "promotes at 60000 ms cap");

  // Sustained stability (>= 30000 ms enhanced without degrading) resets backoff back to 5000 ms
  fakeNow += 30000;
  mgr.updateEnhancerTelemetry({ rtf: 0.40, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced"]);

  // Subsequent degrade followed by low RTF recovers after base 5000 ms hold (not 60000 ms)
  fakeNow += 1000;
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"]);
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  fakeNow += 5100;
  mgr.updateEnhancerTelemetry({ rtf: 0.20, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:enhanced"], "backoff must reset to base hold after stability");

  mgr.close();
}

// 15. All-pass-through stepBroadcast resets enhancerRtf to 0 and promotes host after one recovery hold
{
  let fakeNow = 60000;
  const hostTicket = sealTicket({ r: 98, uid: 10, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const guestTicket = sealTicket({ r: 98, uid: 11, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);

  const mgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1", CAST_AUDIO_RTF_LIMIT: "0.85" },
    secret: SECRET,
    now: () => fakeNow,
    rtfGate: 0.65,
    rtfRecoverThreshold: 0.48,
    loadGuardCooldownMs: 2000,
    loadGuardRecoveryHoldMs: 5000,
    recoveryHoldMs: 500,
    disableHostWebmTap: true,
    directEnhance: (_spk, pcm) => pcm,
    decoderFactory: ({ onPcm }) => ({ write(p, m) { onPcm(p, m); return true; }, close() {} }),
  });

  mgr.attachBroadcast(98, new PassThrough(), { startTimer: false, expectedSpeakers: [10, 11] });
  const wsHost = makeWs();
  const wsGuest = makeWs();
  mgr.handleConnection(wsHost);
  mgr.handleConnection(wsGuest);
  wsHost.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: hostTicket }), false);
  wsGuest.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: guestTicket }), false);
  const legModes = () => mgr.getHealthz().legs.map((l) => `${l.role}:${l.mode}`);

  const tone = makeTonePcm(4000, 440);
  let seq = 0;
  const pushFrames = (count) => {
    for (let i = 0; i < count; i++, seq++) {
      wsHost.emit("message", packFrame(seq, seq * FRAME_SAMPLES, tone), true);
      wsGuest.emit("message", packFrame(seq, seq * FRAME_SAMPLES, tone), true);
    }
  };

  pushFrames(4);
  mgr.stepBroadcast(98, fakeNow);
  fakeNow += 600;
  pushFrames(1);
  let res = mgr.stepBroadcast(98, fakeNow);
  assert.equal(res.usingFallback, false);

  // Degrade guest, then degrade host with RTF > rtfLimit (0.92 > 0.85) so all legs are pass-through
  mgr.updateEnhancerTelemetry({ rtf: 0.72, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"]);
  fakeNow += 2100;
  pushFrames(1);
  mgr.updateEnhancerTelemetry({ rtf: 0.92, qMs: 10, now: fakeNow });
  assert.deepEqual(legModes(), ["host:pass-through", "guest:pass-through"]);
  assert.equal(mgr.getHealthz().fallbackActive, true);

  // Next stepBroadcast with all legs pass-through resets stale enhancerRtf to 0 immediately
  fakeNow += 20;
  pushFrames(1);
  mgr.stepBroadcast(98, fakeNow);
  assert.equal(mgr.getHealthz().enhancerRtf, 0, "all-pass-through must reset enhancerRtf to 0");
  assert.deepEqual(legModes(), ["host:pass-through", "guest:pass-through"]);

  // Broadcast recovers from fallback after recoveryHoldMs (500 ms) without being stuck on stale enhancerRtf
  fakeNow += 600;
  pushFrames(1);
  res = mgr.stepBroadcast(98, fakeNow);
  assert.equal(res.usingFallback, false, "stale enhancerRtf must not keep broadcast fallback active");
  assert.deepEqual(legModes(), ["host:pass-through", "guest:pass-through"]);

  // Host promotes after ONE loadGuardRecoveryHoldMs (5000 ms total since last leg degraded, not 2x = 10000 ms)
  fakeNow += 4380; // 20 + 600 + 4400 = 5020 ms since host degraded
  pushFrames(1);
  mgr.stepBroadcast(98, fakeNow);
  assert.deepEqual(legModes(), ["host:enhanced", "guest:pass-through"], "host must promote after one recovery hold");

  mgr.close();
}

console.log("PASS: audio-ingest.test.mjs");
