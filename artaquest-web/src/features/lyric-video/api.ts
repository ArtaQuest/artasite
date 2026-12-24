/**
 * Typed REST client for the public Lyric Video Producer API and admin-only official publish endpoints (#323, #349).
 */

import { restNonce } from "../../lib/api";
import { aqFetch } from "../../lib/offline/fetch";
import type { AspectRatio, PlatformKey } from "./config";
import type { LyricCue } from "./lyrics";

const BASE = "/wp-json/aq/v1/studio/lyric-video";

export interface LyricVideoConfigResponse {
  ok: boolean;
  song_sequence: number[];
  default_lyric_y: number;
  can_official_publish: boolean;
  lyrics_policy: string;
  stt: {
    default_model: string;
    allowed_models: string[];
    max_audio_bytes: number;
    max_lyrics_chars: number;
    rate_limit_per_hour: number;
    server_stt_configured: boolean;
    supports_byok: boolean;
  };
}

export interface SttResponse {
  ok: boolean;
  mode: string;
  model: string;
  lyrics: LyricCue[];
  srt: string;
  lrc: string;
}

export interface PublishPlatformStatus {
  name: string;
  ratio: string;
  specs: string;
  launchUrl: string;
  configured: boolean;
  mode: "server_api" | "local_export";
  required_secrets?: string[];
}

export interface PublishStatusResponse {
  ok: boolean;
  admin: boolean;
  platforms: Record<PlatformKey, PublishPlatformStatus>;
}

export interface PublishPlatformResult {
  status: string;
  mode?: "server_api" | "local_export";
  id?: string;
  url?: string;
  launchUrl?: string;
  thumbnail_uploaded?: boolean;
  missing?: string[];
  message?: string;
  error?: string;
}

export interface PublishDispatchResponse {
  ok: boolean;
  title: string;
  summary?: {
    published: number;
    not_connected: number;
    failed: number;
    local_export: number;
  };
  results: Record<string, PublishPlatformResult>;
}

export interface OfficialPublishPayload {
  platforms: PlatformKey[];
  title: string;
  caption?: string;
  captions?: Partial<Record<PlatformKey, string>>;
  privacy?: "public" | "unlisted" | "private";
  video: Blob;
  videoFilename?: string;
  thumbnail?: Blob | null;
}

export function buildOfficialPublishFormData(payload: OfficialPublishPayload): FormData {
  const form = new FormData();
  form.append("platforms", JSON.stringify(payload.platforms));
  form.append("title", payload.title);
  if (payload.caption) {
    form.append("caption", payload.caption);
  }
  if (payload.captions && Object.keys(payload.captions).length > 0) {
    form.append("captions", JSON.stringify(payload.captions));
  }
  if (payload.privacy) {
    form.append("privacy", payload.privacy);
  }
  const filename = payload.videoFilename || (payload.video.type.includes("webm") ? "lyric-video.webm" : "lyric-video.mp4");
  form.append("video", payload.video, filename);
  if (payload.thumbnail && payload.thumbnail.size > 0) {
    const thumbExt = payload.thumbnail.type.includes("jpeg") ? "jpg" : "png";
    form.append("thumbnail", payload.thumbnail, `thumbnail.${thumbExt}`);
  }
  return form;
}

async function lvRequest<T>(path: string, init: RequestInit = {}): Promise<T> {
  const nonce = restNonce();
  const isFormData = typeof FormData !== "undefined" && init.body instanceof FormData;
  const headers: Record<string, string> = {
    ...(init.body && !isFormData ? { "Content-Type": "application/json" } : {}),
    ...(nonce ? { "X-WP-Nonce": nonce } : {}),
  };
  const r = await aqFetch(`${BASE}${path}`, { ...init, credentials: "include", headers });
  const data = (await r.json().catch(() => ({}))) as { message?: string };
  if (!r.ok) {
    throw new Error(data.message || `Request failed (${r.status})`);
  }
  return data as T;
}

export const LyricVideoApi = {
  config(): Promise<LyricVideoConfigResponse> {
    return lvRequest<LyricVideoConfigResponse>("/config");
  },

  stt(payload: {
    mode: "gemini" | "even" | "timestamps";
    lyrics?: string;
    lines?: LyricCue[];
    duration: number;
    audio_base64?: string;
    audio_mime?: string;
    model?: string;
    api_key?: string;
  }): Promise<SttResponse> {
    return lvRequest<SttResponse>("/stt", {
      method: "POST",
      body: JSON.stringify(payload),
    });
  },

  renderSpec(payload: {
    track_id: number;
    lyrics: LyricCue[] | string;
    duration: number;
    title?: string;
    artist?: string;
    aspect_ratio?: AspectRatio;
    resolution?: 720 | 1080;
    fps?: 30 | 60;
    lyric_y?: number;
  }): Promise<Record<string, unknown>> {
    return lvRequest<Record<string, unknown>>("/render-spec", {
      method: "POST",
      body: JSON.stringify(payload),
    });
  },

  publishStatus(): Promise<PublishStatusResponse> {
    return lvRequest<PublishStatusResponse>("/publish/status");
  },

  publishOfficial(payload: OfficialPublishPayload): Promise<PublishDispatchResponse> {
    return lvRequest<PublishDispatchResponse>("/publish", {
      method: "POST",
      body: buildOfficialPublishFormData(payload),
    });
  },
};
