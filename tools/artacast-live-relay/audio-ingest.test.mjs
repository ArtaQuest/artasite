import assert from "node:assert/strict";
import { EventEmitter } from "node:events";
import { createAudioIngestManager, validateRawAudioTicket } from "./audio-ingest.mjs";
import { audioFilter, audioFilterEnhanced, ffmpegArgs } from "./encode.mjs";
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

// 4. encode.mjs audio filter omits afftdn when serverAudioPipe=true
assert.match(audioFilter(), /afftdn/);
assert.doesNotMatch(audioFilterEnhanced(), /afftdn/);
const argsEnhanced = ffmpegArgs("rtmps://example.invalid/live", {}, {}, { serverAudioPipe: true });
assert.ok(argsEnhanced.includes("pipe:4"));
assert.ok(argsEnhanced.includes("1:a:0"));

console.log("PASS: audio-ingest.test.mjs");
