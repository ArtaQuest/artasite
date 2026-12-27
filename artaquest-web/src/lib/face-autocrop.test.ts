import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  DEFAULT_ANCHOR_EYE_MIDPOINT,
  DEFAULT_JPEG_QUALITY,
  DEFAULT_OUTPUT_SIZE,
  DEFAULT_TARGET_BOX_H_RATIO,
  DEFAULT_TARGET_EYE_MOUTH_RATIO,
  DEFAULT_TARGET_IPD_RATIO,
  MAX_ROLL_DEG,
  SMALL_FACE_REFINE_RATIO,
  applyPortraitTransform,
  autoCropPortrait,
  computeOutOfBoundsPadding,
  computePortraitTransform,
  extractEyePoints,
  invertPortraitTransform,
  isPlausibleFaceGeometry,
  needsTwoStageRefinement,
  selectPrimaryFace,
  shouldAutoCropPhotoKind,
  type DetectedFaceLike,
  type OutOfBoundsPadding,
  type PhotoUploadKind,
  type PortraitAffineTransform,
} from "./face-autocrop.ts";

function makeSyntheticFace(
  eyeMidX: number,
  eyeMidY: number,
  ipd: number,
  angleDeg: number,
  boxScale = 2.1,
  score = 0.95,
): DetectedFaceLike {
  const rad = (angleDeg * Math.PI) / 180;
  const cosR = Math.cos(rad);
  const sinR = Math.sin(rad);
  const halfX = (ipd / 2) * cosR;
  const halfY = (ipd / 2) * sinR;
  const rx = eyeMidX - halfX;
  const ry = eyeMidY - halfY;
  const lx = eyeMidX + halfX;
  const ly = eyeMidY + halfY;
  const w = ipd * boxScale;
  const h = ipd * boxScale * 1.2;
  // Rotate nose, mouth, and face-box center consistently with roll so a tilted frontal face
  // has d_em = 0.96 * ipd and zero horizontal offset along the eye axis.
  const rot = (dx: number, dy: number): [number, number] => [
    eyeMidX + dx * cosR - dy * sinR,
    eyeMidY + dx * sinR + dy * cosR,
  ];
  const [nx, ny] = rot(0, ipd * 0.5);
  const [rmx, rmy] = rot(-ipd * 0.4, ipd * 0.96);
  const [lmx, lmy] = rot(ipd * 0.4, ipd * 0.96);
  const [boxCx, boxCy] = rot(0, h * 0.15);
  return {
    x: boxCx - w / 2,
    y: boxCy - h / 2,
    w,
    h,
    score,
    landmarks: [
      rx, ry, // 0: right eye (viewer's left)
      lx, ly, // 1: left eye (viewer's right)
      nx, ny, // 2: nose
      rmx, rmy, // 3: right mouth
      lmx, lmy, // 4: left mouth
    ],
  };
}

describe("face-autocrop reference geometry & affine transform math", () => {
  it("uses the verified owner baseline constants (0.50, 0.395), IPD 0.1638, d_em 0.1606, bh 0.4550, 512px, JPEG 0.92", () => {
    assert.equal(DEFAULT_OUTPUT_SIZE, 512);
    assert.deepEqual(DEFAULT_ANCHOR_EYE_MIDPOINT, [0.5, 0.395]);
    assert.equal(DEFAULT_TARGET_IPD_RATIO, 0.1638);
    assert.equal(DEFAULT_TARGET_EYE_MOUTH_RATIO, 0.1606);
    assert.equal(DEFAULT_TARGET_BOX_H_RATIO, 0.455);
    assert.equal(DEFAULT_JPEG_QUALITY, 0.92);
    assert.equal(SMALL_FACE_REFINE_RATIO, 0.35);
    assert.equal(MAX_ROLL_DEG, 45);
  });

  it("maps eye midpoint to (0.50*S, 0.395*S) and IPD to 0.1638*S with 0 deg roll across frontal tilted/scaled inputs", () => {
    const cases: Array<{
      label: string;
      midX: number;
      midY: number;
      ipd: number;
      angleDeg: number;
      outputSize: number;
    }> = [
      { label: "level reference portrait", midX: 400, midY: 311.6, ipd: 131.04, angleDeg: 0, outputSize: 512 },
      { label: "tilted +18 deg close-up", midX: 620, midY: 410, ipd: 210, angleDeg: 18, outputSize: 512 },
      { label: "tilted -27.5 deg small face", midX: 1180, midY: 340, ipd: 42, angleDeg: -27.5, outputSize: 512 },
      { label: "tilted +42 deg off-center on 800px output", midX: 250, midY: 900, ipd: 96, angleDeg: 42, outputSize: 800 },
      { label: "tilted -8.25 deg large portrait", midX: 1500, midY: 1200, ipd: 340, angleDeg: -8.25, outputSize: 512 },
    ];

    for (const c of cases) {
      const face = makeSyntheticFace(c.midX, c.midY, c.ipd, c.angleDeg);
      const t = computePortraitTransform(face.landmarks, { outputSize: c.outputSize, face });
      assert.ok(t, `transform should succeed for ${c.label}`);

      const [rOutX, rOutY] = applyPortraitTransform(t, face.landmarks[0], face.landmarks[1]);
      const [lOutX, lOutY] = applyPortraitTransform(t, face.landmarks[2], face.landmarks[3]);
      const midOutX = (rOutX + lOutX) / 2;
      const midOutY = (rOutY + lOutY) / 2;
      const outDx = lOutX - rOutX;
      const outDy = lOutY - rOutY;
      const outIpd = Math.hypot(outDx, outDy);
      const outAngleDeg = (Math.atan2(outDy, outDx) * 180) / Math.PI;

      // On frontal portraits, eye midpoint lands at (0.50 * S, 0.395 * S) — NOT single-eye centered
      assert.ok(
        Math.abs(midOutX - 0.5 * c.outputSize) < 1e-6,
        `${c.label}: midOutX=${midOutX} expected ${0.5 * c.outputSize}`,
      );
      assert.ok(
        Math.abs(midOutY - 0.395 * c.outputSize) < 1e-6,
        `${c.label}: midOutY=${midOutY} expected ${0.395 * c.outputSize}`,
      );
      assert.ok(Math.abs(rOutX - 0.5 * c.outputSize) > 10, `${c.label}: right eye must not be centered`);
      assert.ok(Math.abs(lOutX - 0.5 * c.outputSize) > 10, `${c.label}: left eye must not be centered`);

      // Inter-pupillary distance maps to 0.1638 * S
      assert.ok(
        Math.abs(outIpd - 0.1638 * c.outputSize) < 1e-6,
        `${c.label}: outIpd=${outIpd} expected ${0.1638 * c.outputSize}`,
      );

      // Roll leveled to 0 degrees
      assert.ok(Math.abs(outAngleDeg) < 1e-6, `${c.label}: outAngleDeg=${outAngleDeg} expected 0`);
      assert.ok(Math.abs(t.angleDeg - c.angleDeg) < 1e-6);
      assert.ok(Math.abs(t.ipdPx - c.ipd) < 1e-6);

      // Inverse transform round-trips accurately
      const [invX, invY] = invertPortraitTransform(t, midOutX, midOutY);
      assert.ok(Math.abs(invX - c.midX) < 1e-6);
      assert.ok(Math.abs(invY - c.midY) < 1e-6);
    }
  });

  it("compensates yaw foreshortening and centers head horizontally on 3/4-pose portraits (alihanhyk regression)", () => {
    // Raw 768x768 3/4-pose portrait: foreshortened IPD = 89.7px, full vertical eye-to-mouth = 132px,
    // face box centered at x = 360 (w = 240, h = 330) while eyes sit toward the turned right edge at x = 408.
    const face: DetectedFaceLike = {
      x: 240,
      y: 200,
      w: 240,
      h: 330,
      score: 0.96,
      landmarks: [
        363.15, 315, // right eye
        452.85, 315, // left eye (midX = 408, IPD = 89.7)
        425, 380,    // nose shifted right
        378, 447,    // right mouth (eyeToMouthY = 132)
        444, 447,    // left mouth
      ],
    };

    const t = computePortraitTransform(face.landmarks, { outputSize: 800, face, srcW: 768, srcH: 768 });
    assert.ok(t);

    // 1. Scale is yaw-compensated (NOT naive 131.04 / 89.7 = 1.46x over-zoom!)
    const naiveScale = (0.1638 * 800) / 89.7;
    assert.ok(
      t.scale < naiveScale * 0.75,
      `expected yaw-compensated scale (${t.scale.toFixed(3)}) << naive (${naiveScale.toFixed(3)})`,
    );
    assert.ok(t.effectiveIpdPx > 125, `expected effectiveIpdPx > 125, got ${t.effectiveIpdPx}`);

    // 2. Face/head center maps to horizontal center x = 0.50 * 800 = 400 (not shoved off-center)
    const [boxCenterOutX] = applyPortraitTransform(t, face.x + face.w / 2, face.y + face.h / 2);
    assert.ok(
      Math.abs(boxCenterOutX - 400) < 1e-6,
      `expected face center at x=400, got ${boxCenterOutX}`,
    );

    // 3. Eye line STILL sits at consistent vertical height y = 0.395 * 800 = 316 with 0 deg roll
    const [rOutX, rOutY] = applyPortraitTransform(t, face.landmarks[0], face.landmarks[1]);
    const [lOutX, lOutY] = applyPortraitTransform(t, face.landmarks[2], face.landmarks[3]);
    assert.ok(Math.abs((rOutY + lOutY) / 2 - 0.395 * 800) < 1e-6);
    assert.ok(Math.abs(lOutY - rOutY) < 1e-6);
    assert.ok(lOutX > rOutX);
  });

  it("normalizes swapped eyes (x0 > x1) instead of flipping 180 deg, and rejects extreme roll > 45 deg", () => {
    // Swapped eye landmarks with slight +10 deg tilt (viewer-right eye passed in slots 0..1)
    const swapped = extractEyePoints([300, 217.63, 200, 200]);
    assert.ok(swapped, "swapped eyes with small tilt should normalize cleanly");
    assert.ok(swapped.rightEye[0] < swapped.leftEye[0]);
    assert.ok(Math.abs(swapped.angleDeg - 10) < 0.05, `expected ~10 deg, got ${swapped.angleDeg}`);

    // Extreme 55 deg roll -> rejected (> MAX_ROLL_DEG = 45)
    const steep = extractEyePoints([200, 200, 250, 272]);
    assert.equal(steep, null);

    // Degenerate / non-finite eyes -> rejected
    assert.equal(extractEyePoints([100, 100, 100, 100]), null);
    assert.equal(extractEyePoints([100, 100, 101, 100]), null); // IPD < MIN_IPD_PX
    assert.equal(extractEyePoints([Number.NaN, 100, 200, 100]), null);
    assert.equal(computePortraitTransform([10, 10, 10, 10]), null);
  });

  it("rejects out-of-box or implausible-IPD eye landmarks and falls back to valid second face in selectPrimaryFace", () => {
    // Large false-positive box whose eyes sit far outside the box
    const badOutOfBox: DetectedFaceLike = {
      x: 100,
      y: 100,
      w: 300,
      h: 350,
      score: 0.99,
      landmarks: [600, 600, 700, 600, 650, 650, 620, 700, 680, 700],
    };
    const badEyes = extractEyePoints(badOutOfBox.landmarks);
    assert.ok(badEyes);
    assert.equal(isPlausibleFaceGeometry(badOutOfBox, badEyes), false);

    // Large box with implausibly tiny IPD (< 0.15 * face.w)
    const badTinyIpd: DetectedFaceLike = {
      x: 100,
      y: 100,
      w: 300,
      h: 350,
      score: 0.98,
      landmarks: [240, 200, 255, 200, 247, 250, 230, 300, 265, 300],
    };
    const tinyEyes = extractEyePoints(badTinyIpd.landmarks);
    assert.ok(tinyEyes);
    assert.equal(isPlausibleFaceGeometry(badTinyIpd, tinyEyes), false);

    // Valid smaller second face should be selected instead of returning null or choosing a bad box
    const validFace = makeSyntheticFace(500, 400, 80, -6);
    const chosen = selectPrimaryFace([badOutOfBox, badTinyIpd, validFace]);
    assert.equal(chosen, validFace);

    // When only implausible boxes exist, selectPrimaryFace returns null (triggering no_face fallback)
    assert.equal(selectPrimaryFace([badOutOfBox, badTinyIpd]), null);
  });

  it("identifies small faces requiring 2nd-stage zoomed YuNet refinement (< 0.35 * min(w, h))", () => {
    assert.equal(needsTwoStageRefinement({ w: 120, h: 150 }, 1000, 1000), true);
    assert.equal(needsTwoStageRefinement({ w: 349, h: 300 }, 1000, 1000), true);
    assert.equal(needsTwoStageRefinement({ w: 350, h: 300 }, 1000, 1000), false);
    assert.equal(needsTwoStageRefinement({ w: 200, h: 250 }, 800, 1600), true);
    assert.equal(needsTwoStageRefinement({ w: 280, h: 250 }, 800, 1600), false);
  });
});

describe("face-autocrop out-of-bounds padding path", () => {
  it("reports zero padding when aligned crop stays completely inside the source photo", () => {
    const face = makeSyntheticFace(600, 500, 120, 0);
    const t = computePortraitTransform(face.landmarks, { outputSize: 512, face });
    assert.ok(t);
    const pad = computeOutOfBoundsPadding(t, 1200, 1200);
    assert.equal(pad.needsPadding, false);
    assert.equal(pad.padLeft, 0);
    assert.equal(pad.padTop, 0);
    assert.equal(pad.padRight, 0);
    assert.equal(pad.padBottom, 0);
  });

  it("detects out-of-bounds edges and adds full blur-kernel margin so borders never sample black halos", () => {
    const face = makeSyntheticFace(140, 90, 130, 15);
    const t = computePortraitTransform(face.landmarks, { outputSize: 512, face });
    assert.ok(t);
    const pad = computeOutOfBoundsPadding(t, 400, 400);
    const blurPx = Math.max(8, Math.round(512 * 0.028));
    const expectedMinMargin = Math.ceil((2.5 * blurPx) / t.scale);
    assert.equal(pad.needsPadding, true);
    assert.ok(pad.padLeft >= expectedMinMargin);
    assert.ok(pad.padTop >= expectedMinMargin);
    assert.ok(pad.padRight >= expectedMinMargin);
    assert.ok(pad.padBottom >= expectedMinMargin);
  });

  it("passes out-of-bounds padding info through autoCropPortrait renderer seam with refine: true", async () => {
    const face = makeSyntheticFace(120, 80, 110, -12);
    let capturedRefine: boolean | undefined;
    let capturedPadding: OutOfBoundsPadding | null = null;
    let capturedTransform: PortraitAffineTransform | null = null;
    let capturedQuality = 0;

    const fakeBlob = new Blob([new Uint8Array([1, 2, 3])], { type: "image/jpeg" });
    const res = await autoCropPortrait(fakeBlob, {
      sourceSize: [320, 320],
      detect: async (_img, opts) => {
        capturedRefine = opts?.refine;
        return [face];
      },
      render: async (_img, transform, padding, quality) => {
        capturedTransform = transform;
        capturedPadding = padding;
        capturedQuality = quality;
        return { blob: fakeBlob, dataUrl: "data:image/jpeg;base64,AQID" };
      },
    });

    assert.equal(res.status, "cropped");
    assert.equal(res.dataUrl, "data:image/jpeg;base64,AQID");
    assert.equal(res.blob, fakeBlob);
    assert.equal(capturedRefine, true);
    assert.equal(capturedQuality, DEFAULT_JPEG_QUALITY);
    assert.ok(capturedTransform);
    assert.ok(capturedPadding);
    assert.equal((capturedPadding as OutOfBoundsPadding).needsPadding, true);
    assert.ok(Math.abs((res.angleDeg ?? 0) - -12) < 1e-6);
    assert.ok(Math.abs((res.ipdPx ?? 0) - 110) < 1e-6);
  });
});

describe("face-autocrop fallback & upload-kind guardrails", () => {
  it("returns status: no_face cleanly when detector returns empty or only tiny faces", async () => {
    const fakeBlob = new Blob([new Uint8Array([1, 2, 3])], { type: "image/jpeg" });

    const emptyRes = await autoCropPortrait(fakeBlob, {
      detect: async () => [],
      render: async () => ({ blob: fakeBlob, dataUrl: "data:image/jpeg;base64,AA==" }),
    });
    assert.equal(emptyRes.status, "no_face");
    assert.equal(emptyRes.blob, null);
    assert.equal(emptyRes.dataUrl, null);
    assert.equal(emptyRes.angleDeg, null);
    assert.equal(emptyRes.ipdPx, null);

    // Face smaller than MIN_FACE_PX (20px) is ignored
    const tinyFace = makeSyntheticFace(100, 100, 6, 0);
    tinyFace.w = 15;
    tinyFace.h = 18;
    const tinyRes = await autoCropPortrait(fakeBlob, {
      detect: async () => [tinyFace],
      render: async () => ({ blob: fakeBlob, dataUrl: "data:image/jpeg;base64,AA==" }),
    });
    assert.equal(tinyRes.status, "no_face");
    assert.equal(tinyRes.dataUrl, null);
  });

  it("returns status: error cleanly without throwing when detector throws", async () => {
    const fakeBlob = new Blob([new Uint8Array([1, 2, 3])], { type: "image/jpeg" });
    const res = await autoCropPortrait(fakeBlob, {
      detect: async () => {
        throw new Error("ONNX runtime unavailable");
      },
      render: async () => ({ blob: fakeBlob, dataUrl: "data:image/jpeg;base64,AA==" }),
    });
    assert.equal(res.status, "error");
    assert.equal(res.blob, null);
    assert.equal(res.dataUrl, null);
  });

  it("selects the largest valid face by area when multiple faces are present", () => {
    const small = makeSyntheticFace(100, 100, 30, 0, 2.0, 0.99);
    const large = makeSyntheticFace(400, 300, 90, 5, 2.1, 0.91);
    const medium = makeSyntheticFace(700, 300, 55, -3, 2.0, 0.95);
    assert.equal(selectPrimaryFace([small, large, medium]), large);
  });

  it("only auto-crops avatar and profile_pic — strictly excludes ID front/back, selfie, palm, and banner", () => {
    const expected: Record<PhotoUploadKind, boolean> = {
      avatar: true,
      profile_pic: true,
      id_front: false,
      id_back: false,
      selfie: false,
      palm: false,
      banner: false,
    };
    for (const [kind, allowed] of Object.entries(expected) as Array<[PhotoUploadKind, boolean]>) {
      assert.equal(shouldAutoCropPhotoKind(kind), allowed, `kind=${kind}`);
    }
  });
});
