import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { SpeakerStatsTracker } from "../features/golive/neonCStats.ts";
import { MAX_SPREAD_MS, RoomWpmStats, SPREAD_LAG_MS, Welford } from "./wpm-stats.ts";

function twoPassStats(values: readonly number[]): { mean: number; std: number } {
  const mean = values.reduce((s, v) => s + v, 0) / values.length;
  const m2 = values.reduce((s, v) => s + (v - mean) ** 2, 0);
  return { mean, std: Math.sqrt(m2 / (values.length - 1)) };
}

function closeTo(actual: number, expected: number, tol = 1e-9): void {
  assert.ok(Math.abs(actual - expected) <= tol, `${actual} not within ${tol} of ${expected}`);
}

describe("Welford", () => {
  it("matches a two-pass reference on known vectors", () => {
    const w = new Welford();
    for (const x of [120, 150, 180]) w.push(x);
    assert.equal(w.n, 3);
    closeTo(w.mean, 150);
    closeTo(w.std, 30);

    const w2 = new Welford();
    const vec = [112, 148, 165, 134, 190, 141];
    for (const x of vec) w2.push(x);
    const ref = twoPassStats(vec);
    assert.equal(w2.n, vec.length);
    closeTo(w2.mean, ref.mean);
    closeTo(w2.std, ref.std);
  });

  it("handles n=0, n=1, non-finite inputs, and reset", () => {
    const w = new Welford();
    assert.equal(w.n, 0);
    assert.equal(w.mean, 0);
    assert.equal(w.std, 0);

    w.push(Number.NaN);
    w.push(Number.POSITIVE_INFINITY);
    assert.equal(w.n, 0);

    w.push(142);
    assert.equal(w.n, 1);
    assert.equal(w.mean, 142);
    assert.equal(w.std, 0);

    w.reset();
    assert.equal(w.n, 0);
    assert.equal(w.mean, 0);
    assert.equal(w.std, 0);
  });

  it("remains numerically stable with a large constant offset", () => {
    const offset = 1e9;
    const w = new Welford();
    for (const x of [offset + 120, offset + 150, offset + 180]) w.push(x);
    assert.equal(w.n, 3);
    closeTo(w.mean, offset + 150, 1e-6);
    closeTo(w.std, 30, 1e-9);
  });
});

describe("RoomWpmStats", () => {
  it("tracks multiple speakers independently over 10-second bins", () => {
    let now = 0;
    const stats = new RoomWpmStats(() => now);

    // Bin 0 (0..10s): speaker 1 speaks 20 words (120 WPM), speaker 2 speaks 30 words (180 WPM)
    now = 1_000;
    stats.pushWords(1, 20, now, 1_000);
    stats.pushWords(2, 30, now, 1_000);

    // Bin 1 (10..20s): speaker 1 speaks 30 words (180 WPM), speaker 2 speaks 30 words (180 WPM)
    now = 11_000;
    stats.pushWords(1, 30, now, 1_000);
    stats.pushWords(2, 30, now, 1_000);

    // Bin 2 (20..30s): speaker 1 speaks 25 words (150 WPM), speaker 2 speaks 30 words (180 WPM)
    now = 21_000;
    stats.pushWords(1, 25, now, 1_000);
    stats.pushWords(2, 30, now, 1_000);

    // Advance past bin 2 plus SPREAD_LAG_MS so all three bins commit
    now = 30_500 + SPREAD_LAG_MS;
    stats.tick();

    const snap = stats.snapshot();
    assert.equal(snap[1].n, 3);
    closeTo(snap[1].mean, 150, 0.1);
    closeTo(snap[1].std, 30, 0.1);

    assert.equal(snap[2].n, 3);
    closeTo(snap[2].mean, 180, 0.1);
    closeTo(snap[2].std, 0, 0.1);
  });

  it("does not add samples during idle periods", () => {
    let now = 0;
    const stats = new RoomWpmStats(() => now);

    now = 1_000;
    stats.pushWords(7, 25); // 150 WPM in bin 0

    // Tick across several silent 10-second windows
    for (const t of [10_500, 20_500, 30_500, 40_500]) {
      now = t;
      stats.tick();
    }

    const snap = stats.snapshot();
    assert.equal(snap[7].n, 1);
    closeTo(snap[7].mean, 150, 0.1);
    assert.equal(snap[7].std, 0);
  });

  it("clears all speaker state on clear()", () => {
    let now = 1_000;
    const stats = new RoomWpmStats(() => now);
    stats.pushWords(1, 25);
    now = 10_500 + SPREAD_LAG_MS;
    stats.tick();
    assert.equal(stats.snapshot()[1].n, 1);

    stats.clear();
    assert.deepEqual(stats.snapshot(), {});
  });

  it("spreads boundary-crossing utterances without inflating σ", () => {
    let now = 0;
    const spread = new RoomWpmStats(() => now);
    const arrivalOnly = new SpeakerStatsTracker("guest");
    const cycle: ReadonlyArray<readonly [number, number]> = [
      [4_000, 10],
      [7_200, 18],
      [2_400, 6],
      [6_000, 15],
    ];

    let t = 0;
    let i = 0;
    while (true) {
      const [durMs, words] = cycle[i % cycle.length];
      if (t + durMs > 90_000) break;
      t += durMs;
      i += 1;
      now = t;
      spread.pushWords(1, words, now, durMs);
      spread.tick(now);
      arrivalOnly.pushWord(t, words);
      arrivalOnly.tick(t);
    }

    // Complete at least the first 8 bins (0..80 s) in both trackers
    now = 80_500 + SPREAD_LAG_MS;
    spread.tick(now);

    const spreadSnap = spread.snapshot()[1];
    assert.ok(spreadSnap.n >= 8, `expected >= 8 completed bins, got ${spreadSnap.n}`);
    assert.ok(Math.abs(spreadSnap.mean - 150) <= 3, `mean ${spreadSnap.mean} not within 3 of 150`);
    assert.ok(spreadSnap.std < 5, `std ${spreadSnap.std} not < 5`);

    const rawSnap = arrivalOnly.getSnapshot();
    assert.ok(rawSnap.binCount >= 8, `expected >= 8 raw bins, got ${rawSnap.binCount}`);
    assert.ok(rawSnap.cumulativeStdWpm > 50, `arrival-only std ${rawSnap.cumulativeStdWpm} not > 50`);
  });

  it("caps caption spreading at MAX_SPREAD_MS", () => {
    let now = 60_000;
    const stats = new RoomWpmStats(() => now);
    stats.pushWords(1, 20, now, 60_000);

    // 60 s claimed span must clamp to MAX_SPREAD_MS (50..60 s -> single bin)
    assert.equal(MAX_SPREAD_MS, 10_000);
    now = 60_500 + SPREAD_LAG_MS;
    stats.tick();

    const snap = stats.snapshot()[1];
    assert.equal(snap.n, 1);
    closeTo(snap.mean, 120, 0.1);
  });

  it("falls back to spreading from the previous caption end when spanMs is omitted", () => {
    let now = 2_000;
    const stats = new RoomWpmStats(() => now);
    stats.pushWords(1, 5);

    // Arrives right on the 10 s boundary with no spanMs: spreads across [2 s, 10 s), staying in bin 0
    now = 10_000;
    stats.pushWords(1, 20);

    now = 10_500 + SPREAD_LAG_MS;
    stats.tick();

    const snap = stats.snapshot()[1];
    assert.equal(snap.n, 1);
    closeTo(snap.mean, 150, 0.1);
  });

  it("commits all pushed words across completed bins without loss", () => {
    let now = 0;
    const stats = new RoomWpmStats(() => now);
    const captions: ReadonlyArray<readonly [number, number, number]> = [
      [3_500, 9, 3_500],
      [9_800, 14, 6_300],
      [13_200, 8, 3_400],
      [22_500, 21, 9_300],
      [28_000, 13, 5_500],
    ];

    let pushed = 0;
    let idx = 0;
    for (let tickMs = 500; tickMs <= 45_000; tickMs += 500) {
      now = tickMs;
      while (idx < captions.length && captions[idx][0] <= tickMs) {
        const [arrMs, words, spanMs] = captions[idx];
        stats.pushWords(1, words, arrMs, spanMs);
        pushed += words;
        idx += 1;
      }
      stats.tick();
    }

    const snap = stats.snapshot()[1];
    // Each completed 10 s bin contributes words * 6 WPM, so total words = n * mean / 6
    const committedWords = (snap.n * snap.mean) / 6;
    closeTo(committedWords, pushed, 1e-6);
  });
});
