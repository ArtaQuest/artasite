import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  FEED_HIDE_ENDPOINT,
  applyHiddenState,
  buildHidePayload,
  canTogglePostHidden,
  feedHideLabel,
  nextHiddenState,
} from "./feed-hide.ts";

describe("feed hide helpers", () => {
  it("gates the hide toggle to operators on top-level posts only", () => {
    assert.equal(canTogglePostHidden(true, false), true);
    assert.equal(canTogglePostHidden(true), true);
    assert.equal(canTogglePostHidden(true, true), false);
    assert.equal(canTogglePostHidden(false, false), false);
    assert.equal(canTogglePostHidden(false, true), false);
  });

  it("formats reversible labels and payloads", () => {
    assert.equal(feedHideLabel(false), "Hide from feed");
    assert.equal(feedHideLabel(true), "Show in feed");
    assert.equal(nextHiddenState(false), true);
    assert.equal(nextHiddenState(true), false);
    assert.deepEqual(buildHidePayload(true), { hidden: 1 });
    assert.deepEqual(buildHidePayload(false), { hidden: 0 });
    assert.equal(FEED_HIDE_ENDPOINT(42), "/posts/42/hide");
  });

  it("updates only the matching post immutably", () => {
    const before = [
      { id: 1, hidden: false },
      { id: 2, hidden: false },
    ];
    const after = applyHiddenState(before, 2, true);
    assert.notEqual(after, before);
    assert.deepEqual(before, [
      { id: 1, hidden: false },
      { id: 2, hidden: false },
    ]);
    assert.deepEqual(after, [
      { id: 1, hidden: false },
      { id: 2, hidden: true },
    ]);
    assert.deepEqual(applyHiddenState(after, 2, false), before);
  });
});
