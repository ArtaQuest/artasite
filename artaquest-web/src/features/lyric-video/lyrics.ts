/**
 * Pure lyric parsing, SRT/LRC formatting, chapter timestamps, 8-platform release kit,
 * and zero-dependency ZIP store builder for the Lyric Video Producer (#323).
 */

import {
  PLATFORMS,
  TREE_CHARACTERS,
  getDefaultTrackTitle,
  getTrackNum,
  type LyricAlign,
  type PlatformKey,
} from "./config.ts";

export interface LyricCue {
  id: number;
  time: number;
  text: string;
  chorus: boolean;
  align: LyricAlign;
}

export interface PlatformReleaseCopy {
  key: PlatformKey;
  name: string;
  ratio: string;
  specs: string;
  title: string;
  caption: string;
  tags: string;
  launchUrl: string;
}

export function parseLyricsInput(raw: string, duration = 36): LyricCue[] {
  const trimmed = raw.trim();
  if (!trimmed) return [];

  // JSON array support
  if (trimmed.startsWith("[")) {
    try {
      const parsed = JSON.parse(trimmed) as unknown;
      if (Array.isArray(parsed)) {
        return normalizeCues(
          parsed.filter((x): x is Record<string, unknown> => !!x && typeof x === "object"),
          duration,
        );
      }
    } catch {
      // Fall through to line parser
    }
  }

  const lines = trimmed
    .split(/\r\n|\r|\n/)
    .map((l) => l.trim())
    .filter(Boolean);
  if (!lines.length) return [];

  // LRC [mm:ss.xx] detection
  const lrcRe = /^\[(\d{1,2}):(\d{2}(?:\.\d{1,3})?)\]\s*(.+)$/;
  if (lines.every((l) => lrcRe.test(l))) {
    const cues = lines.map((l, idx) => {
      const m = lrcRe.exec(l)!;
      const t = Number((Number(m[1]) * 60 + Number(m[2])).toFixed(2));
      const text = m[3].trim();
      return {
        id: idx + 1,
        time: Math.max(0, Math.min(duration, t)),
        text,
        chorus: text === text.toUpperCase() && /[A-Z]/.test(text),
        align: (text.includes("|") ? "split" : "center") as LyricAlign,
      };
    });
    return cues.sort((a, b) => a.time - b.time);
  }

  // Deterministic even distribution
  const lead = Math.min(1.5, duration * 0.05);
  const span = Math.max(1, duration - lead - Math.min(2, duration * 0.05));
  const step = lines.length > 1 ? span / lines.length : span;
  return lines.map((text, idx) => ({
    id: idx + 1,
    time: Number((lead + idx * step).toFixed(2)),
    text,
    chorus: text === text.toUpperCase() && /[A-Z]/.test(text),
    align: (text.includes("|") ? "split" : "center") as LyricAlign,
  }));
}

export function normalizeCues(items: Record<string, unknown>[], duration = 36): LyricCue[] {
  return items
    .map((item, idx) => {
      const text = String(item.text ?? "").trim();
      const rawTime = Number(item.time ?? 0);
      const time = Number.isFinite(rawTime) && rawTime >= 0 ? Math.min(duration, Number(rawTime.toFixed(2))) : 0;
      const rawAlign = String(item.align ?? "center");
      const align: LyricAlign =
        rawAlign === "left" || rawAlign === "right" || rawAlign === "split" ? rawAlign : "center";
      return {
        id: idx + 1,
        time,
        text,
        chorus: Boolean(item.chorus),
        align,
      };
    })
    .filter((c) => c.text.length > 0)
    .sort((a, b) => a.time - b.time);
}

export function formatSrtTime(sec: number): string {
  const s = Math.max(0, sec);
  const hh = String(Math.floor(s / 3600)).padStart(2, "0");
  const mm = String(Math.floor((s % 3600) / 60)).padStart(2, "0");
  const ss = String(Math.floor(s % 60)).padStart(2, "0");
  const ms = String(Math.round((s - Math.floor(s)) * 1000)).padStart(3, "0");
  return `${hh}:${mm}:${ss},${ms}`;
}

export function buildSrt(lyrics: readonly LyricCue[], duration = 36): string {
  if (!lyrics.length) return "";
  const sorted = [...lyrics].sort((a, b) => a.time - b.time);
  return sorted
    .map((l, i) => {
      const start = l.time;
      const next = sorted[i + 1];
      const end = next ? Math.max(start + 0.8, next.time - 0.08) : Math.min(Math.max(duration, start + 0.8), start + 4);
      const text = l.text.replace(/\|/g, "\n").trim();
      return `${i + 1}\n${formatSrtTime(start)} --> ${formatSrtTime(end)}\n${text}\n`;
    })
    .join("\n");
}

export function buildLrc(lyrics: readonly LyricCue[]): string {
  return [...lyrics]
    .sort((a, b) => a.time - b.time)
    .map((l) => {
      const s = Math.max(0, l.time);
      const mm = String(Math.floor(s / 60)).padStart(2, "0");
      const ss = (s % 60).toFixed(2).padStart(5, "0");
      return `[${mm}:${ss}] ${l.text}`;
    })
    .join("\n");
}

export function buildChapters(lyrics: readonly LyricCue[]): string {
  if (!lyrics.length) return "0:00 Intro";
  const lines = ["0:00 Intro"];
  const step = Math.max(1, Math.floor(lyrics.length / 4));
  for (let i = 0; i < lyrics.length; i += step) {
    const l = lyrics[i];
    const mm = Math.floor(l.time / 60);
    const ss = String(Math.floor(l.time % 60)).padStart(2, "0");
    lines.push(`${mm}:${ss} ${l.text.replace(/\|/g, " / ").slice(0, 46)}`);
  }
  return lines.join("\n");
}

export function buildReleaseKit(
  trackId: number,
  lyrics: readonly LyricCue[],
  songTitle?: string,
  artist = "ArtaQuest",
): Record<PlatformKey, PlatformReleaseCopy> {
  const ch = TREE_CHARACTERS[trackId] ?? TREE_CHARACTERS[6];
  const title = (songTitle || getDefaultTrackTitle(trackId)).trim();
  const chorus = lyrics.find((l) => l.chorus && l.text.trim());
  const hook = (chorus?.text || lyrics[0]?.text || title).replace(/\|/g, " — ").trim();
  const chapters = buildChapters(lyrics);
  const trk = getTrackNum(ch.id);
  const tags = "#ArtaQuest #LyricVideo #DarkFantasyMusic";

  const out = {} as Record<PlatformKey, PlatformReleaseCopy>;
  for (const p of PLATFORMS) {
    let caption = `"${hook}"\n\nTrack ${trk}/09 · ${ch.archetype} (${ch.factionLabel})\n${tags}`;
    if (p.key === "youtube") caption += `\n\nChapters:\n${chapters}`;
    if (p.key === "x" && caption.length > 280) caption = `${caption.slice(0, 277)}...`;
    if (p.key === "bsky" && caption.length > 300) caption = `${caption.slice(0, 297)}...`;
    out[p.key] = {
      key: p.key,
      name: p.name,
      ratio: p.ratio,
      specs: p.specs,
      title: `${title} — ${artist}`,
      caption,
      tags,
      launchUrl: p.launchUrl,
    };
  }
  return out;
}

export function findActiveLyric(lyrics: readonly LyricCue[], currentTime: number): { cue: LyricCue; index: number; nextTime: number } | null {
  if (!lyrics.length) return null;
  let activeIdx = -1;
  for (let i = 0; i < lyrics.length; i++) {
    if (currentTime >= lyrics[i].time) activeIdx = i;
    else break;
  }
  if (activeIdx < 0) return null;
  const nextTime = activeIdx + 1 < lyrics.length ? lyrics[activeIdx + 1].time : lyrics[activeIdx].time + 4.5;
  return { cue: lyrics[activeIdx], index: activeIdx, nextTime };
}

function crc32(bytes: Uint8Array): number {
  let crc = 0xffffffff;
  for (let i = 0; i < bytes.length; i++) {
    crc ^= bytes[i];
    for (let j = 0; j < 8; j++) {
      crc = (crc >>> 1) ^ (0xedb88320 & -(crc & 1));
    }
  }
  return (crc ^ 0xffffffff) >>> 0;
}

export function buildZipBlob(files: { name: string; data: Uint8Array | string }[]): Blob {
  const enc = new TextEncoder();
  const localParts: Uint8Array[] = [];
  const centralParts: Uint8Array[] = [];
  let offset = 0;

  for (const f of files) {
    const nameBytes = enc.encode(f.name);
    const dataBytes = f.data instanceof Uint8Array ? f.data : enc.encode(f.data);
    const crc = crc32(dataBytes);
    const len = dataBytes.length;

    const lh = new ArrayBuffer(30);
    const lv = new DataView(lh);
    lv.setUint32(0, 0x04034b50, true);
    lv.setUint16(4, 20, true);
    lv.setUint16(6, 0x0800, true);
    lv.setUint32(14, crc, true);
    lv.setUint32(18, len, true);
    lv.setUint32(22, len, true);
    lv.setUint16(26, nameBytes.length, true);
    localParts.push(new Uint8Array(lh), nameBytes, dataBytes);

    const ch = new ArrayBuffer(46);
    const cv = new DataView(ch);
    cv.setUint32(0, 0x02014b50, true);
    cv.setUint16(4, 20, true);
    cv.setUint16(6, 20, true);
    cv.setUint16(8, 0x0800, true);
    cv.setUint32(16, crc, true);
    cv.setUint32(20, len, true);
    cv.setUint32(24, len, true);
    cv.setUint16(28, nameBytes.length, true);
    cv.setUint32(42, offset, true);
    centralParts.push(new Uint8Array(ch), nameBytes);

    offset += 30 + nameBytes.length + len;
  }

  const centralSize = centralParts.reduce((a, b) => a + b.length, 0);
  const eocd = new ArrayBuffer(22);
  const ev = new DataView(eocd);
  ev.setUint32(0, 0x06054b50, true);
  ev.setUint16(8, files.length, true);
  ev.setUint16(10, files.length, true);
  ev.setUint32(12, centralSize, true);
  ev.setUint32(16, offset, true);

  return new Blob(
    [...localParts, ...centralParts, new Uint8Array(eocd)].map((u) => new Uint8Array(u)),
    { type: "application/zip" },
  );
}
