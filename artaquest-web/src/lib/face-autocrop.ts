/**
 * Reference-aligned fixed-distance portrait auto-crop for profile pictures (issue #369).
 *
 * Aligns every uploaded profile picture to the owner's reference portrait geometry
 * (measured with YuNet 2023mar on the 800x800 reference portrait):
 *   - Eye midpoint (YuNet landmarks 0 & 1) -> normalized (0.50, 0.39) of the square output
 *     (horizontally centered eye line; NEVER offsets to center a single eye).
 *   - Inter-pupillary distance (IPD) -> 0.1638 * outputSize (fixed apparent camera distance).
 *   - Roll angle leveled to 0 deg around the eye line.
 *   - 2-stage coarse-to-fine YuNet refinement via shared `detectFaces(image, { refine: true })`
 *     from #368 when `max(bw, bh) < 0.35 * min(w, h)`.
 *   - Out-of-bounds areas filled with edge-replicated + softly blurred padding (never harsh black
 *     or transparent gaps).
 *
 * Bridges to sibling ONNX modules (`face-detect.ts`, `face-embed.ts`, `happy-score.ts`) via
 * Vite's lazy `import.meta.glob` so zero ONNX runtime or weights enter the initial bundle and
 * this branch builds cleanly both before and after #363 / #368 merge.
 */

export const DEFAULT_OUTPUT_SIZE = 512;
export const DEFAULT_ANCHOR_EYE_MIDPOINT: readonly [number, number] = [0.5, 0.39];
export const DEFAULT_TARGET_IPD_RATIO = 0.1638;
export const DEFAULT_JPEG_QUALITY = 0.92;
export const MIN_FACE_PX = 20;
export const MIN_IPD_PX = 4;
/** Trigger 2nd-stage zoomed YuNet refinement when max(bw, bh) < 0.35 * min(srcW, srcH). */
export const SMALL_FACE_REFINE_RATIO = 0.35;
const MAX_PADDED_DIM = 4096;
const HAPPY_UPDATED_EVENT = "aq:happy-updated";

export type PhotoUploadKind =
  | "avatar"
  | "profile_pic"
  | "id_front"
  | "id_back"
  | "selfie"
  | "palm"
  | "banner";

export type AutoCropImageInput = Blob | File | HTMLImageElement | ImageBitmap;

export type DetectedFaceLike = {
  x: number;
  y: number;
  w: number;
  h: number;
  score: number;
  /**
   * OpenCV YuNet 5-point flat landmark array:
   * [rightEyeX, rightEyeY, leftEyeX, leftEyeY, noseX, noseY, rightMouthX, rightMouthY, leftMouthX, leftMouthY]
   */
  landmarks: readonly number[];
};

export type DetectFacesFn = (
  image: Blob | HTMLImageElement | ImageBitmap,
  opts?: { refine?: boolean },
) => Promise<DetectedFaceLike[]>;

export type EyeGeometry = {
  rightEye: readonly [number, number];
  leftEye: readonly [number, number];
  midpoint: readonly [number, number];
  dx: number;
  dy: number;
  ipdPx: number;
  angleRad: number;
  angleDeg: number;
};

/**
 * 2D proper similarity transform (uniform scale + rotation + translation, no reflection):
 *   x' = a * x - b * y + tx
 *   y' = b * x + a * y + ty
 * Maps directly to HTML5 Canvas `ctx.setTransform(a, b, -b, a, tx, ty)`.
 */
export type PortraitAffineTransform = {
  a: number;
  b: number;
  tx: number;
  ty: number;
  scale: number;
  angleRad: number;
  angleDeg: number;
  ipdPx: number;
  eyeMidX: number;
  eyeMidY: number;
  anchorX: number;
  anchorY: number;
  targetIpdPx: number;
  outputSize: number;
};

export type OutOfBoundsPadding = {
  needsPadding: boolean;
  padLeft: number;
  padTop: number;
  padRight: number;
  padBottom: number;
  minSrcX: number;
  minSrcY: number;
  maxSrcX: number;
  maxSrcY: number;
};

export type AutoCropRenderResult = {
  blob: Blob | null;
  dataUrl: string | null;
};

export type AutoCropRenderer = (
  input: AutoCropImageInput,
  transform: PortraitAffineTransform,
  padding: OutOfBoundsPadding,
  quality: number,
) => Promise<AutoCropRenderResult>;

export type AutoCropOptions = {
  outputSize?: number;
  anchorEyeMidpoint?: [number, number];
  targetIpdRatio?: number;
  quality?: number;
  /** Optional detector seam for unit tests. Defaults to lazy-loaded `detectFaces` from #368. */
  detect?: DetectFacesFn;
  /** Optional render seam for unit tests without a browser Canvas. */
  render?: AutoCropRenderer;
  /** Optional source image dimensions when using a custom test `render` seam without DOM decoding. */
  sourceSize?: readonly [number, number];
};

export type AutoCropResult = {
  status: "cropped" | "no_face" | "error";
  blob: Blob | null;
  dataUrl: string | null;
  angleDeg: number | null;
  ipdPx: number | null;
};

/**
 * Strictly controls which upload slots may be auto-cropped.
 * Only profile avatars (`avatar`, `profile_pic`) are eligible; government ID photos
 * (`id_front`, `id_back`), raw liveness selfies (`selfie`), palm photos, and banners
 * must NEVER be auto-cropped.
 */
export function shouldAutoCropPhotoKind(kind: PhotoUploadKind): boolean {
  return kind === "avatar" || kind === "profile_pic";
}

/**
 * Returns true when a coarse stage-1 detection is small enough relative to the source image
 * (`max(bw, bh) < 0.35 * min(srcW, srcH)`) to require 2nd-stage zoomed YuNet refinement.
 */
export function needsTwoStageRefinement(
  face: Pick<DetectedFaceLike, "w" | "h">,
  srcW: number,
  srcH: number,
  ratio: number = SMALL_FACE_REFINE_RATIO,
): boolean {
  if (srcW <= 0 || srcH <= 0 || face.w <= 0 || face.h <= 0) return false;
  return Math.max(face.w, face.h) < ratio * Math.min(srcW, srcH);
}

/** Filter faces smaller than `minFacePx` or with invalid eye landmarks and pick the largest by area. */
export function selectPrimaryFace(
  faces: readonly DetectedFaceLike[],
  minFacePx: number = MIN_FACE_PX,
): DetectedFaceLike | null {
  let best: DetectedFaceLike | null = null;
  let bestArea = -1;

  for (const f of faces) {
    if (!f || !Number.isFinite(f.w) || !Number.isFinite(f.h)) continue;
    if (f.w < minFacePx || f.h < minFacePx) continue;
    if (!Array.isArray(f.landmarks) && !(f.landmarks && typeof f.landmarks.length === "number")) continue;
    if (f.landmarks.length < 4) continue;
    if (
      !Number.isFinite(f.landmarks[0]) ||
      !Number.isFinite(f.landmarks[1]) ||
      !Number.isFinite(f.landmarks[2]) ||
      !Number.isFinite(f.landmarks[3])
    ) {
      continue;
    }
    const area = f.w * f.h;
    if (area > bestArea || (area === bestArea && best && f.score > best.score)) {
      bestArea = area;
      best = f;
    }
  }
  return best;
}

/**
 * Extract eye midpoint, inter-pupillary distance (IPD), and roll angle from YuNet landmarks 0 & 1.
 * Always anchors on the midpoint between the two eyes — never offsets to center one eye.
 */
export function extractEyePoints(landmarks: readonly number[]): EyeGeometry | null {
  if (!landmarks || landmarks.length < 4) return null;
  const x0 = Number(landmarks[0]);
  const y0 = Number(landmarks[1]);
  const x1 = Number(landmarks[2]);
  const y1 = Number(landmarks[3]);
  if (!Number.isFinite(x0) || !Number.isFinite(y0) || !Number.isFinite(x1) || !Number.isFinite(y1)) {
    return null;
  }

  const dx = x1 - x0;
  const dy = y1 - y0;
  const ipdPx = Math.hypot(dx, dy);
  if (!Number.isFinite(ipdPx) || ipdPx < MIN_IPD_PX) return null;

  const angleRad = Math.atan2(dy, dx);
  const angleDeg = (angleRad * 180) / Math.PI;
  return {
    rightEye: [x0, y0],
    leftEye: [x1, y1],
    midpoint: [(x0 + x1) / 2, (y0 + y1) / 2],
    dx,
    dy,
    ipdPx,
    angleRad,
    angleDeg,
  };
}

/**
 * Compute the exact 2D similarity transform mapping:
 *   - eye midpoint -> (anchorEyeMidpoint[0] * outputSize, anchorEyeMidpoint[1] * outputSize)
 *   - eye vector (landmark 0 -> landmark 1) -> horizontal (+targetIpdRatio * outputSize, 0) (0 deg roll)
 */
export function computePortraitTransform(
  landmarks: readonly number[],
  opts?: {
    outputSize?: number;
    anchorEyeMidpoint?: readonly [number, number];
    targetIpdRatio?: number;
  },
): PortraitAffineTransform | null {
  const eyes = extractEyePoints(landmarks);
  if (!eyes) return null;

  const outputSize = opts?.outputSize ?? DEFAULT_OUTPUT_SIZE;
  const anchor = opts?.anchorEyeMidpoint ?? DEFAULT_ANCHOR_EYE_MIDPOINT;
  const targetIpdRatio = opts?.targetIpdRatio ?? DEFAULT_TARGET_IPD_RATIO;

  if (
    !Number.isFinite(outputSize) ||
    outputSize <= 0 ||
    !Number.isFinite(targetIpdRatio) ||
    targetIpdRatio <= 0 ||
    targetIpdRatio >= 1 ||
    !Number.isFinite(anchor[0]) ||
    !Number.isFinite(anchor[1])
  ) {
    return null;
  }

  const targetIpdPx = targetIpdRatio * outputSize;
  const scale = targetIpdPx / eyes.ipdPx;
  if (!Number.isFinite(scale) || scale <= 0) return null;

  // Rotate by -angleRad so the eye line levels to 0 degrees.
  const theta = -eyes.angleRad;
  const cosT = Math.cos(theta);
  const sinT = Math.sin(theta);
  const a = scale * cosT;
  const b = scale * sinT;

  const [eyeMidX, eyeMidY] = eyes.midpoint;
  const anchorX = anchor[0] * outputSize;
  const anchorY = anchor[1] * outputSize;

  const tx = anchorX - (a * eyeMidX - b * eyeMidY);
  const ty = anchorY - (b * eyeMidX + a * eyeMidY);

  return {
    a,
    b,
    tx,
    ty,
    scale,
    angleRad: eyes.angleRad,
    angleDeg: eyes.angleDeg,
    ipdPx: eyes.ipdPx,
    eyeMidX,
    eyeMidY,
    anchorX,
    anchorY,
    targetIpdPx,
    outputSize,
  };
}

/** Map a source pixel coordinate (x, y) into output portrait pixel space. */
export function applyPortraitTransform(
  t: Pick<PortraitAffineTransform, "a" | "b" | "tx" | "ty">,
  x: number,
  y: number,
): [number, number] {
  return [t.a * x - t.b * y + t.tx, t.b * x + t.a * y + t.ty];
}

/** Map an output portrait pixel coordinate (x', y') back into source image pixel space. */
export function invertPortraitTransform(
  t: Pick<PortraitAffineTransform, "a" | "b" | "tx" | "ty">,
  xPrime: number,
  yPrime: number,
): [number, number] {
  const det = t.a * t.a + t.b * t.b;
  if (!Number.isFinite(det) || det <= 0) {
    throw new Error("invertPortraitTransform: singular transform");
  }
  const ux = xPrime - t.tx;
  const uy = yPrime - t.ty;
  return [(t.a * ux + t.b * uy) / det, (-t.b * ux + t.a * uy) / det];
}

/**
 * Inspect the 4 output corners in source image coordinates to determine whether the aligned crop
 * extends outside [0, srcW] x [0, srcH] and how much edge-replicated padding is needed on each side.
 */
export function computeOutOfBoundsPadding(
  t: Pick<PortraitAffineTransform, "a" | "b" | "tx" | "ty" | "outputSize">,
  srcW: number,
  srcH: number,
): OutOfBoundsPadding {
  const s = t.outputSize;
  const corners: readonly [number, number][] = [
    invertPortraitTransform(t, 0, 0),
    invertPortraitTransform(t, s, 0),
    invertPortraitTransform(t, s, s),
    invertPortraitTransform(t, 0, s),
  ];

  let minSrcX = Infinity;
  let minSrcY = Infinity;
  let maxSrcX = -Infinity;
  let maxSrcY = -Infinity;
  for (const [cx, cy] of corners) {
    if (cx < minSrcX) minSrcX = cx;
    if (cy < minSrcY) minSrcY = cy;
    if (cx > maxSrcX) maxSrcX = cx;
    if (cy > maxSrcY) maxSrcY = cy;
  }

  const eps = 1e-4;
  const padLeft = minSrcX < -eps ? Math.ceil(-minSrcX) + 2 : 0;
  const padTop = minSrcY < -eps ? Math.ceil(-minSrcY) + 2 : 0;
  const padRight = maxSrcX > srcW + eps ? Math.ceil(maxSrcX - srcW) + 2 : 0;
  const padBottom = maxSrcY > srcH + eps ? Math.ceil(maxSrcY - srcH) + 2 : 0;

  return {
    needsPadding: padLeft > 0 || padTop > 0 || padRight > 0 || padBottom > 0,
    padLeft,
    padTop,
    padRight,
    padBottom,
    minSrcX,
    minSrcY,
    maxSrcX,
    maxSrcY,
  };
}

// ── Lazy bridge to sibling ONNX modules (#363 / #368) ─────────────────────────

const ML_MODULES: Record<string, () => Promise<Record<string, unknown>>> =
  typeof import.meta.glob === "function"
    ? import.meta.glob<Record<string, unknown>>("./{face-detect,face-embed,happy-score}.ts")
    : {};

export async function loadFaceDetector(): Promise<DetectFacesFn | null> {
  const loader = ML_MODULES["./face-detect.ts"];
  if (!loader) return null;
  try {
    const mod = await loader();
    if (typeof mod.detectFaces !== "function") return null;
    return mod.detectFaces as DetectFacesFn;
  } catch {
    return null;
  }
}

/**
 * Best-effort post-upload hook that runs both happy-score (#363) and face-print (#368)
 * on the final uploaded avatar image. Never throws or blocks the upload UI.
 */
export async function notifyAvatarUploadedHooks(opts: {
  avatar?: string;
  imageDataUrl?: string;
}): Promise<void> {
  const tasks: Promise<void>[] = [];

  const happyLoader = ML_MODULES["./happy-score.ts"];
  if (happyLoader) {
    tasks.push(
      happyLoader()
        .then(async (mod) => {
          if (typeof mod.scoreAndSaveOwnAvatar !== "function") return;
          const res = (await (
            mod.scoreAndSaveOwnAvatar as (o: {
              avatar?: string;
              imageDataUrl?: string;
              force?: boolean;
            }) => Promise<{ status?: string; score?: number | null } | null>
          )({
            avatar: opts.avatar,
            imageDataUrl: opts.imageDataUrl,
            force: true,
          })) ?? null;
          if (
            res &&
            (res.status === "scored" || res.status === "no_face") &&
            typeof window !== "undefined"
          ) {
            window.dispatchEvent(
              new CustomEvent(HAPPY_UPDATED_EVENT, {
                detail: { score: res.score ?? null, status: res.status },
              }),
            );
          }
        })
        .catch(() => {
          /* best-effort background scoring */
        }),
    );
  }

  const embedLoader = ML_MODULES["./face-embed.ts"];
  if (embedLoader) {
    tasks.push(
      embedLoader()
        .then(async (mod) => {
          if (typeof mod.computeAndSaveOwnFacePrint !== "function") return;
          await (
            mod.computeAndSaveOwnFacePrint as (o: {
              avatar?: string;
              imageDataUrl?: string;
              force?: boolean;
            }) => Promise<unknown>
          )({
            avatar: opts.avatar,
            imageDataUrl: opts.imageDataUrl,
            force: true,
          });
        })
        .catch(() => {
          /* best-effort background embedding */
        }),
    );
  }

  if (tasks.length > 0) {
    await Promise.allSettled(tasks);
  }
}

// ── Browser decoding & edge-replicated blurred canvas renderer ────────────────

type DecodedSource = {
  source: CanvasImageSource;
  width: number;
  height: number;
  cleanup: () => void;
};

async function decodeDrawable(input: AutoCropImageInput): Promise<DecodedSource> {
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

function makeCanvas(width: number, height: number): HTMLCanvasElement {
  const c = document.createElement("canvas");
  c.width = width;
  c.height = height;
  return c;
}

function dataUrlToBlobSync(dataUrl: string): Blob | null {
  const m = dataUrl.match(/^data:([^;]+);base64,(.+)$/i);
  if (!m) return null;
  try {
    const bin = atob(m[2]);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    return new Blob([bytes], { type: m[1] });
  } catch {
    return null;
  }
}

function canvasToJpegBlob(canvas: HTMLCanvasElement, quality: number): Promise<Blob | null> {
  return new Promise((resolve) => {
    if (typeof canvas.toBlob !== "function") {
      resolve(null);
      return;
    }
    canvas.toBlob((blob) => resolve(blob), "image/jpeg", quality);
  });
}

/**
 * Build an edge-replicated padded canvas around the decoded source image so out-of-bounds areas
 * inherit the natural edge colors instead of harsh black or transparent gaps.
 */
function buildEdgeReplicatedCanvas(
  decoded: DecodedSource,
  padding: OutOfBoundsPadding,
): { canvas: HTMLCanvasElement; padL: number; padT: number; workScale: number } {
  const rawW = decoded.width + padding.padLeft + padding.padRight;
  const rawH = decoded.height + padding.padTop + padding.padBottom;
  const workScale = Math.min(1, MAX_PADDED_DIM / Math.max(1, rawW, rawH));

  const sw = Math.max(1, Math.round(decoded.width * workScale));
  const sh = Math.max(1, Math.round(decoded.height * workScale));
  const padL = Math.round(padding.padLeft * workScale);
  const padT = Math.round(padding.padTop * workScale);
  const padR = Math.round(padding.padRight * workScale);
  const padB = Math.round(padding.padBottom * workScale);

  const canvas = makeCanvas(sw + padL + padR, sh + padT + padB);
  const ctx = canvas.getContext("2d");
  if (!ctx) throw new Error("2D canvas context unavailable");

  const src = decoded.source;
  const srcW = decoded.width;
  const srcH = decoded.height;

  // 4 corners (1x1 source corner stretched into each corner quadrant)
  if (padL > 0 && padT > 0) ctx.drawImage(src, 0, 0, 1, 1, 0, 0, padL, padT);
  if (padR > 0 && padT > 0) ctx.drawImage(src, srcW - 1, 0, 1, 1, padL + sw, 0, padR, padT);
  if (padL > 0 && padB > 0) ctx.drawImage(src, 0, srcH - 1, 1, 1, 0, padT + sh, padL, padB);
  if (padR > 0 && padB > 0) ctx.drawImage(src, srcW - 1, srcH - 1, 1, 1, padL + sw, padT + sh, padR, padB);

  // 4 edges (1px border strip stretched outward)
  if (padT > 0) ctx.drawImage(src, 0, 0, srcW, 1, padL, 0, sw, padT);
  if (padB > 0) ctx.drawImage(src, 0, srcH - 1, srcW, 1, padL, padT + sh, sw, padB);
  if (padL > 0) ctx.drawImage(src, 0, 0, 1, srcH, 0, padT, padL, sh);
  if (padR > 0) ctx.drawImage(src, srcW - 1, 0, 1, srcH, padL + sw, padT, padR, sh);

  // Original image centered inside the padded canvas
  ctx.drawImage(src, 0, 0, srcW, srcH, padL, padT, sw, sh);

  return { canvas, padL, padT, workScale };
}

async function renderAlignedPortraitCanvas(
  decoded: DecodedSource,
  transform: PortraitAffineTransform,
  padding: OutOfBoundsPadding,
  quality: number,
): Promise<AutoCropRenderResult> {
  const size = transform.outputSize;
  const outCanvas = makeCanvas(size, size);
  const ctx = outCanvas.getContext("2d");
  if (!ctx) throw new Error("2D canvas context unavailable");

  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = "high";

  const { a, b, tx, ty } = transform;

  if (padding.needsPadding) {
    // Pass 1: softly blurred edge-replicated background filling the full output frame
    const { canvas: padCanvas, padL, padT, workScale } = buildEdgeReplicatedCanvas(decoded, padding);
    const invWork = 1 / workScale;
    const pa = a * invWork;
    const pb = b * invWork;
    const ptx = tx - (pa * padL - pb * padT);
    const pty = ty - (pb * padL + pa * padT);
    const blurPx = Math.max(8, Math.round(size * 0.028));

    ctx.save();
    ctx.filter = `blur(${blurPx}px)`;
    ctx.setTransform(pa, pb, -pb, pa, ptx, pty);
    ctx.drawImage(padCanvas, 0, 0);
    ctx.restore();
  }

  // Pass 2: crisp original source image mapped by the exact eye-aligned similarity transform
  ctx.save();
  ctx.filter = "none";
  ctx.setTransform(a, b, -b, a, tx, ty);
  ctx.drawImage(decoded.source, 0, 0, decoded.width, decoded.height);
  ctx.restore();

  const dataUrl = outCanvas.toDataURL("image/jpeg", quality);
  const blob = (await canvasToJpegBlob(outCanvas, quality)) ?? dataUrlToBlobSync(dataUrl);
  return { blob, dataUrl };
}

/**
 * Auto-crop and align a portrait image to the owner's reference framing:
 *   - eye midpoint at normalized (0.50, 0.39)
 *   - inter-pupillary distance normalized to 0.1638 * outputSize
 *   - roll leveled to 0 deg
 *   - edge-replicated + softly blurred out-of-bounds padding
 *
 * Never throws; returns `{ status: "no_face" | "error", blob: null, dataUrl: null, angleDeg: null, ipdPx: null }`
 * so callers can fall back cleanly to the shrink-only `fileToImage` path.
 */
export async function autoCropPortrait(
  image: AutoCropImageInput,
  opts?: AutoCropOptions,
): Promise<AutoCropResult> {
  const emptyError: AutoCropResult = {
    status: "error",
    blob: null,
    dataUrl: null,
    angleDeg: null,
    ipdPx: null,
  };
  const emptyNoFace: AutoCropResult = {
    status: "no_face",
    blob: null,
    dataUrl: null,
    angleDeg: null,
    ipdPx: null,
  };

  try {
    const outputSize = opts?.outputSize ?? DEFAULT_OUTPUT_SIZE;
    const anchorEyeMidpoint = opts?.anchorEyeMidpoint ?? [
      DEFAULT_ANCHOR_EYE_MIDPOINT[0],
      DEFAULT_ANCHOR_EYE_MIDPOINT[1],
    ];
    const targetIpdRatio = opts?.targetIpdRatio ?? DEFAULT_TARGET_IPD_RATIO;
    const quality = opts?.quality ?? DEFAULT_JPEG_QUALITY;

    const detect = opts?.detect ?? (await loadFaceDetector());
    if (!detect) return emptyError;

    // Request 2-stage coarse-to-fine YuNet refinement for small faces (< 35% of image min dim).
    const faces = await detect(image, { refine: true });
    const primary = selectPrimaryFace(faces);
    if (!primary) return emptyNoFace;

    const transform = computePortraitTransform(primary.landmarks, {
      outputSize,
      anchorEyeMidpoint,
      targetIpdRatio,
    });
    if (!transform) return emptyNoFace;

    if (opts?.render) {
      const [srcW, srcH] = opts.sourceSize ?? [outputSize, outputSize];
      const padding = computeOutOfBoundsPadding(transform, srcW, srcH);
      const rendered = await opts.render(image, transform, padding, quality);
      if (!rendered.dataUrl && !rendered.blob) return emptyError;
      return {
        status: "cropped",
        blob: rendered.blob,
        dataUrl: rendered.dataUrl,
        angleDeg: transform.angleDeg,
        ipdPx: transform.ipdPx,
      };
    }

    const decoded = await decodeDrawable(image);
    try {
      const padding = computeOutOfBoundsPadding(transform, decoded.width, decoded.height);
      const rendered = await renderAlignedPortraitCanvas(decoded, transform, padding, quality);
      if (!rendered.dataUrl) return emptyError;
      return {
        status: "cropped",
        blob: rendered.blob,
        dataUrl: rendered.dataUrl,
        angleDeg: transform.angleDeg,
        ipdPx: transform.ipdPx,
      };
    } finally {
      decoded.cleanup();
    }
  } catch {
    return emptyError;
  }
}
