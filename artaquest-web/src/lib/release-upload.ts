/**
 * Pure helpers and shared REST types for finished release upload, /listen/{id}
 * routing, AI notebook flag payloads, and the Distribute action (#417).
 *
 * Kept free of browser/React imports so `release-upload.test.ts` can execute
 * directly under `node --test`.
 */

export const DEFAULT_RELEASE_LANGUAGE = "English";
export const DEFAULT_RELEASE_GENRE = "Electronic";

export const RELEASE_LANGUAGES = [
  "English",
  "Japanese",
  "Turkish",
  "Persian",
  "Arabic",
  "Spanish",
  "French",
  "German",
  "Korean",
  "Chinese",
  "Instrumental",
] as const;

export const RELEASE_GENRES = [
  "Electronic",
  "Pop",
  "Alternative",
  "Ambient",
  "Hip-Hop/Rap",
  "Rock",
  "Classical",
  "Jazz",
  "Soundtrack",
  "World",
] as const;

export type ReleaseIngestInput = {
  title: string;
  artist_name?: string;
  language?: string;
  genre?: string;
  caption?: string;
  ai_generated: boolean;
  notebook_url?: string;
  publish_now?: boolean;
  audio: File | Blob;
  audio_filename?: string;
  video?: File | Blob | null;
  video_filename?: string;
  cover?: File | Blob | null;
  cover_filename?: string;
  notebook_file?: File | Blob | null;
  notebook_filename?: string;
};

export type ReleaseIngestResponse = {
  ok: boolean;
  track_id: number;
  public_url: string;
  notebook_id?: number | null;
  media?: {
    audio_path?: string;
    video_path?: string;
    thumb_path?: string;
  };
  state?: string;
};

export type ReleaseDistributeResponse = {
  ok: boolean;
  outbox_id?: number;
  queued_platforms?: string[];
  distrokid_job_id?: number | null;
  queue_enabled?: boolean;
  status?: string;
};

/**
 * Match `/listen/:id` and `/listen/:id/` (positive integer track IDs) for
 * SPA client navigation in `App.tsx`.
 */
export function isListenReactRoute(pathname: string): boolean {
  const p = pathname.replace(/\/+$/, "") || "/";
  return /^\/listen\/[1-9]\d*$/.test(p);
}

/**
 * Construct the JSON body for `POST /wp-json/aq/v1/studio/kernels` carrying
 * `ai_generated` (defaults to `true` -> `1` for AI releases).
 */
export function buildImportKernelPayload(
  url: string,
  aiGenerated = true,
): { url: string; ai_generated: 0 | 1 } {
  return {
    url: url.trim(),
    ai_generated: aiGenerated ? 1 : 0,
  };
}

/**
 * Construct the JSON body for `POST /wp-json/aq/v1/studio/notebooks/{id}/save`
 * with optional `ai_generated` flag.
 */
export function buildSaveNotebookPayload(fields: {
  title?: string;
  abstract?: string;
  ai_generated?: boolean;
}): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  if (fields.title !== undefined) out.title = fields.title;
  if (fields.abstract !== undefined) out.abstract = fields.abstract;
  if (fields.ai_generated !== undefined) out.ai_generated = fields.ai_generated ? 1 : 0;
  return out;
}

/**
 * Construct the JSON body for `POST /wp-json/aq/v1/studio/notebooks/{id}/select`
 * carrying optional `kind` and `ai_generated`.
 */
export function buildSelectOutputsPayload(
  files: string[],
  kind?: string,
  aiGenerated?: boolean,
): Record<string, unknown> {
  return {
    files,
    ...(kind ? { kind } : {}),
    ...(aiGenerated !== undefined ? { ai_generated: aiGenerated ? 1 : 0 } : {}),
  };
}

/**
 * Validate client-side release upload inputs before submitting `multipart/form-data`.
 * Returns an error message or `null` when valid.
 */
export function validateReleaseInput(input: {
  title: string;
  audio?: File | Blob | null;
  notebook_url?: string;
}): string | null {
  if (!input.title.trim()) {
    return "Enter a track title.";
  }
  if (!input.audio) {
    return "Attach a WAV or MP3 audio file.";
  }
  const nbUrl = (input.notebook_url ?? "").trim();
  if (nbUrl && !/^https?:\/\//i.test(nbUrl)) {
    return "Notebook URL must start with https:// or http://.";
  }
  return null;
}

function fileNameOf(blob: File | Blob, explicit: string | undefined, fallback: string): string {
  if (explicit) return explicit;
  if (typeof File !== "undefined" && blob instanceof File && blob.name) return blob.name;
  return fallback;
}

/**
 * Build the `multipart/form-data` payload for `POST /wp-json/aq/v1/releases/ingest`
 * matching the agreed REST contract (#416 / #417).
 */
export function buildReleaseFormData(input: ReleaseIngestInput): FormData {
  const fd = new FormData();
  fd.append("title", input.title.trim());
  const artist = (input.artist_name ?? "").trim();
  if (artist) fd.append("artist_name", artist);
  fd.append("language", (input.language ?? "").trim() || DEFAULT_RELEASE_LANGUAGE);
  fd.append("genre", (input.genre ?? "").trim() || DEFAULT_RELEASE_GENRE);
  const caption = (input.caption ?? "").trim();
  if (caption) fd.append("caption", caption);
  fd.append("ai_generated", input.ai_generated ? "1" : "0");
  const nbUrl = (input.notebook_url ?? "").trim();
  if (nbUrl) fd.append("notebook_url", nbUrl);
  if (input.publish_now !== undefined) {
    fd.append("publish_now", input.publish_now ? "1" : "0");
  }
  fd.append("audio", input.audio, fileNameOf(input.audio, input.audio_filename, "release-audio.wav"));
  if (input.video) {
    fd.append("video", input.video, fileNameOf(input.video, input.video_filename, "release-video.mp4"));
  }
  if (input.cover) {
    fd.append("cover", input.cover, fileNameOf(input.cover, input.cover_filename, "release-cover.png"));
  }
  if (input.notebook_file) {
    fd.append(
      "notebook_file",
      input.notebook_file,
      fileNameOf(input.notebook_file, input.notebook_filename, "release-notebook.ipynb"),
    );
  }
  return fd;
}

/** Canonical REST subpath for the Distribute button (`POST /wp-json/aq/v1/releases/{id}/distribute`). */
export function distributeEndpointPath(trackId: number): string {
  const id = Math.trunc(Number(trackId));
  if (!Number.isFinite(id) || id <= 0) {
    throw new Error("Invalid track id for distribution.");
  }
  return `/releases/${id}/distribute`;
}

/** Track owner or operator/admin can click Distribute. */
export function canDistributeTrack(isOwner: boolean, isAdmin: boolean): boolean {
  return Boolean(isOwner || isAdmin);
}

/** Safe internal `/listen/{id}/` link derived from server `public_url` or `track_id`. */
export function safeListenPath(publicUrl: string | undefined, trackId: number): string {
  const raw = (publicUrl ?? "").trim();
  if (raw && /^\/listen\/[1-9]\d*\/?$/.test(raw)) {
    return raw.endsWith("/") ? raw : `${raw}/`;
  }
  const id = Math.trunc(Number(trackId));
  return Number.isFinite(id) && id > 0 ? `/listen/${id}/` : "/music/";
}

/** Format a concise, member-facing status summary from `POST /releases/{id}/distribute`. */
export function formatDistributeSummary(res: ReleaseDistributeResponse): string {
  const platforms = Array.isArray(res.queued_platforms) ? res.queued_platforms.filter(Boolean) : [];
  const parts: string[] = [];
  if (platforms.length > 0) {
    parts.push(`Queued for ${platforms.length} platform${platforms.length === 1 ? "" : "s"} (${platforms.join(", ")})`);
  } else {
    parts.push("Queued for distribution");
  }
  if (res.distrokid_job_id) {
    parts.push(`DistroKid job #${res.distrokid_job_id}`);
  }
  if (res.queue_enabled === false) {
    parts.push("distribution worker is currently paused by admin");
  }
  return parts.join(" · ") + ".";
}

/**
 * Low-level `POST /wp-json/aq/v1/releases/{id}/distribute` executor with injectable `fetch`
 * so both the browser client and Node unit tests exercise the exact request contract.
 */
export async function executeDistributeRequest(
  trackId: number,
  fetchImpl: typeof fetch,
  opts?: { base?: string; nonce?: string },
): Promise<{ status: number; ok: boolean; body: ReleaseDistributeResponse & { message?: string; code?: string } }> {
  const base = opts?.base ?? "/wp-json/aq/v1";
  const path = distributeEndpointPath(trackId);
  const headers: Record<string, string> = { "Content-Type": "application/json" };
  if (opts?.nonce) headers["X-WP-Nonce"] = opts.nonce;
  const r = await fetchImpl(`${base}${path}`, {
    method: "POST",
    credentials: "include",
    headers,
    body: "{}",
  });
  const body = (await r.json().catch(() => ({}))) as ReleaseDistributeResponse & {
    message?: string;
    code?: string;
  };
  return { status: r.status, ok: r.ok, body };
}
