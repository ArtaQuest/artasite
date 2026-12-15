import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from "react";
import type { RelayTranscriptMsg } from "./cast-live";
import {
  INITIAL_PACE_META,
  LiveTranscriptEngine,
  type CaptionPacket,
  type InterimLine,
  type LivePaceMeta,
  type TranscriptLine,
} from "./live-transcript-engine";
import {
  PACE_TARGETS,
  countSpokenWords,
  type AccelDirection,
  type AccelState,
} from "./pace-meter";
import type { SpeakerWpmStat } from "./wpm-stats";

export {
  countSpokenWords,
  LiveTranscriptEngine,
  PACE_TARGETS,
  type AccelDirection,
  type AccelState,
  type CaptionPacket,
  type InterimLine,
  type LivePaceMeta,
  type TranscriptLine,
};

export const TARGET_WPM = PACE_TARGETS.meanTarget;

export type PaceZone = "idle" | "slow" | "target" | "fast";
export type AsrStatus = "unsupported" | "listening" | "error" | "off";

export function classifyPace(wpm: number): PaceZone {
  if (wpm <= 0) return "idle";
  if (wpm < PACE_TARGETS.meanGreenMin) return "slow";
  if (wpm <= PACE_TARGETS.meanGreenMax) return "target";
  return "fast";
}

function fmtMmSs(ms: number): string {
  const totalSec = Math.max(0, Math.floor(ms / 1000));
  const h = Math.floor(totalSec / 3600);
  const m = Math.floor((totalSec % 3600) / 60);
  const s = totalSec % 60;
  return (h > 0 ? `${String(h).padStart(2, "0")}:` : "") + `${String(m).padStart(2, "0")}:${String(s).padStart(2, "0")}`;
}

function fmtVttTime(ms: number): string {
  const clamped = Math.max(0, Math.round(ms));
  const h = Math.floor(clamped / 3_600_000);
  const m = Math.floor((clamped % 3_600_000) / 60_000);
  const s = Math.floor((clamped % 60_000) / 1000);
  const milli = clamped % 1000;
  return `${String(h).padStart(2, "0")}:${String(m).padStart(2, "0")}:${String(s).padStart(2, "0")}.${String(milli).padStart(3, "0")}`;
}

export function formatPlainTranscript(lines: TranscriptLine[]): string {
  return lines
    .map((l) => `[${fmtMmSs(l.startMs)}] ${l.speaker}: ${l.text}`)
    .join("\n");
}

export function formatWebVtt(lines: TranscriptLine[]): string {
  if (!lines.length) return "";
  const blocks = lines.map((l) => {
    const start = Math.max(0, l.startMs);
    const end = Math.max(start + 1200, l.endMs);
    const safeSpeaker = l.speaker.replace(/[<>]/g, "").trim() || "Speaker";
    const safeText = l.text.replace(/-->/g, "->").trim();
    return `${fmtVttTime(start)} --> ${fmtVttTime(end)}\n<v ${safeSpeaker}>${safeText}`;
  });
  return `WEBVTT\n\n${blocks.join("\n\n")}\n`;
}

// ── Relay ASR event bus + latest session snapshot (read by LivePanel / recorders on Stop) ──

type RelayListener = (ev: RelayTranscriptMsg) => void;
const relayListeners = new Set<RelayListener>();

export function emitRelayTranscript(ev: RelayTranscriptMsg): void {
  for (const fn of relayListeners) fn(ev);
}

export function subscribeRelayTranscript(fn: RelayListener): () => void {
  relayListeners.add(fn);
  return () => { relayListeners.delete(fn); };
}

let latestPaceMeta: LivePaceMeta = INITIAL_PACE_META;
const paceMetaListeners = new Set<() => void>();

function setLatestPaceMeta(next: LivePaceMeta): void {
  if (
    latestPaceMeta.warmingUp === next.warmingUp &&
    latestPaceMeta.feltSpeedWpm === next.feltSpeedWpm &&
    latestPaceMeta.feltAccelWpmPerS === next.feltAccelWpmPerS &&
    latestPaceMeta.accelState === next.accelState &&
    latestPaceMeta.accelDirection === next.accelDirection
  ) {
    return;
  }
  latestPaceMeta = next;
  for (const fn of paceMetaListeners) fn();
}

function subscribePaceMeta(fn: () => void): () => void {
  paceMetaListeners.add(fn);
  return () => { paceMetaListeners.delete(fn); };
}

export function useLivePaceMeta(): LivePaceMeta {
  return useSyncExternalStore(subscribePaceMeta, () => latestPaceMeta, () => INITIAL_PACE_META);
}

export type TranscriptSnapshot = {
  wpm: number;
  avgWpm: number;
  meanWpm: number;
  stdWpm: number;
  feltSpeedWpm: number | null;
  feltAccelWpmPerS: number | null;
  totalWords: number;
  plain: string;
  vtt: string;
  lines: TranscriptLine[];
};

const INITIAL_SNAPSHOT: TranscriptSnapshot = {
  wpm: 0,
  avgWpm: 0,
  meanWpm: 0,
  stdWpm: 0,
  feltSpeedWpm: null,
  feltAccelWpmPerS: null,
  totalWords: 0,
  plain: "",
  vtt: "",
  lines: [],
};

let latestSnapshot: TranscriptSnapshot = INITIAL_SNAPSHOT;

export function currentTranscriptSnapshot(): TranscriptSnapshot {
  return latestSnapshot;
}

// Minimal Web Speech API typing across Chromium / Safari / Edge
type SpeechRecResult = {
  isFinal: boolean;
  0: { transcript: string };
};
type SpeechRecEvent = {
  resultIndex: number;
  results: ArrayLike<SpeechRecResult>;
};
type SpeechRecInstance = {
  continuous: boolean;
  interimResults: boolean;
  lang: string;
  onresult: ((ev: SpeechRecEvent) => void) | null;
  onerror: ((ev: { error?: string }) => void) | null;
  onend: (() => void) | null;
  start: (audioTrack?: MediaStreamTrack) => void;
  stop: () => void;
};
type SpeechRecCtor = new () => SpeechRecInstance;

function speechRecognitionCtor(): SpeechRecCtor | null {
  if (typeof window === "undefined") return null;
  const w = window as unknown as {
    SpeechRecognition?: SpeechRecCtor;
    webkitSpeechRecognition?: SpeechRecCtor;
  };
  return w.SpeechRecognition || w.webkitSpeechRecognition || null;
}

export function speechRecognitionSupported(): boolean {
  return !!speechRecognitionCtor();
}

function statsEqual(
  a: Record<number, SpeakerWpmStat>,
  b: Record<number, SpeakerWpmStat>,
): boolean {
  const ka = Object.keys(a);
  const kb = Object.keys(b);
  if (ka.length !== kb.length) return false;
  for (const k of ka) {
    const sa = a[Number(k)];
    const sb = b[Number(k)];
    if (!sb || sa.n !== sb.n || sa.mean !== sb.mean || sa.std !== sb.std) return false;
  }
  return true;
}

/**
 * Dual-source realtime auto-transcript & TEDx-calibrated 150 WPM pacing hook:
 *   1. Local browser SpeechRecognition on each participant's unmuted mic, shared over WebRTC
 *      RTCDataChannel (~15ms, speaker-attributed, zero database writes).
 *   2. Azure live relay faster-whisper stream events (`emitRelayTranscript`) when streaming live,
 *      providing server-side fallback/coverage whenever browser SpeechRecognition is unavailable.
 *
 * Uses `LivePaceMeter({ displayDelayS: 2 })` per speaker anchored to the meter's own speech start
 * on one unified `Date.now()` call clock, feeding both final phrases and interim hypotheses. Needle
 * displays the 30 s trailing speed (`feltSpeedWpm`) updated once per second with no extra EMA;
 * warm-up holds speed for the first 30 s and acceleration for the first 40 s (and resets on Clear).
 */
export function useLiveTranscript({
  enabled,
  micOn,
  me,
  myName,
  callStartedAt,
  nameFor,
  audioTrack,
  broadcastCaption,
}: {
  enabled: boolean;
  micOn: boolean;
  me: number;
  myName: string;
  callStartedAt: number;
  nameFor: (uid: number) => string;
  audioTrack?: MediaStreamTrack | null;
  broadcastCaption: (pkt: CaptionPacket) => void;
}) {
  const [lines, setLines] = useState<TranscriptLine[]>([]);
  const [interims, setInterims] = useState<Record<number, InterimLine>>({});
  const [wpm, setWpm] = useState(0);
  const [avgWpm, setAvgWpm] = useState(0);
  const [feltSpeedWpm, setFeltSpeedWpm] = useState<number | null>(null);
  const [feltAccelWpmPerS, setFeltAccelWpmPerS] = useState<number | null>(null);
  const [accelState, setAccelState] = useState<AccelState>("warmup");
  const [accelDirection, setAccelDirection] = useState<AccelDirection>("flat");
  const [warmingUp, setWarmingUp] = useState(false);
  const [speakerWpm, setSpeakerWpm] = useState<Record<number, number>>({});
  const [wpmStats, setWpmStats] = useState<Record<number, SpeakerWpmStat>>({});
  const [asrActive, setAsrActive] = useState(false);
  const [asrStatus, setAsrStatus] = useState<AsrStatus>(() =>
    speechRecognitionSupported() ? "off" : "unsupported",
  );
  const [asrError, setAsrError] = useState<string | null>(null);

  const engineRef = useRef<LiveTranscriptEngine | null>(null);
  if (!engineRef.current) {
    engineRef.current = new LiveTranscriptEngine(callStartedAt);
  }
  const nameForRef = useRef(nameFor);
  const myNameRef = useRef(myName);
  const broadcastRef = useRef(broadcastCaption);
  const startRef = useRef(callStartedAt);
  const meRef = useRef(me);

  useEffect(() => {
    nameForRef.current = nameFor;
    myNameRef.current = myName;
    broadcastRef.current = broadcastCaption;
    startRef.current = callStartedAt;
    meRef.current = me;
    engineRef.current?.setCallStartedAt(callStartedAt);
  }, [nameFor, myName, broadcastCaption, callStartedAt, me]);

  // Reset module-level pace/transcript state on unmount so a new call never inherits stale readings
  useEffect(() => () => {
    setLatestPaceMeta(INITIAL_PACE_META);
    latestSnapshot = INITIAL_SNAPSHOT;
  }, []);

  const syncBuffers = useCallback(() => {
    const engine = engineRef.current;
    if (!engine) return;
    setLines((cur) => (cur === engine.lines ? cur : engine.lines));
    setInterims((cur) => (cur === engine.interims ? cur : engine.interims));
  }, []);

  const clearInterimFor = useCallback((uid: number) => {
    const engine = engineRef.current;
    if (!engine) return;
    if (engine.clearInterimFor(uid)) {
      setInterims(engine.interims);
    }
  }, []);

  const ingestCaption = useCallback((uid: number, speaker: string, pkt: Omit<CaptionPacket, "t">) => {
    const engine = engineRef.current;
    if (!engine) return;
    engine.ingestCaption(uid, speaker, pkt);
    syncBuffers();
  }, [syncBuffers]);

  const onPeerCaption = useCallback((uid: number, raw: Record<string, unknown>) => {
    if (typeof raw.text !== "string" || typeof raw.id !== "string") return;
    const speaker = nameForRef.current(uid) || "Guest";
    // Align peer utterance span onto this browser's call clock so all meters share one clock.
    const relNowMs = Math.max(0, Date.now() - startRef.current);
    const rawStart = Number(raw.startMs);
    const rawEnd = Number(raw.endMs);
    const spanMs =
      Number.isFinite(rawStart) && Number.isFinite(rawEnd) && rawEnd > rawStart
        ? Math.min(20_000, Math.max(200, rawEnd - rawStart))
        : 2000;
    const endMs = Math.max(200, relNowMs);
    const startMs = Math.max(0, endMs - spanMs);
    ingestCaption(uid, speaker, {
      id: raw.id,
      text: raw.text,
      final: !!raw.final,
      startMs,
      endMs,
    });
  }, [ingestCaption]);

  // Subscribe to Azure relay server-side faster-whisper transcripts when live streaming
  useEffect(() => {
    if (!enabled) return;
    return subscribeRelayTranscript((ev) => {
      const engine = engineRef.current;
      if (!engine) return;
      engine.ingestRelay(ev);
      syncBuffers();
    });
  }, [enabled, syncBuffers]);

  // Local browser SpeechRecognition loop while mic is on
  useEffect(() => {
    const Ctor = speechRecognitionCtor();
    if (!Ctor) {
      setAsrStatus("unsupported");
      setAsrError(null);
      setAsrActive(false);
      return;
    }
    if (!enabled || !micOn) {
      setAsrStatus("off");
      setAsrError(null);
      setAsrActive(false);
      return;
    }
    let dead = false;
    let rec: SpeechRecInstance | null = null;
    let restartTimer: number | null = null;
    let backoffMs = 0;
    let pendingDelayMs = 350;
    let utterStartedMs = 0;
    let seq = 0;

    const boot = () => {
      if (dead) return;
      try {
        rec = new Ctor();
        rec.continuous = true;
        rec.interimResults = true;
        rec.lang = (typeof navigator !== "undefined" && navigator.language) ? navigator.language : "en-US";
        rec.onresult = (ev) => {
          if (dead) return;
          backoffMs = 0;
          setAsrActive(true);
          setAsrStatus("listening");
          setAsrError(null);
          const nowRel = Math.max(0, Date.now() - startRef.current);
          let interim = "";
          for (let i = ev.resultIndex; i < ev.results.length; i++) {
            const res = ev.results[i];
            const chunk = res?.[0]?.transcript || "";
            if (!chunk.trim()) continue;
            if (!utterStartedMs) utterStartedMs = Math.max(0, nowRel - 1200);
            if (res.isFinal) {
              seq += 1;
              const pkt: CaptionPacket = {
                t: "caption",
                id: `${me}-${Date.now()}-${seq}`,
                text: chunk.trim(),
                final: true,
                startMs: utterStartedMs,
                endMs: Math.max(utterStartedMs + 800, nowRel),
              };
              utterStartedMs = 0;
              ingestCaption(me, myNameRef.current || "You", pkt);
              broadcastRef.current(pkt);
            } else {
              interim += (interim ? " " : "") + chunk.trim();
            }
          }
          if (interim) {
            const startMs = utterStartedMs || Math.max(0, nowRel - 1000);
            const pkt: CaptionPacket = {
              t: "caption",
              id: `${me}-interim`,
              text: interim,
              final: false,
              startMs,
              endMs: Math.max(startMs + 200, nowRel),
            };
            ingestCaption(me, myNameRef.current || "You", pkt);
            broadcastRef.current(pkt);
          } else if (engineRef.current && me in engineRef.current.interims) {
            clearInterimFor(me);
          }
        };
        rec.onerror = (ev) => {
          if (dead) return;
          const code = ev?.error || "unknown";
          if (code === "not-allowed" || code === "service-not-allowed") {
            dead = true;
            setAsrActive(false);
            setAsrStatus("error");
            setAsrError(code);
            return;
          }
          if (code === "no-speech" || code === "aborted") {
            pendingDelayMs = 350;
            return;
          }
          backoffMs = backoffMs ? Math.min(30_000, backoffMs * 2) : 1000;
          pendingDelayMs = backoffMs;
          setAsrActive(false);
          setAsrStatus("error");
          setAsrError(code);
        };
        rec.onend = () => {
          if (dead) return;
          const delay = pendingDelayMs;
          pendingDelayMs = 350;
          restartTimer = window.setTimeout(boot, delay);
        };
        if (audioTrack && audioTrack.readyState !== "ended") {
          try {
            rec.start(audioTrack);
          } catch {
            rec.start();
          }
        } else {
          rec.start();
        }
        setAsrActive(true);
        if (backoffMs === 0) {
          setAsrStatus("listening");
          setAsrError(null);
        }
      } catch {
        setAsrActive(false);
        setAsrStatus("error");
        setAsrError("start-failed");
      }
    };

    const initTimer = window.setTimeout(boot, 80);
    return () => {
      dead = true;
      window.clearTimeout(initTimer);
      if (restartTimer !== null) window.clearTimeout(restartTimer);
      try { rec?.stop(); } catch { /* already stopped */ }
      setAsrActive(false);
    };
  }, [enabled, micOn, me, audioTrack, ingestCaption, clearInterimFor]);

  // 1 Hz LivePaceMeter ticker (30 s trailing feltSpeedWpm, 2 s display delay, no EMA)
  useEffect(() => {
    if (!enabled) return;
    const iv = window.setInterval(() => {
      const engine = engineRef.current;
      if (!engine) return;
      const res = engine.tick(Date.now(), meRef.current);

      if (res.interimsChanged) {
        setInterims(engine.interims);
      }
      setAvgWpm((prev) => (prev === res.sessionAvg ? prev : res.sessionAvg));
      setWpmStats((prev) => (statsEqual(prev, res.wpmStats) ? prev : res.wpmStats));

      if (res.warmingUpOnly) {
        setWarmingUp((prev) => (prev ? prev : true));
        setLatestPaceMeta({
          warmingUp: true,
          feltSpeedWpm: null,
          feltAccelWpmPerS: null,
          accelState: "warmup",
          accelDirection: "flat",
        });
        return;
      }

      if (!res.meterTicked) return;

      setWpm((prev) => (prev === res.wpm ? prev : res.wpm));
      setFeltSpeedWpm((prev) => (prev === res.feltSpeedWpm ? prev : res.feltSpeedWpm));
      setFeltAccelWpmPerS((prev) => (prev === res.feltAccelWpmPerS ? prev : res.feltAccelWpmPerS));
      setAccelState((prev) => (prev === res.accelState ? prev : res.accelState));
      setAccelDirection((prev) => (prev === res.accelDirection ? prev : res.accelDirection));
      setWarmingUp((prev) => (prev === res.warmingUp ? prev : res.warmingUp));
      setSpeakerWpm(res.speakerWpm);

      setLatestPaceMeta({
        warmingUp: res.warmingUp,
        feltSpeedWpm: res.feltSpeedWpm,
        feltAccelWpmPerS: res.feltAccelWpmPerS,
        accelState: res.accelState,
        accelDirection: res.accelDirection,
      });

      const allLines = engine.lines;
      latestSnapshot = {
        wpm: res.wpm,
        avgWpm: res.sessionAvg,
        meanWpm: res.myStat ? res.myStat.mean : 0,
        stdWpm: res.myStat ? res.myStat.std : 0,
        feltSpeedWpm: res.feltSpeedWpm,
        feltAccelWpmPerS: res.feltAccelWpmPerS,
        totalWords: res.totalWords,
        plain: formatPlainTranscript(allLines),
        vtt: formatWebVtt(allLines),
        lines: allLines,
      };
    }, 500);
    return () => window.clearInterval(iv);
  }, [enabled]);

  const clearTranscript = useCallback(() => {
    engineRef.current?.clear();
    setLines([]);
    setInterims({});
    setWpm(0);
    setAvgWpm(0);
    setFeltSpeedWpm(null);
    setFeltAccelWpmPerS(null);
    setAccelState("warmup");
    setAccelDirection("flat");
    setWarmingUp(false);
    setSpeakerWpm({});
    setWpmStats({});
    setLatestPaceMeta(INITIAL_PACE_META);
    latestSnapshot = INITIAL_SNAPSHOT;
  }, []);

  return {
    lines,
    interims: Object.values(interims),
    wpm,
    avgWpm,
    feltSpeedWpm,
    feltAccelWpmPerS,
    accelState,
    accelDirection,
    warmingUp,
    speakerWpm,
    wpmStats,
    asrActive,
    asrStatus,
    asrError,
    onPeerCaption,
    clearTranscript,
  };
}
