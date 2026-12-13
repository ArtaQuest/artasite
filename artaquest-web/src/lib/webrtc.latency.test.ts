import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  AUDIO_CAPTURE_FIXED_MS,
  AUDIO_JITTER_BUDGET_MS,
  AUDIO_LATENCY_TARGET_MS,
  AUDIO_NETWORK_BUDGET_MS,
  AUDIO_PACKETIZE_FIXED_MS,
  AUDIO_PLAYOUT_FIXED_MS,
  computeAudioLatencyMs,
} from "./webrtc-audio.ts";

function makeStats(entries: Record<string, unknown>[]): Map<string, Record<string, unknown>> {
  const m = new Map<string, Record<string, unknown>>();
  entries.forEach((e, i) => m.set(`r${i}`, e));
  return m;
}

describe("computeAudioLatencyMs", () => {
  it("matches the documented golden vector and §3B budget (< 150 ms)", () => {
    const stats = makeStats([
      { type: "remote-inbound-rtp", kind: "audio", roundTripTime: 0.06 },
      { type: "inbound-rtp", kind: "audio", jitterBufferDelay: 2.0, jitterBufferEmittedCount: 100 },
    ]);
    const res = computeAudioLatencyMs(stats);
    assert.deepEqual(res, {
      totalMs: 90,
      networkMs: 30,
      jitterMs: 20,
      fixedMs: AUDIO_CAPTURE_FIXED_MS + AUDIO_PACKETIZE_FIXED_MS + AUDIO_PLAYOUT_FIXED_MS,
      degraded: false,
    });
    assert.ok(res.totalMs < AUDIO_LATENCY_TARGET_MS);
  });

  it("uses captureLatencySec when provided and valid", () => {
    const stats = makeStats([
      { type: "remote-inbound-rtp", kind: "audio", roundTripTime: 0.12 },
      { type: "inbound-rtp", kind: "audio", jitterBufferDelay: 3.5, jitterBufferEmittedCount: 100 },
    ]);
    const res = computeAudioLatencyMs(stats, { captureLatencySec: 0.01 });
    // 60ms network + 35ms jitter + (10 + 10 + 15)ms fixed = 130ms (< 150ms)
    assert.deepEqual(res, {
      totalMs: 130,
      networkMs: 60,
      jitterMs: 35,
      fixedMs: 35,
      degraded: false,
    });
  });

  it("degrades missing half to budget and flags degraded=true", () => {
    const onlyRtt = computeAudioLatencyMs(
      makeStats([{ type: "remote-inbound-rtp", kind: "audio", roundTripTime: 0.04 }]),
    );
    assert.deepEqual(onlyRtt, {
      totalMs: 20 + AUDIO_JITTER_BUDGET_MS + 40,
      networkMs: 20,
      jitterMs: AUDIO_JITTER_BUDGET_MS,
      fixedMs: 40,
      degraded: true,
    });

    const onlyJitter = computeAudioLatencyMs(
      makeStats([{ type: "inbound-rtp", kind: "audio", jitterBufferDelay: 1.5, jitterBufferEmittedCount: 50 }]),
    );
    assert.deepEqual(onlyJitter, {
      totalMs: AUDIO_NETWORK_BUDGET_MS + 30 + 40,
      networkMs: AUDIO_NETWORK_BUDGET_MS,
      jitterMs: 30,
      fixedMs: 40,
      degraded: true,
    });
  });

  it("returns null when no audio RTT or jitter evidence exists and ignores video stats", () => {
    assert.equal(computeAudioLatencyMs(makeStats([])), null);
    assert.equal(
      computeAudioLatencyMs(
        makeStats([
          { type: "remote-inbound-rtp", kind: "video", roundTripTime: 0.05 },
          { type: "inbound-rtp", kind: "video", jitterBufferDelay: 1.0, jitterBufferEmittedCount: 50 },
        ]),
      ),
      null,
    );
  });

  it("handles zero emitted count, negative/NaN/string values without NaN or division by zero", () => {
    const bad = makeStats([
      { type: "remote-inbound-rtp", kind: "audio", roundTripTime: Number.NaN },
      { type: "remote-inbound-rtp", kind: "audio", roundTripTime: -0.5 },
      { type: "remote-inbound-rtp", kind: "audio", roundTripTime: "0.06" },
      { type: "inbound-rtp", kind: "audio", jitterBufferDelay: 1.0, jitterBufferEmittedCount: 0 },
    ]);
    assert.equal(computeAudioLatencyMs(bad), null);

    const huge = computeAudioLatencyMs(
      makeStats([
        { type: "remote-inbound-rtp", kind: "audio", roundTripTime: 10 },
        { type: "inbound-rtp", kind: "audio", jitterBufferDelay: 0.5, jitterBufferEmittedCount: 25 },
      ]),
    );
    assert.ok(huge !== null);
    assert.ok(Number.isFinite(huge.totalMs));
    assert.equal(huge.networkMs, 5000);
    assert.equal(huge.jitterMs, 20);
    assert.equal(huge.totalMs, 5060);
  });
});
