import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { setStudioAudio, type AudioTrackLike } from "./webrtc-audio.ts";

describe("setStudioAudio", () => {
  it("toggles autoGainControl false on studio=true and restores true on studio=false", async () => {
    const calls: MediaTrackConstraints[] = [];
    const track: AudioTrackLike = {
      readyState: "live",
      async applyConstraints(c) {
        calls.push(c);
      },
    };

    assert.equal(await setStudioAudio(track, true), true);
    assert.equal(await setStudioAudio(track, false), true);
    assert.equal(await setStudioAudio(track, true), true);

    assert.deepEqual(calls, [
      { autoGainControl: false },
      { autoGainControl: true },
      { autoGainControl: false },
    ]);
  });

  it("returns false without calling applyConstraints on ended or nullish tracks", async () => {
    let called = false;
    const ended: AudioTrackLike = {
      readyState: "ended",
      async applyConstraints() {
        called = true;
      },
    };

    assert.equal(await setStudioAudio(null, true), false);
    assert.equal(await setStudioAudio(undefined, false), false);
    assert.equal(await setStudioAudio(ended, true), false);
    assert.equal(called, false);
  });

  it("returns false and never rejects when applyConstraints throws", async () => {
    const failing: AudioTrackLike = {
      readyState: "live",
      async applyConstraints() {
        throw new Error("OverconstrainedError");
      },
    };

    assert.equal(await setStudioAudio(failing, true), false);
    assert.equal(await setStudioAudio(failing, false), false);
  });
});
