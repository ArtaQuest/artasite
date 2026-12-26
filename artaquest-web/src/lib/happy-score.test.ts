import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  HAPPY_MODEL_ID,
  HAPPY_MODELS,
  HAPPY_CLASS_INDEX,
  HAPPY_SCORE_MIN,
  HAPPY_SCORE_MAX,
  YUNET_INPUT_SIZE,
  EMOTION_INPUT_SIZE,
  MIN_FACE_PX,
  happyModelUrls,
  sha256Hex,
  verifyBytesSha256,
  dataUrlToBlob,
  softmax,
  happyScoreFromLogits,
  computeLetterbox,
  rgbaToYunetBgrTensor,
  decodeYunetOutputs,
  mapFaceToSource,
  filterAndSelectLargestFace,
  computeFaceAlignment,
  rgbaToEmotionRgbTensor,
  shouldScoreProfile,
  buildHappySavePayload,
  scoreHappy,
  type FaceBox,
  type TensorLike,
} from "./happy-score.ts";

function makeFace(x: number, y: number, w: number, h: number, score = 0.92): FaceBox {
  return {
    x,
    y,
    w,
    h,
    score,
    landmarks: [
      x + w * 0.3, y + h * 0.35, // right eye
      x + w * 0.7, y + h * 0.35, // left eye
      x + w * 0.5, y + h * 0.55, // nose
      x + w * 0.35, y + h * 0.75, // right mouth
      x + w * 0.65, y + h * 0.75, // left mouth
    ],
  };
}

describe("happy-score model hosting and integrity", () => {
  it("resolves Kaggle aq-models flat URLs and same-origin fallbacks with zero huggingface.co hosts", () => {
    for (const which of ["detector", "classifier"] as const) {
      const [kaggleUrl, fallbackUrl] = happyModelUrls(which);
      assert.ok(kaggleUrl.startsWith("https://www.kaggle.com/api/v1/datasets/download/artafather/aq-models/happy__"));
      assert.ok(fallbackUrl.startsWith("/wp-content/uploads/aq-models/happy/"));
      assert.equal(kaggleUrl.includes("huggingface.co"), false);
      assert.equal(fallbackUrl.includes("huggingface.co"), false);
      assert.match(HAPPY_MODELS[which].sha256, /^[0-9a-f]{64}$/);
    }
  });

  it("verifies SHA-256 digests and rejects mismatched bytes", async () => {
    const bytes = new TextEncoder().encode("artaquest-happy-score");
    const expected = await sha256Hex(bytes);
    assert.ok(expected && expected.length === 64);
    assert.equal(await verifyBytesSha256(bytes, expected), true);
    assert.equal(await verifyBytesSha256(bytes, "0".repeat(64)), false);
  });

  it("decodes base64 and plain data URLs purely in JS without calling fetch()", async () => {
    const origFetch = globalThis.fetch;
    let fetchCalled = false;
    globalThis.fetch = (async () => {
      fetchCalled = true;
      throw new Error("fetch must not be called by dataUrlToBlob");
    }) as unknown as typeof fetch;
    try {
      const b64 = dataUrlToBlob("data:image/png;base64,iVBORw0KGgo=");
      assert.ok(b64 instanceof Blob);
      assert.equal(b64.type, "image/png");
      assert.equal(b64.size, 8);
      assert.equal(fetchCalled, false);

      const plain = dataUrlToBlob("data:text/plain,hello%20world");
      assert.ok(plain instanceof Blob);
      assert.equal(await plain.text(), "hello world");

      assert.equal(dataUrlToBlob("https://example.com/a.jpg"), null);
      assert.equal(dataUrlToBlob("data:image/png;base64,"), null);
      assert.equal(dataUrlToBlob("data:image/png;base64,!!!not-base64!!!"), null);
    } finally {
      globalThis.fetch = origFetch;
    }
  });
});

describe("happy-score softmax and continuous logit-margin mapping", () => {
  it("computes numerically stable softmax on large logits", () => {
    const probs = softmax([1000, 1000, 1000, 1000, 1002, 1000, 1000, 1000]);
    const sum = Array.from(probs).reduce((a, b) => a + b, 0);
    assert.ok(Math.abs(sum - 1) < 1e-5);
    assert.ok(probs[HAPPY_CLASS_INDEX] > probs[0]);
  });

  it("maps logits via continuous logit-margin sigmoid (T=3.0) strictly inside (0, 100) without ties", () => {
    const veryHappy = happyScoreFromLogits([-5, -5, -5, -5, 10, -5, -5, -5]);
    const evenHappier = happyScoreFromLogits([-5, -5, -5, -5, 12, -5, -5, -5]);
    const notHappy = happyScoreFromLogits([5, 0, 0, 0, -10, 5, 0, 0]);
    const uniform = happyScoreFromLogits([0, 0, 0, 0, 0, 0, 0, 0]);
    const extremeHigh = happyScoreFromLogits([0, 0, 0, 0, 1000, 0, 0, 0]);
    const extremeLow = happyScoreFromLogits([0, 0, 0, 0, -1000, 0, 0, 0]);

    assert.equal(veryHappy, 98.7275);
    assert.equal(evenHappier, 99.3426);
    assert.ok(evenHappier > veryHappy && evenHappier < 100);
    assert.equal(notHappy, 0.529);
    assert.equal(uniform, 34.3297);
    assert.equal(extremeHigh, HAPPY_SCORE_MAX);
    assert.equal(extremeLow, HAPPY_SCORE_MIN);
    assert.ok(extremeHigh < 100 && extremeLow > 0);
  });

  it("rejects non-finite logits", () => {
    assert.throws(() => happyScoreFromLogits([0, 0, 0, 0, Number.NaN, 0, 0, 0]));
  });
});

describe("happy-score YuNet preprocessing and decoding", () => {
  it("computes aspect-preserving letterbox dimensions", () => {
    const wide = computeLetterbox(1280, 640, YUNET_INPUT_SIZE);
    assert.equal(wide.scale, 0.5);
    assert.equal(wide.scaledW, 640);
    assert.equal(wide.scaledH, 320);

    const tall = computeLetterbox(320, 640, YUNET_INPUT_SIZE);
    assert.equal(tall.scale, 1);
    assert.equal(tall.scaledW, 320);
    assert.equal(tall.scaledH, 640);
  });

  it("packs RGBA into NCHW BGR float32 [0..255] without normalizing", () => {
    // 2x1 image: pixel0=(10,20,30,255), pixel1=(100,150,200,255)
    const rgba = new Uint8ClampedArray([10, 20, 30, 255, 100, 150, 200, 255]);
    const bgr = rgbaToYunetBgrTensor(rgba, 2, 1);
    assert.deepEqual(Array.from(bgr), [
      30, 200,   // B plane
      20, 150,   // G plane
      10, 100,   // R plane
    ]);
  });

  it("decodes YuNet stride-32 detections and applies IoU NMS", () => {
    const size = 640;
    const cols = size / 32; // 20
    const anchors = cols * cols; // 400
    const cls = new Float32Array(anchors);
    const obj = new Float32Array(anchors);
    const bbox = new Float32Array(anchors * 4);
    const kps = new Float32Array(anchors * 10);

    // Anchor (row=5, col=5) -> high-confidence face centered at (160, 160), size 128x128
    const idx1 = 5 * cols + 5;
    cls[idx1] = 0.95;
    obj[idx1] = 0.9;
    bbox[idx1 * 4 + 0] = 0.0;
    bbox[idx1 * 4 + 1] = 0.0;
    bbox[idx1 * 4 + 2] = Math.log(4); // exp(ln 4) * 32 = 128
    bbox[idx1 * 4 + 3] = Math.log(4);
    kps[idx1 * 10 + 0] = -0.5;
    kps[idx1 * 10 + 1] = -0.5;
    kps[idx1 * 10 + 2] = 0.5;
    kps[idx1 * 10 + 3] = -0.5;

    // Overlapping duplicate at (row=5, col=6) with lower confidence -> should be suppressed by NMS
    const idx2 = 5 * cols + 6;
    cls[idx2] = 0.7;
    obj[idx2] = 0.7;
    bbox[idx2 * 4 + 0] = -0.8;
    bbox[idx2 * 4 + 1] = 0.0;
    bbox[idx2 * 4 + 2] = Math.log(4);
    bbox[idx2 * 4 + 3] = Math.log(4);

    // Separate second face at (row=14, col=14) -> should survive NMS
    const idx3 = 14 * cols + 14;
    cls[idx3] = 0.85;
    obj[idx3] = 0.85;
    bbox[idx3 * 4 + 0] = 0.0;
    bbox[idx3 * 4 + 1] = 0.0;
    bbox[idx3 * 4 + 2] = Math.log(2); // 64x64
    bbox[idx3 * 4 + 3] = Math.log(2);

    const outputs: Record<string, TensorLike> = {
      cls_32: { data: cls },
      obj_32: { data: obj },
      bbox_32: { data: bbox },
      kps_32: { data: kps },
    };

    const boxes = decodeYunetOutputs(outputs, size, 0.6, 0.3);
    assert.equal(boxes.length, 2);
    assert.ok(Math.abs(boxes[0].w - 128) < 1e-3);
    assert.ok(Math.abs(boxes[0].x - 96) < 1e-3);
    assert.ok(Math.abs(boxes[1].w - 64) < 1e-3);
  });

  it("maps letterbox coordinates back to source image space with exact per-axis scales", () => {
    const mapped = mapFaceToSource(makeFace(50, 25, 100, 100), 0.5, 500, 400);
    assert.equal(mapped.x, 100);
    assert.equal(mapped.y, 50);
    assert.equal(mapped.w, 200);
    assert.equal(mapped.h, 200);

    const aniso = mapFaceToSource(makeFace(50, 20, 100, 80), 0.5, 500, 400, 0.4);
    assert.equal(aniso.x, 100);
    assert.equal(aniso.y, 50);
    assert.equal(aniso.w, 200);
    assert.equal(aniso.h, 200);
  });
});

describe("happy-score face selection, alignment, and classifier preprocessing", () => {
  it("filters out small faces and picks the largest face by area", () => {
    const tiny = makeFace(10, 10, MIN_FACE_PX - 5, MIN_FACE_PX - 5, 0.99);
    const medium = makeFace(20, 20, 60, 60, 0.95);
    const large = makeFace(100, 100, 120, 100, 0.80);
    const { validCount, largest } = filterAndSelectLargestFace([tiny, medium, large]);
    assert.equal(validCount, 2);
    assert.equal(largest, large);
  });

  it("computes eye-roll alignment and clamps extreme angles", () => {
    const tilted: FaceBox = {
      x: 100,
      y: 100,
      w: 100,
      h: 100,
      score: 0.9,
      landmarks: [130, 130, 170, 150, 150, 155, 135, 175, 165, 175],
    };
    const align = computeFaceAlignment(tilted, 0.2);
    assert.equal(align.cx, 150);
    assert.equal(align.cy, 150);
    assert.equal(align.side, 120);
    assert.ok(Math.abs(align.angleRad - Math.atan2(20, 40)) < 1e-6);

    const flippedEyes: FaceBox = {
      ...tilted,
      landmarks: [170, 130, 130, 130, 150, 155, 135, 175, 165, 175], // 180 deg
    };
    assert.equal(computeFaceAlignment(flippedEyes).angleRad, 0);
  });

  it("packs RGB ImageNet-normalized NCHW tensor for HSEmotion", () => {
    const rgba = new Uint8ClampedArray(EMOTION_INPUT_SIZE * EMOTION_INPUT_SIZE * 4);
    rgba[0] = 255;
    rgba[1] = 0;
    rgba[2] = 128;
    rgba[3] = 255;
    const tensor = rgbaToEmotionRgbTensor(rgba, EMOTION_INPUT_SIZE);
    const hw = EMOTION_INPUT_SIZE * EMOTION_INPUT_SIZE;
    assert.ok(Math.abs(tensor[0] - (1 - 0.485) / 0.229) < 1e-4);
    assert.ok(Math.abs(tensor[hw] - (0 - 0.456) / 0.224) < 1e-4);
    assert.ok(Math.abs(tensor[2 * hw] - (128 / 255 - 0.406) / 0.225) < 1e-4);
  });
});

describe("happy-score pipeline and profile persistence guards", () => {
  const dummyBlob = new Blob(["stub"]);

  it("handles single face, multiple faces (largest selected), no_face, small face, and errors", async () => {
    const small = makeFace(10, 10, 12, 12);
    const medium = makeFace(20, 20, 60, 60);
    const large = makeFace(120, 80, 140, 140);
    let classifiedFace: FaceBox | null = null;

    const multi = await scoreHappy(dummyBlob, {
      detect: async () => ({ faces: [small, medium, large], srcW: 512, srcH: 512 }),
      classify: async (_img, face) => {
        classifiedFace = face;
        return [-2, -2, -2, -2, 3.0, -1, -2, -2];
      },
    });
    assert.equal(multi.status, "scored");
    assert.equal(multi.faces, 2); // small face filtered out
    assert.equal(classifiedFace, large);
    assert.ok(multi.score !== null && multi.score > 70 && multi.score < 100);
    assert.equal(multi.model, HAPPY_MODEL_ID);

    const noFace = await scoreHappy(dummyBlob, {
      detect: async () => ({ faces: [small], srcW: 512, srcH: 512 }),
      classify: async () => {
        throw new Error("should not classify when no valid face");
      },
    });
    assert.deepEqual(noFace, { status: "no_face", score: null, faces: 0, model: HAPPY_MODEL_ID });

    const errored = await scoreHappy(dummyBlob, {
      detect: async () => {
        throw new Error("model download failed");
      },
      classify: async () => [0, 0, 0, 0, 0, 0, 0, 0],
    });
    assert.deepEqual(errored, { status: "error", score: null, faces: 0, model: HAPPY_MODEL_ID });
  });

  it("respects opted_out, unscored, and stale-avatar guards", () => {
    assert.equal(shouldScoreProfile(null), false);
    assert.equal(shouldScoreProfile({ avatar: "", happy_status: "unscored" }), false);
    assert.equal(shouldScoreProfile({ avatar: "https://a/1.jpg", happy_status: "opted_out" }), false);
    assert.equal(shouldScoreProfile({ avatar: "https://a/1.jpg", happy_status: "unscored" }), true);
    assert.equal(
      shouldScoreProfile({ avatar: "https://a/1.jpg", happy_status: "scored", happy_avatar: "https://a/1.jpg" }),
      false,
    );
    assert.equal(
      shouldScoreProfile({ avatar: "https://a/2.jpg", happy_status: "scored", happy_avatar: "https://a/1.jpg" }),
      true,
    );
  });

  it("builds valid POST payloads preserving 4-decimal floats in (0, 100) and refuses error results", () => {
    assert.equal(
      buildHappySavePayload({ status: "error", score: null, faces: 0, model: HAPPY_MODEL_ID }, "https://a/1.jpg"),
      null,
    );
    assert.deepEqual(
      buildHappySavePayload({ status: "no_face", score: null, faces: 0, model: HAPPY_MODEL_ID }, "https://a/1.jpg"),
      { score: null, status: "no_face", model: HAPPY_MODEL_ID, avatar: "https://a/1.jpg" },
    );
    assert.deepEqual(
      buildHappySavePayload({ status: "scored", score: 87.3456, faces: 1, model: HAPPY_MODEL_ID }, "https://a/1.jpg"),
      { score: 87.3456, status: "scored", model: HAPPY_MODEL_ID, avatar: "https://a/1.jpg" },
    );
    assert.deepEqual(
      buildHappySavePayload({ status: "scored", score: 100, faces: 1, model: HAPPY_MODEL_ID }, "https://a/1.jpg"),
      { score: HAPPY_SCORE_MAX, status: "scored", model: HAPPY_MODEL_ID, avatar: "https://a/1.jpg" },
    );
  });
});
