import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  FACE_MATCH_THRESHOLD,
  LIVENESS_CENTER_MAX_YAW,
  LIVENESS_TURN_MIN_YAW,
  clampSimilarityPercent,
  computeEyeNoseYawRatio,
  cosineSimilarity,
  createLivenessState,
  evaluateIdFaceCheck,
  evaluateLivenessStep,
  isHappyRingScored,
  runEdgeIdPreCheck,
  sanitizeEdgeTelemetry,
  type FaceEmbedResult,
} from "./id-verify-edge.ts";

function unitVec(angleRad: number, dims = 128): Float32Array {
  const v = new Float32Array(dims);
  v[0] = Math.cos(angleRad);
  v[1] = Math.sin(angleRad);
  return v;
}

const TINY_JPEG_DATA_URL = "data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD/";

describe("cosineSimilarity", () => {
  it("computes exact cosine similarity for identical, orthogonal, and opposite vectors", () => {
    const a = unitVec(0);
    const b = unitVec(Math.PI / 2);
    const c = unitVec(Math.PI);
    assert.ok(Math.abs(cosineSimilarity(a, a) - 1) < 1e-6);
    assert.ok(Math.abs(cosineSimilarity(a, b)) < 1e-6);
    assert.ok(Math.abs(cosineSimilarity(a, c) + 1) < 1e-6);
  });

  it("handles empty, mismatched, zero, and non-finite vectors safely", () => {
    assert.equal(cosineSimilarity([], []), 0);
    assert.equal(cosineSimilarity([1, 0], [1, 0, 0]), 0);
    assert.equal(cosineSimilarity([0, 0, 0], [1, 0, 0]), 0);
    assert.equal(cosineSimilarity([Number.NaN, 1], [1, 0]), 0);
    assert.equal(cosineSimilarity([Number.POSITIVE_INFINITY, 1], [1, 0]), 0);
  });
});

describe("evaluateIdFaceCheck — thresholds, missing faces, and graceful fallback", () => {
  it("passes when id_vs_selfie and selfie_vs_profile both meet FACE_MATCH_THRESHOLD", () => {
    const vId = unitVec(0);
    const vSelfie = unitVec(0.3); // cos(0.3) ≈ 0.9553 >= 0.363
    const vProfile = unitVec(0.5); // cos(0.2) ≈ 0.9801 >= 0.363
    const res = evaluateIdFaceCheck({
      idFront: { status: "ok", embedding: vId, faces: 1, model: "yunet-2023mar+sface-2021dec" },
      selfie: { status: "ok", embedding: vSelfie, faces: 1, model: "yunet-2023mar+sface-2021dec" },
      profilePic: { status: "ok", embedding: vProfile, faces: 1, model: "yunet-2023mar+sface-2021dec" },
      livenessPassed: true,
    });
    assert.equal(res.status, "pass");
    assert.deepEqual(res.issues, []);
    assert.ok(res.telemetry);
    assert.ok((res.telemetry.id_vs_selfie ?? 0) >= FACE_MATCH_THRESHOLD);
    assert.ok((res.telemetry.selfie_vs_profile ?? 0) >= FACE_MATCH_THRESHOLD);
    assert.equal(res.telemetry.liveness_passed, true);
    assert.equal(res.telemetry.model, "yunet-2023mar+sface-2021dec");
    assert.equal("embedding" in (res.telemetry as Record<string, unknown>), false);
  });

  it("requests retake when id_vs_selfie is below threshold", () => {
    const vId = unitVec(0);
    const vSelfie = unitVec(1.35); // cos(1.35) ≈ 0.219 < 0.363
    const vProfile = unitVec(1.4); // cos(0.05) ≈ 0.9987 >= 0.363
    const res = evaluateIdFaceCheck({
      idFront: { status: "ok", embedding: vId, faces: 1, model: "sface" },
      selfie: { status: "ok", embedding: vSelfie, faces: 1, model: "sface" },
      profilePic: { status: "ok", embedding: vProfile, faces: 1, model: "sface" },
    });
    assert.equal(res.status, "retake");
    assert.deepEqual(res.issues, ["low_id_vs_selfie"]);
    assert.ok(res.telemetry);
    assert.ok((res.telemetry.id_vs_selfie ?? 1) < FACE_MATCH_THRESHOLD);
  });

  it("requests retake when selfie_vs_profile is below threshold", () => {
    const vId = unitVec(0);
    const vSelfie = unitVec(0.1);
    const vProfile = unitVec(1.5); // cos(1.4) ≈ 0.17 < 0.363
    const res = evaluateIdFaceCheck({
      idFront: { status: "ok", embedding: vId, faces: 1, model: "sface" },
      selfie: { status: "ok", embedding: vSelfie, faces: 1, model: "sface" },
      profilePic: { status: "ok", embedding: vProfile, faces: 1, model: "sface" },
    });
    assert.equal(res.status, "retake");
    assert.deepEqual(res.issues, ["low_selfie_vs_profile"]);
  });

  it("rejects missing faces on id_front, selfie, or profile_pic before server call", () => {
    const okFace: FaceEmbedResult = { status: "ok", embedding: unitVec(0), faces: 1, model: "sface" };
    const noFace: FaceEmbedResult = { status: "no_face", embedding: null, faces: 0, model: "sface" };

    const r1 = evaluateIdFaceCheck({ idFront: noFace, selfie: okFace, profilePic: okFace });
    assert.equal(r1.status, "retake");
    assert.deepEqual(r1.issues, ["no_face_id_front"]);
    assert.equal(r1.telemetry, null);

    const r2 = evaluateIdFaceCheck({ idFront: okFace, selfie: noFace, profilePic: noFace });
    assert.equal(r2.status, "retake");
    assert.deepEqual(r2.issues, ["no_face_selfie", "no_face_profile"]);
    assert.equal(r2.telemetry, null);
  });

  it("falls back gracefully when the on-device model reports an error", () => {
    const okFace: FaceEmbedResult = { status: "ok", embedding: unitVec(0), faces: 1, model: "sface" };
    const errFace: FaceEmbedResult = { status: "error", embedding: null, faces: 0, model: "sface" };
    const res = evaluateIdFaceCheck({ idFront: okFace, selfie: errFace, profilePic: okFace });
    assert.equal(res.status, "fallback");
    assert.deepEqual(res.issues, []);
    assert.equal(res.telemetry, null);
  });
});

describe("runEdgeIdPreCheck", () => {
  it("runs injected embedder end-to-end and falls back cleanly on thrown errors", async () => {
    const passRes = await runEdgeIdPreCheck({
      idFront: TINY_JPEG_DATA_URL,
      selfie: TINY_JPEG_DATA_URL,
      profilePic: TINY_JPEG_DATA_URL,
      livenessPassed: true,
      embedder: async () => ({
        status: "ok",
        embedding: unitVec(0),
        faces: 1,
        model: "yunet-2023mar+sface-2021dec",
      }),
    });
    assert.equal(passRes.status, "pass");
    assert.equal(passRes.telemetry?.liveness_passed, true);
    assert.equal(passRes.telemetry?.id_vs_selfie, 1);

    const errRes = await runEdgeIdPreCheck({
      idFront: TINY_JPEG_DATA_URL,
      selfie: TINY_JPEG_DATA_URL,
      profilePic: TINY_JPEG_DATA_URL,
      embedder: async () => {
        throw new Error("WASM init failed");
      },
    });
    assert.equal(errRes.status, "fallback");
    assert.equal(errRes.telemetry, null);
  });

  it("falls back cleanly when no embedder module is loaded in Node", async () => {
    const res = await runEdgeIdPreCheck({
      idFront: TINY_JPEG_DATA_URL,
      selfie: TINY_JPEG_DATA_URL,
      profilePic: TINY_JPEG_DATA_URL,
    });
    assert.equal(res.status, "fallback");
    assert.equal(res.telemetry, null);
  });
});

describe("liveness yaw-ratio and 1-step pose check", () => {
  it("computes yaw ratio for flat 10-element and nested 5-point YuNet landmarks", () => {
    // Centered: right eye (100, 100), left eye (200, 100), nose (150, 140) -> yaw = 0
    const centeredFlat = [100, 100, 200, 100, 150, 140, 120, 180, 180, 180];
    assert.equal(computeEyeNoseYawRatio(centeredFlat), 0);

    // Turned right: nose shifted +25px along 100px IPD -> yaw = +0.25
    const turnedNested: [number, number][] = [
      [100, 100],
      [200, 100],
      [175, 140],
      [130, 180],
      [190, 180],
    ];
    assert.equal(computeEyeNoseYawRatio(turnedNested), 0.25);

    // Rotation invariance: 90-degree tilted head, centered nose along eye midpoint perpendicular -> yaw = 0
    const tiltedCentered = [100, 100, 100, 200, 140, 150, 180, 120, 180, 180];
    assert.equal(computeEyeNoseYawRatio(tiltedCentered), 0);

    // Malformed / zero IPD -> null
    assert.equal(computeEyeNoseYawRatio([]), null);
    assert.equal(computeEyeNoseYawRatio([100, 100, 100, 100, 100, 140]), null);
  });

  it("advances center -> turn -> passed and handles lost face cleanly", () => {
    let st = createLivenessState();
    assert.equal(st.phase, "center");

    // Too turned while waiting for center
    st = evaluateLivenessStep(st, LIVENESS_TURN_MIN_YAW + 0.05, true);
    assert.equal(st.phase, "center");

    // Centered -> moves to turn
    st = evaluateLivenessStep(st, LIVENESS_CENTER_MAX_YAW * 0.5, true);
    assert.equal(st.phase, "turn");

    // Lost face holds in turn
    st = evaluateLivenessStep(st, null, false);
    assert.equal(st.phase, "turn");
    assert.equal(st.facePresent, false);

    // Slight turn -> passed
    st = evaluateLivenessStep(st, -LIVENESS_TURN_MIN_YAW - 0.04, true);
    assert.equal(st.phase, "passed");

    // Stays passed
    st = evaluateLivenessStep(st, 0, true);
    assert.equal(st.phase, "passed");
  });
});

describe("telemetry sanitization and similar-profile helpers", () => {
  it("strips any accidental embeddings or forged keys from telemetry", () => {
    const clean = sanitizeEdgeTelemetry({
      id_vs_selfie: 0.72,
      selfie_vs_profile: 0.65,
      model: "yunet-2023mar+sface-2021dec",
      liveness_passed: true,
      embedding: [0.1, 0.2, 0.3],
      verified: true,
    });
    assert.deepEqual(clean, {
      id_vs_selfie: 0.72,
      selfie_vs_profile: 0.65,
      model: "yunet-2023mar+sface-2021dec",
      liveness_passed: true,
    });
    assert.equal(sanitizeEdgeTelemetry(null), null);
  });

  it("formats similarity percentages and happy-ring guards cleanly", () => {
    assert.equal(clampSimilarityPercent(0.846), 85);
    assert.equal(clampSimilarityPercent(-0.2), 0);
    assert.equal(clampSimilarityPercent(1.5), 100);
    assert.equal(clampSimilarityPercent(Number.NaN), 0);

    assert.equal(isHappyRingScored(82, "scored"), true);
    assert.equal(isHappyRingScored(0, "scored"), true);
    assert.equal(isHappyRingScored(null, "unscored"), false);
    assert.equal(isHappyRingScored(80, "opted_out"), false);
    assert.equal(isHappyRingScored(80, "no_face"), false);
  });

  it("verifies Profile.tsx, Account.tsx, component, and verify.ts wiring", () => {
    const profileSrc = readFileSync(new URL("../pages/Profile.tsx", import.meta.url), "utf8");
    const verifySrc = readFileSync(new URL("./verify.ts", import.meta.url), "utf8");
    const accountSrc = readFileSync(new URL("../pages/Account.tsx", import.meta.url), "utf8");
    const toggleSrc = readFileSync(new URL("../components/FacePrintToggle.tsx", import.meta.url), "utf8");
    const similarSrc = readFileSync(new URL("../components/SimilarProfiles.tsx", import.meta.url), "utf8");
    const liveSrc = readFileSync(new URL("../components/LiveSelfieCapture.tsx", import.meta.url), "utf8");
    assert.match(profileSrc, /SimilarProfiles/);
    assert.match(verifySrc, /\/profile\/similar/);
    assert.match(verifySrc, /\/profile\/face-print/);
    assert.match(verifySrc, /edge_face_check/);
    assert.match(accountSrc, /Submit anyway for server review/);
    assert.match(accountSrc, /initialOptOut=\{d\.user\.face_print_opt_out\}/);
    assert.match(toggleSrc, /initialOptOut\?: boolean/);
    assert.match(similarSrc, /<Link\b/);
    assert.match(liveSrc, /if \(!active \|\| capturedRef\.current\) return;/);
  });
});
