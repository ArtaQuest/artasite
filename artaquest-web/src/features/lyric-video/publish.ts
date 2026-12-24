/**
 * Pure FormData builder for admin-only official lyric video publishing (#349).
 * Kept free of browser/Vite imports so Node unit tests can exercise it directly.
 */

import type { PlatformKey } from "./config.ts";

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
  const filename =
    payload.videoFilename ||
    (payload.video.type.includes("webm") ? "lyric-video.webm" : "lyric-video.mp4");
  form.append("video", payload.video, filename);
  if (payload.thumbnail && payload.thumbnail.size > 0) {
    const thumbExt = payload.thumbnail.type.includes("jpeg") ? "jpg" : "png";
    form.append("thumbnail", payload.thumbnail, `thumbnail.${thumbExt}`);
  }
  return form;
}
