import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  DEFAULT_ANCHOR_EYE_MIDPOINT,
  DEFAULT_JPEG_QUALITY,
  DEFAULT_OUTPUT_SIZE,
  DEFAULT_TARGET_IPD_RATIO,
  SMALL_FACE_REFINE_RATIO,
  applyPortraitTransform,
  autoCropPortrait,
  computeOutOfBoundsPadding,
  computePortraitTransform,
  extractEyePoints,
  invertPortraitTransform,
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
  boxScale = 2.6,
  score = 0.95,
): DetectedFaceLike {
  const rad = (angleDeg * Math.PI) / 180;
  const halfX = (ipd / 2) * Math.cos(rad);
  const halfY = (ipd / 2) * Math.sin(rad);
  const rx = eyeMidX - halfX;
  const ry = eyeMidY - halfY;
  const lx = eyeMidX + halfX;
  const ly = eyeMidY + halfY;
  const w = ipd * boxScale;
  const h = ipd * boxScale * 1.2;
  return {
    x: eyeMidX - w / 2,
    y: eyeMidY - h * 0.35,
    w,
    h,
    score,
    landmarks: [
      rx, ry, // 0: right eye (viewer's left)
      lx, ly, // 1: left eye (viewer's right)
      eyeMidX, eyeMidY + ipd * 0.55, // 2: nose
      eyeMidX - ipd * 0.4, eyeMidY + ipd * 1.05, // 3: right mouth
      eyeMidX + ipd * 0.4, eyeMidY + ipd * 1.05, // 4: left mouth
    ],
  };
}

describe("face-autocrop reference geometry & affine transform math", () => {
  it("uses the owner reference constants (0.50, 0.39), IPD 0.1638 * S, 512px, JPEG 0.92", () => {
    assert.equal(DEFAULT_OUTPUT_SIZE, 512);
    assert.deepEqual(DEFAULT_ANCHOR_EYE_MIDPOINT, [0.5, 0.39]);
    assert.equal(DEFAULT_TARGET_IPD_RATIO, 0.1638);
    assert.equal(DEFAULT_JPEG_QUALITY, 0.92);
    assert.equal(SMALL_FACE_REFINE_RATIO, 0.35);
  });

  it("maps eye midpoint to (0.50*S, 0.39*S) and IPD to 0.1638*S with 0 deg roll across tilted/scaled inputs", () => {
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
      const t = computePortraitTransform(face.landmarks, { outputSize: c.outputSize });
      assert.ok(t, `transform should succeed for ${c.label}`);

      const [rOutX, rOutY] = applyPortraitTransform(t, face.landmarks[0], face.landmarks[1]);
      const [lOutX, lOutY] = applyPortraitTransform(t, face.landmarks[2], face.landmarks[3]);
      const midOutX = (rOutX + lOutX) / 2;
      const midOutY = (rOutY + lOutY) / 2;
      const outDx = lOutX - rOutX;
      const outDy = lOutY - rOutY;
      const outIpd = Math.hypot(outDx, outDy);
      const outAngleDeg = (Math.atan2(outDy, outDx) * 180) / Math.PI;

      // Eye midpoint lands at (0.50 * S, 0.39 * S) — NOT offset to center one eye
      assert.ok(
        Math.abs(midOutX - 0.5 * c.outputSize) < 1e-6,
        `${c.label}: midOutX=${midOutX} expected ${0.5 * c.outputSize}`,
      );
      assert.ok(
        Math.abs(midOutY - 0.39 * c.outputSize) < 1e-6,
        `${c.label}: midOutY=${midOutY} expected ${0.39 * c.outputSize}`,
      );
      // Neither individual eye is centered at 0.50 * S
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

  it("rejects degenerate or non-finite eye landmarks", () => {
    assert.equal(extractEyePoints([100, 100, 100, 100]), null);
    assert.equal(extractEyePoints([100, 100, 101, 100]), null); // IPD < MIN_IPD_PX
    assert.equal(extractEyePoints([Number.NaN, 100, 200, 100]), null);
    assert.equal(computePortraitTransform([10, 10, 10, 10]), null);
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
    // Generous 1200x1200 photo with face near center and IPD = 120px
    const face = makeSyntheticFace(600, 500, 120, 0);
    const t = computePortraitTransform(face.landmarks, { outputSize: 512 });
    assert.ok(t);
    const pad = computeOutOfBoundsPadding(t, 1200, 1200);
    assert.equal(pad.needsPadding, false);
    assert.equal(pad.padLeft, 0);
    assert.equal(pad.padTop, 0);
    assert.equal(pad.padRight, 0);
    assert.equal(pad.padBottom, 0);
  });

  it("detects out-of-bounds edges and computes positive padding when face is near border or tilted", () => {
    // Tight close-up near top-left edge: eye midpoint at (140, 90) on 400x400 image with large IPD=130
    // Required output span in source coords is 130 / 0.1638 ~= 793px -> extends past all edges
    const face = makeSyntheticFace(140, 90, 130, 15);
    const t = computePortraitTransform(face.landmarks, { outputSize: 512 });
    assert.ok(t);
    const pad = computeOutOfBoundsPadding(t, 400, 400);
    assert.equal(pad.needsPadding, true);
    assert.ok(pad.padLeft > 0);
    assert.ok(pad.padTop > 0);
    assert.ok(pad.padRight > 0);
    assert.ok(pad.padBottom > 0);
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
        return {
          blob: new Blob([new Uint8Array([9, 9])], { type: "image/jpeg" }),
          dataUrl: "data:image/jpeg;base64,OTk=",
        };
      },
    });

    assert.equal(capturedRefine, true);
    assert.equal(res.status, "cropped");
    assert.equal(res.dataUrl, "data:image/jpeg;base64,OTk=");
    assert.ok(res.blob instanceof Blob);
    assert.ok(Math.abs((res.angleDeg ?? 0) - -12) < 1e-6);
    assert.ok(Math.abs((res.ipdPx ?? 0) - 110) < 1e-6);
    assert.equal(capturedQuality, DEFAULT_JPEG_QUALITY);
    assert.ok(capturedTransform);
    assert.ok(capturedPadding);
    assert.equal((capturedPadding as OutOfBoundsPadding).needsPadding, true);
  });
});

describe("face-autocrop fallback and primary face selection", () => {
  it("returns no_face when detector returns empty list or only tiny sub-20px faces", async () => {
    const fakeBlob = new Blob([new Uint8Array([1])], { type: "image/jpeg" });
    const emptyRes = await autoCropPortrait(fakeBlob, {
      detect: async () => [],
    });
    assert.deepEqual(emptyRes, {
      status: "no_face",
      blob: null,
      dataUrl: null,
      angleDeg: null,
      ipdPx: null,
    });

    const tinyFace: DetectedFaceLike = {
      x: 10,
      y: 10,
      w: 12,
      h: 14,
      score: 0.99,
      landmarks: [13, 15, 19, 15, 16, 18, 14, 21, 18, 21],
    };
    const tinyRes = await autoCropPortrait(fakeBlob, {
      detect: async () => [tinyFace],
    });
    assert.equal(tinyRes.status, "no_face");
    assert.equal(tinyRes.dataUrl, null);
    assert.equal(tinyRes.blob, null);
  });

  it("returns error cleanly without throwing when detector fails", async () => {
    const fakeBlob = new Blob([new Uint8Array([1])], { type: "image/jpeg" });
    const errRes = await autoCropPortrait(fakeBlob, {
      detect: async () => {
        throw new Error("WASM load failed");
      },
    });
    assert.deepEqual(errRes, {
      status: "error",
      blob: null,
      dataUrl: null,
      angleDeg: null,
      ipdPx: null,
    });
  });

  it("selects the largest valid face by area", () => {
    const small = makeSyntheticFace(100, 100, 30, 0, 2.6, 0.99);
    const large = makeSyntheticFace(400, 300, 90, 5, 2.6, 0.85);
    assert.equal(selectPrimaryFace([small, large]), large);
  });
});

describe("face-autocrop ID-image exclusion", () => {
  it("allows auto-crop ONLY for avatar and profile_pic, and strictly excludes ID and selfie photos", () => {
    const allowed: PhotoUploadKind[] = ["avatar", "profile_pic"];
    const excluded: PhotoUploadKind[] = ["id_front", "id_back", "selfie", "palm", "banner"];

    for (const kind of allowed) {
      assert.equal(shouldAutoCropPhotoKind(kind), true, `${kind} should be auto-cropped`);
    }
    for (const kind of excluded) {
      assert.equal(shouldAutoCropPhotoKind(kind), false, `${kind} must NEVER be auto-cropped`);
    }
  });
});
