// Sliding-window Words Per Minute tracker calibrated around the 150 WPM broadcast target.
export const TARGET_WPM = 150;
export const WINDOW_MS = 60_000;

export function countWords(text) {
  if (typeof text !== "string") return 0;
  const clean = text.trim();
  if (!clean) return 0;
  return clean.split(/\s+/).filter((w) => /[\p{L}\p{N}]/u.test(w)).length;
}

export function paceZone(wpm) {
  if (wpm <= 0) return "idle";
  if (wpm < 120) return "slow";
  if (wpm <= 180) return "target";
  return "fast";
}

export class WpmTracker {
  constructor(windowMs = WINDOW_MS) {
    this.windowMs = windowMs;
    this.startedAt = 0;
    this.totalWords = 0;
    /** @type {{ at: number, spanMs: number, words: number }[]} */
    this.samples = [];
    this.interimWords = 0;
    this.interimAt = 0;
  }

  ingest(text, isFinal, nowMs = Date.now(), spanMs = 3000) {
    const words = countWords(text);
    const dur = Math.max(500, Number(spanMs) || 3000);
    if (!this.startedAt && words > 0) this.startedAt = Math.max(1, nowMs - dur);
    if (isFinal) {
      if (words > 0) {
        this.totalWords += words;
        this.samples.push({ at: nowMs, spanMs: dur, words });
      }
      this.interimWords = 0;
      this.interimAt = 0;
    } else {
      this.interimWords = words;
      this.interimAt = nowMs;
    }
    this.prune(nowMs);
    return this.snapshot(nowMs);
  }

  prune(nowMs = Date.now()) {
    const cutoff = nowMs - this.windowMs;
    while (this.samples.length && this.samples[0].at < cutoff) this.samples.shift();
    if (this.interimAt && this.interimAt < cutoff) {
      this.interimWords = 0;
      this.interimAt = 0;
    }
  }

  snapshot(nowMs = Date.now()) {
    this.prune(nowMs);
    if (!this.startedAt) {
      return { wpm: 0, wpm_avg: 0, target: TARGET_WPM, delta: -TARGET_WPM, zone: "idle", words: 0 };
    }
    let windowWords = this.interimWords;
    for (const s of this.samples) windowWords += s.words;
    const elapsedWindowMs = Math.min(this.windowMs, Math.max(3000, nowMs - this.startedAt));
    const wpm = windowWords > 0 ? Math.round((windowWords * 60_000) / elapsedWindowMs) : 0;
    const totalElapsedMs = Math.max(3000, nowMs - this.startedAt);
    const allWords = this.totalWords + this.interimWords;
    const wpm_avg = allWords > 0 ? Math.round((allWords * 60_000) / totalElapsedMs) : 0;
    return {
      wpm,
      wpm_avg,
      target: TARGET_WPM,
      delta: wpm - TARGET_WPM,
      zone: paceZone(wpm),
      words: allWords,
    };
  }
}
