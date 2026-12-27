/**
 * Reference-aligned fixed-distance portrait auto-crop for profile pictures (issue #369).
 *
 * Aligns every uploaded profile picture to the owner's reference portrait geometry
 * (verified on 212 BilkentIG portraits including the 3/4-pose `alihanhyk` failure case, #387):
 *   - Yaw-invariant scale: `scale = min(0.1638 * S / ipd, 0.1606 * S / d_em, 0.4550 * S / bh)`
 *     where `d_em` is the perpendicular eye-midpoint to mouth-midpoint distance and `bh` is the
 *     YuNet face-box height. Exact `0.1638 * S / ipd` on frontal faces; eliminates 3/4-pose
 *     over-zoom caused by `cos(yaw)` IPD foreshortening.
 *   - Head-centered horizontal anchor: projects the YuNet face-box center onto the eye axis
 *     `(ax, ay) = (mx + dx_box * ux, my + dx_box * uy)` and anchors at `(0.50 * S, 0.395 * S)`
 *     with roll leveled to `0 deg` (zero shift on frontal faces, centered head/hat on 3/4 poses).
 *   - Sanity guards normalize swapped eyes (`x0 > x1`), reject extreme roll (`> 45 deg`) or
 *     out-of-box/implausible-IPD eye landmarks so bad detections never flip upside down or mask
 *     a valid second face.
 *   - Single EXIF-consistent decode (`imageOrientation: "from-image"`) shared between detection and
 *     canvas rendering so landmarks and rendered pixels never diverge.
 *   - Out-of-bounds areas filled with edge-replicated + softly blurred padding with full blur-kernel
 *     margin (`>= 2.5 * blurPx / scale`) so borders never pull transparent black halos, plus a
 *     downscale/upscale blur fallback when `ctx.filter` is unsupported and a neutral fill for PNGs.
 *
 * Bridges to sibling ONNX modules (`face-detect.ts`, `face-embed.ts`, `happy-score.ts`) via
 * Vite's lazy `import.meta.glob` so zero ONNX runtime or weights enter the initial bundle and
 * this branch builds cleanly both before and after #363 / #368 merge.
 */

export const DEFAULT_OUTPUT_SIZE = 512;
export const DEFAULT_ANCHOR_EYE_MIDPOINT: readonly [number, number] = [0.5, 0.395];
export const DEFAULT_TARGET_IPD_RATIO = 0.1638;
export const DEFAULT_TARGET_EYE_MOUTH_RATIO = 0.1606;
export const DEFAULT_TARGET_BOX_H_RATIO = 0.455;
export const DEFAULT_JPEG_QUALITY = 0.92;
export const MIN_FACE_PX = 20;
export const MIN_IPD_PX = 4;
/** Maximum plausible in-plane roll angle (degrees) after normalizing eye order (x0 <= x1). */
export const MAX_ROLL_DEG = 45;
/** Plausible IPD-to-face-width bounds to reject hallucinated / degenerate eye landmarks. */
export const MIN_IPD_TO_FACE_W = 0.15;
export const MAX_IPD_TO_FACE_W = 1.2;
/** Allowed normalized margin outside the face box for eye landmarks. */
export const EYE_IN_BOX_MARGIN = 0.2;
/** Cap yaw-compensated effective IPD multiplier so wide-open mouths or tall hats cannot over-shrink. */
export const MAX_YAW_SCALE_COMPENSATION = 1.65;
/** Maximum horizontal centering shift from eye midpoint to face/head center (in effective IPD units). */
export const MAX_YAW_CENTER_SHIFT_IPD = 0.65;
/** Trigger 2nd-stage zoomed YuNet refinement when max(bw, bh) < 0.35 * min(srcW, srcH). */
export const SMALL_FACE_REFINE_RATIO = 0.35;
const MAX_PADDED_DIM = 4096;
const NEUTRAL_BG_FILL = "#181a20";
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
  /** Yaw-compensated IPD used for scale (equals `ipdPx` on frontal faces). */
  effectiveIpdPx: number;
  /** Horizontal shift in roll-leveled source px from eye midpoint to face center (0 on frontal faces). */
  centerOffsetXPx: number;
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

/**
 * Extract eye midpoint, inter-pupillary distance (IPD), and roll angle from YuNet landmarks 0 & 1.
 * Normalizes swapped eye order (`x0 > x1`) to prevent 180-deg upside-down flips, and rejects
 * implausible roll angles (`|angleDeg| > MAX_ROLL_DEG`) or degenerate IPD (`< MIN_IPD_PX`).
 */
export function extractEyePoints(landmarks: readonly number[]): EyeGeometry | null {
  if (!landmarks || landmarks.length < 4) return null;
  let x0 = Number(landmarks[0]);
  let y0 = Number(landmarks[1]);
  let x1 = Number(landmarks[2]);
  let y1 = Number(landmarks[3]);
  if (!Number.isFinite(x0) || !Number.isFinite(y0) || !Number.isFinite(x1) || !Number.isFinite(y1)) {
    return null;
  }

  // Normalize swapped eye indices (viewer-left eye first) so noisy partial-profile landmarks
  // cannot yield |angleRad| ~= pi and flip the portrait upside down.
  if (x0 > x1) {
    const tx = x0;
    const ty = y0;
    x0 = x1;
    y0 = y1;
    x1 = tx;
    y1 = ty;
  }

  const dx = x1 - x0;
  const dy = y1 - y0;
  const ipdPx = Math.hypot(dx, dy);
  if (!Number.isFinite(ipdPx) || ipdPx < MIN_IPD_PX) return null;

  const angleRad = Math.atan2(dy, dx);
  const angleDeg = (angleRad * 180) / Math.PI;
  if (!Number.isFinite(angleDeg) || Math.abs(angleDeg) > MAX_ROLL_DEG) {
    return null;
  }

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
 * Validate that detected eye landmarks are geometrically consistent with the face bounding box:
 * - IPD is a plausible fraction of `face.w` (`0.15 * w <= ipd <= 1.2 * w`)
 * - Both eyes lie within/near `[face.x, face.x + face.w] x [face.y, face.y + face.h]`
 */
export function isPlausibleFaceGeometry(
  face: Pick<DetectedFaceLike, "x" | "y" | "w" | "h">,
  eyes: EyeGeometry,
): boolean {
  if (
    !Number.isFinite(face.x) ||
    !Number.isFinite(face.y) ||
    !Number.isFinite(face.w) ||
    !Number.isFinite(face.h) ||
    face.w <= 0 ||
    face.h <= 0
  ) {
    return false;
  }

  const ipdRatio = eyes.ipdPx / face.w;
  if (ipdRatio < MIN_IPD_TO_FACE_W || ipdRatio > MAX_IPD_TO_FACE_W) {
    return false;
  }

  const marginX = face.w * EYE_IN_BOX_MARGIN;
  const marginY = face.h * EYE_IN_BOX_MARGIN;
  const minX = face.x - marginX;
  const maxX = face.x + face.w + marginX;
  const minY = face.y - marginY;
  const maxY = face.y + face.h + marginY;

  const [rx, ry] = eyes.rightEye;
  const [lx, ly] = eyes.leftEye;
  return (
    rx >= minX &&
    rx <= maxX &&
    ry >= minY &&
    ry <= maxY &&
    lx >= minX &&
    lx <= maxX &&
    ly >= minY &&
    ly <= maxY
  );
}

/**
 * Filter candidate faces by minimum box size AND valid/plausible eye geometry, then pick the
 * largest valid face by area (breaking ties by detector confidence). Rejecting invalid eye boxes
 * here ensures a false-positive or degenerate-eye box cannot mask a valid second face.
 */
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
    const eyes = extractEyePoints(f.landmarks);
    if (!eyes) continue;
    if (!isPlausibleFaceGeometry(f, eyes)) continue;

    const area = f.w * f.h;
    if (area > bestArea || (area === bestArea && best && f.score > best.score)) {
      bestArea = area;
      best = f;
    }
  }
  return best;
}

function clamp(v: number, lo: number, hi: number): number {
  return Math.max(lo, Math.min(hi, v));
}

/**
 * Compute the 2D similarity transform aligning a detected face to the owner's reference framing:
 *   - Yaw-invariant scale: `min(targetIpdRatio * S / ipd, 0.1606 * S / d_em, 0.4550 * S / bh)`
 *     (exact `0.1638 * S / ipd` on frontal faces; eliminates 3/4-yaw over-zoom).
 *   - Head-centered anchor: projects the YuNet face-box center onto the eye axis
 *     `(ax, ay) = (mx + dx_box * ux, my + dx_box * uy)` and maps it to `(0.50 * S, 0.395 * S)`
 *     with roll leveled to `0 deg` (zero shift on frontal faces, centered head/hat on 3/4 poses).
 */
export function computePortraitTransform(
  landmarks: readonly number[],
  opts?: {
    outputSize?: number;
    anchorEyeMidpoint?: readonly [number, number];
    targetIpdRatio?: number;
    face?: Pick<DetectedFaceLike, "x" | "y" | "w" | "h">;
    srcW?: number;
    srcH?: number;
  },
): PortraitAffineTransform | null {
  const eyes = extractEyePoints(landmarks);
  if (!eyes) return null;
  if (opts?.face && !isPlausibleFaceGeometry(opts.face, eyes)) return null;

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

  const [eyeMidX, eyeMidY] = eyes.midpoint;
  // Rotate by -angleRad so the eye line levels to 0 degrees.
  const theta = -eyes.angleRad;
  const cosT = Math.cos(theta);
  const sinT = Math.sin(theta);
  const ux = Math.cos(eyes.angleRad);
  const uy = Math.sin(eyes.angleRad);

  // Rotate a source point relative to the eye midpoint into the roll-leveled frame.
  const toLeveled = (px: number, py: number): [number, number] => {
    const dx = px - eyeMidX;
    const dy = py - eyeMidY;
    return [cosT * dx - sinT * dy, sinT * dx + cosT * dy];
  };

  // 1. Yaw-invariant scale: min(targetIpd / ipd, 0.1606 * S / d_em, 0.4550 * S / bh)
  const targetIpdPx = targetIpdRatio * outputSize;
  let scale = targetIpdPx / eyes.ipdPx;

  if (landmarks.length >= 10) {
    const mx0 = Number(landmarks[6]);
    const my0 = Number(landmarks[7]);
    const mx1 = Number(landmarks[8]);
    const my1 = Number(landmarks[9]);
    if (Number.isFinite(mx0) && Number.isFinite(my0) && Number.isFinite(mx1) && Number.isFinite(my1)) {
      const [, dEm] = toLeveled((mx0 + mx1) / 2, (my0 + my1) / 2);
      if (dEm > 0.4 * eyes.ipdPx) {
        const scaleFromMouth = (DEFAULT_TARGET_EYE_MOUTH_RATIO * outputSize) / dEm;
        if (scaleFromMouth < scale) scale = scaleFromMouth;
      }
    }
  }

  const vertEdgeClipped =
    typeof opts?.srcH === "number" &&
    opts.srcH > 0 &&
    Boolean(opts?.face && (opts.face.y <= 1 || opts.face.y + opts.face.h >= opts.srcH - 1));
  if (opts?.face && opts.face.h > 0 && !vertEdgeClipped) {
    const scaleFromBoxH = (DEFAULT_TARGET_BOX_H_RATIO * outputSize) / opts.face.h;
    if (scaleFromBoxH < scale) scale = scaleFromBoxH;
  }

  // Guard floor so extreme expressions or tall hats cannot over-shrink beyond 1 / MAX_YAW_SCALE_COMPENSATION.
  const minScale = targetIpdPx / (eyes.ipdPx * MAX_YAW_SCALE_COMPENSATION);
  if (scale < minScale) scale = minScale;
  if (!Number.isFinite(scale) || scale <= 0) return null;

  const effectiveIpdPx = targetIpdPx / scale;

  // 2. Head-centered horizontal anchor projected onto the eye axis (ux, uy):
  //    (ax, ay) = (eyeMidX + dx_box * ux, eyeMidY + dx_box * uy).
  //    On frontal faces dx_box == 0; on 3/4 poses it keeps the head/hat centered at x = 0.50 * S
  //    while keeping the eye line strictly at y = anchor[1] * S (0.395 * S).
  let centerOffsetXPx = 0;
  const maxShift = MAX_YAW_CENTER_SHIFT_IPD * effectiveIpdPx;
  const horizEdgeClipped =
    typeof opts?.srcW === "number" &&
    opts.srcW > 0 &&
    Boolean(opts?.face && (opts.face.x <= 1 || opts.face.x + opts.face.w >= opts.srcW - 1));

  if (opts?.face && !horizEdgeClipped) {
    const boxCx = opts.face.x + opts.face.w / 2;
    const boxCy = opts.face.y + opts.face.h / 2;
    const dxBox = (boxCx - eyeMidX) * ux + (boxCy - eyeMidY) * uy;
    if (Number.isFinite(dxBox)) {
      centerOffsetXPx = clamp(dxBox, -maxShift, maxShift);
    }
  } else if (landmarks.length >= 6) {
    const nx = Number(landmarks[4]);
    const ny = Number(landmarks[5]);
    if (Number.isFinite(nx) && Number.isFinite(ny)) {
      const [noseX] = toLeveled(nx, ny);
      const deadzone = 0.15 * eyes.ipdPx;
      if (Math.abs(noseX) > deadzone) {
        const excess = noseX - Math.sign(noseX) * deadzone;
        centerOffsetXPx = clamp(-0.35 * excess, -maxShift, maxShift);
      }
    }
  }

  const a = scale * cosT;
  const b = scale * sinT;

  const anchorSrcX = eyeMidX + centerOffsetXPx * ux;
  const anchorSrcY = eyeMidY + centerOffsetXPx * uy;
  const anchorX = anchor[0] * outputSize;
  const anchorY = anchor[1] * outputSize;

  const tx = anchorX - (a * anchorSrcX - b * anchorSrcY);
  const ty = anchorY - (b * anchorSrcX + a * anchorSrcY);

  return {
    a,
    b,
    tx,
    ty,
    scale,
    angleRad: eyes.angleRad,
    angleDeg: eyes.angleDeg,
    ipdPx: eyes.ipdPx,
    effectiveIpdPx,
    centerOffsetXPx,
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
 * When padding is needed, adds a full blur-kernel margin (`ceil(2.5 * blurPx / scale) + 2`) on all
 * sides so Pass 1's Gaussian blur never samples transparent black outside the padded canvas.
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
  const needsPadding =
    minSrcX < -eps || minSrcY < -eps || maxSrcX > srcW + eps || maxSrcY > srcH + eps;

  if (!needsPadding) {
    return {
      needsPadding: false,
      padLeft: 0,
      padTop: 0,
      padRight: 0,
      padBottom: 0,
      minSrcX,
      minSrcY,
      maxSrcX,
      maxSrcY,
    };
  }

  const scale = Math.hypot(t.a, t.b);
  const blurPx = Math.max(8, Math.round(s * 0.028));
  const blurMargin = Number.isFinite(scale) && scale > 0 ? Math.ceil((2.5 * blurPx) / scale) + 2 : 2;

  const padLeft = (minSrcX < -eps ? Math.ceil(-minSrcX) : 0) + blurMargin;
  const padTop = (minSrcY < -eps ? Math.ceil(-minSrcY) : 0) + blurMargin;
  const padRight = (maxSrcX > srcW + eps ? Math.ceil(maxSrcX - srcW) : 0) + blurMargin;
  const padBottom = (maxSrcY > srcH + eps ? Math.ceil(maxSrcY - srcH) : 0) + blurMargin;

  return {
    needsPadding: true,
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
  source: HTMLImageElement | ImageBitmap;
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
 * Returns exact per-axis `invScaleX` / `invScaleY` ratios so `workScale < 1` never introduces
 * a 1-2px halo offset at the source edge.
 */
function buildEdgeReplicatedCanvas(
  decoded: DecodedSource,
  padding: OutOfBoundsPadding,
): { canvas: HTMLCanvasElement; padL: number; padT: number; invScaleX: number; invScaleY: number } {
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

  // Paint neutral fill behind transparent PNGs before drawing edge strips and source image.
  ctx.fillStyle = NEUTRAL_BG_FILL;
  ctx.fillRect(0, 0, canvas.width, canvas.height);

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

  return {
    canvas,
    padL,
    padT,
    invScaleX: decoded.width / sw,
    invScaleY: decoded.height / sh,
  };
}

/** Downscale-then-upscale soft blur fallback for browsers where `ctx.filter` is unsupported. */
function softBlurCanvasFallback(source: HTMLCanvasElement): HTMLCanvasElement {
  const smallW = Math.max(8, Math.round(source.width / 12));
  const smallH = Math.max(8, Math.round(source.height / 12));
  const tiny = makeCanvas(smallW, smallH);
  const tctx = tiny.getContext("2d");
  if (!tctx) return source;
  tctx.imageSmoothingEnabled = true;
  tctx.imageSmoothingQuality = "high";
  tctx.drawImage(source, 0, 0, smallW, smallH);

  const blurred = makeCanvas(source.width, source.height);
  const bctx = blurred.getContext("2d");
  if (!bctx) return source;
  bctx.imageSmoothingEnabled = true;
  bctx.imageSmoothingQuality = "high";
  bctx.drawImage(tiny, 0, 0, source.width, source.height);
  return blurred;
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

  // Neutral background fill so transparent PNGs never export with harsh black alpha.
  ctx.fillStyle = NEUTRAL_BG_FILL;
  ctx.fillRect(0, 0, size, size);

  const { a, b, tx, ty } = transform;

  if (padding.needsPadding) {
    // Pass 1: softly blurred edge-replicated background filling the full output frame
    const { canvas: padCanvas, padL, padT, invScaleX, invScaleY } = buildEdgeReplicatedCanvas(
      decoded,
      padding,
    );
    const pa = a * invScaleX;
    const pb = b * invScaleX;
    const pc = -b * invScaleY;
    const pd = a * invScaleY;
    const ptx = tx - (pa * padL + pc * padT);
    const pty = ty - (pb * padL + pd * padT);
    const blurPx = Math.max(8, Math.round(size * 0.028));
    const supportsFilter = typeof ctx.filter === "string";

    ctx.save();
    ctx.setTransform(pa, pb, pc, pd, ptx, pty);
    if (supportsFilter) {
      ctx.filter = `blur(${blurPx}px)`;
      ctx.drawImage(padCanvas, 0, 0);
    } else {
      ctx.drawImage(softBlurCanvasFallback(padCanvas), 0, 0);
    }
    ctx.restore();
  }

  // Pass 2: crisp original source image mapped by the exact eye-aligned similarity transform
  ctx.save();
  if (typeof ctx.filter === "string") ctx.filter = "none";
  ctx.setTransform(a, b, -b, a, tx, ty);
  ctx.drawImage(decoded.source, 0, 0, decoded.width, decoded.height);
  ctx.restore();

  const dataUrl = outCanvas.toDataURL("image/jpeg", quality);
  const blob = (await canvasToJpegBlob(outCanvas, quality)) ?? dataUrlToBlobSync(dataUrl);
  return { blob, dataUrl };
}

/**
 * Auto-crop and align a portrait image to the owner's reference framing:
 *   - yaw-invariant scale: `min(0.1638 * S / ipd, 0.1606 * S / d_em, 0.4550 * S / bh)`
 *   - head-centered horizontal anchor at `(0.50 * S, 0.395 * S)` with roll leveled to `0 deg`
 *   - edge-replicated + softly blurred out-of-bounds padding with full blur-kernel margin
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

    // Unit-test custom render seam (no DOM Canvas decoding).
    if (opts?.render) {
      const faces = await detect(image, { refine: true });
      const primary = selectPrimaryFace(faces);
      if (!primary) return emptyNoFace;

      const [srcW, srcH] = opts.sourceSize ?? [outputSize, outputSize];
      const transform = computePortraitTransform(primary.landmarks, {
        outputSize,
        anchorEyeMidpoint,
        targetIpdRatio,
        face: primary,
        srcW,
        srcH,
      });
      if (!transform) return emptyNoFace;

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

    // Browser path: decode ONCE (with EXIF orientation applied) and pass the exact same
    // decoded drawable to both `detect` and `renderAlignedPortraitCanvas` so landmarks and
    // rendered pixels can never diverge in EXIF orientation or dimensions.
    const decoded = await decodeDrawable(image);
    try {
      const faces = await detect(decoded.source, { refine: true });
      const primary = selectPrimaryFace(faces);
      if (!primary) return emptyNoFace;

      const transform = computePortraitTransform(primary.landmarks, {
        outputSize,
        anchorEyeMidpoint,
        targetIpdRatio,
        face: primary,
        srcW: decoded.width,
        srcH: decoded.height,
      });
      if (!transform) return emptyNoFace;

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
