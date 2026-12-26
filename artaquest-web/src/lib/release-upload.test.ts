import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  DEFAULT_RELEASE_GENRE,
  DEFAULT_RELEASE_LANGUAGE,
  buildImportKernelPayload,
  buildReleaseFormData,
  buildSaveNotebookPayload,
  canDistributeTrack,
  distributeEndpointPath,
  executeDistributeRequest,
  formatDistributeSummary,
  isListenReactRoute,
  safeListenPath,
  validateReleaseInput,
} from "./release-upload.ts";

describe("restore /listen/:id routing (#417)", () => {
  it("recognizes /listen/:id and /listen/:id/ as React routes and rejects invalid paths", () => {
    assert.equal(isListenReactRoute("/listen/42"), true);
    assert.equal(isListenReactRoute("/listen/42/"), true);
    assert.equal(isListenReactRoute("/listen/1009"), true);
    assert.equal(isListenReactRoute("/listen"), false);
    assert.equal(isListenReactRoute("/listen/"), false);
    assert.equal(isListenReactRoute("/listen/0"), false);
    assert.equal(isListenReactRoute("/listen/abc"), false);
    assert.equal(isListenReactRoute("/listen/42/extra"), false);
    assert.equal(isListenReactRoute("/music/42"), false);
  });

  it("derives a safe /listen/{id}/ path from public_url or track_id", () => {
    assert.equal(safeListenPath("/listen/77/", 77), "/listen/77/");
    assert.equal(safeListenPath("/listen/77", 77), "/listen/77/");
    assert.equal(safeListenPath("javascript:alert(1)", 77), "/listen/77/");
    assert.equal(safeListenPath("", 77), "/listen/77/");
  });
});

describe("AI-generated notebook payloads (#417)", () => {
  it("defaults ai_generated ON (1) in importKernel payload and respects explicit false (0)", () => {
    assert.deepEqual(buildImportKernelPayload("  https://www.kaggle.com/code/u/k  "), {
      url: "https://www.kaggle.com/code/u/k",
      ai_generated: 1,
    });
    assert.deepEqual(buildImportKernelPayload("https://www.kaggle.com/code/u/k", true), {
      url: "https://www.kaggle.com/code/u/k",
      ai_generated: 1,
    });
    assert.deepEqual(buildImportKernelPayload("https://www.kaggle.com/code/u/k", false), {
      url: "https://www.kaggle.com/code/u/k",
      ai_generated: 0,
    });
  });

  it("includes ai_generated in notebook save payloads", () => {
    assert.deepEqual(buildSaveNotebookPayload({ ai_generated: true }), { ai_generated: 1 });
    assert.deepEqual(buildSaveNotebookPayload({ title: "Track 03", ai_generated: false }), {
      title: "Track 03",
      ai_generated: 0,
    });
  });
});

describe("ReleaseUpload FormData & validation (#417)", () => {
  it("validates required title, audio file, and optional notebook URL scheme", () => {
    const audio = new Blob(["wav-bytes"], { type: "audio/wav" });
    assert.ok(validateReleaseInput({ title: "   ", audio }) !== null);
    assert.ok(validateReleaseInput({ title: "Track 03", audio: null }) !== null);
    assert.ok(
      validateReleaseInput({ title: "Track 03", audio, notebook_url: "javascript:alert(1)" }) !== null,
    );
    assert.equal(
      validateReleaseInput({
        title: "Track 03",
        audio,
        notebook_url: "https://www.kaggle.com/code/artaceo/track-03",
      }),
      null,
    );
  });

  it("builds multipart FormData matching POST /wp-json/aq/v1/releases/ingest contract", () => {
    const audio = new Blob(["audio-bytes"], { type: "audio/wav" });
    const video = new Blob(["video-bytes"], { type: "video/mp4" });
    const cover = new Blob(["cover-bytes"], { type: "image/png" });
    const nb = new Blob(["{}"], { type: "application/json" });

    const fd = buildReleaseFormData({
      title: "Track 03 — Tokyo Dawn",
      artist_name: "ArtaQuest",
      language: "Japanese",
      genre: "Electronic",
      caption: "Japanese Track 03 release",
      ai_generated: true,
      notebook_url: "https://www.kaggle.com/code/artaceo/track-03",
      publish_now: true,
      audio,
      audio_filename: "track03.wav",
      video,
      video_filename: "track03.mp4",
      cover,
      cover_filename: "cover.png",
      notebook_file: nb,
      notebook_filename: "track03.ipynb",
    });

    assert.equal(fd.get("title"), "Track 03 — Tokyo Dawn");
    assert.equal(fd.get("artist_name"), "ArtaQuest");
    assert.equal(fd.get("language"), "Japanese");
    assert.equal(fd.get("genre"), "Electronic");
    assert.equal(fd.get("caption"), "Japanese Track 03 release");
    assert.equal(fd.get("ai_generated"), "1");
    assert.equal(fd.get("notebook_url"), "https://www.kaggle.com/code/artaceo/track-03");
    assert.equal(fd.get("publish_now"), "1");
    assert.ok(fd.get("audio") instanceof Blob);
    assert.ok(fd.get("video") instanceof Blob);
    assert.ok(fd.get("cover") instanceof Blob);
    assert.ok(fd.get("notebook_file") instanceof Blob);

    const defaultsFd = buildReleaseFormData({
      title: "Minimal",
      ai_generated: false,
      audio,
    });
    assert.equal(defaultsFd.get("language"), DEFAULT_RELEASE_LANGUAGE);
    assert.equal(defaultsFd.get("genre"), DEFAULT_RELEASE_GENRE);
    assert.equal(defaultsFd.get("ai_generated"), "0");
    assert.equal(defaultsFd.get("video"), null);
  });
});

describe("Distribute button POST & permissions (#417)", () => {
  it("allows track owner or admin and rejects non-owner non-admin", () => {
    assert.equal(canDistributeTrack(true, false), true);
    assert.equal(canDistributeTrack(false, true), true);
    assert.equal(canDistributeTrack(false, false), false);
  });

  it("POSTs to /wp-json/aq/v1/releases/{id}/distribute with nonce and parses queued response", async () => {
    assert.equal(distributeEndpointPath(88), "/releases/88/distribute");
    assert.throws(() => distributeEndpointPath(0));

    let seenUrl = "";
    let seenMethod = "";
    let seenNonce = "";
    const mockFetch = (async (input: string | URL | Request, init?: RequestInit) => {
      seenUrl = String(input);
      seenMethod = init?.method || "";
      const hdrs = (init?.headers || {}) as Record<string, string>;
      seenNonce = hdrs["X-WP-Nonce"] || "";
      return new Response(
        JSON.stringify({
          ok: true,
          outbox_id: 19,
          queued_platforms: ["youtube", "instagram", "tiktok"],
          distrokid_job_id: 7,
          queue_enabled: true,
        }),
        { status: 200, headers: { "Content-Type": "application/json" } },
      );
    }) as typeof fetch;

    const res = await executeDistributeRequest(88, mockFetch, { nonce: "abc1234567" });
    assert.equal(seenUrl, "/wp-json/aq/v1/releases/88/distribute");
    assert.equal(seenMethod, "POST");
    assert.equal(seenNonce, "abc1234567");
    assert.equal(res.ok, true);
    assert.equal(res.body.outbox_id, 19);
    assert.equal(res.body.distrokid_job_id, 7);
    assert.deepEqual(res.body.queued_platforms, ["youtube", "instagram", "tiktok"]);

    const summary = formatDistributeSummary(res.body);
    assert.match(summary, /3 platforms/);
    assert.match(summary, /DistroKid job #7/);

    const pausedSummary = formatDistributeSummary({
      ok: true,
      queued_platforms: ["youtube"],
      queue_enabled: false,
    });
    assert.match(pausedSummary, /paused by admin/);
  });
});
