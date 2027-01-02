import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  AUTOPUBLISH_STATUS_LABELS,
  filterAutoPublishItems,
  formatCoins,
  formatTierSharePct,
  kindDisplayName,
  normalizeAutoPublishStatus,
  platformDisplayName,
  safeExternalUrl,
  summarizeAdminQueue,
  summarizeItemStatuses,
  type AutoPublishItem,
} from "./autopublish.ts";

function sampleItem(overrides: Partial<AutoPublishItem> = {}): AutoPublishItem {
  return {
    kind: "track",
    item_id: 501,
    studio: "artasound",
    title: "Solar Echoes",
    public_url: "https://artaquest.com/listen/501/",
    outbox_status: "pending",
    created: 1735000000,
    updated: 1735000100,
    platforms: [
      { platform: "youtube", status: "published", url: "https://www.youtube.com/watch?v=mockYtE2e01" },
      { platform: "instagram", status: "pending", url: "" },
      { platform: "tiktok", status: "failed", url: "", error: "HTTP 401" },
      { platform: "x", status: "not_connected", url: "" },
      { platform: "linkedin", status: "skipped", url: "" },
    ],
    earnings: {
      credited_coins: 100,
      net_coins: 200,
      entries: 1,
      tier: "Creator",
      tier_share: 0.5,
      by_platform: { youtube: 100 },
    },
    ...overrides,
  };
}

describe("autopublish status normalization & labels", () => {
  it("maps raw queue/outbox states into the 5 canonical UI statuses", () => {
    assert.equal(normalizeAutoPublishStatus("queued"), "pending");
    assert.equal(normalizeAutoPublishStatus("running"), "pending");
    assert.equal(normalizeAutoPublishStatus("retry"), "pending");
    assert.equal(normalizeAutoPublishStatus("pending"), "pending");
    assert.equal(normalizeAutoPublishStatus("published"), "published");
    assert.equal(normalizeAutoPublishStatus("failed"), "failed");
    assert.equal(normalizeAutoPublishStatus("dead"), "failed");
    assert.equal(normalizeAutoPublishStatus("not_connected"), "not_connected");
    assert.equal(normalizeAutoPublishStatus("skipped"), "skipped");
    assert.equal(normalizeAutoPublishStatus("unpublished"), "skipped");
    assert.equal(normalizeAutoPublishStatus(""), "pending");
    assert.equal(AUTOPUBLISH_STATUS_LABELS.not_connected, "Not connected");
  });

  it("formats platform names, kind names, tier shares, and coins", () => {
    assert.equal(platformDisplayName("youtube"), "YouTube");
    assert.equal(platformDisplayName("shorts"), "YouTube Shorts");
    assert.equal(platformDisplayName("bsky"), "Bluesky");
    assert.equal(platformDisplayName("threads"), "Threads");
    assert.equal(kindDisplayName("lyric_video"), "Lyric Video");
    assert.equal(kindDisplayName("discussion"), "Discussion");
    assert.equal(formatTierSharePct(0), "0%");
    assert.equal(formatTierSharePct(0.5), "50%");
    assert.equal(formatTierSharePct(0.7), "70%");
    assert.equal(formatTierSharePct(0.9), "90%");
    assert.equal(formatTierSharePct(1), "100%");
    assert.equal(formatTierSharePct(1.5), "100%");
    assert.equal(formatTierSharePct(-0.2), "0%");
    assert.equal(formatCoins(0), "₳0");
    assert.equal(formatCoins(1250), "₳1,250");
    assert.equal(formatCoins(-10), "₳0");
  });
});

describe("autopublish URL safety", () => {
  it("accepts only http(s) URLs and rejects javascript:, data:, and invalid strings", () => {
    assert.equal(
      safeExternalUrl("https://www.youtube.com/watch?v=mockYtE2e01"),
      "https://www.youtube.com/watch?v=mockYtE2e01",
    );
    assert.equal(safeExternalUrl("http://example.com/post/1"), "http://example.com/post/1");
    assert.equal(safeExternalUrl("javascript:alert(1)"), null);
    assert.equal(safeExternalUrl("data:text/html,<script>alert(1)</script>"), null);
    assert.equal(safeExternalUrl(""), null);
    assert.equal(safeExternalUrl(null), null);
  });
});

describe("autopublish summaries & filtering", () => {
  it("summarizes per-item platform statuses accurately", () => {
    const summary = summarizeItemStatuses(sampleItem().platforms);
    assert.deepEqual(summary, {
      published: 1,
      pending: 1,
      failed: 1,
      not_connected: 1,
      skipped: 1,
      total: 5,
    });
  });

  it("summarizes admin queue counts across active, published, failed, and skipped/disconnected", () => {
    const q = summarizeAdminQueue({
      queued: 3,
      running: 1,
      retry: 2,
      published: 10,
      failed: 1,
      dead: 2,
      not_connected: 4,
      skipped: 5,
    });
    assert.deepEqual(q, {
      active: 6,
      published: 10,
      failed: 3,
      skippedOrDisconnected: 9,
      total: 28,
    });
  });

  it("filters items by search query and content kind", () => {
    const items = [
      sampleItem(),
      sampleItem({
        kind: "film",
        item_id: 77,
        title: "Orbital Dawn",
        platforms: [{ platform: "bsky", status: "published", url: "https://bsky.app/profile/artaquest/post/1" }],
      }),
    ];
    assert.equal(filterAutoPublishItems(items, "", "film").length, 1);
    assert.equal(filterAutoPublishItems(items, "solar").length, 1);
    assert.equal(filterAutoPublishItems(items, "bluesky").length, 1);
    assert.equal(filterAutoPublishItems(items, "failed").length, 1);
    assert.equal(filterAutoPublishItems(items, "nonexistent").length, 0);
  });
});
