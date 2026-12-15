import {
  AccelAlertTracker,
  LivePaceMeter,
  PACE_TARGETS,
  RelayClockAligner,
  countSpokenWords,
  type AccelDirection,
  type AccelState,
} from "./pace-meter.ts";
import { RoomWpmStats, type SpeakerWpmStat } from "./wpm-stats.ts";

export const RELAY_DEDUPE_FINAL_MS = 3500;
export const RELAY_DEDUPE_INTERIM_MS = 6000;
export const INTERIM_EXPIRE_MS = 6000;

export type TranscriptLine = {
  id: string;
  uid: number;
  speaker: string;
  text: string;
  startMs: number;
  endMs: number;
  words: number;
};

export type InterimLine = {
  uid: number;
  speaker: string;
  text: string;
  updatedAt: number;
};

export type CaptionPacket = {
  t: "caption";
  id: string;
  text: string;
  final: boolean;
  startMs: number;
  endMs: number;
};

export type RelayTranscriptEvent = {
  text?: string;
  final?: boolean;
  start_s?: number;
  end_s?: number;
};

export type LivePaceMeta = {
  warmingUp: boolean;
  feltSpeedWpm: number | null;
  feltAccelWpmPerS: number | null;
  accelState: AccelState;
  accelDirection: AccelDirection;
};

export const INITIAL_PACE_META: LivePaceMeta = {
  warmingUp: false,
  feltSpeedWpm: null,
  feltAccelWpmPerS: null,
  accelState: "warmup",
  accelDirection: "flat",
};

export type TickResult = {
  interimsChanged: boolean;
  totalWords: number;
  sessionAvg: number;
  wpmStats: Record<number, SpeakerWpmStat>;
  myStat: SpeakerWpmStat | undefined;
  meterTicked: boolean;
  warmingUpOnly: boolean;
  wpm: number;
  feltSpeedWpm: number | null;
  feltAccelWpmPerS: number | null;
  accelState: AccelState;
  accelDirection: AccelDirection;
  warmingUp: boolean;
  speakerWpm: Record<number, number>;
};

/**
 * Pure stateful core for `useLiveTranscript`: manages per-speaker `LivePaceMeter`s,
 * `RoomWpmStats`, browser-vs-relay (`uid: 0`) deduplication, and 1 Hz ticking on a
 * single `Date.now()` call clock.
 */
export class LiveTranscriptEngine {
  lines: TranscriptLine[] = [];
  interims: Record<number, InterimLine> = {};

  private callStartedAt: number;
  private nowFn: () => number;
  private meters = new Map<number, LivePaceMeter>();
  private meterOriginRelMs: number | null = null;
  private relayClock = new RelayClockAligner();
  private accelTracker = new AccelAlertTracker();
  private lastTickSec = 0;
  private firstSpeechAt = 0;
  private lastBrowserSpeechAt = 0;
  private stats: RoomWpmStats;
  private seenFinalIds = new Set<string>();

  constructor(callStartedAt: number, nowFn: () => number = () => Date.now()) {
    this.callStartedAt = callStartedAt;
    this.nowFn = nowFn;
    this.stats = new RoomWpmStats(() => this.nowFn());
  }

  setCallStartedAt(ms: number): void {
    this.callStartedAt = ms;
  }

  private meterFor(uid: number): LivePaceMeter {
    let m = this.meters.get(uid);
    if (!m) {
      m = new LivePaceMeter({ displayDelayS: PACE_TARGETS.displayDelayS });
      this.meters.set(uid, m);
    }
    return m;
  }

  /**
   * Returns true when any non-relay (`uid !== 0`) browser speaker has an active interim,
   * a recently finalized line (< 3.5 s), or recent browser speech activity (< 3.5 s).
   */
  hasRecentBrowserSpeech(now: number = this.nowFn()): boolean {
    if (this.lastBrowserSpeechAt > 0 && now - this.lastBrowserSpeechAt < RELAY_DEDUPE_FINAL_MS) {
      return true;
    }
    for (const im of Object.values(this.interims)) {
      if (im.uid !== 0 && now - im.updatedAt < RELAY_DEDUPE_INTERIM_MS) {
        return true;
      }
    }
    for (let i = this.lines.length - 1; i >= 0; i -= 1) {
      const l = this.lines[i];
      if (l.uid !== 0 && now - (this.callStartedAt + l.endMs) < RELAY_DEDUPE_FINAL_MS) {
        return true;
      }
    }
    return false;
  }

  clearInterimFor(uid: number): boolean {
    this.meters.get(uid)?.clearInterim();
    if (!(uid in this.interims)) return false;
    const next = { ...this.interims };
    delete next[uid];
    this.interims = next;
    return true;
  }

  /**
   * Ingest a browser, peer, or relay (`uid === 0`) caption.
   * All `uid === 0` captions (both interims and finals) pass through `hasRecentBrowserSpeech`
   * so relay captions never duplicate browser captions or double-count WPM, and `uid === 0`
   * only ever touches meter `0` (never other speakers' meters).
   */
  ingestCaption(
    uid: number,
    speaker: string,
    pkt: Omit<CaptionPacket, "t">,
    now: number = this.nowFn(),
  ): boolean {
    const clean = pkt.text.trim();
    if (!clean) {
      if (!pkt.final) this.clearInterimFor(uid);
      return false;
    }

    if (uid === 0 && this.hasRecentBrowserSpeech(now)) {
      this.clearInterimFor(0);
      return false;
    }

    const startMs = Math.max(0, Number.isFinite(pkt.startMs) ? pkt.startMs : 0);
    const endMs = Math.max(startMs + 100, Number.isFinite(pkt.endMs) ? pkt.endMs : startMs + 800);
    const words = countSpokenWords(clean);

    if (words > 0) {
      if (uid !== 0) {
        this.lastBrowserSpeechAt = now;
        this.clearInterimFor(0);
      }
      if (!this.firstSpeechAt) {
        this.firstSpeechAt = Math.max(1, now - Math.max(1000, endMs - startMs));
      }
      if (this.meterOriginRelMs === null) {
        this.meterOriginRelMs = startMs;
      }
    }

    const originMs = this.meterOriginRelMs ?? startMs;
    const meterStartS = Math.max(0, (startMs - originMs) / 1000);
    const meterEndS = Math.max(meterStartS + 0.1, (endMs - originMs) / 1000);

    if (pkt.final) {
      this.meters.get(uid)?.clearInterim();
      if (words > 0) {
        if (!this.seenFinalIds.has(pkt.id)) {
          this.seenFinalIds.add(pkt.id);
          if (this.seenFinalIds.size > 1000) {
            const oldest = this.seenFinalIds.values().next().value;
            if (oldest !== undefined) this.seenFinalIds.delete(oldest);
          }
          this.meterFor(uid).pushPhrase(words, meterStartS, meterEndS);
          const spanMs = endMs > startMs ? endMs - startMs : undefined;
          this.stats.pushWords(uid, words, now, spanMs);
        }
        if (!this.lines.some((x) => x.id === pkt.id)) {
          const entry: TranscriptLine = {
            id: pkt.id,
            uid,
            speaker,
            text: clean,
            startMs,
            endMs: Math.max(startMs + 800, endMs),
            words,
          };
          this.lines = [...this.lines.slice(-399), entry];
        }
      }
      this.clearInterimFor(uid);
    } else {
      if (words > 0) {
        this.meterFor(uid).setInterim(words, meterStartS, meterEndS);
      } else {
        this.meters.get(uid)?.clearInterim();
      }
      this.interims = {
        ...this.interims,
        [uid]: { uid, speaker, text: clean, updatedAt: now },
      };
    }

    return true;
  }

  ingestRelay(ev: RelayTranscriptEvent, now: number = this.nowFn()): boolean {
    const text = (ev.text || "").trim();
    if (!text) return false;
    if (this.hasRecentBrowserSpeech(now)) {
      this.clearInterimFor(0);
      return false;
    }
    const relNowS = Math.max(0, (now - this.callStartedAt) / 1000);
    const aligned = this.relayClock.align(ev.start_s, ev.end_s, relNowS, !!ev.final);
    return this.ingestCaption(
      0,
      "Live mix",
      {
        id: `relay-${aligned.startMs}-${ev.final ? "f" : "i"}`,
        text,
        final: !!ev.final,
        startMs: aligned.startMs,
        endMs: aligned.endMs,
      },
      now,
    );
  }

  tick(now: number = this.nowFn(), meUid = 0): TickResult {
    const relNowMs = Math.max(0, now - this.callStartedAt);

    // Expire stale interim lines (> 6 s without update) and clear them from the meter
    let prunedInterims: Record<number, InterimLine> | null = null;
    for (const [k, v] of Object.entries(this.interims)) {
      if (now - v.updatedAt > INTERIM_EXPIRE_MS) {
        if (!prunedInterims) prunedInterims = { ...this.interims };
        const uid = Number(k);
        delete prunedInterims[uid];
        this.meters.get(uid)?.clearInterim();
      }
    }
    const interimsChanged = prunedInterims !== null;
    if (prunedInterims) {
      this.interims = prunedInterims;
    }

    let totalWords = 0;
    for (const l of this.lines) totalWords += l.words;
    for (const im of Object.values(this.interims)) totalWords += countSpokenWords(im.text);

    const firstAt = this.firstSpeechAt;
    const sessionAvg =
      firstAt > 0 && totalWords > 0
        ? Math.round((totalWords * 60_000) / Math.max(4000, now - firstAt))
        : 0;

    this.stats.tick(now);
    const wpmStats = this.stats.snapshot();
    const myStat = wpmStats[meUid];

    const originMs = this.meterOriginRelMs;
    if (originMs === null) {
      return {
        interimsChanged,
        totalWords,
        sessionAvg,
        wpmStats,
        myStat,
        meterTicked: false,
        warmingUpOnly: false,
        wpm: 0,
        feltSpeedWpm: null,
        feltAccelWpmPerS: null,
        accelState: "warmup",
        accelDirection: "flat",
        warmingUp: false,
        speakerWpm: {},
      };
    }

    const sec = Math.floor((relNowMs - originMs) / 1000);
    if (sec < 1) {
      return {
        interimsChanged,
        totalWords,
        sessionAvg,
        wpmStats,
        myStat,
        meterTicked: false,
        warmingUpOnly: firstAt > 0,
        wpm: 0,
        feltSpeedWpm: null,
        feltAccelWpmPerS: null,
        accelState: "warmup",
        accelDirection: "flat",
        warmingUp: firstAt > 0,
        speakerWpm: {},
      };
    }

    if (sec <= this.lastTickSec) {
      return {
        interimsChanged,
        totalWords,
        sessionAvg,
        wpmStats,
        myStat,
        meterTicked: false,
        warmingUpOnly: false,
        wpm: 0,
        feltSpeedWpm: null,
        feltAccelWpmPerS: null,
        accelState: "warmup",
        accelDirection: "flat",
        warmingUp: false,
        speakerWpm: {},
      };
    }

    this.lastTickSec = sec;

    // Exclude uid 0 (mixed relay audio) whenever per-speaker meters exist so speech is never double-counted
    let hasPerSpeakerMeter = false;
    for (const uid of this.meters.keys()) {
      if (uid !== 0) {
        hasPerSpeakerMeter = true;
        break;
      }
    }

    let localFeltSum = 0;
    let hasLocalFelt = false;
    let localAccelSum = 0;
    let hasLocalAccel = false;
    let relayFelt: number | null = null;
    let relayAccel: number | null = null;
    const speakerWpm: Record<number, number> = {};

    for (const [uid, meter] of this.meters.entries()) {
      const reading = meter.tick(sec);
      if (uid === 0) {
        relayFelt = reading.feltSpeedWpm;
        relayAccel = reading.feltAccelWpmPerS;
        if (!hasPerSpeakerMeter && reading.feltSpeedWpm !== null) {
          speakerWpm[0] = Math.round(reading.feltSpeedWpm);
        }
      } else {
        if (reading.feltSpeedWpm !== null) {
          hasLocalFelt = true;
          localFeltSum += reading.feltSpeedWpm;
          speakerWpm[uid] = Math.round(reading.feltSpeedWpm);
        }
        if (reading.feltAccelWpmPerS !== null) {
          hasLocalAccel = true;
          localAccelSum += reading.feltAccelWpmPerS;
        }
      }
    }

    const feltSpeedWpm = hasPerSpeakerMeter ? (hasLocalFelt ? localFeltSum : null) : relayFelt;
    const feltAccelWpmPerS = hasPerSpeakerMeter ? (hasLocalAccel ? localAccelSum : null) : relayAccel;
    const evalAccel = this.accelTracker.update(feltAccelWpmPerS);
    const warmingUp = feltSpeedWpm === null && (firstAt > 0 || this.meters.size > 0);
    const wpm = feltSpeedWpm !== null ? Math.round(feltSpeedWpm) : 0;

    return {
      interimsChanged,
      totalWords,
      sessionAvg,
      wpmStats,
      myStat,
      meterTicked: true,
      warmingUpOnly: false,
      wpm,
      feltSpeedWpm,
      feltAccelWpmPerS,
      accelState: evalAccel.state,
      accelDirection: evalAccel.direction,
      warmingUp,
      speakerWpm,
    };
  }

  clear(): void {
    this.lines = [];
    this.interims = {};
    this.meters.clear();
    this.meterOriginRelMs = null;
    this.relayClock.reset();
    this.accelTracker.reset();
    this.lastTickSec = 0;
    this.firstSpeechAt = 0;
    this.lastBrowserSpeechAt = 0;
    this.stats.clear();
    this.seenFinalIds.clear();
  }
}
