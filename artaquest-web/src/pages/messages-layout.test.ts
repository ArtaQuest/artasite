import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { getMessagesPaneLayout } from "./messages-layout.ts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const messagesTsx = fs.readFileSync(path.resolve(__dirname, "./Messages.tsx"), "utf8");

test("list view (no open DM or room) shows hero, normal row padding, and full sidebar", () => {
  const layout = getMessagesPaneLayout({ side: "chats", hasPeer: false, roomId: 0 });
  assert.deepEqual(layout, {
    threadOpen: false,
    heroClass: "",
    rowClass: "",
    asideVisibilityClass: "flex",
    sidebarBodyClass: "flex shrink-0 flex-col gap-3",
  });
});

test("open DM hides PageHero, applies max-md:-my-7, and hides aside on < md", () => {
  const layout = getMessagesPaneLayout({ side: "chats", hasPeer: true, roomId: 0 });
  assert.deepEqual(layout, {
    threadOpen: true,
    heroClass: "hidden md:block",
    rowClass: "max-md:-my-7",
    asideVisibilityClass: "hidden",
    sidebarBodyClass: "flex shrink-0 flex-col gap-3",
  });
});

test("open Room (roomId > 0) matches open DM full-bleed mobile layout (#532)", () => {
  const layout = getMessagesPaneLayout({ side: "rooms", hasPeer: false, roomId: 42 });
  assert.deepEqual(layout, {
    threadOpen: true,
    heroClass: "hidden md:block",
    rowClass: "max-md:-my-7",
    asideVisibilityClass: "hidden",
    sidebarBodyClass: "flex shrink-0 flex-col gap-3",
  });
});

test("Meetings tab keeps tab strip visible in aside and hides sidebar body below tab strip on < md (#532)", () => {
  const layout = getMessagesPaneLayout({ side: "meetings", hasPeer: false, roomId: 0 });
  assert.deepEqual(layout, {
    threadOpen: false,
    heroClass: "",
    rowClass: "",
    asideVisibilityClass: "flex",
    sidebarBodyClass: "hidden shrink-0 flex-col gap-3 md:flex",
  });
});

test("Meetings tab takes precedence over stale peer/roomId so mobile keeps the tab strip visible (#532)", () => {
  const withPeer = getMessagesPaneLayout({ side: "meetings", hasPeer: true, roomId: 0 });
  const withRoom = getMessagesPaneLayout({ side: "meetings", hasPeer: false, roomId: 7 });

  assert.equal(withPeer.threadOpen, false);
  assert.equal(withPeer.asideVisibilityClass, "flex");
  assert.equal(withPeer.sidebarBodyClass, "hidden shrink-0 flex-col gap-3 md:flex");

  assert.equal(withRoom.threadOpen, false);
  assert.equal(withRoom.asideVisibilityClass, "flex");
  assert.equal(withRoom.sidebarBodyClass, "hidden shrink-0 flex-col gap-3 md:flex");
});

test("non-positive or NaN roomId does not trigger open-thread mobile layout", () => {
  for (const roomId of [0, -1, Number.NaN]) {
    const layout = getMessagesPaneLayout({ side: "rooms", hasPeer: false, roomId });
    assert.equal(layout.threadOpen, false);
    assert.equal(layout.heroClass, "");
    assert.equal(layout.rowClass, "");
    assert.equal(layout.asideVisibilityClass, "flex");
  }
});

test("Messages.tsx wires getMessagesPaneLayout for hero, row, aside, and sidebar body (#532)", () => {
  assert.match(
    messagesTsx,
    /import\s*\{[^}]*\bgetMessagesPaneLayout\b[^}]*\}\s*from\s*"\.\/messages-layout"/,
  );
  assert.match(
    messagesTsx,
    /const\s+paneLayout\s*=\s*getMessagesPaneLayout\(\{\s*side,\s*hasPeer:\s*Boolean\(peer\),\s*roomId\s*\}\)/,
  );
  assert.match(messagesTsx, /\$\{paneLayout\.heroClass\}/);
  assert.match(messagesTsx, /\$\{[\s\S]{0,600}?paneLayout\.rowClass\}/);
  assert.match(messagesTsx, /\$\{paneLayout\.asideVisibilityClass\}/);
  assert.match(messagesTsx, /<div className=\{paneLayout\.sidebarBodyClass\}>/);
  // Guard against reverting to peer-only mobile checks
  assert.doesNotMatch(messagesTsx, /\$\{peer\s*\?\s*"hidden md:block"\s*:\s*""\}/);
  assert.doesNotMatch(messagesTsx, /\$\{peer\s*\?\s*"max-md:-my-7"\s*:\s*""\}/);
});
