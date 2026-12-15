import assert from "node:assert/strict";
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
  toggleBoardView,
  toggleMenu,
  toggleStageView,
  videoButtonLabel,
  type CallMenu,
  type CallSectionNode,
} from "./call-toolbar.ts";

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
