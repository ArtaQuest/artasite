import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ApiError } from "../lib/api";
import {
  getDistroKidJobs,
  retryDistroKidJob,
  type DistroKidJob,
  type DistroKidJobsResponse,
} from "../lib/distrokid-api";
import {
  canRetryDistroKidJob,
  formatDistroKidSummary,
  getDistroKidStatusMeta,
  safeDistroKidHref,
  type DistroKidStatusTone,
} from "../lib/distrokid-status";
import { localePath, uiLocale } from "../lib/wp";
import { Button, Card, Pill, StatusNote, cx } from "./ui";

function toneClass(tone: DistroKidStatusTone): string {
  switch (tone) {
    case "success":
      return "text-yang";
    case "info":
      return "text-yin-ink";
    case "warn":
      return "text-amber-300";
    case "danger":
      return "text-rose-400";
    default:
      return "text-ink-2";
  }
}

function fmtDate(ts: number): string {
  if (!ts) return "";
  return new Date(ts * 1000).toLocaleDateString(uiLocale(), {
    year: "numeric",
    month: "short",
    day: "numeric",
  });
}

/**
 * Per-track DistroKid distribution status card shown inside OwnerStudio on published AI music tracks.
 */
export function DistroKidTrackCard({ trackId }: { trackId: number }) {
  const [job, setJob] = useState<DistroKidJob | null>(null);
  const [isAdmin, setIsAdmin] = useState(false);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");

  const load = useCallback(async () => {
    try {
      const res = await getDistroKidJobs(trackId);
      setIsAdmin(Boolean(res.is_admin));
      setJob(res.items[0] ?? null);
    } catch {
      setJob(null);
    }
  }, [trackId]);

  useEffect(() => {
    let live = true;
    getDistroKidJobs(trackId)
      .then((res) => {
        if (!live) return;
        setIsAdmin(Boolean(res.is_admin));
        setJob(res.items[0] ?? null);
      })
      .catch(() => {
        /* non-blocking: logged out or unavailable */
      });
    return () => {
      live = false;
    };
  }, [trackId]);

  const onRetry = useCallback(async () => {
    if (!job) return;
    setErr("");
    setBusy(true);
    try {
      const res = await retryDistroKidJob(job.id);
      setJob(res.job);
    } catch (e) {
      setErr(e instanceof ApiError ? e.message : "Could not re-queue DistroKid job.");
    } finally {
      setBusy(false);
    }
  }, [job]);

  if (!job) return null;

  const meta = getDistroKidStatusMeta(job.status);
  const hfHref = safeDistroKidHref(job.hyperfollow_url);
  const dkHref = safeDistroKidHref(job.distrokid_url);
  const note = job.verification_note || job.error_message;

  return (
    <div className="flex flex-col gap-2.5 rounded-md border border-line bg-space-2/50 p-3.5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <p className="text-[12px] font-semibold uppercase tracking-[0.12em] text-ink-3">
            Distribution · DistroKid
          </p>
          <p className="mt-0.5 text-[13px] text-ink-2">{meta.description}</p>
        </div>
        <Pill className={toneClass(meta.tone)}>{meta.label}</Pill>
      </div>

      {note && (
        <StatusNote error={job.status === "failed"}>
          {note}
        </StatusNote>
      )}
      {err && <StatusNote error>{err}</StatusNote>}

      <div className="flex flex-wrap items-center gap-3 text-[12.5px]">
        {hfHref && (
          <a
            href={hfHref}
            target="_blank"
            rel="noopener noreferrer"
            className="font-semibold text-yin-ink hover:underline"
          >
            Open HyperFollow ↗
          </a>
        )}
        {dkHref && (
          <a
            href={dkHref}
            target="_blank"
            rel="noopener noreferrer"
            className="font-semibold text-ink-2 hover:text-ink hover:underline"
          >
            DistroKid release ↗
          </a>
        )}
        {job.published_at > 0 && (
          <span className="text-ink-3">Submitted {fmtDate(job.published_at)}</span>
        )}
        {isAdmin && canRetryDistroKidJob(job.status) && (
          <Button size="sm" variant="outline" onClick={onRetry} disabled={busy}>
            {busy ? "Re-queueing…" : meta.actionLabel}
          </Button>
        )}
        {!isAdmin && job.status === "needs_verification" && (
          <button
            type="button"
            onClick={load}
            className="text-[12px] font-medium text-ink-3 hover:text-ink"
          >
            Refresh status
          </button>
        )}
      </div>
    </div>
  );
}

/**
 * Studio & operator queue panel shown on /artasound/ for signed-in creators (their own tracks)
 * and administrators (full queue counts, worker status, and 2FA resume / retry controls).
 */
export function DistroKidQueuePanel() {
  const [data, setData] = useState<DistroKidJobsResponse | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [err, setErr] = useState("");

  const refresh = useCallback(async () => {
    try {
      const res = await getDistroKidJobs();
      setData(res);
    } catch {
      setData(null);
    }
  }, []);

  useEffect(() => {
    let live = true;
    getDistroKidJobs()
      .then((res) => {
        if (live) setData(res);
      })
      .catch(() => {
        /* logged out or unavailable — keep panel hidden */
      });
    return () => {
      live = false;
    };
  }, []);

  const onRetry = useCallback(
    async (jobId: number) => {
      setErr("");
      setBusyId(jobId);
      try {
        await retryDistroKidJob(jobId);
        await refresh();
      } catch (e) {
        setErr(e instanceof ApiError ? e.message : "Could not re-queue DistroKid job.");
      } finally {
        setBusyId(null);
      }
    },
    [refresh],
  );

  if (!data) return null;
  if (!data.is_admin && data.items.length === 0) return null;

  const summary = data.counts ? formatDistroKidSummary(data.counts) : [];

  return (
    <section aria-label="DistroKid distribution queue" className="mt-8">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <div>
          <p className="text-[12px] font-semibold uppercase tracking-[0.18em] text-ink-3">
            Auto-publish · DistroKid
          </p>
          <h2 className="mt-0.5 text-[20px] font-extrabold tracking-tight text-ink">
            {data.is_admin ? "Music distribution queue" : "Your music distribution status"}
          </h2>
        </div>
        {data.is_admin && (
          <Pill className={data.worker_configured ? "text-yang" : "text-amber-300"}>
            {data.worker_configured ? "Worker auth configured" : "Worker auth missing"}
          </Pill>
        )}
      </div>

      {data.is_admin && summary.length > 0 && (
        <div className="mb-4 grid grid-cols-2 gap-2.5 sm:grid-cols-5">
          {summary.map((s) => (
            <Card key={s.key} className="p-3">
              <p className="text-[11px] font-semibold uppercase tracking-[0.12em] text-ink-3">
                {s.label}
              </p>
              <p className={cx("mt-1 text-[18px] font-bold", toneClass(s.tone))}>{s.count}</p>
            </Card>
          ))}
        </div>
      )}

      {err && <StatusNote error className="mb-3">{err}</StatusNote>}

      {data.items.length === 0 ? (
        <Card className="p-4 text-[13px] text-ink-3">
          No AI music releases have been queued for DistroKid yet. Published AI tracks from ArtaSound enqueue automatically.
        </Card>
      ) : (
        <Card className="divide-y divide-line overflow-hidden">
          {data.items.slice(0, 20).map((job) => {
            const meta = getDistroKidStatusMeta(job.status);
            const hfHref = safeDistroKidHref(job.hyperfollow_url);
            const dkHref = safeDistroKidHref(job.distrokid_url);
            const note = job.verification_note || job.error_message;
            return (
              <div
                key={job.id}
                className="flex flex-col gap-2 p-3.5 sm:flex-row sm:items-center sm:justify-between"
              >
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <Link
                      to={localePath(`/listen/${job.track_id}/`)}
                      className="truncate text-[14px] font-semibold text-ink hover:text-yin-ink"
                    >
                      {job.title || `Track #${job.track_id}`}
                    </Link>
                    <Pill className={toneClass(meta.tone)}>{meta.label}</Pill>
                  </div>
                  <p className="mt-0.5 text-[12px] text-ink-3">
                    {job.artist_name ? `${job.artist_name} · ` : ""}
                    Attempts: {job.attempts}
                    {job.published_at > 0 ? ` · Submitted ${fmtDate(job.published_at)}` : ""}
                  </p>
                  {note && (
                    <p className="mt-1 text-[12px] text-ink-2">{note}</p>
                  )}
                </div>
                <div className="flex shrink-0 flex-wrap items-center gap-2">
                  {hfHref && (
                    <a
                      href={hfHref}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="rounded-field border border-line px-2.5 py-1 text-[12px] font-semibold text-yin-ink hover:border-yin-ink"
                    >
                      HyperFollow ↗
                    </a>
                  )}
                  {dkHref && (
                    <a
                      href={dkHref}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="rounded-field border border-line px-2.5 py-1 text-[12px] font-semibold text-ink-2 hover:text-ink"
                    >
                      DistroKid ↗
                    </a>
                  )}
                  {data.is_admin && canRetryDistroKidJob(job.status) && (
                    <Button
                      size="sm"
                      variant="outline"
                      onClick={() => onRetry(job.id)}
                      disabled={busyId === job.id}
                    >
                      {busyId === job.id ? "Re-queueing…" : meta.actionLabel}
                    </Button>
                  )}
                </div>
              </div>
            );
          })}
        </Card>
      )}
    </section>
  );
}
