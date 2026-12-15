// Sliding-window combined-speech Words Per Minute tracker calibrated around
// the shared TEDx targets: Mean 150 WPM (green 120-180) / Std 27 WPM (green 24-32).
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const HERE = path.dirname(fileURLToPath(import.meta.url));
export const WPM_CONSTANTS = Object.freeze(
  JSON.parse(fs.readFileSync(path.join(HERE, "wpm-constants.json"), "utf8")),
);

export const TARGET_WPM = WPM_CONSTANTS.MEAN_TARGET;
export const WINDOW_MS = WPM_CONSTANTS.WINDOW_MS;
export const BIN_MS = WPM_CONSTANTS.BIN_MS;
export const BINS = WPM_CONSTANTS.BINS;
export const DENOM_FLOOR_MS = WPM_CONSTANTS.DENOM_FLOOR_MS;
export const PUSH_MS = WPM_CONSTANTS.PUSH_MS;
export const STALE_MS = WPM_CONSTANTS.STALE_MS;

export function countWords(text) {
  if (typeof text !== "string") return 0;
  const clean = text.trim();
  if (!clean) return 0;
  return clean.split(/\s+/).filter((w) => /[\p{L}\p{N}]/u.test(w)).length;
}

export function paceZone(wpm) {
  if (wpm <= 0) return "idle";
  if (wpm < WPM_CONSTANTS.MEAN_GREEN_MIN) return "slow";
  if (wpm <= WPM_CONSTANTS.MEAN_GREEN_MAX) return "target";
  return "fast";
}

export function meanZone(mean) {
  if (!Number.isFinite(mean) || mean <= 0) return "idle";
  if (mean < WPM_CONSTANTS.MEAN_GREEN_MIN) return "low";
  if (mean <= WPM_CONSTANTS.MEAN_GREEN_MAX) return "green";
  return "high";
}

export function stdZone(std) {
  if (std === null || std === undefined || !Number.isFinite(std)) return "idle";
  if (std < WPM_CONSTANTS.STD_GREEN_MIN) return "low";
  if (std <= WPM_CONSTANTS.STD_GREEN_MAX) return "green";
  return "high";
}

function sampleStd(values) {
  if (values.length < 2) return null;
  let sum = 0;
  for (const v of values) sum += v;
  const avg = sum / values.length;
  let sq = 0;
  for (const v of values) {
    const d = v - avg;
    sq += d * d;
  }
  return Math.round(Math.sqrt(sq / (values.length - 1)) * 10) / 10;
}

export class WpmTracker {
  constructor(windowMs = WINDOW_MS) {
    this.windowMs = windowMs;
    this.startedAt = null;
    this.firstBucket = null;
    this.totalWords = 0;
    /** @type {{ startMs: number, at: number, spanMs: number, words: number }[]} */
    this.samples = [];
    /** @type {Map<number, number>} */
    this.buckets = new Map();
    this.interimWords = 0;
    this.interimAt = 0;
  }

  addWords(count, atMs = Date.now()) {
    const words = Math.floor(Number(count) || 0);
    if (!Number.isFinite(atMs)) {
      return {
        wpm: 0,
        wpm_avg: 0,
        target: TARGET_WPM,
        delta: -TARGET_WPM,
        zone: "idle",
        words: 0,
        mean: 0,
        std: null,
        meanZone: "idle",
        stdZone: "idle",
        bins: [],
        ts: 0,
      };
    }
    if (words <= 0) return this.snapshot(atMs);
    if (this.startedAt === null) this.startedAt = atMs;
    const b = Math.floor(atMs / BIN_MS);
    if (this.firstBucket === null || b < this.firstBucket) this.firstBucket = b;
    this.totalWords += words;
    this.samples.push({ startMs: atMs, at: atMs, spanMs: 0, words });
    this.buckets.set(b, (this.buckets.get(b) || 0) + words);
    this.prune(atMs);
    return this.snapshot(atMs);
  }

  ingest(text, isFinal, nowMs = Date.now(), spanMs = DENOM_FLOOR_MS) {
    const words = countWords(text);
    const dur = Math.max(500, Number(spanMs) || DENOM_FLOOR_MS);
    const startMs = Math.max(0, nowMs - dur);
    if (this.startedAt === null && words > 0) this.startedAt = startMs;
    if (isFinal) {
      if (words > 0) {
        const effectiveSpan = Math.max(1, nowMs - startMs);
        const firstB = Math.floor(startMs / BIN_MS);
        const lastB = Math.floor(Math.max(startMs, nowMs - 1e-6) / BIN_MS);
        if (this.firstBucket === null || firstB < this.firstBucket) this.firstBucket = firstB;
        for (let b = firstB; b <= lastB; b++) {
          const bStart = b * BIN_MS;
          const bEnd = bStart + BIN_MS;
          const overlap = Math.min(nowMs, bEnd) - Math.max(startMs, bStart);
          if (overlap > 0) {
            const share = words * (overlap / effectiveSpan);
            this.buckets.set(b, (this.buckets.get(b) || 0) + share);
          }
        }
        this.totalWords += words;
        this.samples.push({ startMs, at: nowMs, spanMs: effectiveSpan, words });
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
    const minBucket = Math.floor(nowMs / BIN_MS) - BINS - 2;
    for (const k of this.buckets.keys()) {
      if (k < minBucket) this.buckets.delete(k);
    }
  }

  snapshot(nowMs = Date.now()) {
    this.prune(nowMs);
    if (this.startedAt === null) {
      return {
        wpm: 0,
        wpm_avg: 0,
        target: TARGET_WPM,
        delta: -TARGET_WPM,
        zone: "idle",
        words: 0,
        mean: 0,
        std: null,
        meanZone: "idle",
        stdZone: "idle",
        bins: [],
        ts: Math.round(nowMs),
      };
    }
    const cutoff = nowMs - this.windowMs;
    let windowWords = this.interimWords;
    for (const s of this.samples) {
      if (s.spanMs > 0) {
        const overlap = Math.min(nowMs, s.at) - Math.max(cutoff, s.startMs);
        if (overlap > 0) {
          windowWords += s.words * (overlap / s.spanMs);
        }
      } else if (s.at >= cutoff && s.at <= nowMs) {
        windowWords += s.words;
      }
    }
    const elapsedWindowMs = Math.min(this.windowMs, Math.max(DENOM_FLOOR_MS, nowMs - this.startedAt));
    const mean = windowWords > 0 ? Math.max(0, Math.round((windowWords * 60_000) / elapsedWindowMs)) : 0;
    const totalElapsedMs = Math.max(DENOM_FLOOR_MS, nowMs - this.startedAt);
    const allWords = this.totalWords + this.interimWords;
    const wpm_avg = allWords > 0 ? Math.max(0, Math.round((allWords * 60_000) / totalElapsedMs)) : 0;

    const currentBucket = Math.floor(nowMs / BIN_MS);
    const bins = [];
    if (this.firstBucket !== null && currentBucket > this.firstBucket) {
      const startBucket = Math.max(this.firstBucket, currentBucket - BINS);
      const mult = 60_000 / BIN_MS;
      for (let b = startBucket; b < currentBucket; b++) {
        bins.push(Math.round((this.buckets.get(b) || 0) * mult));
      }
    }
    const std = sampleStd(bins);

    return {
      wpm: mean,
      wpm_avg,
      target: TARGET_WPM,
      delta: mean - TARGET_WPM,
      zone: paceZone(mean),
      words: allWords,
      mean,
      std,
      meanZone: meanZone(mean),
      stdZone: stdZone(std),
      bins,
      ts: Math.round(nowMs),
    };
  }
}
