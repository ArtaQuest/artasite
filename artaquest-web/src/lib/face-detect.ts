/**
 * Shared client-side YuNet face detection module (issue #368).
 *
 * Reuses a single lazy-loaded ONNX Runtime Web (WASM) runtime and cached YuNet
 * (`face_detection_yunet_2023mar.onnx`, MIT, OpenCV Zoo) session across happy-score,
 * auto-crop, and face-embedding features.
 *
 * Supports 2-stage coarse-to-fine detection for small faces (`max(bw, bh) < 0.35 * min(w, h)`):
 * when a stage-1 detection is small relative to the image (e.g. a full-body photo), a zoomed
 * crop around the coarse face box is re-evaluated through the same cached YuNet session and
 * mapped back to full-image pixel coordinates for sub-pixel eye/landmark accuracy.
 *
 * Landmark order (OpenCV YuNet 5-point convention, verified):
 *   [right_eye_x, right_eye_y, left_eye_x, left_eye_y, nose_x, nose_y,
 *    right_mouth_x, right_mouth_y, left_mouth_x, left_mouth_y]
 * where landmark 0 is the person's anatomical right eye (viewer's left on un-mirrored photos).
 *
 * Orientation note: YuNet (`face_detection_yunet_2023mar.onnx`) is trained primarily on upright
 * and moderately tilted faces (roughly ±45° in-plane roll). Severely sideways or upside-down
 * photos (`±90°` / `180°`) may miss detection unless the browser applies EXIF orientation first
 * (which `createImageBitmap` and modern `<img>` decoding handle automatically).
 *
 * Weights are fetched from the platform's public Kaggle dataset (`artafather/aq-models`) with a
 * same-origin `/wp-content/uploads/aq-models/` fallback, verified against pinned SHA-256 digests
 * via Web Crypto (`crypto.subtle.digest`), and cached via the browser Cache API.
 * Zero runtime requests to huggingface.co.
 */

import { kaggleFile } from "./model-host.ts";

export const YUNET_MODEL = {
  id: "face_detection_yunet_2023mar",
  logicalPath: "happy/face_detection_yunet_2023mar.onnx",
  kaggleDataset: "aq-models",
  sameOriginFallback: "/wp-content/uploads/aq-models/happy/face_detection_yunet_2023mar.onnx",
  license: "MIT",
  sizeBytes: 232589,
  sha256: "8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4",
  sourceUrl: "https://github.com/opencv/opencv_zoo/tree/main/models/face_detection_yunet",
} as const;

export const YUNET_INPUT_SIZE = 640;
export const YUNET_SCORE_THRESHOLD = 0.6;
export const YUNET_NMS_THRESHOLD = 0.3;
export const MIN_FACE_PX = 20;
/** Trigger 2nd-stage zoomed YuNet refinement when max(bw, bh) < 0.35 * min(srcW, srcH). */
export const SMALL_FACE_REFINE_RATIO = 0.35;
/** Padding fraction on each side of max(bw, bh) for the 2nd-stage zoomed refinement crop. */
export const REFINEMENT_PAD_FACTOR = 0.8;
const MAX_REFINED_FACES = 8;

export const MODEL_CACHE_NAME = "aq-happy-models-v1";
const ORT_WASM_PATHS =
  "https://cdn.jsdelivr.net/npm/onnxruntime-web@1.22.0-dev.20250409-89f8206ba4/dist/";

export type DetectedFace = {
  x: number;
  y: number;
  w: number;
  h: number;
  score: number;
  /**
   * OpenCV YuNet 5-point landmark order:
   * [rightEyeX, rightEyeY, leftEyeX, leftEyeY, noseX, noseY, rightMouthX, rightMouthY, leftMouthX, leftMouthY]
   * Landmark 0 is the person's anatomical right eye (viewer's left on un-mirrored photos).
   */
  landmarks: readonly [number, number, number, number, number, number, number, number, number, number];
};

/** Backwards-compatible alias used by happy-score.ts. */
export type FaceBox = DetectedFace;

export type FaceImageInput = Blob | HTMLImageElement | ImageBitmap;

export type DetectFacesOptions = {
  /** Enable 2-stage coarse-to-fine YuNet refinement for small faces (< 35% of image min dim). Default: true. */
  refine?: boolean;
};

export type LetterboxPlan = {
  scale: number;
  scaledW: number;
  scaledH: number;
  target: number;
};

export type RefinementCrop = {
  x: number;
  y: number;
  w: number;
  h: number;
};

export type TensorLike = {
  data: ArrayLike<number>;
  dims?: readonly number[];
};

export type OrtTensor = {
  data: Float32Array | number[];
  dims: readonly number[];
};

export type OrtSession = {
  inputNames: readonly string[];
  outputNames: readonly string[];
  run: (feeds: Record<string, OrtTensor>) => Promise<Record<string, OrtTensor>>;
};

export type OrtModule = {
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

export type DecodedDrawable = {
  source: CanvasImageSource;
  width: number;
  height: number;
  cleanup: () => void;
};

/** Ordered candidate URLs for YuNet weights: public Kaggle dataset first, same-origin fallback second. */
export function yunetModelUrls(): readonly [string, string] {
  return [kaggleFile(YUNET_MODEL.kaggleDataset, YUNET_MODEL.logicalPath), YUNET_MODEL.sameOriginFallback];
}

/**
 * Compute lowercase hex SHA-256 digest of a byte array using Web Crypto (`crypto.subtle.digest`).
 * Copies into a fresh ArrayBuffer so strict TypeScript `BufferSource` checks pass cleanly.
 */
export async function sha256Hex(bytes: Uint8Array): Promise<string> {
  if (typeof crypto === "undefined" || !crypto.subtle) {
    throw new Error("Web Crypto subtle.digest unavailable for SHA-256 verification");
  }
  const copy = new Uint8Array(bytes.byteLength);
  copy.set(bytes);
  const digest = await crypto.subtle.digest("SHA-256", copy.buffer);
  const hashBytes = new Uint8Array(digest);
  let hex = "";
  for (let i = 0; i < hashBytes.length; i++) {
    hex += hashBytes[i].toString(16).padStart(2, "0");
  }
  return hex;
}

/** Verify model bytes against an expected 64-hex SHA-256 digest; throws on mismatch. */
export async function verifyBytesSha256(
  bytes: Uint8Array,
  expectedSha256: string | undefined,
  label: string,
): Promise<void> {
  if (!expectedSha256) return;
  const actual = await sha256Hex(bytes);
  if (actual !== expectedSha256.toLowerCase()) {
    throw new Error(
      `${label} SHA-256 mismatch: expected ${expectedSha256.toLowerCase()}, got ${actual}`,
    );
  }
}

/**
 * Decode a base64 `data:` URL into a Blob purely in JS (`atob` -> `Uint8Array` -> `Blob`)
 * without calling `fetch(dataUrl)`, which violates production CSP `connect-src`.
 */
export function dataUrlToBlob(dataUrl: string): Blob | null {
  try {
    const comma = dataUrl.indexOf(",");
    if (!dataUrl.startsWith("data:") || comma < 5) return null;
    const header = dataUrl.slice(5, comma);
    if (!header.includes(";base64")) return null;
    const mime = header.split(";")[0] || "application/octet-stream";
    const base64 = dataUrl.slice(comma + 1).replace(/\s+/g, "");
    if (!base64) return null;
    const binary = atob(base64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) {
      bytes[i] = binary.charCodeAt(i);
    }
    if (bytes.byteLength === 0) return null;
    return new Blob([bytes], { type: mime });
  } catch {
    return null;
  }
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

export function faceBoxIou(a: DetectedFace, b: DetectedFace): number {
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
): DetectedFace[] {
  const candidates: DetectedFace[] = [];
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
  const kept: DetectedFace[] = [];
  for (const cand of candidates) {
    let suppressed = false;
    for (const prev of kept) {
      if (faceBoxIou(cand, prev) > nmsThreshold) {
        suppressed = true;
        break;
      }
    }
    if (!suppressed) kept.push(cand);
  }
  return kept;
}

/** Map a letterbox-space YuNet detection back into source image pixel coordinates. */
export function mapFaceToSource(
  box: DetectedFace,
  scale: number,
  srcW: number,
  srcH: number,
): DetectedFace {
  const inv = 1 / scale;
  const x1 = Math.max(0, Math.min(srcW, box.x * inv));
  const y1 = Math.max(0, Math.min(srcH, box.y * inv));
  const x2 = Math.max(0, Math.min(srcW, (box.x + box.w) * inv));
  const y2 = Math.max(0, Math.min(srcH, (box.y + box.h) * inv));
  const lm = box.landmarks;
  return {
    x: x1,
    y: y1,
    w: Math.max(0, x2 - x1),
    h: Math.max(0, y2 - y1),
    score: box.score,
    landmarks: [
      lm[0] * inv, lm[1] * inv,
      lm[2] * inv, lm[3] * inv,
      lm[4] * inv, lm[5] * inv,
      lm[6] * inv, lm[7] * inv,
      lm[8] * inv, lm[9] * inv,
    ],
  };
}

/** Filter out faces smaller than `minFacePx` and select the largest valid face by area. */
export function filterAndSelectLargestFace(
  faces: readonly DetectedFace[],
  minFacePx: number = MIN_FACE_PX,
): { validCount: number; largest: DetectedFace | null } {
  let validCount = 0;
  let largest: DetectedFace | null = null;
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
 * Determine whether a coarse stage-1 detection should undergo 2nd-stage zoomed YuNet refinement.
 * Triggers when `max(bw, bh) < ratio * min(srcW, srcH)` (default 0.35).
 */
export function shouldRefineFace(
  face: DetectedFace,
  srcW: number,
  srcH: number,
  ratio: number = SMALL_FACE_REFINE_RATIO,
): boolean {
  if (srcW <= 0 || srcH <= 0 || face.w <= 0 || face.h <= 0) return false;
  return Math.max(face.w, face.h) < ratio * Math.min(srcW, srcH);
}

/**
 * Compute a clamped integer-pixel square-ish crop around a coarse face detection for 2nd-stage
 * zoomed YuNet refinement.
 */
export function computeRefinementCrop(
  face: DetectedFace,
  srcW: number,
  srcH: number,
  padFactor: number = REFINEMENT_PAD_FACTOR,
): RefinementCrop {
  if (srcW <= 0 || srcH <= 0) {
    throw new Error("computeRefinementCrop: source dimensions must be positive");
  }
  const cx = face.x + face.w / 2;
  const cy = face.y + face.h / 2;
  const side = Math.max(1, Math.max(face.w, face.h) * (1 + 2 * padFactor));
  const half = side / 2;
  const x1 = Math.max(0, Math.floor(cx - half));
  const y1 = Math.max(0, Math.floor(cy - half));
  const x2 = Math.min(srcW, Math.ceil(cx + half));
  const y2 = Math.min(srcH, Math.ceil(cy + half));
  return {
    x: x1,
    y: y1,
    w: Math.max(1, x2 - x1),
    h: Math.max(1, y2 - y1),
  };
}

/** Map a 2nd-stage refined detection from crop-local pixel space back into full-image coordinates. */
export function mapRefinedFaceToSource(
  refinedInCrop: DetectedFace,
  crop: RefinementCrop,
  srcW: number,
  srcH: number,
): DetectedFace {
  const x1 = Math.max(0, Math.min(srcW, crop.x + refinedInCrop.x));
  const y1 = Math.max(0, Math.min(srcH, crop.y + refinedInCrop.y));
  const x2 = Math.max(0, Math.min(srcW, crop.x + refinedInCrop.x + refinedInCrop.w));
  const y2 = Math.max(0, Math.min(srcH, crop.y + refinedInCrop.y + refinedInCrop.h));
  const lm = refinedInCrop.landmarks;
  return {
    x: x1,
    y: y1,
    w: Math.max(0, x2 - x1),
    h: Math.max(0, y2 - y1),
    score: refinedInCrop.score,
    landmarks: [
      crop.x + lm[0], crop.y + lm[1],
      crop.x + lm[2], crop.y + lm[3],
      crop.x + lm[4], crop.y + lm[5],
      crop.x + lm[6], crop.y + lm[7],
      crop.x + lm[8], crop.y + lm[9],
    ],
  };
}

/** Select the stage-2 refined detection that best corresponds to the stage-1 coarse face box. */
export function pickRefinedMatch(
  coarse: DetectedFace,
  candidatesInSource: readonly DetectedFace[],
): DetectedFace | null {
  let best: DetectedFace | null = null;
  let bestIou = -1;

  for (const cand of candidatesInSource) {
    const iou = faceBoxIou(coarse, cand);
    if (iou > bestIou || (iou === bestIou && best && cand.score > best.score)) {
      bestIou = iou;
      best = cand;
    }
  }
  if (!best) return null;
  if (bestIou >= 0.2) return best;

  const bcx = best.x + best.w / 2;
  const bcy = best.y + best.h / 2;
  const centerInside =
    bcx >= coarse.x && bcx <= coarse.x + coarse.w && bcy >= coarse.y && bcy <= coarse.y + coarse.h;
  if (centerInside && bestIou >= 0.05) return best;

  return null;
}

// ── Shared lazy ONNX Runtime Web + Cache API + YuNet session ──────────────────

let ortPromise: Promise<OrtModule> | null = null;
let yunetSessionPromise: Promise<OrtSession> | null = null;

/** Lazy-load ONNX Runtime Web (WASM) once per page; never enters the initial entry bundle. */
export async function loadOrt(): Promise<OrtModule> {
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

/**
 * Fetch an ONNX model binary from Cache API or ordered candidate URLs (Kaggle -> same-origin),
 * verifying SHA-256 via Web Crypto before caching and evicting any corrupted cache hits.
 */
export async function fetchCachedModelBytes(
  urls: readonly string[],
  label: string,
  expectedSha256?: string,
): Promise<Uint8Array> {
  const cache = typeof caches !== "undefined" ? await caches.open(MODEL_CACHE_NAME).catch(() => null) : null;

  if (cache) {
    for (const url of urls) {
      const hit = await cache.match(url).catch(() => undefined);
      if (hit && hit.ok) {
        const buf = await hit.arrayBuffer();
        if (buf.byteLength > 0) {
          const bytes = new Uint8Array(buf);
          try {
            await verifyBytesSha256(bytes, expectedSha256, label);
            return bytes;
          } catch {
            await cache.delete(url).catch(() => {
              /* non-fatal cache eviction failure */
            });
          }
        }
      }
    }
  }

  let lastErr: unknown = null;
  for (const url of urls) {
    try {
      const isRelativeSameOrigin = url.startsWith("/");
      const res = await fetch(
        url,
        isRelativeSameOrigin
          ? { mode: "same-origin", credentials: "same-origin" }
          : { mode: "cors", credentials: "omit" },
      );
      if (!res.ok) {
        lastErr = new Error(`Model fetch failed (${res.status}) for ${url}`);
        continue;
      }
      const resClone = cache ? res.clone() : null;
      const buf = await res.arrayBuffer();
      if (buf.byteLength === 0) {
        lastErr = new Error(`Empty model response for ${url}`);
        continue;
      }
      const bytes = new Uint8Array(buf);
      await verifyBytesSha256(bytes, expectedSha256, label);
      if (cache && resClone) {
        await cache.put(url, resClone).catch(() => {
          /* cache quota or opaque storage error — non-fatal */
        });
      }
      return bytes;
    } catch (err) {
      lastErr = err;
    }
  }
  throw lastErr instanceof Error ? lastErr : new Error(`Failed to fetch ${label} model`);
}

/** Get or create the single shared cached YuNet ONNX inference session. */
export async function getYunetSession(): Promise<OrtSession> {
  if (yunetSessionPromise) return yunetSessionPromise;

  yunetSessionPromise = (async () => {
    const [ort, bytes] = await Promise.all([
      loadOrt(),
      fetchCachedModelBytes(yunetModelUrls(), "YuNet detector", YUNET_MODEL.sha256),
    ]);
    return ort.InferenceSession.create(bytes, { executionProviders: ["wasm"] });
  })().catch((err) => {
    yunetSessionPromise = null;
    throw err;
  });

  return yunetSessionPromise;
}

export async function decodeImage(input: FaceImageInput): Promise<DecodedDrawable> {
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
        const bmp = await createImageBitmap(input);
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

export function makeCanvas(width: number, height: number): HTMLCanvasElement {
  const canvas = document.createElement("canvas");
  canvas.width = width;
  canvas.height = height;
  return canvas;
}

async function runYunetPass(
  ort: OrtModule,
  detSession: OrtSession,
  detCtx: CanvasRenderingContext2D,
  source: CanvasImageSource,
  sx: number,
  sy: number,
  sw: number,
  sh: number,
): Promise<DetectedFace[]> {
  const plan = computeLetterbox(sw, sh, YUNET_INPUT_SIZE);
  detCtx.fillStyle = "#000";
  detCtx.fillRect(0, 0, plan.target, plan.target);
  detCtx.drawImage(source, sx, sy, sw, sh, 0, 0, plan.scaledW, plan.scaledH);
  const rgba = detCtx.getImageData(0, 0, plan.target, plan.target).data;
  const tensorData = rgbaToYunetBgrTensor(rgba, plan.target, plan.target);

  const inputName = detSession.inputNames[0] || "input";
  const tensor = new ort.Tensor("float32", tensorData, [1, 3, plan.target, plan.target]);
  const outputs = await detSession.run({ [inputName]: tensor });
  const letterboxFaces = decodeYunetOutputs(outputs, plan.target, YUNET_SCORE_THRESHOLD, YUNET_NMS_THRESHOLD);
  return letterboxFaces.map((f) => mapFaceToSource(f, plan.scale, sw, sh));
}

/**
 * Run YuNet face detection on an already-decoded drawable, optionally applying 2-stage
 * coarse-to-fine refinement for small faces (`max(bw, bh) < 0.35 * min(w, h)`).
 */
export async function detectFacesInDrawable(
  decoded: DecodedDrawable,
  opts?: DetectFacesOptions,
): Promise<DetectedFace[]> {
  const refine = opts?.refine !== false;
  const detCanvas = makeCanvas(YUNET_INPUT_SIZE, YUNET_INPUT_SIZE);
  const detCtx = detCanvas.getContext("2d", { willReadFrequently: true });
  if (!detCtx) throw new Error("2D canvas context unavailable");

  const [ort, detSession] = await Promise.all([loadOrt(), getYunetSession()]);
  const coarseFaces = await runYunetPass(
    ort,
    detSession,
    detCtx,
    decoded.source,
    0,
    0,
    decoded.width,
    decoded.height,
  );

  if (!refine || coarseFaces.length === 0) return coarseFaces;

  const refined: DetectedFace[] = [];
  let refineCount = 0;
  for (const face of coarseFaces) {
    if (refineCount < MAX_REFINED_FACES && shouldRefineFace(face, decoded.width, decoded.height)) {
      refineCount += 1;
      try {
        const crop = computeRefinementCrop(face, decoded.width, decoded.height);
        if (crop.w >= 2 && crop.h >= 2) {
          const inCrop = await runYunetPass(
            ort,
            detSession,
            detCtx,
            decoded.source,
            crop.x,
            crop.y,
            crop.w,
            crop.h,
          );
          const inSource = inCrop.map((c) => mapRefinedFaceToSource(c, crop, decoded.width, decoded.height));
          const match = pickRefinedMatch(face, inSource);
          refined.push(match ?? face);
          continue;
        }
      } catch {
        /* keep coarse detection if stage-2 pass fails */
      }
    }
    refined.push(face);
  }
  return refined;
}

/**
 * Detect faces on an image using the shared cached YuNet ONNX session.
 * When `opts.refine` is true (default), small faces (`max(bw, bh) < 0.35 * min(w, h)`) receive a
 * 2nd-stage zoomed YuNet pass for sub-pixel landmark accuracy.
 */
export async function detectFaces(
  image: FaceImageInput,
  opts?: DetectFacesOptions,
): Promise<DetectedFace[]> {
  const decoded = await decodeImage(image);
  try {
    return await detectFacesInDrawable(decoded, opts);
  } finally {
    decoded.cleanup();
  }
}
