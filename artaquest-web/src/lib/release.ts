/**
 * Pure release-upload, distribution, /listen/{id} routing, and AI-notebook payload helpers (#417, #450).
 *
 * Kept free of browser/React/api.ts imports so `node --test src/lib/release.test.ts` exercises
 * the exact routing predicates, FormData builders, and REST request dispatchers used in production.
 */

export const MIN_SCHEDULE_LEAD_MS = 24 * 60 * 60 * 1000;

export const RELEASE_LANGUAGES = [
  "English",
  "Japanese",
  "Spanish",
  "French",
  "German",
  "Turkish",
  "Persian",
  "Arabic",
  "Korean",
  "Chinese",
  "Portuguese",
  "Instrumental",
] as const;

export const RELEASE_GENRES = [
  "Electronic",
  "Pop",
  "Ambient",
  "Hip-Hop/Rap",
  "Rock",
  "Classical",
  "Jazz",
  "Folk",
  "World",
  "Soundtrack",
  "Experimental",
] as const;

export type ReleaseIngestInput = {
  title: string;
  artist_name?: string;
  language?: string;
  genre?: string;
  caption?: string;
  ai_generated?: boolean;
  notebook_url?: string;
  publish_now?: boolean;
  publish_at?: string;
  audio: Blob;
  audioFilename?: string;
  video?: Blob | null;
  videoFilename?: string;
  short_video?: Blob | null;
  shortVideoFilename?: string;
  cover?: Blob | null;
  coverFilename?: string;
  notebook_file?: Blob | null;
  notebookFilename?: string;
};

export type ReleaseIngestResponse = {
  ok: boolean;
  track_id: number;
  public_url: string;
  notebook_id?: number | null;
  media?: {
    audio_path?: string;
    video_path?: string;
    short_video_path?: string;
    thumb_path?: string;
  };
  publish_at?: string | null;
  state?: string;
};

export type ReleaseDistributeResponse = {
  ok: boolean;
  outbox_id?: number;
  queued_platforms?: string[];
  distrokid_job_id?: number | null;
  queue_enabled?: boolean;
  publish_at?: string | null;
  scheduled?: boolean;
  message?: string;
};

export type PublishAtValidation =
  | { ok: true; iso: string; timestampMs: number }
  | { ok: false; error: string };

export type KernelImportPayload = {
  url: string;
  ai_generated: 0 | 1;
};

export type ReleaseFetch = (input: string, init?: RequestInit) => Promise<Response>;

const API_BASE = "/wp-json/aq/v1";

/**
 * Validate a scheduled release date/time string against the >=24-hour advance window (#450).
 *
 * Accepts ISO-8601 strings or HTML `datetime-local` values and normalizes valid timestamps
 * to UTC ISO-8601 (`YYYY-MM-DDTHH:MM:SSZ`) for `POST /wp-json/aq/v1/releases/ingest`.
 */
export function validatePublishAt(raw: string, nowMs: number = Date.now()): PublishAtValidation {
  const trimmed = String(raw ?? "").trim();
  if (!trimmed) {
    return { ok: false, error: "Choose a scheduled publish date and time." };
  }
  const ts = Date.parse(trimmed);
  if (!Number.isFinite(ts)) {
    return { ok: false, error: "Invalid publish date/time. Enter a valid date and time." };
  }
  if (ts < nowMs + MIN_SCHEDULE_LEAD_MS) {
    return {
      ok: false,
      error:
        "Releases must be submitted at least 24 hours in advance (next day at earliest) so DistroKid (~24–28h Spotify/Apple Music ingestion) and social platforms publish in synchrony.",
    };
  }
  const iso = new Date(ts).toISOString().replace(/\.\d{3}Z$/, "Z");
  return { ok: true, iso, timestampMs: ts };
}

/** Return the earliest valid `datetime-local` string (`YYYY-MM-DDTHH:MM`) >= 24h from `nowMs`. */
export function minScheduleDatetimeLocal(nowMs: number = Date.now()): string {
  const minMs = Math.ceil((nowMs + MIN_SCHEDULE_LEAD_MS) / 60_000) * 60_000;
  const d = new Date(minMs);
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** Match `/listen/:id` and `/listen/:id/` (numeric track IDs only) for ClientNav SPA routing. */
export function isListenPath(pathname: string): boolean {
  const normalized = pathname.replace(/\/+$/, "") || "/";
  return /^\/listen\/\d+$/.test(normalized);
}

/** Canonical public URL for a track's Listen page. */
export function releaseListenPath(trackId: number): string {
  const id = Math.trunc(trackId);
  if (!Number.isFinite(id) || id <= 0) {
    throw new Error("Track ID must be a positive integer.");
  }
  return `/listen/${id}/`;
}

/** Canonical REST path (relative to /wp-json/aq/v1) for triggering release distribution. */
export function releaseDistributePath(trackId: number): string {
  const id = Math.trunc(trackId);
  if (!Number.isFinite(id) || id <= 0) {
    throw new Error("Track ID must be a positive integer.");
  }
  return `/releases/${id}/distribute`;
}

/** Build the JSON payload for `POST /studio/kernels` with the AI-generated flag. */
export function buildKernelImportPayload(url: string, aiGenerated = true): KernelImportPayload {
  return {
    url: url.trim(),
    ai_generated: aiGenerated ? 1 : 0,
  };
}

/** Build the JSON payload for `POST /studio/notebooks/{id}/save` including optional `ai_generated`. */
export function buildNotebookSavePayload(fields: {
  title?: string;
  abstract?: string;
  ai_generated?: boolean;
}): Record<string, unknown> {
  const body: Record<string, unknown> = {};
  if (fields.title !== undefined) body.title = fields.title;
  if (fields.abstract !== undefined) body.abstract = fields.abstract;
  if (fields.ai_generated !== undefined) body.ai_generated = fields.ai_generated ? 1 : 0;
  return body;
}

/** Build the JSON payload for `POST /studio/notebooks/{id}/select` including optional `ai_generated`. */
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

function fileLabel(blob: Blob, explicit?: string, fallback = "upload.bin"): string {
  if (explicit && explicit.trim()) return explicit.trim();
  const maybeName = (blob as { name?: unknown }).name;
  if (typeof maybeName === "string" && maybeName.trim()) return maybeName.trim();
  return fallback;
}

/** Build `multipart/form-data` for `POST /wp-json/aq/v1/releases/ingest`. */
export function buildReleaseIngestFormData(input: ReleaseIngestInput): FormData {
  const title = input.title.trim();
  if (!title) {
    throw new Error("Title is required.");
  }
  if (!input.audio) {
    throw new Error("Audio file (WAV or MP3) is required.");
  }
  const fd = new FormData();
  fd.append("title", title);
  if (input.artist_name && input.artist_name.trim()) {
    fd.append("artist_name", input.artist_name.trim());
  }
  fd.append("language", (input.language || "English").trim() || "English");
  fd.append("genre", (input.genre || "Electronic").trim() || "Electronic");
  if (input.caption && input.caption.trim()) {
    fd.append("caption", input.caption.trim());
  }
  fd.append("ai_generated", input.ai_generated === false ? "0" : "1");
  if (input.notebook_url && input.notebook_url.trim()) {
    fd.append("notebook_url", input.notebook_url.trim());
  }
  if (input.publish_at && input.publish_at.trim()) {
    fd.append("publish_at", input.publish_at.trim());
  } else if (input.publish_now !== undefined) {
    fd.append("publish_now", input.publish_now ? "1" : "0");
  }
  fd.append("audio", input.audio, fileLabel(input.audio, input.audioFilename, "track.mp3"));
  if (input.video) {
    fd.append("video", input.video, fileLabel(input.video, input.videoFilename, "video.mp4"));
  }
  if (input.short_video) {
    fd.append(
      "short_video",
      input.short_video,
      fileLabel(input.short_video, input.shortVideoFilename, "short_video.mp4"),
    );
  }
  if (input.cover) {
    fd.append("cover", input.cover, fileLabel(input.cover, input.coverFilename, "cover.png"));
  }
  if (input.notebook_file) {
    fd.append(
      "notebook_file",
      input.notebook_file,
      fileLabel(input.notebook_file, input.notebookFilename, "notebook.ipynb"),
    );
  }
  return fd;
}

/** Send `POST /wp-json/aq/v1/releases/{id}/distribute` via an injectable fetch implementation. */
export async function postDistributeRelease(
  trackId: number,
  fetchFn: ReleaseFetch = fetch,
  headers: Record<string, string> = {},
  publishAt?: string,
): Promise<ReleaseDistributeResponse> {
  const path = releaseDistributePath(trackId);
  const payload = publishAt && publishAt.trim() ? { publish_at: publishAt.trim() } : {};
  const res = await fetchFn(`${API_BASE}${path}`, {
    method: "POST",
    credentials: "include",
    headers: { "Content-Type": "application/json", ...headers },
    body: JSON.stringify(payload),
  });
  const body = (await res.json().catch(() => ({}))) as { message?: string } & Partial<ReleaseDistributeResponse>;
  if (!res.ok) {
    throw new Error(body.message || `Distribute request failed (${res.status}).`);
  }
  return body as ReleaseDistributeResponse;
}

/** Send `POST /wp-json/aq/v1/studio/kernels` with `{ url, ai_generated }` via an injectable fetch implementation. */
export async function postImportKernel<T = { id: number; existing: boolean }>(
  url: string,
  aiGenerated = true,
  fetchFn: ReleaseFetch = fetch,
  headers: Record<string, string> = {},
): Promise<T> {
  const payload = buildKernelImportPayload(url, aiGenerated);
  const res = await fetchFn(`${API_BASE}/studio/kernels`, {
    method: "POST",
    credentials: "include",
    headers: { "Content-Type": "application/json", ...headers },
    body: JSON.stringify(payload),
  });
  const body = (await res.json().catch(() => ({}))) as { message?: string } & T;
  if (!res.ok) {
    throw new Error(body.message || `Import kernel failed (${res.status}).`);
  }
  return body;
}

/** Send `POST /wp-json/aq/v1/releases/ingest` with `multipart/form-data` via an injectable fetch implementation. */
export async function postIngestRelease(
  input: ReleaseIngestInput,
  fetchFn: ReleaseFetch = fetch,
  headers: Record<string, string> = {},
): Promise<ReleaseIngestResponse> {
  const fd = buildReleaseIngestFormData(input);
  const res = await fetchFn(`${API_BASE}/releases/ingest`, {
    method: "POST",
    credentials: "include",
    headers,
    body: fd,
  });
  const body = (await res.json().catch(() => ({}))) as { message?: string } & Partial<ReleaseIngestResponse>;
  if (!res.ok) {
    throw new Error(body.message || `Release upload failed (${res.status}).`);
  }
  return body as ReleaseIngestResponse;
}

/** Human-readable summary of a `POST /releases/{id}/distribute` response. */
export function formatDistributeSummary(res: ReleaseDistributeResponse): string {
  const platforms = Array.isArray(res.queued_platforms) ? res.queued_platforms : [];
  const parts: string[] = [];
  if (res.scheduled && res.publish_at) {
    parts.push(`Scheduled for ${res.publish_at}`);
  }
  if (platforms.length > 0) {
    parts.push(`Queued for ${platforms.join(", ")}`);
  } else {
    parts.push("Added to auto-publish outbox");
  }
  if (res.distrokid_job_id) {
    parts.push(`DistroKid job #${res.distrokid_job_id}`);
  }
  if (res.queue_enabled === false) {
    parts.push("distribution worker is currently paused (admin kill switch OFF)");
  }
  return parts.join(" · ");
}
