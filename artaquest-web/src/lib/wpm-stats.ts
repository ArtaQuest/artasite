/**
 * Running WPM mean and sample standard deviation for call participants.
 *
 * `Welford` provides a standalone numerically stable accumulator (sample SD
 * with `n - 1` denominator). `RoomWpmStats` wraps one `SpeakerStatsTracker`
 * per participant uid so every call measures 10-second binned WPM mean and SD
 * using the same binning rules as ArtaCast's academic pace meters.
 */

import { SpeakerStatsTracker } from "../features/golive/neonCStats.ts";

export type SpeakerWpmStat = {
  n: number;
  mean: number;
  std: number;
};

/**
 * Online mean and sample standard deviation using Welford's algorithm.
 *
 * `std` uses the unbiased sample denominator (`n - 1`) and returns `0` when
 * `n < 2`. `mean` returns `0` when `n === 0`. Non-finite values are ignored.
 */
export class Welford {
  private _n = 0;
  private _mean = 0;
  private _m2 = 0;

  get n(): number {
    return this._n;
  }

  get mean(): number {
    return this._n > 0 ? this._mean : 0;
  }

  get std(): number {
    return this._n > 1 ? Math.sqrt(this._m2 / (this._n - 1)) : 0;
  }

  push(x: number): void {
    if (!Number.isFinite(x)) return;
    this._n += 1;
    const delta = x - this._mean;
    this._mean += delta / this._n;
    const delta2 = x - this._mean;
    this._m2 += delta * delta2;
  }

  reset(): void {
    this._n = 0;
    this._mean = 0;
    this._m2 = 0;
  }
}

const defaultClock = (): number =>
  typeof performance !== "undefined" && typeof performance.now === "function"
    ? performance.now()
    : Date.now();

/**
 * Per-speaker running WPM statistics over completed 10-second speech bins.
 *
 * Uses a single monotonic clock (`performance.now()` by default, injectable
 * for deterministic tests) shared across `pushWords` and `tick`.
 */
export class RoomWpmStats {
  private readonly trackers = new Map<number, SpeakerStatsTracker>();
  private readonly clock: () => number;

  constructor(clock: () => number = defaultClock) {
    this.clock = clock;
  }

  pushWords(uid: number, words: number, nowMs: number = this.clock()): void {
    if (!Number.isFinite(words) || words <= 0) return;
    let tracker = this.trackers.get(uid);
    if (!tracker) {
      tracker = new SpeakerStatsTracker("guest");
      this.trackers.set(uid, tracker);
    }
    tracker.pushWord(nowMs, words);
  }

  tick(nowMs: number = this.clock()): void {
    for (const tracker of this.trackers.values()) {
      tracker.tick(nowMs);
    }
  }

  snapshot(): Record<number, SpeakerWpmStat> {
    const out: Record<number, SpeakerWpmStat> = {};
    for (const [uid, tracker] of this.trackers.entries()) {
      const snap = tracker.getSnapshot();
      out[uid] = {
        n: snap.binCount,
        mean: snap.cumulativeMeanWpm,
        std: snap.cumulativeStdWpm,
      };
    }
    return out;
  }

  clear(): void {
    this.trackers.clear();
  }
}
