import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { describe, it } from "node:test";
import { fileURLToPath } from "node:url";
import { findActiveLyric, parseLyricsInput } from "./lyrics.ts";
import {
  MAX_SYNTHETIC_FRAME_DELTA_SEC,
  clampFrameDeltaSec,
  clampTimelineTime,
  getStartTimeForPlay,
  resolvePlaybackTime,
  stepSyntheticPlayback,
} from "./playback.ts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const studioTsx = fs.readFileSync(path.resolve(__dirname, "../../pages/LyricVideoStudio.tsx"), "utf8");
const studioCode = studioTsx.replace(/\/\*[\s\S]*?\*\//g, "");

describe("Lyric Video Studio — no-audio playback and scrubbing (#626)", () => {
  it("uses fallback timeline time when no audio file is loaded even if <audio>.currentTime is 0", () => {
    assert.equal(
      resolvePlaybackTime({ hasAudio: false, audioCurrentTime: 0, fallbackTime: 15.0 }),
      15.0,
    );
    assert.equal(
      resolvePlaybackTime({ hasAudio: false, audioCurrentTime: 4.2, fallbackTime: 18.5 }),
      18.5,
    );
  });

  it("reads <audio>.currentTime when an audio file is loaded", () => {
    assert.equal(
      resolvePlaybackTime({ hasAudio: true, audioCurrentTime: 12.4, fallbackTime: 0 }),
      12.4,
    );
    assert.equal(
      resolvePlaybackTime({ hasAudio: true, audioCurrentTime: Number.NaN, fallbackTime: 7.5 }),
      7.5,
    );
  });

  it("advances synthetic playback from 0s to duration and stops cleanly at the end", () => {
    const cues = parseLyricsInput("Line one\nLine two\nLine three\nLine four", 36);
    assert.equal(cues.length, 4);

    let t = 0;
    let ended = false;
    const seen = new Set<string>();
    for (let i = 0; i < 400 && !ended; i++) {
      const active = findActiveLyric(cues, resolvePlaybackTime({
        hasAudio: false,
        audioCurrentTime: 0,
        fallbackTime: t,
      }));
      if (active) seen.add(active.cue.text);
      const step = stepSyntheticPlayback({
        currentTime: t,
        duration: 36,
        deltaSec: clampFrameDeltaSec(100),
      });
      t = step.nextTime;
      ended = step.ended;
    }

    assert.equal(ended, true);
    assert.equal(t, 36);
    assert.deepEqual([...seen], ["Line one", "Line two", "Line three", "Line four"]);
  });

  it("clamps oversized RAF frame deltas and restarts from 0s when playing from the end", () => {
    assert.equal(clampFrameDeltaSec(5000), MAX_SYNTHETIC_FRAME_DELTA_SEC);
    assert.equal(clampFrameDeltaSec(-20), 0);
    assert.equal(clampTimelineTime(42, 36), 36);
    assert.equal(clampTimelineTime(-3, 36), 0);

    assert.equal(getStartTimeForPlay(15.0, 36), 15.0);
    assert.equal(getStartTimeForPlay(36.0, 36), 0);
    assert.equal(getStartTimeForPlay(35.98, 36), 0);
  });

  it("wires no-audio playback clock and guarded audio seek into LyricVideoStudio.tsx", () => {
    assert.doesNotMatch(
      studioCode,
      /const\s+t\s*=\s*audioRef\.current\s*\?\s*audioRef\.current\.currentTime\s*:\s*currentTime/,
    );
    assert.match(studioCode, /resolvePlaybackTime\s*\(/);
    assert.match(studioCode, /stepSyntheticPlayback\s*\(/);
    assert.match(studioCode, /getStartTimeForPlay\s*\(/);
    assert.match(studioCode, /if\s*\(\s*audioUrl\s*&&\s*audioRef\.current\s*\)\s*audioRef\.current\.currentTime\s*=/);
  });
});
