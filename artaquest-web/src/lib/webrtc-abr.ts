/**
 * Pure, DOM-free harmonic-mean Adaptive Bitrate (ABR) controller and mobile media policy
 * for 1:1 and mesh WebRTC calls.
 *
 * Kept in a zero-import module so Node's native test runner (`node --test`) can test
 * downlink estimation, `bw` / `vp` / `tile` packet encode/decode, harmonic-mean crossover math,
 * audio-only exemption, hysteresis/ramp stability, and mobile capture/bandwidth/tile policies
 * without loading browser-only modules. Re-exported from `lib/webrtc.ts`.
 */

/** Harmonic-mean scaling factor (plan §3D). Crossover with `ABR_CAP_FACTOR` is r = 19/9 ≈ 2.11:1. */
export const ABR_H_FACTOR = 0.7;

/** Weaker-link cap factor (plan §3D). Engages strictly above 2.11:1 asymmetry. */
export const ABR_CAP_FACTOR = 0.95;

/** Headroom multiplier applied to measured inbound receive rate when loss < 2% and RTT is stable. */
export const ABR_DOWNLINK_HEADROOM = 1.15;

/** Maximum packet loss (%) under which downlink headroom boost is applied. */
export const ABR_HEADROOM_MAX_LOSS_PCT = 2;

/** Maximum sample-to-sample RTT delta (ms) considered stable for downlink headroom boost. */
export const ABR_RTT_STABLE_DELTA_MS = 30;

/** Hysteresis deadband ratio (20%): ignore target changes within ±20% of the applied bitrate. */
export const ABR_HYSTERESIS_RATIO = 0.2;

/** Consecutive degraded samples required before stepping video bitrate down or shedding video. */
export const ABR_DOWN_SAMPLES = 2;

/** Consecutive healthy samples required before ramping video bitrate up or recovering from shed. */
export const ABR_UP_SAMPLES = 4;

/** Minimum viable video bitrate (kbps); below this, shed video to protect audio. */
export const ABR_VIDEO_FLOOR_KBPS = 60;

/** Audio bandwidth reserved first in studio mode (kbps, matches STUDIO_AUDIO_BPS). */
export const ABR_AUDIO_RESERVE_STUDIO_KBPS = 128;

/** Audio bandwidth reserved first in ordinary calls (kbps, matches AUDIO_BPS.full). */
export const ABR_AUDIO_RESERVE_ORDINARY_KBPS = 32;

/** Maximum age (ms) of a peer `bw` report before it is treated as stale and ignored. */
export const ABR_PEER_STALE_MS = 10_000;

/** Mobile uplink cap for `full` mode on Wi-Fi/unknown mobile links (kbps; 50% below desktop 900). */
export const MOBILE_UPLINK_CAP_KBPS = 450;

/** Cellular uplink cap for `full` mode on cellular / 3G links (kbps; 67% below desktop 900). */
export const CELLULAR_UPLINK_CAP_KBPS = 300;

/** Modest starting ABR video target (kbps) on mobile links so first frames never starve audio. */
export const MOBILE_START_VIDEO_KBPS = 250;

/** Modest starting ABR video target (kbps) on cellular links. */
export const CELLULAR_START_VIDEO_KBPS = 180;

/** Low-layer video ceiling (kbps) for non-active / background peer tiles in a mesh. */
export const BACKGROUND_TILE_CAP_KBPS = 120;

/** Frame-rate ceiling (fps) for non-active / background peer tiles. */
export const BACKGROUND_TILE_FPS = 10;

export type FacingMode = "user" | "environment";
export type TileRole = "active" | "background" | "hidden";

export type MobileHintInput = {
  saveData?: boolean;
  effectiveType?: string;
  connectionType?: string;
  downlinkMbps?: number;
  userAgent?: string;
  maxTouchPoints?: number;
  coarsePointer?: boolean;
  screenShortSidePx?: number;
};

export type BwPacket = {
  t: "bw";
  upKbps: number;
  downKbps: number;
  carryingVideo: boolean;
  lossPct: number;
  rttMs: number;
};

export type VideoPausePacket = {
  t: "vp";
  on: boolean;
};

export type TileRolePacket = {
  t: "tile";
  role: TileRole;
};

export type DownlinkSampleInput = {
  bytesReceived: number;
  prevBytesReceived: number | null;
  elapsedSec: number;
  availInKbps?: number;
  lossPct: number;
  rttMs: number;
  prevRttMs: number;
};

export type AbrInput = {
  /** Local uplink estimate (kbps), B_{A,up}. */
  localUpKbps: number;
  /** Peer's reported downlink estimate (kbps), B_{B,down}, or null when absent/stale. */
  peerDownKbps: number | null;
  /** False when the peer is audio-only and must be exempted from dragging down video. */
  peerCarryingVideo: boolean;
  /** Audio bitrate reserved before any video budget is allocated (kbps). */
  audioReserveKbps: number;
  /** Maximum video bitrate ceiling for this peer (kbps). */
  maxVideoKbps: number;
  /** Optional override for minimum viable video bitrate (defaults to ABR_VIDEO_FLOOR_KBPS). */
  videoFloorKbps?: number;
};

export type AbrGovernor = "harmonic" | "cap" | "exempt" | "fallback";

export type AbrResult = {
  cEffKbps: number;
  videoTargetKbps: number;
  shedVideo: boolean;
  exempted: boolean;
  governedBy: AbrGovernor;
};

export type AbrState = {
  appliedVideoKbps: number | null;
  downStreak: number;
  upStreak: number;
  shedStreak: number;
  shedActive: boolean;
};

export type AbrStepOutput = {
  state: AbrState;
  changed: boolean;
};

export type TileVideoPlan = {
  bps: number;
  fps: number;
  scale: number;
  active: boolean;
};

function isFiniteNonNeg(v: unknown): v is number {
  return typeof v === "number" && Number.isFinite(v) && v >= 0;
}

/** True when the connection hints indicate a cellular or constrained mobile radio link. */
export function isCellularConnection(hint: MobileHintInput): boolean {
  if (hint.saveData === true) return true;
  const ct = (hint.connectionType || "").toLowerCase();
  if (ct === "cellular") return true;
  const et = (hint.effectiveType || "").toLowerCase();
  if (et === "slow-2g" || et === "2g" || et === "3g") return true;
  if (isFiniteNonNeg(hint.downlinkMbps) && hint.downlinkMbps > 0 && hint.downlinkMbps < 1.5) return true;
  return false;
}

/**
 * True when the device is a phone/tablet or on a cellular link.
 * Uses `navigator.connection` when available, falling back to `pointer: coarse` (covers phones
 * and iPadOS without catching fine-pointer desktop touchscreens) or a mobile UA hint.
 */
export function isMobileOrCellular(hint: MobileHintInput): boolean {
  if (isCellularConnection(hint)) return true;
  if (hint.coarsePointer === true) return true;
  const ua = hint.userAgent || "";
  if (/Mobile|Android|iPhone|iPad|iPod/i.test(ua)) return true;
  return false;
}

/**
 * Build camera capture constraints for `low` or `full` mode.
 * Always uses `ideal` (never `exact` or hard `max` on mobile frameRate) so single-camera laptops
 * and fixed-30fps mobile sensors degrade quietly instead of throwing `OverconstrainedError`.
 * On mobile, requests 640×360 @ 24 fps ideal with `facingMode: { ideal: facingMode }` (default `"user"`);
 * the 24 fps ceiling is enforced on the encoder via `RTCRtpSender.setParameters()`.
 */
export function mobileCaptureConstraints(
  mode: "low" | "full",
  opts: { mobile?: boolean; facingMode?: FacingMode; deviceId?: string } = {},
): MediaTrackConstraints {
  const facing: FacingMode = opts.facingMode === "environment" ? "environment" : "user";
  const base: MediaTrackConstraints = mode === "low"
    ? {
      width: { ideal: 320 },
      height: { ideal: 180 },
      frameRate: opts.mobile ? { ideal: 12 } : { ideal: 12, max: 15 },
      facingMode: { ideal: facing },
    }
    : {
      width: { ideal: 640 },
      height: { ideal: 360 },
      frameRate: opts.mobile ? { ideal: 24 } : { ideal: 24, max: 30 },
      facingMode: { ideal: facing },
    };
  if (opts.deviceId) {
    return { ...base, deviceId: { ideal: opts.deviceId } };
  }
  return base;
}

/**
 * Effective total video uplink budget (kbps) for this device.
 * Desktop Wi-Fi/wired and ArtaCast studio mode keep `baseBudgetKbps` untouched; mobile and
 * cellular links cap uplink earlier to preserve audio and battery.
 */
export function effectiveVideoBudgetKbps(
  mode: "low" | "full",
  baseBudgetKbps: number,
  hint: MobileHintInput,
  studio = false,
): number {
  const base = isFiniteNonNeg(baseBudgetKbps) ? baseBudgetKbps : 0;
  if (studio || base <= 0) return base;
  if (isCellularConnection(hint)) {
    return Math.min(base, mode === "full" ? CELLULAR_UPLINK_CAP_KBPS : 180);
  }
  if (isMobileOrCellular(hint)) {
    return Math.min(base, mode === "full" ? MOBILE_UPLINK_CAP_KBPS : 200);
  }
  return base;
}

/**
 * Starting ABR video target (kbps) before the first `bw` report arrives.
 * Returns `null` on desktop (no change to desktop behavior) and a lower starting target on
 * mobile/cellular so the call ramps up smoothly instead of bursting on join.
 */
export function initialAbrVideoKbps(
  maxVideoKbps: number,
  hint: MobileHintInput,
  studio = false,
): number | null {
  if (studio || !isFiniteNonNeg(maxVideoKbps) || maxVideoKbps < ABR_VIDEO_FLOOR_KBPS) return null;
  if (isCellularConnection(hint)) {
    return Math.max(ABR_VIDEO_FLOOR_KBPS, Math.min(Math.round(maxVideoKbps), CELLULAR_START_VIDEO_KBPS));
  }
  if (isMobileOrCellular(hint)) {
    return Math.max(ABR_VIDEO_FLOOR_KBPS, Math.min(Math.round(maxVideoKbps), MOBILE_START_VIDEO_KBPS));
  }
  return null;
}

/**
 * Compute per-peer video encoder parameters for a tile's visibility role:
 * - `"hidden"` (or `targetKbps <= 0`): pause outgoing video completely (`active: false`, 0 bps).
 * - `"background"`: drop to a low simulcast/layer cap (<=120 kbps, <=10 fps, 2× downscale).
 * - `"active"`: use the full allocated target.
 */
export function tileVideoCap(
  role: TileRole,
  targetKbps: number,
  baseFps: number,
  mode: "low" | "full" = "full",
): TileVideoPlan {
  const safeKbps = isFiniteNonNeg(targetKbps) ? Math.round(targetKbps) : 0;
  if (role === "hidden" || safeKbps <= 0) {
    return { bps: 0, fps: 0, scale: 4, active: false };
  }
  const safeFps = isFiniteNonNeg(baseFps) ? Math.round(baseFps) : 12;
  if (role === "background") {
    const capKbps = Math.max(ABR_VIDEO_FLOOR_KBPS, Math.min(safeKbps, BACKGROUND_TILE_CAP_KBPS));
    return {
      bps: capKbps * 1000,
      fps: Math.max(1, Math.min(safeFps, BACKGROUND_TILE_FPS)),
      scale: 2,
      active: true,
    };
  }
  const scale = mode === "full" && safeKbps < 150 ? 2 : 1;
  return { bps: safeKbps * 1000, fps: safeFps, scale, active: true };
}

/** True when RTT is positive and has not jumped by more than `ABR_RTT_STABLE_DELTA_MS`. */
export function isRttStable(rttMs: number, prevRttMs: number): boolean {
  if (!isFiniteNonNeg(rttMs) || rttMs <= 0) return false;
  if (!isFiniteNonNeg(prevRttMs) || prevRttMs <= 0) return rttMs < 250;
  return Math.abs(rttMs - prevRttMs) <= ABR_RTT_STABLE_DELTA_MS;
}

/**
 * Estimate local downlink capacity (kbps) from `inbound-rtp` byte deltas or
 * `candidate-pair.availableIncomingBitrate` when exposed by the browser.
 */
export function measureDownKbps(input: DownlinkSampleInput): number {
  if (isFiniteNonNeg(input.availInKbps) && input.availInKbps > 0) {
    return input.availInKbps;
  }
  if (
    input.prevBytesReceived === null
    || !isFiniteNonNeg(input.bytesReceived)
    || !isFiniteNonNeg(input.prevBytesReceived)
    || !isFiniteNonNeg(input.elapsedSec)
    || input.elapsedSec <= 0
    || input.bytesReceived < input.prevBytesReceived
  ) {
    return 0;
  }
  const rawKbps = ((input.bytesReceived - input.prevBytesReceived) * 8) / input.elapsedSec / 1000;
  const boost = input.lossPct < ABR_HEADROOM_MAX_LOSS_PCT && isRttStable(input.rttMs, input.prevRttMs)
    ? ABR_DOWNLINK_HEADROOM
    : 1;
  return rawKbps * boost;
}

/** Encode a `{ t: "bw", ... }` telemetry packet for the WebRTC data channel. */
export function encodeBwPacket(pkt: Omit<BwPacket, "t">): string {
  const clean: BwPacket = {
    t: "bw",
    upKbps: isFiniteNonNeg(pkt.upKbps) ? Math.round(pkt.upKbps) : 0,
    downKbps: isFiniteNonNeg(pkt.downKbps) ? Math.round(pkt.downKbps) : 0,
    carryingVideo: Boolean(pkt.carryingVideo),
    lossPct: isFiniteNonNeg(pkt.lossPct) ? Math.round(Math.min(100, pkt.lossPct) * 10) / 10 : 0,
    rttMs: isFiniteNonNeg(pkt.rttMs) ? Math.round(pkt.rttMs) : 0,
  };
  return JSON.stringify(clean);
}

/** Parse and validate an incoming `bw` data-channel packet. Never throws; returns null if invalid. */
export function decodeBwPacket(raw: string): BwPacket | null {
  if (typeof raw !== "string" || raw.length === 0 || raw.length > 512) return null;
  let parsed: unknown;
  try {
    parsed = JSON.parse(raw);
  } catch {
    return null;
  }
  if (!parsed || typeof parsed !== "object") return null;
  const o = parsed as Record<string, unknown>;
  if (o.t !== "bw") return null;
  if (
    !isFiniteNonNeg(o.upKbps)
    || !isFiniteNonNeg(o.downKbps)
    || typeof o.carryingVideo !== "boolean"
    || !isFiniteNonNeg(o.lossPct)
    || o.lossPct > 100
    || !isFiniteNonNeg(o.rttMs)
  ) {
    return null;
  }
  return {
    t: "bw",
    upKbps: o.upKbps,
    downKbps: o.downKbps,
    carryingVideo: o.carryingVideo,
    lossPct: o.lossPct,
    rttMs: o.rttMs,
  };
}

/** Encode a `{ t: "vp", on }` remote-video pause/resume signal for the P2P data channel. */
export function encodeVideoPausePacket(on: boolean): string {
  return JSON.stringify({ t: "vp", on: Boolean(on) } satisfies VideoPausePacket);
}

/** Parse a `{ t: "vp", on }` packet. Never throws; returns null if invalid. */
export function decodeVideoPausePacket(raw: string): VideoPausePacket | null {
  if (typeof raw !== "string" || raw.length === 0 || raw.length > 128) return null;
  let parsed: unknown;
  try { parsed = JSON.parse(raw); } catch { return null; }
  if (!parsed || typeof parsed !== "object") return null;
  const o = parsed as Record<string, unknown>;
  if (o.t !== "vp" || typeof o.on !== "boolean") return null;
  return { t: "vp", on: o.on };
}

/** Encode a `{ t: "tile", role }` visibility/layer request for the P2P data channel. */
export function encodeTileRolePacket(role: TileRole): string {
  return JSON.stringify({ t: "tile", role } satisfies TileRolePacket);
}

/** Parse a `{ t: "tile", role }` packet. Never throws; returns null if invalid. */
export function decodeTileRolePacket(raw: string): TileRolePacket | null {
  if (typeof raw !== "string" || raw.length === 0 || raw.length > 128) return null;
  let parsed: unknown;
  try { parsed = JSON.parse(raw); } catch { return null; }
  if (!parsed || typeof parsed !== "object") return null;
  const o = parsed as Record<string, unknown>;
  if (o.t !== "tile") return null;
  if (o.role !== "active" && o.role !== "background" && o.role !== "hidden") return null;
  return { t: "tile", role: o.role };
}

/** True when a peer `bw` report timestamp is within `maxAgeMs` of `nowMs`. */
export function isPeerBwFresh(
  receivedAt: number | null | undefined,
  nowMs: number,
  maxAgeMs = ABR_PEER_STALE_MS,
): boolean {
  return isFiniteNonNeg(receivedAt) && isFiniteNonNeg(nowMs) && nowMs >= receivedAt && nowMs - receivedAt <= maxAgeMs;
}

/** Per-peer video ceiling when sharing a device video budget across a mesh. */
export function perPeerMaxVideoKbps(modeBudgetKbps: number, peerCount: number): number {
  const peers = Math.max(1, Math.floor(peerCount));
  return Math.max(ABR_VIDEO_FLOOR_KBPS, Math.round(modeBudgetKbps / peers));
}

/**
 * Compute effective capacity and video target using the harmonic-mean ABR formula (plan §3D):
 *   H = 2 * B_{A,up} * B_{B,down} / (B_{A,up} + B_{B,down})
 *   C_eff = min(ABR_H_FACTOR * H, ABR_CAP_FACTOR * min(B_{A,up}, B_{B,down}))
 *   V_target = clamp(C_eff - A_reserved, 0, V_max)
 * Audio-only peers (`peerCarryingVideo === false`) are exempted so their ~40 kbps estimate
 * never drags the video peer into audio-only mode.
 */
export function computeHarmonicAbr(input: AbrInput): AbrResult {
  const floor = input.videoFloorKbps ?? ABR_VIDEO_FLOOR_KBPS;
  const maxV = isFiniteNonNeg(input.maxVideoKbps) ? input.maxVideoKbps : 0;
  const reserve = isFiniteNonNeg(input.audioReserveKbps) ? input.audioReserveKbps : 0;
  const a = isFiniteNonNeg(input.localUpKbps) ? input.localUpKbps : 0;

  if (a <= 0) {
    return { cEffKbps: 0, videoTargetKbps: maxV, shedVideo: false, exempted: false, governedBy: "fallback" };
  }

  if (!input.peerCarryingVideo) {
    const cEffKbps = Math.round(ABR_H_FACTOR * a);
    const rawVideo = Math.max(0, cEffKbps - reserve);
    const shedVideo = rawVideo < floor;
    return {
      cEffKbps,
      videoTargetKbps: shedVideo ? 0 : Math.min(rawVideo, maxV),
      shedVideo,
      exempted: true,
      governedBy: "exempt",
    };
  }

  const b = input.peerDownKbps !== null && isFiniteNonNeg(input.peerDownKbps) ? input.peerDownKbps : 0;
  if (b <= 0) {
    return { cEffKbps: 0, videoTargetKbps: maxV, shedVideo: false, exempted: false, governedBy: "fallback" };
  }

  const harmonic = (2 * a * b) / (a + b);
  const hTerm = ABR_H_FACTOR * harmonic;
  const capTerm = ABR_CAP_FACTOR * Math.min(a, b);
  const governedBy: AbrGovernor = hTerm <= capTerm ? "harmonic" : "cap";
  const cEffKbps = Math.round(Math.min(hTerm, capTerm));
  const rawVideo = Math.max(0, cEffKbps - reserve);
  const shedVideo = rawVideo < floor;
  return {
    cEffKbps,
    videoTargetKbps: shedVideo ? 0 : Math.min(rawVideo, maxV),
    shedVideo,
    exempted: false,
    governedBy,
  };
}

/** Initial per-call ABR hysteresis/ramp state. */
export function createAbrState(initialAppliedKbps: number | null = null): AbrState {
  return {
    appliedVideoKbps: initialAppliedKbps,
    downStreak: 0,
    upStreak: 0,
    shedStreak: 0,
    shedActive: false,
  };
}

/**
 * Advance the ABR state machine by one 2 s sample with a 20% hysteresis deadband
 * and asymmetric ramp (fast down on 2 bad samples, slow up on 4 good samples).
 */
export function stepAbrState(state: AbrState, res: AbrResult): AbrStepOutput {
  if (res.governedBy === "fallback") {
    const hadState = state.appliedVideoKbps !== null || state.shedActive;
    return { state: createAbrState(), changed: hadState };
  }

  if (res.shedVideo) {
    const shedStreak = state.shedStreak + 1;
    const downStreak = state.downStreak + 1;
    if (shedStreak >= ABR_DOWN_SAMPLES) {
      const changed = !state.shedActive || state.appliedVideoKbps !== 0;
      return {
        state: { appliedVideoKbps: 0, downStreak, upStreak: 0, shedStreak, shedActive: true },
        changed,
      };
    }
    return {
      state: { ...state, downStreak, upStreak: 0, shedStreak },
      changed: false,
    };
  }

  const target = res.videoTargetKbps;
  if (state.appliedVideoKbps === null) {
    return {
      state: { appliedVideoKbps: target, downStreak: 0, upStreak: 0, shedStreak: 0, shedActive: false },
      changed: true,
    };
  }

  if (state.shedActive) {
    const upStreak = state.upStreak + 1;
    if (upStreak >= ABR_UP_SAMPLES) {
      return {
        state: { appliedVideoKbps: target, downStreak: 0, upStreak: 0, shedStreak: 0, shedActive: false },
        changed: true,
      };
    }
    return {
      state: { ...state, downStreak: 0, upStreak, shedStreak: 0 },
      changed: false,
    };
  }

  const current = state.appliedVideoKbps;
  const relDiff = current > 0 ? Math.abs(target - current) / current : 1;
  if (relDiff <= ABR_HYSTERESIS_RATIO) {
    return {
      state: { ...state, downStreak: 0, upStreak: 0, shedStreak: 0 },
      changed: false,
    };
  }

  if (target < current) {
    const downStreak = state.downStreak + 1;
    if (downStreak >= ABR_DOWN_SAMPLES) {
      return {
        state: { appliedVideoKbps: target, downStreak: 0, upStreak: 0, shedStreak: 0, shedActive: false },
        changed: true,
      };
    }
    return {
      state: { ...state, downStreak, upStreak: 0, shedStreak: 0 },
      changed: false,
    };
  }

  const upStreak = state.upStreak + 1;
  if (upStreak >= ABR_UP_SAMPLES) {
    return {
      state: { appliedVideoKbps: target, downStreak: 0, upStreak: 0, shedStreak: 0, shedActive: false },
      changed: true,
    };
  }
  return {
    state: { ...state, downStreak: 0, upStreak, shedStreak: 0 },
    changed: false,
  };
}
