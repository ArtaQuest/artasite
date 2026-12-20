import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  ABR_AUDIO_RESERVE_ORDINARY_KBPS,
  ABR_AUDIO_RESERVE_STUDIO_KBPS,
  ABR_CAP_FACTOR,
  ABR_DOWN_SAMPLES,
  ABR_DOWNLINK_HEADROOM,
  ABR_H_FACTOR,
  ABR_HYSTERESIS_RATIO,
  ABR_PEER_STALE_MS,
  ABR_UP_SAMPLES,
  ABR_VIDEO_FLOOR_KBPS,
  BACKGROUND_TILE_CAP_KBPS,
  BACKGROUND_TILE_FPS,
  CELLULAR_START_VIDEO_KBPS,
  CELLULAR_UPLINK_CAP_KBPS,
  MOBILE_START_VIDEO_KBPS,
  MOBILE_UPLINK_CAP_KBPS,
  computeHarmonicAbr,
  createAbrState,
  decodeBwPacket,
  decodeTileRolePacket,
  decodeVideoPausePacket,
  effectiveVideoBudgetKbps,
  encodeBwPacket,
  encodeTileRolePacket,
  encodeVideoPausePacket,
  initialAbrVideoKbps,
  isCellularConnection,
  isMobileOrCellular,
  isPeerBwFresh,
  isRttStable,
  measureDownKbps,
  mobileCaptureConstraints,
  perPeerMaxVideoKbps,
  stepAbrState,
  tileVideoCap,
} from "./webrtc-abr.ts";

describe("ART-V2 exported constants", () => {
  it("exposes the plan §3D named constants", () => {
    assert.equal(ABR_H_FACTOR, 0.7);
    assert.equal(ABR_CAP_FACTOR, 0.95);
    assert.equal(ABR_DOWNLINK_HEADROOM, 1.15);
    assert.equal(ABR_HYSTERESIS_RATIO, 0.2);
    assert.equal(ABR_DOWN_SAMPLES, 2);
    assert.equal(ABR_UP_SAMPLES, 4);
    assert.equal(ABR_VIDEO_FLOOR_KBPS, 60);
    assert.equal(ABR_AUDIO_RESERVE_STUDIO_KBPS, 128);
    assert.equal(ABR_AUDIO_RESERVE_ORDINARY_KBPS, 32);
    assert.equal(ABR_PEER_STALE_MS, 10_000);
  });
});

describe("ART-V2 plan acceptance vectors (studio reserve = 128 kbps)", () => {
  const MAX_V = 6000;

  it("A=4000, B=4000 (r=1): H=4000, C_eff=2800 -> video 2672 kbps", () => {
    const res = computeHarmonicAbr({
      localUpKbps: 4000,
      peerDownKbps: 4000,
      peerCarryingVideo: true,
      audioReserveKbps: ABR_AUDIO_RESERVE_STUDIO_KBPS,
      maxVideoKbps: MAX_V,
    });
    assert.equal(res.governedBy, "harmonic");
    assert.equal(res.cEffKbps, 2800);
    assert.equal(res.videoTargetKbps, 2672);
    assert.equal(res.shedVideo, false);
  });

  it("A=2000, B=1000 (r=2 <= 2.11): harmonic mean governs, C_eff=933 -> video 805 kbps", () => {
    const res = computeHarmonicAbr({
      localUpKbps: 2000,
      peerDownKbps: 1000,
      peerCarryingVideo: true,
      audioReserveKbps: ABR_AUDIO_RESERVE_STUDIO_KBPS,
      maxVideoKbps: MAX_V,
    });
    assert.equal(res.governedBy, "harmonic");
    assert.equal(res.cEffKbps, 933);
    assert.equal(res.videoTargetKbps, 805);
    assert.equal(res.shedVideo, false);
  });

  it("A=4000, B=1000 (r=4 > 2.11): weaker-link cap engages, C_eff=950 -> video 822 kbps", () => {
    const res = computeHarmonicAbr({
      localUpKbps: 4000,
      peerDownKbps: 1000,
      peerCarryingVideo: true,
      audioReserveKbps: ABR_AUDIO_RESERVE_STUDIO_KBPS,
      maxVideoKbps: MAX_V,
    });
    assert.equal(res.governedBy, "cap");
    assert.equal(res.cEffKbps, 950);
    assert.equal(res.videoTargetKbps, 822);
    assert.equal(res.shedVideo, false);
  });

  it("A=4000 (video), B=40 (carryingVideo: false): B exempted, A keeps full video budget", () => {
    const res = computeHarmonicAbr({
      localUpKbps: 4000,
      peerDownKbps: 40,
      peerCarryingVideo: false,
      audioReserveKbps: ABR_AUDIO_RESERVE_STUDIO_KBPS,
      maxVideoKbps: MAX_V,
    });
    assert.equal(res.exempted, true);
    assert.equal(res.governedBy, "exempt");
    assert.equal(res.cEffKbps, 2800);
    assert.equal(res.videoTargetKbps, 2672);
    assert.equal(res.shedVideo, false);
  });

  it("A=200, B=200 (audio 128): 140 - 128 = 12 < 60 -> sheds to audio", () => {
    const res = computeHarmonicAbr({
      localUpKbps: 200,
      peerDownKbps: 200,
      peerCarryingVideo: true,
      audioReserveKbps: ABR_AUDIO_RESERVE_STUDIO_KBPS,
      maxVideoKbps: MAX_V,
    });
    assert.equal(res.cEffKbps, 140);
    assert.equal(res.shedVideo, true);
    assert.equal(res.videoTargetKbps, 0);
  });

  it("A=200, B=200 with ordinary reserve (32 kbps): 140 - 32 = 108 >= 60 -> does not shed", () => {
    const res = computeHarmonicAbr({
      localUpKbps: 200,
      peerDownKbps: 200,
      peerCarryingVideo: true,
      audioReserveKbps: ABR_AUDIO_RESERVE_ORDINARY_KBPS,
      maxVideoKbps: 900,
    });
    assert.equal(res.cEffKbps, 140);
    assert.equal(res.shedVideo, false);
    assert.equal(res.videoTargetKbps, 108);
  });
});

describe("ART-V2 crossover boundary r = 19/9", () => {
  it("harmonic governs just below 19/9 and cap governs just above 19/9", () => {
    const below = computeHarmonicAbr({
      localUpKbps: 2110,
      peerDownKbps: 1000,
      peerCarryingVideo: true,
      audioReserveKbps: 128,
      maxVideoKbps: 6000,
    });
    const above = computeHarmonicAbr({
      localUpKbps: 2112,
      peerDownKbps: 1000,
      peerCarryingVideo: true,
      audioReserveKbps: 128,
      maxVideoKbps: 6000,
    });
    assert.equal(below.governedBy, "harmonic");
    assert.equal(above.governedBy, "cap");
  });

  it("falls back cleanly without NaN/Infinity on zero or missing peer input", () => {
    const res = computeHarmonicAbr({
      localUpKbps: 2000,
      peerDownKbps: null,
      peerCarryingVideo: true,
      audioReserveKbps: 32,
      maxVideoKbps: 900,
    });
    assert.equal(res.governedBy, "fallback");
    assert.equal(res.videoTargetKbps, 900);
    assert.equal(res.shedVideo, false);
  });
});

describe("ART-V2 bw packet encode/decode", () => {
  it("round-trips valid packets and rejects malformed or foreign packets", () => {
    const raw = encodeBwPacket({
      upKbps: 1999.6,
      downKbps: 1000.2,
      carryingVideo: true,
      lossPct: 1.24,
      rttMs: 42.7,
    });
    const decoded = decodeBwPacket(raw);
    assert.deepEqual(decoded, {
      t: "bw",
      upKbps: 2000,
      downKbps: 1000,
      carryingVideo: true,
      lossPct: 1.2,
      rttMs: 43,
    });
    assert.equal(decodeBwPacket('{"t":"caption","text":"hi"}'), null);
    assert.equal(decodeBwPacket("{not-json"), null);
    assert.equal(decodeBwPacket('{"t":"bw","upKbps":-5,"downKbps":100,"carryingVideo":true,"lossPct":0,"rttMs":20}'), null);
    assert.equal(decodeBwPacket('{"t":"bw","upKbps":100,"downKbps":100,"carryingVideo":"yes","lossPct":0,"rttMs":20}'), null);
  });
});

describe("ART-V2 downlink measurement", () => {
  it("computes delta kbps with 1.15x headroom when loss < 2% and RTT stable, and guards resets", () => {
    assert.equal(isRttStable(45, 40), true);
    assert.equal(isRttStable(120, 40), false);

    const boosted = measureDownKbps({
      bytesReceived: 350_000,
      prevBytesReceived: 100_000,
      elapsedSec: 2,
      lossPct: 0.5,
      rttMs: 45,
      prevRttMs: 40,
    });
    assert.equal(Math.round(boosted), 1150);

    const unboosted = measureDownKbps({
      bytesReceived: 350_000,
      prevBytesReceived: 100_000,
      elapsedSec: 2,
      lossPct: 3.0,
      rttMs: 45,
      prevRttMs: 40,
    });
    assert.equal(Math.round(unboosted), 1000);

    const fromAvail = measureDownKbps({
      bytesReceived: 100,
      prevBytesReceived: 50,
      elapsedSec: 2,
      availInKbps: 2400,
      lossPct: 0,
      rttMs: 30,
      prevRttMs: 30,
    });
    assert.equal(fromAvail, 2400);

    assert.equal(measureDownKbps({ bytesReceived: 500, prevBytesReceived: 1000, elapsedSec: 2, lossPct: 0, rttMs: 30, prevRttMs: 30 }), 0);
    assert.equal(measureDownKbps({ bytesReceived: 1000, prevBytesReceived: null, elapsedSec: 2, lossPct: 0, rttMs: 30, prevRttMs: 30 }), 0);
  });
});

describe("ART-V2 hysteresis deadband, asymmetric ramp, and mesh share", () => {
  const mk = (videoTargetKbps: number, shedVideo = false) => ({
    cEffKbps: videoTargetKbps + 128,
    videoTargetKbps,
    shedVideo,
    exempted: false,
    governedBy: "harmonic" as const,
  });

  it("ignores changes within 20% deadband and ramps down in 2 samples, up in 4 samples", () => {
    let s = createAbrState();
    let out = stepAbrState(s, mk(1000));
    s = out.state;
    assert.equal(out.changed, true);
    assert.equal(s.appliedVideoKbps, 1000);

    // Within 20% deadband (1180 is +18%, 820 is -18%): no change
    out = stepAbrState(s, mk(1180));
    s = out.state;
    assert.equal(out.changed, false);
    out = stepAbrState(s, mk(820));
    s = out.state;
    assert.equal(out.changed, false);

    // Fast down: 2 consecutive samples below -20%
    out = stepAbrState(s, mk(600));
    s = out.state;
    assert.equal(out.changed, false);
    out = stepAbrState(s, mk(600));
    s = out.state;
    assert.equal(out.changed, true);
    assert.equal(s.appliedVideoKbps, 600);

    // Slow up: 4 consecutive samples above +20%
    for (let i = 0; i < 3; i++) {
      out = stepAbrState(s, mk(1200));
      s = out.state;
      assert.equal(out.changed, false);
    }
    out = stepAbrState(s, mk(1200));
    s = out.state;
    assert.equal(out.changed, true);
    assert.equal(s.appliedVideoKbps, 1200);
  });

  it("shares device video budget across mesh peers with a 60 kbps floor", () => {
    assert.equal(perPeerMaxVideoKbps(900, 1), 900);
    assert.equal(perPeerMaxVideoKbps(900, 3), 300);
    assert.equal(perPeerMaxVideoKbps(240, 6), 60);
  });

  it("sheds video after 2 bad samples (<60 kbps) and recovers after 4 good samples without oscillating", () => {
    let s = createAbrState();
    s = stepAbrState(s, mk(800)).state;
    assert.equal(s.shedActive, false);
    assert.equal(s.appliedVideoKbps, 800);

    const low = computeHarmonicAbr({
      localUpKbps: 200,
      peerDownKbps: 200,
      peerCarryingVideo: true,
      audioReserveKbps: ABR_AUDIO_RESERVE_STUDIO_KBPS,
      maxVideoKbps: 6000,
    });
    assert.equal(low.shedVideo, true);

    // 1st bad sample: does not shed yet
    let out = stepAbrState(s, low);
    s = out.state;
    assert.equal(out.changed, false);
    assert.equal(s.shedActive, false);

    // 2nd bad sample: sheds to audio
    out = stepAbrState(s, low);
    s = out.state;
    assert.equal(out.changed, true);
    assert.equal(s.shedActive, true);
    assert.equal(s.appliedVideoKbps, 0);

    // 3 good samples: still shed (asymmetric ramp requires 4)
    for (let i = 0; i < 3; i++) {
      out = stepAbrState(s, mk(800));
      s = out.state;
      assert.equal(out.changed, false);
      assert.equal(s.shedActive, true);
    }

    // 4th good sample: recovers cleanly
    out = stepAbrState(s, mk(800));
    s = out.state;
    assert.equal(out.changed, true);
    assert.equal(s.shedActive, false);
    assert.equal(s.appliedVideoKbps, 800);

    // Alternating +/-15% around 800 stays inside the 20% deadband without flapping
    for (const v of [920, 680, 920, 680]) {
      out = stepAbrState(s, mk(v));
      s = out.state;
      assert.equal(out.changed, false);
      assert.equal(s.appliedVideoKbps, 800);
    }
  });

  it("treats peer reports older than ABR_PEER_STALE_MS as stale and falls back cleanly", () => {
    assert.equal(isPeerBwFresh(10_000, 10_000 + ABR_PEER_STALE_MS), true);
    assert.equal(isPeerBwFresh(10_000, 10_000 + ABR_PEER_STALE_MS + 1), false);
    assert.equal(isPeerBwFresh(null, 20_000), false);
    const active = stepAbrState(createAbrState(), mk(900)).state;
    const fallback = computeHarmonicAbr({ localUpKbps: 2000, peerDownKbps: null, peerCarryingVideo: true, audioReserveKbps: 32, maxVideoKbps: 900 });
    const reset = stepAbrState(active, fallback);
    assert.equal(reset.changed, true);
    assert.equal(reset.state.appliedVideoKbps, null);
    assert.equal(reset.state.shedActive, false);
  });
});

describe("mobile capture constraints, ABR caps, tile layers, and control packets (#282)", () => {
  it("detects cellular and mobile environments via connection API, pointer:coarse, iPadOS, and UA hints without catching desktop touchscreens", () => {
    assert.equal(isCellularConnection({ connectionType: "cellular" }), true);
    assert.equal(isCellularConnection({ effectiveType: "3g" }), true);
    assert.equal(isCellularConnection({ saveData: true }), true);
    assert.equal(isCellularConnection({ downlinkMbps: 1.0 }), true);
    assert.equal(isCellularConnection({ connectionType: "wifi", effectiveType: "4g", downlinkMbps: 10 }), false);

    assert.equal(isMobileOrCellular({ coarsePointer: true }), true);
    assert.equal(isMobileOrCellular({ coarsePointer: true, screenShortSidePx: 390 }), true);
    assert.equal(isMobileOrCellular({ userAgent: "Mozilla/5.0 (iPhone; CPU iPhone OS 18_0)" }), true);
    assert.equal(isMobileOrCellular({ coarsePointer: true, screenShortSidePx: 768, userAgent: "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)" }), true);
    assert.equal(isMobileOrCellular({ coarsePointer: false, screenShortSidePx: 1080, maxTouchPoints: 10, userAgent: "Mozilla/5.0 (Windows NT 10.0; Win64; x64)" }), false);
    assert.equal(isMobileOrCellular({ coarsePointer: false, screenShortSidePx: 1080, maxTouchPoints: 0, userAgent: "Mozilla/5.0 (Macintosh; Intel Mac OS X)" }), false);
  });

  it("builds ideal-only capture constraints at 640x360@24 on mobile (no hard max frameRate) with user/environment facingMode", () => {
    const mobileFront = mobileCaptureConstraints("full", { mobile: true });
    assert.deepEqual(mobileFront, {
      width: { ideal: 640 },
      height: { ideal: 360 },
      frameRate: { ideal: 24 },
      facingMode: { ideal: "user" },
    });

    const mobileRear = mobileCaptureConstraints("full", { mobile: true, facingMode: "environment" });
    assert.deepEqual(mobileRear.facingMode, { ideal: "environment" });
    assert.equal("exact" in (mobileRear.facingMode as Record<string, unknown>), false);
    assert.equal("max" in (mobileRear.frameRate as Record<string, unknown>), false);

    const desktopFull = mobileCaptureConstraints("full", { mobile: false, deviceId: "cam-1" });
    assert.deepEqual(desktopFull, {
      width: { ideal: 640 },
      height: { ideal: 360 },
      frameRate: { ideal: 24, max: 30 },
      facingMode: { ideal: "user" },
      deviceId: { ideal: "cam-1" },
    });

    const mobileLow = mobileCaptureConstraints("low", { mobile: true, facingMode: "environment" });
    assert.deepEqual(mobileLow, {
      width: { ideal: 320 },
      height: { ideal: 180 },
      frameRate: { ideal: 12 },
      facingMode: { ideal: "environment" },
    });
  });

  it("caps uplink budget and starts ABR lower on mobile/cellular while preserving desktop and studio", () => {
    const desktopHint = { coarsePointer: false, screenShortSidePx: 1440, connectionType: "wifi", effectiveType: "4g", downlinkMbps: 25 };
    const mobileWifiHint = { coarsePointer: true, screenShortSidePx: 390, connectionType: "wifi", effectiveType: "4g", downlinkMbps: 20 };
    const cellularHint = { coarsePointer: true, screenShortSidePx: 390, connectionType: "cellular", effectiveType: "4g" };

    // Desktop & studio unchanged
    assert.equal(effectiveVideoBudgetKbps("full", 900, desktopHint), 900);
    assert.equal(effectiveVideoBudgetKbps("full", 6000, cellularHint, true), 6000);
    assert.equal(initialAbrVideoKbps(900, desktopHint), null);
    assert.equal(initialAbrVideoKbps(6000, cellularHint, true), null);

    // Mobile Wi-Fi: 50% uplink cap (450 vs 900), lower starting ABR (250 kbps)
    assert.equal(effectiveVideoBudgetKbps("full", 900, mobileWifiHint), MOBILE_UPLINK_CAP_KBPS);
    assert.equal(initialAbrVideoKbps(MOBILE_UPLINK_CAP_KBPS, mobileWifiHint), MOBILE_START_VIDEO_KBPS);

    // Cellular: 67% uplink cap (300 vs 900), lower starting ABR (180 kbps)
    assert.equal(effectiveVideoBudgetKbps("full", 900, cellularHint), CELLULAR_UPLINK_CAP_KBPS);
    assert.equal(initialAbrVideoKbps(CELLULAR_UPLINK_CAP_KBPS, cellularHint), CELLULAR_START_VIDEO_KBPS);
  });

  it("computes tile video caps for active, background (low layer), hidden (paused), and shed (0 kbps) tiles", () => {
    assert.deepEqual(tileVideoCap("active", 450, 24, "full"), { bps: 450_000, fps: 24, scale: 1, active: true });
    assert.deepEqual(tileVideoCap("background", 450, 24, "full"), {
      bps: BACKGROUND_TILE_CAP_KBPS * 1000,
      fps: BACKGROUND_TILE_FPS,
      scale: 2,
      active: true,
    });
    assert.deepEqual(tileVideoCap("background", 0, 24, "full"), { bps: 0, fps: 0, scale: 4, active: false });
    assert.deepEqual(tileVideoCap("active", 0, 24, "full"), { bps: 0, fps: 0, scale: 4, active: false });
    assert.deepEqual(tileVideoCap("hidden", 450, 24, "full"), { bps: 0, fps: 0, scale: 4, active: false });
  });

  it("encodes and decodes vp (remote video pause) and tile (layer role) data-channel packets", () => {
    assert.deepEqual(decodeVideoPausePacket(encodeVideoPausePacket(false)), { t: "vp", on: false });
    assert.deepEqual(decodeVideoPausePacket(encodeVideoPausePacket(true)), { t: "vp", on: true });
    assert.equal(decodeVideoPausePacket('{"t":"vp","on":"no"}'), null);
    assert.equal(decodeVideoPausePacket('{"t":"bw"}'), null);

    assert.deepEqual(decodeTileRolePacket(encodeTileRolePacket("active")), { t: "tile", role: "active" });
    assert.deepEqual(decodeTileRolePacket(encodeTileRolePacket("background")), { t: "tile", role: "background" });
    assert.deepEqual(decodeTileRolePacket(encodeTileRolePacket("hidden")), { t: "tile", role: "hidden" });
    assert.equal(decodeTileRolePacket('{"t":"tile","role":"bogus"}'), null);
  });
});
