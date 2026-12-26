/**
 * Typed REST client for DistroKid music auto-publish job status & operator retry (#378).
 * Kept separate from `api.ts` so routes registered by `AQ\DistroKid::register_rest()` stay isolated.
 */

import { ApiError, refreshNonce, restNonce } from "./api";
import { aqFetch } from "./offline/fetch";
import type { DistroKidCounts, DistroKidJobStatus } from "./distrokid-status";

const BASE = "/wp-json/aq/v1";

export type DistroKidJob = {
  id: number;
  track_id: number;
  outbox_id: number;
  creator_id: number;
  target: "distrokid";
  status: DistroKidJobStatus;
  attempts: number;
  title: string;
  artist_name: string;
  public_url: string;
  album_uuid: string;
  hyperfollow_url: string;
  distrokid_url: string;
  verification_note: string;
  error_code: string;
  error_message: string;
  published_at: number;
  created: number;
  updated: number;
};

export type DistroKidJobsResponse = {
  ok: boolean;
  is_admin: boolean;
  items: DistroKidJob[];
  counts?: DistroKidCounts;
  worker_configured?: boolean;
};

async function sendAuthed(
  path: string,
  init: RequestInit = {},
  headers: Record<string, string> = {},
): Promise<Response> {
  const url = `${BASE}${path}`;
  const attempt = (n: string) =>
    aqFetch(url, {
      ...init,
      credentials: "include",
      headers: n ? { ...headers, "X-WP-Nonce": n } : headers,
    });
  const first = await attempt(restNonce());
  if (first.status !== 403 || !restNonce()) return first;
  const body = (await first.clone().json().catch(() => null)) as { code?: string } | null;
  if (body?.code !== "rest_cookie_invalid_nonce") return first;
  const fresh = await refreshNonce();
  return fresh ? attempt(fresh) : first;
}

async function readJson<T>(path: string, res: Response): Promise<T> {
  const data = (await res.json().catch(() => ({}))) as { message?: string } & T;
  if (!res.ok) {
    throw new ApiError(path, res.status, data?.message || `Request failed (${res.status})`);
  }
  return data;
}

export async function getDistroKidJobs(trackId?: number): Promise<DistroKidJobsResponse> {
  const qs = trackId && trackId > 0 ? `?track_id=${encodeURIComponent(String(trackId))}` : "";
  const path = `/autopublish/distrokid/jobs${qs}`;
  const res = await sendAuthed(path, { method: "GET" });
  return readJson<DistroKidJobsResponse>(path, res);
}

export async function retryDistroKidJob(jobId: number): Promise<{ ok: boolean; job: DistroKidJob }> {
  const path = `/autopublish/distrokid/jobs/${encodeURIComponent(String(jobId))}/retry`;
  const res = await sendAuthed(path, { method: "POST", body: "{}" }, { "Content-Type": "application/json" });
  return readJson<{ ok: boolean; job: DistroKidJob }>(path, res);
}
