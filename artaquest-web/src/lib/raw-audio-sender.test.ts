import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  isRawAudioEnabled,
  packAudioFrame,
  RAW_AUDIO_MAX_FRAME_BYTES,
  WssRawAudioSender,
  type WebSocketLike,
} from "./raw-audio-sender.ts";

function makeMockWs(): WebSocketLike & { sent: Array<string | Uint8Array> } {
  const ws: WebSocketLike & { sent: Array<string | Uint8Array> } = {
    readyState: 1,
    bufferedAmount: 0,
    onopen: null,
    onmessage: null,
    onerror: null,
    onclose: null,
    sent: [],
    send(d) { this.sent.push(d); },
    close(code = 1000, reason = "") { this.readyState = 3; this.onclose?.({ code, reason }); },
  };
  return ws;
}

describe("WssRawAudioSender", () => {
  it("defaults raw audio feature flag to OFF", () => {
    assert.equal(isRawAudioEnabled(), false);
  });

  it("packs 12-byte little-endian header + payload", () => {
    const p = new Uint8Array([1, 2, 3, 4]);
    const f = packAudioFrame(7, 960, p);
    const dv = new DataView(f.buffer);
    assert.equal(dv.getUint32(0, true), 7);
    assert.equal(dv.getUint32(4, true), 960);
    assert.equal(dv.getUint32(8, true), 4);
    assert.deepEqual([...f.slice(12)], [1, 2, 3, 4]);
  });

  it("completes hello/ready handshake and drops frames under backpressure", async () => {
    const ws = makeMockWs();
    const closes: Array<{ byUser: boolean }> = [];
    const sender = new WssRawAudioSender({
      createSocket: () => ws,
      maxBufferedBytes: 100,
      onClose: (ev) => closes.push({ byUser: ev.byUser }),
    });
    const p = sender.start({ url: "wss://relay.invalid/audio", ticket: "tk", rawLegMode: "aec", codec: "opus" });
    ws.onopen?.();
    const hello = JSON.parse(String(ws.sent[0]));
    assert.equal(hello.kind, "raw-audio");
    assert.equal(hello.sampleRate, 48000);
    assert.equal(hello.channels, 1);
    assert.equal(hello.codec, "opus");
    assert.equal(hello.rawLegMode, "aec");
    ws.onmessage?.({ data: JSON.stringify({ t: "ready", backend: "df3", role: "guest" }) });
    await p;

    assert.equal(sender.sendFrame(1, 0, new Uint8Array(10)), true);
    ws.bufferedAmount = 200;
    assert.equal(sender.sendFrame(2, 960, new Uint8Array(10)), false);
    assert.equal(sender.getStats().sentFrames, 1);
    assert.equal(sender.getStats().droppedFrames, 1);

    sender.stop();
    assert.equal(sender.getStats().state, "stopped");
    assert.deepEqual(closes, [{ byUser: true }]);
  });

  it("drops frames exceeding maxFrameBytes and reports unexpected socket closes", async () => {
    const ws = makeMockWs();
    const closes: Array<{ code?: number; byUser: boolean }> = [];
    const sender = new WssRawAudioSender({
      createSocket: () => ws,
      onClose: (ev) => closes.push({ code: ev.code, byUser: ev.byUser }),
    });
    const p = sender.start({ url: "wss://relay.invalid/audio", ticket: "tk", rawLegMode: "none", codec: "webm-opus" });
    ws.onopen?.();
    ws.onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p;

    // 12 + payload > 32 KiB must be dropped locally rather than tripping relay 1009.
    assert.equal(sender.sendFrame(1, 0, new Uint8Array(RAW_AUDIO_MAX_FRAME_BYTES)), false);
    assert.equal(sender.getStats().droppedFrames, 1);
    assert.equal(ws.sent.length, 1); // only hello

    ws.onclose?.({ code: 1006, reason: "network-drop" });
    assert.equal(sender.getStats().state, "error");
    assert.deepEqual(closes, [{ code: 1006, byUser: false }]);
  });
});
