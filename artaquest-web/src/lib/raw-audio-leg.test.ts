import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { registerEdgeHandle, setRawLegMode, type TrackControlLike } from "./edge-audio.ts";
import { applyEdgeFallbackToStream, replaceStreamAudioTrack } from "./edge-audio-stream.ts";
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

  it("retries once after nonce refresh on 403 rest_cookie_invalid_nonce and never retries cast_raw_audio_disabled", async () => {
    const seenNonces: string[] = [];
    let refreshCalls = 0;
    const retried = await fetchRawAudioTicket(55, {
      endpointUrl: "/wp-json/aq/v1/artacast/live/audio-ticket",
      nonce: "stale-nonce",
      refreshNonce: async () => {
        refreshCalls++;
        return "fresh-nonce";
      },
      fetchFn: async (_u, init) => {
        seenNonces.push(init.headers["X-WP-Nonce"] ?? "");
        if (seenNonces.length === 1) {
          return {
            ok: false,
            status: 403,
            async json() { return { code: "rest_cookie_invalid_nonce", message: "Cookie check failed" }; },
          };
        }
        return {
          ok: true,
          status: 200,
          async json() { return { url: "wss://relay.invalid/audio", ticket: "tk-fresh", role: "host" }; },
        };
      },
    });
    assert.equal(retried.ok, true);
    if (retried.ok) assert.equal(retried.ticket.ticket, "tk-fresh");
    assert.equal(refreshCalls, 1);
    assert.deepEqual(seenNonces, ["stale-nonce", "fresh-nonce"]);

    // A second 403 rest_cookie_invalid_nonce must not loop beyond a single retry.
    let loopFetchCalls = 0;
    let loopRefreshCalls = 0;
    const stillForbidden = await fetchRawAudioTicket(55, {
      endpointUrl: "/wp-json/aq/v1/artacast/live/audio-ticket",
      nonce: "stale-nonce",
      refreshNonce: async () => {
        loopRefreshCalls++;
        return "still-bad";
      },
      fetchFn: async () => {
        loopFetchCalls++;
        return {
          ok: false,
          status: 403,
          async json() { return { code: "rest_cookie_invalid_nonce" }; },
        };
      },
    });
    assert.equal(stillForbidden.ok, false);
    if (!stillForbidden.ok) assert.equal(stillForbidden.kind, "forbidden");
    assert.equal(loopFetchCalls, 2);
    assert.equal(loopRefreshCalls, 1);

    // 403 cast_raw_audio_disabled must NOT refresh nonce or retry, and stays "disabled".
    let disabledFetchCalls = 0;
    let disabledRefreshCalls = 0;
    const disabled = await fetchRawAudioTicket(55, {
      endpointUrl: "/wp-json/aq/v1/artacast/live/audio-ticket",
      nonce: "valid-nonce",
      refreshNonce: async () => {
        disabledRefreshCalls++;
        return "unused";
      },
      fetchFn: async () => {
        disabledFetchCalls++;
        return {
          ok: false,
          status: 403,
          async json() { return { code: "cast_raw_audio_disabled", message: "Disabled" }; },
        };
      },
    });
    assert.equal(disabled.ok, false);
    if (!disabled.ok) assert.equal(disabled.kind, "disabled");
    assert.equal(disabledFetchCalls, 1);
    assert.equal(disabledRefreshCalls, 0);

    // deps.postTicket (api.ts castLiveAudioTicketResponse path) forwards episodeId and classifies responses.
    const seenIds: number[] = [];
    const viaApi = await fetchRawAudioTicket(88, {
      postTicket: async (id) => {
        seenIds.push(id);
        return {
          ok: true,
          status: 200,
          async json() { return { url: "wss://relay.invalid/audio", ticket: "tk-api", role: "guest" }; },
        };
      },
    });
    assert.deepEqual(seenIds, [88]);
    assert.equal(viaApi.ok, true);
    if (viaApi.ok) assert.equal(viaApi.ticket.ticket, "tk-api");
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

  it("emits MediaRecorder webm-opus chunks in FIFO order when an earlier arrayBuffer() resolves slower", async () => {
    const track = makeTrack("t-fifo");
    const emitted: Array<{ bytes: number[]; offset: number }> = [];
    let t = 2000;
    let resolveFirst: (ab: ArrayBuffer) => void = () => {};
    const firstBufPromise = new Promise<ArrayBuffer>((res) => { resolveFirst = res; });

    class OutOfOrderBlobRecorder {
      state = "recording";
      ondataavailable: ((ev: { data: { size: number; arrayBuffer(): Promise<ArrayBuffer> } }) => void) | null = null;
      onerror: ((ev: { error?: Error }) => void) | null = null;
      static isTypeSupported(mime: string) { return mime === "audio/webm;codecs=opus"; }
      start() {
        t += 100;
        this.ondataavailable?.({
          data: { size: 2, arrayBuffer: () => firstBufPromise },
        });
        t += 100;
        this.ondataavailable?.({
          data: { size: 2, async arrayBuffer() { return new Uint8Array([0xbb, 0x02]).buffer; } },
        });
      }
      stop() { this.state = "inactive"; }
    }

    const enc = await selectRawAudioEncoder(track, {
      AudioEncoderCtor: null,
      MediaStreamTrackProcessorCtor: null,
      MediaRecorderCtor: OutOfOrderBlobRecorder,
      wrapTrack: (x) => x,
      now: () => t,
    });
    assert.ok(enc);
    assert.equal(enc.codec, "webm-opus");
    await enc.start((p, off) => emitted.push({ bytes: [...p], offset: off }), () => {});
    await new Promise((r) => setTimeout(r, 10));
    // Chunk 1 resolved immediately, but must wait behind chunk 0.
    assert.deepEqual(emitted, []);

    resolveFirst(new Uint8Array([0xaa, 0x01]).buffer);
    await new Promise((r) => setTimeout(r, 10));
    assert.deepEqual(emitted, [
      { bytes: [0xaa, 0x01], offset: 4800 },
      { bytes: [0xbb, 0x02], offset: 9600 },
    ]);
    await enc.stop();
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

    // Rebinding to the already-active mic is a no-op (no teardown or extra ticket)
    await ctrl.switchDevice("mic-a");
    assert.equal(tracks[0].stopped, false);
    assert.equal(tracks.length, 1);
    assert.equal(ticketNum, 1);
    assert.equal(ctrl.getState(), "streaming");

    // Device switch re-captures on new mic with fresh ticket
    await ctrl.switchDevice("mic-b");
    assert.equal(tracks[0].stopped, true);
    assert.equal(tracks.length, 2);
    assert.deepEqual(seenDeviceIds, [{ ideal: "mic-a" }, { ideal: "mic-b" }]);
    assert.equal(ticketNum, 2);
    assert.equal(ctrl.getState(), "streaming");

    // Switching back to default ("") rebinds once, and repeating "" is a no-op
    await ctrl.switchDevice("");
    assert.equal(tracks[1].stopped, true);
    assert.equal(tracks.length, 3);
    assert.deepEqual(seenDeviceIds, [{ ideal: "mic-a" }, { ideal: "mic-b" }, undefined]);
    assert.equal(ticketNum, 3);
    await ctrl.switchDevice("");
    assert.equal(tracks[2].stopped, false);
    assert.equal(tracks.length, 3);
    assert.equal(ticketNum, 3);

    // Teardown
    ctrl.stop();
    assert.equal(tracks[2].stopped, true);
    assert.equal(ctrl.getState(), "stopped");
  });

  it("normalizes empty constructor deviceId so switchDevice('') and switchDevice(undefined) are no-ops", async () => {
    const tracks: Array<TrackControlLike & { stopped: boolean }> = [];
    const seenDeviceIds: Array<unknown> = [];
    let ticketNum = 0;

    const ctrl = new RawAudioLegController({
      episodeId: 13,
      deviceId: "",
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
          const t = makeTrack(`raw-empty-${tracks.length + 1}`);
          tracks.push(t);
          return { getAudioTracks: () => [t] };
        },
        selectEncoder: async (): Promise<RawAudioEncoder> => ({
          codec: "opus",
          async start() {},
          async stop() {},
        }),
        createSocket: () => {
          const ws = makeMockWs();
          queueMicrotask(() => {
            ws.onopen?.();
            ws.onmessage?.({ data: JSON.stringify({ t: "ready", backend: "df3", role: "guest" }) });
          });
          return ws;
        },
      },
    });

    await ctrl.probe();
    await ctrl.accept();
    assert.equal(ctrl.getState(), "streaming");
    assert.equal(tracks.length, 1);
    assert.equal(ticketNum, 1);
    assert.deepEqual(seenDeviceIds, [undefined]);

    // Both "" and undefined must be no-ops (no teardown, no extra ticket)
    await ctrl.switchDevice("");
    await ctrl.switchDevice(undefined);
    assert.equal(tracks[0].stopped, false);
    assert.equal(tracks.length, 1);
    assert.equal(ticketNum, 1);
    assert.equal(ctrl.getState(), "streaming");

    // Switching to an explicit device still rebinds once
    await ctrl.switchDevice("mic-b");
    assert.equal(tracks[0].stopped, true);
    assert.equal(tracks.length, 2);
    assert.equal(ticketNum, 2);
    assert.deepEqual(seenDeviceIds, [undefined, { ideal: "mic-b" }]);
    assert.equal(ctrl.getState(), "streaming");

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

  it("counts a single reconnect attempt when onerror is followed by onclose", async () => {
    const delays: number[] = [];
    const sockets: Array<WebSocketLike & { sent: Array<string | Uint8Array> }> = [];

    const ctrl = new RawAudioLegController({
      episodeId: 22,
      deps: {
        isEnabled: () => true,
        maxReconnectAttempts: 3,
        reconnectBaseMs: 1000,
        reconnectMaxMs: 8000,
        scheduleTimer: (_fn, ms) => {
          delays.push(ms);
          return delays.length as unknown as ReturnType<typeof setTimeout>;
        },
        cancelTimer: () => {},
        fetchTicket: async () => ({
          ok: true,
          ticket: { url: "wss://relay.invalid/audio", ticket: "tk-dedup" },
        }),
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

    // Browser WebSockets commonly fire onerror immediately before onclose on network loss.
    sockets[0].onerror?.();
    sockets[0].onclose?.({ code: 1006, reason: "network-drop" });
    await new Promise((r) => setTimeout(r, 10));

    assert.equal(ctrl.getState(), "reconnecting");
    assert.equal(ctrl.getReconnectAttempts(), 1);
    assert.deepEqual(delays, [1000]);

    ctrl.stop();
  });
});

describe("edge-audio stream fallback & track swap (RoomCall helpers)", () => {
  function makeMockStream(initial: Array<TrackControlLike & { stopped: boolean }>) {
    const tracks = [...initial];
    return {
      getAudioTracks: () => [...tracks],
      addTrack(t: TrackControlLike & { stopped: boolean }) {
        if (!tracks.includes(t)) tracks.push(t);
      },
      removeTrack(t: TrackControlLike & { stopped: boolean }) {
        const idx = tracks.indexOf(t);
        if (idx >= 0) tracks.splice(idx, 1);
      },
    };
  }

  it("ignores init-time fallback for a new track and releases only the old track on swap", async () => {
    const oldSource = makeTrack("old-src");
    const oldOutput = makeTrack("old-out");
    let oldDestroyed = false;
    registerEdgeHandle({
      sourceTrack: oldSource,
      outputTrack: oldOutput,
      setMuted(m: boolean) { oldSource.enabled = !m; },
      async destroy() { oldDestroyed = true; oldOutput.stop(); oldSource.stop(); },
    } as unknown as Parameters<typeof registerEdgeHandle>[0]);

    const stream = makeMockStream([oldOutput]);
    const newSource = makeTrack("new-src");

    // Init-time fallback fires during openDevice before newSource is installed in stream.
    const mutated = applyEdgeFallbackToStream(stream, newSource, true);
    assert.equal(mutated, false);
    assert.deepEqual(stream.getAudioTracks(), [oldOutput]);
    assert.equal(newSource.stopped, false);

    // Caller (changeEdgeMode / switchDevice) then swaps in newSource and releases old tracks.
    replaceStreamAudioTrack(stream, newSource);
    await new Promise((r) => setTimeout(r, 0));

    assert.equal(oldDestroyed, true);
    assert.equal(oldOutput.stopped, true);
    assert.equal(oldSource.stopped, true);
    assert.equal(newSource.stopped, false);
    assert.deepEqual(stream.getAudioTracks(), [newSource]);
  });

  it("applies runtime fallback for the active handle and keeps the source track live on swap", () => {
    const activeSource = makeTrack("act-src");
    const activeOutput = makeTrack("act-out");
    registerEdgeHandle({
      sourceTrack: activeSource,
      outputTrack: activeOutput,
      setMuted(m: boolean) { activeSource.enabled = !m; },
      async destroy() { activeOutput.stop(); activeSource.stop(); },
    } as unknown as Parameters<typeof registerEdgeHandle>[0]);

    const stream = makeMockStream([activeOutput]);
    const mutated = applyEdgeFallbackToStream(stream, activeSource, false);
    assert.equal(mutated, true);
    assert.deepEqual(stream.getAudioTracks(), [activeSource]);
    assert.equal(activeSource.enabled, false);
    assert.equal(activeSource.stopped, false);

    // Calling replaceStreamAudioTrack when activeSource is already in stream must not stop or duplicate it.
    replaceStreamAudioTrack(stream, activeSource);
    assert.equal(activeSource.stopped, false);
    assert.deepEqual(stream.getAudioTracks(), [activeSource]);
  });
});
