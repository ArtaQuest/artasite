/**
 * Stream-level audio track swap helpers for RoomCall (Channel 1 edge audio).
 * Pure logic extracted from RoomCall.tsx so init-time vs runtime fallback handling
 * and track replacement can be unit-tested in plain Node without a DOM.
 */

import { getEdgeHandle, releaseAudioTrack, type TrackControlLike } from "./edge-audio.ts";

export interface AudioTrackStreamLike<T extends TrackControlLike = TrackControlLike> {
  getAudioTracks(): T[];
  addTrack(track: T): void;
  removeTrack(track: T): void;
}

/**
 * Swap an active edge-processed audio track in `stream` back to its raw `sourceTrack` on
 * runtime fallback. Returns `false` (leaving `stream` untouched) when `sourceTrack` does
 * not belong to any edge handle currently in `stream` (e.g. init-time fallback during
 * `openDevice`, before the new track has been installed in `stream`).
 */
export function applyEdgeFallbackToStream<T extends TrackControlLike>(
  stream: AudioTrackStreamLike<T> | null | undefined,
  sourceTrack: T,
  micOn: boolean,
): boolean {
  if (!stream || sourceTrack.readyState === "ended") return false;
  const curAudio = [...stream.getAudioTracks()];
  if (!curAudio.some((t) => (getEdgeHandle(t)?.sourceTrack as unknown) === sourceTrack)) return false;
  if (curAudio.length === 1 && curAudio[0] === sourceTrack) return false;
  for (const t of curAudio) {
    if (t !== sourceTrack) stream.removeTrack(t);
  }
  if (!stream.getAudioTracks().includes(sourceTrack)) stream.addTrack(sourceTrack);
  sourceTrack.enabled = micOn;
  return true;
}

/**
 * Replace the audio track(s) in `stream` with `nextTrack`, releasing and removing any
 * previous tracks without stopping `nextTrack` if it is already present in `stream`.
 */
export function replaceStreamAudioTrack<T extends TrackControlLike>(
  stream: AudioTrackStreamLike<T>,
  nextTrack: T,
  release: (track: T) => void | Promise<void> = releaseAudioTrack,
): void {
  for (const t of [...stream.getAudioTracks()]) {
    if (t !== nextTrack) {
      void release(t);
      stream.removeTrack(t);
    }
  }
  if (!stream.getAudioTracks().includes(nextTrack)) stream.addTrack(nextTrack);
}
