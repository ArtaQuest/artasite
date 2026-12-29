import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  MIN_SCHEDULE_LEAD_MS,
  buildKernelImportPayload,
  buildNotebookSavePayload,
  buildReleaseIngestFormData,
  buildSelectOutputsPayload,
  formatDistributeSummary,
  isListenPath,
  minScheduleDatetimeLocal,
  postDistributeRelease,
  postImportKernel,
  postIngestRelease,
  releaseDistributePath,
  releaseListenPath,
  validatePublishAt,
} from "./release.ts";

describe("/listen/:id routing (#417)", () => {
  it("matches numeric /listen/:id and /listen/:id/ paths and rejects invalid ones", () => {
    assert.equal(isListenPath("/listen/42"), true);
    assert.equal(isListenPath("/listen/42/"), true);
    assert.equal(isListenPath("/listen/1"), true);
    assert.equal(isListenPath("/listen"), false);
    assert.equal(isListenPath("/listen/"), false);
    assert.equal(isListenPath("/listen/abc"), false);
    assert.equal(isListenPath("/listen/42/extra"), false);
    assert.equal(isListenPath("/music/42"), false);
  });

  it("builds canonical listen and distribute paths for positive track IDs", () => {
    assert.equal(releaseListenPath(42), "/listen/42/");
    assert.equal(releaseDistributePath(42), "/releases/42/distribute");
    assert.throws(() => releaseListenPath(0));
    assert.throws(() => releaseDistributePath(-5));
  });
});

describe("AI-generated payload in importKernel & notebook save (#417)", () => {
  it("defaults ai_generated to 1 and respects explicit false/true", () => {
    assert.deepEqual(
      buildKernelImportPayload("  https://www.kaggle.com/code/artaceo/track-03  "),
      { url: "https://www.kaggle.com/code/artaceo/track-03", ai_generated: 1 },
    );
    assert.deepEqual(
      buildKernelImportPayload("https://www.kaggle.com/code/artaceo/manual", false),
      { url: "https://www.kaggle.com/code/artaceo/manual", ai_generated: 0 },
    );
    assert.deepEqual(
      buildNotebookSavePayload({ title: "Track 03", ai_generated: true }),
      { title: "Track 03", ai_generated: 1 },
    );
    assert.deepEqual(
      buildNotebookSavePayload({ title: "Manual", ai_generated: false }),
      { title: "Manual", ai_generated: 0 },
    );
    assert.deepEqual(
      buildSelectOutputsPayload(["track03.wav"], "music", true),
      { files: ["track03.wav"], kind: "music", ai_generated: 1 },
    );
  });

  it("POSTs ai_generated to /wp-json/aq/v1/studio/kernels via postImportKernel", async () => {
    let seenUrl = "";
    let seenMethod = "";
    let seenBody = "";
    const mockFetch = async (url: string, init?: RequestInit) => {
      seenUrl = url;
      seenMethod = String(init?.method || "");
      seenBody = String(init?.body || "");
      return new Response(JSON.stringify({ id: 99, existing: false }), {
        status: 200,
        headers: { "Content-Type": "application/json" },
      });
    };

    const res = await postImportKernel("https://www.kaggle.com/code/artaceo/track-03", true, mockFetch);
    assert.equal(res.id, 99);
    assert.equal(seenUrl, "/wp-json/aq/v1/studio/kernels");
    assert.equal(seenMethod, "POST");
    assert.deepEqual(JSON.parse(seenBody), {
      url: "https://www.kaggle.com/code/artaceo/track-03",
      ai_generated: 1,
    });
  });
});

describe("Distribute button POST & ReleaseUpload FormData (#417, #450)", () => {
  it("POSTs to /wp-json/aq/v1/releases/{id}/distribute and formats status summary", async () => {
    let seenUrl = "";
    let seenMethod = "";
    let seenBody = "";
    const mockFetch = async (url: string, init?: RequestInit) => {
      seenUrl = url;
      seenMethod = String(init?.method || "");
      seenBody = String(init?.body || "");
      return new Response(
        JSON.stringify({
          ok: true,
          outbox_id: 12,
          queued_platforms: ["youtube", "instagram", "tiktok"],
          distrokid_job_id: 7,
          queue_enabled: true,
        }),
        { status: 200, headers: { "Content-Type": "application/json" } },
      );
    };

    const res = await postDistributeRelease(42, mockFetch);
    assert.equal(seenUrl, "/wp-json/aq/v1/releases/42/distribute");
    assert.equal(seenMethod, "POST");
    assert.deepEqual(JSON.parse(seenBody), {});
    assert.equal(res.ok, true);
    assert.equal(res.outbox_id, 12);
    assert.equal(res.distrokid_job_id, 7);
    assert.deepEqual(res.queued_platforms, ["youtube", "instagram", "tiktok"]);
    assert.equal(
      formatDistributeSummary(res),
      "Queued for youtube, instagram, tiktok · DistroKid job #7",
    );
    assert.match(
      formatDistributeSummary({ ok: true, queued_platforms: [], queue_enabled: false }),
      /paused/i,
    );
    assert.equal(
      formatDistributeSummary({
        ok: true,
        queued_platforms: ["youtube", "shorts"],
        publish_at: "2026-12-30T12:00:00Z",
        scheduled: true,
      }),
      "Scheduled for 2026-12-30T12:00:00Z · Queued for youtube, shorts",
    );
  });

  it("POSTs optional publish_at when distributing a scheduled release (#450)", async () => {
    let seenBody = "";
    const mockFetch = async (_url: string, init?: RequestInit) => {
      seenBody = String(init?.body || "");
      return new Response(
        JSON.stringify({
          ok: true,
          outbox_id: 15,
          queued_platforms: ["youtube", "shorts"],
          publish_at: "2026-12-30T12:00:00Z",
          scheduled: true,
        }),
        { status: 200, headers: { "Content-Type": "application/json" } },
      );
    };

    const res = await postDistributeRelease(42, mockFetch, {}, "2026-12-30T12:00:00Z");
    assert.deepEqual(JSON.parse(seenBody), { publish_at: "2026-12-30T12:00:00Z" });
    assert.equal(res.scheduled, true);
    assert.equal(res.publish_at, "2026-12-30T12:00:00Z");
  });

  it("builds multipart/form-data for /releases/ingest with defaults, short_video, and publish_at", async () => {
    const audio = new Blob(["FAKEWAV"], { type: "audio/wav" });
    const video = new Blob(["FAKEMP4"], { type: "video/mp4" });
    const shortVideo = new Blob(["FAKESHORTMP4"], { type: "video/mp4" });
    const cover = new Blob(["FAKEPNG"], { type: "image/png" });
    const nb = new Blob(["{}"], { type: "application/json" });

    const fd = buildReleaseIngestFormData({
      title: "Track 03 (Japanese)",
      artist_name: "ArtaQuest",
      language: "Japanese",
      genre: "Electronic",
      caption: "New release",
      ai_generated: true,
      notebook_url: "https://www.kaggle.com/code/artaceo/track-03",
      publish_now: true,
      audio,
      audioFilename: "track03.wav",
      video,
      videoFilename: "track03.mp4",
      short_video: shortVideo,
      shortVideoFilename: "track03_short.mp4",
      cover,
      coverFilename: "cover.png",
      notebook_file: nb,
      notebookFilename: "track03.ipynb",
    });

    assert.equal(fd.get("title"), "Track 03 (Japanese)");
    assert.equal(fd.get("artist_name"), "ArtaQuest");
    assert.equal(fd.get("language"), "Japanese");
    assert.equal(fd.get("genre"), "Electronic");
    assert.equal(fd.get("caption"), "New release");
    assert.equal(fd.get("ai_generated"), "1");
    assert.equal(fd.get("notebook_url"), "https://www.kaggle.com/code/artaceo/track-03");
    assert.equal(fd.get("publish_now"), "1");
    assert.ok(fd.get("audio") instanceof Blob);
    assert.ok(fd.get("video") instanceof Blob);
    assert.ok(fd.get("short_video") instanceof Blob);
    assert.ok(fd.get("cover") instanceof Blob);
    assert.ok(fd.get("notebook_file") instanceof Blob);

    const scheduledFd = buildReleaseIngestFormData({
      title: "Scheduled Track",
      audio,
      publish_now: true,
      publish_at: "2026-12-30T15:00:00Z",
    });
    assert.equal(scheduledFd.get("publish_at"), "2026-12-30T15:00:00Z");
    assert.equal(scheduledFd.get("publish_now"), null);

    let seenUrl = "";
    let seenIsFormData = false;
    const mockFetch = async (url: string, init?: RequestInit) => {
      seenUrl = url;
      seenIsFormData = init?.body instanceof FormData;
      return new Response(
        JSON.stringify({
          ok: true,
          track_id: 303,
          public_url: "/listen/303/",
          notebook_id: 88,
          state: "published",
        }),
        { status: 200, headers: { "Content-Type": "application/json" } },
      );
    };

    const res = await postIngestRelease(
      { title: "Track 03", audio, audioFilename: "track03.wav" },
      mockFetch,
    );
    assert.equal(seenUrl, "/wp-json/aq/v1/releases/ingest");
    assert.equal(seenIsFormData, true);
    assert.equal(res.track_id, 303);
    assert.equal(res.public_url, "/listen/303/");
  });
});

describe("Scheduled release >=24h advance validation (#450)", () => {
  const fixedNow = Date.parse("2026-12-28T12:00:00Z");

  it("rejects empty, invalid, and <24h timestamps with DistroKid sync guidance", () => {
    const empty = validatePublishAt("", fixedNow);
    assert.equal(empty.ok, false);

    const invalid = validatePublishAt("not-a-date", fixedNow);
    assert.equal(invalid.ok, false);

    const sameDay = validatePublishAt("2026-12-28T18:00:00Z", fixedNow);
    assert.equal(sameDay.ok, false);
    if (!sameDay.ok) {
      assert.match(sameDay.error, /24 hours/i);
      assert.match(sameDay.error, /DistroKid/i);
    }

    const almost24h = validatePublishAt("2026-12-29T11:59:59Z", fixedNow);
    assert.equal(almost24h.ok, false);
  });

  it("accepts >=24h timestamps and normalizes to UTC ISO-8601", () => {
    const exact24h = validatePublishAt("2026-12-29T12:00:00Z", fixedNow);
    assert.equal(exact24h.ok, true);
    if (exact24h.ok) {
      assert.equal(exact24h.iso, "2026-12-29T12:00:00Z");
      assert.equal(exact24h.timestampMs, fixedNow + MIN_SCHEDULE_LEAD_MS);
    }

    const futureOffset = validatePublishAt("2026-12-30T15:30:00+03:00", fixedNow);
    assert.equal(futureOffset.ok, true);
    if (futureOffset.ok) {
      assert.equal(futureOffset.iso, "2026-12-30T12:30:00Z");
    }
  });

  it("formats minScheduleDatetimeLocal as YYYY-MM-DDTHH:MM", () => {
    const minStr = minScheduleDatetimeLocal(fixedNow);
    assert.match(minStr, /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/);
  });
});
