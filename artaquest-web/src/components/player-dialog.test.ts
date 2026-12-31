import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
  DIALOG_FOCUSABLE_SELECTOR,
  handleModalDialogKeyDown,
  type FocusableLike,
} from "./player-dialog.ts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const playerTsx = fs.readFileSync(path.resolve(__dirname, "./player.tsx"), "utf8");

function makeFocusable(name: string, log: string[]): FocusableLike {
  return { focus: () => log.push(name) };
}

function makeKeyEvent(key: string, shiftKey = false, defaultPrevented = false) {
  let prevented = false;
  let stopped = false;
  return {
    event: {
      key,
      shiftKey,
      defaultPrevented,
      preventDefault: () => {
        prevented = true;
      },
      stopPropagation: () => {
        stopped = true;
      },
    },
    get prevented() {
      return prevented;
    },
    get stopped() {
      return stopped;
    },
  };
}

function extractExportedFunction(src: string, name: string): string {
  const start = src.indexOf(`export function ${name}(`);
  assert.ok(start !== -1, `expected export function ${name} in player.tsx`);
  const nextExport = src.indexOf("\nexport function ", start + 1);
  const end = nextExport !== -1 ? nextExport : src.length;
  return src.slice(start, end);
}

test("DIALOG_FOCUSABLE_SELECTOR covers buttons, seek range inputs, and video controls (#594)", () => {
  assert.match(DIALOG_FOCUSABLE_SELECTOR, /button:not\(\[disabled\]\)/);
  assert.match(DIALOG_FOCUSABLE_SELECTOR, /input:not\(\[disabled\]\)/);
  assert.match(DIALOG_FOCUSABLE_SELECTOR, /video\[controls\]/);
  assert.match(DIALOG_FOCUSABLE_SELECTOR, /\[tabindex\]:not\(\[tabindex="-1"\]\)/);
});

test("handleModalDialogKeyDown closes dialog on Escape and respects defaultPrevented (#594)", () => {
  let closed = 0;
  const container = { contains: () => true };

  const esc = makeKeyEvent("Escape");
  const handled = handleModalDialogKeyDown(esc.event, {
    container,
    getFocusables: () => [],
    activeElement: null,
    onClose: () => {
      closed++;
    },
  });
  assert.equal(handled, true);
  assert.equal(closed, 1);
  assert.equal(esc.prevented, true);
  assert.equal(esc.stopped, true);

  const alreadyHandled = makeKeyEvent("Escape", false, true);
  const handled2 = handleModalDialogKeyDown(alreadyHandled.event, {
    container,
    getFocusables: () => [],
    activeElement: null,
    onClose: () => {
      closed++;
    },
  });
  assert.equal(handled2, false);
  assert.equal(closed, 1);
});

test("handleModalDialogKeyDown traps Tab and Shift+Tab inside focusables and pulls stray focus back (#594)", () => {
  const log: string[] = [];
  const first = makeFocusable("first", log);
  const middle = makeFocusable("middle", log);
  const last = makeFocusable("last", log);
  const items = [first, middle, last];
  const container = { contains: (node: unknown) => items.includes(node as FocusableLike) };

  // Tab on last -> wraps to first
  const tabLast = makeKeyEvent("Tab", false);
  assert.equal(
    handleModalDialogKeyDown(tabLast.event, {
      container,
      getFocusables: () => items,
      activeElement: last,
      onClose: () => {},
    }),
    true,
  );
  assert.equal(tabLast.prevented, true);
  assert.deepEqual(log, ["first"]);

  // Shift+Tab on first -> wraps to last
  const shiftFirst = makeKeyEvent("Tab", true);
  assert.equal(
    handleModalDialogKeyDown(shiftFirst.event, {
      container,
      getFocusables: () => items,
      activeElement: first,
      onClose: () => {},
    }),
    true,
  );
  assert.equal(shiftFirst.prevented, true);
  assert.deepEqual(log, ["first", "last"]);

  // Tab on middle -> leaves native focus traversal alone
  const tabMid = makeKeyEvent("Tab", false);
  assert.equal(
    handleModalDialogKeyDown(tabMid.event, {
      container,
      getFocusables: () => items,
      activeElement: middle,
      onClose: () => {},
    }),
    false,
  );
  assert.equal(tabMid.prevented, false);

  // Tab when activeElement escaped outside container -> pulls to first
  const strayTab = makeKeyEvent("Tab", false);
  assert.equal(
    handleModalDialogKeyDown(strayTab.event, {
      container,
      getFocusables: () => items,
      activeElement: { outside: true },
      onClose: () => {},
    }),
    true,
  );
  assert.equal(strayTab.prevented, true);
  assert.deepEqual(log, ["first", "last", "first"]);

  // Shift+Tab when activeElement escaped outside container -> pulls to last
  const strayShift = makeKeyEvent("Tab", true);
  assert.equal(
    handleModalDialogKeyDown(strayShift.event, {
      container,
      getFocusables: () => items,
      activeElement: { outside: true },
      onClose: () => {},
    }),
    true,
  );
  assert.equal(strayShift.prevented, true);
  assert.deepEqual(log, ["first", "last", "first", "last"]);
});

test("handleModalDialogKeyDown falls back to focusing container when empty and ignores other keys (#594)", () => {
  const log: string[] = [];
  const container = {
    contains: () => false,
    focus: () => log.push("container"),
  };

  const tabEmpty = makeKeyEvent("Tab", false);
  assert.equal(
    handleModalDialogKeyDown(tabEmpty.event, {
      container,
      getFocusables: () => [],
      activeElement: null,
      onClose: () => {},
    }),
    true,
  );
  assert.equal(tabEmpty.prevented, true);
  assert.deepEqual(log, ["container"]);

  const enter = makeKeyEvent("Enter", false);
  assert.equal(
    handleModalDialogKeyDown(enter.event, {
      container,
      getFocusables: () => [],
      activeElement: null,
      onClose: () => {},
    }),
    false,
  );
  assert.equal(enter.prevented, false);
});

test("PlayerBar Now playing sheet has aria-modal, Escape close, focus trap, and trigger focus restoration (#594)", () => {
  const playerBar = extractExportedFunction(playerTsx, "PlayerBar");

  assert.match(
    playerBar,
    /<div[^>]*ref=\{sheetRef\}[^>]*tabIndex=\{-1\}[^>]*className="aq-pl-sheet"[^>]*role="dialog"[^>]*aria-modal="true"[^>]*aria-label="Now playing"/,
  );
  assert.match(
    playerBar,
    /<button\s+ref=\{openBtnRef\}\s+type="button"\s+className="aq-pl-meta"\s+onClick=\{\(\)\s*=>\s*setBig\(true\)\}\s+aria-label="Open now playing">/,
  );
  assert.match(playerBar, /attachModalDialogBehavior\(dialog,\s*\{/);
  assert.match(playerBar, /onClose:\s*\(\)\s*=>\s*setBig\(false\)/);
  assert.match(playerBar, /restoreFocusTo:\s*openBtnRef\.current/);
  // Effect depends on boolean presence (hasItem), not track object identity, so Next/Prev does not steal focus.
  assert.match(playerBar, /const\s+hasItem\s*=\s*Boolean\(item\)/);
  assert.match(playerBar, /\},\s*\[big,\s*hasItem\]\)/);
});

test("VideoLightbox dialog has aria-modal, focus entry/trap, and focus restoration without re-running on parent re-render (#594)", () => {
  const videoLightbox = extractExportedFunction(playerTsx, "VideoLightbox");

  assert.match(
    videoLightbox,
    /<div[^>]*ref=\{dialogRef\}[^>]*tabIndex=\{-1\}[^>]*className="aq-vl"[^>]*role="dialog"[^>]*aria-modal="true"[^>]*aria-label="Video player"/,
  );
  assert.match(videoLightbox, /const\s+onCloseRef\s*=\s*useRef\(onClose\)/);
  assert.match(videoLightbox, /attachModalDialogBehavior\(dialog,\s*\{/);
  assert.match(videoLightbox, /onClose:\s*\(\)\s*=>\s*onCloseRef\.current\(\)/);
  assert.match(videoLightbox, /\},\s*\[\]\)/);
});
