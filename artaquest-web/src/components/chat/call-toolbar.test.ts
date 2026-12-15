import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  DARK_SURFACE_CLASS,
  NOISE_FILTER_OPTIONS,
  audioButtonLabel,
  handleCallEscape,
  isNoiseFilterActive,
  participantsButtonLabel,
  toggleBoardView,
  toggleMenu,
  toggleStageView,
  videoButtonLabel,
} from "./call-toolbar.ts";

describe("call toolbar menu state", () => {
  it("opens a closed menu, switches between menus, and closes on repeat click", () => {
    assert.equal(toggleMenu("", "audio"), "audio");
    assert.equal(toggleMenu("audio", "video"), "video");
    assert.equal(toggleMenu("video", "video"), "");
    assert.equal(toggleMenu("more", "participants"), "participants");
  });

  it("closes open menus on Escape before closing pace panel or exiting focus mode", () => {
    assert.deepEqual(
      handleCallEscape({ openMenu: "audio", paceOpen: true, focus: true }),
      { openMenu: "", paceOpen: true, focus: true, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openMenu: "", paceOpen: true, focus: true }),
      { openMenu: "", paceOpen: false, focus: true, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openMenu: "", paceOpen: false, focus: true }),
      { openMenu: "", paceOpen: false, focus: false, handled: true },
    );
    assert.deepEqual(
      handleCallEscape({ openMenu: "", paceOpen: false, focus: false }),
      { openMenu: "", paceOpen: false, focus: false, handled: false },
    );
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
