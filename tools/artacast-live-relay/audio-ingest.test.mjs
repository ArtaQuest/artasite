import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { EventEmitter } from "node:events";
import { PassThrough } from "node:stream";
import { createAudioIngestManager, validateRawAudioTicket } from "./audio-ingest.mjs";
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
import { sealTicket } from "./ticket.mjs";

const SECRET = "test-only-ephemeral-secret";

function makeWs() {
  const ws = new EventEmitter();
  ws.sent = [];
  ws.closed = null;
  ws.send = (d) => ws.sent.push(JSON.parse(d));
  ws.close = (code = 1000, reason = "") => {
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

// 3c. Codec negotiation rejects unsupported codec cleanly at hello
const codecMgr = createAudioIngestManager({ env: { CAST_AUDIO_ENHANCER_ENABLED: "1" }, secret: SECRET });
const wsBadCodec = makeWs();
codecMgr.handleConnection(wsBadCodec);
wsBadCodec.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: good, codec: "aac", sampleRate: 48000, channels: 1 }), false);
assert.equal(wsBadCodec.sent[0].t, "error");
assert.match(wsBadCodec.sent[0].message, /unsupported-codec:aac/);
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

// 8. Multi-speaker mix + automatic fallback to host WebM audio + hysteresis recovery + /healthz safety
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

  mgr.attachBroadcast(77, pipe4, { startTimer: false });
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
    mgr.pushHostWebmPcm(77, fallbackPcm);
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
  mgr.pushHostWebmPcm(77, fallbackPcm);
  const stepStale = mgr.stepBroadcast(77, fakeNow);
  assert.equal(stepStale.usingFallback, true);
  assert.match(mgr.getHealthz().fallbackReason, /stale-leg/);

  // /healthz exposes structured audio telemetry and never leaks tickets or secrets
  const hz = mgr.getHealthz();
  const hzJson = JSON.stringify(hz);
  assert.equal(hz.enabled, true);
  assert.equal(hz.rawLegs, 2);
  assert.equal(hz.legs.length, 2);
  assert.ok(!hzJson.includes(SECRET), "/healthz never leaks secret");
  assert.ok(!hzJson.includes(hostTicket), "/healthz never leaks ticket");

  mgr.close();
}

// 8b. Real ffmpeg WebM-Opus decode smoke test (runs when ffmpeg is installed)
if (spawnSync("ffmpeg", ["-version"]).status === 0) {
  const gen = spawnSync("ffmpeg", [
    "-hide_banner", "-loglevel", "error",
    "-f", "lavfi", "-i", "sine=frequency=440:sample_rate=48000",
    "-t", "0.3", "-c:a", "libopus", "-ac", "1", "-ar", "48000", "-f", "webm", "pipe:1",
  ], { maxBuffer: 4 * 1024 * 1024 });
  assert.equal(gen.status, 0);
  const decodedFrames = [];
  const tkt = sealTicket({ r: 88, uid: 5, role: "host", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
  const realMgr = createAudioIngestManager({
    env: { CAST_AUDIO_ENHANCER_ENABLED: "1" },
    secret: SECRET,
    directEnhance: (_spk, pcm) => { decodedFrames.push(pcm); return pcm; },
  });
  const wsReal = makeWs();
  realMgr.handleConnection(wsReal);
  wsReal.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: tkt, codec: "webm-opus" }), false);
  wsReal.emit("message", packFrame(0, 0, gen.stdout), true);
  await new Promise((r) => setTimeout(r, 350));
  assert.ok(decodedFrames.length >= 3, `expected >=3 decoded 20 ms PCM frames from WebM-Opus, got ${decodedFrames.length}`);
  assert.equal(decodedFrames[0].length, FRAME_BYTES);
  realMgr.close();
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

console.log("PASS: audio-ingest.test.mjs");
