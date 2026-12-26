import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  classifyRoomError,
  isRoomReadOnly,
  shouldStopRoomPolling,
} from "./room-thread-state.ts";

describe("room-thread-state error classification and polling", () => {
  it("classifies 401/403/404 as non-retryable and stops polling", () => {
    const e401 = classifyRoomError({ status: 401 });
    assert.equal(e401.status, 401);
    assert.equal(e401.retryable, false);
    assert.equal(shouldStopRoomPolling({ status: 401 }), true);

    const e403 = classifyRoomError({ status: 403 });
    assert.equal(e403.status, 403);
    assert.equal(e403.retryable, false);
    assert.equal(shouldStopRoomPolling({ status: 403 }), true);

    const e404 = classifyRoomError({ status: 404 });
    assert.equal(e404.status, 404);
    assert.equal(e404.retryable, false);
    assert.equal(shouldStopRoomPolling({ status: 404 }), true);
  });

  it("classifies 429, 5xx, and network errors as retryable and keeps polling eligible", () => {
    const e429 = classifyRoomError({ status: 429 });
    assert.equal(e429.status, 429);
    assert.equal(e429.retryable, true);
    assert.equal(shouldStopRoomPolling({ status: 429 }), false);

    const e500 = classifyRoomError({ status: 500 });
    assert.equal(e500.status, 500);
    assert.equal(e500.retryable, true);
    assert.equal(shouldStopRoomPolling({ status: 500 }), false);

    const eNet = classifyRoomError(new Error("Failed to fetch"));
    assert.equal(eNet.status, null);
    assert.equal(eNet.retryable, true);
    assert.equal(shouldStopRoomPolling(new Error("Failed to fetch")), false);
  });

  it("detects read-only admin viewing from read_only or is_member flags", () => {
    assert.equal(isRoomReadOnly({ read_only: true, is_member: false }), true);
    assert.equal(isRoomReadOnly({ is_member: false }), true);
    assert.equal(isRoomReadOnly({ read_only: true }), true);
    assert.equal(isRoomReadOnly({ is_member: true, read_only: false }), false);
    assert.equal(isRoomReadOnly({}), false);
    assert.equal(isRoomReadOnly(null), false);
    assert.equal(isRoomReadOnly(undefined), false);
  });
});

describe("RoomThread source guards", () => {
  it("surfaces error state, supports read-only admin view, preserves 100dvh, and avoids dangerouslySetInnerHTML", () => {
    const src = readFileSync(new URL("./RoomThread.tsx", import.meta.url), "utf8");
    assert.match(src, /classifyRoomError/);
    assert.match(src, /shouldStopRoomPolling/);
    assert.match(src, /isRoomReadOnly/);
    assert.match(src, /role="alert"/);
    assert.match(src, /100dvh/);
    assert.equal(src.includes("dangerouslySetInnerHTML"), false);
  });
});
