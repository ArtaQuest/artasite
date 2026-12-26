/**
 * Authenticated REST client for Release Upload, Distribution, and AI-tagged Notebook Studio (#417).
 *
 * Wraps `release-upload.ts` with `aqFetch`, live REST nonce handling, and a single
 * refresh-and-retry on `rest_cookie_invalid_nonce` (matching `api.ts` / `autopublish-api.ts`).
 */
import { aqFetch } from "./offline/fetch";
import { ApiError, refreshNonce, restNonce, type NbChecklist, type NotebookFull } from "./api";
import {
  buildImportKernelPayload,
  buildReleaseFormData,
  buildSaveNotebookPayload,
  buildSelectOutputsPayload,
  distributeEndpointPath,
  type ReleaseDistributeResponse,
  type ReleaseIngestInput,
  type ReleaseIngestResponse,
} from "./release-upload";

const BASE = "/wp-json/aq/v1";

async function relSend(path: string, init: RequestInit = {}, headers: Record<string, string> = {}): Promise<Response> {
  const attempt = (n: string) =>
    aqFetch(`${BASE}${path}`, {
      ...init,
      credentials: "include",
      headers: n ? { ...headers, "X-WP-Nonce": n } : headers,
    });
  let r = await attempt(restNonce());
  if (r.status === 403 && restNonce()) {
    const probe = (await r.clone().json().catch(() => null)) as { code?: string } | null;
    if (probe?.code === "rest_cookie_invalid_nonce") {
      const fresh = await refreshNonce();
      if (fresh) r = await attempt(fresh);
    }
  }
  return r;
}

async function relJson<T>(path: string, body: Record<string, unknown>, fallback: string): Promise<T> {
  const r = await relSend(
    path,
    { method: "POST", body: JSON.stringify(body) },
    { "Content-Type": "application/json" },
  );
  const j = (await r.json().catch(() => ({}))) as { message?: string; error?: string; code?: string };
  if (!r.ok) {
    throw new ApiError(path, r.status, j.message || fallback, j.error || j.code || "", j);
  }
  return j as T;
}

/** POST /wp-json/aq/v1/releases/ingest (multipart/form-data). */
export async function ingestRelease(input: ReleaseIngestInput): Promise<ReleaseIngestResponse> {
  const fd = buildReleaseFormData(input);
  const path = "/releases/ingest";
  const r = await relSend(path, { method: "POST", body: fd });
  const j = (await r.json().catch(() => ({}))) as { message?: string; error?: string; code?: string };
  if (!r.ok) {
    throw new ApiError(path, r.status, j.message || "Release upload failed.", j.error || j.code || "", j);
  }
  return j as ReleaseIngestResponse;
}

/** POST /wp-json/aq/v1/releases/{id}/distribute (owner or admin). */
export function distributeRelease(trackId: number): Promise<ReleaseDistributeResponse> {
  const path = distributeEndpointPath(trackId);
  return relJson<ReleaseDistributeResponse>(path, {}, "Could not queue release distribution.");
}

/** POST /wp-json/aq/v1/studio/kernels with `ai_generated` flag (#417). */
export function importKernelWithAi(
  url: string,
  aiGenerated = true,
): Promise<{ id: number; existing: boolean; checks: NbChecklist }> {
  return relJson(
    "/studio/kernels",
    buildImportKernelPayload(url, aiGenerated),
    "That link could not be read.",
  );
}

/** POST /wp-json/aq/v1/studio/notebooks/{id}/select with `ai_generated` flag (#417). */
export function selectOutputsWithAi(
  id: number,
  files: string[],
  kind?: string,
  aiGenerated?: boolean,
): Promise<{ ok: boolean; kind: string; voided?: boolean; checks: NbChecklist }> {
  return relJson(
    `/studio/notebooks/${id}/select`,
    buildSelectOutputsPayload(files, kind, aiGenerated),
    "Could not save your choice.",
  );
}

/** POST /wp-json/aq/v1/studio/notebooks/{id}/save with `ai_generated` flag (#417). */
export function saveNotebookWithAi(
  id: number,
  fields: { title?: string; abstract?: string; ai_generated?: boolean },
): Promise<NotebookFull> {
  return relJson(
    `/studio/notebooks/${id}/save`,
    buildSaveNotebookPayload(fields),
    "Could not save notebook details.",
  );
}
