/**
 * Playback clock helpers for LyricVideoStudio (#626).
 *
 * Keeps canvas rendering, timeline scrubbing, and no-audio preview/recording
 * playback synchronized even when no audio file is uploaded (when the mounted
 * `<audio>` element has `readyState === 0` and stays pinned at `currentTime === 0`).
 */

export const MAX_SYNTHETIC_FRAME_DELTA_SEC = 0.25;
const END_EPSILON_SEC = 0.05;

/** Clamp a timeline timestamp to `[0, safeDuration]`. */
export function clampTimelineTime(value: number, duration: number): number {
  const safeDuration = Number.isFinite(duration) && duration > 0 ? duration : 0;
  if (!Number.isFinite(value) || value <= 0) return 0;
  return Math.min(safeDuration, value);
}

/**
 * Resolve the active playback timestamp for canvas rendering.
 * Only reads `<audio>.currentTime` when an audio source is actually loaded;
 * otherwise falls back to the studio's timeline state so scrubbing and
 * synthetic no-audio playback drive the rendered lyric cues.
 */
export function resolvePlaybackTime(params: {
  hasAudio: boolean;
  audioCurrentTime: number | null | undefined;
  fallbackTime: number;
}): number {
  if (
    params.hasAudio &&
    typeof params.audioCurrentTime === "number" &&
    Number.isFinite(params.audioCurrentTime)
  ) {
    return Math.max(0, params.audioCurrentTime);
  }
  return Number.isFinite(params.fallbackTime) && params.fallbackTime > 0 ? params.fallbackTime : 0;
}

/** Convert a RAF frame delta in ms to a safe positive step in seconds. */
export function clampFrameDeltaSec(
  deltaMs: number,
  maxDeltaSec: number = MAX_SYNTHETIC_FRAME_DELTA_SEC,
): number {
  if (!Number.isFinite(deltaMs) || deltaMs <= 0) return 0;
  const cap = Number.isFinite(maxDeltaSec) && maxDeltaSec > 0 ? maxDeltaSec : MAX_SYNTHETIC_FRAME_DELTA_SEC;
  return Math.min(cap, deltaMs / 1000);
}

/** Advance the synthetic no-audio playback clock and report whether it reached the end. */
export function stepSyntheticPlayback(params: {
  currentTime: number;
  duration: number;
  deltaSec: number;
}): { nextTime: number; ended: boolean } {
  const safeDuration = Number.isFinite(params.duration) && params.duration > 0 ? params.duration : 0;
  const base = Number.isFinite(params.currentTime) && params.currentTime > 0 ? params.currentTime : 0;
  const step = Number.isFinite(params.deltaSec) && params.deltaSec > 0 ? params.deltaSec : 0;
  if (safeDuration <= 0) {
    return { nextTime: 0, ended: true };
  }
  const nextTime = Math.min(safeDuration, base + step);
  return { nextTime, ended: nextTime >= safeDuration };
}

/**
 * Determine the starting timestamp when clicking Play Preview without audio.
 * Restarts from `0` if the playhead is already at (or within epsilon of) the end.
 */
export function getStartTimeForPlay(currentTime: number, duration: number): number {
  const safeDuration = Number.isFinite(duration) && duration > 0 ? duration : 0;
  if (safeDuration <= 0) return 0;
  const clamped = clampTimelineTime(currentTime, safeDuration);
  return clamped >= safeDuration - END_EPSILON_SEC ? 0 : clamped;
}
