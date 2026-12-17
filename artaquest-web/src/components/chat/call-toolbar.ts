/**
 * Pure, DOM-free state helpers for the Zoom-style in-call toolbar.
 *
 * Kept separate from RoomCall.tsx so react-refresh stays clean and
 * `node --test` can exercise menu, view, noise-filter, and accessibility
 * state transitions without a browser DOM.
 */

export type CallMenu = "" | "audio" | "video" | "participants" | "react" | "more";
export type CallView = "grid" | "stage" | "board";
export type NoiseFilterMode = "off" | "rnnoise" | "dfn3" | "auto";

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
