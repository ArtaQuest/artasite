import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  canRetryDistroKidJob,
  formatDistroKidSummary,
  getDistroKidStatusMeta,
  safeDistroKidHref,
} from "./distrokid-status.ts";

describe("distrokid-status helpers (#378)", () => {
  it("maps every lifecycle status to expected label, tone, and retryability", () => {
    assert.equal(getDistroKidStatusMeta("pending").label, "Queued");
    assert.equal(getDistroKidStatusMeta("processing").tone, "info");
    assert.equal(getDistroKidStatusMeta("needs_verification").label, "Needs 2FA");
    assert.equal(getDistroKidStatusMeta("needs_verification").actionLabel, "Resume after 2FA");
    assert.equal(getDistroKidStatusMeta("published").tone, "success");
    assert.equal(getDistroKidStatusMeta("failed").tone, "danger");
    assert.equal(getDistroKidStatusMeta("unpublished").label, "Unpublished");
    // Unknown status falls back safely to pending
    assert.equal(getDistroKidStatusMeta("mystery_state").status, "pending");
  });

  it("allows operator retry/resume only for needs_verification and failed", () => {
    assert.equal(canRetryDistroKidJob("needs_verification"), true);
    assert.equal(canRetryDistroKidJob("failed"), true);
    assert.equal(canRetryDistroKidJob("pending"), false);
    assert.equal(canRetryDistroKidJob("processing"), false);
    assert.equal(canRetryDistroKidJob("published"), false);
    assert.equal(canRetryDistroKidJob("unpublished"), false);
  });

  it("strictly allowlists https:// distrokid.com and hyperfollow.com URLs", () => {
    assert.equal(
      safeDistroKidHref("https://distrokid.com/hyperfollow/artist/track"),
      "https://distrokid.com/hyperfollow/artist/track",
    );
    assert.equal(
      safeDistroKidHref("https://www.hyperfollow.com/artist/track"),
      "https://www.hyperfollow.com/artist/track",
    );
    assert.equal(safeDistroKidHref("http://distrokid.com/insecure"), "");
    assert.equal(safeDistroKidHref("javascript:alert(1)"), "");
    assert.equal(safeDistroKidHref("https://evil.example/distrokid.com"), "");
    assert.equal(safeDistroKidHref("not-a-url"), "");
    assert.equal(safeDistroKidHref(""), "");
    assert.equal(safeDistroKidHref(null), "");
  });

  it("formats queue summary counts in display order with non-negative integers", () => {
    const summary = formatDistroKidSummary({
      pending: 2,
      processing: 1,
      needs_verification: 3,
      published: 14,
      failed: -1,
    });
    assert.deepEqual(
      summary.map((s) => [s.key, s.count]),
      [
        ["pending", 2],
        ["processing", 1],
        ["needs_verification", 3],
        ["published", 14],
        ["failed", 0],
      ],
    );
  });
});
