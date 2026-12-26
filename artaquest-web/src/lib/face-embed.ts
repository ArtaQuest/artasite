/**
 * On-device face embedding module using OpenCV SFace (issue #368).
 *
 * Runs 100% client-side in the browser via lazy-loaded ONNX Runtime Web (WASM):
 *   1. Face detection: shared 2-stage YuNet (`face-detect.ts`, MIT, OpenCV Zoo)
 *   2. Largest-face selection (>= 20px) + 5-point Umeyama similarity alignment onto 112x112 SFace template
 *   3. Face recognition: OpenCV SFace (`face_recognition_sface_2021dec.onnx`, Apache-2.0, MobileFaceNet, 128-d)
 *   4. L2-normalized 128-d Float32Array embedding + safe `cosineSimilarity()` with `FACE_MATCH_THRESHOLD = 0.363`
 *
 * Weights are fetched from the platform's public Kaggle dataset (`artafather/aq-models`) with a
 * same-origin `/wp-content/uploads/aq-models/` fallback and cached via the browser Cache API.
 * Zero runtime requests to huggingface.co.
 */

import { kaggleFile } from "./model-host.ts";
import {
  MIN_FACE_PX,
  decodeImage,
  detectFacesInDrawable,
  fetchCachedModelBytes,
  filterAndSelectLargestFace,
  loadOrt,
  makeCanvas,
  type DetectedFace,
  type FaceImageInput,
  type OrtSession,
} from "./face-detect.ts";

export const FACE_EMBED_MODEL_ID = "yunet-2023mar+sface-2021dec";
/** OpenCV SFace default same-person cosine similarity threshold. */
export const FACE_MATCH_THRESHOLD = 0.363;
export const SFACE_INPUT_SIZE = 112;
export const SFACE_EMBEDDING_DIM = 128;

/**
 * Standard 5-point 112x112 SFace / ArcFace alignment template in OpenCV YuNet landmark order:
 * [right_eye, left_eye, nose, right_mouth, left_mouth].
 */
export const SFACE_TEMPLATE: readonly (readonly [number, number])[] = [
  [38.2946, 51.6963],
  [73.5318, 51.5014],
  [56.0252, 71.7366],
  [41.5493, 92.3655],
  [70.7299, 92.2041],
] as const;

export const SFACE_MODEL = {
  id: "face_recognition_sface_2021dec",
  logicalPath: "happy/face_recognition_sface_2021dec.onnx",
  kaggleDataset: "aq-models",
  sameOriginFallback: "/wp-content/uploads/aq-models/happy/face_recognition_sface_2021dec.onnx",
  license: "Apache-2.0",
  sizeBytes: 38696353,
  sha256: "0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79",
  sourceUrl: "https://github.com/opencv/opencv_zoo/tree/main/models/face_recognition_sface",
} as const;

const SESSION_FLAG_KEY = "aq_face_print_checked_v1";
const API_BASE = "/wp-json/aq/v1";

export type Point2D = readonly [number, number];

/**
 * 2D proper similarity transform (uniform scale + rotation + translation, no reflection):
 *   x' = a * x - b * y + tx
 *   y' = b * x + a * y + ty
 * Maps directly to HTML5 Canvas `ctx.setTransform(a, b, -b, a, tx, ty)`.
 */
export type SimilarityTransform = {
  a: number;
  b: number;
  tx: number;
  ty: number;
  scale: number;
  angleRad: number;
};

export type FaceEmbedResult = {
  status: "ok" | "no_face" | "error";
  embedding: Float32Array | null;
  faces: number;
  model: string;
};

export type FacePrintSavePayload = {
  embedding: number[];
  model: string;
  avatar: string;
};

/** Injectable execution seams for deterministic unit tests without a browser DOM/WASM runtime. */
export type FaceEmbedRunner = {
  detect: (input: FaceImageInput) => Promise<readonly DetectedFace[]>;
  embed: (input: FaceImageInput, face: DetectedFace, transform: SimilarityTransform) => Promise<ArrayLike<number>>;
};

export type ComputeOwnFacePrintOptions = {
  avatar?: string;
  image?: FaceImageInput;
  imageDataUrl?: string;
  force?: boolean;
};

/** Ordered candidate URLs for SFace weights: public Kaggle dataset first, same-origin fallback second. */
export function sfaceModelUrls(): readonly [string, string] {
  return [kaggleFile(SFACE_MODEL.kaggleDataset, SFACE_MODEL.logicalPath), SFACE_MODEL.sameOriginFallback];
}

/** Extract the 5 (x, y) landmark pairs from a YuNet DetectedFace. */
export function landmarksToPoints(
  landmarks: DetectedFace["landmarks"],
): [Point2D, Point2D, Point2D, Point2D, Point2D] {
  return [
    [landmarks[0], landmarks[1]],
    [landmarks[2], landmarks[3]],
    [landmarks[4], landmarks[5]],
    [landmarks[6], landmarks[7]],
    [landmarks[8], landmarks[9]],
  ];
}

/**
 * Estimate the optimal 2D Umeyama similarity transform (uniform scale, rotation, translation,
 * det > 0 / no reflection) mapping `src` landmarks onto `dst` template points.
 */
export function estimateUmeyamaSimilarity(
  src: readonly Point2D[],
  dst: readonly Point2D[] = SFACE_TEMPLATE,
): SimilarityTransform {
  const n = src.length;
  if (n < 2 || n !== dst.length) {
    throw new Error("estimateUmeyamaSimilarity: requires >= 2 matching point pairs");
  }

  let mx = 0;
  let my = 0;
  let mu = 0;
  let mv = 0;
  for (let i = 0; i < n; i++) {
    const [x, y] = src[i];
    const [u, v] = dst[i];
    if (!Number.isFinite(x) || !Number.isFinite(y) || !Number.isFinite(u) || !Number.isFinite(v)) {
      throw new Error("estimateUmeyamaSimilarity: non-finite landmark coordinate");
    }
    mx += x;
    my += y;
    mu += u;
    mv += v;
  }
  mx /= n;
  my /= n;
  mu /= n;
  mv /= n;

  let varSrc = 0;
  let numA = 0;
  let numB = 0;
  for (let i = 0; i < n; i++) {
    const dx = src[i][0] - mx;
    const dy = src[i][1] - my;
    const du = dst[i][0] - mu;
    const dv = dst[i][1] - mv;
    varSrc += dx * dx + dy * dy;
    numA += dx * du + dy * dv;
    numB += dx * dv - dy * du;
  }

  if (!Number.isFinite(varSrc) || varSrc <= 1e-12) {
    throw new Error("estimateUmeyamaSimilarity: degenerate source landmarks");
  }

  const a = numA / varSrc;
  const b = numB / varSrc;
  const scale = Math.hypot(a, b);
  if (!Number.isFinite(scale) || scale <= 1e-9) {
    throw new Error("estimateUmeyamaSimilarity: degenerate transform scale");
  }
  const tx = mu - (a * mx - b * my);
  const ty = mv - (b * mx + a * my);

  return {
    a,
    b,
    tx,
    ty,
    scale,
    angleRad: Math.atan2(b, a),
  };
}

/** Apply a 2D similarity transform to a single point (x, y). */
export function applySimilarityTransform(
  m: SimilarityTransform,
  x: number,
  y: number,
): [number, number] {
  return [m.a * x - m.b * y + m.tx, m.b * x + m.a * y + m.ty];
}

/**
 * Convert an aligned 112x112 RGBA canvas buffer to SFace's NCHW RGB float32 tensor [1, 3, 112, 112]
 * in [0..255], matching OpenCV `FaceRecognizerSFImpl::feature` (`blobFromImage` with scale=1,
 * mean=(0,0,0), swapRB=true, crop=false).
 */
export function rgbaToSfaceRgbTensor(
  rgba: Uint8ClampedArray,
  size: number = SFACE_INPUT_SIZE,
): Float32Array {
  const hw = size * size;
  if (rgba.length < hw * 4) throw new Error("rgbaToSfaceRgbTensor: buffer too small");
  const out = new Float32Array(3 * hw);
  for (let i = 0; i < hw; i++) {
    const p = i * 4;
    out[i] = rgba[p];              // R
    out[hw + i] = rgba[p + 1];     // G
    out[2 * hw + i] = rgba[p + 2]; // B
  }
  return out;
}

/** L2-normalize a numeric vector into a unit-length Float32Array. Throws on empty/zero/non-finite input. */
export function l2Normalize(vec: ArrayLike<number>): Float32Array {
  const n = vec.length;
  if (n === 0) throw new Error("l2Normalize: empty vector");
  let sumSq = 0;
  for (let i = 0; i < n; i++) {
    const v = Number(vec[i]);
    if (!Number.isFinite(v)) throw new Error("l2Normalize: non-finite element");
    sumSq += v * v;
  }
  const norm = Math.sqrt(sumSq);
  if (!Number.isFinite(norm) || norm <= 0) throw new Error("l2Normalize: zero-norm vector");
  const out = new Float32Array(n);
  for (let i = 0; i < n; i++) {
    out[i] = Number(vec[i]) / norm;
  }
  return out;
}

/**
 * Compute cosine similarity between two numeric vectors, safely returning 0 for empty,
 * mismatched-length, zero-norm, or non-finite inputs. Clamped to [-1, 1].
 */
export function cosineSimilarity(a: ArrayLike<number>, b: ArrayLike<number>): number {
  const n = a.length;
  if (n === 0 || n !== b.length) return 0;
  let dot = 0;
  let normA = 0;
  let normB = 0;
  for (let i = 0; i < n; i++) {
    const av = Number(a[i]);
    const bv = Number(b[i]);
    if (!Number.isFinite(av) || !Number.isFinite(bv)) return 0;
    dot += av * bv;
    normA += av * av;
    normB += bv * bv;
  }
  const denom = Math.sqrt(normA) * Math.sqrt(normB);
  if (!Number.isFinite(denom) || denom <= 0) return 0;
  const cos = dot / denom;
  return cos > 1 ? 1 : cos < -1 ? -1 : cos;
}

/** Decide whether a signed-in member's profile should have its face print computed on session boot. */
export function shouldComputeFacePrint(
  profile: {
    avatar?: string | null;
    face_print_opt_out?: boolean | number | null;
    face_print_status?: string | null;
    face_print_avatar?: string | null;
  } | null | undefined,
): boolean {
  if (!profile) return false;
  const avatar = (profile.avatar || "").trim();
  if (!avatar) return false;
  if (
    profile.face_print_opt_out === true ||
    profile.face_print_opt_out === 1 ||
    (profile.face_print_status || "").trim() === "opted_out"
  ) {
    return false;
  }
  if ((profile.face_print_avatar || "").trim() === avatar) {
    return false;
  }
  return true;
}

/** Build the POST /wp-json/aq/v1/profile/face-print payload, or null if result cannot be saved. */
export function buildFacePrintSavePayload(
  result: FaceEmbedResult,
  avatar: string,
): FacePrintSavePayload | null {
  const cleanAvatar = avatar.trim();
  if (!cleanAvatar || result.status !== "ok" || !result.embedding) return null;
  if (result.embedding.length !== SFACE_EMBEDDING_DIM) return null;
  try {
    const unit = l2Normalize(result.embedding);
    return {
      embedding: Array.from(unit),
      model: result.model,
      avatar: cleanAvatar,
    };
  } catch {
    return null;
  }
}

// ── Lazy browser runtime (cached SFace ONNX session) ──────────────────────────

let sfaceSessionPromise: Promise<OrtSession> | null = null;
let sessionBootTriggered = false;

async function getSfaceSession(): Promise<OrtSession> {
  if (sfaceSessionPromise) return sfaceSessionPromise;

  sfaceSessionPromise = (async () => {
    const [ort, bytes] = await Promise.all([
      loadOrt(),
      fetchCachedModelBytes(sfaceModelUrls(), "SFace recognizer"),
    ]);
    return ort.InferenceSession.create(bytes, { executionProviders: ["wasm"] });
  })().catch((err) => {
    sfaceSessionPromise = null;
    throw err;
  });

  return sfaceSessionPromise;
}

async function runBrowserEmbedding(input: FaceImageInput): Promise<FaceEmbedResult> {
  const decoded = await decodeImage(input);
  try {
    const faces = await detectFacesInDrawable(decoded, { refine: true });
    const { validCount, largest } = filterAndSelectLargestFace(faces, MIN_FACE_PX);
    if (!largest || validCount === 0) {
      return { status: "no_face", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID };
    }

    const transform = estimateUmeyamaSimilarity(landmarksToPoints(largest.landmarks), SFACE_TEMPLATE);
    const cropCanvas = makeCanvas(SFACE_INPUT_SIZE, SFACE_INPUT_SIZE);
    const cropCtx = cropCanvas.getContext("2d", { willReadFrequently: true });
    if (!cropCtx) throw new Error("2D canvas context unavailable for SFace alignment");

    cropCtx.save();
    cropCtx.fillStyle = "#000";
    cropCtx.fillRect(0, 0, SFACE_INPUT_SIZE, SFACE_INPUT_SIZE);
    cropCtx.setTransform(transform.a, transform.b, -transform.b, transform.a, transform.tx, transform.ty);
    cropCtx.drawImage(decoded.source, 0, 0, decoded.width, decoded.height);
    cropCtx.restore();

    const rgba = cropCtx.getImageData(0, 0, SFACE_INPUT_SIZE, SFACE_INPUT_SIZE).data;
    const tensorData = rgbaToSfaceRgbTensor(rgba, SFACE_INPUT_SIZE);

    const [ort, sfaceSession] = await Promise.all([loadOrt(), getSfaceSession()]);
    const inputName = sfaceSession.inputNames[0] || "data";
    const inputTensor = new ort.Tensor("float32", tensorData, [1, 3, SFACE_INPUT_SIZE, SFACE_INPUT_SIZE]);
    const outputs = await sfaceSession.run({ [inputName]: inputTensor });
    const outputName = sfaceSession.outputNames[0] || Object.keys(outputs)[0];
    const raw = outputs[outputName]?.data;
    if (!raw || raw.length !== SFACE_EMBEDDING_DIM) {
      throw new Error(`Unexpected SFace embedding length: ${raw ? raw.length : 0}`);
    }

    const embedding = l2Normalize(raw);
    return { status: "ok", embedding, faces: validCount, model: FACE_EMBED_MODEL_ID };
  } finally {
    decoded.cleanup();
  }
}

/**
 * Detect the largest face, Umeyama-align to 112x112, and compute an L2-normalized 128-d SFace
 * embedding entirely in the browser. Never throws.
 */
export async function embedFace(
  image: FaceImageInput,
  runner?: FaceEmbedRunner,
): Promise<FaceEmbedResult> {
  try {
    if (runner) {
      const faces = await runner.detect(image);
      const { validCount, largest } = filterAndSelectLargestFace(faces, MIN_FACE_PX);
      if (!largest || validCount === 0) {
        return { status: "no_face", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID };
      }
      const transform = estimateUmeyamaSimilarity(landmarksToPoints(largest.landmarks), SFACE_TEMPLATE);
      const raw = await runner.embed(image, largest, transform);
      if (!raw || raw.length !== SFACE_EMBEDDING_DIM) {
        return { status: "error", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID };
      }
      const embedding = l2Normalize(raw);
      return { status: "ok", embedding, faces: validCount, model: FACE_EMBED_MODEL_ID };
    }
    return await runBrowserEmbedding(image);
  } catch {
    return { status: "error", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID };
  }
}

// ── Own avatar face-print persistence helper ──────────────────────────────────

function wpNonce(): string {
  if (typeof window === "undefined") return "";
  return (window as unknown as { AQ_WP_NONCE?: string }).AQ_WP_NONCE || "";
}

type MeFacePrintProfile = {
  avatar?: string | null;
  face_print_opt_out?: boolean | number | null;
  face_print_status?: string | null;
  face_print_avatar?: string | null;
};

async function fetchOwnFacePrintProfile(): Promise<MeFacePrintProfile | null> {
  const nonce = wpNonce();
  const res = await fetch(`${API_BASE}/me`, {
    credentials: "include",
    headers: nonce ? { "X-WP-Nonce": nonce } : {},
  });
  if (!res.ok) return null;
  const data = (await res.json().catch(() => null)) as
    | (MeFacePrintProfile & { user?: MeFacePrintProfile })
    | null;
  if (!data) return null;
  return {
    avatar: data.avatar ?? data.user?.avatar ?? null,
    face_print_opt_out: data.face_print_opt_out ?? data.user?.face_print_opt_out ?? null,
    face_print_status: data.face_print_status ?? data.user?.face_print_status ?? null,
    face_print_avatar: data.face_print_avatar ?? data.user?.face_print_avatar ?? null,
  };
}

async function loadAvatarBlob(url: string): Promise<Blob | null> {
  try {
    const sameOrigin =
      typeof window !== "undefined" &&
      new URL(url, window.location.href).origin === window.location.origin;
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

async function dataUrlToBlob(dataUrl: string): Promise<Blob | null> {
  try {
    const res = await fetch(dataUrl);
    if (!res.ok) return null;
    const blob = await res.blob();
    return blob.size > 0 ? blob : null;
  } catch {
    return null;
  }
}

async function postFacePrintPayload(payload: FacePrintSavePayload): Promise<boolean> {
  const nonce = wpNonce();
  const res = await fetch(`${API_BASE}/profile/face-print`, {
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
 * Compute the signed-in member's own avatar face embedding on-device and persist it to
 * `POST /wp-json/aq/v1/profile/face-print`. Respects opt-out and never fails an upload or throws.
 */
export async function computeAndSaveOwnFacePrint(
  opts?: ComputeOwnFacePrintOptions,
): Promise<FaceEmbedResult | null> {
  try {
    const me = await fetchOwnFacePrintProfile();
    if (
      me?.face_print_opt_out === true ||
      me?.face_print_opt_out === 1 ||
      (me?.face_print_status || "").trim() === "opted_out"
    ) {
      return null;
    }

    const avatar = (opts?.avatar || me?.avatar || "").trim();
    if (!avatar) return null;

    if (!opts?.force && !shouldComputeFacePrint({ ...me, avatar })) {
      return null;
    }

    let imageInput: FaceImageInput | null = opts?.image ?? null;
    if (!imageInput && opts?.imageDataUrl) {
      imageInput = await dataUrlToBlob(opts.imageDataUrl);
    }
    if (!imageInput) {
      imageInput = await loadAvatarBlob(avatar);
    }
    if (!imageInput) {
      return { status: "error", embedding: null, faces: 0, model: FACE_EMBED_MODEL_ID };
    }

    const result = await embedFace(imageInput);
    const payload = buildFacePrintSavePayload(result, avatar);
    if (payload) {
      await postFacePrintPayload(payload).catch(() => {
        /* best-effort save; never fail caller */
      });
    }
    return result;
  } catch {
    return null;
  }
}

/** Run `computeAndSaveOwnFacePrint()` at most once per browser session for signed-in members. */
export function scheduleOwnFacePrintOnce(): void {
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
  void computeAndSaveOwnFacePrint().catch(() => {
    /* best-effort background check */
  });
}
