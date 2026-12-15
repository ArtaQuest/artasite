import { useEffect, useRef } from "react";
import type { TranscriptLine } from "../../lib/live-transcript";
import { paceSpeakerId, type SpeechStreamAdapter, type WordToken } from "./neonCStats";

/**
 * Final transcript lines → span-preserving word tokens on `performance.now()`.
 *
 * All lines in `useLiveTranscript` are already aligned onto one call clock (`startMs`, `endMs`).
 * Instead of stamping every word with page-receive arrival time, we anchor the call clock to
 * `performance.now()` once and preserve each utterance's `[startMs, endMs]` span so `NeonCMeters`
 * spreads words evenly across the utterance.
 */
export function useTranscriptSpeechAdapter({
  lines,
  hostUid,
  enabled,
}: {
  lines: readonly TranscriptLine[];
  hostUid: number;
  enabled: boolean;
}): SpeechStreamAdapter {
  const listenersRef = useRef(new Set<(token: WordToken) => void>());
  const seenRef = useRef(new Set<string>());
  const perfOriginRef = useRef<number | null>(null);
  const adapterRef = useRef<SpeechStreamAdapter | null>(null);
  if (!adapterRef.current) {
    adapterRef.current = {
      subscribe(onToken) {
        listenersRef.current.add(onToken);
        return () => {
          listenersRef.current.delete(onToken);
        };
      },
    };
  }

  useEffect(() => {
    if (!enabled) return;
    for (const line of lines) {
      if (seenRef.current.has(line.id)) continue;
      const text = line.text.trim();
      if (!text) continue;
      seenRef.current.add(line.id);

      const nowPerf = performance.now();
      const spanMs = Math.max(200, Math.min(14_000, line.endMs - line.startMs));
      if (perfOriginRef.current === null) {
        perfOriginRef.current = nowPerf - line.endMs;
      }
      const endMs = Math.max(0, perfOriginRef.current + line.endMs);
      const startMs = Math.max(0, Math.min(endMs - 200, perfOriginRef.current + line.startMs));
      const clampedStartMs = Math.max(endMs - spanMs, startMs);

      const token: WordToken = {
        speakerId: paceSpeakerId(line.uid, hostUid),
        text,
        timestampMs: endMs,
        startMs: clampedStartMs,
        endMs,
      };
      for (const fn of listenersRef.current) fn(token);
    }
  }, [enabled, lines, hostUid]);

  return adapterRef.current;
}
