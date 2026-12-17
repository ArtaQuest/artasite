export interface WordToken {
  speakerId: "host" | "guest";
  text: string;
  /**
   * Monotonic clock timestamp in milliseconds (for example `performance.now()`
   * or a stream-normalized monotonic offset starting at `0`). Must use the same
   * monotonic clock domain passed to `SpeakerStatsTracker.tick(nowMs)` and
   * `SpeakerStatsTracker.flushCurrentBin(endTimestampMs)`.
   * Do not pass Unix epoch milliseconds from `Date.now()` unless every tick
   * uses that same clock — mixing the two flushes every open bin immediately.
   */
  timestampMs: number;
}

export interface SpeechStreamAdapter {
  subscribe(onToken: (token: WordToken) => void): () => void;
}

/**
 * Host meter: the episode host, plus the relay's mixed caption (uid 0), which has no diarization.
 * Every other participant is the guest meter. A show has one guest; extra voices share that meter.
 */
export function paceSpeakerId(uid: number, hostUid: number): "host" | "guest" {
  if (uid === hostUid || uid === 0) return "host";
  return "guest";
}

export interface TranscriptLineLike {
  id: string;
  uid: number;
  text: string;
}

/**
 * Consumes new transcript lines into `seen` and returns `WordToken`s to emit.
 *
 * Always marks non-empty lines as seen even when `enabled === false` (skipping emission),
 * so toggling pace gauges off and back on never flushes a backlog of hidden lines at a
 * single timestamp and spikes the WPM meter.
 */
export function collectTranscriptTokens(
  lines: readonly TranscriptLineLike[],
  seen: Set<string>,
  hostUid: number,
  enabled: boolean,
  nowMs: number,
): WordToken[] {
  const tokens: WordToken[] = [];
  for (const line of lines) {
    if (seen.has(line.id)) continue;
    const text = line.text.trim();
    if (!text) continue;
    seen.add(line.id);
    if (!enabled) continue;
    tokens.push({
      speakerId: paceSpeakerId(line.uid, hostUid),
      text,
      timestampMs: nowMs,
    });
  }
  return tokens;
}

export type SteadinessZoneState =
  | "monotone"
  | "acceptable-low"
  | "engaging"
  | "acceptable-high"
  | "erratic";

export interface SpeakerMetricsSnapshot {
  speakerId: "host" | "guest";
  binCount: number;
  // Pace (Mean WPM)
  cumulativeMeanWpm: number;
  emaMeanWpm: number;
  paceInZone: boolean;
  paceInZonePct: number;
  // Steadiness (SD of 10s WPM bins)
  cumulativeStdWpm: number; // Welford over all committed bins (for "Talk" readout)
  rollingStdWpm: number; // Sample SD over rolling window of last 3 completed bins (30s)
  emaStdWpm: number; // EMA of rollingStdWpm for smooth live needle
  steadinessZoneState: SteadinessZoneState;
  steadinessInZone: boolean; // True strictly for ENGAGING (29-39 WPM)
  steadinessInZonePct: number;
  bothInZone: boolean;
}

export const NEON_C_TARGETS = {
  binDurationMs: 10_000,
  minActiveBinMs: 5_000,
  rollingWindowBins: 3, // 3 x 10s = 30s rolling window for steadiness SD
  emaTauMs: 60_000,
  pace: {
    min: 70,
    max: 230,
    targetCenter: 148,
    sdReference: 27.6,
    zoneLow: 120,
    zoneHigh: 176,
  },
  steadiness: {
    min: 0,
    max: 75,
    medianCenter: 33.6,
    engagingLow: 29, // IQR p25 (29.4 -> 29)
    engagingHigh: 39, // IQR p75 (39.2 -> 39)
    acceptableLow: 26, // p10 (25.8 -> 26)
    acceptableHigh: 47, // p90 (47.4 -> 47)
  },
} as const;

export function classifySteadiness(stdWpm: number): SteadinessZoneState {
  const { engagingLow, engagingHigh, acceptableLow, acceptableHigh } = NEON_C_TARGETS.steadiness;
  if (stdWpm < acceptableLow) return "monotone";
  if (stdWpm < engagingLow) return "acceptable-low";
  if (stdWpm <= engagingHigh) return "engaging";
  if (stdWpm <= acceptableHigh) return "acceptable-high";
  return "erratic";
}

export function formatSteadinessZoneLabel(state: SteadinessZoneState): string {
  switch (state) {
    case "monotone":
      return "MONOTONE <26";
    case "acceptable-low":
    case "acceptable-high":
      return "ACCEPTABLE 26–47";
    case "engaging":
      return "ENGAGING 29–39";
    case "erratic":
      return "ERRATIC >47";
  }
}

function sampleStdDev(values: readonly number[]): number | null {
  if (values.length < 2) return null;
  let mean = 0;
  for (let i = 0; i < values.length; i++) {
    mean += (values[i] - mean) / (i + 1);
  }
  let sqDiffSum = 0;
  for (let i = 0; i < values.length; i++) {
    const d = values[i] - mean;
    sqDiffSum += d * d;
  }
  return Math.sqrt(sqDiffSum / (values.length - 1));
}

export class SpeakerStatsTracker {
  private readonly speakerId: "host" | "guest";

  // High-water monotonic clock observed across tokens and ticks
  private latestMonotonicMs: number | null = null;

  // Active 10-second bin tracking (in monotonic ms)
  private currentBinIndex: number | null = null;
  private currentBinWords = 0;
  private firstTokenMsInBin: number | null = null;
  private lastTokenMsInBin: number | null = null;

  // Welford online state for cumulative mean and cumulative SD across bins
  private n = 0;
  private mean: number = NEON_C_TARGETS.pace.targetCenter;
  private m2 = 0;

  // Rolling window of completed 10-second bin WPMs (last 6 bins = 60s)
  private readonly completedBinWpms: number[] = [];

  // Display EMAs (initialized only from real observations, never fake constants)
  private emaMean: number | null = null;
  private emaStd: number | null = null;

  // In-zone bin counters (active committed bins)
  private paceInZoneBins = 0;
  private steadinessInZoneBins = 0;
  private steadinessEvaluatedBins = 0;

  constructor(speakerId: "host" | "guest") {
    this.speakerId = speakerId;
  }

  private advanceMonotonicClock(candidateMs: number): number | null {
    if (!Number.isFinite(candidateMs)) return null;
    if (this.latestMonotonicMs === null || candidateMs >= this.latestMonotonicMs) {
      this.latestMonotonicMs = candidateMs;
    }
    return this.latestMonotonicMs;
  }

  /**
   * Pushes a word count at a monotonic timestamp `timestampMs` (same clock domain as `tick`).
   */
  public pushWord(timestampMs: number, wordCount = 1): void {
    if (!Number.isFinite(timestampMs) || wordCount <= 0) return;

    const priorClock = this.latestMonotonicMs;
    const monoMs = this.advanceMonotonicClock(timestampMs);
    if (monoMs === null) return;

    const binDuration = NEON_C_TARGETS.binDurationMs;
    const binIdx = Math.floor(monoMs / binDuration);

    if (this.currentBinIndex === null) {
      this.currentBinIndex = binIdx;
      this.currentBinWords = wordCount;
      this.firstTokenMsInBin = monoMs;
      this.lastTokenMsInBin = monoMs;
      return;
    }

    // Ignore out-of-order tokens older than the active bin or earlier than the monotonic clock
    if (binIdx < this.currentBinIndex || (priorClock !== null && timestampMs < priorClock)) {
      return;
    }

    if (binIdx === this.currentBinIndex) {
      this.currentBinWords += wordCount;
      if (this.firstTokenMsInBin === null || monoMs < this.firstTokenMsInBin) {
        this.firstTokenMsInBin = monoMs;
      }
      if (this.lastTokenMsInBin === null || monoMs > this.lastTokenMsInBin) {
        this.lastTokenMsInBin = monoMs;
      }
      return;
    }

    // binIdx > this.currentBinIndex: finalize the previous bin using its full 10s window
    const binEndMs = (this.currentBinIndex + 1) * binDuration;
    this.finalizeCurrentBin(binEndMs, true);

    // Move to the new bin
    this.currentBinIndex = binIdx;
    this.currentBinWords = wordCount;
    this.firstTokenMsInBin = monoMs;
    this.lastTokenMsInBin = monoMs;
  }

  /**
   * Advances the tracker along the same monotonic clock (`nowMs`, e.g., `performance.now()`)
   * and flushes completed 10-second bins once elapsed time passes their boundary.
   */
  public tick(nowMs: number): void {
    if (!Number.isFinite(nowMs)) return;
    const monoNowMs = this.advanceMonotonicClock(nowMs);
    if (monoNowMs === null || this.currentBinIndex === null) return;

    const binDuration = NEON_C_TARGETS.binDurationMs;
    const currentClockBin = Math.floor(monoNowMs / binDuration);
    if (currentClockBin > this.currentBinIndex) {
      const binEndMs = (this.currentBinIndex + 1) * binDuration;
      this.finalizeCurrentBin(binEndMs, true);
      this.currentBinIndex = null;
      this.currentBinWords = 0;
      this.firstTokenMsInBin = null;
      this.lastTokenMsInBin = null;
    }
  }

  /**
   * Flushes a partial bin at end-of-stream using monotonic `endMonotonicMs`
   * only if active span >= minActiveBinMs (5s).
   */
  public flushCurrentBin(endMonotonicMs?: number): void {
    if (this.currentBinIndex === null) return;
    const candidateEnd =
      endMonotonicMs ??
      this.lastTokenMsInBin ??
      this.latestMonotonicMs ??
      (this.currentBinIndex + 1) * NEON_C_TARGETS.binDurationMs;
    const monoEndMs = this.advanceMonotonicClock(candidateEnd) ?? candidateEnd;
    this.finalizeCurrentBin(monoEndMs, false);
    this.currentBinIndex = null;
    this.currentBinWords = 0;
    this.firstTokenMsInBin = null;
    this.lastTokenMsInBin = null;
  }

  private finalizeCurrentBin(referenceEndMs: number, fullWindowCompleted: boolean): void {
    const binDuration = NEON_C_TARGETS.binDurationMs;
    const binStartMs = this.currentBinIndex! * binDuration;

    if (this.currentBinWords <= 0 || this.firstTokenMsInBin === null) {
      return;
    }

    const activeSpanMs = fullWindowCompleted
      ? Math.max(NEON_C_TARGETS.minActiveBinMs, referenceEndMs - Math.max(binStartMs, this.firstTokenMsInBin))
      : Math.max(0, Math.min(referenceEndMs, this.lastTokenMsInBin ?? referenceEndMs) - this.firstTokenMsInBin);

    if (activeSpanMs < NEON_C_TARGETS.minActiveBinMs) {
      return;
    }

    const effectiveDurationMs = fullWindowCompleted
      ? binDuration
      : Math.min(binDuration, Math.max(activeSpanMs, NEON_C_TARGETS.minActiveBinMs));

    const binWpm = this.currentBinWords * (60_000 / effectiveDurationMs);
    this.commitBinWpm(binWpm);
  }

  private commitBinWpm(binWpm: number): void {
    this.n += 1;

    // Welford update for cumulative mean & variance across bins
    if (this.n === 1) {
      this.mean = binWpm;
      this.m2 = 0;
    } else {
      const delta = binWpm - this.mean;
      this.mean += delta / this.n;
      const delta2 = binWpm - this.mean;
      this.m2 += delta * delta2;
    }

    // Rolling window of last 6 completed bins (60s) for live steadiness SD
    this.completedBinWpms.push(binWpm);
    if (this.completedBinWpms.length > NEON_C_TARGETS.rollingWindowBins) {
      this.completedBinWpms.shift();
    }

    const alpha = 1 - Math.exp(-NEON_C_TARGETS.binDurationMs / NEON_C_TARGETS.emaTauMs);

    // Pace display EMA — seeded from the first real bin, never from the 148 resting value
    if (this.emaMean === null) {
      this.emaMean = binWpm;
    } else {
      this.emaMean = alpha * binWpm + (1 - alpha) * this.emaMean;
    }

    // Rolling SD (requires >= 2 bins in the rolling window)
    const currentRollingStd = sampleStdDev(this.completedBinWpms);
    if (currentRollingStd !== null) {
      if (this.emaStd === null) {
        this.emaStd = currentRollingStd;
      } else {
        this.emaStd = alpha * currentRollingStd + (1 - alpha) * this.emaStd;
      }

      this.steadinessEvaluatedBins += 1;
      if (
        currentRollingStd >= NEON_C_TARGETS.steadiness.engagingLow &&
        currentRollingStd <= NEON_C_TARGETS.steadiness.engagingHigh
      ) {
        this.steadinessInZoneBins += 1;
      }
    }

    if (binWpm >= NEON_C_TARGETS.pace.zoneLow && binWpm <= NEON_C_TARGETS.pace.zoneHigh) {
      this.paceInZoneBins += 1;
    }
  }

  public getSnapshot(): SpeakerMetricsSnapshot {
    const cumulativeStd = this.n > 1 ? Math.sqrt(this.m2 / (this.n - 1)) : 0;
    const rollingStd = sampleStdDev(this.completedBinWpms) ?? 0;

    const displayMean = this.emaMean ?? NEON_C_TARGETS.pace.targetCenter;
    const displayStd = this.emaStd ?? rollingStd;

    const paceInZone =
      displayMean >= NEON_C_TARGETS.pace.zoneLow && displayMean <= NEON_C_TARGETS.pace.zoneHigh;
    const steadinessZoneState = classifySteadiness(displayStd);
    const steadinessInZone = steadinessZoneState === "engaging";

    const paceInZonePct = this.n > 0 ? Math.round((this.paceInZoneBins / this.n) * 100) : 0;
    const steadinessInZonePct =
      this.steadinessEvaluatedBins > 0
        ? Math.round((this.steadinessInZoneBins / this.steadinessEvaluatedBins) * 100)
        : 0;

    return {
      speakerId: this.speakerId,
      binCount: this.n,
      cumulativeMeanWpm: this.n > 0 ? Number(this.mean.toFixed(1)) : 0,
      emaMeanWpm: Number(displayMean.toFixed(1)),
      paceInZone,
      paceInZonePct,
      cumulativeStdWpm: Number(cumulativeStd.toFixed(1)),
      rollingStdWpm: Number(rollingStd.toFixed(1)),
      emaStdWpm: Number(displayStd.toFixed(1)),
      steadinessZoneState,
      steadinessInZone,
      steadinessInZonePct,
      bothInZone: paceInZone && steadinessInZone,
    };
  }
}

/**
 * Pure post-production report calculation over a transcript normalized onto a
 * single monotonic millisecond timeline (`timestampMs`, e.g., offset from recording start).
 */
export function computePostProductionMetrics(
  speakerId: "host" | "guest",
  tokens: readonly WordToken[],
): SpeakerMetricsSnapshot {
  const tracker = new SpeakerStatsTracker(speakerId);
  const sorted = [...tokens]
    .filter((t) => t.speakerId === speakerId && Number.isFinite(t.timestampMs))
    .sort((a, b) => a.timestampMs - b.timestampMs);

  let maxMonotonicMs = 0;
  for (const token of sorted) {
    if (token.timestampMs > maxMonotonicMs) maxMonotonicMs = token.timestampMs;
    const words = token.text.trim().split(/\s+/).filter(Boolean).length;
    if (words > 0) {
      tracker.pushWord(token.timestampMs, words);
    }
  }
  tracker.flushCurrentBin(maxMonotonicMs + 1000);
  return tracker.getSnapshot();
}
