import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { describe, it } from "node:test";
import {
  createEdgeAudioPipeline,
  DEFAULT_EDGE_AUDIO_MODE,
  EDGE_FRAME_BUDGET_MS,
  EDGE_OVERRUN_WINDOW_MS,
  EDGE_WASM_SHA256,
  getEdgeAudioMode,
  getRawLegMode,
  parseEdgeAudioMode,
  persistEdgeAudioMode,
  registerEdgeHandle,
  setEdgeAudioMode,
  setRawLegMode,
  setStreamMicEnabled,
  type AudioContextLike,
  type TrackControlLike,
  type WorkletNodeLike,
} from "./edge-audio.ts";
import { edgeEnhancerLatencyMs, micConstraints } from "./webrtc-audio.ts";

function makeTrack(id = "src"): TrackControlLike & { applied: MediaTrackConstraints[]; stopped: boolean } {
  const applied: MediaTrackConstraints[] = [];
  return {
    id,
    enabled: true,
    readyState: "live",
    stopped: false,
    applied,
    async applyConstraints(c) { applied.push(c); },
    stop() { this.stopped = true; this.readyState = "ended"; },
  };
}

function makeMemoryStorage(): Storage {
  const map = new Map<string, string>();
  return {
    get length() { return map.size; },
    clear() { map.clear(); },
    getItem(k: string) { return map.has(k) ? map.get(k)! : null; },
    key(i: number) { return [...map.keys()][i] ?? null; },
    removeItem(k: string) { map.delete(k); },
    setItem(k: string, v: string) { map.set(k, String(v)); },
  };
}

describe("micConstraints & edgeEnhancerLatencyMs", () => {
  it("disables native NS only when edgeEnhancer is true while preserving AEC3", () => {
    const native = micConstraints(true);
    assert.equal(native.echoCancellation, true);
    assert.equal(native.noiseSuppression, true);
    assert.equal(native.autoGainControl, false);

    const edge = micConstraints(true, { edgeEnhancer: true });
    assert.equal(edge.echoCancellation, true);
    assert.equal(edge.noiseSuppression, false);
    assert.equal(edge.autoGainControl, false);
  });

  it("reports expected algorithmic latency per mode", () => {
    assert.equal(edgeEnhancerLatencyMs("off"), 0);
    assert.equal(edgeEnhancerLatencyMs("rnnoise"), 13);
    assert.equal(edgeEnhancerLatencyMs("auto"), 13);
    assert.equal(edgeEnhancerLatencyMs("dfn3"), 40);
  });
});

describe("edge audio mode defaults, migration, and persistence", () => {
  it("defaults to rnnoise when nothing is stored, while preserving explicit off", () => {
    assert.equal(DEFAULT_EDGE_AUDIO_MODE, "rnnoise");
    assert.equal(parseEdgeAudioMode(null), "rnnoise");
    assert.equal(parseEdgeAudioMode(undefined), "rnnoise");
    assert.equal(parseEdgeAudioMode(""), "rnnoise");
    assert.equal(parseEdgeAudioMode("off"), "off");
    assert.equal(parseEdgeAudioMode("auto"), "auto");
    assert.equal(parseEdgeAudioMode("rnnoise"), "rnnoise");

    const prevStorage = (globalThis as { localStorage?: Storage }).localStorage;
    try {
      const store = makeMemoryStorage();
      (globalThis as { localStorage?: Storage }).localStorage = store;
      setEdgeAudioMode(null);
      assert.equal(getEdgeAudioMode(), "rnnoise");

      // Explicit stored "off" survives migration
      store.setItem("arta.edgeAudioMode", "off");
      assert.equal(getEdgeAudioMode(), "off");

      // persistEdgeAudioMode writes to localStorage and survives override clear
      persistEdgeAudioMode("auto");
      assert.equal(store.getItem("arta.edgeAudioMode"), "auto");
      setEdgeAudioMode(null);
      assert.equal(getEdgeAudioMode(), "auto");

      persistEdgeAudioMode("off");
      assert.equal(store.getItem("arta.edgeAudioMode"), "off");
      setEdgeAudioMode(null);
      assert.equal(getEdgeAudioMode(), "off");
    } finally {
      setEdgeAudioMode(null);
      if (prevStorage === undefined) {
        delete (globalThis as { localStorage?: Storage }).localStorage;
      } else {
        (globalThis as { localStorage?: Storage }).localStorage = prevStorage;
      }
    }
  });

  it("exposes rawLegMode default aec and allows override", () => {
    setRawLegMode(null);
    assert.equal(getRawLegMode(), "aec");
    setRawLegMode("none");
    assert.equal(getRawLegMode(), "none");
    setRawLegMode(null);
  });
});

describe("createEdgeAudioPipeline", () => {
  it("returns source track untouched when mode is explicitly off", async () => {
    setEdgeAudioMode("off");
    try {
      const src = makeTrack();
      const h = await createEdgeAudioPipeline(src);
      assert.equal(h.outputTrack, src);
      assert.equal(h.getMetrics().activeMode, "off");
      assert.equal(h.getMetrics().algorithmicLatencyMs, 0);
    } finally {
      setEdgeAudioMode(null);
    }
  });

  it("routes through worklet, exposes raw tap, and mutes both legs together", async () => {
    const src = makeTrack("src");
    const outTrack = makeTrack("out");
    const rawTrack = makeTrack("raw");
    let destCalls = 0;
    let closed = false;
    const gainNode = { gain: { value: 1 }, connect() {} };
    const worklet: WorkletNodeLike = { port: { onmessage: null, postMessage() {} }, connect() {} };
    const ctx: AudioContextLike = {
      state: "running",
      async close() { closed = true; },
      audioWorklet: { async addModule() {} },
      createMediaStreamSource: () => ({ connect() {} }),
      createGain: () => gainNode,
      createMediaStreamDestination: () => ({
        connect() {},
        stream: { getAudioTracks: () => [destCalls++ === 0 ? rawTrack : outTrack] },
      }),
    };

    const h = await createEdgeAudioPipeline(src, {
      mode: "rnnoise",
      deps: {
        createContext: () => ctx,
        createWorkletNode: () => worklet,
        fetchWasm: async () => new ArrayBuffer(16),
        wrapTrack: (t) => t,
      },
    });
    registerEdgeHandle(h);
    assert.equal(h.outputTrack, outTrack);
    assert.equal(h.rawTapTrack, rawTrack);
    assert.equal(h.getMetrics().activeMode, "rnnoise");

    setStreamMicEnabled({ getAudioTracks: () => [h.outputTrack] }, false);
    assert.equal(src.enabled, false);
    assert.equal(outTrack.enabled, false);
    assert.equal(rawTrack.enabled, false);
    assert.equal(gainNode.gain.value, 0);

    await h.destroy();
    assert.equal(closed, true);
    assert.equal(src.stopped, true);
  });

  it("falls back to native NS when worklet fails to load", async () => {
    const src = makeTrack();
    const fallbacks: Array<{ reason: string; track: TrackControlLike }> = [];
    const h = await createEdgeAudioPipeline(src, {
      mode: "rnnoise",
      onFallback: (reason, track) => fallbacks.push({ reason, track }),
      deps: {
        createContext: () => ({
          async close() {},
          audioWorklet: { async addModule() { throw new Error("csp-blocked"); } },
          createMediaStreamSource: () => ({ connect() {} }),
          createGain: () => ({ gain: { value: 1 }, connect() {} }),
          createMediaStreamDestination: () => ({ connect() {}, stream: { getAudioTracks: () => [] } }),
        }),
        fetchWasm: async () => new ArrayBuffer(8),
      },
    });
    assert.equal(h.outputTrack, src);
    assert.equal(h.getMetrics().activeMode, "native-fallback");
    assert.equal(fallbacks[0]?.reason, "csp-blocked");
    assert.equal(fallbacks[0]?.track, src);
    assert.deepEqual(src.applied, [{ noiseSuppression: true }]);
  });

  it("SHOULD 2: swaps back to sourceTrack via onFallback and closes AudioContext on sustained CPU overrun", async () => {
    const src = makeTrack("src");
    const outTrack = makeTrack("out");
    const rawTrack = makeTrack("raw");
    let destCalls = 0;
    let ctxClosed = false;
    let t = 1000;
    const posted: unknown[] = [];
    const swappedTracks: TrackControlLike[] = [];
    let outStoppedDuringCallback = false;
    const worklet: WorkletNodeLike = {
      port: { onmessage: null, postMessage(m) { posted.push(m); } },
      connect() {},
    };
    const h = await createEdgeAudioPipeline(src, {
      mode: "rnnoise",
      onFallback: (_reason, track) => {
        swappedTracks.push(track);
        outStoppedDuringCallback = outTrack.stopped;
      },
      deps: {
        now: () => t,
        createContext: () => ({
          async close() { ctxClosed = true; },
          audioWorklet: { async addModule() {} },
          createMediaStreamSource: () => ({ connect() {} }),
          createGain: () => ({ gain: { value: 1 }, connect() {} }),
          createMediaStreamDestination: () => ({
            connect() {},
            stream: { getAudioTracks: () => [destCalls++ === 0 ? rawTrack : outTrack] },
          }),
        }),
        createWorkletNode: () => worklet,
        fetchWasm: async () => new ArrayBuffer(8),
        wrapTrack: (x) => x,
      },
    });
    assert.equal(h.outputTrack, outTrack);
    worklet.port.onmessage?.({ data: { t: "metrics", avgMs: EDGE_FRAME_BUDGET_MS + 1.5, maxMs: 9 } });
    assert.equal(h.getMetrics().activeMode, "rnnoise");
    t += EDGE_OVERRUN_WINDOW_MS + 50;
    worklet.port.onmessage?.({ data: { t: "metrics", avgMs: EDGE_FRAME_BUDGET_MS + 1.5, maxMs: 9 } });
    assert.equal(h.getMetrics().activeMode, "native-fallback");
    assert.equal(h.outputTrack, src);
    assert.equal(swappedTracks[0], src);
    assert.equal(outStoppedDuringCallback, false, "peer swap must run before old outputTrack stops");
    assert.equal(outTrack.stopped, true);
    assert.equal(ctxClosed, true);
    assert.deepEqual(posted[0], { t: "bypass", value: true });
    assert.deepEqual(posted[1], { t: "destroy" });
    assert.deepEqual(src.applied, [{ noiseSuppression: true }]);
  });

  it("SHOULD 7: verifies expectedSha256 and falls back on mismatch", async () => {
    assert.equal(EDGE_WASM_SHA256.length, 64);
    const payload = new Uint8Array([0x00, 0x61, 0x73, 0x6d, 1, 2, 3, 4]).buffer;
    const goodHash = createHash("sha256").update(Buffer.from(payload)).digest("hex");
    const badHash = "0".repeat(64);

    const makeCtx = () => ({
      state: "running",
      async close() {},
      audioWorklet: { async addModule() {} },
      createMediaStreamSource: () => ({ connect() {} }),
      createGain: () => ({ gain: { value: 1 }, connect() {} }),
      createMediaStreamDestination: () => ({ connect() {}, stream: { getAudioTracks: () => [makeTrack("out")] } }),
    });

    const okHandle = await createEdgeAudioPipeline(makeTrack("src-ok"), {
      mode: "rnnoise",
      expectedSha256: goodHash,
      deps: {
        createContext: makeCtx,
        createWorkletNode: () => ({ port: { onmessage: null, postMessage() {} }, connect() {} }),
        fetchWasm: async () => payload,
        wrapTrack: (x) => x,
      },
    });
    assert.equal(okHandle.getMetrics().activeMode, "rnnoise");

    const reasons: string[] = [];
    const badSrc = makeTrack("src-bad");
    const badHandle = await createEdgeAudioPipeline(badSrc, {
      mode: "rnnoise",
      expectedSha256: badHash,
      onFallback: (r) => reasons.push(r),
      deps: {
        createContext: makeCtx,
        createWorkletNode: () => ({ port: { onmessage: null, postMessage() {} }, connect() {} }),
        fetchWasm: async () => payload,
        wrapTrack: (x) => x,
      },
    });
    assert.equal(badHandle.outputTrack, badSrc);
    assert.equal(badHandle.getMetrics().activeMode, "native-fallback");
    assert.equal(reasons[0], "wasm-checksum-mismatch");
  });
});
