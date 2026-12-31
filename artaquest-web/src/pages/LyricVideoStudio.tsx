/**
 * ArtaQuest Lyric Video Producer Studio (/studio/lyric-video, #323, #349).
 *
 * Open to everyone (no admin gate on video generation):
 *   1. Track   — 9-track album sequence, Axis Color System, 64-point animated lightning,
 *                optional artwork upload, audio upload, and live audio-reactive preview.
 *   2. Lyrics  — runtime-supplied lyrics (paste / .txt / .lrc / .json; zero bundled unreleased
 *                lyrics), rate/size-limited Gemini STT auto-timestamping (+ optional BYOK &
 *                deterministic even-spacing), and lower-third positioning (88% default).
 *   3. Publish — local WebM/MP4 video export with mixed audio, PNG covers, .SRT/.LRC/.zip
 *                release bundle, and 8-platform copy/deep-links; direct one-click publishing to
 *                ArtaQuest's official Instagram, Facebook, YouTube, X, and Bluesky accounts
 *                stays strictly admin-gated (manage_options).
 */

import { useCallback, useEffect, useMemo, useRef, useState, type ChangeEvent } from "react";
import { CreatorAutoPublishPanel } from "../components/AutoPublishPanels";
import { isLoggedIn } from "../lib/wp";
import {
  LyricVideoApi,
  type LyricVideoConfigResponse,
  type PublishPlatformResult,
  type PublishStatusResponse,
} from "../features/lyric-video/api";
import {
  DEFAULT_LYRIC_Y,
  PLATFORMS,
  SONG_SEQUENCE,
  TREE_CHARACTERS,
  canvasDimensions,
  getDefaultTrackTitle,
  getTrackNum,
  type AspectRatio,
  type PlatformKey,
} from "../features/lyric-video/config";
import {
  buildLrc,
  buildReleaseKit,
  buildSrt,
  buildZipBlob,
  parseLyricsInput,
  type LyricCue,
} from "../features/lyric-video/lyrics";
import {
  clampFrameDeltaSec,
  clampTimelineTime,
  getStartTimeForPlay,
  resolvePlaybackTime,
  stepSyntheticPlayback,
} from "../features/lyric-video/playback";
import { renderLyricFrame } from "../features/lyric-video/renderer";

type Step = 1 | 2 | 3;

const MAX_LYRICS_FILE_BYTES = 100 * 1024;
const DEFAULT_OFFICIAL_PLATFORMS: PlatformKey[] = ["youtube", "instagram", "facebook", "x", "bsky"];

function shortPlatformLabel(p: { key: PlatformKey; name: string }): string {
  return p.key === "shorts" ? "YT Shorts" : p.name.split(" ")[0];
}

function triggerDownload(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 1500);
}

function fileToBase64(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => {
      const res = String(reader.result || "");
      const idx = res.indexOf(",");
      resolve(idx >= 0 ? res.slice(idx + 1) : res);
    };
    reader.onerror = () => reject(new Error("Could not read audio file."));
    reader.readAsDataURL(file);
  });
}

export default function LyricVideoStudio() {
  const [step, setStep] = useState<Step>(1);
  const [trackId, setTrackId] = useState<number>(6);
  const [aspect, setAspect] = useState<AspectRatio>("16:9");
  const [resolution, setResolution] = useState<720 | 1080>(720);
  const [lyricY, setLyricY] = useState<number>(DEFAULT_LYRIC_Y);

  const [songTitle, setSongTitle] = useState<string>(getDefaultTrackTitle(6));
  const [artist, setArtist] = useState<string>("ArtaQuest");
  const [rawLyrics, setRawLyrics] = useState<string>("");
  const [lyrics, setLyrics] = useState<LyricCue[]>([]);

  const [audioFile, setAudioFile] = useState<File | null>(null);
  const [audioUrl, setAudioUrl] = useState<string>("");
  const [duration, setDuration] = useState<number>(36);
  const [currentTime, setCurrentTime] = useState<number>(0);
  const [isPlaying, setIsPlaying] = useState<boolean>(false);
  const [isRecording, setIsRecording] = useState<boolean>(false);
  const [renderedVideo, setRenderedVideo] = useState<{ blob: Blob; filename: string; mime: string } | null>(null);
  const [statusMsg, setStatusMsg] = useState<string>("");
  const [errorMsg, setErrorMsg] = useState<string>("");

  const [byokKey, setByokKey] = useState<string>("");
  const [sttBusy, setSttBusy] = useState<boolean>(false);
  const [activePlatform, setActivePlatform] = useState<PlatformKey>("youtube");
  const [selectedOfficial, setSelectedOfficial] = useState<PlatformKey[]>(DEFAULT_OFFICIAL_PLATFORMS);
  const [ytPrivacy, setYtPrivacy] = useState<"unlisted" | "public" | "private">("unlisted");
  const [publishingOfficial, setPublishingOfficial] = useState<boolean>(false);

  const [serverCfg, setServerCfg] = useState<LyricVideoConfigResponse | null>(null);
  const [officialStatus, setOfficialStatus] = useState<PublishStatusResponse | null>(null);
  const [officialResults, setOfficialResults] = useState<Record<string, PublishPlatformResult> | null>(null);

  const canvasRef = useRef<HTMLCanvasElement | null>(null);
  const audioRef = useRef<HTMLAudioElement | null>(null);
  const currentTimeRef = useRef<number>(0);
  const bgImgRef = useRef<HTMLImageElement | null>(null);
  const audioCtxRef = useRef<AudioContext | null>(null);
  const audioDestRef = useRef<MediaStreamAudioDestinationNode | null>(null);
  const analyserRef = useRef<AnalyserNode | null>(null);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const recordStreamRef = useRef<MediaStream | null>(null);
  const freqDataRef = useRef<Uint8Array<ArrayBuffer> | null>(null);

  const track = TREE_CHARACTERS[trackId] ?? TREE_CHARACTERS[6];
  const releaseKit = useMemo(
    () => buildReleaseKit(trackId, lyrics, songTitle, artist),
    [trackId, lyrics, songTitle, artist],
  );

  // Fetch public Studio config (and admin official-publish status only if admin).
  useEffect(() => {
    let alive = true;
    LyricVideoApi.config()
      .then((cfg) => {
        if (!alive) return;
        setServerCfg(cfg);
        if (cfg.can_official_publish) {
          LyricVideoApi.publishStatus()
            .then((st) => { if (alive) setOfficialStatus(st); })
            .catch(() => { /* admin publish status unavailable */ });
        }
      })
      .catch(() => { /* offline fallback uses local canonical config */ });
    return () => { alive = false; };
  }, []);

  // Cleanup object URL on unmount or audio replacement.
  useEffect(() => {
    return () => {
      if (audioUrl) URL.revokeObjectURL(audioUrl);
    };
  }, [audioUrl]);

  // Stop any active recorder/tracks and close AudioContext on unmount.
  useEffect(() => {
    return () => {
      const rec = recorderRef.current;
      if (rec && rec.state !== "inactive") {
        rec.onstop = null;
        try { rec.stop(); } catch { /* ignore */ }
      }
      recorderRef.current = null;
      recordStreamRef.current?.getTracks().forEach((t) => t.stop());
      recordStreamRef.current = null;
      audioCtxRef.current?.close().catch(() => { /* ignore */ });
      audioCtxRef.current = null;
    };
  }, []);

  // Synthetic timeline clock when playing preview/recording without an uploaded audio file (#626).
  useEffect(() => {
    if (!isPlaying || audioUrl) return;
    let raf = 0;
    let lastNowMs: number | null = null;
    let lastUiSyncMs = 0;
    const tick = (nowMs: number) => {
      if (lastNowMs !== null) {
        const { nextTime, ended } = stepSyntheticPlayback({
          currentTime: currentTimeRef.current,
          duration,
          deltaSec: clampFrameDeltaSec(nowMs - lastNowMs),
        });
        currentTimeRef.current = nextTime;
        if (ended) {
          setCurrentTime(nextTime);
          setIsPlaying(false);
          return;
        }
        if (nowMs - lastUiSyncMs >= 50) {
          lastUiSyncMs = nowMs;
          setCurrentTime(nextTime);
        }
      }
      lastNowMs = nowMs;
      raf = requestAnimationFrame(tick);
    };
    raf = requestAnimationFrame(tick);
    return () => cancelAnimationFrame(raf);
  }, [isPlaying, audioUrl, duration]);

  // Continuous canvas render loop.
  useEffect(() => {
    let raf = 0;
    const draw = (nowMs: number) => {
      const canvas = canvasRef.current;
      const ctx = canvas?.getContext("2d");
      if (canvas && ctx) {
        const [W, H] = canvasDimensions(aspect, resolution);
        if (canvas.width !== W || canvas.height !== H) {
          canvas.width = W;
          canvas.height = H;
        }
        let bass = 0;
        if (audioUrl && analyserRef.current && freqDataRef.current && isPlaying) {
          analyserRef.current.getByteFrequencyData(freqDataRef.current);
          let sum = 0;
          for (let i = 0; i < 12; i++) sum += freqDataRef.current[i];
          bass = sum / (12 * 255);
        } else if (isPlaying) {
          bass = 0.25 + 0.2 * Math.abs(Math.sin(nowMs / 260));
        }
        const t = resolvePlaybackTime({
          hasAudio: Boolean(audioUrl && audioRef.current),
          audioCurrentTime: audioRef.current?.currentTime,
          fallbackTime: currentTimeRef.current,
        });
        renderLyricFrame(ctx, W, H, {
          trackId,
          currentTime: t,
          clockSec: nowMs / 1000,
          bassEnergy: bass,
          lyrics,
          lyricY,
          bgImage: bgImgRef.current,
        });
      }
      raf = requestAnimationFrame(draw);
    };
    raf = requestAnimationFrame(draw);
    return () => cancelAnimationFrame(raf);
  }, [aspect, resolution, isPlaying, audioUrl, trackId, lyrics, lyricY]);

  const ensureAudioGraph = useCallback((el: HTMLAudioElement) => {
    if (typeof AudioContext === "undefined") return;
    if (!audioCtxRef.current) {
      const ac = new AudioContext();
      const src = ac.createMediaElementSource(el);
      const analyser = ac.createAnalyser();
      analyser.fftSize = 256;
      const dest = ac.createMediaStreamDestination();
      src.connect(analyser);
      analyser.connect(ac.destination);
      analyser.connect(dest);
      audioCtxRef.current = ac;
      analyserRef.current = analyser;
      audioDestRef.current = dest;
      freqDataRef.current = new Uint8Array(new ArrayBuffer(analyser.frequencyBinCount));
    }
    if (audioCtxRef.current.state === "suspended") {
      audioCtxRef.current.resume().catch(() => { /* ignore */ });
    }
  }, []);

  const selectTrack = useCallback((cid: number) => {
    setTrackId(cid);
    setSongTitle(getDefaultTrackTitle(cid));
  }, []);

  const onAudioUpload = (e: ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    audioRef.current?.pause();
    setIsPlaying(false);
    currentTimeRef.current = 0;
    setCurrentTime(0);
    if (audioUrl) URL.revokeObjectURL(audioUrl);
    const url = URL.createObjectURL(file);
    setAudioFile(file);
    setAudioUrl(url);
    setStatusMsg(`Loaded audio: ${file.name}`);
    setErrorMsg("");
  };

  const onArtworkUpload = (e: ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      bgImgRef.current = img;
      setStatusMsg(`Loaded artwork: ${file.name}`);
      setErrorMsg("");
    };
    img.onerror = () => {
      URL.revokeObjectURL(url);
      setErrorMsg(`Could not load artwork image: ${file.name}`);
    };
    img.src = url;
  };

  const onRenderedVideoAttach = (e: ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    const lowerName = file.name.toLowerCase();
    const mime =
      file.type ||
      (lowerName.endsWith(".webm")
        ? "video/webm"
        : lowerName.endsWith(".mov")
          ? "video/quicktime"
          : "video/mp4");
    setRenderedVideo({ blob: file, filename: file.name, mime });
    setStatusMsg(`Staged rendered video for publish: ${file.name}`);
    setErrorMsg("");
  };

  const onLyricsFileUpload = (e: ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    if (file.size > MAX_LYRICS_FILE_BYTES) {
      setErrorMsg("Lyrics file exceeds the 100 KB limit.");
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      const txt = String(reader.result || "");
      setRawLyrics(txt);
      const parsed = parseLyricsInput(txt, duration);
      setLyrics(parsed);
      setStatusMsg(`Imported ${parsed.length} lyric lines from ${file.name}.`);
      setErrorMsg("");
    };
    reader.onerror = () => {
      setErrorMsg(`Could not read lyrics file: ${file.name}`);
    };
    reader.readAsText(file);
  };

  const applyRawLyrics = () => {
    const parsed = parseLyricsInput(rawLyrics, duration);
    setLyrics(parsed);
    setStatusMsg(parsed.length ? `Timed ${parsed.length} lyric lines.` : "Paste lyrics above to time them.");
  };

  const runAutoTimestamp = async (mode: "gemini" | "even") => {
    setErrorMsg("");
    setSttBusy(true);
    try {
      let audioBase64: string | undefined;
      let audioMime: string | undefined;
      if (mode === "gemini") {
        if (!audioFile) {
          throw new Error("Upload an audio file in Step 1 first (or use Even Spacing).");
        }
        const maxBytes = serverCfg?.stt.max_audio_bytes ?? 12 * 1024 * 1024;
        if (audioFile.size > maxBytes) {
          throw new Error(`Audio exceeds the ${Math.round(maxBytes / (1024 * 1024))} MB proxy limit.`);
        }
        audioBase64 = await fileToBase64(audioFile);
        audioMime = audioFile.type || "audio/mpeg";
      }
      const res = await LyricVideoApi.stt({
        mode,
        lyrics: rawLyrics,
        duration,
        audio_base64: audioBase64,
        audio_mime: audioMime,
        api_key: byokKey.trim() || undefined,
      });
      setLyrics(res.lyrics);
      setStatusMsg(`Synced ${res.lyrics.length} lines (${res.model}).`);
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Auto-timestamp failed.");
    } finally {
      setSttBusy(false);
    }
  };

  const togglePlay = async () => {
    const el = audioRef.current;
    if (!el || !audioUrl) {
      if (isPlaying) {
        setIsPlaying(false);
      } else {
        const start = getStartTimeForPlay(currentTimeRef.current, duration);
        if (start !== currentTimeRef.current) {
          currentTimeRef.current = start;
          setCurrentTime(start);
        }
        setIsPlaying(true);
      }
      return;
    }
    if (el.paused) {
      setErrorMsg("");
      try {
        ensureAudioGraph(el);
        await el.play();
        setIsPlaying(true);
      } catch (err) {
        setIsPlaying(false);
        setErrorMsg(err instanceof Error ? err.message : "Audio playback failed.");
      }
    } else {
      el.pause();
      setIsPlaying(false);
    }
  };

  const toggleRecordVideo = () => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    if (isRecording && recorderRef.current) {
      try {
        recorderRef.current.stop();
      } catch {
        recordStreamRef.current?.getTracks().forEach((t) => t.stop());
        recordStreamRef.current = null;
      }
      setIsRecording(false);
      return;
    }
    if (typeof MediaRecorder === "undefined") {
      setErrorMsg("MediaRecorder is not supported in this browser.");
      return;
    }
    setErrorMsg("");
    let combinedStream: MediaStream | null = null;
    try {
      const videoStream = canvas.captureStream(30);
      const tracks: MediaStreamTrack[] = [...videoStream.getVideoTracks()];
      if (audioRef.current && audioUrl) {
        ensureAudioGraph(audioRef.current);
        const audioTracks = audioDestRef.current?.stream.getAudioTracks() ?? [];
        tracks.push(...audioTracks);
      }
      combinedStream = new MediaStream(tracks);
      recordStreamRef.current = combinedStream;

      const mimeCandidates = [
        "video/mp4",
        "video/webm;codecs=vp9,opus",
        "video/webm;codecs=vp8,opus",
        "video/webm",
      ];
      const supportedMime =
        typeof MediaRecorder.isTypeSupported === "function"
          ? mimeCandidates.find((m) => MediaRecorder.isTypeSupported(m))
          : undefined;

      const rec = supportedMime
        ? new MediaRecorder(combinedStream, { mimeType: supportedMime })
        : new MediaRecorder(combinedStream);
      const chunks: BlobPart[] = [];
      rec.ondataavailable = (ev) => { if (ev.data.size > 0) chunks.push(ev.data); };
      rec.onstop = () => {
        const outMime = rec.mimeType || supportedMime || "video/webm";
        const ext = outMime.includes("mp4") ? "mp4" : "webm";
        const blob = new Blob(chunks, { type: outMime });
        const slug = songTitle.toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "") || "artaquest-lyric-video";
        const filename = `${slug}.${ext}`;
        setRenderedVideo({ blob, filename, mime: outMime });
        triggerDownload(blob, filename);
        setStatusMsg(`Exported & staged ${filename} for publishing.`);
        combinedStream?.getTracks().forEach((t) => t.stop());
        recordStreamRef.current = null;
        recorderRef.current = null;
      };
      recorderRef.current = rec;
      rec.start();
      setIsRecording(true);
      setStatusMsg("Recording video from live canvas...");
    } catch (err) {
      combinedStream?.getTracks().forEach((t) => t.stop());
      recordStreamRef.current = null;
      recorderRef.current = null;
      setIsRecording(false);
      setErrorMsg(err instanceof Error ? err.message : "Video recording is not supported in this browser.");
    }
  };

  const exportReleaseBundle = async () => {
    const slug = songTitle.toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "") || "artaquest";
    const srt = buildSrt(lyrics, duration);
    const lrc = buildLrc(lyrics);
    const payload = JSON.stringify({ trackId, songTitle, artist, lyricY, release: releaseKit }, null, 2);
    const files: { name: string; data: Uint8Array | string }[] = [
      { name: `${slug}/captions.srt`, data: srt },
      { name: `${slug}/lyrics.lrc`, data: lrc },
      { name: `${slug}/release-kit.json`, data: payload },
    ];
    const canvas = canvasRef.current;
    if (canvas) {
      const pngBlob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/png"));
      if (pngBlob) {
        files.push({ name: `${slug}/thumbnail.png`, data: new Uint8Array(await pngBlob.arrayBuffer()) });
      }
    }
    triggerDownload(buildZipBlob(files), `${slug}-release-bundle.zip`);
    setStatusMsg(`Exported ${slug}-release-bundle.zip`);
  };

  const runOfficialPublish = async () => {
    setErrorMsg("");
    if (selectedOfficial.length === 0) {
      setErrorMsg("Select at least one official channel to publish.");
      return;
    }
    if (!renderedVideo) {
      setErrorMsg("Record a lyric video first or attach a rendered MP4/WebM file before publishing.");
      return;
    }
    setPublishingOfficial(true);
    setStatusMsg(`Uploading ${renderedVideo.filename} to ${selectedOfficial.length} selected channel(s)...`);
    try {
      let thumbBlob: Blob | null = null;
      const canvas = canvasRef.current;
      if (canvas) {
        thumbBlob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/png"));
      }
      const captions: Partial<Record<PlatformKey, string>> = {};
      for (const p of selectedOfficial) {
        captions[p] = releaseKit[p]?.caption || songTitle;
      }
      const res = await LyricVideoApi.publishOfficial({
        platforms: selectedOfficial,
        title: songTitle,
        caption: releaseKit[selectedOfficial[0]]?.caption || songTitle,
        captions,
        privacy: ytPrivacy,
        video: renderedVideo.blob,
        videoFilename: renderedVideo.filename,
        thumbnail: thumbBlob,
      });
      setOfficialResults(res.results);
      const pubCount = res.summary?.published ?? Object.values(res.results).filter((r) => r.status === "published").length;
      setStatusMsg(`Publish finished: ${pubCount} of ${selectedOfficial.length} selected channel(s) published.`);
    } catch (err) {
      setErrorMsg(err instanceof Error ? err.message : "Official publish failed.");
    } finally {
      setPublishingOfficial(false);
    }
  };

  const activeCopy = releaseKit[activePlatform];

  return (
    <div className="mx-auto flex max-w-6xl flex-col gap-5 px-4 py-6 text-ink">
      <header className="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-4">
        <div>
          <p className="text-xs font-semibold uppercase tracking-widest text-yang">ArtaQuest Studio</p>
          <h1 className="text-2xl font-bold tracking-tight">Lyric Video Producer</h1>
          <p className="mt-1 text-sm text-ink-2">
            Open audio-reactive lyric video studio &amp; programmatic notebook pipeline. Supply your own lyrics and audio at runtime.
          </p>
        </div>
        <div className="flex items-center gap-2">
          {([1, 2, 3] as Step[]).map((s) => (
            <button
              key={s}
              type="button"
              onClick={() => setStep(s)}
              className={`rounded-lg border px-3 py-1.5 text-xs font-semibold transition ${
                step === s ? "border-yang bg-space-3 text-ink" : "border-line bg-space-2 text-ink-3 hover:text-ink"
              }`}
            >
              {s === 1 ? "1. Track" : s === 2 ? "2. Lyrics" : "3. Publish"}
            </button>
          ))}
        </div>
      </header>

      {errorMsg && (
        <div role="alert" className="rounded-lg border border-red-500/40 bg-red-500/10 px-4 py-2.5 text-sm text-red-300">
          {errorMsg}
        </div>
      )}
      {statusMsg && !errorMsg && (
        <div className="rounded-lg border border-line bg-space-2 px-4 py-2 text-xs text-ink-2">
          {statusMsg}
        </div>
      )}

      {/* Container-aware workspace split, not `lg:grid-cols-12`: `AppShell` introduces the 330px
          right rail at `lg` (1024px), leaving `#aq-content-col` ~366px at 1024px and ~410px at
          1100px. Stay stacked until this workspace container is at least 48rem (768px) wide, so
          the 7:5 split always gives the preview >= 435px and the control panel >= 310px (#533). */}
      <div className="@container">
        <div className="grid grid-cols-1 gap-5 @[48rem]:grid-cols-12">
          {/* Live Canvas Preview */}
          <section className="flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-space-2 p-4 @[48rem]:col-span-7">
          <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
            <span className="font-semibold" style={{ color: track.color }}>
              Track {getTrackNum(track.id)}/09 · #{track.id} {track.archetype} ({track.factionLabel})
            </span>
            <div className="flex items-center gap-1.5">
              {(["16:9", "9:16", "1:1"] as AspectRatio[]).map((r) => (
                <button
                  key={r}
                  type="button"
                  onClick={() => setAspect(r)}
                  className={`rounded border px-2 py-0.5 text-[11px] ${
                    aspect === r ? "border-yang bg-space-3 text-ink" : "border-line text-ink-3"
                  }`}
                >
                  {r}
                </button>
              ))}
              <select
                aria-label="Resolution"
                value={resolution}
                onChange={(e) => setResolution(Number(e.target.value) === 1080 ? 1080 : 720)}
                className="rounded border border-line bg-space-1 px-2 py-0.5 text-[11px] text-ink"
              >
                <option value={720}>720p</option>
                <option value={1080}>1080p</option>
              </select>
            </div>
          </div>

          <div className="flex items-center justify-center overflow-hidden rounded-lg border border-line bg-black">
            <canvas ref={canvasRef} className="max-h-[420px] w-full object-contain" />
          </div>

          <audio
            ref={audioRef}
            src={audioUrl || undefined}
            onLoadedMetadata={(e) => setDuration(e.currentTarget.duration || 36)}
            onTimeUpdate={(e) => {
              const t = e.currentTarget.currentTime;
              currentTimeRef.current = t;
              setCurrentTime(t);
            }}
            onEnded={() => setIsPlaying(false)}
          />

          <div className="flex flex-wrap items-center gap-3">
            <button
              type="button"
              onClick={togglePlay}
              className="rounded-lg bg-yang px-3.5 py-1.5 text-xs font-bold text-black hover:opacity-90"
            >
              {isPlaying ? "Pause" : "Play Preview"}
            </button>
            <input
              type="range"
              aria-label="Seek timeline"
              min={0}
              max={duration}
              step={0.1}
              value={currentTime}
              onChange={(e) => {
                const v = clampTimelineTime(Number(e.target.value), duration);
                currentTimeRef.current = v;
                setCurrentTime(v);
                if (audioUrl && audioRef.current) audioRef.current.currentTime = v;
              }}
              className="flex-1"
            />
            <span className="font-mono text-xs text-ink-3">
              {currentTime.toFixed(1)}s / {duration.toFixed(1)}s
            </span>
            <button
              type="button"
              onClick={toggleRecordVideo}
              className={`rounded-lg border px-3 py-1.5 text-xs font-semibold ${
                isRecording ? "border-red-400 bg-red-500/20 text-red-200" : "border-line bg-space-3 text-ink"
              }`}
            >
              {isRecording ? "Stop & Save Video" : "Record Video"}
            </button>
          </div>
        </section>

        {/* 3-Step Control Panel */}
        <section className="flex min-w-0 flex-col gap-4 rounded-xl border border-line bg-space-2 p-4 @[48rem]:col-span-5">
          {step === 1 && (
            <>
              <h2 className="text-sm font-bold uppercase tracking-wider text-ink-2">1. Track &amp; Media</h2>
              {/* Intrinsic auto-fit tracks instead of fixed `grid-cols-3` so track buttons never
                  crush below 7.5rem (~120px) inside narrow panels or on phones (#533). */}
              <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,7.5rem),1fr))] gap-1.5">
                {SONG_SEQUENCE.map((cid, idx) => {
                  const ch = TREE_CHARACTERS[cid];
                  const active = cid === trackId;
                  return (
                    <button
                      key={cid}
                      type="button"
                      onClick={() => selectTrack(cid)}
                      className="min-w-0 rounded-lg border px-2 py-2 text-left text-xs transition"
                      style={{
                        borderColor: active ? ch.color : "var(--color-line)",
                        backgroundColor: active ? `${ch.color}22` : "transparent",
                      }}
                    >
                      <div className="font-mono text-[10px] text-ink-3">
                        {String(idx + 1).padStart(2, "0")} · #{cid}
                      </div>
                      <div className="truncate font-semibold" style={{ color: ch.color }}>
                        {ch.archetype}
                      </div>
                    </button>
                  );
                })}
              </div>

              <div className="space-y-2 text-xs">
                <label className="block">
                  <span className="text-ink-3">Upload Audio Track (MP3 / WAV / OGG / M4A)</span>
                  <input type="file" accept="audio/*" onChange={onAudioUpload} className="mt-1 block w-full text-xs" />
                </label>
                <label className="block">
                  <span className="text-ink-3">Optional 16:9 Artwork Image</span>
                  <input type="file" accept="image/*" onChange={onArtworkUpload} className="mt-1 block w-full text-xs" />
                </label>
                <label className="block">
                  <span className="text-ink-3">Lower-Third Lyric Position ({lyricY}%)</span>
                  <input
                    type="range"
                    min={60}
                    max={94}
                    value={lyricY}
                    onChange={(e) => setLyricY(Number(e.target.value))}
                    className="mt-1 block w-full"
                  />
                </label>
              </div>
            </>
          )}

          {step === 2 && (
            <>
              <h2 className="text-sm font-bold uppercase tracking-wider text-ink-2">2. Runtime Lyrics &amp; Auto-Sync</h2>
              <p className="text-xs text-ink-3">
                Paste plain text, <code>.lrc</code> timestamps, or import a local file. Lyrics stay on your device or in transient sync requests.
              </p>
              <input type="file" accept=".txt,.lrc,.json" onChange={onLyricsFileUpload} className="text-xs" />
              <textarea
                rows={7}
                value={rawLyrics}
                onChange={(e) => setRawLyrics(e.target.value)}
                placeholder={"Paste your lyrics here (one line per cue, or [00:12.50] LRC format).\nUse | for left | right split lines."}
                className="w-full rounded-lg border border-line bg-space-1 p-2.5 font-mono text-xs text-ink"
              />
              <div className="flex flex-wrap gap-2">
                <button
                  type="button"
                  onClick={applyRawLyrics}
                  className="rounded-lg border border-line bg-space-3 px-3 py-1.5 text-xs font-semibold"
                >
                  Apply / Even Time
                </button>
                <button
                  type="button"
                  disabled={sttBusy}
                  onClick={() => runAutoTimestamp("even")}
                  className="rounded-lg border border-line bg-space-3 px-3 py-1.5 text-xs font-semibold disabled:opacity-50"
                >
                  API Even Sync
                </button>
                <button
                  type="button"
                  disabled={sttBusy}
                  onClick={() => runAutoTimestamp("gemini")}
                  className="rounded-lg bg-yang px-3 py-1.5 text-xs font-bold text-black disabled:opacity-50"
                >
                  {sttBusy ? "Syncing..." : "Gemini STT Sync"}
                </button>
              </div>
              <details className="rounded-lg border border-line bg-space-1 p-2.5 text-xs">
                <summary className="cursor-pointer font-semibold text-ink-2">Optional BYOK Gemini API Key</summary>
                <input
                  type="password"
                  value={byokKey}
                  onChange={(e) => setByokKey(e.target.value)}
                  placeholder="Optional: use your own Gemini key instead of the rate-limited server proxy"
                  className="mt-2 w-full rounded border border-line bg-space-2 px-2 py-1 font-mono text-xs"
                  autoComplete="off"
                />
              </details>
              <div className="max-h-40 space-y-1 overflow-y-auto rounded-lg border border-line bg-space-1 p-2 text-xs">
                {lyrics.length === 0 ? (
                  <p className="text-ink-3">No timed cues yet.</p>
                ) : (
                  lyrics.map((c) => (
                    <div key={c.id} className="flex items-center gap-2 font-mono">
                      <span className="w-12 text-yang">{c.time.toFixed(1)}s</span>
                      <span className="flex-1 truncate">{c.text}</span>
                    </div>
                  ))
                )}
              </div>
            </>
          )}

          {step === 3 && (
            <>
              <h2 className="text-sm font-bold uppercase tracking-wider text-ink-2">3. Export &amp; Publish</h2>
              {/* Intrinsic auto-fit tracks instead of fixed `grid-cols-2` so title/artist inputs
                  stack cleanly below 10rem per field on narrow panels (#533). */}
              <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10rem),1fr))] gap-2 text-xs">
                <input
                  type="text"
                  value={songTitle}
                  onChange={(e) => setSongTitle(e.target.value)}
                  placeholder="Song title"
                  className="min-w-0 w-full rounded border border-line bg-space-1 px-2.5 py-1.5"
                />
                <input
                  type="text"
                  value={artist}
                  onChange={(e) => setArtist(e.target.value)}
                  placeholder="Artist"
                  className="min-w-0 w-full rounded border border-line bg-space-1 px-2.5 py-1.5"
                />
              </div>

              <div className="flex flex-wrap gap-2">
                <button
                  type="button"
                  onClick={exportReleaseBundle}
                  className="rounded-lg bg-yang px-3 py-1.5 text-xs font-bold text-black"
                >
                  Download Release Bundle (.zip)
                </button>
                <button
                  type="button"
                  onClick={() => triggerDownload(new Blob([buildSrt(lyrics, duration)], { type: "text/plain" }), "captions.srt")}
                  className="rounded-lg border border-line bg-space-3 px-3 py-1.5 text-xs font-semibold"
                >
                  .SRT
                </button>
                <button
                  type="button"
                  onClick={() => triggerDownload(new Blob([buildLrc(lyrics)], { type: "text/plain" }), "lyrics.lrc")}
                  className="rounded-lg border border-line bg-space-3 px-3 py-1.5 text-xs font-semibold"
                >
                  .LRC
                </button>
              </div>

              <div className="flex flex-wrap gap-1.5">
                {PLATFORMS.map((p) => (
                  <button
                    key={p.key}
                    type="button"
                    onClick={() => setActivePlatform(p.key)}
                    className={`rounded border px-2 py-1 text-[11px] ${
                      activePlatform === p.key ? "border-yang bg-space-3 text-ink" : "border-line text-ink-3"
                    }`}
                  >
                    {shortPlatformLabel(p)}
                  </button>
                ))}
              </div>

              <div className="space-y-1.5 rounded-lg border border-line bg-space-1 p-3 text-xs">
                <div className="font-semibold">{activeCopy.name}</div>
                <div className="text-ink-3">{activeCopy.specs}</div>
                <pre className="max-h-28 overflow-y-auto whitespace-pre-wrap rounded bg-space-2 p-2 font-mono text-[11px]">
                  {activeCopy.caption}
                </pre>
                <div className="flex flex-wrap items-center gap-2 pt-1">
                  <button
                    type="button"
                    onClick={() => {
                      navigator.clipboard?.writeText(activeCopy.caption).catch(() => { /* ignore */ });
                      setStatusMsg(`Copied ${activeCopy.name} caption.`);
                    }}
                    className="rounded border border-line bg-space-3 px-2.5 py-1 text-[11px] font-semibold"
                  >
                    Copy Caption
                  </button>
                  <a
                    href={activeCopy.launchUrl}
                    target="_blank"
                    rel="noreferrer"
                    className="rounded border border-yin px-2.5 py-1 text-[11px] font-semibold text-yin"
                  >
                    Open Platform Studio
                  </a>
                </div>
              </div>

              {serverCfg?.can_official_publish && (
                <div className="space-y-2.5 rounded-lg border border-yang/40 bg-yang/5 p-3 text-xs">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="font-bold text-yang">Admin: Official ArtaQuest Channels</span>
                    <select
                      aria-label="YouTube Privacy"
                      value={ytPrivacy}
                      onChange={(e) => setYtPrivacy(e.target.value as "unlisted" | "public" | "private")}
                      className="rounded border border-line bg-space-1 px-2 py-0.5 text-[11px] text-ink"
                    >
                      <option value="unlisted">YT: Unlisted</option>
                      <option value="public">YT: Public</option>
                      <option value="private">YT: Private</option>
                    </select>
                  </div>

                  <div className="space-y-1 rounded border border-line bg-space-1 p-2">
                    <div className="text-[11px] text-ink-2">
                      {renderedVideo
                        ? `Rendered video ready: ${renderedVideo.filename} (${(renderedVideo.blob.size / (1024 * 1024)).toFixed(2)} MB)`
                        : "No video staged yet — click Record Video above or attach a rendered MP4/WebM file:"}
                    </div>
                    <input
                      type="file"
                      accept="video/mp4,video/webm,video/quicktime"
                      onChange={onRenderedVideoAttach}
                      className="block w-full text-[11px]"
                    />
                  </div>

                  <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,9.5rem),1fr))] gap-1.5">
                    {PLATFORMS.map((p) => {
                      const st = officialStatus?.platforms?.[p.key];
                      const checked = selectedOfficial.includes(p.key);
                      const badge =
                        st?.mode === "local_export"
                          ? "Local"
                          : st?.configured
                            ? "Connected"
                            : "Not connected";
                      return (
                        <label key={p.key} className="flex min-w-0 items-center gap-1.5">
                          <input
                            type="checkbox"
                            className="shrink-0"
                            checked={checked}
                            onChange={(e) =>
                              setSelectedOfficial((prev) =>
                                e.target.checked ? [...prev, p.key] : prev.filter((k) => k !== p.key),
                              )
                            }
                          />
                          <span>
                            {shortPlatformLabel(p)} ({badge})
                          </span>
                        </label>
                      );
                    })}
                  </div>
                  <button
                    type="button"
                    disabled={publishingOfficial}
                    onClick={runOfficialPublish}
                    className="w-full rounded-lg bg-yang py-1.5 font-bold text-black disabled:opacity-50"
                  >
                    {publishingOfficial ? "Publishing to Official Channels..." : "Publish to Official Channels"}
                  </button>
                  {officialResults && Object.keys(officialResults).length > 0 && (
                    <div className="space-y-1.5 rounded bg-space-1 p-2 font-mono text-[10px] text-ink-2">
                      {Object.entries(officialResults).map(([k, v]) => (
                        <div key={k} className="flex flex-col gap-0.5 border-b border-line/40 pb-1 last:border-b-0 last:pb-0">
                          <div className="flex items-center justify-between gap-2">
                            <span className="font-bold uppercase">{k}</span>
                            <span
                              className={
                                v.status === "published"
                                  ? "text-emerald-400"
                                  : v.status === "not_connected" || v.status === "local_export_required"
                                    ? "text-amber-300"
                                    : "text-red-400"
                              }
                            >
                              {v.status}
                            </span>
                          </div>
                          {v.url && v.url.startsWith("https://") ? (
                            <a
                              href={v.url}
                              target="_blank"
                              rel="noreferrer"
                              className="break-all text-yin underline"
                            >
                              {v.url}
                            </a>
                          ) : (
                            <span className="break-words text-ink-3">{v.error || v.message || ""}</span>
                          )}
                        </div>
                      ))}
                    </div>
                  )}
                </div>
              )}
            </>
          )}
        </section>
        </div>
      </div>

      {isLoggedIn() && (
        <section className="mt-2 border-t border-line pt-6">
          <CreatorAutoPublishPanel kindFilter="lyric_video" compact />
        </section>
      )}
    </div>
  );
}
