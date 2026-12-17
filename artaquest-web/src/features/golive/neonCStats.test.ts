import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  classifySteadiness,
  collectTranscriptTokens,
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
  it("classifies steadiness with engaging strictly 29–39 and acceptable 26–47 around it", () => {
    assert.equal(classifySteadiness(25.999), "monotone");
    assert.equal(formatSteadinessZoneLabel("monotone"), "MONOTONE <26");

    assert.equal(classifySteadiness(26), "acceptable-low");
    assert.equal(classifySteadiness(28.9), "acceptable-low");
    assert.equal(formatSteadinessZoneLabel("acceptable-low"), "ACCEPTABLE 26–47");

    assert.equal(classifySteadiness(29), "engaging");
    assert.equal(classifySteadiness(33.6), "engaging");
    assert.equal(classifySteadiness(39), "engaging");
    assert.equal(formatSteadinessZoneLabel("engaging"), "ENGAGING 29–39");

    assert.equal(classifySteadiness(39.001), "acceptable-high");
    assert.equal(classifySteadiness(47), "acceptable-high");
    assert.equal(formatSteadinessZoneLabel("acceptable-high"), "ACCEPTABLE 26–47");

    assert.equal(classifySteadiness(47.001), "erratic");
    assert.equal(formatSteadinessZoneLabel("erratic"), "ERRATIC >47");
  });

  it("keeps the published pace target and the within-talk SD center", () => {
    assert.equal(NEON_C_TARGETS.pace.targetCenter, 148);
    assert.equal(NEON_C_TARGETS.pace.sdReference, 27.6);
    assert.equal(NEON_C_TARGETS.pace.zoneLow, 120);
    assert.equal(NEON_C_TARGETS.pace.zoneHigh, 176);
    assert.equal(NEON_C_TARGETS.steadiness.medianCenter, 33.6);
    assert.equal(NEON_C_TARGETS.steadiness.engagingLow, 29);
    assert.equal(NEON_C_TARGETS.steadiness.engagingHigh, 39);
    assert.equal(NEON_C_TARGETS.steadiness.acceptableLow, 26);
    assert.equal(NEON_C_TARGETS.steadiness.acceptableHigh, 47);
  });
});

describe("running pace and steadiness stats", () => {
  it("rests the needle on the pace target and does not invent a steadiness seed", () => {
    const snap = new SpeakerStatsTracker("host").getSnapshot();
    assert.equal(snap.binCount, 0);
    assert.equal(snap.emaMeanWpm, 148);
    assert.equal(snap.cumulativeMeanWpm, 0);
    assert.equal(snap.emaStdWpm, 0);
    assert.equal(snap.steadinessZoneState, "monotone");
    assert.equal(snap.steadinessInZone, false);
  });

  it("seeds the pace EMA from the first real bin instead of blending it toward 148", () => {
    const tracker = new SpeakerStatsTracker("host");
    tracker.pushWord(1_000, 25);
    tracker.tick(10_000);
    const snap = tracker.getSnapshot();
    assert.equal(snap.binCount, 1);
    assert.equal(snap.cumulativeMeanWpm, 150);
    assert.equal(snap.emaMeanWpm, 150);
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
    assert.equal(snap.paceInZonePct, 0);
  });

  it("matches a known Welford mean and counts pace-zone bins", () => {
    const tracker = new SpeakerStatsTracker("host");
    const binWpms = [150, 120, 180, 140, 160, 130, 210];
    commitBins(tracker, binWpms);
    const snap = tracker.getSnapshot();
    const mean = binWpms.reduce((s, v) => s + v, 0) / binWpms.length;
    closeTo(snap.cumulativeMeanWpm, mean, 1);
    closeTo(snap.cumulativeStdWpm, referenceSampleStd(binWpms), 1);
    const inZone = binWpms.filter((w) => w >= 120 && w <= 176).length;
    assert.equal(snap.paceInZonePct, Math.round((inZone / binWpms.length) * 100));
    assert.equal(snap.emaMeanWpm === 148, false);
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

  it("marks lines as seen while disabled so re-enabling gauges does not burst-flush old lines", () => {
    const seen = new Set<string>();
    const initial = [
      { id: "1", uid: 7, text: "hello world" },
      { id: "2", uid: 9, text: "   " },
    ];
    const emitted1 = collectTranscriptTokens(initial, seen, 7, true, 1_000);
    assert.deepEqual(emitted1, [{ speakerId: "host", text: "hello world", timestampMs: 1_000 }]);

    // Gauges toggled off while two lines arrive: marked seen, not emitted.
    const whileHidden = [
      ...initial,
      { id: "3", uid: 7, text: "spoken while hidden one" },
      { id: "4", uid: 9, text: "spoken while hidden two" },
    ];
    const emittedHidden = collectTranscriptTokens(whileHidden, seen, 7, false, 5_000);
    assert.deepEqual(emittedHidden, []);
    assert.equal(seen.has("3"), true);
    assert.equal(seen.has("4"), true);

    // Gauges toggled back on: only newly arriving lines are emitted.
    const afterReenable = [
      ...whileHidden,
      { id: "5", uid: 9, text: "fresh line after re-enable" },
    ];
    const emittedAfter = collectTranscriptTokens(afterReenable, seen, 7, true, 9_000);
    assert.deepEqual(emittedAfter, [
      { speakerId: "guest", text: "fresh line after re-enable", timestampMs: 9_000 },
    ]);
  });
});
