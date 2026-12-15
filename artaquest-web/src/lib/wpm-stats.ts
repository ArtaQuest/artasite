/**
 * Running WPM mean and sample standard deviation for call participants.
 *
 * `Welford` provides a standalone numerically stable accumulator (sample SD
 * with `n - 1` denominator). `RoomWpmStats` wraps one `SpeakerStatsTracker`
 * per participant uid so every call measures 10-second binned WPM mean and SD
 * using the same binning rules as ArtaCast's academic pace meters.
 */

import { SpeakerStatsTracker } from "../features/golive/neonCStats.ts";

export const MAX_SPREAD_MS = 10_000;
export const SPREAD_LAG_MS = MAX_SPREAD_MS;

type SpeakerState = {
  tracker: SpeakerStatsTracker;
  pending: number[];
  lastEndMs: number | null;
  watermark: number;
};

function insertSorted(arr: number[], value: number): void {
  if (arr.length === 0 || value >= arr[arr.length - 1]) {
    arr.push(value);
    return;
  }
  let lo = 0;
  let hi = arr.length;
  while (lo < hi) {
    const mid = (lo + hi) >>> 1;
    if (arr[mid] <= value) lo = mid + 1;
    else hi = mid;
  }
  arr.splice(lo, 0, value);
}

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
  private readonly speakers = new Map<number, SpeakerState>();
  private readonly clock: () => number;

  constructor(clock: () => number = defaultClock) {
    this.clock = clock;
  }

  pushWords(uid: number, words: number, nowMs: number = this.clock(), spanMs?: number): void {
    if (!Number.isFinite(words) || words <= 0 || !Number.isFinite(nowMs)) return;
    let state = this.speakers.get(uid);
    if (!state) {
      state = {
        tracker: new SpeakerStatsTracker("guest"),
        pending: [],
        lastEndMs: null,
        watermark: Number.NEGATIVE_INFINITY,
      };
      this.speakers.set(uid, state);
    }

    let rawSpan: number;
    if (spanMs !== undefined && Number.isFinite(spanMs) && spanMs > 0) {
      rawSpan = spanMs;
    } else if (state.lastEndMs !== null) {
      rawSpan = nowMs - state.lastEndMs;
    } else {
      rawSpan = 0;
    }
    const span = Math.max(0, Math.min(MAX_SPREAD_MS, rawSpan));
    const start = Math.max(
      nowMs - span,
      state.lastEndMs ?? Number.NEGATIVE_INFINITY,
      state.watermark,
    );
    const effectiveSpan = nowMs - start;

    if (effectiveSpan <= 0) {
      const t = Math.max(nowMs, state.watermark);
      for (let i = 0; i < words; i += 1) {
        insertSorted(state.pending, t);
      }
    } else {
      for (let i = 0; i < words; i += 1) {
        const t = start + ((i + 0.5) * effectiveSpan) / words;
        insertSorted(state.pending, t);
      }
    }
    state.lastEndMs = state.lastEndMs === null ? nowMs : Math.max(state.lastEndMs, nowMs);
  }

  tick(nowMs: number = this.clock()): void {
    if (!Number.isFinite(nowMs)) return;
    // Delay flushing by SPREAD_LAG_MS so back-dated caption words always reach
    // SpeakerStatsTracker in monotonic order; μ/σ therefore lag speech by ~10 s
    // plus the 10 s bin length.
    const cut = nowMs - SPREAD_LAG_MS;
    for (const state of this.speakers.values()) {
      let consumed = 0;
      while (consumed < state.pending.length && state.pending[consumed] <= cut) {
        state.tracker.pushWord(state.pending[consumed], 1);
        consumed += 1;
      }
      if (consumed > 0) {
        state.pending.splice(0, consumed);
      }
      if (cut > state.watermark) {
        state.watermark = cut;
      }
      state.tracker.tick(cut);
    }
  }

  snapshot(): Record<number, SpeakerWpmStat> {
    const out: Record<number, SpeakerWpmStat> = {};
    for (const [uid, state] of this.speakers.entries()) {
      const snap = state.tracker.getSnapshot();
      out[uid] = {
        n: snap.binCount,
        mean: snap.cumulativeMeanWpm,
        std: snap.cumulativeStdWpm,
      };
    }
    return out;
  }

  clear(): void {
    this.speakers.clear();
  }
}
