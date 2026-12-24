import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  DEFAULT_LYRIC_Y,
  PLATFORMS,
  SONG_LIGHTNING_TRACES,
  SONG_SEQUENCE,
  TREE_CHARACTERS,
  canvasDimensions,
  getDefaultTrackTitle,
  getTrackNum,
  getTrackPalette,
} from "./config.ts";
import {
  buildChapters,
  buildLrc,
  buildReleaseKit,
  buildSrt,
  findActiveLyric,
  parseLyricsInput,
} from "./lyrics.ts";
import { buildOfficialPublishFormData } from "./publish.ts";

describe("Lyric Video Producer — track & axis config", () => {
  it("preserves 9-track album sequence and Axis Color System", () => {
    assert.deepEqual([...SONG_SEQUENCE], [7, 8, 9, 1, 2, 3, 4, 5, 6]);
    assert.equal(DEFAULT_LYRIC_Y, 88);
    // Left (Liberal · Purple #a642ff): #3, #5, #8
    assert.equal(TREE_CHARACTERS[3].color, "#a642ff");
    assert.equal(TREE_CHARACTERS[5].color, "#a642ff");
    assert.equal(TREE_CHARACTERS[8].color, "#a642ff");
    // Right (Conservative · Blue #42a6ff): #2, #4, #7
    assert.equal(TREE_CHARACTERS[2].color, "#42a6ff");
    assert.equal(TREE_CHARACTERS[4].color, "#42a6ff");
    assert.equal(TREE_CHARACTERS[7].color, "#42a6ff");
    // Center Axis: #9 (#d94e2a), #1 (#ffd842), #6 (#ffa642)
    assert.equal(TREE_CHARACTERS[9].color, "#d94e2a");
    assert.equal(TREE_CHARACTERS[1].color, "#ffd842");
    assert.equal(TREE_CHARACTERS[6].color, "#ffa642");
    assert.equal(getTrackNum(6), "09");
    assert.equal(getTrackPalette(6).centerColor, "#ffa642");
    assert.match(getDefaultTrackTitle(6), /War Breaker/);
  });

  it("includes 64-point lightning traces for all 1v1 tracks and solo bridge for #6", () => {
    for (const id of [1, 2, 3, 4, 5, 7, 8, 9]) {
      const tr = SONG_LIGHTNING_TRACES[id];
      assert.ok(tr, `missing lightning trace for track ${id}`);
      assert.equal(tr.purple.length, 64, `track ${id} purple trace must have 64 points`);
      assert.equal(tr.blue.length, 64, `track ${id} blue trace must have 64 points`);
    }
    assert.equal(SONG_LIGHTNING_TRACES[6].isSoloBridge, true);
  });

  it("computes 16:9, 9:16, and 1:1 canvas dimensions", () => {
    assert.deepEqual(canvasDimensions("16:9", 1080), [1920, 1080]);
    assert.deepEqual(canvasDimensions("9:16", 1080), [1080, 1920]);
    assert.deepEqual(canvasDimensions("1:1", 720), [720, 720]);
  });
});

describe("Lyric Video Producer — lyric parsing & release kit", () => {
  it("parses plain text, LRC, and JSON lyrics deterministically", () => {
    const plain = parseLyricsInput("Line one\nCHORUS LINE\nLeft | Right", 30);
    assert.equal(plain.length, 3);
    assert.equal(plain[1].chorus, true);
    assert.equal(plain[2].align, "split");

    const lrc = parseLyricsInput("[00:02.50] First\n[00:10.00] Second", 30);
    assert.equal(lrc.length, 2);
    assert.equal(lrc[0].time, 2.5);
    assert.equal(lrc[1].time, 10);

    const active = findActiveLyric(lrc, 5);
    assert.equal(active?.cue.text, "First");
  });

  it("builds valid SRT, LRC, chapters, and 8-platform release kit", () => {
    const cues = parseLyricsInput("[00:01.00] Opening line\n[00:05.00] HOOK LINE", 20);
    const srt = buildSrt(cues, 20);
    assert.match(srt, /00:00:01,000 --> 00:00:04,920/);
    const lrc = buildLrc(cues);
    assert.match(lrc, /\[00:01\.00\] Opening line/);
    const chapters = buildChapters(cues);
    assert.match(chapters, /0:00 Intro/);

    assert.equal(PLATFORMS.length, 8);
    const kit = buildReleaseKit(6, cues, "Test Finale", "ArtaQuest");
    assert.equal(Object.keys(kit).length, 8);
    assert.ok(kit.x.caption.length <= 280);
    assert.ok(kit.bsky.caption.length <= 300);
  });

  it("packs rendered video, thumbnail, and per-platform captions into FormData for official publish", () => {
    const videoBlob = new Blob([new Uint8Array([0, 0, 0, 24, 102, 116, 121, 112])], { type: "video/mp4" });
    const thumbBlob = new Blob([new Uint8Array(128)], { type: "image/png" });
    const form = buildOfficialPublishFormData({
      platforms: ["youtube", "instagram", "facebook", "x", "bsky"],
      title: "09 · War Breaker",
      caption: "Default caption",
      captions: { x: "Short X post", bsky: "Short Bluesky post" },
      privacy: "unlisted",
      video: videoBlob,
      videoFilename: "war-breaker.mp4",
      thumbnail: thumbBlob,
    });
    assert.deepEqual(JSON.parse(String(form.get("platforms"))), ["youtube", "instagram", "facebook", "x", "bsky"]);
    assert.equal(form.get("title"), "09 · War Breaker");
    assert.equal(form.get("privacy"), "unlisted");
    assert.deepEqual(JSON.parse(String(form.get("captions"))), { x: "Short X post", bsky: "Short Bluesky post" });
    const vf = form.get("video") as File;
    const tf = form.get("thumbnail") as File;
    assert.ok(vf && vf.size === 8 && vf.name === "war-breaker.mp4");
    assert.ok(tf && tf.size === 128 && tf.name === "thumbnail.png");
  });
});
