import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  DARK_SURFACE_CLASS,
  MOBILE_BREAKPOINT_PX,
  NOISE_FILTER_OPTIONS,
  PIP_MARGIN_PX,
  ROOM_COMPOSER_SELECTOR,
  ROOM_CONTAINER_SELECTOR,
  audioButtonLabel,
  clampPipPosition,
  detectCameraFacing,
  findRoomComposer,
  formatCallStateLabel,
  handleCallEscape,
  inspectLocalTracks,
  isNoiseFilterActive,
  isPermissionDeniedError,
  linkGrade,
  linkGradeLabel,
  participantsButtonLabel,
  pickActiveSpeaker,
  pipCornerCoords,
  resolveCallLayout,
  shouldEnableSpeakerDetection,
  shouldMirrorVideo,
  shouldShowPaceMeters,
  snapPipCorner,
  stageMaxWidthPx,
  toggleBoardView,
  toggleCameraFacing,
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

describe("mobile-first layout and active speaker selection", () => {
  it("uses mobile-stage on narrow viewports for grid view while keeping desktop-grid unchanged", () => {
    assert.equal(MOBILE_BREAKPOINT_PX, 640);
    assert.equal(resolveCallLayout("grid", false), "mobile-stage");
    assert.equal(resolveCallLayout("grid", true), "desktop-grid");
    assert.equal(resolveCallLayout("stage", false), "stage");
    assert.equal(resolveCallLayout("stage", true), "stage");
    assert.equal(resolveCallLayout("board", false), "board");
    assert.equal(resolveCallLayout("board", true), "board");
  });

  it("prioritizes pinned > screen sharer > active speaker > first remote peer > self", () => {
    assert.equal(
      pickActiveSpeaker({ pins: [9], sharer: 8, speaker: 7, peerUids: [6, 7, 8, 9], me: 1 }),
      9,
    );
    assert.equal(
      pickActiveSpeaker({ pins: [], sharer: 8, speaker: 7, peerUids: [6, 7, 8], me: 1 }),
      8,
    );
    assert.equal(
      pickActiveSpeaker({ pins: [], sharer: 0, speaker: 7, peerUids: [6, 7], me: 1 }),
      7,
    );
    assert.equal(
      pickActiveSpeaker({ pins: [], sharer: 0, speaker: 0, peerUids: [6, 7], me: 1 }),
      6,
    );
    assert.equal(
      pickActiveSpeaker({ pins: [99], sharer: 88, speaker: 77, peerUids: [], me: 1 }),
      1,
    );
  });
});

describe("draggable self-view PiP math", () => {
  it("clamps dragged PiP coordinates strictly inside the stage box", () => {
    assert.equal(PIP_MARGIN_PX, 8);
    assert.deepEqual(clampPipPosition({ x: -50, y: -20 }, 360, 640, 100, 72), { x: 8, y: 8 });
    assert.deepEqual(clampPipPosition({ x: 999, y: 999 }, 360, 640, 100, 72), { x: 252, y: 560 });
    assert.deepEqual(clampPipPosition({ x: 120.4, y: 200.6 }, 360, 640, 100, 72), { x: 120, y: 201 });
    assert.deepEqual(clampPipPosition({ x: Number.NaN, y: Number.POSITIVE_INFINITY }, 360, 640, 100, 72), { x: 252, y: 560 });
  });

  it("snaps released PiP tiles to the nearest stage corner and recomputes corner coordinates on resize", () => {
    assert.equal(snapPipCorner({ x: 10, y: 10 }, 360, 640, 100, 72), "top-left");
    assert.equal(snapPipCorner({ x: 240, y: 10 }, 360, 640, 100, 72), "top-right");
    assert.equal(snapPipCorner({ x: 10, y: 540 }, 360, 640, 100, 72), "bottom-left");
    assert.equal(snapPipCorner({ x: 240, y: 540 }, 360, 640, 100, 72), "bottom-right");

    assert.deepEqual(pipCornerCoords("top-left", 390, 844, 100, 72), { x: 8, y: 8 });
    assert.deepEqual(pipCornerCoords("top-right", 390, 844, 100, 72), { x: 282, y: 8 });
    assert.deepEqual(pipCornerCoords("bottom-left", 390, 844, 100, 72), { x: 8, y: 764 });
    assert.deepEqual(pipCornerCoords("bottom-right", 390, 844, 100, 72), { x: 282, y: 764 });
  });
});

describe("camera facing, mirroring, and permission errors", () => {
  it("toggles front/back camera facing and only mirrors the front camera when not sharing", () => {
    assert.equal(toggleCameraFacing("user"), "environment");
    assert.equal(toggleCameraFacing("environment"), "user");

    assert.equal(shouldMirrorVideo(false, "user"), true);
    assert.equal(shouldMirrorVideo(false, "environment"), false);
    assert.equal(shouldMirrorVideo(true, "user"), false);
    assert.equal(shouldMirrorVideo(true, "environment"), false);
  });

  it("detects permission-denied errors across iOS Safari, Android Chrome, and desktop browsers", () => {
    assert.equal(isPermissionDeniedError({ name: "NotAllowedError" }), true);
    assert.equal(isPermissionDeniedError({ name: "PermissionDeniedError" }), true);
    assert.equal(isPermissionDeniedError({ name: "SecurityError" }), true);
    assert.equal(isPermissionDeniedError(new Error("The user denied permission")), true);
    assert.equal(isPermissionDeniedError({ name: "NotFoundError", message: "No camera found" }), false);
    assert.equal(isPermissionDeniedError(null), false);
    assert.equal(isPermissionDeniedError("denied"), false);
  });
});

describe("local media track liveness inspection", () => {
  it("detects live vs OS-revoked ended tracks after mobile backgrounding or screen lock", () => {
    assert.deepEqual(inspectLocalTracks(null), {
      hasLiveAudio: false,
      audioEnabled: false,
      hasLiveVideo: false,
      videoEnabled: false,
      audioEnded: false,
      videoEnded: false,
    });

    assert.deepEqual(
      inspectLocalTracks({
        getAudioTracks: () => [{ readyState: "live", enabled: true }],
        getVideoTracks: () => [{ readyState: "live", enabled: false }],
      }),
      {
        hasLiveAudio: true,
        audioEnabled: true,
        hasLiveVideo: true,
        videoEnabled: false,
        audioEnded: false,
        videoEnded: false,
      },
    );

    assert.deepEqual(
      inspectLocalTracks({
        getAudioTracks: () => [{ readyState: "ended", enabled: true }],
        getVideoTracks: () => [{ readyState: "ended", enabled: true }],
      }),
      {
        hasLiveAudio: false,
        audioEnabled: false,
        hasLiveVideo: false,
        videoEnabled: false,
        audioEnded: true,
        videoEnded: true,
      },
    );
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
  const preJoinSrc = readFileSync(new URL("./PreJoin.tsx", import.meta.url), "utf8");
  const roomThreadSrc = readFileSync(new URL("./RoomThread.tsx", import.meta.url), "utf8");
  const whiteboardSrc = readFileSync(new URL("./Whiteboard.tsx", import.meta.url), "utf8");
  const neonCMetersSrc = readFileSync(new URL("../../features/golive/NeonCMeters.tsx", import.meta.url), "utf8");
  const callModeSrc = readFileSync(new URL("./callmode.ts", import.meta.url), "utf8");
  const mobileFilmstripCss = readFileSync(new URL("./room-call-mobile.css", import.meta.url), "utf8");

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

  it("keeps PreJoin mobile camera flip without double-open, rear-camera mirror guard, effectiveFacing flip/label, 44px Appearance target, permission guidance, iOS audio unlock, and resume recovery wired", () => {
    assert.match(preJoinSrc, /const camPref = useFacing \? "" : prefs\.cam/);
    assert.match(preJoinSrc, /\[open,\s*camPref,\s*prefs\.mic,\s*wantVideo,\s*facing,\s*useFacing,\s*retrySeq\]/);
    assert.match(preJoinSrc, /trackFacing === "environment"/);
    assert.match(preJoinSrc, /setFacing\(toggleCameraFacing\(effectiveFacing\)\)/);
    assert.match(preJoinSrc, /aria-label=\{effectiveFacing === "user" \? "Switch to back camera" : "Switch to front camera"\}/);
    assert.match(preJoinSrc, /\{effectiveFacing === "user" \? "Flip camera" : "Front camera"\}/);
    assert.match(preJoinSrc, /summary className="flex min-h-\[44px\] cursor-pointer/);
    assert.match(preJoinSrc, /toggleCameraFacing/);
    assert.match(preJoinSrc, /isPermissionDeniedError/);
    assert.match(preJoinSrc, /Tap to test audio/);
    assert.match(preJoinSrc, /visibilitychange/);
    assert.match(preJoinSrc, /orientationchange/);
  });

  it("keeps CallPanel draggable self-view PiP, track liveness inspection, cancel re-snap, keyboard corner toggle, incoming-call label, and playback recovery wired without 100vh", () => {
    assert.match(callPanelSrc, /inspectLocalTracks\(local\)/);
    assert.match(callPanelSrc, /onPointerCancel=\{cancelPipDrag\}/);
    assert.match(callPanelSrc, /role="region"/);
    assert.match(callPanelSrc, /Move preview corner/);
    assert.match(callPanelSrc, /role="alert" aria-label="Incoming call"/);
    assert.match(callPanelSrc, /snapPipCorner/);
    assert.match(callPanelSrc, /clampPipPosition/);
    assert.match(callPanelSrc, /pipCornerCoords/);
    assert.match(callPanelSrc, /visibilitychange/);
    assert.match(callPanelSrc, /orientationchange/);
    assert.doesNotMatch(callPanelSrc, /100vh/);
  });

  it("keeps RoomThread chat composer above mobile keyboard and home indicator with 100dvh", () => {
    assert.match(roomThreadSrc, /100dvh/);
    assert.doesNotMatch(roomThreadSrc, /100vh/);
    assert.match(roomThreadSrc, /env\(safe-area-inset-bottom\)/);
    assert.match(roomThreadSrc, /scrollIntoView\(\{\s*block:\s*"nearest"\s*\}\)/);
    assert.match(roomThreadSrc, /min-h-\[44px\]/);
  });

  it("wires RoomCall mobile-stage layout, draggable self-view PiP, mobile overflow sheet, inspectLocalTracks recovery, and Tile resume", () => {
    assert.match(roomCallSrc, /resolveCallLayout\(view,\s*wide\)/);
    assert.match(roomCallSrc, /pickActiveSpeaker\(/);
    assert.match(roomCallSrc, /clampPipPosition\(/);
    assert.match(roomCallSrc, /snapPipCorner\(/);
    assert.match(roomCallSrc, /pipCornerCoords\(/);
    assert.match(roomCallSrc, /onPointerCancel=\{cancelPipDrag\}/);
    assert.match(roomCallSrc, /Move preview corner/);
    assert.match(roomCallSrc, /inspectLocalTracks\(local\)/);
    assert.match(roomCallSrc, /aria-label="Mobile call controls"/);
    assert.match(roomCallSrc, /window\.addEventListener\("pageshow",\s*play\)/);
    assert.match(roomCallSrc, /window\.addEventListener\("orientationchange",\s*play\)/);
  });

  it("guards RoomCall mic recovery on switchDevice resolution and keeps mobile participant strip mounted for non-stage peers", () => {
    assert.match(roomCallSrc, /async function switchDevice\(kind: "cam" \| "mic", deviceId: string\): Promise<boolean>/);
    const toggleMicMatch = roomCallSrc.match(/function toggleMic\(\) \{[\s\S]*?\n {2}\}/);
    assert.ok(toggleMicMatch, "toggleMic must exist in RoomCall.tsx");
    assert.match(toggleMicMatch[0], /switchDevice\("mic",[\s\S]*?\)\.then\(\(ok\) => \{[\s\S]*?if \(ok\) setMic\(true\);/);
    assert.match(roomCallSrc, /const stripPeers = tiles\.filter\(\(p\) => p\.uid !== stageUid\);/);
    assert.match(roomCallSrc, /\{stripPeers\.length > 0 && \(\s*<div[^>]*aria-label="Other participants"/);
  });

  it("keeps mobile filmstrip thumbnail names readable below the video, hides meeting/page header during active embedded calls, avoids stacked bottom padding, compacts short viewports, and preserves incoming call rings", () => {
    assert.match(callModeSrc, /import "\.\/room-call-mobile\.css";/);
    assert.match(mobileFilmstripCss, /@media \(max-width: 639\.98px\)/);
    assert.match(mobileFilmstripCss, /#aq-frame:has\(section\[aria-label="Room call"\]:not\(\.fixed\)\)/);
    assert.match(mobileFilmstripCss, /main:has\(section\[aria-label="Room call"\]:not\(\.fixed\)\) > header:has\(h1\)/);
    assert.match(mobileFilmstripCss, /\[aria-label="Other participants"\] > div > \.group > span\[data-ay-skip="1"\]/);
    assert.match(mobileFilmstripCss, /position:\s*static;/);
    assert.match(mobileFilmstripCss, /padding-inline-end:\s*calc\(5\.5rem \+ env\(safe-area-inset-right, 0px\)\);/);
    assert.doesNotMatch(mobileFilmstripCss, /padding-bottom:\s*calc\(3\.75rem/);
    assert.match(mobileFilmstripCss, /section\[aria-label="Room call"\]:not\(\.fixed\)\s*\{\s*padding-bottom:\s*calc\(3\.5rem \+ env\(safe-area-inset-bottom, 0px\)\);/);
    assert.match(mobileFilmstripCss, /\.aq-bot-panel\.aq-dock-compact:not\(:has\(\[aria-label="Incoming call"\]\)\)/);
    assert.match(mobileFilmstripCss, /@media \(max-width: 639\.98px\) and \(max-height: 700px\)/);
    assert.match(mobileFilmstripCss, /@media \(max-width: 639\.98px\) and \(max-height: 600px\)/);
  });
});

describe("video conferencing UI/UX optimizations (#583)", () => {
  const roomCallSrc = readFileSync(new URL("./RoomCall.tsx", import.meta.url), "utf8");
  const callPanelSrc = readFileSync(new URL("./CallPanel.tsx", import.meta.url), "utf8");
  const recorderSrc = readFileSync(new URL("./MeetingRecorder.tsx", import.meta.url), "utf8");
  const livePanelSrc = readFileSync(new URL("../cast/LivePanel.tsx", import.meta.url), "utf8");
  const mobileFilmstripCss = readFileSync(new URL("./room-call-mobile.css", import.meta.url), "utf8");

  it("grades link quality and formats accessible connection labels", () => {
    assert.equal(linkGrade(undefined), 0);
    assert.equal(linkGrade(null), 0);
    assert.equal(linkGrade({ lossPct: 0.5, rttMs: 80 }), 3);
    assert.equal(linkGrade({ lossPct: 3.2, rttMs: 300 }), 2);
    assert.equal(linkGrade({ lossPct: 8.5, rttMs: 650 }), 1);
    assert.equal(linkGrade({ lossPct: 0.2, rttMs: 520 }), 1);
    assert.equal(linkGradeLabel(3), "Good connection");
    assert.equal(linkGradeLabel(2), "Fair connection");
    assert.equal(linkGradeLabel(1), "Poor connection");
    assert.equal(linkGradeLabel(0), "");
  });

  it("avoids negative or collapsed stage maxWidth on short landscape phone viewports", () => {
    assert.equal(stageMaxWidthPx(0), undefined);
    assert.equal(stageMaxWidthPx(120), undefined);
    assert.equal(stageMaxWidthPx(180), undefined);
    assert.equal(stageMaxWidthPx(Number.NaN), undefined);
    assert.equal(stageMaxWidthPx(400), Math.floor(((400 - 120) * 16) / 9));
    assert.equal(stageMaxWidthPx(720), Math.floor(((720 - 120) * 16) / 9));
  });

  it("detects front vs rear camera facing mode safely and enables speaker detection for 1+ peers", () => {
    assert.equal(detectCameraFacing(null), "user");
    assert.equal(detectCameraFacing({ getSettings: () => ({ facingMode: "user" }) }), "user");
    assert.equal(detectCameraFacing({ getSettings: () => ({ facingMode: "environment" }) }), "environment");
    assert.equal(detectCameraFacing({ getSettings: () => { throw new Error("boom"); } }), "user");
    assert.equal(shouldEnableSpeakerDetection(0), false);
    assert.equal(shouldEnableSpeakerDetection(1), true);
    assert.equal(shouldEnableSpeakerDetection(5), true);
  });

  it("formats 1:1 CallPanel status labels including explicit reconnecting state", () => {
    assert.deepEqual(formatCallStateLabel("reconnecting"), {
      status: "Reconnecting…",
      pill: "Reconnecting…",
      reconnecting: true,
    });
    assert.deepEqual(formatCallStateLabel("live"), {
      status: "Connected — direct, peer to peer",
      pill: "Direct, no server in between",
      reconnecting: false,
    });
    assert.deepEqual(formatCallStateLabel("calling"), {
      status: "Ringing…",
      pill: "Ringing…",
      reconnecting: false,
    });
    assert.deepEqual(formatCallStateLabel("failed"), {
      status: "Couldn’t connect",
      pill: "Couldn’t connect",
      reconnecting: false,
    });
  });

  it("memoizes Tile & Video, guards srcObject churn, isolates CountdownPill, hoists aq-cheer keyframes, and prunes recorder videos", () => {
    assert.match(roomCallSrc, /const Tile = memo\(function Tile/);
    assert.match(roomCallSrc, /const CountdownPill = memo\(function CountdownPill/);
    assert.match(roomCallSrc, /if \(el\.srcObject !== stream\) el\.srcObject = stream;/);
    assert.doesNotMatch(roomCallSrc, /<style>\{`@keyframes aq-cheer/);
    assert.match(mobileFilmstripCss, /@keyframes aq-cheer/);
    assert.match(callPanelSrc, /const Video = memo\(function Video/);
    assert.match(callPanelSrc, /if \(el\.srcObject !== stream\) el\.srcObject = stream;/);
    assert.match(recorderSrc, /if \(!active\.has\(uid\)\)/);
    assert.match(recorderSrc, /document\.visibilityState === "hidden" && !state\.current\.rec/);
  });

  it("surfaces persistent REC/LIVE status badges, CallPanel quality bars, alert role on errors, and 44px mobile touch targets", () => {
    assert.match(roomCallSrc, /aria-label="Recording in progress"/);
    assert.match(roomCallSrc, /aria-label="Live stream in progress"/);
    assert.match(roomCallSrc, /<p role="alert" className=/);
    assert.match(roomCallSrc, /shouldEnableSpeakerDetection\(tiles\.length\)/);
    assert.match(roomCallSrc, /stageMaxWidthPx\(box\.h\)/);
    assert.match(roomCallSrc, /shouldMirrorVideo\(sharing, detectCameraFacing/);
    assert.match(callPanelSrc, /formatCallStateLabel\(state\)/);
    assert.match(callPanelSrc, /linkGrade\(link\)/);
    assert.match(callPanelSrc, /shouldMirrorVideo\(false, detectCameraFacing/);
    assert.match(recorderSrc, /min-h-\[44px\]/);
    assert.match(livePanelSrc, /min-h-\[44px\]/);
  });

  it("keeps mobile filmstrip options button >= 44x44px, ensures LinkNote and LivePanel mobile touch widths, and memoizes recorder peers", () => {
    const filmstripOptRule = mobileFilmstripCss.match(
      /button\[aria-label\^="Options for "\]\s*\{[^}]*\}/,
    );
    assert.ok(filmstripOptRule, "mobile filmstrip options button CSS rule must exist");
    assert.match(filmstripOptRule[0], /width:\s*2\.75rem;/);
    assert.match(filmstripOptRule[0], /height:\s*2\.75rem;/);
    assert.doesNotMatch(filmstripOptRule[0], /1\.75rem/);
    assert.match(callPanelSrc, /min-h-\[44px\] min-w-\[44px\][\s\S]*?Hide the detail/);
    assert.match(livePanelSrc, /min-h-\[44px\] min-w-\[44px\] items-center justify-center[\s\S]*?>Hide</);
    assert.match(roomCallSrc, /const episodePeers = useMemo\(/);
    assert.match(roomCallSrc, /const meetingPeers = useMemo\(/);
    assert.match(roomCallSrc, /peers=\{episodePeers\}/);
    assert.match(roomCallSrc, /peers=\{meetingPeers\}/);
  });
});
