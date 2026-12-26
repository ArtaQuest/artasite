/**
 * Typed REST client for finished release ingest, distribution, and AI notebook
 * metadata (#417).
 *
 * Mirrors `api.ts` / `autopublish-api.ts` nonce handling (single refresh-and-retry
 * on `rest_cookie_invalid_nonce`).
 */
import { ApiError, refreshNonce, restNonce, type NbChecklist, type NotebookFull } from "./api";
import { aqFetch } from "./offline/fetch";
import {
  buildImportKernelPayload,
  buildReleaseFormData,
  buildSaveNotebookPayload,
  distributeEndpointPath,
  executeDistributeRequest,
  type ReleaseDistributeResponse,
  type ReleaseIngestInput,
  type ReleaseIngestResponse,
} from "./release-upload";

const BASE = "/wp-json/aq/v1";

async function relSend(
  path: string,
  init: RequestInit = {},
  headers: Record<string, string> = {},
): Promise<Response> {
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

/**
 * `POST /wp-json/aq/v1/releases/ingest` (`multipart/form-data`).
 * Browser sets the multipart boundary automatically when no Content-Type is passed.
 */
export async function ingestRelease(input: ReleaseIngestInput): Promise<ReleaseIngestResponse> {
  const fd = buildReleaseFormData(input);
  const r = await relSend("/releases/ingest", { method: "POST", body: fd });
  const j = (await r.json().catch(() => ({}))) as ReleaseIngestResponse & { message?: string };
  if (!r.ok) {
    throw new ApiError("/releases/ingest", r.status, j.message || "Could not upload release.");
  }
  return j;
}

/**
 * `POST /wp-json/aq/v1/releases/{id}/distribute` (track owner or admin).
 */
export async function distributeRelease(trackId: number): Promise<ReleaseDistributeResponse> {
  const path = distributeEndpointPath(trackId);
  let res = await executeDistributeRequest(trackId, aqFetch, { base: BASE, nonce: restNonce() });
  if (res.status === 403 && restNonce() && res.body?.code === "rest_cookie_invalid_nonce") {
    const fresh = await refreshNonce();
    if (fresh) {
      res = await executeDistributeRequest(trackId, aqFetch, { base: BASE, nonce: fresh });
    }
  }
  if (!res.ok) {
    throw new ApiError(path, res.status, res.body?.message || "Could not queue release distribution.");
  }
  return res.body;
}

/**
 * `POST /wp-json/aq/v1/studio/kernels` with `ai_generated` flag (default ON for AI releases).
 */
export async function importKernelWithAi(
  url: string,
  aiGenerated = true,
): Promise<{ id: number; existing: boolean; checks: NbChecklist }> {
  const r = await relSend(
    "/studio/kernels",
    { method: "POST", body: JSON.stringify(buildImportKernelPayload(url, aiGenerated)) },
    { "Content-Type": "application/json" },
  );
  const j = (await r.json().catch(() => ({}))) as {
    id: number;
    existing: boolean;
    checks: NbChecklist;
    message?: string;
  };
  if (!r.ok) {
    throw new ApiError("/studio/kernels", r.status, j.message || "That link could not be read.");
  }
  return j;
}

/**
 * `POST /wp-json/aq/v1/studio/notebooks/{id}/save` persisting `ai_generated` (and optional title/abstract).
 */
export async function saveNotebookAi(
  id: number,
  fields: { title?: string; abstract?: string; ai_generated: boolean },
): Promise<NotebookFull> {
  const path = `/studio/notebooks/${id}/save`;
  const r = await relSend(
    path,
    { method: "POST", body: JSON.stringify(buildSaveNotebookPayload(fields)) },
    { "Content-Type": "application/json" },
  );
  const j = (await r.json().catch(() => ({}))) as NotebookFull & { message?: string };
  if (!r.ok) {
    throw new ApiError(path, r.status, j.message || "Could not save notebook settings.");
  }
  return j;
}
