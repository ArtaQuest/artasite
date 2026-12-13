import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { AUDIO_BPS, micConstraints, opusParams, STUDIO_AUDIO_BPS } from "./webrtc-audio.ts";

describe("opusParams", () => {
  it("returns studio full-band 128 kbps profile with DTX off when studio=true and mode=full", () => {
    const p = opusParams("full", true);
    assert.deepEqual(p, {
      ptime: "10",
      minptime: "10",
      useinbandfec: "1",
      usedtx: "0",
      stereo: "0",
      "sprop-stereo": "0",
      maxplaybackrate: "48000",
      "sprop-maxcapturerate": "48000",
      maxaveragebitrate: String(STUDIO_AUDIO_BPS),
    });
  });

  it("returns ordinary 32 kbps profile with DTX on when studio=false and mode=full", () => {
    const p = opusParams("full", false);
    assert.deepEqual(p, {
      ptime: "10",
      minptime: "10",
      useinbandfec: "1",
      usedtx: "1",
      stereo: "0",
      "sprop-stereo": "0",
      maxaveragebitrate: String(AUDIO_BPS.full),
    });
    assert.equal(p.maxplaybackrate, undefined);
    assert.equal(p["sprop-maxcapturerate"], undefined);
  });

  it("returns ordinary 24 kbps / 24 kHz profile for low mode regardless of studio flag", () => {
    for (const studio of [false, true]) {
      const p = opusParams("low", studio);
      assert.equal(p.ptime, "10");
      assert.equal(p.minptime, "10");
      assert.equal(p.useinbandfec, "1");
      assert.equal(p.usedtx, "1");
      assert.equal(p.stereo, "0");
      assert.equal(p["sprop-stereo"], "0");
      assert.equal(p.maxaveragebitrate, "24000");
      assert.equal(p.maxplaybackrate, "24000");
      assert.equal(p["sprop-maxcapturerate"], undefined);
    }
  });

  it("returns ordinary 32 kbps / 24 kHz profile for audio mode regardless of studio flag", () => {
    for (const studio of [false, true]) {
      const p = opusParams("audio", studio);
      assert.equal(p.usedtx, "1");
      assert.equal(p.maxaveragebitrate, "32000");
      assert.equal(p.maxplaybackrate, "24000");
    }
  });

  it("sets micConstraints autoGainControl to false when studio is true and true otherwise", () => {
    assert.equal(micConstraints(false).autoGainControl, true);
    assert.equal(micConstraints(true).autoGainControl, false);
  });
});
