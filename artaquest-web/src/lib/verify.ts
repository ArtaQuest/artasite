/**
 * Self-contained client for identity + the blue-check verification flow (talks to /identity,
 * /verify/status, /verify/identity directly so it doesn't depend on modules under active refactor).
 *
 * The ID + selfie images are sent ONCE for the check and never stored by the backend — see AQ\Verify.
 * We downscale every image in the browser before upload (keeps the request small and legible for the
 * vision check; the originals never leave the device beyond the single verification call).
 */

import {
  autoCropPortrait,
  notifyAvatarUploadedHooks,
  shouldAutoCropPhotoKind,
  type PhotoUploadKind,
} from "./face-autocrop";

const BASE = "/wp-json/aq/v1";
const NONCE =
  (typeof window !== "undefined" && (window as unknown as { AQ_WP_NONCE?: string }).AQ_WP_NONCE) || "";

export type VerifyStatus = {
  full_name: string; birthday: string; has_identity: boolean;
  verified: boolean; verified_at: number; last_note: string;
  configured: boolean;
  /** The blue check on screen (earned OR operator-granted) and whether an operator granted it. A
   *  granted badge does not unlock cash-out — `verified` (the ID check) still does. */
  badge?: boolean; badge_granted?: boolean;
};

/** Advisory on-device face-match telemetry (never carries embeddings or raw images). */
export type EdgeFaceCheck = {
  id_vs_selfie: number | null;
  selfie_vs_profile: number | null;
  model: string;
  liveness_passed: boolean;
};

export type EdgeFaceCheckTelemetry = EdgeFaceCheck;

export type VerifyResult = { ok?: boolean; verified?: boolean; reason?: string; error?: string; message?: string };

export type SimilarProfileItem = {
  id: number;
  name: string;
  slug: string;
  avatar: string;
  happy_score?: number | null;
  happy_status?: string | null;
  similarity: number;
  nameLtr?: string;
  nameRtl?: string;
  name_ltr?: string;
  name_rtl?: string;
};

export type SimilarProfilesResponse = {
  items: SimilarProfileItem[];
  status?: string;
  error?: string;
  message?: string;
};

export type FacePrintToggleResponse = {
  ok?: boolean;
  opt_out?: boolean;
  error?: string;
  message?: string;
};

export type PreparedPhotoUpload = {
  kind: PhotoUploadKind;
  original: string;
  cropped: string | null;
  status: "cropped" | "no_face" | "error" | "skipped";
  angleDeg: number | null;
  ipdPx: number | null;
};

async function req<T>(path: string, method: "GET" | "POST" | "DELETE", body?: unknown): Promise<T> {
  const r = await fetch(`${BASE}${path}`, {
    method,
    credentials: "include",
    headers: { "Content-Type": "application/json", ...(NONCE ? { "X-WP-Nonce": NONCE } : {}) },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const j = (await r.json().catch(() => ({}))) as T & { error?: string; message?: string };
  if (!r.ok) return { ...(j as object), error: (j as { error?: string }).error || "error", message: (j as { message?: string }).message } as T;
  return j;
}

/** Public verification facts for any profile (verified badge + public birthday + the verified-country
 *  avatar flag). Self-contained so it doesn't depend on the main profile loader (which is under
 *  refactor). */
export async function profileVerification(slug: string): Promise<{ verified: boolean; birthday: string; full_name: string; country: string } | null> {
  try {
    const r = await fetch(`${BASE}/profile?slug=${encodeURIComponent(slug)}`, {
      credentials: "include",
      headers: NONCE ? { "X-WP-Nonce": NONCE } : {},
    });
    if (!r.ok) return null;
    const j = (await r.json()) as { verified?: boolean; birthday?: string; full_name?: string; country?: string };
    return { verified: !!j.verified, birthday: j.birthday || "", full_name: j.full_name || "", country: j.country || "" };
  } catch {
    return null;
  }
}

function triggerOwnAvatarHappyScore(opts: { avatar?: string; imageDataUrl?: string }): void {
  void import("./happy-score")
    .then((m) => m.scoreAndSaveOwnAvatar({ ...opts, force: true }))
    .catch(() => {
      /* happy score is best-effort and must never fail an avatar upload */
    });
}

function triggerOwnAvatarFacePrint(opts: { avatar?: string; imageDataUrl?: string }): void {
  void import("./face-embed")
    .then((m) => m.computeAndSaveOwnFacePrint({ ...opts, force: true }))
    .catch(() => {
      /* face print is best-effort and must never fail an avatar upload */
    });
}

export const VerifyApi = {
  status: () => req<VerifyStatus>("/verify/status", "GET"),
  // The date of birth — the whole sign-up step since 2026-10-08 — and, optionally, the full legal
  // name the blue check reads. An empty name leaves the one on record untouched, so sign-up sends
  // the date alone. Nationality is no longer asked for or accepted (operator 2026-10-08).
  setIdentity: (full_name: string, birthday: string, extra?: { display_name?: string; handle?: string }) =>
    req<{ ok?: boolean; error?: string; message?: string; full_name?: string; birthday?: string; has_identity?: boolean; name?: string; slug?: string }>(
      "/identity", "POST", {
        ...(full_name ? { full_name } : {}),
        birthday,
        ...(extra?.display_name ? { display_name: extra.display_name } : {}),
        ...(extra?.handle ? { handle: extra.handle } : {}),
      }),
  checkHandle: (handle: string) =>
    req<{ ok?: boolean; handle: string; available: boolean; suggestion?: string; reason?: string; error?: string }>(
      `/identity/check-handle?handle=${encodeURIComponent(handle)}`, "GET"),
  // Save the "fine-tune" birth time (minutes past local midnight) that positions the member's long-term goal.
  setBirthTime: (min: number) => req<{ ok?: boolean; min?: number }>("/identity/birthtime", "POST", { min }),
  verify: async (imgs: { profile_pic: string; id_front: string; id_back: string; selfie: string; edge_face_check?: EdgeFaceCheck }) => {
    const r = await req<VerifyResult>("/verify/identity", "POST", imgs);
    if (r?.verified) {
      triggerOwnAvatarHappyScore({ imageDataUrl: imgs.profile_pic });
      triggerOwnAvatarFacePrint({ imageDataUrl: imgs.profile_pic });
    }
    return r;
  },
  // Public similar-profile-pics lookup (issue #370 / #371). Never returns raw embeddings.
  similarProfiles: (slug: string, limit = 12) =>
    req<SimilarProfilesResponse>(
      `/profile/similar?slug=${encodeURIComponent(slug)}&limit=${encodeURIComponent(String(limit))}`,
      "GET",
    ),
  // Facial fingerprint opt-out / opt-in for the signed-in member's public profile avatar (#370 / #371).
  optOutFacePrint: () => req<FacePrintToggleResponse>("/profile/face-print", "DELETE"),
  setFacePrintOptOut: (optOut: boolean) =>
    req<FacePrintToggleResponse>("/profile/face-print", "POST", { opt_out: optOut }),
  // Change ONLY the avatar — no ID-verify, free. Independent of the blue check.
  setPhoto: async (image: string) => {
    const r = await req<{ ok?: boolean; avatar?: string; error?: string; message?: string }>("/profile/photo", "POST", { image });
    if (r?.avatar) {
      triggerOwnAvatarHappyScore({ avatar: r.avatar, imageDataUrl: image });
      triggerOwnAvatarFacePrint({ avatar: r.avatar, imageDataUrl: image });
    }
    return r;
  },
  // The palm "back photo" (ticket #94) — an opt-in image flipped behind the avatar. Free, public,
  // and independent of the blue check. Pass an image data-URL to set; call removePalm() to take it down.
  setPalm: (image: string) =>
    req<{ ok?: boolean; palm?: string; error?: string; message?: string }>("/profile/palm", "POST", { image }),
  removePalm: () =>
    req<{ ok?: boolean; palm?: string; error?: string; message?: string }>("/profile/palm", "POST", { remove: true }),
  // The profile BANNER (operator 2026-08-18) — the picture behind the profile header. Free, public,
  // session-only like the photo and the palm. A data-URL to set; removeBanner() paints the gold→blue
  // band again.
  setBanner: (image: string) =>
    req<{ ok?: boolean; banner?: string; error?: string; message?: string }>("/profile/banner", "POST", { image }),
  removeBanner: () =>
    req<{ ok?: boolean; banner?: string; error?: string; message?: string }>("/profile/banner", "POST", { remove: true }),
};

/** Read a File, downscale to <= maxDim on the long edge, return a JPEG data URL (small + legible). */
export async function fileToImage(file: File, maxDim = 1600, quality = 0.85): Promise<string> {
  const dataUrl = await new Promise<string>((res, rej) => {
    const r = new FileReader();
    r.onload = () => res(r.result as string);
    r.onerror = () => rej(new Error("read failed"));
    r.readAsDataURL(file);
  });
  const img = await new Promise<HTMLImageElement>((res, rej) => {
    const i = new Image();
    i.onload = () => res(i);
    i.onerror = () => rej(new Error("decode failed"));
    i.src = dataUrl;
  });
  let w = img.naturalWidth || img.width;
  let h = img.naturalHeight || img.height;
  if (Math.max(w, h) > maxDim) {
    const s = maxDim / Math.max(w, h);
    w = Math.round(w * s);
    h = Math.round(h * s);
  }
  const c = document.createElement("canvas");
  c.width = w; c.height = h;
  const ctx = c.getContext("2d");
  if (!ctx) return dataUrl;
  ctx.drawImage(img, 0, 0, w, h);
  return c.toDataURL("image/jpeg", quality);
}

/**
 * Prepare an uploaded image for either profile avatar or verification tiles.
 * - Always computes the existing shrink-only `original` via `fileToImage`
 *   (defaults `512 / 0.9` for direct avatars; verification tiles pass `1600 / 0.85` for ID legibility).
 * - Runs reference-aligned `autoCropPortrait` ONLY for `avatar` and `profile_pic`.
 * - Strictly skips auto-crop for `id_front`, `id_back`, `selfie`, `palm`, and `banner`.
 */
export async function prepareProfilePhoto(
  file: File,
  kind: PhotoUploadKind,
  maxDim = 512,
  quality = 0.9,
): Promise<PreparedPhotoUpload> {
  const original = await fileToImage(file, maxDim, quality);
  if (!shouldAutoCropPhotoKind(kind)) {
    return { kind, original, cropped: null, status: "skipped", angleDeg: null, ipdPx: null };
  }
  const res = await autoCropPortrait(file);
  if (res.status === "cropped" && res.dataUrl) {
    return {
      kind,
      original,
      cropped: res.dataUrl,
      status: "cropped",
      angleDeg: res.angleDeg,
      ipdPx: res.ipdPx,
    };
  }
  return {
    kind,
    original,
    cropped: null,
    status: res.status === "no_face" ? "no_face" : "error",
    angleDeg: null,
    ipdPx: null,
  };
}

/** Best-effort trigger for happy-score and face-print hooks on a newly uploaded avatar. */
export function triggerAvatarMlHooks(avatar: string | undefined, imageDataUrl: string): Promise<void> {
  return notifyAvatarUploadedHooks({ avatar, imageDataUrl });
}
