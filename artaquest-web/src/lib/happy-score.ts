/**
 * On-device avatar happy-score inference pipeline (issue #363).
 *
 * Runs 100% client-side in the browser via lazy-loaded ONNX Runtime Web (WASM):
 *   1. Face detection: YuNet (`face_detection_yunet_2023mar.onnx`, MIT, OpenCV Zoo)
 *   2. Largest-face selection by bounding-box area + eye-landmark roll alignment & crop
 *   3. Facial expression classification: HSEmotion (`enet_b0_8_best_vgaf.onnx`, Apache-2.0)
 *   4. Raw logit-margin sigmoid (`m = z[4] - logsumexp(z[other 7])`, `100 / (1 + exp(-m / 3.0))`)
 *      -> continuous 4-decimal float strictly in `(0, 100)` (`[0.0001, 99.9999]`, no ties at 100)
 *
 * Weights are fetched from the platform's public Kaggle dataset (`artafather/aq-models`) with a
 * same-origin `/wp-content/uploads/aq-models/` fallback, verified against pinned SHA-256 digests,
 * and cached via the browser Cache API. Zero runtime requests to huggingface.co.
 */

import { kaggleFile } from "./model-host.ts";

export const HAPPY_MODEL_ID = "yunet-2023mar+hsemotion-enet-b0-8";

export const HAPPY_MODELS = {
  detector: {
    id: "face_detection_yunet_2023mar",
    logicalPath: "happy/face_detection_yunet_2023mar.onnx",
    kaggleDataset: "aq-models",
    sameOriginFallback: "/wp-content/uploads/aq-models/happy/face_detection_yunet_2023mar.onnx",
    license: "MIT",
    sizeBytes: 232_589,
    sha256: "8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4",
    sourceUrl: "https://github.com/opencv/opencv_zoo/raw/main/models/face_detection_yunet/face_detection_yunet_2023mar.onnx",
  },
  classifier: {
    id: "enet_b0_8_best_vgaf",
    logicalPath: "happy/enet_b0_8_best_vgaf.onnx",
    kaggleDataset: "aq-models",
    sameOriginFallback: "/wp-content/uploads/aq-models/happy/enet_b0_8_best_vgaf.onnx",
    license: "Apache-2.0",
    sizeBytes: 16_039_595,
    sha256: "fa07e841fd06c7a67ee651ea4e6e4a3a2bb5695f47b37a7da50492526f59c898",
    sourceUrl: "https://github.com/av-savchenko/face-emotion-recognition/raw/main/models/affectnet_emotions/onnx/enet_b0_8_best_vgaf.onnx",
  },
} as const;

export const YUNET_INPUT_SIZE = 640;
export const YUNET_SCORE_THRESHOLD = 0.6;
export const YUNET_NMS_THRESHOLD = 0.3;
export const MIN_FACE_PX = 20;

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
export const HAPPY_LOGIT_TEMPERATURE = 3.0;
export const HAPPY_SCORE_MIN = 0.0001;
export const HAPPY_SCORE_MAX = 99.9999;

export const IMAGENET_MEAN = [0.485, 0.456, 0.406] as const;
export const IMAGENET_STD = [0.229, 0.224, 0.225] as const;

export const HAPPY_UPDATED_EVENT = "aq:happy-updated";

const MODEL_CACHE_NAME = "aq-happy-models-v1";
const SESSION_FLAG_KEY = "aq_happy_checked_v1";
const API_BASE = "/wp-json/aq/v1";
const ORT_WASM_PATHS =
  "https://cdn.jsdelivr.net/npm/onnxruntime-web@1.22.0-dev.20250409-89f8206ba4/dist/";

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

export type FaceBox = {
  x: number;
  y: number;
  w: number;
  h: number;
  score: number;
  /** [rightEyeX, rightEyeY, leftEyeX, leftEyeY, noseX, noseY, rightMouthX, rightMouthY, leftMouthX, leftMouthY] */
  landmarks: readonly [number, number, number, number, number, number, number, number, number, number];
};

export type LetterboxPlan = {
  scale: number;
  scaledW: number;
  scaledH: number;
  target: number;
};

export type FaceAlignment = {
  cx: number;
  cy: number;
  side: number;
  angleRad: number;
};

export type TensorLike = {
  data: ArrayLike<number>;
  dims?: readonly number[];
};

export type HappyImageInput = Blob | HTMLImageElement | ImageBitmap;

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

type OrtTensor = {
  data: Float32Array | number[];
  dims: readonly number[];
};

type OrtSession = {
  inputNames: readonly string[];
  outputNames: readonly string[];
  run: (feeds: Record<string, OrtTensor>) => Promise<Record<string, OrtTensor>>;
};

type OrtModule = {
  env: {
    wasm: {
      wasmPaths?: string;
      numThreads?: number;
      proxy?: boolean;
    };
  };
  Tensor: new (type: string, data: Float32Array, dims: readonly number[]) => OrtTensor;
  InferenceSession: {
    create: (
      buffer: Uint8Array,
      options?: { executionProviders?: string[] },
    ) => Promise<OrtSession>;
  };
};

/** Ordered candidate URLs for a model weight file: public Kaggle dataset first, same-origin fallback second. */
export function happyModelUrls(which: keyof typeof HAPPY_MODELS): readonly [string, string] {
  const m = HAPPY_MODELS[which];
  return [kaggleFile(m.kaggleDataset, m.logicalPath), m.sameOriginFallback];
}

/** Compute lowercase hex SHA-256 digest via Web Crypto, or null if subtle crypto is unavailable. */
export async function sha256Hex(bytes: Uint8Array): Promise<string | null> {
  const subtle = globalThis.crypto?.subtle;
  if (!subtle || typeof subtle.digest !== "function") return null;
  const copy = new Uint8Array(bytes.byteLength);
  copy.set(bytes);
  const digest = await subtle.digest("SHA-256", copy.buffer);
  const view = new Uint8Array(digest);
  let hex = "";
  for (let i = 0; i < view.length; i++) {
    hex += view[i].toString(16).padStart(2, "0");
  }
  return hex;
}

/** Verify downloaded/cached bytes against an expected 64-hex SHA-256 when Web Crypto is available. */
export async function verifyBytesSha256(bytes: Uint8Array, expectedSha256?: string): Promise<boolean> {
  if (!expectedSha256) return true;
  const actual = await sha256Hex(bytes);
  if (actual === null) return true;
  return actual.toLowerCase() === expectedSha256.trim().toLowerCase();
}

/**
 * Decode a `data:` URL into a Blob purely in JavaScript without calling `fetch()`.
 * Production CSP `connect-src` does not allow `data:`, so `fetch(dataUrl)` would violate CSP.
 */
export function dataUrlToBlob(dataUrl: string): Blob | null {
  if (typeof dataUrl !== "string" || !dataUrl.startsWith("data:")) return null;
  const commaIdx = dataUrl.indexOf(",");
  if (commaIdx < 5) return null;
  const header = dataUrl.slice(5, commaIdx);
  const payload = dataUrl.slice(commaIdx + 1);
  const parts = header.split(";").map((p) => p.trim()).filter(Boolean);
  const isBase64 = parts.some((p) => p.toLowerCase() === "base64");
  const mime = parts[0] && !parts[0].includes("=") && parts[0].toLowerCase() !== "base64"
    ? parts[0]
    : "application/octet-stream";

  try {
    let bytes: Uint8Array;
    if (isBase64) {
      const cleaned = payload.replace(/\s+/g, "");
      if (cleaned.length === 0) return null;
      const bin = atob(cleaned);
      bytes = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) {
        bytes[i] = bin.charCodeAt(i);
      }
    } else {
      const decoded = decodeURIComponent(payload);
      bytes = new TextEncoder().encode(decoded);
    }
    if (bytes.byteLength === 0) return null;
    const copy = new Uint8Array(bytes.byteLength);
    copy.set(bytes);
    return new Blob([copy.buffer], { type: mime });
  } catch {
    return null;
  }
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

/**
 * Map raw classifier logits to a continuous 4-decimal float strictly in `(0, 100)`.
 * Uses the raw logit margin `m = z[happyIndex] - logsumexp(z[other])` before softmax saturation,
 * mapped via temperature-scaled float64 sigmoid `100 / (1 + exp(-m / T))` (default `T = 3.0`),
 * rounded to 4 decimal places and clamped to `[0.0001, 99.9999]` so `0` and `100` are impossible
 * and smiling faces separate cleanly without ties.
 */
export function happyScoreFromLogits(
  logits: ArrayLike<number>,
  happyIndex: number = HAPPY_CLASS_INDEX,
  temperature: number = HAPPY_LOGIT_TEMPERATURE,
): number {
  const n = logits.length;
  if (n < 2) throw new Error("happyScoreFromLogits: at least two logits required");
  if (happyIndex < 0 || happyIndex >= n) {
    throw new Error("happyScoreFromLogits: invalid class index");
  }
  if (!Number.isFinite(temperature) || temperature <= 0) {
    throw new Error("happyScoreFromLogits: temperature must be positive");
  }

  let otherMax = -Infinity;
  for (let i = 0; i < n; i++) {
    const v = Number(logits[i]);
    if (!Number.isFinite(v)) throw new Error("happyScoreFromLogits: non-finite logit");
    if (i !== happyIndex && v > otherMax) otherMax = v;
  }

  let sumExp = 0;
  for (let i = 0; i < n; i++) {
    if (i !== happyIndex) {
      sumExp += Math.exp(Number(logits[i]) - otherMax);
    }
  }
  if (!Number.isFinite(sumExp) || sumExp <= 0) {
    throw new Error("happyScoreFromLogits: degenerate logsumexp");
  }

  const logSumExpOther = otherMax + Math.log(sumExp);
  const margin = Number(logits[happyIndex]) - logSumExpOther;
  const x = margin / temperature;
  const raw = x >= 0 ? 100 / (1 + Math.exp(-x)) : (100 * Math.exp(x)) / (1 + Math.exp(x));
  if (!Number.isFinite(raw)) throw new Error("happyScoreFromLogits: non-finite score");
  const rounded = Math.round(raw * 10000) / 10000;
  return Math.max(HAPPY_SCORE_MIN, Math.min(HAPPY_SCORE_MAX, rounded));
}

/** Aspect-preserving top-left letterbox plan into YuNet's fixed 640x640 input canvas. */
export function computeLetterbox(
  srcW: number,
  srcH: number,
  target: number = YUNET_INPUT_SIZE,
): LetterboxPlan {
  if (srcW <= 0 || srcH <= 0 || target <= 0) {
    throw new Error("computeLetterbox: dimensions must be positive");
  }
  const scale = Math.min(target / srcW, target / srcH);
  return {
    scale,
    scaledW: Math.max(1, Math.round(srcW * scale)),
    scaledH: Math.max(1, Math.round(srcH * scale)),
    target,
  };
}

/** Convert RGBA canvas bytes [H, W, 4] to YuNet NCHW BGR float32 [1, 3, H, W] in [0..255]. */
export function rgbaToYunetBgrTensor(
  rgba: Uint8ClampedArray,
  width: number,
  height: number,
): Float32Array {
  const hw = width * height;
  if (rgba.length < hw * 4) throw new Error("rgbaToYunetBgrTensor: buffer too small");
  const out = new Float32Array(3 * hw);
  for (let i = 0; i < hw; i++) {
    const p = i * 4;
    out[i] = rgba[p + 2];          // B
    out[hw + i] = rgba[p + 1];     // G
    out[2 * hw + i] = rgba[p];     // R
  }
  return out;
}

function clamp01(v: number): number {
  return v <= 0 ? 0 : v >= 1 ? 1 : v;
}

function boxIou(a: FaceBox, b: FaceBox): number {
  const x1 = Math.max(a.x, b.x);
  const y1 = Math.max(a.y, b.y);
  const x2 = Math.min(a.x + a.w, b.x + b.w);
  const y2 = Math.min(a.y + a.h, b.y + b.h);
  const iw = Math.max(0, x2 - x1);
  const ih = Math.max(0, y2 - y1);
  const inter = iw * ih;
  if (inter <= 0) return 0;
  const union = a.w * a.h + b.w * b.h - inter;
  return union > 0 ? inter / union : 0;
}

/**
 * Decode YuNet 2023mar multi-stride outputs (`cls_{s}`, `obj_{s}`, `bbox_{s}`, `kps_{s}` for
 * strides 8, 16, 32) and apply greedy IoU NMS. Mirrors OpenCV `FaceDetectorYNImpl::postProcess`.
 */
export function decodeYunetOutputs(
  outputs: Record<string, TensorLike>,
  inputSize: number = YUNET_INPUT_SIZE,
  scoreThreshold: number = YUNET_SCORE_THRESHOLD,
  nmsThreshold: number = YUNET_NMS_THRESHOLD,
): FaceBox[] {
  const candidates: FaceBox[] = [];
  const strides = [8, 16, 32] as const;

  for (const stride of strides) {
    const cls = outputs[`cls_${stride}`]?.data;
    const obj = outputs[`obj_${stride}`]?.data;
    const bbox = outputs[`bbox_${stride}`]?.data;
    const kps = outputs[`kps_${stride}`]?.data;
    if (!cls || !obj || !bbox || !kps) continue;

    const cols = Math.floor(inputSize / stride);
    const rows = Math.floor(inputSize / stride);
    const anchors = rows * cols;

    for (let idx = 0; idx < anchors; idx++) {
      const cScore = clamp01(Number(cls[idx]));
      const oScore = clamp01(Number(obj[idx]));
      const score = Math.sqrt(cScore * oScore);
      if (!Number.isFinite(score) || score < scoreThreshold) continue;

      const row = Math.floor(idx / cols);
      const col = idx - row * cols;

      const bOff = idx * 4;
      const cx = (col + Number(bbox[bOff])) * stride;
      const cy = (row + Number(bbox[bOff + 1])) * stride;
      const w = Math.exp(Number(bbox[bOff + 2])) * stride;
      const h = Math.exp(Number(bbox[bOff + 3])) * stride;
      if (!Number.isFinite(w) || !Number.isFinite(h) || w <= 0 || h <= 0) continue;

      const kOff = idx * 10;
      const landmarks: [number, number, number, number, number, number, number, number, number, number] = [
        (col + Number(kps[kOff])) * stride,
        (row + Number(kps[kOff + 1])) * stride,
        (col + Number(kps[kOff + 2])) * stride,
        (row + Number(kps[kOff + 3])) * stride,
        (col + Number(kps[kOff + 4])) * stride,
        (row + Number(kps[kOff + 5])) * stride,
        (col + Number(kps[kOff + 6])) * stride,
        (row + Number(kps[kOff + 7])) * stride,
        (col + Number(kps[kOff + 8])) * stride,
        (row + Number(kps[kOff + 9])) * stride,
      ];

      candidates.push({
        x: cx - w / 2,
        y: cy - h / 2,
        w,
        h,
        score,
        landmarks,
      });
    }
  }

  candidates.sort((a, b) => b.score - a.score);
  const kept: FaceBox[] = [];
  for (const cand of candidates) {
    let suppressed = false;
    for (const prev of kept) {
      if (boxIou(cand, prev) > nmsThreshold) {
        suppressed = true;
        break;
      }
    }
    if (!suppressed) kept.push(cand);
  }
  return kept;
}

/**
 * Map a letterbox-space YuNet detection back into source image pixel coordinates.
 * Accepts separate `scaleX` and `scaleY` (defaults to `scaleX`) to eliminate rounding drift
 * between `Math.round(srcW * scale)` and `srcW * scale`.
 */
export function mapFaceToSource(
  box: FaceBox,
  scaleX: number,
  srcW: number,
  srcH: number,
  scaleY: number = scaleX,
): FaceBox {
  const invX = 1 / scaleX;
  const invY = 1 / scaleY;
  const x1 = Math.max(0, Math.min(srcW, box.x * invX));
  const y1 = Math.max(0, Math.min(srcH, box.y * invY));
  const x2 = Math.max(0, Math.min(srcW, (box.x + box.w) * invX));
  const y2 = Math.max(0, Math.min(srcH, (box.y + box.h) * invY));
  const lm = box.landmarks;
  return {
    x: x1,
    y: y1,
    w: Math.max(0, x2 - x1),
    h: Math.max(0, y2 - y1),
    score: box.score,
    landmarks: [
      lm[0] * invX, lm[1] * invY,
      lm[2] * invX, lm[3] * invY,
      lm[4] * invX, lm[5] * invY,
      lm[6] * invX, lm[7] * invY,
      lm[8] * invX, lm[9] * invY,
    ],
  };
}

/** Filter out faces smaller than `minFacePx` and select the largest valid face by area. */
export function filterAndSelectLargestFace(
  faces: readonly FaceBox[],
  minFacePx: number = MIN_FACE_PX,
): { validCount: number; largest: FaceBox | null } {
  let validCount = 0;
  let largest: FaceBox | null = null;
  let maxArea = -1;

  for (const f of faces) {
    if (f.w < minFacePx || f.h < minFacePx) continue;
    validCount += 1;
    const area = f.w * f.h;
    if (area > maxArea || (area === maxArea && largest && f.score > largest.score)) {
      maxArea = area;
      largest = f;
    }
  }
  return { validCount, largest };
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
    const rounded = Math.round(result.score * 10000) / 10000;
    return {
      score: Math.max(HAPPY_SCORE_MIN, Math.min(HAPPY_SCORE_MAX, rounded)),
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

// ── Lazy browser runtime (ONNX Runtime Web + Cache API) ───────────────────────

let ortPromise: Promise<OrtModule> | null = null;
let detectorSessionPromise: Promise<OrtSession> | null = null;
let classifierSessionPromise: Promise<OrtSession> | null = null;
let sessionBootTriggered = false;

async function loadOrt(): Promise<OrtModule> {
  if (!ortPromise) {
    ortPromise = (import("onnxruntime-web") as unknown as Promise<OrtModule>)
      .then((ort) => {
        ort.env.wasm.wasmPaths = ORT_WASM_PATHS;
        ort.env.wasm.numThreads = 1;
        ort.env.wasm.proxy = false;
        return ort;
      })
      .catch((err) => {
        ortPromise = null;
        throw err;
      });
  }
  return ortPromise;
}

async function fetchModelBytes(which: keyof typeof HAPPY_MODELS): Promise<Uint8Array> {
  const urls = happyModelUrls(which);
  const expectedSha256 = HAPPY_MODELS[which].sha256;
  const cache = typeof caches !== "undefined" ? await caches.open(MODEL_CACHE_NAME).catch(() => null) : null;

  if (cache) {
    for (const url of urls) {
      const hit = await cache.match(url).catch(() => undefined);
      if (hit && hit.ok) {
        const buf = await hit.arrayBuffer();
        if (buf.byteLength > 0) {
          const bytes = new Uint8Array(buf);
          if (await verifyBytesSha256(bytes, expectedSha256)) {
            return bytes;
          }
          await cache.delete(url).catch(() => {});
        }
      }
    }
  }

  let lastErr: unknown = null;
  for (const url of urls) {
    try {
      const isRelative = url.startsWith("/");
      const res = await fetch(url, {
        mode: isRelative ? "same-origin" : "cors",
        credentials: isRelative ? "same-origin" : "omit",
      });
      if (!res.ok) {
        lastErr = new Error(`Model fetch failed (${res.status}) for ${url}`);
        continue;
      }
      const buf = await res.arrayBuffer();
      if (buf.byteLength === 0) {
        lastErr = new Error(`Empty model response for ${url}`);
        continue;
      }
      const bytes = new Uint8Array(buf);
      if (!(await verifyBytesSha256(bytes, expectedSha256))) {
        lastErr = new Error(`SHA-256 mismatch for ${url}`);
        continue;
      }
      if (cache) {
        const copy = new Uint8Array(bytes.byteLength);
        copy.set(bytes);
        await cache.put(url, new Response(copy.buffer, { status: 200 })).catch(() => {
          /* cache quota or opaque storage error — non-fatal */
        });
      }
      return bytes;
    } catch (err) {
      lastErr = err;
    }
  }
  throw lastErr instanceof Error ? lastErr : new Error(`Failed to fetch ${which} model`);
}

async function getSession(which: keyof typeof HAPPY_MODELS): Promise<OrtSession> {
  const existing = which === "detector" ? detectorSessionPromise : classifierSessionPromise;
  if (existing) return existing;

  const created = (async () => {
    const [ort, bytes] = await Promise.all([loadOrt(), fetchModelBytes(which)]);
    return ort.InferenceSession.create(bytes, { executionProviders: ["wasm"] });
  })().catch((err) => {
    if (which === "detector") detectorSessionPromise = null;
    else classifierSessionPromise = null;
    throw err;
  });

  if (which === "detector") detectorSessionPromise = created;
  else classifierSessionPromise = created;
  return created;
}

type DecodedDrawable = {
  source: CanvasImageSource;
  width: number;
  height: number;
  cleanup: () => void;
};

async function decodeImage(input: HappyImageInput): Promise<DecodedDrawable> {
  if (typeof ImageBitmap !== "undefined" && input instanceof ImageBitmap) {
    if (input.width <= 0 || input.height <= 0) throw new Error("Empty ImageBitmap");
    return { source: input, width: input.width, height: input.height, cleanup: () => {} };
  }
  if (typeof HTMLImageElement !== "undefined" && input instanceof HTMLImageElement) {
    if (!input.complete || input.naturalWidth === 0) {
      await input.decode();
    }
    const width = input.naturalWidth || input.width;
    const height = input.naturalHeight || input.height;
    if (width <= 0 || height <= 0) throw new Error("Empty HTMLImageElement");
    return { source: input, width, height, cleanup: () => {} };
  }
  if (typeof Blob !== "undefined" && input instanceof Blob) {
    if (typeof createImageBitmap === "function") {
      try {
        let bmp: ImageBitmap;
        try {
          bmp = await createImageBitmap(input, { imageOrientation: "from-image" });
        } catch {
          bmp = await createImageBitmap(input);
        }
        if (bmp.width > 0 && bmp.height > 0) {
          return { source: bmp, width: bmp.width, height: bmp.height, cleanup: () => bmp.close() };
        }
        bmp.close();
      } catch {
        /* fall through to HTMLImageElement decode */
      }
    }
    const url = URL.createObjectURL(input);
    try {
      const img = await new Promise<HTMLImageElement>((resolve, reject) => {
        const el = new Image();
        el.onload = () => resolve(el);
        el.onerror = () => reject(new Error("Image blob decode failed"));
        el.src = url;
      });
      const width = img.naturalWidth || img.width;
      const height = img.naturalHeight || img.height;
      if (width <= 0 || height <= 0) {
        URL.revokeObjectURL(url);
        throw new Error("Empty decoded image blob");
      }
      return { source: img, width, height, cleanup: () => URL.revokeObjectURL(url) };
    } catch (err) {
      URL.revokeObjectURL(url);
      throw err;
    }
  }
  throw new Error("Unsupported image input");
}

function makeCanvas(width: number, height: number): HTMLCanvasElement {
  const canvas = document.createElement("canvas");
  canvas.width = width;
  canvas.height = height;
  return canvas;
}

async function runBrowserInference(input: HappyImageInput): Promise<HappyScoreResult> {
  const decoded = await decodeImage(input);
  try {
    const plan = computeLetterbox(decoded.width, decoded.height, YUNET_INPUT_SIZE);
    const detCanvas = makeCanvas(plan.target, plan.target);
    const detCtx = detCanvas.getContext("2d", { willReadFrequently: true });
    if (!detCtx) throw new Error("2D canvas context unavailable");
    detCtx.fillStyle = "#000";
    detCtx.fillRect(0, 0, plan.target, plan.target);
    detCtx.drawImage(decoded.source, 0, 0, plan.scaledW, plan.scaledH);
    const detRgba = detCtx.getImageData(0, 0, plan.target, plan.target).data;
    const detTensorData = rgbaToYunetBgrTensor(detRgba, plan.target, plan.target);

    const [ort, detSession] = await Promise.all([loadOrt(), getSession("detector")]);
    const detInputName = detSession.inputNames[0] || "input";
    const detTensor = new ort.Tensor("float32", detTensorData, [1, 3, plan.target, plan.target]);
    const detOutputs = await detSession.run({ [detInputName]: detTensor });

    const letterboxFaces = decodeYunetOutputs(detOutputs, plan.target, YUNET_SCORE_THRESHOLD, YUNET_NMS_THRESHOLD);
    const scaleX = plan.scaledW / decoded.width;
    const scaleY = plan.scaledH / decoded.height;
    const sourceFaces = letterboxFaces.map((f) => mapFaceToSource(f, scaleX, decoded.width, decoded.height, scaleY));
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

    const clsSession = await getSession("classifier");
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

function dispatchHappyUpdated(payload: HappySavePayload): void {
  if (typeof window === "undefined" || typeof CustomEvent === "undefined") return;
  try {
    window.dispatchEvent(
      new CustomEvent(HAPPY_UPDATED_EVENT, {
        detail: { score: payload.score, status: payload.status },
      }),
    );
  } catch {
    /* non-fatal */
  }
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
      const ok = await postHappyPayload(payload).catch(() => false);
      if (ok) {
        dispatchHappyUpdated(payload);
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
