/**
 * Finished Release Upload studio form (#417, #450).
 *
 * Posts `multipart/form-data` to `POST /wp-json/aq/v1/releases/ingest` with audio (required),
 * optional master video (MP4), optional 9:16 vertical short video (MP4), cover art (JPG/PNG),
 * notebook (`.ipynb` or Kaggle URL), optional scheduled `publish_at` (>=24h in advance),
 * and metadata, then links to `/listen/{track_id}/` with a one-click **Distribute** button.
 */
import { useState, type ChangeEvent, type FormEvent } from "react";
import { ApiError } from "../lib/api";
import { distributeRelease, ingestRelease } from "../lib/release-api";
import {
  RELEASE_GENRES,
  RELEASE_LANGUAGES,
  formatDistributeSummary,
  minScheduleDatetimeLocal,
  releaseListenPath,
  validatePublishAt,
  type ReleaseDistributeResponse,
  type ReleaseIngestResponse,
} from "../lib/release";
import { localePath } from "../lib/wp";
import { Button, Card, CheckField, Field, Input, Pill, Select, StatusNote, Textarea } from "./ui";

export function ReleaseUpload({ onUploaded }: { onUploaded?: (res: ReleaseIngestResponse) => void }) {
  const [title, setTitle] = useState("");
  const [artistName, setArtistName] = useState("");
  const [language, setLanguage] = useState<string>("English");
  const [genre, setGenre] = useState<string>("Electronic");
  const [caption, setCaption] = useState("");
  const [aiGenerated, setAiGenerated] = useState(true);
  const [publishNow, setPublishNow] = useState(true);
  const [scheduleEnabled, setScheduleEnabled] = useState(false);
  const [scheduleLocal, setScheduleLocal] = useState("");
  const [notebookUrl, setNotebookUrl] = useState("");

  const [audioFile, setAudioFile] = useState<File | null>(null);
  const [videoFile, setVideoFile] = useState<File | null>(null);
  const [shortVideoFile, setShortVideoFile] = useState<File | null>(null);
  const [coverFile, setCoverFile] = useState<File | null>(null);
  const [notebookFile, setNotebookFile] = useState<File | null>(null);

  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const [uploaded, setUploaded] = useState<ReleaseIngestResponse | null>(null);

  const [distBusy, setDistBusy] = useState(false);
  const [distErr, setDistErr] = useState("");
  const [distRes, setDistRes] = useState<ReleaseDistributeResponse | null>(null);

  const pickFile = (setter: (f: File | null) => void) => (e: ChangeEvent<HTMLInputElement>) => {
    setter(e.target.files?.[0] ?? null);
    setErr("");
  };

  const onSubmit = async (e: FormEvent) => {
    e.preventDefault();
    if (busy) return;
    if (!title.trim()) {
      setErr("Give the release a title.");
      return;
    }
    if (!audioFile) {
      setErr("Attach a WAV or MP3 audio file.");
      return;
    }
    let publishAtIso: string | undefined;
    if (scheduleEnabled) {
      const check = validatePublishAt(scheduleLocal);
      if (!check.ok) {
        setErr(check.error);
        return;
      }
      publishAtIso = check.iso;
    }
    setBusy(true);
    setErr("");
    setDistRes(null);
    setDistErr("");
    try {
      const res = await ingestRelease({
        title: title.trim(),
        artist_name: artistName.trim() || undefined,
        language,
        genre,
        caption: caption.trim() || undefined,
        ai_generated: aiGenerated,
        publish_now: scheduleEnabled ? false : publishNow,
        publish_at: publishAtIso,
        notebook_url: notebookUrl.trim() || undefined,
        audio: audioFile,
        audioFilename: audioFile.name,
        video: videoFile,
        videoFilename: videoFile?.name,
        short_video: shortVideoFile,
        shortVideoFilename: shortVideoFile?.name,
        cover: coverFile,
        coverFilename: coverFile?.name,
        notebook_file: notebookFile,
        notebookFilename: notebookFile?.name,
      });
      setUploaded(res);
      onUploaded?.(res);
    } catch (ex) {
      setErr(ex instanceof ApiError ? ex.message : ex instanceof Error ? ex.message : "Release upload failed.");
    } finally {
      setBusy(false);
    }
  };

  const onDistribute = async () => {
    if (!uploaded || distBusy) return;
    setDistBusy(true);
    setDistErr("");
    try {
      const res = await distributeRelease(uploaded.track_id);
      setDistRes(res);
    } catch (ex) {
      setDistErr(ex instanceof ApiError ? ex.message : ex instanceof Error ? ex.message : "Could not queue distribution.");
    } finally {
      setDistBusy(false);
    }
  };

  const resetForm = () => {
    setTitle("");
    setArtistName("");
    setCaption("");
    setNotebookUrl("");
    setScheduleEnabled(false);
    setScheduleLocal("");
    setAudioFile(null);
    setVideoFile(null);
    setShortVideoFile(null);
    setCoverFile(null);
    setNotebookFile(null);
    setUploaded(null);
    setDistRes(null);
    setErr("");
    setDistErr("");
  };

  if (uploaded) {
    const listenPath = uploaded.public_url || releaseListenPath(uploaded.track_id);
    const listenHref = localePath(listenPath);
    const isScheduled = Boolean(uploaded.publish_at);
    return (
      <Card className="flex flex-col gap-4 p-5 text-start">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <p className="text-[12px] font-semibold uppercase tracking-[0.14em] text-yang">
              {isScheduled ? "Release scheduled" : "Release uploaded"}
            </p>
            <h2 className="mt-0.5 text-[18px] font-bold text-ink" data-ay-skip="1">
              {title || `Track #${uploaded.track_id}`}
            </h2>
          </div>
          <Pill>{uploaded.state || (isScheduled ? "scheduled" : "Uploaded")}</Pill>
        </div>

        <p className="text-[13.5px] leading-relaxed text-ink-2">
          {isScheduled ? (
            <>
              Scheduled to publish on ArtaQuest at{" "}
              <strong className="text-ink" data-ay-skip="1">{uploaded.publish_at}</strong>{" "}
              (stays private until launch; permalink{" "}
              <a href={listenHref} className="font-semibold text-yin-ink hover:underline" data-ay-skip="1">
                {listenPath}
              </a>
              )
            </>
          ) : (
            <>
              Your release is live at{" "}
              <a href={listenHref} className="font-semibold text-yin-ink hover:underline" data-ay-skip="1">
                {listenPath}
              </a>
            </>
          )}
          {uploaded.notebook_id ? (
            <>
              {" "}· linked notebook <span data-ay-skip="1">#{uploaded.notebook_id}</span>
            </>
          ) : null}
          .
        </p>

        {distErr && <StatusNote error>{distErr}</StatusNote>}

        {distRes && (
          <StatusNote>
            <span data-ay-skip="1">{formatDistributeSummary(distRes)}</span>
          </StatusNote>
        )}

        <div className="flex flex-wrap items-center gap-3">
          <Button href={listenPath}>
            Open /listen/<span data-ay-skip="1">{uploaded.track_id}</span>
          </Button>
          <Button
            variant={distRes ? "outline" : "primaryYin"}
            onClick={() => void onDistribute()}
            disabled={distBusy}
          >
            {distBusy
              ? "Queueing…"
              : distRes
                ? "Distribute again"
                : isScheduled
                  ? "Schedule distribution"
                  : "Distribute"}
          </Button>
          <Button variant="ghost" onClick={resetForm}>
            Upload another release
          </Button>
        </div>
      </Card>
    );
  }

  return (
    <Card as="form" onSubmit={onSubmit} className="flex flex-col gap-4 p-5 text-start">
      <div>
        <p className="text-[12px] font-semibold uppercase tracking-[0.14em] text-yang">Release studio</p>
        <h2 className="mt-0.5 text-[18px] font-bold text-ink">Upload a finished release</h2>
        <p className="mt-1 text-[13.5px] leading-relaxed text-ink-3">
          Upload finished audio (WAV/MP3), optional lyric video (MP4), optional 9:16 vertical short (MP4), cover art,
          and reproducibility notebook to create a <code data-ay-skip="1">/listen/{"{id}"}/</code> page ready for
          server-side scheduled or one-click distribution.
        </p>
      </div>

      {err && <StatusNote error>{err}</StatusNote>}

      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Title" required className="sm:col-span-2">
          <Input
            value={title}
            onChange={(e) => { setTitle(e.target.value); setErr(""); }}
            placeholder="Track title"
            required
          />
        </Field>
        <Field label="Artist name" optional>
          <Input
            value={artistName}
            onChange={(e) => setArtistName(e.target.value)}
            placeholder="Defaults to your profile name"
          />
        </Field>
        <Field label="Language">
          <Select
            value={language}
            onChange={setLanguage}
            options={RELEASE_LANGUAGES}
            skipOptions
          />
        </Field>
        <Field label="Genre">
          <Select
            value={genre}
            onChange={setGenre}
            options={RELEASE_GENRES}
            skipOptions
          />
        </Field>
        <Field label="Kaggle notebook URL" optional>
          <Input
            type="url"
            value={notebookUrl}
            onChange={(e) => setNotebookUrl(e.target.value)}
            placeholder="https://www.kaggle.com/code/…"
          />
        </Field>
      </div>

      <Field label="Release caption" optional>
        <Textarea
          rows={3}
          value={caption}
          onChange={(e) => setCaption(e.target.value)}
          placeholder="Short release note or social caption for auto-published posts"
        />
      </Field>

      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Audio (WAV or MP3)" required>
          <input
            type="file"
            accept=".wav,.mp3,audio/wav,audio/mpeg,audio/*"
            onChange={pickFile(setAudioFile)}
            className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-yang/15 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-yang"
          />
          {audioFile && <span className="text-[12px] text-ink-3" data-ay-skip="1">{audioFile.name}</span>}
        </Field>
        <Field label="Master video (16:9 MP4)" optional>
          <input
            type="file"
            accept=".mp4,video/mp4"
            onChange={pickFile(setVideoFile)}
            className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-veil/10 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-ink-2"
          />
          {videoFile && <span className="text-[12px] text-ink-3" data-ay-skip="1">{videoFile.name}</span>}
        </Field>
        <Field label="Short video (9:16 vertical MP4)" optional>
          <input
            type="file"
            accept=".mp4,video/mp4"
            onChange={pickFile(setShortVideoFile)}
            className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-veil/10 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-ink-2"
          />
          <span className="text-[11.5px] text-ink-3">
            Used for YouTube Shorts, Instagram Reels, and TikTok.
          </span>
          {shortVideoFile && <span className="text-[12px] text-ink-3" data-ay-skip="1">{shortVideoFile.name}</span>}
        </Field>
        <Field label="Cover art (JPG or PNG)" optional>
          <input
            type="file"
            accept=".jpg,.jpeg,.png,image/jpeg,image/png"
            onChange={pickFile(setCoverFile)}
            className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-veil/10 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-ink-2"
          />
          {coverFile && <span className="text-[12px] text-ink-3" data-ay-skip="1">{coverFile.name}</span>}
        </Field>
        <Field label="Notebook file (.ipynb)" optional className="sm:col-span-2">
          <input
            type="file"
            accept=".ipynb,application/x-ipynb+json,application/json"
            onChange={pickFile(setNotebookFile)}
            className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-veil/10 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-ink-2"
          />
          {notebookFile && <span className="text-[12px] text-ink-3" data-ay-skip="1">{notebookFile.name}</span>}
        </Field>
      </div>

      <div className="flex flex-wrap gap-5 pt-1">
        <CheckField checked={aiGenerated} onChange={setAiGenerated}>
          AI-generated release (eligible for auto-publish &amp; revenue share)
        </CheckField>
        <CheckField
          checked={scheduleEnabled}
          onChange={(next) => {
            setScheduleEnabled(next);
            if (next && !scheduleLocal) {
              setScheduleLocal(minScheduleDatetimeLocal());
            }
            setErr("");
          }}
        >
          Schedule release (≥24h in advance)
        </CheckField>
        {!scheduleEnabled && (
          <CheckField checked={publishNow} onChange={setPublishNow}>
            Publish immediately on ArtaQuest
          </CheckField>
        )}
      </div>

      {scheduleEnabled && (
        <Field label="Scheduled publish date & time" required>
          <Input
            type="datetime-local"
            min={minScheduleDatetimeLocal()}
            value={scheduleLocal}
            onChange={(e) => { setScheduleLocal(e.target.value); setErr(""); }}
            required
          />
          <span className="text-[12px] leading-relaxed text-ink-3">
            Releases must be submitted at least 24 hours in advance (next day at earliest) so DistroKid (~24–28h
            Spotify/Apple Music ingestion) and social platforms publish in synchrony.
          </span>
        </Field>
      )}

      <div className="flex flex-wrap items-center gap-3 pt-1">
        <Button type="submit" disabled={busy || !title.trim() || !audioFile}>
          {busy ? "Uploading release…" : scheduleEnabled ? "Schedule release" : "Upload release"}
        </Button>
      </div>
    </Card>
  );
}
