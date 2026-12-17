import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { setImmediate } from "node:timers";
import {
  LiveSender,
  clearAudioMix,
  getLivePanelControls,
  normalizeSpeakerUids,
  syncAudioMix,
  type AudioContextLike,
  type AudioNodeLike,
  type AudioStreamLike,
  type AudioTrackLike,
  type LiveRecorderChunkLike,
  type LiveRecorderLike,
  type LiveStatus,
  type LiveWebSocketLike,
} from "./cast-live.ts";

interface MockSocket extends LiveWebSocketLike {
  url: string;
  sent: Array<string | ArrayBuffer | ArrayBufferView>;
  closedWith: Array<{ code?: number; reason?: string }>;
}

interface MockRecorder extends LiveRecorderLike {
  startedWith: number[];
  stopCalls: number;
  emitChunk(chunk: LiveRecorderChunkLike): void;
  finishStop(): void;
}

function makeMockSocket(url: string): MockSocket {
  const ws: MockSocket = {
    url,
    readyState: 1,
    bufferedAmount: 0,
    binaryType: "",
    onopen: null,
    onmessage: null,
    onerror: null,
    onclose: null,
    sent: [],
    closedWith: [],
    send(data) {
      this.sent.push(data);
    },
    close(code?: number, reason?: string) {
      this.closedWith.push({ code, reason });
      this.readyState = 3;
      this.onclose?.({ code, reason });
    },
  };
  return ws;
}

function makeMockRecorder(): MockRecorder {
  const mr: MockRecorder = {
    state: "inactive",
    ondataavailable: null,
    onerror: null,
    onstop: null,
    startedWith: [],
    stopCalls: 0,
    start(timeslice?: number) {
      this.state = "recording";
      this.startedWith.push(timeslice ?? 0);
    },
    stop() {
      this.stopCalls += 1;
      this.state = "inactive";
    },
    emitChunk(chunk: LiveRecorderChunkLike) {
      this.ondataavailable?.({ data: chunk });
    },
    finishStop() {
      this.state = "inactive";
      this.onstop?.();
    },
  };
  return mr;
}

function deferred<T>() {
  let resolve!: (v: T) => void;
  let reject!: (e: unknown) => void;
  const promise = new Promise<T>((res, rej) => {
    resolve = res;
    reject = rej;
  });
  return { promise, resolve, reject };
}

function bytesOf(data: string | ArrayBuffer | ArrayBufferView): number[] {
  if (data instanceof ArrayBuffer) return Array.from(new Uint8Array(data));
  if (ArrayBuffer.isView(data)) return Array.from(new Uint8Array(data.buffer, data.byteOffset, data.byteLength));
  throw new Error("Expected binary payload");
}

function makeFakeTimers() {
  let nextId = 1;
  const timeouts = new Map<number, { fn: () => void; ms: number }>();
  const intervals = new Map<number, { fn: () => void; ms: number }>();
  return {
    timeouts,
    intervals,
    setTimeoutFn: (fn: () => void, ms: number) => {
      const id = nextId++;
      timeouts.set(id, { fn, ms });
      return id;
    },
    clearTimeoutFn: (id: number) => {
      timeouts.delete(id);
    },
    setIntervalFn: (fn: () => void, ms: number) => {
      const id = nextId++;
      intervals.set(id, { fn, ms });
      return id;
    },
    clearIntervalFn: (id: number) => {
      intervals.delete(id);
    },
  };
}

describe("LiveSender FIFO WebM chunk serialization & stop flush", () => {
  it("delivers chunks strictly in FIFO order even when a later chunk resolves first", async () => {
    const sockets: MockSocket[] = [];
    const recorders: MockRecorder[] = [];
    const timers = makeFakeTimers();
    const statuses: LiveStatus[] = [];

    const sender = new LiveSender((s) => statuses.push(s), undefined, {
      createSocket: (url) => {
        const ws = makeMockSocket(url);
        sockets.push(ws);
        return ws;
      },
      createRecorder: () => {
        const mr = makeMockRecorder();
        recorders.push(mr);
        return mr;
      },
      pickMime: () => "video/webm;codecs=vp8,opus",
      ...timers,
    });

    const p = sender.start({} as MediaStream, "wss://relay.invalid/live", "ticket-1");
    const ws = sockets[0];
    ws.onopen?.();
    ws.onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p;

    const mr = recorders[0];
    const c1 = deferred<ArrayBuffer>();
    const c2 = deferred<ArrayBuffer>();
    const c3 = deferred<ArrayBuffer>();

    mr.emitChunk({ size: 3, arrayBuffer: () => c1.promise });
    mr.emitChunk({ size: 3, arrayBuffer: () => c2.promise });
    mr.emitChunk({ size: 3, arrayBuffer: () => c3.promise });

    // Resolve chunk 2 and chunk 3 before chunk 1 (simulating slow keyframe Blob read).
    c2.resolve(new Uint8Array([2, 2, 2]).buffer);
    c3.resolve(new Uint8Array([3, 3, 3]).buffer);
    await new Promise<void>((r) => setImmediate(r));

    // Only the initial hello should have been sent so far — chunk 2 must wait for chunk 1.
    assert.equal(ws.sent.length, 1);

    c1.resolve(new Uint8Array([1, 1, 1]).buffer);
    await new Promise<void>((r) => setImmediate(r));

    assert.equal(ws.sent.length, 4);
    assert.deepEqual(bytesOf(ws.sent[1]), [1, 1, 1]);
    assert.deepEqual(bytesOf(ws.sent[2]), [2, 2, 2]);
    assert.deepEqual(bytesOf(ws.sent[3]), [3, 3, 3]);
  });

  it("re-checks ws.readyState after await and skips sending to a closed socket", async () => {
    const sockets: MockSocket[] = [];
    const recorders: MockRecorder[] = [];
    const timers = makeFakeTimers();

    const sender = new LiveSender(() => undefined, undefined, {
      createSocket: (url) => {
        const ws = makeMockSocket(url);
        sockets.push(ws);
        return ws;
      },
      createRecorder: () => {
        const mr = makeMockRecorder();
        recorders.push(mr);
        return mr;
      },
      pickMime: () => "video/webm;codecs=vp8,opus",
      ...timers,
    });

    const p = sender.start({} as MediaStream, "wss://relay.invalid/live", "ticket-1", { autoReconnect: false });
    const ws = sockets[0];
    ws.onopen?.();
    ws.onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p;

    const c1 = deferred<ArrayBuffer>();
    recorders[0].emitChunk({ size: 2, arrayBuffer: () => c1.promise });

    // Socket closes while arrayBuffer() is in flight.
    ws.readyState = 3;
    c1.resolve(new Uint8Array([9, 9]).buffer);
    await new Promise<void>((r) => setImmediate(r));

    assert.equal(ws.sent.length, 1); // only hello
  });

  it("awaits in-flight chunk flush and final mr.stop() chunk before closing ws in stop()", async () => {
    const sockets: MockSocket[] = [];
    const recorders: MockRecorder[] = [];
    const timers = makeFakeTimers();

    const sender = new LiveSender(() => undefined, undefined, {
      createSocket: (url) => {
        const ws = makeMockSocket(url);
        sockets.push(ws);
        return ws;
      },
      createRecorder: () => {
        const mr = makeMockRecorder();
        recorders.push(mr);
        return mr;
      },
      pickMime: () => "video/webm;codecs=vp8,opus",
      ...timers,
    });

    const p = sender.start({} as MediaStream, "wss://relay.invalid/live", "ticket-1");
    const ws = sockets[0];
    ws.onopen?.();
    ws.onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p;

    const mr = recorders[0];
    const inFlight = deferred<ArrayBuffer>();
    const finalChunk = deferred<ArrayBuffer>();
    mr.emitChunk({ size: 2, arrayBuffer: () => inFlight.promise });

    const stopPromise = sender.stop();
    // Simulate MediaRecorder emitting a final chunk right before onstop.
    mr.emitChunk({ size: 2, arrayBuffer: () => finalChunk.promise });
    mr.finishStop();

    await Promise.resolve();
    assert.equal(ws.closedWith.length, 0);

    inFlight.resolve(new Uint8Array([4, 5]).buffer);
    finalChunk.resolve(new Uint8Array([6, 7]).buffer);
    await stopPromise;

    assert.equal(ws.sent.length, 3);
    assert.deepEqual(bytesOf(ws.sent[1]), [4, 5]);
    assert.deepEqual(bytesOf(ws.sent[2]), [6, 7]);
    assert.deepEqual(ws.closedWith, [{ code: 1000, reason: "end" }]);
    assert.equal(sender.phase, "idle");
  });

  it("keeps stop(true) silent without invoking onStatus", async () => {
    const sockets: MockSocket[] = [];
    const recorders: MockRecorder[] = [];
    const timers = makeFakeTimers();
    const statuses: LiveStatus[] = [];

    const sender = new LiveSender((s) => statuses.push(s), undefined, {
      createSocket: (url) => {
        const ws = makeMockSocket(url);
        sockets.push(ws);
        return ws;
      },
      createRecorder: () => {
        const mr = makeMockRecorder();
        recorders.push(mr);
        return mr;
      },
      pickMime: () => "video/webm;codecs=vp8,opus",
      ...timers,
    });

    const p = sender.start({} as MediaStream, "wss://relay.invalid/live", "ticket-1");
    sockets[0].onopen?.();
    sockets[0].onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p;

    statuses.length = 0;
    const stopPromise = sender.stop(true);
    assert.equal(sender.phase, "stopping");
    assert.equal(statuses.length, 0);

    recorders[0].finishStop();
    await stopPromise;
    assert.equal(statuses.length, 0);

    // Calling stop(true) again when already idle/stopped stays silent too.
    await sender.stop(true);
    assert.equal(statuses.length, 0);
  });

  it("detaches ondataavailable, onerror, and onstop from MediaRecorder in teardownTransport()", async () => {
    const sockets: MockSocket[] = [];
    const recorders: MockRecorder[] = [];
    const timers = makeFakeTimers();

    const sender = new LiveSender(() => undefined, undefined, {
      createSocket: (url) => {
        const ws = makeMockSocket(url);
        sockets.push(ws);
        return ws;
      },
      createRecorder: () => {
        const mr = makeMockRecorder();
        recorders.push(mr);
        return mr;
      },
      pickMime: () => "video/webm;codecs=vp8,opus",
      ...timers,
    });

    const p1 = sender.start({} as MediaStream, "wss://relay.invalid/live", "ticket-1", { autoReconnect: false });
    sockets[0].onopen?.();
    sockets[0].onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p1;

    const mr1 = recorders[0];
    mr1.onstop = () => undefined;
    assert.notEqual(mr1.ondataavailable, null);
    assert.notEqual(mr1.onerror, null);
    assert.notEqual(mr1.onstop, null);

    // Unexpected close triggers teardownTransport() while recorder is still recording.
    sockets[0].onclose?.({ code: 1000, reason: "replaced" });
    assert.equal(mr1.ondataavailable, null);
    assert.equal(mr1.onerror, null);
    assert.equal(mr1.onstop, null);
    assert.equal(mr1.stopCalls, 1);

    // Also detach all three handlers when recorder is already inactive on error.
    const p2 = sender.start({} as MediaStream, "wss://relay.invalid/live", "ticket-2", { autoReconnect: false });
    sockets[1].onopen?.();
    sockets[1].onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p2;

    const mr2 = recorders[1];
    mr2.onstop = () => undefined;
    mr2.state = "inactive";
    mr2.onerror?.();
    assert.equal(mr2.ondataavailable, null);
    assert.equal(mr2.onerror, null);
    assert.equal(mr2.onstop, null);
    assert.equal(mr2.stopCalls, 0);
  });
});

describe("LiveSender auto-reconnect & speaker updates", () => {
  it("auto-reconnects with exponential backoff, restarts MediaRecorder, and refreshes expired tickets", async () => {
    const sockets: MockSocket[] = [];
    const recorders: MockRecorder[] = [];
    const timers = makeFakeTimers();
    const statuses: LiveStatus[] = [];
    let nowMs = 1_000_000;
    let refreshCalls = 0;

    const sender = new LiveSender((s) => statuses.push(s), undefined, {
      createSocket: (url) => {
        const ws = makeMockSocket(url);
        sockets.push(ws);
        return ws;
      },
      createRecorder: () => {
        const mr = makeMockRecorder();
        recorders.push(mr);
        return mr;
      },
      pickMime: () => "video/webm;codecs=vp8,opus",
      now: () => nowMs,
      ...timers,
    });

    const p = sender.start({} as MediaStream, "wss://relay.invalid/live", "ticket-1", {
      expectedSpeakerUids: [42, 7, 42],
      ticketMaxAgeMs: 60_000,
      reconnectBaseMs: 500,
      reconnectMaxMs: 4000,
      maxReconnectAttempts: 3,
      refreshTicket: async () => {
        refreshCalls += 1;
        return { url: "wss://relay.invalid/live", ticket: `ticket-fresh-${refreshCalls}` };
      },
    });

    const ws1 = sockets[0];
    ws1.onopen?.();
    const hello1 = JSON.parse(String(ws1.sent[0]));
    assert.deepEqual(hello1.expected_speaker_uids, [7, 42]);
    assert.equal(hello1.ticket, "ticket-1");

    ws1.onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p;
    assert.equal(recorders.length, 1);

    // Dynamic speaker update mid-broadcast.
    assert.equal(sender.setExpectedSpeakers([42, 7]), false); // unchanged
    assert.equal(sender.setExpectedSpeakers([42, 7, 99]), true);
    const speakersMsg = JSON.parse(String(ws1.sent[1]));
    assert.deepEqual(speakersMsg, { t: "speakers", expected_speaker_uids: [7, 42, 99] });

    // Unexpected drop while ticket is still fresh -> schedules backoff 500 ms and reuses ticket-1.
    ws1.onclose?.({ code: 1006, reason: "" });
    assert.equal(sender.phase, "reconnecting");
    const firstRetry = Array.from(timers.timeouts.values())[0];
    assert.equal(firstRetry.ms, 500);
    firstRetry.fn();
    await new Promise<void>((r) => setImmediate(r));

    assert.equal(refreshCalls, 0);
    assert.equal(sockets.length, 2);
    const ws2 = sockets[1];
    ws2.onopen?.();
    const hello2 = JSON.parse(String(ws2.sent[0]));
    assert.equal(hello2.ticket, "ticket-1");
    assert.deepEqual(hello2.expected_speaker_uids, [7, 42, 99]);

    // Second socket fails handshake -> schedules backoff 1000 ms; advance clock past ticketMaxAgeMs so ticket refreshes.
    nowMs += 120_000;
    ws2.onclose?.({ code: 1006, reason: "" });
    const secondRetry = Array.from(timers.timeouts.values()).find((t) => t.ms === 1000);
    assert.ok(secondRetry, "expected 1000 ms exponential backoff retry");
    secondRetry.fn();
    await new Promise<void>((r) => setImmediate(r));

    assert.equal(refreshCalls, 1);
    assert.equal(sockets.length, 3);
    const ws3 = sockets[2];
    ws3.onopen?.();
    const hello3 = JSON.parse(String(ws3.sent[0]));
    assert.equal(hello3.ticket, "ticket-fresh-1");
    ws3.onmessage?.({ data: JSON.stringify({ t: "ready" }) });

    assert.equal(sender.phase, "streaming");
    assert.equal(recorders.length, 2); // fresh MediaRecorder started for new WebM header
  });

  it("does not auto-reconnect when the relay closes with reason replaced", async () => {
    const sockets: MockSocket[] = [];
    const timers = makeFakeTimers();

    const sender = new LiveSender(() => undefined, undefined, {
      createSocket: (url) => {
        const ws = makeMockSocket(url);
        sockets.push(ws);
        return ws;
      },
      createRecorder: () => makeMockRecorder(),
      pickMime: () => "video/webm;codecs=vp8,opus",
      ...timers,
    });

    const p = sender.start({} as MediaStream, "wss://relay.invalid/live", "ticket-1");
    sockets[0].onopen?.();
    sockets[0].onmessage?.({ data: JSON.stringify({ t: "ready" }) });
    await p;

    sockets[0].onclose?.({ code: 1000, reason: "replaced" });
    assert.equal(sender.phase, "error");
    assert.equal(timers.timeouts.size, 0);
  });
});

describe("getLivePanelControls, normalizeSpeakerUids, and syncAudioMix", () => {
  it("keeps Reconnect stream visible whenever YouTube is live or starting and not currently streaming", () => {
    const droppedWhileLive = getLivePanelControls({
      ytState: "live",
      sendPhase: "error",
      busy: "",
      connected: true,
    });
    assert.equal(droppedWhileLive.showStartButton, true);
    assert.equal(droppedWhileLive.startLabel, "Reconnect stream");
    assert.equal(droppedWhileLive.startDisabled, false);
    assert.equal(droppedWhileLive.showEndButton, true);
    assert.equal(droppedWhileLive.showPrivacy, false);

    const healthyLive = getLivePanelControls({
      ytState: "live",
      sendPhase: "streaming",
      busy: "",
      connected: true,
    });
    assert.equal(healthyLive.showStartButton, false);
    assert.equal(healthyLive.showEndButton, true);

    const completed = getLivePanelControls({
      ytState: "complete",
      sendPhase: "idle",
      busy: "",
      connected: true,
    });
    assert.equal(completed.showStartButton, false);
    assert.equal(completed.showEndButton, false);
  });

  it("normalizes speaker UIDs by filtering invalid values, deduping, and sorting", () => {
    assert.deepEqual(normalizeSpeakerUids([12, 0, -3, 5, 12, Number.NaN, 8.9]), [5, 8, 12]);
    assert.deepEqual(normalizeSpeakerUids(undefined), []);
  });

  it("disconnects and prunes ended or removed tracks in syncAudioMix and clearAudioMix", () => {
    const created: Array<{ id: string; connected: number; disconnected: number }> = [];
    const ctx: AudioContextLike = {
      createMediaStreamSource(stream: MediaStream): AudioNodeLike {
        const id = (stream as unknown as { trackId: string }).trackId;
        const rec = { id, connected: 0, disconnected: 0 };
        created.push(rec);
        return {
          connect() {
            rec.connected += 1;
            return this;
          },
          disconnect() {
            rec.disconnected += 1;
          },
        };
      },
    };
    const dest: AudioNodeLike = { connect() { return this; }, disconnect() {} };
    const wrap = (tr: AudioTrackLike) => ({ trackId: tr.id } as unknown as MediaStream);
    const mixed = new Map<string, AudioNodeLike>();

    const t1: AudioTrackLike = { id: "mic-1", readyState: "live" };
    const t2: AudioTrackLike = { id: "peer-1", readyState: "live" };
    const s1: AudioStreamLike = { getAudioTracks: () => [t1] };
    const s2: AudioStreamLike = { getAudioTracks: () => [t2] };

    syncAudioMix(ctx, dest, [s1, s2], mixed, wrap);
    assert.deepEqual(Array.from(mixed.keys()), ["mic-1", "peer-1"]);
    assert.equal(created.length, 2);

    // Calling again with same tracks must not double-connect.
    syncAudioMix(ctx, dest, [s1, s2], mixed, wrap);
    assert.equal(created.length, 2);

    // Mic replaced + peer track ended.
    t2.readyState = "ended";
    const t3: AudioTrackLike = { id: "mic-2", readyState: "live" };
    const s1Replaced: AudioStreamLike = { getAudioTracks: () => [t3] };
    syncAudioMix(ctx, dest, [s1Replaced, s2], mixed, wrap);

    assert.deepEqual(Array.from(mixed.keys()), ["mic-2"]);
    assert.equal(created[0].disconnected, 1); // mic-1 disconnected
    assert.equal(created[1].disconnected, 1); // peer-1 disconnected
    assert.equal(created[2].connected, 1); // mic-2 connected

    clearAudioMix(mixed);
    assert.equal(mixed.size, 0);
    assert.equal(created[2].disconnected, 1);
  });
});
