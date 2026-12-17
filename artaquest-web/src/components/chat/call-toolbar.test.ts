import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  DARK_SURFACE_CLASS,
  NOISE_FILTER_OPTIONS,
  ROOM_COMPOSER_SELECTOR,
  ROOM_CONTAINER_SELECTOR,
  audioButtonLabel,
  findRoomComposer,
  handleCallEscape,
  isNoiseFilterActive,
  participantsButtonLabel,
  shouldShowPaceMeters,
  toggleBoardView,
  toggleMenu,
  toggleStageView,
  videoButtonLabel,
  type CallMenu,
  type CallSectionNode,
} from "./call-toolbar.ts";
import { computeBackingSize, normalizePoint, shouldCommitOnLeave } from "./whiteboard-math.ts";

describe("call toolbar menu state", () => {
  it("opens a closed menu, switches between menus, and closes on repeat click", () => {
    assert.equal(toggleMenu("", "audio"), "audio");
    assert.equal(toggleMenu("audio", "video"), "video");
    assert.equal(toggleMenu("video", "video"), "");
    assert.equal(toggleMenu("more", "participants"), "participants");

    const menus: Array<Exclude<CallMenu, "">> = ["audio", "video", "participants", "react", "more"];
    for (const target of menus) {
      assert.equal(toggleMenu("", target), target);
      assert.equal(toggleMenu(target, target), "");
    }
  });

  it("closes an open tile menu on Escape before toolbar popovers, pace panel, or focus mode", () => {
    assert.deepEqual(
      handleCallEscape({ openTileUid: 42, openMenu: "audio", paceOpen: true, focus: true }),
      { openTileUid: null, openMenu: "audio", paceOpen: true, focus: true, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openTileUid: 0, openMenu: "", paceOpen: false, focus: true }),
      { openTileUid: null, openMenu: "", paceOpen: false, focus: true, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openTileUid: null, openMenu: "audio", paceOpen: true, focus: true }),
      { openTileUid: null, openMenu: "", paceOpen: true, focus: true, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openMenu: "audio", paceOpen: false, focus: true }),
      { openTileUid: null, openMenu: "", paceOpen: false, focus: true, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openTileUid: null, openMenu: "", paceOpen: true, focus: true }),
      { openTileUid: null, openMenu: "", paceOpen: false, focus: true, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openTileUid: null, openMenu: "", paceOpen: false, focus: true }),
      { openTileUid: null, openMenu: "", paceOpen: false, focus: false, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openTileUid: null, openMenu: "", paceOpen: false, focus: false }),
      { openTileUid: null, openMenu: "", paceOpen: false, focus: false, handled: false },
    );
  });
});

describe("scoped room composer lookup", () => {
  it("queries inside the enclosing Room section before falling back to parentElement", () => {
    const roomComposer = { id: "room-a-composer" };
    const parentComposer = { id: "parent-composer" };
    let closestSelector = "";
    let queriedSelector = "";

    const callNode: CallSectionNode = {
      closest(selector: string) {
        closestSelector = selector;
        return {
          querySelector(sel: string) {
            queriedSelector = sel;
            return roomComposer;
          },
        };
      },
      parentElement: {
        querySelector() {
          return parentComposer;
        },
      },
    };

    assert.equal(findRoomComposer(callNode), roomComposer);
    assert.equal(closestSelector, ROOM_CONTAINER_SELECTOR);
    assert.equal(queriedSelector, ROOM_COMPOSER_SELECTOR);
  });

  it("falls back to parentElement when no enclosing Room section matches", () => {
    const fallbackComposer = { id: "parent-composer" };
    const callNode: CallSectionNode = {
      closest() {
        return null;
      },
      parentElement: {
        querySelector(sel: string) {
          return sel === ROOM_COMPOSER_SELECTOR ? fallbackComposer : null;
        },
      },
    };

    assert.equal(findRoomComposer(callNode), fallbackComposer);
  });

  it("returns null when callRoot is missing or the matched room container has no composer", () => {
    assert.equal(findRoomComposer(null), null);
    assert.equal(findRoomComposer(undefined), null);

    const outerComposer = { id: "outer-parent-composer" };
    const emptyNode: CallSectionNode = {
      closest() {
        return { querySelector: () => null };
      },
      parentElement: {
        querySelector() {
          return outerComposer;
        },
      },
    };
    assert.equal(findRoomComposer(emptyNode), null);
  });
});

describe("call view toggles", () => {
  it("toggles Speaker view between stage and grid", () => {
    assert.equal(toggleStageView("grid"), "stage");
    assert.equal(toggleStageView("stage"), "grid");
    assert.equal(toggleStageView("board"), "stage");
  });

  it("toggles Whiteboard view between board and grid", () => {
    assert.equal(toggleBoardView("grid"), "board");
    assert.equal(toggleBoardView("board"), "grid");
    assert.equal(toggleBoardView("stage"), "board");
  });
});

describe("noise filter options", () => {
  it("exposes On, Auto, and Off options and treats dfn3 exclusively as On", () => {
    assert.deepEqual(
      NOISE_FILTER_OPTIONS.map((o) => o.label),
      ["On", "Auto", "Off"],
    );
    assert.equal(isNoiseFilterActive("rnnoise", "rnnoise"), true);
    assert.equal(isNoiseFilterActive("dfn3", "rnnoise"), true);
    assert.equal(isNoiseFilterActive("dfn3", "auto"), false);
    assert.equal(isNoiseFilterActive("dfn3", "off"), false);
    assert.equal(isNoiseFilterActive("auto", "auto"), true);
    assert.equal(isNoiseFilterActive("auto", "rnnoise"), false);
    assert.equal(isNoiseFilterActive("off", "off"), true);
  });
});

describe("accessibility labels and dark surface tokens", () => {
  it("describes audio, video, and participant counts clearly", () => {
    assert.equal(audioButtonLabel(true), "Mute audio");
    assert.equal(audioButtonLabel(false), "Unmute audio");
    assert.equal(videoButtonLabel(true, true), "Stop video");
    assert.equal(videoButtonLabel(true, false), "Start video");
    assert.equal(videoButtonLabel(false, true), "Start video");
    assert.equal(participantsButtonLabel(0), "Participants (0 in call)");
    assert.equal(participantsButtonLabel(1), "Participants (1 in call)");
    assert.equal(participantsButtonLabel(4), "Participants (4 in call)");
  });

  it("scopes dark ink and surface tokens for light-theme readability", () => {
    assert.match(DARK_SURFACE_CLASS, /\[color-scheme:dark\]/);
    assert.match(DARK_SURFACE_CLASS, /\[--color-ink:#f4f4f5\]/);
    assert.match(DARK_SURFACE_CLASS, /\[--color-ink-2:#a6a8b0\]/);
    assert.match(DARK_SURFACE_CLASS, /\[--color-ink-3:#8b8e98\]/);
  });
});

describe("pace meter visibility", () => {
  it("shows live pace gauges by default for all calls and respects user toggle", () => {
    assert.equal(shouldShowPaceMeters(), true);
    assert.equal(shouldShowPaceMeters(true), true);
    assert.equal(shouldShowPaceMeters(false), false);
  });
});

describe("whiteboard geometry and pointer helpers", () => {
  it("normalizes and clamps client pointer coordinates to [0..1]", () => {
    const rect = { left: 100, top: 50, width: 400, height: 200 };
    assert.deepEqual(normalizePoint(300, 150, rect), [0.5, 0.5]);
    assert.deepEqual(normalizePoint(0, 0, rect), [0, 0]);
    assert.deepEqual(normalizePoint(900, 900, rect), [1, 1]);
  });

  it("returns null when the canvas rect is collapsed or non-finite", () => {
    assert.equal(normalizePoint(10, 10, { left: 0, top: 0, width: 0, height: 200 }), null);
    assert.equal(normalizePoint(10, 10, { left: 0, top: 0, width: 300, height: 0 }), null);
    assert.equal(normalizePoint(Number.NaN, 10, { left: 0, top: 0, width: 300, height: 200 }), null);
  });

  it("computes DPR-clamped backing-store size and skips 0px collapsed rects", () => {
    assert.deepEqual(computeBackingSize(320, 220, 1), { width: 320, height: 220 });
    assert.deepEqual(computeBackingSize(320, 220, 2), { width: 640, height: 440 });
    assert.deepEqual(computeBackingSize(320, 220, 3), { width: 640, height: 440 });
    assert.deepEqual(computeBackingSize(320, 220, Number.NaN), { width: 320, height: 220 });
    assert.equal(computeBackingSize(0, 220, 2), null);
    assert.equal(computeBackingSize(320, 0, 2), null);
  });

  it("only commits on pointerleave when the canvas does not hold pointer capture", () => {
    assert.equal(shouldCommitOnLeave(true), false);
    assert.equal(shouldCommitOnLeave(false), true);
  });
});

describe("call UI layout and gauge regression guards", () => {
  const roomCallSrc = readFileSync(new URL("./RoomCall.tsx", import.meta.url), "utf8");
  const callPanelSrc = readFileSync(new URL("./CallPanel.tsx", import.meta.url), "utf8");
  const whiteboardSrc = readFileSync(new URL("./Whiteboard.tsx", import.meta.url), "utf8");
  const neonCMetersSrc = readFileSync(new URL("../../features/golive/NeonCMeters.tsx", import.meta.url), "utf8");

  it("renders the call status header in its own non-overlapping row above the stage", () => {
    assert.match(roomCallSrc, /aria-label="Call status"/);
    assert.doesNotMatch(roomCallSrc, /absolute inset-x-2 top-2 z-10/);
  });

  it("shows NeonCMeters gauges for all calls without gating on isAcademicSpec", () => {
    assert.match(roomCallSrc, /shouldShowPaceMeters/);
    assert.doesNotMatch(roomCallSrc, /isAcademicSpec/);
  });

  it("keeps the whiteboard canvas non-zero height with pointer capture, multi-touch guard, and fresh resize redraws", () => {
    assert.match(whiteboardSrc, /paintRef/);
    assert.match(whiteboardSrc, /activePointerId/);
    assert.match(whiteboardSrc, /setPointerCapture/);
    assert.match(whiteboardSrc, /onPointerCancel/);
    assert.match(whiteboardSrc, /shrink-0/);
  });

  it("lays out NeonCMeters gauges side-by-side and caps mobile height so focus toolbar stays pinned", () => {
    assert.match(neonCMetersSrc, /grid-cols-2/);
    assert.match(neonCMetersSrc, /max-h-\[30dvh\]/);
    assert.match(neonCMetersSrc, /overflow-y-auto/);
    assert.match(roomCallSrc, /fixed inset-0 z-\[95\] flex h-\[100dvh\] flex-col overflow-hidden/);
  });

  it("applies top, left, right, and bottom safe-area insets in focus and fullscreen call modes", () => {
    for (const src of [roomCallSrc, callPanelSrc]) {
      assert.match(src, /pt-\[env\(safe-area-inset-top\)\]/);
      assert.match(src, /pl-\[env\(safe-area-inset-left\)\]/);
      assert.match(src, /pr-\[env\(safe-area-inset-right\)\]/);
      assert.match(src, /pb-\[env\(safe-area-inset-bottom\)\]/);
    }
  });

  it("clears the bottom safe-area inset on mobile call popovers in focus and fullscreen modes", () => {
    for (const src of [roomCallSrc, callPanelSrc]) {
      assert.match(src, /bottom-\[calc\(4rem\+env\(safe-area-inset-bottom\)\)\]/);
      assert.doesNotMatch(src, /fixed inset-x-2 bottom-16/);
    }
  });

  it("rebinds the raw audio leg when the active microphone deviceId changes", () => {
    assert.match(roomCallSrc, /rawLegRef\.current\?\.switchDevice\(rawMicDeviceId\)/);
    assert.match(roomCallSrc, /\[liveOn,\s*episodeId,\s*rawMicDeviceId\]/);
  });

  it("clears the stale mic preference when changeEdgeMode falls back to the default mic", () => {
    const fnMatch = roomCallSrc.match(/async function changeEdgeMode[\s\S]*?\n {2}\}/);
    assert.ok(fnMatch, "changeEdgeMode must exist in RoomCall.tsx");
    assert.match(fnMatch[0], /usedMic\s*=\s*""/);
    assert.match(fnMatch[0], /if\s*\(\s*usedMic\s*!==\s*prefMic\s*\)\s*rememberDevices\(\{\s*mic:\s*""\s*\}\)/);
  });

  it("preserves 44px mobile touch targets on call header and whiteboard toolbar buttons", () => {
    assert.doesNotMatch(roomCallSrc, /min-h-\[28px\]/);
    assert.match(roomCallSrc, /min-h-\[44px\] items-center gap-1 rounded-full/);
    assert.match(roomCallSrc, /min-h-\[44px\] min-w-\[44px\]/);
    assert.match(whiteboardSrc, /min-h-\[44px\].*sm:min-h-\[36px\]/);
    assert.match(whiteboardSrc, /grid h-11 w-11 place-items-center/);
  });
});
