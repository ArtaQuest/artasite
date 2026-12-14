import assert from "node:assert/strict";
import { EventEmitter } from "node:events";
import { createAudioIngestManager, validateRawAudioTicket } from "./audio-ingest.mjs";
import { audioFilter, audioFilterEnhanced, ffmpegArgs } from "./encode.mjs";
import { sealTicket } from "./ticket.mjs";

const SECRET = "test-only-ephemeral-secret";

// 1. Ticket validation
const good = sealTicket({ r: 10, uid: 2, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "raw-audio" }, SECRET);
assert.deepEqual(validateRawAudioTicket(good, SECRET), { ok: true, reqId: 10, uid: 2, role: "guest" });

const wrongKind = sealTicket({ r: 10, uid: 2, role: "guest", e: Math.floor(Date.now() / 1000) + 120, kind: "video" }, SECRET);
assert.equal(validateRawAudioTicket(wrongKind, SECRET).ok, false);

// 2. Default-OFF flag rejects /audio cleanly and reports fallbackActive=true
const offMgr = createAudioIngestManager({ env: {}, secret: SECRET });
assert.equal(offMgr.getHealthz().enabled, false);
assert.equal(offMgr.getHealthz().fallbackActive, true);

// 3. Enabled manager accepts valid hello, tracks rawLegs, and triggers fallback on RTF overrun
const onMgr = createAudioIngestManager({ env: { CAST_AUDIO_ENHANCER_ENABLED: "1", CAST_AUDIO_RTF_LIMIT: "0.85" }, secret: SECRET });
const ws = new EventEmitter();
const sent = [];
ws.send = (d) => sent.push(JSON.parse(d));
ws.close = () => ws.emit("close");
onMgr.handleConnection(ws);
ws.emit("message", JSON.stringify({ t: "hello", kind: "raw-audio", ticket: good }), false);
assert.equal(sent[0].t, "ready");
assert.equal(onMgr.getHealthz().rawLegs, 1);

onMgr.updateEnhancerTelemetry({ rtf: 0.92, qMs: 40 });
assert.equal(onMgr.getHealthz().fallbackActive, true);
assert.match(onMgr.getHealthz().fallbackReason, /rtf-overrun/);

ws.close();
assert.equal(onMgr.getHealthz().rawLegs, 0);

// 4. encode.mjs audio filter omits afftdn when serverAudioPipe=true
assert.match(audioFilter(), /afftdn/);
assert.doesNotMatch(audioFilterEnhanced(), /afftdn/);
const argsEnhanced = ffmpegArgs("rtmps://example.invalid/live", {}, {}, { serverAudioPipe: true });
assert.ok(argsEnhanced.includes("pipe:4"));
assert.ok(argsEnhanced.includes("1:a:0"));

console.log("PASS: audio-ingest.test.mjs");
