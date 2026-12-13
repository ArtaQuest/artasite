/**
 * Pure, DOM-free audio helpers for 1:1 WebRTC calls and ArtaCast studio episodes.
 *
 * Kept in a zero-import module so Node's native test runner (`node --test`) can test
 * Opus parameter selection, dynamic AGC toggling, and mouth-to-ear latency math
 * without loading browser-only modules. Re-exported from `lib/webrtc.ts`.
 */

export type AudioSendMode = "audio" | "low" | "full";

/** Opus ceiling per mode for ordinary calls, bits/s. */
export const AUDIO_BPS: Record<AudioSendMode, number> = {
  audio: 32000,
  low: 24000,
  full: 32000,
};

/** Opus ceiling for ArtaCast studio episodes, bits/s. */
export const STUDIO_AUDIO_BPS = 128000;

/** Named mouth-to-ear latency budget constants (milliseconds), matching plan §3B. */
export const AUDIO_CAPTURE_FIXED_MS = 15;
export const AUDIO_PACKETIZE_FIXED_MS = 10;
export const AUDIO_PLAYOUT_FIXED_MS = 15;
export const AUDIO_NETWORK_BUDGET_MS = 60;
export const AUDIO_JITTER_BUDGET_MS = 20;
export const AUDIO_LATENCY_TARGET_MS = 150;

export type AudioTrackLike = {
  applyConstraints(constraints: MediaTrackConstraints): Promise<void>;
  readyState?: string;
};

export type StatsReportLike = {
  forEach(callback: (report: unknown) => void): void;
};

export type AudioLatencyOptions = {
  /** Optional `MediaTrackSettings.latency` in seconds; overrides `AUDIO_CAPTURE_FIXED_MS` when valid. */
  captureLatencySec?: number;
};

export type AudioLatencyBreakdown = {
  totalMs: number;
  networkMs: number;
  jitterMs: number;
  fixedMs: number;
  /** True when either RTT or jitter stats were absent and fell back to the fixed budget. */
  degraded: boolean;
};

/**
 * Microphone capture constraints. Mono 48 kHz with 10 ms target capture latency.
 * AGC is enabled for ordinary calls and disabled when opening a mic during an active
 * ArtaCast studio episode so the opening seconds never pump before `setStudioAudio()` lands.
 */
export function micConstraints(studio: boolean): MediaTrackConstraints {
  return {
    echoCancellation: true,
    noiseSuppression: true,
    autoGainControl: !studio,
    channelCount: { ideal: 1 },
    sampleRate: { ideal: 48000 },
    latency: { ideal: 0.01 },
  } as MediaTrackConstraints;
}

/**
 * Dynamically toggle microphone Auto Gain Control for ArtaCast studio episodes.
 * Wired from `RoomCall.tsx` by Neon A (`ART-M1`).
 *
 * - `on = true`: disables AGC (`{ autoGainControl: false }`) so recordings never pump.
 * - `on = false`: restores AGC (`{ autoGainControl: true }`) for ordinary calls.
 *
 * Never throws or rejects; returns `true` if constraints were applied, `false` otherwise.
 */
export async function setStudioAudio(
  track: AudioTrackLike | null | undefined,
  on: boolean,
): Promise<boolean> {
  if (!track || track.readyState === "ended" || typeof track.applyConstraints !== "function") {
    return false;
  }
  try {
    await track.applyConstraints({ autoGainControl: !on });
    return true;
  } catch {
    return false;
  }
}

/**
 * Pure Opus SDP `a=fmtp` parameter table.
 * Studio fidelity (128 kbps, DTX off, 48 kHz) applies when `studio && mode === "full"`.
 */
export function opusParams(mode: AudioSendMode, studio: boolean): Record<string, string> {
  if (studio && mode === "full") {
    return {
      ptime: "10",
      minptime: "10",
      useinbandfec: "1",
      usedtx: "0",
      stereo: "0",
      "sprop-stereo": "0",
      maxplaybackrate: "48000",
      "sprop-maxcapturerate": "48000",
      maxaveragebitrate: String(STUDIO_AUDIO_BPS),
    };
  }
  const p: Record<string, string> = {
    ptime: "10",
    minptime: "10",
    useinbandfec: "1",
    usedtx: "1",
    stereo: "0",
    "sprop-stereo": "0",
    maxaveragebitrate: String(AUDIO_BPS[mode]),
  };
  if (mode !== "full") p.maxplaybackrate = "24000";
  return p;
}

function finiteNonNeg(v: unknown): number | null {
  return typeof v === "number" && Number.isFinite(v) && v >= 0 ? v : null;
}

/**
 * Compute estimated end-to-end mouth-to-ear audio latency (ms) from a `getStats()` report.
 * Returns `null` when neither audio RTT nor audio jitter-buffer evidence is present.
 */
export function computeAudioLatencyMs(
  stats: StatsReportLike | null | undefined,
  opts?: AudioLatencyOptions,
): AudioLatencyBreakdown | null {
  if (!stats || typeof stats.forEach !== "function") return null;

  let networkMs: number | null = null;
  let jitterMs: number | null = null;

  stats.forEach((raw) => {
    if (!raw || typeof raw !== "object") return;
    const r = raw as Record<string, unknown>;
    const kind = r.kind ?? r.mediaType;
    if (kind !== "audio") return;

    if (r.type === "remote-inbound-rtp") {
      const rttSec = finiteNonNeg(r.roundTripTime);
      if (rttSec !== null) {
        const oneWay = (rttSec / 2) * 1000;
        networkMs = networkMs === null ? oneWay : Math.max(networkMs, oneWay);
      }
    } else if (r.type === "inbound-rtp") {
      const delaySec = finiteNonNeg(r.jitterBufferDelay);
      const emitted = finiteNonNeg(r.jitterBufferEmittedCount);
      if (delaySec !== null && emitted !== null && emitted > 0) {
        const avgMs = (delaySec / emitted) * 1000;
        jitterMs = jitterMs === null ? avgMs : Math.max(jitterMs, avgMs);
      }
    }
  });

  if (networkMs === null && jitterMs === null) return null;

  const degraded = networkMs === null || jitterMs === null;
  const resolvedNetwork = Math.round(networkMs ?? AUDIO_NETWORK_BUDGET_MS);
  const resolvedJitter = Math.round(jitterMs ?? AUDIO_JITTER_BUDGET_MS);

  const capSec = finiteNonNeg(opts?.captureLatencySec);
  const captureMs = capSec !== null && capSec <= 1 ? capSec * 1000 : AUDIO_CAPTURE_FIXED_MS;
  const fixedMs = Math.round(captureMs + AUDIO_PACKETIZE_FIXED_MS + AUDIO_PLAYOUT_FIXED_MS);

  return {
    totalMs: resolvedNetwork + resolvedJitter + fixedMs,
    networkMs: resolvedNetwork,
    jitterMs: resolvedJitter,
    fixedMs,
    degraded,
  };
}
