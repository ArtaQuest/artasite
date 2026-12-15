import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  classifySteadiness,
  computePostProductionMetrics,
  formatSteadinessZoneLabel,
  NEON_C_TARGETS,
  paceSpeakerId,
  SpeakerStatsTracker,
  type WordToken,
} from "./neonCStats.ts";

function referenceSampleStd(values: readonly number[]): number {
  const mean = values.reduce((s, v) => s + v, 0) / values.length;
  const m2 = values.reduce((s, v) => s + (v - mean) ** 2, 0);
  return Math.sqrt(m2 / (values.length - 1));
}

function closeTo(actual: number, expected: number, digits: number) {
  const tol = 0.5 * 10 ** -digits;
  assert.ok(Math.abs(actual - expected) < tol, `${actual} not within ${tol} of ${expected}`);
}

/** Push one full 10s bin per WPM, then tick past the last bin so it commits on the full window. */
function commitBins(tracker: SpeakerStatsTracker, binWpms: readonly number[]) {
  binWpms.forEach((wpm, idx) => {
    const words = wpm / 6; // 10s full window → WPM = words * 6
    tracker.pushWord(idx * 10_000 + 500, words);
  });
  tracker.tick(binWpms.length * 10_000 + 1);
}

describe("pace and steadiness zones", () => {
  it("classifies steadiness with TEDx engaging 24–32 and acceptable 21–37 around it", () => {
    assert.equal(classifySteadiness(20.999), "monotone");
    assert.equal(formatSteadinessZoneLabel("monotone"), "MONOTONE <21");

    assert.equal(classifySteadiness(21), "acceptable-low");
    assert.equal(classifySteadiness(23.9), "acceptable-low");
    assert.equal(formatSteadinessZoneLabel("acceptable-low"), "ACCEPTABLE 21–37");

    assert.equal(classifySteadiness(24), "engaging");
    assert.equal(classifySteadiness(27), "engaging");
    assert.equal(classifySteadiness(32), "engaging");
    assert.equal(formatSteadinessZoneLabel("engaging"), "ENGAGING 24–32");

    assert.equal(classifySteadiness(32.001), "acceptable-high");
    assert.equal(classifySteadiness(37), "acceptable-high");
    assert.equal(formatSteadinessZoneLabel("acceptable-high"), "ACCEPTABLE 21–37");

    assert.equal(classifySteadiness(37.001), "erratic");
    assert.equal(formatSteadinessZoneLabel("erratic"), "ERRATIC >37");
  });

  it("keeps the unified TEDx pace target (150, green 120–180) and steadiness center (27, IQR 24–32)", () => {
    assert.equal(NEON_C_TARGETS.pace.targetCenter, 150);
    assert.equal(NEON_C_TARGETS.pace.sdReference, 27);
    assert.equal(NEON_C_TARGETS.pace.zoneLow, 120);
    assert.equal(NEON_C_TARGETS.pace.zoneHigh, 180);
    assert.equal(NEON_C_TARGETS.steadiness.medianCenter, 27);
    assert.equal(NEON_C_TARGETS.steadiness.engagingLow, 24);
    assert.equal(NEON_C_TARGETS.steadiness.engagingHigh, 32);
    assert.equal(NEON_C_TARGETS.steadiness.acceptableLow, 21);
    assert.equal(NEON_C_TARGETS.steadiness.acceptableHigh, 37);
  });
});

describe("running pace and steadiness stats", () => {
  it("rests the needle on the pace target and does not invent a steadiness seed", () => {
    const snap = new SpeakerStatsTracker("host").getSnapshot();
    assert.equal(snap.binCount, 0);
    assert.equal(snap.emaMeanWpm, 150);
    assert.equal(snap.cumulativeMeanWpm, 0);
    assert.equal(snap.emaStdWpm, 0);
    assert.equal(snap.steadinessZoneState, "monotone");
    assert.equal(snap.steadinessInZone, false);
  });

  it("seeds the pace EMA from the first real bin instead of blending it toward 150", () => {
    const tracker = new SpeakerStatsTracker("host");
    tracker.pushWord(1_000, 20); // 120 WPM
    tracker.tick(10_000);
    const snap = tracker.getSnapshot();
    assert.equal(snap.binCount, 1);
    assert.equal(snap.cumulativeMeanWpm, 120);
    assert.equal(snap.emaMeanWpm, 120);
    assert.equal(snap.rollingStdWpm, 0);
    assert.equal(snap.emaStdWpm, 0);
    assert.equal(snap.paceInZone, true);
  });

  it("ignores out-of-order tokens and discards a partial bin shorter than 5s", () => {
    const tracker = new SpeakerStatsTracker("host");
    tracker.pushWord(1_000, 25);
    tracker.pushWord(-5_000, 50);
    tracker.pushWord(11_000, 25);
    tracker.pushWord(21_000, 3);
    tracker.flushCurrentBin(23_000);

    const snap = tracker.getSnapshot();
    assert.equal(snap.binCount, 2);
    assert.equal(snap.cumulativeMeanWpm, 150);
    assert.equal(snap.cumulativeStdWpm, 0);
    assert.equal(snap.rollingStdWpm, 0);
  });

  it("does not let a later tick rewind, and only flushes a bin once the monotonic clock passes it", () => {
    const tracker = new SpeakerStatsTracker("guest");
    tracker.pushWord(1_500, 20);
    tracker.tick(2_000);
    assert.equal(tracker.getSnapshot().binCount, 0);
    tracker.pushWord(500, 40);
    tracker.tick(9_000);
    assert.equal(tracker.getSnapshot().binCount, 0);
    tracker.tick(10_000);
    const snap = tracker.getSnapshot();
    assert.equal(snap.binCount, 1);
    assert.equal(snap.cumulativeMeanWpm, 120);
    tracker.pushWord(4_000, 30);
    assert.equal(tracker.getSnapshot().binCount, 1);
    assert.equal(tracker.getSnapshot().cumulativeMeanWpm, 120);
  });

  it("keeps Welford cumulative SD apart from the 60s rolling SD", () => {
    const tracker = new SpeakerStatsTracker("guest");
    const binWpms = [100, 100, 100, 100, 100, 100, 180, 180];
    commitBins(tracker, binWpms);
    const snap = tracker.getSnapshot();
    assert.equal(snap.binCount, 8);

    const cumulative = referenceSampleStd(binWpms);
    const rolling = referenceSampleStd(binWpms.slice(-NEON_C_TARGETS.rollingWindowBins));
    closeTo(snap.cumulativeStdWpm, cumulative, 1);
    closeTo(snap.rollingStdWpm, rolling, 1);
    assert.ok(snap.rollingStdWpm > snap.cumulativeStdWpm);
    assert.equal(snap.steadinessInZone, snap.steadinessZoneState === "engaging");
    assert.equal(snap.paceInZonePct, 25); // 2 of 8 bins are 180 WPM (inside 120–180)
  });

  it("matches a known Welford mean and counts pace-zone bins", () => {
    const tracker = new SpeakerStatsTracker("host");
    const binWpms = [150, 120, 180, 140, 160, 130, 210];
    commitBins(tracker, binWpms);
    const snap = tracker.getSnapshot();
    const mean = binWpms.reduce((s, v) => s + v, 0) / binWpms.length;
    closeTo(snap.cumulativeMeanWpm, mean, 1);
    closeTo(snap.cumulativeStdWpm, referenceSampleStd(binWpms), 1);
    const inZone = binWpms.filter((w) => w >= 120 && w <= 180).length;
    assert.equal(snap.paceInZonePct, Math.round((inZone / binWpms.length) * 100));
    assert.equal(snap.emaMeanWpm === 150, false);
  });
});

describe("post-production report", () => {
  it("drops a trailing single-timestamp bin shorter than 5s and keeps the closed ones", () => {
    const tokens: WordToken[] = [2_000, 12_000, 22_000].map((timestampMs) => ({
      speakerId: "host",
      text: "one two three four five ".repeat(5).trim(),
      timestampMs,
    }));
    const post = computePostProductionMetrics("host", tokens);
    assert.equal(post.binCount, 2);
    assert.equal(post.cumulativeMeanWpm, 150);
  });

  it("keeps a final bin whose tokens span at least 5s", () => {
    const tokens: WordToken[] = [
      { speakerId: "host", text: "one ".repeat(25).trim(), timestampMs: 2_000 },
      { speakerId: "guest", text: "ignored words here", timestampMs: 3_000 },
      { speakerId: "host", text: "one ".repeat(25).trim(), timestampMs: 12_000 },
      { speakerId: "host", text: "one ".repeat(10).trim(), timestampMs: 22_000 },
      { speakerId: "host", text: "one ".repeat(15).trim(), timestampMs: 27_000 },
    ];
    const post = computePostProductionMetrics("host", tokens);
    assert.equal(post.binCount, 3);
    assert.equal(post.speakerId, "host");
    assert.ok(post.cumulativeMeanWpm > 150);
  });
});

describe("go-live speaker mapping", () => {
  it("puts the host and the undiarized relay mix on the host meter", () => {
    assert.equal(paceSpeakerId(7, 7), "host");
    assert.equal(paceSpeakerId(0, 7), "host");
    assert.equal(paceSpeakerId(9, 7), "guest");
  });
});
