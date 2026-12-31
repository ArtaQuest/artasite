/**
 * Pure, DOM-free state helpers for the Zoom-style in-call toolbar and mobile-first call layout.
 *
 * Kept separate from RoomCall.tsx so react-refresh stays clean and
 * `node --test` can exercise menu, view, layout, draggable PiP, camera-facing,
 * media-track liveness, noise-filter, and accessibility state transitions without a browser DOM.
 */

export type CallMenu = "" | "audio" | "video" | "participants" | "react" | "more";
export type CallView = "grid" | "stage" | "board";
export type CallLayoutMode = "mobile-stage" | "desktop-grid" | "stage" | "board";
export type NoiseFilterMode = "off" | "rnnoise" | "dfn3" | "auto";
export type CameraFacing = "user" | "environment";
export type PipCorner = "top-left" | "top-right" | "bottom-left" | "bottom-right";
export type PipPosition = { x: number; y: number };

export const MOBILE_BREAKPOINT_PX = 640;
export const PIP_MARGIN_PX = 8;

/**
 * Always-dark CSS custom property scope for call surfaces (`RoomCall` and `CallPanel`),
 * so toolbar labels, menus, and nested shared components (`CallModeChoice`, `LinkNote`,
 * `Appearance`, `TranscriptPanel`, `WpmSpeedPill`) stay WCAG-AA readable under
 * `html[data-theme="light"]` and any contrast ramp setting.
 */
export const DARK_SURFACE_CLASS =
  "[color-scheme:dark] [--color-space-1:#0d0d0f] [--color-space-2:#161619] [--color-space-3:#202024] [--color-ink:#f4f4f5] [--color-ink-2:#a6a8b0] [--color-ink-3:#8b8e98] [--color-line:#2a2a31] [--color-yang-ink:#ffb866] [--color-yin-ink:#6eb9ff] [--color-rare-ink:#d19eff] [--color-veil:#ffffff] [--color-on-accent:#0d0d0f] [--color-focus:#6eb9ff] [--color-rose-200:#fecdd3] [--color-rose-300:#fda4af] [--color-rose-400:#fb7185]";

export const NOISE_FILTER_OPTIONS: ReadonlyArray<{ value: "rnnoise" | "auto" | "off"; label: string }> = [
  { value: "rnnoise", label: "On" },
  { value: "auto", label: "Auto" },
  { value: "off", label: "Off" },
];

export const ROOM_CONTAINER_SELECTOR = 'section[aria-label="Room"]';
export const ROOM_COMPOSER_SELECTOR =
  'textarea[data-aq-room-composer="1"], textarea[aria-label="Room message"]';

/** Minimal DOM-free structural types so `findRoomComposer` can be unit-tested in Node. */
export interface ComposerQueryRoot {
  querySelector(selector: string): unknown;
}

export interface CallSectionNode {
  closest(selector: string): ComposerQueryRoot | null;
  readonly parentElement: ComposerQueryRoot | null;
}

/**
 * Resolve the room message composer scoped to this call's room container
 * rather than performing a document-wide query.
 */
export function findRoomComposer<T = unknown>(
  callRoot: CallSectionNode | null | undefined,
): T | null {
  const container = callRoot?.closest(ROOM_CONTAINER_SELECTOR) ?? callRoot?.parentElement ?? null;
  return (container?.querySelector(ROOM_COMPOSER_SELECTOR) as T | null) ?? null;
}

/** Toggle a toolbar popover: clicking the open menu closes it; clicking another swaps directly. */
export function toggleMenu(current: CallMenu, target: Exclude<CallMenu, "">): CallMenu {
  return current === target ? "" : target;
}

/** Escape closes any open tile menu or toolbar popover first, then pace panel, then focus mode. */
export function handleCallEscape(state: {
  openTileUid?: number | null;
  openMenu: CallMenu;
  paceOpen: boolean;
  focus: boolean;
}): { openTileUid: number | null; openMenu: CallMenu; paceOpen: boolean; focus: boolean; handled: boolean } {
  const openTileUid = state.openTileUid ?? null;
  if (openTileUid !== null) {
    return { openTileUid: null, openMenu: state.openMenu, paceOpen: state.paceOpen, focus: state.focus, handled: true };
  }
  if (state.openMenu) {
    return { openTileUid: null, openMenu: "", paceOpen: state.paceOpen, focus: state.focus, handled: true };
  }
  if (state.paceOpen) {
    return { openTileUid: null, openMenu: "", paceOpen: false, focus: state.focus, handled: true };
  }
  if (state.focus) {
    return { openTileUid: null, openMenu: "", paceOpen: false, focus: false, handled: true };
  }
  return { openTileUid: null, openMenu: state.openMenu, paceOpen: state.paceOpen, focus: state.focus, handled: false };
}

/** Toggle Speaker / Stage view against the default Everyone grid. */
export function toggleStageView(current: CallView): CallView {
  return current === "stage" ? "grid" : "stage";
}

/** Toggle Whiteboard view against the default Everyone grid. */
export function toggleBoardView(current: CallView): CallView {
  return current === "board" ? "grid" : "board";
}

/**
 * Resolve the active stage layout from user view choice and viewport width.
 * On phones (`!wide`), the default grid becomes a single-column active-speaker stage with
 * swipeable participant strip and draggable self-view PiP; desktop behaviour stays unchanged.
 */
export function resolveCallLayout(view: CallView, wide: boolean): CallLayoutMode {
  if (view === "board") return "board";
  if (view === "stage") return "stage";
  return wide ? "desktop-grid" : "mobile-stage";
}

/**
 * Pick the participant UID to feature on the main stage:
 * pinned participant > active screen sharer > active speaker > first remote peer > self.
 */
export function pickActiveSpeaker(opts: {
  pins: readonly number[];
  sharer: number;
  speaker: number;
  peerUids: readonly number[];
  me: number;
}): number {
  const valid = new Set<number>([opts.me, ...opts.peerUids]);
  for (const cand of [opts.pins[0] ?? 0, opts.sharer, opts.speaker, opts.peerUids[0] ?? 0]) {
    if (cand && valid.has(cand)) return cand;
  }
  return opts.me;
}

/** Clamp a draggable PiP tile's top-left coordinate strictly inside the stage box. */
export function clampPipPosition(
  pos: PipPosition,
  stageW: number,
  stageH: number,
  pipW: number,
  pipH: number,
  margin = PIP_MARGIN_PX,
): PipPosition {
  const m = Number.isFinite(margin) && margin >= 0 ? margin : PIP_MARGIN_PX;
  const sw = Number.isFinite(stageW) && stageW > 0 ? stageW : 0;
  const sh = Number.isFinite(stageH) && stageH > 0 ? stageH : 0;
  const pw = Number.isFinite(pipW) && pipW > 0 ? pipW : 0;
  const ph = Number.isFinite(pipH) && pipH > 0 ? pipH : 0;
  const maxX = Math.max(m, sw - pw - m);
  const maxY = Math.max(m, sh - ph - m);
  const rawX = Number.isFinite(pos.x) ? pos.x : maxX;
  const rawY = Number.isFinite(pos.y) ? pos.y : maxY;
  return {
    x: Math.round(Math.min(maxX, Math.max(m, rawX))),
    y: Math.round(Math.min(maxY, Math.max(m, rawY))),
  };
}

/** Snap a released PiP tile to the nearest corner of the stage box. */
export function snapPipCorner(
  pos: PipPosition,
  stageW: number,
  stageH: number,
  pipW: number,
  pipH: number,
): PipCorner {
  const cx = (Number.isFinite(pos.x) ? pos.x : 0) + (Number.isFinite(pipW) ? pipW / 2 : 0);
  const cy = (Number.isFinite(pos.y) ? pos.y : 0) + (Number.isFinite(pipH) ? pipH / 2 : 0);
  const left = cx < (Number.isFinite(stageW) ? stageW / 2 : 0);
  const top = cy < (Number.isFinite(stageH) ? stageH / 2 : 0);
  if (top && left) return "top-left";
  if (top) return "top-right";
  if (left) return "bottom-left";
  return "bottom-right";
}

/** Compute clamped top-left coordinates for a named PiP corner (used on mount and orientation change). */
export function pipCornerCoords(
  corner: PipCorner,
  stageW: number,
  stageH: number,
  pipW: number,
  pipH: number,
  margin = PIP_MARGIN_PX,
): PipPosition {
  const m = Number.isFinite(margin) && margin >= 0 ? margin : PIP_MARGIN_PX;
  const rightX = Math.max(m, stageW - pipW - m);
  const bottomY = Math.max(m, stageH - pipH - m);
  const raw: PipPosition =
    corner === "top-left" ? { x: m, y: m }
    : corner === "top-right" ? { x: rightX, y: m }
    : corner === "bottom-left" ? { x: m, y: bottomY }
    : { x: rightX, y: bottomY };
  return clampPipPosition(raw, stageW, stageH, pipW, pipH, m);
}

/** Flip between front ("user") and back ("environment") mobile cameras. */
export function toggleCameraFacing(current: CameraFacing): CameraFacing {
  return current === "user" ? "environment" : "user";
}

/** Only mirror the local front-facing camera; never mirror screen shares or rear cameras. */
export function shouldMirrorVideo(sharing: boolean, facing: CameraFacing = "user"): boolean {
  return !sharing && facing === "user";
}

/** Detect camera/microphone permission denials across iOS Safari, Android Chrome, and desktop browsers. */
export function isPermissionDeniedError(err: unknown): boolean {
  if (!err || typeof err !== "object") return false;
  const e = err as { name?: unknown; message?: unknown };
  const name = typeof e.name === "string" ? e.name : "";
  if (name === "NotAllowedError" || name === "PermissionDeniedError" || name === "SecurityError") return true;
  const msg = typeof e.message === "string" ? e.message : "";
  return /permission|denied|not allowed/i.test(msg);
}

export interface MinimalTrack {
  readonly readyState: string;
  readonly enabled: boolean;
}

export interface MinimalStream {
  getAudioTracks(): ReadonlyArray<MinimalTrack>;
  getVideoTracks(): ReadonlyArray<MinimalTrack>;
}

/**
 * Inspect local MediaStream tracks to detect OS-revoked tracks after mobile screen lock or
 * backgrounding, preventing black video frames and stuck mic-on indicators.
 */
export function inspectLocalTracks(stream: MinimalStream | null | undefined): {
  hasLiveAudio: boolean;
  audioEnabled: boolean;
  hasLiveVideo: boolean;
  videoEnabled: boolean;
  audioEnded: boolean;
  videoEnded: boolean;
} {
  if (!stream) {
    return {
      hasLiveAudio: false,
      audioEnabled: false,
      hasLiveVideo: false,
      videoEnabled: false,
      audioEnded: false,
      videoEnded: false,
    };
  }
  const aud = stream.getAudioTracks();
  const vid = stream.getVideoTracks();
  const liveAud = aud.filter((t) => t.readyState === "live");
  const liveVid = vid.filter((t) => t.readyState === "live");
  return {
    hasLiveAudio: liveAud.length > 0,
    audioEnabled: liveAud.some((t) => t.enabled),
    hasLiveVideo: liveVid.length > 0,
    videoEnabled: liveVid.some((t) => t.enabled),
    audioEnded: aud.length > 0 && liveAud.length === 0,
    videoEnded: vid.length > 0 && liveVid.length === 0,
  };
}

/**
 * Whether the live pace speedometer & steadiness gauges should be shown in a call.
 * Shown by default for every call (ArtaChat rooms, meetings, and ArtaCast episodes),
 * never restricted to academic episodes alone.
 */
export function shouldShowPaceMeters(gaugesOpen = true): boolean {
  return gaugesOpen;
}

/** Check whether a noise-filter pill is active (dfn3 maps to the "On" option). */
export function isNoiseFilterActive(
  edgeMode: NoiseFilterMode,
  optionValue: "rnnoise" | "auto" | "off",
): boolean {
  return edgeMode === optionValue || (optionValue === "rnnoise" && edgeMode === "dfn3");
}

export function audioButtonLabel(micOn: boolean): string {
  return micOn ? "Mute audio" : "Unmute audio";
}

export function videoButtonLabel(hasCam: boolean, camOn: boolean): string {
  return hasCam && camOn ? "Stop video" : "Start video";
}

export function participantsButtonLabel(count: number): string {
  return count === 1 ? "Participants (1 in call)" : `Participants (${count} in call)`;
}

/** Three connection-quality bars — good (3), fair (2), poor (1), unknown (0) — from loss and RTT. */
export function linkGrade(l: { lossPct: number; rttMs: number } | null | undefined): 0 | 1 | 2 | 3 {
  if (!l) return 0;
  if (l.lossPct < 2 && l.rttMs < 250) return 3;
  if (l.lossPct < 6 && l.rttMs < 500) return 2;
  return 1;
}

/** Accessible label for connection-quality bars. */
export function linkGradeLabel(grade: 0 | 1 | 2 | 3): string {
  if (grade === 3) return "Good connection";
  if (grade === 2) return "Fair connection";
  if (grade === 1) return "Poor connection";
  return "";
}

/**
 * Compute a safe 16:9 maxWidth (px) for the active speaker stage in focus mode.
 * Returns undefined on short landscape phone viewports where subtracting strip height would
 * otherwise yield a tiny or negative width and collapse the main speaker tile.
 */
export function stageMaxWidthPx(boxHeight: number, reservedPx = 120): number | undefined {
  if (!Number.isFinite(boxHeight) || boxHeight <= reservedPx + 60) return undefined;
  return Math.max(160, Math.floor(((boxHeight - reservedPx) * 16) / 9));
}

/** Read the active camera facing mode from a MediaStreamTrack when reported by the browser. */
export function detectCameraFacing(
  track: { getSettings?: () => { facingMode?: unknown } } | null | undefined,
): CameraFacing {
  try {
    return track?.getSettings?.().facingMode === "environment" ? "environment" : "user";
  } catch {
    return "user";
  }
}

/** Enable active-speaker audio detection whenever at least one remote peer is in the call. */
export function shouldEnableSpeakerDetection(peerCount: number): boolean {
  return Number.isFinite(peerCount) && peerCount >= 1;
}

/** Format 1:1 CallPanel status copy, including explicit reconnecting feedback. */
export function formatCallStateLabel(state: string): {
  status: string;
  pill: string;
  reconnecting: boolean;
} {
  if (state === "calling") return { status: "Ringing…", pill: "Ringing…", reconnecting: false };
  if (state === "connecting") return { status: "Connecting…", pill: "Connecting…", reconnecting: false };
  if (state === "reconnecting") return { status: "Reconnecting…", pill: "Reconnecting…", reconnecting: true };
  if (state === "live") return { status: "Connected — direct, peer to peer", pill: "Direct, no server in between", reconnecting: false };
  if (state === "failed") return { status: "Couldn’t connect", pill: "Couldn’t connect", reconnecting: false };
  return { status: "", pill: "Connecting…", reconnecting: false };
}
