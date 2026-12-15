import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { RoomWpmStats, Welford } from "./wpm-stats.ts";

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
    stats.pushWords(1, 20);
    stats.pushWords(2, 30);

    // Bin 1 (10..20s): speaker 1 speaks 30 words (180 WPM), speaker 2 speaks 30 words (180 WPM)
    now = 11_000;
    stats.pushWords(1, 30);
    stats.pushWords(2, 30);

    // Bin 2 (20..30s): speaker 1 speaks 25 words (150 WPM), speaker 2 speaks 30 words (180 WPM)
    now = 21_000;
    stats.pushWords(1, 25);
    stats.pushWords(2, 30);

    // Advance past bin 2 so all three bins commit
    now = 30_500;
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
    now = 10_500;
    stats.tick();
    assert.equal(stats.snapshot()[1].n, 1);

    stats.clear();
    assert.deepEqual(stats.snapshot(), {});
  });
});
