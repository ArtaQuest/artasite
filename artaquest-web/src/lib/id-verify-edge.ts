/**
 * On-device edge-assisted ID verification pre-check & similar-profile helpers (issue #371).
 *
 * Bridges to the shared ONNX face modules from #368 (`face-embed.ts` and `face-detect.ts`)
 * via Vite's lazy `import.meta.glob` so:
 *   - zero ONNX weights or runtime code enter the initial bundle,
 *   - this branch builds cleanly both before and after #368 merges,
 *   - unit tests can inject mock embedders/detectors without touching shipped code.
 *
 * Privacy & authority invariants:
 *   - Government ID and selfie embeddings NEVER leave the device (never serialized or uploaded).
 *   - Only scalar advisory telemetry (`id_vs_selfie`, `selfie_vs_profile`, `model`, `liveness_passed`)
 *     is returned for the verification request; server-side `AQ\Verify` retains sole authority
 *     over `aq_verified` and cash-out eligibility.
 */

export const FACE_MATCH_THRESHOLD = 0.363;
export const LIVENESS_CENTER_MAX_YAW = 0.10;
export const LIVENESS_TURN_MIN_YAW = 0.14;
export const DEFAULT_FACE_MODEL = "yunet-2023mar+sface-2021dec";

export type FaceEmbedResult = {
  status: "ok" | "no_face" | "error";
  embedding: Float32Array | null;
  faces: number;
  model: string;
};

export type DetectedFaceLike = {
  x: number;
  y: number;
  w: number;
  h: number;
  score: number;
  /** OpenCV YuNet 5-point order: [right_eye, left_eye, nose, right_mouth, left_mouth]. */
  landmarks: readonly number[] | readonly (readonly [number, number])[];
};

export type EmbedFaceFn = (
  image: Blob | HTMLImageElement | ImageBitmap,
) => Promise<FaceEmbedResult>;

export type DetectFacesFn = (
  image: Blob | HTMLImageElement | ImageBitmap,
  opts?: { refine?: boolean },
) => Promise<DetectedFaceLike[]>;

export type EdgeFaceCheckTelemetry = {
  id_vs_selfie: number | null;
  selfie_vs_profile: number | null;
  model: string;
  liveness_passed: boolean;
};

export type EdgePreCheckStatus = "pass" | "retake" | "fallback";

export type EdgePreCheckIssue =
  | "no_face_id_front"
  | "no_face_selfie"
  | "no_face_profile"
  | "low_id_vs_selfie"
  | "low_selfie_vs_profile";

export type EdgeIdPreCheckResult = {
  status: EdgePreCheckStatus;
  issues: EdgePreCheckIssue[];
  telemetry: EdgeFaceCheckTelemetry | null;
  message: string;
};

export type LivenessPhase = "center" | "turn" | "passed";

export type LivenessState = {
  phase: LivenessPhase;
  facePresent: boolean;
  yawRatio: number | null;
  prompt: string;
};

/** Safe cosine similarity over two equal-length numeric vectors, clamped to [-1, 1]. */
export function cosineSimilarity(a: ArrayLike<number>, b: ArrayLike<number>): number {
  const n = a.length;
  if (!n || n !== b.length) return 0;
  let dot = 0;
  let na = 0;
  let nb = 0;
  for (let i = 0; i < n; i++) {
    const va = a[i];
    const vb = b[i];
    if (!Number.isFinite(va) || !Number.isFinite(vb)) return 0;
    dot += va * vb;
    na += va * va;
    nb += vb * vb;
  }
  const denom = Math.sqrt(na) * Math.sqrt(nb);
  if (!Number.isFinite(denom) || denom <= 0) return 0;
  return Math.max(-1, Math.min(1, dot / denom));
}

function round4(v: number): number {
  return Math.round(v * 10000) / 10000;
}

/** Format a cosine similarity in [0, 1] as a whole percentage 0..100 for display badges. */
export function clampSimilarityPercent(similarity: number): number {
  if (!Number.isFinite(similarity)) return 0;
  return Math.round(Math.max(0, Math.min(1, similarity)) * 100);
}

/** True only when a member carries an active scored happy value (matches #365 contract). */
export function isHappyRingScored(
  score: number | null | undefined,
  status?: string | null,
): score is number {
  if (typeof score !== "number" || !Number.isFinite(score)) return false;
  if (status != null && status !== "" && status !== "scored") return false;
  return true;
}

/**
 * Sanitize client-side advisory telemetry so only the four scalar fields can ever be transmitted
 * (defence-in-depth: strips any accidental embedding arrays or extra keys).
 */
export function sanitizeEdgeTelemetry(raw: unknown): EdgeFaceCheckTelemetry | null {
  if (!raw || typeof raw !== "object") return null;
  const r = raw as Record<string, unknown>;
  const idVsSelfie =
    typeof r.id_vs_selfie === "number" && Number.isFinite(r.id_vs_selfie)
      ? round4(Math.max(-1, Math.min(1, r.id_vs_selfie)))
      : null;
  const selfieVsProfile =
    typeof r.selfie_vs_profile === "number" && Number.isFinite(r.selfie_vs_profile)
      ? round4(Math.max(-1, Math.min(1, r.selfie_vs_profile)))
      : null;
  const rawModel = typeof r.model === "string" ? r.model.trim() : "";
  const model = rawModel.replace(/[^A-Za-z0-9._+-]/g, "").slice(0, 64);
  if (idVsSelfie === null && selfieVsProfile === null && !model) return null;
  return {
    id_vs_selfie: idVsSelfie,
    selfie_vs_profile: selfieVsProfile,
    model: model || DEFAULT_FACE_MODEL,
    liveness_passed: r.liveness_passed === true,
  };
}

/**
 * Evaluate on-device face-embedding results for ID verification before burning a throttled
 * server attempt.
 *
 * - If any embedder call returned `"error"`, returns `"fallback"` so the member can still
 *   proceed with the authoritative server check.
 * - If any of `id_front`, `selfie`, or `profile_pic` has no detected face, returns `"retake"`
 *   with targeted photo guidance.
 * - If either `id_vs_selfie` or `selfie_vs_profile` falls below `threshold` (default 0.363),
 *   returns `"retake"` with instant retake feedback and advisory similarity metrics.
 */
export function evaluateIdFaceCheck(inputs: {
  idFront: FaceEmbedResult;
  selfie: FaceEmbedResult;
  profilePic: FaceEmbedResult;
  livenessPassed?: boolean;
  threshold?: number;
  simFn?: (a: ArrayLike<number>, b: ArrayLike<number>) => number;
}): EdgeIdPreCheckResult {
  const {
    idFront,
    selfie,
    profilePic,
    livenessPassed = false,
    threshold = FACE_MATCH_THRESHOLD,
    simFn = cosineSimilarity,
  } = inputs;

  if (
    idFront.status === "error" ||
    selfie.status === "error" ||
    profilePic.status === "error"
  ) {
    return {
      status: "fallback",
      issues: [],
      telemetry: null,
      message: "On-device face pre-check unavailable — continuing with server verification.",
    };
  }

  const missingIssues: EdgePreCheckIssue[] = [];
  if (idFront.status !== "ok" || !idFront.embedding) missingIssues.push("no_face_id_front");
  if (selfie.status !== "ok" || !selfie.embedding) missingIssues.push("no_face_selfie");
  if (profilePic.status !== "ok" || !profilePic.embedding) missingIssues.push("no_face_profile");

  if (missingIssues.length > 0) {
    const names = missingIssues.map((code) =>
      code === "no_face_id_front"
        ? "ID front"
        : code === "no_face_selfie"
          ? "selfie"
          : "profile photo",
    );
    return {
      status: "retake",
      issues: missingIssues,
      telemetry: null,
      message: `No clear face detected in your ${names.join(", ")}. Please retake in good lighting before submitting.`,
    };
  }

  const idVsSelfie = round4(simFn(idFront.embedding!, selfie.embedding!));
  const selfieVsProfile = round4(simFn(selfie.embedding!, profilePic.embedding!));
  const model =
    selfie.model || idFront.model || profilePic.model || DEFAULT_FACE_MODEL;

  const telemetry = sanitizeEdgeTelemetry({
    id_vs_selfie: idVsSelfie,
    selfie_vs_profile: selfieVsProfile,
    model,
    liveness_passed: livenessPassed,
  });

  const issues: EdgePreCheckIssue[] = [];
  if (idVsSelfie < threshold) issues.push("low_id_vs_selfie");
  if (selfieVsProfile < threshold) issues.push("low_selfie_vs_profile");

  if (issues.length > 0) {
    const hints: string[] = [];
    if (issues.includes("low_id_vs_selfie")) {
      hints.push("your selfie and ID portrait don't match closely enough");
    }
    if (issues.includes("low_selfie_vs_profile")) {
      hints.push("your selfie and profile photo don't match closely enough");
    }
    return {
      status: "retake",
      issues,
      telemetry,
      message: `On-device check: ${hints.join(" and ")}. Retake a clearer, well-lit photo before submitting.`,
    };
  }

  return {
    status: "pass",
    issues: [],
    telemetry,
    message: "On-device face check passed — submitting for server verification.",
  };
}

/**
 * Compute a rotation-invariant signed yaw ratio from OpenCV YuNet 5-point landmarks
 * (`[right_eye, left_eye, nose, right_mouth, left_mouth]`).
 *
 * Accepts either a flat 10-number tuple `[rx, ry, lx, ly, nx, ny, ...]` or a 5-point
 * array `[[rx, ry], [lx, ly], [nx, ny], ...]`.
 * Returns ~0 when facing straight ahead, negative/positive when turned left/right,
 * or `null` if landmarks are invalid or inter-pupillary distance is degenerate.
 */
export function computeEyeNoseYawRatio(
  landmarks: readonly number[] | readonly (readonly [number, number])[] | null | undefined,
): number | null {
  if (!landmarks || landmarks.length < 3) return null;

  let rx: number;
  let ry: number;
  let lx: number;
  let ly: number;
  let nx: number;
  let ny: number;

  const first = landmarks[0];
  if (Array.isArray(first)) {
    const pts = landmarks as readonly (readonly [number, number])[];
    if (pts.length < 3 || pts[0].length < 2 || pts[1].length < 2 || pts[2].length < 2) {
      return null;
    }
    [rx, ry] = pts[0];
    [lx, ly] = pts[1];
    [nx, ny] = pts[2];
  } else {
    const flat = landmarks as readonly number[];
    if (flat.length < 6) return null;
    rx = flat[0];
    ry = flat[1];
    lx = flat[2];
    ly = flat[3];
    nx = flat[4];
    ny = flat[5];
  }

  if (
    !Number.isFinite(rx) ||
    !Number.isFinite(ry) ||
    !Number.isFinite(lx) ||
    !Number.isFinite(ly) ||
    !Number.isFinite(nx) ||
    !Number.isFinite(ny)
  ) {
    return null;
  }

  const ex = lx - rx;
  const ey = ly - ry;
  const eyeDist = Math.hypot(ex, ey);
  if (!Number.isFinite(eyeDist) || eyeDist < 1e-3) return null;

  const ux = ex / eyeDist;
  const uy = ey / eyeDist;
  const mx = (rx + lx) / 2;
  const my = (ry + ly) / 2;
  const proj = (nx - mx) * ux + (ny - my) * uy;
  return round4(Math.max(-1, Math.min(1, proj / eyeDist)));
}

/** Initial state for the 1-step live camera pose/liveness check. */
export function createLivenessState(): LivenessState {
  return {
    phase: "center",
    facePresent: false,
    yawRatio: null,
    prompt: "Look straight at the camera",
  };
}

/**
 * Advance the 1-step pose/liveness check:
 *   1. `center` — face detected facing straight ahead (`|yawRatio| <= LIVENESS_CENTER_MAX_YAW`)
 *   2. `turn`   — slight head turn left or right (`|yawRatio| >= LIVENESS_TURN_MIN_YAW`)
 *   3. `passed` — liveness confirmed; stays passed once reached.
 */
export function evaluateLivenessStep(
  state: LivenessState,
  yawRatio: number | null,
  facePresent: boolean,
): LivenessState {
  if (state.phase === "passed") {
    return {
      ...state,
      facePresent,
      yawRatio,
      prompt: "Liveness check passed",
    };
  }
  if (!facePresent || yawRatio === null || !Number.isFinite(yawRatio)) {
    return {
      ...state,
      facePresent: false,
      yawRatio: null,
      prompt:
        state.phase === "center"
          ? "Center your face in the frame"
          : "Keep your face visible and turn slightly left or right",
    };
  }
  if (state.phase === "center") {
    if (Math.abs(yawRatio) <= LIVENESS_CENTER_MAX_YAW) {
      return {
        phase: "turn",
        facePresent: true,
        yawRatio,
        prompt: "Now turn your head slightly left or right",
      };
    }
    return {
      phase: "center",
      facePresent: true,
      yawRatio,
      prompt: "Look straight at the camera",
    };
  }
  // phase === "turn"
  if (Math.abs(yawRatio) >= LIVENESS_TURN_MIN_YAW) {
    return {
      phase: "passed",
      facePresent: true,
      yawRatio,
      prompt: "Liveness check passed",
    };
  }
  return {
    phase: "turn",
    facePresent: true,
    yawRatio,
    prompt: "Turn your head slightly left or right",
  };
}

// ── Dynamic lazy bridge to #368 (`face-embed.ts` & `face-detect.ts`) ──────────
// Vite statically transforms `import.meta.glob` into lazy dynamic chunks once #368 lands,
// and compiles to `{}` cleanly before #368 merges. Guarded for Node test execution.
const FACE_MODULES: Record<string, () => Promise<Record<string, unknown>>> =
  typeof import.meta.glob === "function"
    ? import.meta.glob<Record<string, unknown>>("./face-{embed,detect}.ts")
    : {};

export async function loadFaceEmbedder(): Promise<{
  embedFace: EmbedFaceFn;
  cosineSimilarity: typeof cosineSimilarity;
  threshold: number;
} | null> {
  const loader = FACE_MODULES["./face-embed.ts"];
  if (!loader) return null;
  try {
    const mod = await loader();
    if (typeof mod.embedFace !== "function") return null;
    const sim =
      typeof mod.cosineSimilarity === "function"
        ? (mod.cosineSimilarity as typeof cosineSimilarity)
        : cosineSimilarity;
    const threshold =
      typeof mod.FACE_MATCH_THRESHOLD === "number" && Number.isFinite(mod.FACE_MATCH_THRESHOLD)
        ? mod.FACE_MATCH_THRESHOLD
        : FACE_MATCH_THRESHOLD;
    return {
      embedFace: mod.embedFace as EmbedFaceFn,
      cosineSimilarity: sim,
      threshold,
    };
  } catch {
    return null;
  }
}

export async function loadFaceDetector(): Promise<DetectFacesFn | null> {
  const loader = FACE_MODULES["./face-detect.ts"];
  if (!loader) return null;
  try {
    const mod = await loader();
    if (typeof mod.detectFaces !== "function") return null;
    return mod.detectFaces as DetectFacesFn;
  } catch {
    return null;
  }
}

/** Best-effort trigger for `computeAndSaveOwnFacePrint()` from #368 when opting back in. */
export async function triggerOwnFacePrintSync(): Promise<void> {
  const loader = FACE_MODULES["./face-embed.ts"];
  if (!loader) return;
  try {
    const mod = await loader();
    if (typeof mod.computeAndSaveOwnFacePrint === "function") {
      await (mod.computeAndSaveOwnFacePrint as () => Promise<unknown>)();
    }
  } catch {
    // Non-blocking: never fail an opt-in toggle if ONNX fails to load.
  }
}

/** Decode a base64 image data URL into a Blob locally (no network fetch). */
export function dataUrlToBlob(dataUrl: string): Blob {
  const m = dataUrl.match(/^data:([^;]+);base64,(.+)$/i);
  if (!m) throw new Error("Invalid image data URL");
  const mime = m[1];
  const bin = atob(m[2]);
  const bytes = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  return new Blob([bytes], { type: mime });
}

/**
 * Run the full on-device ID verification pre-check on `id_front`, `selfie`, and `profile_pic`.
 * Never throws: any model load or inference error returns `status: "fallback"` so the user
 * can still complete the authoritative server check.
 */
export async function runEdgeIdPreCheck(inputs: {
  idFront: string;
  selfie: string;
  profilePic: string;
  livenessPassed?: boolean;
  embedder?: EmbedFaceFn;
  simFn?: typeof cosineSimilarity;
  threshold?: number;
}): Promise<EdgeIdPreCheckResult> {
  try {
    let embedFn = inputs.embedder;
    let simFn = inputs.simFn ?? cosineSimilarity;
    let threshold = inputs.threshold ?? FACE_MATCH_THRESHOLD;

    if (!embedFn) {
      const loaded = await loadFaceEmbedder();
      if (!loaded) {
        return {
          status: "fallback",
          issues: [],
          telemetry: null,
          message: "On-device face pre-check unavailable — continuing with server verification.",
        };
      }
      embedFn = loaded.embedFace;
      if (!inputs.simFn) simFn = loaded.cosineSimilarity;
      if (inputs.threshold === undefined) threshold = loaded.threshold;
    }

    const [idBlob, selfieBlob, profileBlob] = [
      dataUrlToBlob(inputs.idFront),
      dataUrlToBlob(inputs.selfie),
      dataUrlToBlob(inputs.profilePic),
    ];

    const [idFrontRes, selfieRes, profileRes] = await Promise.all([
      embedFn(idBlob),
      embedFn(selfieBlob),
      embedFn(profileBlob),
    ]);

    return evaluateIdFaceCheck({
      idFront: idFrontRes,
      selfie: selfieRes,
      profilePic: profileRes,
      livenessPassed: inputs.livenessPassed,
      threshold,
      simFn,
    });
  } catch {
    return {
      status: "fallback",
      issues: [],
      telemetry: null,
      message: "On-device face pre-check unavailable — continuing with server verification.",
    };
  }
}
