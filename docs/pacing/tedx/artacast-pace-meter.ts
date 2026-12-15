/**
 * ArtaCast pace meter - TypeScript port of tedx-pace/pacing/live_meter.py (v2). Same behaviour, same arithmetic order,
 * so the two produce bit-identical readings for the same event stream (verified by compare_ts_py.py).
 *
 * A causal "car speedometer" for speaking pace. No dependencies; erasable TypeScript only (runs under node >= 22.6 with
 * type stripping, under tsx, and in Vite).
 *
 * Readings, once per second (t = now - displayDelayS is the evaluation time):
 *   speedWpm         words in [t-10, t)  * 6   the raw "10 s speed" (counting noise alone is about +-30 WPM)
 *   accelWpmPerS     (speed(t) - speed(t-10)) / 10                  raw
 *   feltSpeedWpm     words in [t-30, t)  * 2   30 s trailing window: the number to put on the needle
 *   feltAccelWpmPerS (felt(t) - felt(t-10)) / 10                    the acceleration to pace by
 *
 * Input = what ArtaCast's STT can deliver:
 *   push(tS)                      a word with its own timestamp (per-word STT)
 *   pushWords(n, tS)
 *   pushPhrase(n, startS, endS)   a FINAL phrase; words spread evenly over [startS, endS)
 *   setInterim(n, startS, endS)   the utterance in progress; every call REPLACES the previous interim
 *   clearInterim()
 * All times are seconds on ONE clock (e.g. seconds since the show / call started).
 *
 * Usage (see INTEGRATION.md):
 *   const meter = new LivePaceMeter({ displayDelayS: 2 });
 *   // on every STT result:   final ? meter.pushPhrase(n, startS, endS) : meter.setInterim(n, startS, endS);
 *   // every second:          const r = meter.tick(Math.floor(clockS));   // r.feltSpeedWpm, r.feltAccelWpmPerS, null while warming up
 */

export type PaceReading = {
  /** the tick time passed in (wall/audio seconds) */
  t: number;
  /** the evaluation time = t - displayDelayS */
  at: number;
  speedWpm: number | null;
  accelWpmPerS: number | null;
  feltSpeedWpm: number | null;
  feltAccelWpmPerS: number | null;
};

type Phrase = { s: number; e: number; n: number };

function lowerBound(a: number[], x: number): number {
  let lo = 0;
  let hi = a.length;
  while (lo < hi) {
    const mid = (lo + hi) >>> 1;
    if (a[mid] < x) lo = mid + 1;
    else hi = mid;
  }
  return lo;
}

function upperBound(a: number[], x: number): number {
  let lo = 0;
  let hi = a.length;
  while (lo < hi) {
    const mid = (lo + hi) >>> 1;
    if (a[mid] <= x) lo = mid + 1;
    else hi = mid;
  }
  return lo;
}

export class LivePaceMeter {
  readonly windowS: number;
  readonly feltS: number;
  readonly displayDelayS: number;
  private pts: number[] = [];
  private cues: Phrase[] = [];
  private interim: Phrase | null = null;
  private lastK: number | null = null;

  constructor(opts: { windowS?: number; feltS?: number; displayDelayS?: number } = {}) {
    this.windowS = opts.windowS ?? 10;
    this.feltS = opts.feltS ?? 30;
    this.displayDelayS = opts.displayDelayS ?? 0;
  }

  push(wordTimeS: number): void {
    const x = Number(wordTimeS);
    this.pts.splice(upperBound(this.pts, x), 0, x);
  }

  pushWords(n: number, tS: number): void {
    for (let i = 0; i < Math.trunc(n); i += 1) this.push(tS);
  }

  pushPhrase(n: number, startS: number, endS: number): void {
    this.interim = null;
    if (endS > startS && n > 0) this.cues.push({ s: Number(startS), e: Number(endS), n: Number(n) });
  }

  setInterim(n: number, startS: number, endS: number): void {
    this.interim = endS > startS && n > 0 ? { s: Number(startS), e: Number(endS), n: Number(n) } : null;
  }

  clearInterim(): void {
    this.interim = null;
  }

  /** Words with lo <= time < hi (points exactly; phrases by proportional overlap). */
  wordsIn(lo: number, hi: number): number {
    let c = lowerBound(this.pts, hi) - lowerBound(this.pts, lo);
    for (const { s, e, n } of this.cues) {
      const ov = Math.min(e, hi) - Math.max(s, lo);
      if (ov > 0) c += (n * ov) / (e - s);
    }
    if (this.interim) {
      const { s, e, n } = this.interim;
      const ov = Math.min(e, hi) - Math.max(s, lo);
      if (ov > 0) c += (n * ov) / (e - s);
    }
    return c;
  }

  private prune(tEval: number): void {
    const cut = tEval - this.feltS - this.windowS - 1;
    const i = lowerBound(this.pts, cut);
    if (i > 0) this.pts.splice(0, i);
    if (this.cues.length && this.cues.some((c) => c.e <= cut)) this.cues = this.cues.filter((c) => c.e > cut);
  }

  /** Reading at integer second nowS (strictly increasing). Fields are null until enough audio has passed. */
  tick(nowS: number): PaceReading {
    const k = Math.round(nowS);
    if (Math.abs(k - nowS) > 1e-6) throw new Error("tick times must lie on the 1 s grid");
    if (this.lastK !== null && k <= this.lastK) throw new Error("tick times must increase");
    this.lastK = k;
    const W = this.windowS;
    const F = this.feltS;
    const t = k - this.displayDelayS;
    let v: number | null = null;
    let vp: number | null = null;
    let f: number | null = null;
    let fp: number | null = null;
    let a: number | null = null;
    let fa: number | null = null;
    if (t >= W) v = (this.wordsIn(t - W, t) * 60.0) / W;
    if (t >= 2 * W) vp = (this.wordsIn(t - 2 * W, t - W) * 60.0) / W;
    if (t >= F) f = (this.wordsIn(t - F, t) * 60.0) / F;
    if (t >= F + W) fp = (this.wordsIn(t - F - W, t - W) * 60.0) / F;
    if (v !== null && vp !== null) a = (v - vp) / W;
    if (f !== null && fp !== null) fa = (f - fp) / W;
    this.prune(t);
    return { t: nowS, at: t, speedWpm: v, accelWpmPerS: a, feltSpeedWpm: f, feltAccelWpmPerS: fa };
  }
}
