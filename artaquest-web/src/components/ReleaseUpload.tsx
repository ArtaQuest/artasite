/**
 * Finished Release Upload studio form (#417).
 *
 * Posts `multipart/form-data` to `POST /wp-json/aq/v1/releases/ingest` (audio WAV/MP3 +
 * optional MP4 lyric video + optional JPG/PNG cover + optional `.ipynb` or Kaggle URL +
 * release metadata and `ai_generated` flag), then links directly to `/listen/{track_id}/`
 * with a one-click **Distribute** button (`POST /wp-json/aq/v1/releases/{id}/distribute`).
 */
import { useRef, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ApiError } from "../lib/api";
import { distributeRelease, ingestRelease } from "../lib/release-api";
import {
  DEFAULT_RELEASE_GENRE,
  DEFAULT_RELEASE_LANGUAGE,
  RELEASE_GENRES,
  RELEASE_LANGUAGES,
  formatDistributeSummary,
  safeListenPath,
  validateReleaseInput,
  type ReleaseDistributeResponse,
  type ReleaseIngestResponse,
} from "../lib/release-upload";
import { isLoggedIn, localePath } from "../lib/wp";
import {
  BackLink,
  Button,
  Card,
  CheckField,
  Field,
  Input,
  PageHero,
  Pill,
  Select,
  SignInGate,
  StatusNote,
  Textarea,
} from "./ui";

export function ReleaseUpload({ onUploaded }: { onUploaded?: (res: ReleaseIngestResponse) => void }) {
  const [title, setTitle] = useState("");
  const [artistName, setArtistName] = useState("");
  const [language, setLanguage] = useState<string>(DEFAULT_RELEASE_LANGUAGE);
  const [genre, setGenre] = useState<string>(DEFAULT_RELEASE_GENRE);
  const [caption, setCaption] = useState("");
  const [aiGenerated, setAiGenerated] = useState(true);
  const [publishNow, setPublishNow] = useState(false);
  const [notebookUrl, setNotebookUrl] = useState("");

  const [audioFile, setAudioFile] = useState<File | null>(null);
  const [videoFile, setVideoFile] = useState<File | null>(null);
  const [coverFile, setCoverFile] = useState<File | null>(null);
  const [notebookFile, setNotebookFile] = useState<File | null>(null);

  const [uploading, setUploading] = useState(false);
  const [distributing, setDistributing] = useState(false);
  const [err, setErr] = useState("");
  const [distErr, setDistErr] = useState("");
  const [result, setResult] = useState<ReleaseIngestResponse | null>(null);
  const [distResult, setDistResult] = useState<ReleaseDistributeResponse | null>(null);

  const formRef = useRef<HTMLFormElement>(null);

  const onSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setErr("");
    setDistErr("");
    const validationErr = validateReleaseInput({
      title,
      audio: audioFile,
      notebook_url: notebookUrl,
    });
    if (validationErr) {
      setErr(validationErr);
      return;
    }
    if (!audioFile) return;

    setUploading(true);
    setDistResult(null);
    try {
      const res = await ingestRelease({
        title,
        artist_name: artistName,
        language,
        genre,
        caption,
        ai_generated: aiGenerated,
        notebook_url: notebookUrl,
        publish_now: publishNow,
        audio: audioFile,
        video: videoFile,
        cover: coverFile,
        notebook_file: notebookFile,
      });
      setResult(res);
      onUploaded?.(res);
    } catch (ex) {
      setErr(ex instanceof ApiError ? ex.message : "Could not upload release. Please try again.");
    } finally {
      setUploading(false);
    }
  };

  const onDistribute = async () => {
    if (!result?.track_id || distributing) return;
    setDistErr("");
    setDistributing(true);
    try {
      const res = await distributeRelease(result.track_id);
      setDistResult(res);
    } catch (ex) {
      setDistErr(ex instanceof ApiError ? ex.message : "Could not queue distribution.");
    } finally {
      setDistributing(false);
    }
  };

  const resetForm = () => {
    setTitle("");
    setArtistName("");
    setLanguage(DEFAULT_RELEASE_LANGUAGE);
    setGenre(DEFAULT_RELEASE_GENRE);
    setCaption("");
    setAiGenerated(true);
    setPublishNow(false);
    setNotebookUrl("");
    setAudioFile(null);
    setVideoFile(null);
    setCoverFile(null);
    setNotebookFile(null);
    setErr("");
    setDistErr("");
    setResult(null);
    setDistResult(null);
    formRef.current?.reset();
  };

  const listenPath = result ? safeListenPath(result.public_url, result.track_id) : "";

  return (
    <Card className="flex flex-col gap-5 p-5 text-start">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h2 className="text-[18px] font-bold tracking-tight text-ink">Upload finished release</h2>
          <p className="mt-1 text-[13.5px] leading-relaxed text-ink-3">
            Upload your mastered audio (WAV/MP3) with optional lyric video (MP4), cover art (JPG/PNG),
            and notebook provenance (<code>.ipynb</code> or Kaggle URL), then distribute to official
            ArtaQuest channels and DistroKid.
          </p>
        </div>
        <Pill>Studio Release</Pill>
      </div>

      {err && <StatusNote error>{err}</StatusNote>}

      {result && (
        <div className="flex flex-col gap-3 rounded-card border border-yin-ink/40 bg-yin/[0.06] p-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <p className="text-[14px] font-bold text-ink">
                Release uploaded{" "}
                <span className="font-mono text-[12.5px] text-ink-3" data-ay-skip="1">
                  #{result.track_id}
                </span>
              </p>
              <p className="mt-0.5 text-[13px] text-ink-2">
                State: <strong data-ay-skip="1">{result.state || "review"}</strong>
                {result.notebook_id ? (
                  <>
                    {" "}
                    · Notebook{" "}
                    <Link
                      to={localePath(`/studio/nb/${result.notebook_id}`)}
                      className="font-semibold text-yin-ink hover:underline"
                      data-ay-skip="1"
                    >
                      #{result.notebook_id}
                    </Link>
                  </>
                ) : null}
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <Button href={localePath(listenPath)} variant="outline" size="sm">
                Open track page <span aria-hidden="true" className="inline-block rtl:-scale-x-100">→</span>
              </Button>
              <Button
                type="button"
                size="sm"
                onClick={() => void onDistribute()}
                disabled={distributing}
              >
                {distributing ? "Distributing…" : distResult ? "Distribute again" : "Distribute"}
              </Button>
              <Button type="button" variant="ghost" size="sm" onClick={resetForm}>
                Upload another
              </Button>
            </div>
          </div>

          {distErr && <StatusNote error>{distErr}</StatusNote>}

          {distResult && (
            <StatusNote>
              <span>{formatDistributeSummary(distResult)}</span>
              {distResult.queued_platforms && distResult.queued_platforms.length > 0 && (
                <span className="mt-1 block text-[12px] text-ink-3" data-ay-skip="1">
                  Outbox #{distResult.outbox_id ?? "—"} · {distResult.queued_platforms.join(", ")}
                </span>
              )}
            </StatusNote>
          )}
        </div>
      )}

      <form ref={formRef} onSubmit={(e) => void onSubmit(e)} className="flex flex-col gap-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Track title">
            <Input
              required
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              placeholder="e.g. Track 03 — Tokyo Dawn"
            />
          </Field>
          <Field label="Artist name" optional>
            <Input
              value={artistName}
              onChange={(e) => setArtistName(e.target.value)}
              placeholder="e.g. ArtaQuest"
            />
          </Field>
          <Field label="Language">
            <Select
              value={language}
              onChange={setLanguage}
              options={RELEASE_LANGUAGES.map((l) => ({ value: l, label: l }))}
            />
          </Field>
          <Field label="Genre">
            <Select
              value={genre}
              onChange={setGenre}
              options={RELEASE_GENRES.map((g) => ({ value: g, label: g }))}
            />
          </Field>
        </div>

        <Field label="Caption / release notes" optional>
          <Textarea
            rows={3}
            value={caption}
            onChange={(e) => setCaption(e.target.value)}
            placeholder="Short description, credits, and hashtags for social distribution…"
          />
        </Field>

        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Master audio (WAV or MP3)">
            <input
              type="file"
              required
              accept=".wav,.mp3,audio/wav,audio/x-wav,audio/mpeg"
              onChange={(e) => setAudioFile(e.target.files?.[0] ?? null)}
              className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-veil/10 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-ink"
            />
            {audioFile && (
              <p className="mt-1 text-[11.5px] text-ink-3" data-ay-skip="1">
                {audioFile.name} ({(audioFile.size / (1024 * 1024)).toFixed(2)} MB)
              </p>
            )}
          </Field>

          <Field label="Lyric / music video (MP4)" optional>
            <input
              type="file"
              accept=".mp4,video/mp4"
              onChange={(e) => setVideoFile(e.target.files?.[0] ?? null)}
              className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-veil/10 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-ink"
            />
            {videoFile && (
              <p className="mt-1 text-[11.5px] text-ink-3" data-ay-skip="1">
                {videoFile.name} ({(videoFile.size / (1024 * 1024)).toFixed(2)} MB)
              </p>
            )}
          </Field>

          <Field label="Cover art (JPG or PNG, 3000×3000 recommended)" optional>
            <input
              type="file"
              accept=".jpg,.jpeg,.png,image/jpeg,image/png"
              onChange={(e) => setCoverFile(e.target.files?.[0] ?? null)}
              className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-veil/10 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-ink"
            />
            {coverFile && (
              <p className="mt-1 text-[11.5px] text-ink-3" data-ay-skip="1">
                {coverFile.name}
              </p>
            )}
          </Field>

          <Field label="Notebook file (.ipynb)" optional>
            <input
              type="file"
              accept=".ipynb,application/x-ipynb+json,application/json"
              onChange={(e) => setNotebookFile(e.target.files?.[0] ?? null)}
              className="block w-full rounded-field border border-line bg-space-2 px-3 py-2 text-[13px] text-ink file:me-3 file:rounded-pill file:border-0 file:bg-veil/10 file:px-3 file:py-1 file:text-[12px] file:font-semibold file:text-ink"
            />
            {notebookFile && (
              <p className="mt-1 text-[11.5px] text-ink-3" data-ay-skip="1">
                {notebookFile.name}
              </p>
            )}
          </Field>
        </div>

        <Field label="Or Kaggle notebook URL" optional>
          <Input
            type="url"
            value={notebookUrl}
            onChange={(e) => setNotebookUrl(e.target.value)}
            placeholder="https://www.kaggle.com/code/your-handle/your-notebook"
          />
        </Field>

        <div className="flex flex-col gap-2 rounded-card border border-line bg-veil/[0.02] p-3.5">
          <CheckField checked={aiGenerated} onChange={setAiGenerated}>
            <strong>AI-generated release</strong> — mark this work as AI-generated so it enters the
            auto-publish outbox and distribution pipeline.
          </CheckField>
          <CheckField checked={publishNow} onChange={setPublishNow}>
            Publish track immediately on upload (otherwise saves in review state until you click
            Publish or Distribute).
          </CheckField>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <Button type="submit" disabled={uploading}>
            {uploading ? "Uploading release…" : "Upload release"}
          </Button>
          <span className="text-[12.5px] text-ink-3">
            Requires a WAV or MP3 master. Video, cover art, and notebook are optional.
          </span>
        </div>
      </form>
    </Card>
  );
}

/** Standalone page wrapper mounted at `/studio/release`. */
export function ReleaseUploadPage() {
  if (!isLoggedIn()) {
    return (
      <main className="mx-auto w-full max-w-3xl px-4 py-16">
        <SignInGate
          title="Upload release"
          body="Sign in to upload a finished music release and distribute it to ArtaQuest channels."
        />
      </main>
    );
  }

  return (
    <main className="mx-auto flex w-full max-w-4xl flex-col gap-5 px-4 py-8">
      <BackLink href={localePath("/studio/")}>Back to Studio</BackLink>
      <PageHero
        eyebrow="Studio · Release"
        title="Upload & distribute a finished release"
        lede="Attach your mastered audio, lyric video, cover art, and notebook provenance, then publish and queue distribution in one click."
      />
      <ReleaseUpload />
    </main>
  );
}

export default ReleaseUpload;
