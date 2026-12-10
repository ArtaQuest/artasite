import { useEffect, useRef } from "react";
import type { TranscriptLine } from "../../lib/live-transcript";
import { paceSpeakerId, type SpeechStreamAdapter, type WordToken } from "./neonCStats";

/**
 * Final transcript lines → word tokens on `performance.now()`.
 *
 * Peer captions carry a start offset from *their* call clock, so those numbers are not stamped
 * through. The token is marked at the moment this page first sees the line, which is the same
 * monotonic clock `NeonCMeters` passes to `tick`.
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
      const token: WordToken = {
        speakerId: paceSpeakerId(line.uid, hostUid),
        text,
        timestampMs: performance.now(),
      };
      for (const fn of listenersRef.current) fn(token);
    }
  }, [enabled, lines, hostUid]);

  return adapterRef.current;
}
