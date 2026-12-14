import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  createEdgeAudioPipeline,
  EDGE_FRAME_BUDGET_MS,
  EDGE_OVERRUN_WINDOW_MS,
  getEdgeAudioMode,
  setEdgeAudioMode,
  setStreamMicEnabled,
  registerEdgeHandle,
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
    assert.equal(edgeEnhancerLatencyMs("dfn3"), 40);
  });
});

describe("createEdgeAudioPipeline", () => {
  it("defaults to off and returns source track untouched", async () => {
    setEdgeAudioMode(null);
    assert.equal(getEdgeAudioMode(), "off");
    const src = makeTrack();
    const h = await createEdgeAudioPipeline(src);
    assert.equal(h.outputTrack, src);
    assert.equal(h.getMetrics().activeMode, "off");
    assert.equal(h.getMetrics().algorithmicLatencyMs, 0);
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
    const reasons: string[] = [];
    const h = await createEdgeAudioPipeline(src, {
      mode: "rnnoise",
      onFallback: (r) => reasons.push(r),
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
    assert.equal(reasons[0], "csp-blocked");
    assert.deepEqual(src.applied, [{ noiseSuppression: true }]);
  });

  it("falls back to native NS after sustained CPU overrun", async () => {
    const src = makeTrack();
    const outTrack = makeTrack("out");
    let t = 1000;
    const posted: unknown[] = [];
    const worklet: WorkletNodeLike = {
      port: { onmessage: null, postMessage(m) { posted.push(m); } },
      connect() {},
    };
    const h = await createEdgeAudioPipeline(src, {
      mode: "rnnoise",
      deps: {
        now: () => t,
        createContext: () => ({
          async close() {},
          audioWorklet: { async addModule() {} },
          createMediaStreamSource: () => ({ connect() {} }),
          createGain: () => ({ gain: { value: 1 }, connect() {} }),
          createMediaStreamDestination: () => ({ connect() {}, stream: { getAudioTracks: () => [outTrack] } }),
        }),
        createWorkletNode: () => worklet,
        fetchWasm: async () => new ArrayBuffer(8),
        wrapTrack: (x) => x,
      },
    });
    worklet.port.onmessage?.({ data: { t: "metrics", avgMs: EDGE_FRAME_BUDGET_MS + 1.5, maxMs: 9 } });
    assert.equal(h.getMetrics().activeMode, "rnnoise");
    t += EDGE_OVERRUN_WINDOW_MS + 50;
    worklet.port.onmessage?.({ data: { t: "metrics", avgMs: EDGE_FRAME_BUDGET_MS + 1.5, maxMs: 9 } });
    assert.equal(h.getMetrics().activeMode, "native-fallback");
    assert.deepEqual(posted[0], { t: "bypass", value: true });
    assert.deepEqual(src.applied, [{ noiseSuppression: true }]);
  });
});
