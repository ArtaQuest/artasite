import { useCallback, useEffect, useRef, useState } from "react";
import type { RelayTranscriptMsg } from "./cast-live";
import { RoomWpmStats, type SpeakerWpmStat } from "./wpm-stats";

export const TARGET_WPM = 150;
const WINDOW_MS = 60_000;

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

export type PaceZone = "idle" | "slow" | "target" | "fast";
export type AsrStatus = "unsupported" | "listening" | "error" | "off";

export function countSpokenWords(text: string): number {
  const clean = text.trim();
  if (!clean) return 0;
  return clean.split(/\s+/).filter((w) => /[\p{L}\p{N}]/u.test(w)).length;
}

export function classifyPace(wpm: number): PaceZone {
  if (wpm <= 0) return "idle";
  if (wpm < 120) return "slow";
  if (wpm <= 180) return "target";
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

export type TranscriptSnapshot = {
  wpm: number;
  avgWpm: number;
  meanWpm: number;
  stdWpm: number;
  totalWords: number;
  plain: string;
  vtt: string;
  lines: TranscriptLine[];
};

let latestSnapshot: TranscriptSnapshot = {
  wpm: 0,
  avgWpm: 0,
  meanWpm: 0,
  stdWpm: 0,
  totalWords: 0,
  plain: "",
  vtt: "",
  lines: [],
};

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
 * Dual-source realtime auto-transcript & 150 WPM pacing hook:
 *   1. Local browser SpeechRecognition on each participant's unmuted mic, shared over WebRTC
 *      RTCDataChannel (~15ms, speaker-attributed, zero database writes).
 *   2. Azure live relay faster-whisper stream events (`emitRelayTranscript`) when streaming live,
 *      providing server-side fallback/coverage whenever browser SpeechRecognition is unavailable.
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
  const [speakerWpm, setSpeakerWpm] = useState<Record<number, number>>({});
  const [wpmStats, setWpmStats] = useState<Record<number, SpeakerWpmStat>>({});
  const [asrActive, setAsrActive] = useState(false);
  const [asrStatus, setAsrStatus] = useState<AsrStatus>(() =>
    speechRecognitionSupported() ? "off" : "unsupported",
  );
  const [asrError, setAsrError] = useState<string | null>(null);

  const linesRef = useRef<TranscriptLine[]>([]);
  const interimsRef = useRef<Record<number, InterimLine>>({});
  const statsRef = useRef<RoomWpmStats>(new RoomWpmStats());
  const seenFinalIdsRef = useRef<Set<string>>(new Set());
  const firstSpeechAtRef = useRef(0);
  const relayWpmRef = useRef<{ wpm: number; avg: number; at: number }>({ wpm: 0, avg: 0, at: 0 });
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
  }, [nameFor, myName, broadcastCaption, callStartedAt, me]);

  const ingestCaption = useCallback((uid: number, speaker: string, pkt: Omit<CaptionPacket, "t">) => {
    const clean = pkt.text.trim();
    if (!clean) return;
    const now = Date.now();
    if (!firstSpeechAtRef.current) {
      firstSpeechAtRef.current = Math.max(1, now - Math.max(1000, pkt.endMs - pkt.startMs));
    }
    if (pkt.final) {
      const words = countSpokenWords(clean);
      if (words > 0) {
        if (!seenFinalIdsRef.current.has(pkt.id)) {
          seenFinalIdsRef.current.add(pkt.id);
          if (seenFinalIdsRef.current.size > 1000) {
            const oldest = seenFinalIdsRef.current.values().next().value;
            if (oldest !== undefined) seenFinalIdsRef.current.delete(oldest);
          }
          const spanMs =
            Number.isFinite(pkt.startMs) && Number.isFinite(pkt.endMs) && pkt.endMs > pkt.startMs
              ? pkt.endMs - pkt.startMs
              : undefined;
          statsRef.current.pushWords(uid, words, undefined, spanMs);
        }
        const entry: TranscriptLine = {
          id: pkt.id,
          uid,
          speaker,
          text: clean,
          startMs: Math.max(0, pkt.startMs),
          endMs: Math.max(pkt.startMs + 800, pkt.endMs),
          words,
        };
        setLines((cur) => {
          if (cur.some((x) => x.id === entry.id)) return cur;
          const next = [...cur.slice(-399), entry];
          linesRef.current = next;
          return next;
        });
      }
      setInterims((cur) => {
        if (!(uid in cur)) return cur;
        const next = { ...cur };
        delete next[uid];
        interimsRef.current = next;
        return next;
      });
    } else {
      setInterims((cur) => {
        const next = { ...cur, [uid]: { uid, speaker, text: clean, updatedAt: now } };
        interimsRef.current = next;
        return next;
      });
    }
  }, []);

  const onPeerCaption = useCallback((uid: number, raw: Record<string, unknown>) => {
    if (typeof raw.text !== "string" || typeof raw.id !== "string") return;
    const speaker = nameForRef.current(uid) || "Guest";
    ingestCaption(uid, speaker, {
      id: raw.id,
      text: raw.text,
      final: !!raw.final,
      startMs: Number(raw.startMs) || Math.max(0, Date.now() - startRef.current - 2000),
      endMs: Number(raw.endMs) || Math.max(0, Date.now() - startRef.current),
    });
  }, [ingestCaption]);

  // Subscribe to Azure relay server-side faster-whisper transcripts when live streaming
  useEffect(() => {
    if (!enabled) return;
    return subscribeRelayTranscript((ev) => {
      const now = Date.now();
      if (typeof ev.wpm === "number") {
        relayWpmRef.current = { wpm: ev.wpm, avg: Number(ev.wpm_avg) || 0, at: now };
      }
      const text = (ev.text || "").trim();
      if (!text) return;
      // Avoid duplicating if local/peer browser SpeechRecognition finalized a line in the last 3.5s
      const recentLocal = linesRef.current.some((l) => l.uid !== 0 && now - (startRef.current + l.endMs) < 3500);
      if (recentLocal) return;
      const startMs = ev.start_s != null ? Math.round(ev.start_s * 1000) : Math.max(0, now - startRef.current - 2500);
      const endMs = ev.end_s != null ? Math.round(ev.end_s * 1000) : Math.max(startMs + 1000, now - startRef.current);
      ingestCaption(0, "Live mix", {
        id: `relay-${startMs}-${ev.final ? "f" : "i"}`,
        text,
        final: ev.final,
        startMs,
        endMs,
      });
    });
  }, [enabled, ingestCaption]);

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
            const pkt: CaptionPacket = {
              t: "caption",
              id: `${me}-interim`,
              text: interim,
              final: false,
              startMs: utterStartedMs || Math.max(0, nowRel - 1000),
              endMs: nowRel,
            };
            ingestCaption(me, myNameRef.current || "You", pkt);
            broadcastRef.current(pkt);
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
  }, [enabled, micOn, me, audioTrack, ingestCaption]);

  // Smooth 500ms WPM ticker (rolling 60s window + EMA smoothing for the car speedometer needle)
  useEffect(() => {
    if (!enabled) return;
    let smoothed = 0;
    const iv = window.setInterval(() => {
      const now = Date.now();
      const relNow = Math.max(0, now - startRef.current);
      const cutoffRel = relNow - WINDOW_MS;

      // Expire stale interim lines (> 6s without update)
      const curInterims = interimsRef.current;
      let prunedInterims: Record<number, InterimLine> | null = null;
      for (const [k, v] of Object.entries(curInterims)) {
        if (now - v.updatedAt > 6000) {
          if (!prunedInterims) prunedInterims = { ...curInterims };
          delete prunedInterims[Number(k)];
        }
      }
      if (prunedInterims) {
        interimsRef.current = prunedInterims;
        setInterims(prunedInterims);
      }

      const activeInterims = Object.values(interimsRef.current);
      const allLines = linesRef.current;

      let winWords = 0;
      let totalWords = 0;
      const perSpeakerWords: Record<number, number> = {};

      for (const l of allLines) {
        totalWords += l.words;
        if (l.endMs >= cutoffRel) {
          // Weight partially overlapping utterances proportionally
          const span = Math.max(800, l.endMs - l.startMs);
          const inside = Math.min(span, l.endMs - Math.max(cutoffRel, l.startMs));
          const w = l.words * Math.max(0, Math.min(1, inside / span));
          winWords += w;
          perSpeakerWords[l.uid] = (perSpeakerWords[l.uid] || 0) + w;
        }
      }
      for (const im of activeInterims) {
        const iw = countSpokenWords(im.text);
        winWords += iw;
        totalWords += iw;
        perSpeakerWords[im.uid] = (perSpeakerWords[im.uid] || 0) + iw;
      }

      const firstAt = firstSpeechAtRef.current;
      let rawWpm = 0;
      let sessionAvg = 0;
      const perSpeakerRate: Record<number, number> = {};

      if (firstAt > 0) {
        const winDenomMs = Math.min(WINDOW_MS, Math.max(4000, now - firstAt));
        rawWpm = winWords > 0 ? (winWords * 60_000) / winDenomMs : 0;
        const totalDenomMs = Math.max(4000, now - firstAt);
        sessionAvg = totalWords > 0 ? Math.round((totalWords * 60_000) / totalDenomMs) : 0;
        for (const [uidStr, sw] of Object.entries(perSpeakerWords)) {
          perSpeakerRate[Number(uidStr)] = sw > 0 ? Math.round((sw * 60_000) / winDenomMs) : 0;
        }
      }

      // Fall back to Azure relay WPM when browser ASR produced nothing locally
      if (rawWpm === 0 && now - relayWpmRef.current.at < 8000 && relayWpmRef.current.wpm > 0) {
        rawWpm = relayWpmRef.current.wpm;
        if (sessionAvg === 0) sessionAvg = relayWpmRef.current.avg;
      }

      // Automotive speedometer needle damping: responsive rise, smooth coast-down
      const alpha = rawWpm >= smoothed ? 0.45 : 0.28;
      smoothed = smoothed * (1 - alpha) + rawWpm * alpha;
      if (smoothed < 1 && rawWpm === 0) smoothed = 0;
      const rounded = Math.round(smoothed);

      setWpm((prev) => (prev === rounded ? prev : rounded));
      setAvgWpm((prev) => (prev === sessionAvg ? prev : sessionAvg));
      setSpeakerWpm(perSpeakerRate);
      statsRef.current.tick();
      const nextStats = statsRef.current.snapshot();
      setWpmStats((prev) => (statsEqual(prev, nextStats) ? prev : nextStats));
      const myStat = nextStats[meRef.current];

      latestSnapshot = {
        wpm: rounded,
        avgWpm: sessionAvg,
        meanWpm: myStat ? myStat.mean : 0,
        stdWpm: myStat ? myStat.std : 0,
        totalWords,
        plain: formatPlainTranscript(allLines),
        vtt: formatWebVtt(allLines),
        lines: allLines,
      };
    }, 500);
    return () => window.clearInterval(iv);
  }, [enabled]);

  const clearTranscript = useCallback(() => {
    linesRef.current = [];
    interimsRef.current = {};
    firstSpeechAtRef.current = 0;
    statsRef.current.clear();
    seenFinalIdsRef.current.clear();
    setLines([]);
    setInterims({});
    setWpm(0);
    setAvgWpm(0);
    setSpeakerWpm({});
    setWpmStats({});
  }, []);

  return {
    lines,
    interims: Object.values(interims),
    wpm,
    avgWpm,
    speakerWpm,
    wpmStats,
    asrActive,
    asrStatus,
    asrError,
    onPeerCaption,
    clearTranscript,
  };
}
