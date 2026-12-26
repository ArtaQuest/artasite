/**
 * On-device avatar happy-score inference pipeline (issue #363).
 *
 * Runs 100% client-side in the browser via lazy-loaded ONNX Runtime Web (WASM):
 *   1. Face detection: shared YuNet (`face-detect.ts`, MIT, OpenCV Zoo) with 2-stage refinement
 *   2. Largest-face selection by bounding-box area + eye-landmark roll alignment & crop
 *   3. Facial expression classification: HSEmotion (`enet_b0_8_best_vgaf.onnx`, Apache-2.0)
 *   4. Softmax over 8 AffectNet classes -> `round(100 * p_happy)` clamped to [0, 100]
 *
 * Weights are fetched from the platform's public Kaggle dataset (`artafather/aq-models`) with a
 * same-origin `/wp-content/uploads/aq-models/` fallback, verified via Web Crypto SHA-256, and
 * cached via the browser Cache API. Zero runtime requests to huggingface.co.
 */

import { kaggleFile } from "./model-host.ts";
import {
  MIN_FACE_PX,
  YUNET_INPUT_SIZE,
  YUNET_MODEL,
  YUNET_NMS_THRESHOLD,
  YUNET_SCORE_THRESHOLD,
  computeLetterbox,
  dataUrlToBlob,
  decodeImage,
  decodeYunetOutputs,
  detectFaces,
  detectFacesInDrawable,
  fetchCachedModelBytes,
  filterAndSelectLargestFace,
  loadOrt,
  makeCanvas,
  mapFaceToSource,
  rgbaToYunetBgrTensor,
  sha256Hex,
  verifyBytesSha256,
  type DetectedFace,
  type FaceBox,
  type FaceImageInput,
  type LetterboxPlan,
  type OrtSession,
  type TensorLike,
} from "./face-detect.ts";

export {
  MIN_FACE_PX,
  YUNET_INPUT_SIZE,
  YUNET_NMS_THRESHOLD,
  YUNET_SCORE_THRESHOLD,
  computeLetterbox,
  dataUrlToBlob,
  decodeYunetOutputs,
  detectFaces,
  filterAndSelectLargestFace,
  mapFaceToSource,
  rgbaToYunetBgrTensor,
  sha256Hex,
  verifyBytesSha256,
  type DetectedFace,
  type FaceBox,
  type LetterboxPlan,
  type TensorLike,
};

export const HAPPY_MODEL_ID = "yunet-2023mar+hsemotion-enet-b0-8";

export const HAPPY_MODELS = {
  detector: YUNET_MODEL,
  classifier: {
    id: "enet_b0_8_best_vgaf",
    logicalPath: "happy/enet_b0_8_best_vgaf.onnx",
    kaggleDataset: "aq-models",
    sameOriginFallback: "/wp-content/uploads/aq-models/happy/enet_b0_8_best_vgaf.onnx",
    license: "Apache-2.0",
    sizeBytes: 16039595,
    sha256: "fa07e841fd06c7a67ee651ea4e6e4a3a2bb5695f47b37a7da50492526f59c898",
    sourceUrl: "https://github.com/av-savchenko/face-emotion-recognition/blob/main/models/affectnet_emotions/onnx/enet_b0_8_best_vgaf.onnx",
  },
} as const;

export const EMOTION_INPUT_SIZE = 224;
export const EMOTION_LABELS = [
  "Anger",
  "Contempt",
  "Disgust",
  "Fear",
  "Happiness",
  "Neutral",
  "Sadness",
  "Surprise",
] as const;
export const HAPPY_CLASS_INDEX = 4;

export const IMAGENET_MEAN = [0.485, 0.456, 0.406] as const;
export const IMAGENET_STD = [0.229, 0.224, 0.225] as const;

const SESSION_FLAG_KEY = "aq_happy_checked_v1";
const API_BASE = "/wp-json/aq/v1";

export type HappyStatus = "scored" | "no_face" | "unscored" | "opted_out";

export type HappyScoreResult = {
  status: "scored" | "no_face" | "error";
  score: number | null;
  faces: number;
  model: string;
};

export type HappySavePayload = {
  score: number | null;
  status: "scored" | "no_face";
  model: string;
  avatar: string;
};

export type FaceAlignment = {
  cx: number;
  cy: number;
  side: number;
  angleRad: number;
};

export type HappyImageInput = FaceImageInput;

/** Injectable execution seams for deterministic unit tests without a browser DOM/WASM runtime. */
export type HappyInferenceRunner = {
  detect: (input: HappyImageInput) => Promise<{ faces: readonly FaceBox[]; srcW: number; srcH: number }>;
  classify: (input: HappyImageInput, face: FaceBox, alignment: FaceAlignment) => Promise<ArrayLike<number>>;
};

export type ScoreOwnAvatarOptions = {
  avatar?: string;
  image?: HappyImageInput;
  imageDataUrl?: string;
  force?: boolean;
};

/** Ordered candidate URLs for a model weight file: public Kaggle dataset first, same-origin fallback second. */
export function happyModelUrls(which: keyof typeof HAPPY_MODELS): readonly [string, string] {
  const m = HAPPY_MODELS[which];
  return [kaggleFile(m.kaggleDataset, m.logicalPath), m.sameOriginFallback];
}

/** Numerically stable softmax over raw class logits. */
export function softmax(logits: ArrayLike<number>): Float32Array {
  const n = logits.length;
  if (n === 0) throw new Error("softmax: empty logits");
  let max = -Infinity;
  for (let i = 0; i < n; i++) {
    const v = Number(logits[i]);
    if (!Number.isFinite(v)) throw new Error("softmax: non-finite logit");
    if (v > max) max = v;
  }
  const out = new Float32Array(n);
  let sum = 0;
  for (let i = 0; i < n; i++) {
    const e = Math.exp(Number(logits[i]) - max);
    out[i] = e;
    sum += e;
  }
  if (!Number.isFinite(sum) || sum <= 0) throw new Error("softmax: degenerate sum");
  for (let i = 0; i < n; i++) out[i] /= sum;
  return out;
}

/** Map classifier logits to an integer happy score in [0, 100]: round(100 * p_happy). */
export function happyScoreFromLogits(
  logits: ArrayLike<number>,
  happyIndex: number = HAPPY_CLASS_INDEX,
): number {
  if (happyIndex < 0 || happyIndex >= logits.length) {
    throw new Error("happyScoreFromLogits: invalid class index");
  }
  const probs = softmax(logits);
  const pHappy = probs[happyIndex];
  if (!Number.isFinite(pHappy)) throw new Error("happyScoreFromLogits: non-finite probability");
  return Math.max(0, Math.min(100, Math.round(100 * pHappy)));
}

/**
 * Compute eye-landmark roll alignment and a padded square crop centered on the detected face.
 * Applies roll correction only when |angle| <= 45 deg to avoid inverting detections with noisy eyes.
 */
export function computeFaceAlignment(face: FaceBox, margin: number = 0.2): FaceAlignment {
  const rx = face.landmarks[0];
  const ry = face.landmarks[1];
  const lx = face.landmarks[2];
  const ly = face.landmarks[3];
  const dx = lx - rx;
  const dy = ly - ry;
  const rawAngle = Math.hypot(dx, dy) > 1 ? Math.atan2(dy, dx) : 0;
  const maxRoll = Math.PI / 4;
  const angleRad = Math.abs(rawAngle) <= maxRoll ? rawAngle : 0;
  return {
    cx: face.x + face.w / 2,
    cy: face.y + face.h / 2,
    side: Math.max(1, Math.max(face.w, face.h) * (1 + margin)),
    angleRad,
  };
}

/** Convert aligned 224x224 RGBA crop bytes to HSEmotion RGB ImageNet-normalized NCHW float32. */
export function rgbaToEmotionRgbTensor(
  rgba: Uint8ClampedArray,
  size: number = EMOTION_INPUT_SIZE,
): Float32Array {
  const hw = size * size;
  if (rgba.length < hw * 4) throw new Error("rgbaToEmotionRgbTensor: buffer too small");
  const out = new Float32Array(3 * hw);
  const [m0, m1, m2] = IMAGENET_MEAN;
  const [s0, s1, s2] = IMAGENET_STD;
  for (let i = 0; i < hw; i++) {
    const p = i * 4;
    out[i] = (rgba[p] / 255 - m0) / s0;
    out[hw + i] = (rgba[p + 1] / 255 - m1) / s1;
    out[2 * hw + i] = (rgba[p + 2] / 255 - m2) / s2;
  }
  return out;
}

/** Decide whether a signed-in member's profile should be auto-scored on session boot. */
export function shouldScoreProfile(
  profile: { avatar?: string | null; happy_status?: string | null; happy_avatar?: string | null } | null | undefined,
): boolean {
  if (!profile) return false;
  const avatar = (profile.avatar || "").trim();
  if (!avatar) return false;
  const status = (profile.happy_status || "").trim();
  if (status === "opted_out") return false;
  if (status === "unscored" || status === "") return true;
  if ((status === "scored" || status === "no_face") && (profile.happy_avatar || "").trim() === avatar) {
    return false;
  }
  return true;
}

/** Build the POST /wp-json/aq/v1/profile/happy payload, or null if result cannot be saved. */
export function buildHappySavePayload(
  result: HappyScoreResult,
  avatar: string,
): HappySavePayload | null {
  const cleanAvatar = avatar.trim();
  if (!cleanAvatar || result.status === "error") return null;
  if (result.status === "scored") {
    if (result.score === null || !Number.isFinite(result.score)) return null;
    return {
      score: Math.max(0, Math.min(100, Math.round(result.score))),
      status: "scored",
      model: result.model,
      avatar: cleanAvatar,
    };
  }
  return {
    score: null,
    status: "no_face",
    model: result.model,
    avatar: cleanAvatar,
  };
}

// ── Lazy browser runtime (cached HSEmotion session) ───────────────────────────

let classifierSessionPromise: Promise<OrtSession> | null = null;
let sessionBootTriggered = false;

async function getClassifierSession(): Promise<OrtSession> {
  if (classifierSessionPromise) return classifierSessionPromise;

  classifierSessionPromise = (async () => {
    const [ort, bytes] = await Promise.all([
      loadOrt(),
      fetchCachedModelBytes(
        happyModelUrls("classifier"),
        "HSEmotion classifier",
        HAPPY_MODELS.classifier.sha256,
      ),
    ]);
    return ort.InferenceSession.create(bytes, { executionProviders: ["wasm"] });
  })().catch((err) => {
    classifierSessionPromise = null;
    throw err;
  });

  return classifierSessionPromise;
}

async function runBrowserInference(input: HappyImageInput): Promise<HappyScoreResult> {
  const decoded = await decodeImage(input);
  try {
    const sourceFaces = await detectFacesInDrawable(decoded, { refine: true });
    const { validCount, largest } = filterAndSelectLargestFace(sourceFaces, MIN_FACE_PX);

    if (!largest || validCount === 0) {
      return { status: "no_face", score: null, faces: 0, model: HAPPY_MODEL_ID };
    }

    const align = computeFaceAlignment(largest);
    const clsCanvas = makeCanvas(EMOTION_INPUT_SIZE, EMOTION_INPUT_SIZE);
    const clsCtx = clsCanvas.getContext("2d", { willReadFrequently: true });
    if (!clsCtx) throw new Error("2D canvas context unavailable for crop");

    clsCtx.save();
    clsCtx.fillStyle = "#000";
    clsCtx.fillRect(0, 0, EMOTION_INPUT_SIZE, EMOTION_INPUT_SIZE);
    clsCtx.translate(EMOTION_INPUT_SIZE / 2, EMOTION_INPUT_SIZE / 2);
    if (align.angleRad !== 0) clsCtx.rotate(-align.angleRad);
    const cropScale = EMOTION_INPUT_SIZE / align.side;
    clsCtx.scale(cropScale, cropScale);
    clsCtx.translate(-align.cx, -align.cy);
    clsCtx.drawImage(decoded.source, 0, 0, decoded.width, decoded.height);
    clsCtx.restore();

    const clsRgba = clsCtx.getImageData(0, 0, EMOTION_INPUT_SIZE, EMOTION_INPUT_SIZE).data;
    const clsTensorData = rgbaToEmotionRgbTensor(clsRgba, EMOTION_INPUT_SIZE);

    const [ort, clsSession] = await Promise.all([loadOrt(), getClassifierSession()]);
    const clsInputName = clsSession.inputNames[0] || "input";
    const clsTensor = new ort.Tensor("float32", clsTensorData, [1, 3, EMOTION_INPUT_SIZE, EMOTION_INPUT_SIZE]);
    const clsOutputs = await clsSession.run({ [clsInputName]: clsTensor });
    const clsOutputName = clsSession.outputNames[0] || Object.keys(clsOutputs)[0];
    const logits = clsOutputs[clsOutputName]?.data;
    if (!logits) throw new Error("Missing classifier logits");

    const score = happyScoreFromLogits(logits, HAPPY_CLASS_INDEX);
    return { status: "scored", score, faces: validCount, model: HAPPY_MODEL_ID };
  } finally {
    decoded.cleanup();
  }
}

/**
 * Detect faces and classify happiness on a single image entirely in the browser.
 * Never throws; returns `{ status: "error", score: null, faces: 0, model }` on decode/load failures.
 */
export async function scoreHappy(
  image: HappyImageInput,
  runner?: HappyInferenceRunner,
): Promise<HappyScoreResult> {
  try {
    if (runner) {
      const { faces } = await runner.detect(image);
      const { validCount, largest } = filterAndSelectLargestFace(faces, MIN_FACE_PX);
      if (!largest || validCount === 0) {
        return { status: "no_face", score: null, faces: 0, model: HAPPY_MODEL_ID };
      }
      const alignment = computeFaceAlignment(largest);
      const logits = await runner.classify(image, largest, alignment);
      const score = happyScoreFromLogits(logits, HAPPY_CLASS_INDEX);
      return { status: "scored", score, faces: validCount, model: HAPPY_MODEL_ID };
    }
    return await runBrowserInference(image);
  } catch {
    return { status: "error", score: null, faces: 0, model: HAPPY_MODEL_ID };
  }
}

function wpNonce(): string {
  if (typeof window === "undefined") return "";
  return (window as unknown as { AQ_WP_NONCE?: string }).AQ_WP_NONCE || "";
}

type MeHappyProfile = {
  avatar?: string | null;
  happy_status?: HappyStatus | string | null;
  happy_avatar?: string | null;
};

async function fetchOwnHappyProfile(): Promise<MeHappyProfile | null> {
  const nonce = wpNonce();
  const res = await fetch(`${API_BASE}/me`, {
    credentials: "include",
    headers: nonce ? { "X-WP-Nonce": nonce } : {},
  });
  if (!res.ok) return null;
  const data = (await res.json().catch(() => null)) as
    | (MeHappyProfile & { user?: MeHappyProfile })
    | null;
  if (!data) return null;
  return {
    avatar: data.avatar ?? data.user?.avatar ?? null,
    happy_status: data.happy_status ?? data.user?.happy_status ?? null,
    happy_avatar: data.happy_avatar ?? data.user?.happy_avatar ?? null,
  };
}

async function loadAvatarBlob(url: string): Promise<Blob | null> {
  try {
    const sameOrigin = typeof window !== "undefined" && new URL(url, window.location.href).origin === window.location.origin;
    const res = await fetch(url, {
      mode: sameOrigin ? "same-origin" : "cors",
      credentials: sameOrigin ? "include" : "omit",
    });
    if (!res.ok) return null;
    const blob = await res.blob();
    return blob.size > 0 ? blob : null;
  } catch {
    return null;
  }
}

async function postHappyPayload(payload: HappySavePayload): Promise<boolean> {
  const nonce = wpNonce();
  const res = await fetch(`${API_BASE}/profile/happy`, {
    method: "POST",
    credentials: "include",
    headers: {
      "Content-Type": "application/json",
      ...(nonce ? { "X-WP-Nonce": nonce } : {}),
    },
    body: JSON.stringify(payload),
  });
  return res.ok;
}

/**
 * Score the signed-in member's own avatar on-device and persist the result to
 * `POST /wp-json/aq/v1/profile/happy`. Respects opt-out and never throws.
 */
export async function scoreAndSaveOwnAvatar(
  opts?: ScoreOwnAvatarOptions,
): Promise<HappyScoreResult | null> {
  try {
    const me = await fetchOwnHappyProfile();
    if (me?.happy_status === "opted_out") return null;

    const avatar = (opts?.avatar || me?.avatar || "").trim();
    if (!avatar) return null;

    if (!opts?.force && !shouldScoreProfile({ ...me, avatar })) {
      return null;
    }

    let imageInput: HappyImageInput | null = opts?.image ?? null;
    if (!imageInput && opts?.imageDataUrl) {
      imageInput = dataUrlToBlob(opts.imageDataUrl);
    }
    if (!imageInput) {
      imageInput = await loadAvatarBlob(avatar);
    }
    if (!imageInput) {
      return { status: "error", score: null, faces: 0, model: HAPPY_MODEL_ID };
    }

    const result = await scoreHappy(imageInput);
    const payload = buildHappySavePayload(result, avatar);
    if (payload) {
      const saved = await postHappyPayload(payload).catch(() => false);
      if (saved && typeof window !== "undefined") {
        window.dispatchEvent(
          new CustomEvent("aq:happy-updated", {
            detail: { score: payload.score, status: payload.status },
          }),
        );
      }
    }
    return result;
  } catch {
    return null;
  }
}

/** Run `scoreAndSaveOwnAvatar()` at most once per browser session for signed-in members. */
export function scheduleOwnAvatarScoreOnce(): void {
  if (sessionBootTriggered) return;
  try {
    if (typeof sessionStorage !== "undefined" && sessionStorage.getItem(SESSION_FLAG_KEY) === "1") {
      sessionBootTriggered = true;
      return;
    }
    sessionBootTriggered = true;
    if (typeof sessionStorage !== "undefined") {
      sessionStorage.setItem(SESSION_FLAG_KEY, "1");
    }
  } catch {
    sessionBootTriggered = true;
  }
  void scoreAndSaveOwnAvatar().catch(() => {
    /* best-effort background check */
  });
}
