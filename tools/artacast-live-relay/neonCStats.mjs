// Runtime port of artaquest-web/src/features/golive/neonCStats.ts.
// Regenerated with node:module stripTypeScriptTypes so the relay image (plain Node,
// no SPA tree) can run the same tracker. tools/artacast-live-relay/neonCChecks.mjs fails if the two diverge.

                            
                              
               
     
                                                                               
                                                                                
                                                                           
                                                           
                                                                            
                                                                              
     
                      
 

                                      
                                                             
 

/**
 * Host meter: the episode host, plus the relay's mixed caption (uid 0), which has no diarization.
 * Every other participant is the guest meter. A show has one guest; extra voices share that meter.
 */
export function paceSpeakerId(uid        , hostUid        )                   {
  if (uid === hostUid || uid === 0) return "host";
  return "guest";
}

                                 
              
                    
              
                     
              

                                         
                              
                   
                    
                            
                     
                      
                        
                                    
                                                                                   
                                                                                        
                                                                   
                                           
                                                                      
                              
                      
 

import { WPM_CONSTANTS } from "./wpm.mjs";

export const NEON_C_TARGETS = {
  binDurationMs: WPM_CONSTANTS.BIN_MS,
  minActiveBinMs: WPM_CONSTANTS.DENOM_FLOOR_MS,
  rollingWindowBins: WPM_CONSTANTS.BINS,
  emaTauMs: WPM_CONSTANTS.WINDOW_MS,
  pace: {
    min: 70,
    max: 230,
    targetCenter: WPM_CONSTANTS.MEAN_TARGET,
    sdReference: WPM_CONSTANTS.STD_TARGET,
    zoneLow: WPM_CONSTANTS.MEAN_GREEN_MIN,
    zoneHigh: WPM_CONSTANTS.MEAN_GREEN_MAX,
  },
  steadiness: {
    min: 0,
    max: 50,
    medianCenter: WPM_CONSTANTS.STD_TARGET,
    engagingLow: WPM_CONSTANTS.STD_GREEN_MIN,
    engagingHigh: WPM_CONSTANTS.STD_GREEN_MAX,
    acceptableLow: WPM_CONSTANTS.STD_GREEN_MIN,
    acceptableHigh: WPM_CONSTANTS.STD_GREEN_MAX,
  },
}         ;

export function classifySteadiness(stdWpm        )                      {
  if (stdWpm === null || stdWpm === undefined || !Number.isFinite(stdWpm)) return "monotone";
  const { engagingLow, engagingHigh } = NEON_C_TARGETS.steadiness;
  if (stdWpm < engagingLow) return "monotone";
  if (stdWpm <= engagingHigh) return "engaging";
  return "erratic";
}

export function formatSteadinessZoneLabel(state                     )         {
  switch (state) {
    case "monotone":
      return `LOW <${WPM_CONSTANTS.STD_GREEN_MIN}`;
    case "engaging":
      return `GREEN ${WPM_CONSTANTS.STD_GREEN_MIN}–${WPM_CONSTANTS.STD_GREEN_MAX}`;
    case "erratic":
      return `HIGH >${WPM_CONSTANTS.STD_GREEN_MAX}`;
  }
}

function sampleStdDev(values                   )                {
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
                   speakerId                  ;

  // High-water monotonic clock observed across tokens and ticks
          latestMonotonicMs                = null;

  // Active 10-second bin tracking (in monotonic ms)
          currentBinIndex                = null;
          currentBinWords = 0;
          firstTokenMsInBin                = null;
          lastTokenMsInBin                = null;

  // Welford online state for cumulative mean and cumulative SD across bins
          n = 0;
          mean         = NEON_C_TARGETS.pace.targetCenter;
          m2 = 0;

  // Rolling window of completed 10-second bin WPMs (last 6 bins = 60s)
                   completedBinWpms           = [];

  // Display EMAs (initialized only from real observations, never fake constants)
          emaMean                = null;
          emaStd                = null;

  // In-zone bin counters (active committed bins)
          paceInZoneBins = 0;
          steadinessInZoneBins = 0;
          steadinessEvaluatedBins = 0;

  constructor(speakerId                  ) {
    this.speakerId = speakerId;
  }

          advanceMonotonicClock(candidateMs        )                {
    if (!Number.isFinite(candidateMs)) return null;
    if (this.latestMonotonicMs === null || candidateMs >= this.latestMonotonicMs) {
      this.latestMonotonicMs = candidateMs;
    }
    return this.latestMonotonicMs;
  }

  /**
   * Pushes a word count at a monotonic timestamp `timestampMs` (same clock domain as `tick`).
   */
         pushWord(timestampMs        , wordCount = 1)       {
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
         tick(nowMs        )       {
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
         flushCurrentBin(endMonotonicMs         )       {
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

          finalizeCurrentBin(referenceEndMs        , fullWindowCompleted         )       {
    const binDuration = NEON_C_TARGETS.binDurationMs;
    const binStartMs = this.currentBinIndex  * binDuration;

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

          commitBinWpm(binWpm        )       {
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

         getSnapshot()                         {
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
  speakerId                  ,
  tokens                      ,
)                         {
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
