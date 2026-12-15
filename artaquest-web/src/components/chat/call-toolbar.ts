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

export const NOISE_FILTER_OPTIONS: ReadonlyArray<{ value: "rnnoise" | "auto" | "off"; label: string }> = [
  { value: "rnnoise", label: "On" },
  { value: "auto", label: "Auto" },
  { value: "off", label: "Off" },
];

/** Toggle a toolbar popover: clicking the open menu closes it; clicking another swaps directly. */
export function toggleMenu(current: CallMenu, target: Exclude<CallMenu, "">): CallMenu {
  return current === target ? "" : target;
}

/** Escape closes any open popover first; only when no menu is open does it exit focus mode. */
export function handleCallEscape(state: {
  openMenu: CallMenu;
  paceOpen: boolean;
  focus: boolean;
}): { openMenu: CallMenu; paceOpen: boolean; focus: boolean; handled: boolean } {
  if (state.openMenu) {
    return { openMenu: "", paceOpen: state.paceOpen, focus: state.focus, handled: true };
  }
  if (state.paceOpen) {
    return { openMenu: "", paceOpen: false, focus: state.focus, handled: true };
  }
  if (state.focus) {
    return { openMenu: "", paceOpen: false, focus: false, handled: true };
  }
  return { ...state, handled: false };
}

/** Toggle Speaker / Stage view against the default Everyone grid. */
export function toggleStageView(current: CallView): CallView {
  return current === "stage" ? "grid" : "stage";
}

/** Toggle Whiteboard view against the default Everyone grid. */
export function toggleBoardView(current: CallView): CallView {
  return current === "board" ? "grid" : "board";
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
