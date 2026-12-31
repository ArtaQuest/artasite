import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
  applyMarkSeen,
  computeInboxUnread,
  hasUnreadRoom,
} from "./chat-unread.ts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const chatStoreTs = fs.readFileSync(path.resolve(__dirname, "./chat-store.ts"), "utf8");
const messagesTsx = fs.readFileSync(path.resolve(__dirname, "../pages/Messages.tsx"), "utf8");

test("Case A: markSeen on an unmuted inbox chat excludes muted chats from global unread (#589)", () => {
  const items = [
    { id: 1, unread: 5, muted: true },
    { id: 2, unread: 1, muted: false },
  ];
  const next = applyMarkSeen("chats", items, 1, 2);
  assert.equal(next.changed, true);
  assert.equal(next.unread, 0);
  assert.equal(next.items[0].unread, 5);
  assert.equal(next.items[1].unread, 0);
});

test("markSeen on one of multiple unmuted inbox chats keeps remaining unmuted count and excludes muted (#589)", () => {
  const items = [
    { id: 10, unread: 4, muted: true },
    { id: 11, unread: 2, muted: false },
    { id: 12, unread: 3, muted: false },
  ];
  const next = applyMarkSeen("chats", items, 5, 11);
  assert.equal(next.changed, true);
  assert.equal(next.unread, 3);
  assert.equal(next.items[0].unread, 4);
  assert.equal(next.items[1].unread, 0);
  assert.equal(next.items[2].unread, 3);
});

test("Case B: markSeen on non-inbox tabs (archived, requests, blocked) preserves global inbox unread (#589)", () => {
  for (const box of ["archived", "requests", "blocked"] as const) {
    const items = [
      { id: 20, unread: 3, muted: false },
      { id: 21, unread: 0, muted: false },
    ];
    const next = applyMarkSeen(box, items, 2, 20);
    assert.equal(next.changed, true, `expected change for box=${box}`);
    assert.equal(next.unread, 2, `inbox unread must stay 2 on box=${box}`);
    assert.equal(next.items[0].unread, 0, `local row unread should zero on box=${box}`);
  }
});

test("markSeen with unknown chatId is a no-op (#589)", () => {
  const items = [{ id: 1, unread: 2, muted: false }];
  const next = applyMarkSeen("chats", items, 2, 999);
  assert.equal(next.changed, false);
  assert.equal(next.unread, 2);
  assert.equal(next.items[0].unread, 2);
});

test("computeInboxUnread excludes muted chats on inbox and preserves prevUnread off-inbox (#589)", () => {
  const items = [
    { id: 1, unread: 7, muted: true },
    { id: 2, unread: 3, muted: false },
  ];
  assert.equal(computeInboxUnread("chats", items, 99), 3);
  assert.equal(computeInboxUnread("archived", items, 5), 5);
  assert.equal(computeInboxUnread("requests", items, 5), 5);
  assert.equal(computeInboxUnread("blocked", items, 5), 5);
});

test("Case C: hasUnreadRoom ignores muted rooms and lights up only for unmuted unread rooms (#589)", () => {
  assert.equal(hasUnreadRoom(null), false);
  assert.equal(hasUnreadRoom(undefined), false);
  assert.equal(hasUnreadRoom([]), false);
  assert.equal(
    hasUnreadRoom([
      { unread: 4, muted: true },
      { unread: 0, muted: false },
    ]),
    false,
  );
  assert.equal(
    hasUnreadRoom([
      { unread: 4, muted: true },
      { unread: 1, muted: false },
    ]),
    true,
  );
  assert.equal(hasUnreadRoom([{ unread: 2 }]), true);
});

test("chat-store.ts wires markSeen, refresh, and applyRelation through chat-unread helpers (#589)", () => {
  assert.match(chatStoreTs, /import\s*\{\s*applyMarkSeen,\s*computeInboxUnread\s*\}\s*from\s*"\.\/chat-unread"/);
  assert.match(chatStoreTs, /export function markSeen\([\s\S]*?applyMarkSeen\(state\.box,\s*page\.items,\s*state\.unread,\s*chatId\)/);
  assert.doesNotMatch(
    chatStoreTs,
    /items\.reduce\(\(n,\s*c\)\s*=>\s*n\s*\+\s*\(c\.unread\s*\|\|\s*0\),\s*0\)/,
    "chat-store.ts must not sum unread without box/muted guards",
  );
});

test("Messages.tsx Rooms tab dot uses hasUnreadRoom and excludes muted rooms (#589)", () => {
  assert.match(messagesTsx, /import\s*\{\s*hasUnreadRoom\s*\}\s*from\s*"\.\.\/lib\/chat-unread"/);
  assert.match(messagesTsx, /k === "rooms"\s*&&\s*hasUnreadRoom\(rooms\)/);
  assert.doesNotMatch(
    messagesTsx,
    /k === "rooms"\s*&&\s*rooms\s*&&\s*rooms\.some\(\(r\)\s*=>\s*r\.unread\s*>\s*0\)\s*&&/,
    "Rooms tab dot must not ignore r.muted",
  );
});
