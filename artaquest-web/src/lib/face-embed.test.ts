import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  MIN_FACE_PX,
  SMALL_FACE_REFINE_RATIO,
  YUNET_MODEL,
  yunetModelUrls,
  sha256Hex,
  verifyBytesSha256,
  dataUrlToBlob,
  shouldRefineFace,
  computeRefinementCrop,
  mapRefinedFaceToSource,
  pickRefinedMatch,
  type DetectedFace,
} from "./face-detect.ts";
import {
  FACE_EMBED_MODEL_ID,
  FACE_MATCH_THRESHOLD,
  SFACE_EMBEDDING_DIM,
  SFACE_INPUT_SIZE,
  SFACE_MODEL,
  SFACE_TEMPLATE,
  sfaceModelUrls,
  landmarksToPoints,
  estimateUmeyamaSimilarity,
  applySimilarityTransform,
  rgbaToSfaceRgbTensor,
  l2Normalize,
  cosineSimilarity,
  shouldComputeFacePrint,
  buildFacePrintSavePayload,
  embedFace,
  type Point2D,
} from "./face-embed.ts";

function makeFace(x: number, y: number, w: number, h: number, score = 0.92): DetectedFace {
  return {
    x,
    y,
    w,
    h,
    score,
    landmarks: [
      x + w * 0.3, y + h * 0.35, // 0: right eye (viewer's left)
      x + w * 0.7, y + h * 0.35, // 1: left eye (viewer's right)
      x + w * 0.5, y + h * 0.55, // 2: nose
      x + w * 0.35, y + h * 0.75, // 3: right mouth
      x + w * 0.65, y + h * 0.75, // 4: left mouth
    ],
  };
}

function makeRawEmbedding(seed: number, dim = SFACE_EMBEDDING_DIM): Float32Array {
  const out = new Float32Array(dim);
  for (let i = 0; i < dim; i++) {
    out[i] = Math.sin(seed * 13.37 + i * 0.71) * 5;
  }
  return out;
}

describe("face-embed model hosting, SHA-256 verification, and CSP-safe dataUrlToBlob", () => {
  it("resolves Kaggle aq-models flat URLs and same-origin fallback with zero huggingface.co hosts", () => {
    const [kaggleUrl, fallbackUrl] = sfaceModelUrls();
    assert.equal(
      kaggleUrl,
      "https://www.kaggle.com/api/v1/datasets/download/artafather/aq-models/happy__face_recognition_sface_2021dec.onnx",
    );
    assert.equal(
      fallbackUrl,
      "/wp-content/uploads/aq-models/happy/face_recognition_sface_2021dec.onnx",
    );
    assert.equal(kaggleUrl.includes("huggingface.co"), false);
    assert.equal(fallbackUrl.includes("huggingface.co"), false);
    assert.equal(SFACE_MODEL.license, "Apache-2.0");
    assert.match(SFACE_MODEL.sha256, /^[0-9a-f]{64}$/);
    assert.equal(FACE_MATCH_THRESHOLD, 0.363);

    const [yunetKaggle, yunetFallback] = yunetModelUrls();
    assert.ok(yunetKaggle.includes("artafather/aq-models/happy__face_detection_yunet_2023mar.onnx"));
    assert.equal(yunetFallback.includes("huggingface.co"), false);
    assert.match(YUNET_MODEL.sha256, /^[0-9a-f]{64}$/);
  });

  it("verifies SHA-256 digests and throws on mismatch", async () => {
    const sample = new TextEncoder().encode("sface-model-integrity-check");
    const expected = await sha256Hex(sample);
    assert.match(expected, /^[0-9a-f]{64}$/);
    await verifyBytesSha256(sample, expected, "SFace recognizer");
    await assert.rejects(
      () => verifyBytesSha256(sample, "f".repeat(64), "SFace recognizer"),
      /SHA-256 mismatch/,
    );
  });

  it("decodes base64 data URLs purely in JS without calling fetch (CSP-safe)", () => {
    const origFetch = globalThis.fetch;
    let fetchCalled = false;
    globalThis.fetch = (async () => {
      fetchCalled = true;
      throw new Error("fetch must not be called for data URLs");
    }) as typeof fetch;
    try {
      const blob = dataUrlToBlob("data:image/jpeg;base64,/9j/4AAQ");
      assert.ok(blob !== null);
      assert.equal(blob.type, "image/jpeg");
      assert.equal(blob.size, 6);
      assert.equal(fetchCalled, false);
      assert.equal(dataUrlToBlob("https://example.com/avatar.jpg"), null);
      assert.equal(dataUrlToBlob("data:image/png;base64,"), null);
    } finally {
      globalThis.fetch = origFetch;
    }
  });
});

describe("face-detect 2-stage coarse-to-fine refinement math", () => {
  it("triggers refinement only when max(bw, bh) < 0.35 * min(srcW, srcH)", () => {
    // 1000x1000 image -> threshold = 350px
    assert.equal(SMALL_FACE_REFINE_RATIO, 0.35);
    assert.equal(shouldRefineFace(makeFace(400, 200, 120, 140), 1000, 1000), true);
    assert.equal(shouldRefineFace(makeFace(400, 200, 349, 300), 1000, 1000), true);
    assert.equal(shouldRefineFace(makeFace(300, 200, 350, 300), 1000, 1000), false);
    assert.equal(shouldRefineFace(makeFace(100, 100, 420, 420), 1000, 1000), false);
    // Portrait 800x1600 -> min dim = 800 -> threshold = 280px
    assert.equal(shouldRefineFace(makeFace(300, 200, 200, 250), 800, 1600), true);
    assert.equal(shouldRefineFace(makeFace(200, 200, 300, 300), 800, 1600), false);
  });

  it("computes clamped refinement crop and maps stage-2 coordinates & landmarks back to source space", () => {
    // Coarse face near top-left edge on 1000x800 image
    const coarse = makeFace(20, 30, 80, 100);
    const crop = computeRefinementCrop(coarse, 1000, 800, 0.8);
    assert.equal(crop.x, 0); // clamped at left edge
    assert.equal(crop.y, 0); // clamped at top edge
    assert.ok(crop.w > coarse.w && crop.w <= 1000);
    assert.ok(crop.h > coarse.h && crop.h <= 800);

    // Centered small face on 1000x1000 image
    const centerCoarse = makeFace(450, 450, 100, 100);
    const centerCrop = computeRefinementCrop(centerCoarse, 1000, 1000, 0.8);
    assert.equal(centerCrop.x, 370);
    assert.equal(centerCrop.y, 370);
    assert.equal(centerCrop.w, 260);
    assert.equal(centerCrop.h, 260);

    const refinedInCrop = makeFace(82, 78, 98, 102, 0.97);
    const mapped = mapRefinedFaceToSource(refinedInCrop, centerCrop, 1000, 1000);
    assert.equal(mapped.x, 452);
    assert.equal(mapped.y, 448);
    assert.equal(mapped.w, 98);
    assert.equal(mapped.h, 102);
    assert.equal(mapped.score, 0.97);
    assert.ok(Math.abs(mapped.landmarks[0] - (370 + refinedInCrop.landmarks[0])) < 1e-6);
    assert.ok(Math.abs(mapped.landmarks[1] - (370 + refinedInCrop.landmarks[1])) < 1e-6);
    assert.ok(Math.abs(mapped.landmarks[9] - (370 + refinedInCrop.landmarks[9])) < 1e-6);

    // Matching picks the overlapping refined face over a distant background face
    const distant = makeFace(10, 10, 50, 50, 0.99);
    assert.equal(pickRefinedMatch(centerCoarse, [distant, mapped]), mapped);
    assert.equal(pickRefinedMatch(centerCoarse, [distant]), null);
  });
});

describe("face-embed 5-point Umeyama similarity alignment", () => {
  it("recovers exact identity transform when source equals SFACE_TEMPLATE", () => {
    const m = estimateUmeyamaSimilarity(SFACE_TEMPLATE, SFACE_TEMPLATE);
    assert.ok(Math.abs(m.a - 1) < 1e-9);
    assert.ok(Math.abs(m.b) < 1e-9);
    assert.ok(Math.abs(m.tx) < 1e-9);
    assert.ok(Math.abs(m.ty) < 1e-9);
    assert.ok(Math.abs(m.scale - 1) < 1e-9);
    assert.ok(Math.abs(m.angleRad) < 1e-9);
  });

  it("recovers exact translation, uniform scale, rotation, and combined similarity transforms", () => {
    // Pure translation: src = dst + (120, -45) => transform should shift by (-120, +45)
    const translated: Point2D[] = SFACE_TEMPLATE.map(([x, y]) => [x + 120, y - 45]);
    const mTrans = estimateUmeyamaSimilarity(translated, SFACE_TEMPLATE);
    assert.ok(Math.abs(mTrans.a - 1) < 1e-6);
    assert.ok(Math.abs(mTrans.b) < 1e-6);
    assert.ok(Math.abs(mTrans.tx + 120) < 1e-6);
    assert.ok(Math.abs(mTrans.ty - 45) < 1e-6);

    // Pure scale: src = dst * 2.5 => transform should scale by 0.4
    const scaled: Point2D[] = SFACE_TEMPLATE.map(([x, y]) => [x * 2.5, y * 2.5]);
    const mScale = estimateUmeyamaSimilarity(scaled, SFACE_TEMPLATE);
    assert.ok(Math.abs(mScale.scale - 0.4) < 1e-6);
    assert.ok(Math.abs(mScale.angleRad) < 1e-6);

    // Pure rotation by +30 deg on src => transform rotates by -30 deg
    const theta = Math.PI / 6;
    const c = Math.cos(theta);
    const s = Math.sin(theta);
    const rotated: Point2D[] = SFACE_TEMPLATE.map(([x, y]) => [c * x - s * y, s * x + c * y]);
    const mRot = estimateUmeyamaSimilarity(rotated, SFACE_TEMPLATE);
    assert.ok(Math.abs(mRot.scale - 1) < 1e-6);
    assert.ok(Math.abs(mRot.angleRad + theta) < 1e-6);

    // Combined scale (3.2x) + rotation (-22 deg) + translation (240, 180)
    const phi = (-22 * Math.PI) / 180;
    const sc = 3.2;
    const cp = Math.cos(phi);
    const sp = Math.sin(phi);
    const combined: Point2D[] = SFACE_TEMPLATE.map(([x, y]) => [
      sc * (cp * x - sp * y) + 240,
      sc * (sp * x + cp * y) + 180,
    ]);
    const mComb = estimateUmeyamaSimilarity(combined, SFACE_TEMPLATE);
    for (let i = 0; i < SFACE_TEMPLATE.length; i++) {
      const [px, py] = applySimilarityTransform(mComb, combined[i][0], combined[i][1]);
      assert.ok(Math.abs(px - SFACE_TEMPLATE[i][0]) < 1e-5);
      assert.ok(Math.abs(py - SFACE_TEMPLATE[i][1]) < 1e-5);
    }
  });

  it("handles large rotations (±90 deg) and noisy landmarks with strictly positive determinant (no reflection)", () => {
    for (const deg of [90, -90]) {
      const rad = (deg * Math.PI) / 180;
      const c = Math.cos(rad);
      const s = Math.sin(rad);
      const rotPts: Point2D[] = SFACE_TEMPLATE.map(([x, y]) => [c * x - s * y + 300, s * x + c * y + 200]);
      const m = estimateUmeyamaSimilarity(rotPts, SFACE_TEMPLATE);
      const det = m.a * m.a + m.b * m.b;
      assert.ok(det > 0, "proper similarity matrix determinant must stay strictly positive");
      assert.ok(Math.abs(m.scale - 1) < 1e-6);
      assert.ok(Math.abs(m.angleRad + rad) < 1e-6);
      for (let i = 0; i < SFACE_TEMPLATE.length; i++) {
        const [px, py] = applySimilarityTransform(m, rotPts[i][0], rotPts[i][1]);
        assert.ok(Math.abs(px - SFACE_TEMPLATE[i][0]) < 1e-5);
        assert.ok(Math.abs(py - SFACE_TEMPLATE[i][1]) < 1e-5);
      }
    }

    // Noisy landmarks still produce a proper similarity (det = a^2 + b^2 > 0, never reflected)
    const noisy: Point2D[] = [
      [39.8, 50.1],
      [71.9, 53.0],
      [57.5, 70.2],
      [40.1, 93.8],
      [72.2, 90.9],
    ];
    const mNoisy = estimateUmeyamaSimilarity(noisy, SFACE_TEMPLATE);
    assert.ok(mNoisy.a * mNoisy.a + mNoisy.b * mNoisy.b > 0);
    assert.ok(mNoisy.scale > 0.8 && mNoisy.scale < 1.2);
  });

  it("rejects degenerate or non-finite landmarks", () => {
    const collapsed: Point2D[] = [
      [50, 50],
      [50, 50],
      [50, 50],
      [50, 50],
      [50, 50],
    ];
    assert.throws(() => estimateUmeyamaSimilarity(collapsed, SFACE_TEMPLATE));

    const bad: Point2D[] = [
      [Number.NaN, 10],
      [20, 10],
      [15, 20],
      [10, 30],
      [20, 30],
    ];
    assert.throws(() => estimateUmeyamaSimilarity(bad, SFACE_TEMPLATE));
  });

  it("extracts 5 landmark pairs in YuNet order", () => {
    const face = makeFace(10, 20, 100, 100);
    const pts = landmarksToPoints(face.landmarks);
    assert.equal(pts.length, 5);
    assert.deepEqual(pts[0], [40, 55]); // right eye (viewer's left)
    assert.deepEqual(pts[1], [80, 55]); // left eye (viewer's right)
  });
});

describe("face-embed 112x112 tensor preprocessing, L2 normalization, and cosine similarity", () => {
  it("packs 112x112 RGBA into NCHW RGB float32 [0..255] matching OpenCV SFace", () => {
    const rgba = new Uint8ClampedArray(SFACE_INPUT_SIZE * SFACE_INPUT_SIZE * 4);
    rgba[0] = 210; // R pixel 0
    rgba[1] = 120; // G pixel 0
    rgba[2] = 45;  // B pixel 0
    rgba[3] = 255;
    rgba[4] = 10;  // R pixel 1
    rgba[5] = 20;  // G pixel 1
    rgba[6] = 30;  // B pixel 1
    rgba[7] = 255;

    const tensor = rgbaToSfaceRgbTensor(rgba, SFACE_INPUT_SIZE);
    const hw = SFACE_INPUT_SIZE * SFACE_INPUT_SIZE;
    assert.equal(tensor.length, 3 * hw);
    assert.equal(tensor[0], 210);
    assert.equal(tensor[1], 10);
    assert.equal(tensor[hw], 120);
    assert.equal(tensor[hw + 1], 20);
    assert.equal(tensor[2 * hw], 45);
    assert.equal(tensor[2 * hw + 1], 30);
  });

  it("L2-normalizes vectors to unit length and rejects zero or non-finite vectors", () => {
    const unit = l2Normalize([3, 4]);
    assert.ok(Math.abs(unit[0] - 0.6) < 1e-6);
    assert.ok(Math.abs(unit[1] - 0.8) < 1e-6);
    const norm = Math.hypot(unit[0], unit[1]);
    assert.ok(Math.abs(norm - 1) < 1e-6);

    assert.throws(() => l2Normalize([]));
    assert.throws(() => l2Normalize([0, 0, 0]));
    assert.throws(() => l2Normalize([1, Number.NaN]));
  });

  it("computes bounded, symmetric cosine similarity and safely returns 0 on invalid vectors", () => {
    const a = makeRawEmbedding(1);
    const b = makeRawEmbedding(2);
    const aUnit = l2Normalize(a);

    assert.ok(Math.abs(cosineSimilarity(a, a) - 1) < 1e-6);
    assert.ok(Math.abs(cosineSimilarity(a, aUnit) - 1) < 1e-6);
    assert.ok(Math.abs(cosineSimilarity([1, 0], [0, 1])) < 1e-6);
    assert.ok(Math.abs(cosineSimilarity([1, 0], [-1, 0]) + 1) < 1e-6);
    assert.equal(cosineSimilarity(a, b), cosineSimilarity(b, a));
    assert.ok(cosineSimilarity(a, b) >= -1 && cosineSimilarity(a, b) <= 1);

    // Safe edge cases
    assert.equal(cosineSimilarity([], []), 0);
    assert.equal(cosineSimilarity([1, 2], [1, 2, 3]), 0);
    assert.equal(cosineSimilarity([0, 0, 0], [1, 2, 3]), 0);
    assert.equal(cosineSimilarity([1, Number.NaN], [1, 2]), 0);
  });
});

describe("face-embed pipeline and POST profile/face-print payload builder", () => {
  const dummyBlob = new Blob(["stub"]);

  it("handles single/multi-face (largest selected), small-face filter, no_face, and errors", async () => {
    const small = makeFace(10, 10, MIN_FACE_PX - 6, MIN_FACE_PX - 6);
    const medium = makeFace(20, 20, 60, 60);
    const large = makeFace(120, 80, 150, 150);
    let embeddedFace: DetectedFace | null = null;

    const ok = await embedFace(dummyBlob, {
      detect: async () => [small, medium, large],
      embed: async (_img, face) => {
        embeddedFace = face;
        return makeRawEmbedding(7);
      },
    });
    assert.equal(ok.status, "ok");
    assert.equal(ok.faces, 2); // small face filtered out
    assert.equal(ok.model, FACE_EMBED_MODEL_ID);
    assert.equal(embeddedFace, large);
    assert.ok(ok.embedding instanceof Float32Array);
    assert.equal(ok.embedding.length, SFACE_EMBEDDING_DIM);
    const norm = Math.sqrt(Array.from(ok.embedding).reduce((acc, v) => acc + v * v, 0));
    assert.ok(Math.abs(norm - 1) < 1e-5);

    const noFace = await embedFace(dummyBlob, {
      detect: async () => [small],
      embed: async () => {
        throw new Error("should not embed when no valid face");
      },
    });
    assert.deepEqual(noFace, { status: "no_face", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID });

    const errored = await embedFace(dummyBlob, {
      detect: async () => {
        throw new Error("model fetch failed");
      },
      embed: async () => makeRawEmbedding(1),
    });
    assert.deepEqual(errored, { status: "error", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID });

    const wrongDim = await embedFace(dummyBlob, {
      detect: async () => [large],
      embed: async () => new Float32Array(64).fill(1),
    });
    assert.deepEqual(wrongDim, { status: "error", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID });
  });

  it("respects opt-out and stale-avatar guards in shouldComputeFacePrint", () => {
    assert.equal(shouldComputeFacePrint(null), false);
    assert.equal(shouldComputeFacePrint({ avatar: "" }), false);
    assert.equal(shouldComputeFacePrint({ avatar: "https://a/1.jpg", face_print_opt_out: true }), false);
    assert.equal(shouldComputeFacePrint({ avatar: "https://a/1.jpg", face_print_opt_out: 1 }), false);
    assert.equal(shouldComputeFacePrint({ avatar: "https://a/1.jpg", face_print_status: "opted_out" }), false);
    assert.equal(
      shouldComputeFacePrint({ avatar: "https://a/1.jpg", face_print_avatar: "https://a/1.jpg" }),
      false,
    );
    assert.equal(
      shouldComputeFacePrint({ avatar: "https://a/2.jpg", face_print_avatar: "https://a/1.jpg" }),
      true,
    );
    assert.equal(shouldComputeFacePrint({ avatar: "https://a/1.jpg" }), true);
  });

  it("builds valid POST /profile/face-print payloads and rejects error/no_face/wrong-dim results", () => {
    assert.equal(
      buildFacePrintSavePayload(
        { status: "no_face", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID },
        "https://a/1.jpg",
      ),
      null,
    );
    assert.equal(
      buildFacePrintSavePayload(
        { status: "error", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID },
        "https://a/1.jpg",
      ),
      null,
    );
    assert.equal(
      buildFacePrintSavePayload(
        { status: "ok", embedding: new Float32Array(10).fill(1), faces: 1, model: FACE_EMBED_MODEL_ID },
        "https://a/1.jpg",
      ),
      null,
    );

    const raw = makeRawEmbedding(42);
    const payload = buildFacePrintSavePayload(
      { status: "ok", embedding: raw, faces: 1, model: FACE_EMBED_MODEL_ID },
      " https://a/1.jpg ",
    );
    assert.ok(payload !== null);
    assert.equal(payload.avatar, "https://a/1.jpg");
    assert.equal(payload.model, FACE_EMBED_MODEL_ID);
    assert.equal(payload.embedding.length, SFACE_EMBEDDING_DIM);
    const norm = Math.sqrt(payload.embedding.reduce((acc, v) => acc + v * v, 0));
    assert.ok(Math.abs(norm - 1) < 1e-5);
  });
});
