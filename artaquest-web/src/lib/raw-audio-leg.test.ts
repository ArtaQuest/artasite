import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { setRawLegMode, type TrackControlLike } from "./edge-audio.ts";
import {
  computeReconnectDelayMs,
  fetchRawAudioTicket,
  openRawLegTrack,
  RAW_AUDIO_CONSENT_COPY,
  RawAudioLegController,
  rawMicConstraints,
  selectRawAudioEncoder,
  type RawAudioEncoder,
  type RawAudioTicketResult,
  type RawLegState,
} from "./raw-audio-leg.ts";
import type { WebSocketLike } from "./raw-audio-sender.ts";

function makeTrack(id = "raw-1"): TrackControlLike & { stopped: boolean } {
  return {
    id,
    enabled: true,
    readyState: "live",
    stopped: false,
    async applyConstraints() {},
    stop() { this.stopped = true; this.readyState = "ended"; },
  };
}

function makeMockWs(): WebSocketLike & { sent: Array<string | Uint8Array> } {
  return {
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
}

describe("rawMicConstraints & openRawLegTrack (SHOULD 6)", () => {
  it("uses AEC-only constraints by default and all-off in none mode", () => {
    setRawLegMode(null);
    const aec = rawMicConstraints(undefined, "mic-usb");
    assert.equal(aec.echoCancellation, true);
    assert.equal(aec.noiseSuppression, false);
    assert.equal(aec.autoGainControl, false);
    assert.deepEqual(aec.deviceId, { ideal: "mic-usb" });

    setRawLegMode("none");
    try {
      const none = rawMicConstraints();
      assert.equal(none.echoCancellation, false);
      assert.equal(none.noiseSuppression, false);
      assert.equal(none.autoGainControl, false);
      assert.equal(none.deviceId, undefined);
    } finally {
      setRawLegMode(null);
    }
  });

  it("falls back to default mic when preferred deviceId fails", async () => {
    const seen: MediaStreamConstraints[] = [];
    const fallbackTrack = makeTrack("fallback");
    const track = await openRawLegTrack({
      mode: "aec",
      deviceId: "unplugged-mic",
      getUserMedia: async (c) => {
        seen.push(c);
        if (seen.length === 1) throw new Error("OverconstrainedError");
        return { getAudioTracks: () => [fallbackTrack] };
      },
    });
    assert.equal(track, fallbackTrack);
    assert.equal(seen.length, 2);
    assert.deepEqual((seen[0].audio as MediaTrackConstraints).deviceId, { ideal: "unplugged-mic" });
    assert.equal((seen[1].audio as MediaTrackConstraints).deviceId, undefined);
  });
});

describe("fetchRawAudioTicket", () => {
  it("classifies 200, 403 cast_raw_audio_disabled, and 409 cast_not_live", async () => {
    const ok = await fetchRawAudioTicket(42, {
      endpointUrl: "/wp-json/aquest/v1/artacast/live/audio-ticket",
      fetchFn: async (_u, init) => {
        assert.equal(init.method, "POST");
        assert.deepEqual(JSON.parse(init.body), { id: 42 });
        return {
          ok: true,
          status: 200,
          async json() { return { url: "wss://relay.invalid/audio", ticket: "tk-1", role: "guest" }; },
        };
      },
    });
    assert.equal(ok.ok, true);
    if (ok.ok) {
      assert.equal(ok.ticket.url, "wss://relay.invalid/audio");
      assert.equal(ok.ticket.ticket, "tk-1");
    }

    const disabled = await fetchRawAudioTicket(42, {
      endpointUrl: "/wp-json/aquest/v1/artacast/live/audio-ticket",
      fetchFn: async () => ({
        ok: false,
        status: 403,
        async json() { return { code: "cast_raw_audio_disabled", message: "Server raw audio is disabled." }; },
      }),
    });
    assert.equal(disabled.ok, false);
    if (!disabled.ok) assert.equal(disabled.kind, "disabled");

    const notLive = await fetchRawAudioTicket(42, {
      endpointUrl: "/wp-json/aquest/v1/artacast/live/audio-ticket",
      fetchFn: async () => ({
        ok: false,
        status: 409,
        async json() { return { code: "cast_not_live", message: "Episode is not live." }; },
      }),
    });
    assert.equal(notLive.ok, false);
    if (!notLive.ok) assert.equal(notLive.kind, "not_live");
  });
});

describe("selectRawAudioEncoder", () => {
  it("selects WebCodecs AudioEncoder Opus when supported and tracks 48 kHz sampleOffset", async () => {
    const track = makeTrack("t1");
    const frames: Array<{ len: number; offset: number }> = [];
    let readIdx = 0;

    class FakeAudioEncoder {
      state = "configured";
      private out: (c: { byteLength: number; duration: number; copyTo(d: Uint8Array): void }) => void;
      static async isConfigSupported() { return { supported: true }; }
      constructor(init: { output: (c: { byteLength: number; duration: number; copyTo(d: Uint8Array): void }) => void }) {
        this.out = init.output;
      }
      configure() {}
      encode() {
        this.out({
          byteLength: 4,
          duration: 20_000,
          copyTo(d) { d.set([9, 8, 7, 6]); },
        });
      }
      close() { this.state = "closed"; }
    }

    class FakeProcessor {
      readable = {
        getReader: () => ({
          async read() {
            if (readIdx++ < 2) return { value: { close() {} }, done: false };
            return { value: undefined, done: true };
          },
          async cancel() {},
        }),
      };
    }

    const enc = await selectRawAudioEncoder(track, {
      AudioEncoderCtor: FakeAudioEncoder,
      MediaStreamTrackProcessorCtor: FakeProcessor,
      MediaRecorderCtor: null,
    });
    assert.ok(enc);
    assert.equal(enc.codec, "opus");
    await enc.start((p, off) => frames.push({ len: p.byteLength, offset: off }), () => {});
    await new Promise((r) => setTimeout(r, 10));
    assert.deepEqual(frames, [
      { len: 4, offset: 0 },
      { len: 4, offset: 960 },
    ]);
    await enc.stop();
  });

  it("falls back to MediaRecorder webm-opus and returns null when neither is available", async () => {
    const track = makeTrack("t2");
    const chunks: Array<{ len: number; offset: number }> = [];
    let t = 1000;

    class FakeMediaRecorder {
      state = "recording";
      ondataavailable: ((ev: { data: { size: number; arrayBuffer(): Promise<ArrayBuffer> } }) => void) | null = null;
      onerror: ((ev: { error?: Error }) => void) | null = null;
      static isTypeSupported(mime: string) { return mime === "audio/webm;codecs=opus"; }
      start() {
        t += 100;
        this.ondataavailable?.({
          data: { size: 3, async arrayBuffer() { return new Uint8Array([1, 2, 3]).buffer; } },
        });
      }
      stop() { this.state = "inactive"; }
    }

    const enc = await selectRawAudioEncoder(track, {
      AudioEncoderCtor: null,
      MediaStreamTrackProcessorCtor: null,
      MediaRecorderCtor: FakeMediaRecorder,
      wrapTrack: (x) => x,
      now: () => t,
    });
    assert.ok(enc);
    assert.equal(enc.codec, "webm-opus");
    await enc.start((p, off) => chunks.push({ len: p.byteLength, offset: off }), () => {});
    await new Promise((r) => setTimeout(r, 10));
    assert.deepEqual(chunks, [{ len: 3, offset: 4800 }]);
    await enc.stop();

    const none = await selectRawAudioEncoder(track, {
      AudioEncoderCtor: null,
      MediaStreamTrackProcessorCtor: null,
      MediaRecorderCtor: null,
    });
    assert.equal(none, null);
  });
});

describe("RawAudioLegController lifecycle, consent, reconnect, and teardown", () => {
  it("stays silent on 403 cast_raw_audio_disabled and never opens mic or shows consent", async () => {
    let gumCalls = 0;
    const states: RawLegState[] = [];
    const ctrl = new RawAudioLegController({
      episodeId: 7,
      onStateChange: (s) => states.push(s),
      deps: {
        isEnabled: () => true,
        fetchTicket: async () => ({ ok: false, kind: "disabled", status: 403, code: "cast_raw_audio_disabled" }),
        getUserMedia: async () => { gumCalls++; return { getAudioTracks: () => [makeTrack()] }; },
      },
    });
    await ctrl.probe();
    assert.equal(ctrl.getState(), "disabled");
    assert.equal(states.includes("awaiting-consent"), false);
    assert.equal(gumCalls, 0);
  });

  it("shows consent notice on ticket success and leaves call untouched on decline", async () => {
    assert.match(RAW_AUDIO_CONSENT_COPY.body, /unprocessed microphone audio/i);
    assert.match(RAW_AUDIO_CONSENT_COPY.body, /not stored beyond the show/i);

    let gumCalls = 0;
    let wsCalls = 0;
    const ctrl = new RawAudioLegController({
      episodeId: 9,
      deps: {
        isEnabled: () => true,
        fetchTicket: async () => ({ ok: true, ticket: { url: "wss://relay.invalid/audio", ticket: "tk-1" } }),
        getUserMedia: async () => { gumCalls++; return { getAudioTracks: () => [makeTrack()] }; },
        createSocket: () => { wsCalls++; return makeMockWs(); },
      },
    });
    await ctrl.probe();
    assert.equal(ctrl.getState(), "awaiting-consent");
    ctrl.decline();
    assert.equal(ctrl.getState(), "declined");
    assert.equal(gumCalls, 0);
    assert.equal(wsCalls, 0);
  });

  it("streams after consent, syncs mute, switches mic device, and stops cleanly", async () => {
    const tracks: Array<TrackControlLike & { stopped: boolean }> = [];
    const seenDeviceIds: Array<unknown> = [];
    const sockets: Array<WebSocketLike & { sent: Array<string | Uint8Array> }> = [];
    let emitFrame: ((p: Uint8Array, off: number) => void) | null = null;
    let ticketNum = 0;

    const ctrl = new RawAudioLegController({
      episodeId: 12,
      deviceId: "mic-a",
      muted: false,
      deps: {
        isEnabled: () => true,
        getRawLegMode: () => "aec",
        fetchTicket: async () => ({
          ok: true,
          ticket: { url: "wss://relay.invalid/audio", ticket: `tk-${++ticketNum}` },
        }),
        getUserMedia: async (c) => {
          seenDeviceIds.push((c.audio as MediaTrackConstraints).deviceId);
          const t = makeTrack(`raw-${tracks.length + 1}`);
          tracks.push(t);
          return { getAudioTracks: () => [t] };
        },
        selectEncoder: async (): Promise<RawAudioEncoder> => ({
          codec: "opus",
          async start(onFrame) { emitFrame = onFrame; },
          async stop() { emitFrame = null; },
        }),
        createSocket: () => {
          const ws = makeMockWs();
          sockets.push(ws);
          queueMicrotask(() => {
            ws.onopen?.();
            ws.onmessage?.({ data: JSON.stringify({ t: "ready", backend: "df3", role: "guest" }) });
          });
          return ws;
        },
      },
    });

    await ctrl.probe();
    assert.equal(ctrl.getState(), "awaiting-consent");
    await ctrl.accept();
    assert.equal(ctrl.getState(), "streaming");

    emitFrame?.(new Uint8Array([10, 20, 30]), 960);
    assert.equal(sockets[0].sent.length, 2); // hello + 1 binary frame
    const frame = sockets[0].sent[1] as Uint8Array;
    const dv = new DataView(frame.buffer, frame.byteOffset, frame.byteLength);
    assert.equal(dv.getUint32(0, true), 1);
    assert.equal(dv.getUint32(4, true), 960);
    assert.equal(dv.getUint32(8, true), 3);

    // Mute sync
    ctrl.setMuted(true);
    assert.equal(tracks[0].enabled, false);
    ctrl.setMuted(false);
    assert.equal(tracks[0].enabled, true);

    // Device switch re-captures on new mic with fresh ticket
    await ctrl.switchDevice("mic-b");
    assert.equal(tracks[0].stopped, true);
    assert.equal(tracks.length, 2);
    assert.deepEqual(seenDeviceIds, [{ ideal: "mic-a" }, { ideal: "mic-b" }]);
    assert.equal(ticketNum, 2);
    assert.equal(ctrl.getState(), "streaming");

    // Teardown
    ctrl.stop();
    assert.equal(tracks[1].stopped, true);
    assert.equal(ctrl.getState(), "stopped");
  });

  it("reconnects with bounded exponential backoff and a fresh ticket each time", async () => {
    assert.equal(computeReconnectDelayMs(1, 1000, 16000), 1000);
    assert.equal(computeReconnectDelayMs(2, 1000, 16000), 2000);
    assert.equal(computeReconnectDelayMs(3, 1000, 16000), 4000);
    assert.equal(computeReconnectDelayMs(6, 1000, 16000), 16000);

    const delays: number[] = [];
    const pendingFns: Array<() => void> = [];
    const ticketsIssued: string[] = [];
    const sockets: Array<WebSocketLike & { sent: Array<string | Uint8Array> }> = [];
    let ticketCalls = 0;

    const ctrl = new RawAudioLegController({
      episodeId: 21,
      deps: {
        isEnabled: () => true,
        maxReconnectAttempts: 2,
        reconnectBaseMs: 1000,
        reconnectMaxMs: 4000,
        scheduleTimer: (fn, ms) => {
          delays.push(ms);
          pendingFns.push(fn);
          return delays.length as unknown as ReturnType<typeof setTimeout>;
        },
        cancelTimer: () => {},
        fetchTicket: async (): Promise<RawAudioTicketResult> => {
          const tk = `fresh-tk-${++ticketCalls}`;
          ticketsIssued.push(tk);
          return { ok: true, ticket: { url: "wss://relay.invalid/audio", ticket: tk } };
        },
        getUserMedia: async () => ({ getAudioTracks: () => [makeTrack()] }),
        selectEncoder: async (): Promise<RawAudioEncoder> => ({
          codec: "opus",
          async start() {},
          async stop() {},
        }),
        createSocket: () => {
          const ws = makeMockWs();
          sockets.push(ws);
          queueMicrotask(() => {
            ws.onopen?.();
            ws.onmessage?.({ data: JSON.stringify({ t: "ready" }) });
          });
          return ws;
        },
      },
    });

    await ctrl.probe();
    await ctrl.accept();
    assert.equal(ctrl.getState(), "streaming");
    assert.deepEqual(ticketsIssued, ["fresh-tk-1"]);

    // Simulate unexpected drop
    sockets[0].onclose?.({ code: 1006, reason: "drop" });
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(ctrl.getState(), "reconnecting");
    assert.deepEqual(delays, [1000]);

    // Trigger reconnect timer -> must fetch fresh-tk-2
    pendingFns.shift()?.();
    await new Promise((r) => setTimeout(r, 15));
    assert.deepEqual(ticketsIssued, ["fresh-tk-1", "fresh-tk-2"]);
    assert.equal(ctrl.getState(), "streaming");
    const hello2 = JSON.parse(String(sockets[1].sent[0]));
    assert.equal(hello2.ticket, "fresh-tk-2");

    ctrl.stop();
  });
});
