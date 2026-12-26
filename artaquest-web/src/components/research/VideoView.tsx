import { useMemo, useRef, useState } from "react";
import { Card } from "../ui";
import type { ResearchPublication, VideoManifest } from "../../data/research-publications";

function formatDuration(sec?: number) {
  if (sec == null) return "";
  const m = Math.floor(sec / 60);
  const s = sec - m * 60;
  return `${m} min ${s % 1 ? s.toFixed(1) : s} s`;
}

function PendingVideo({ v }: { v: VideoManifest }) {
  return (
    <Card className="p-4">
      <p className="text-[13px] font-semibold" style={{ color: "#A642FF" }}>Pending final review / publication (TBD)</p>
      <h3 className="mt-1 text-[16px] font-bold">{v.title}</h3>
      <p className="mt-1 text-[13px] text-ink-2">
        {v.durationSec != null && <>About {formatDuration(v.durationSec)}. </>}
        {v.width && v.height && <>{v.width}×{v.height}. </>}
        {v.captionsIncluded ? "Captions included." : null}
      </p>
      <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">{v.pendingNote}</p>
    </Card>
  );
}

function LivePlayer({ v }: { v: VideoManifest }) {
  const ref = useRef<HTMLVideoElement>(null);
  const [rate, setRate] = useState(1);
  const trackSrc = useMemo(() => v.captionsUrl || "", [v.captionsUrl]);

  if (v.embedUrl) {
    return (
      <Card className="overflow-hidden p-0">
        <div className="aspect-video bg-space-1">
          <iframe
            title={v.title}
            src={v.embedUrl}
            className="h-full w-full"
            allow="accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen"
            allowFullScreen
          />
        </div>
        <div className="p-4">
          <h3 className="text-[16px] font-bold">{v.title}</h3>
        </div>
      </Card>
    );
  }

  if (!v.src) return <PendingVideo v={v} />;

  return (
    <Card className="p-4">
      <h3 className="text-[16px] font-bold">{v.title}</h3>
      <video
        ref={ref}
        className="mt-3 w-full rounded-field bg-black"
        controls
        preload="metadata"
        src={v.src}
        onLoadedMetadata={() => { if (ref.current) ref.current.playbackRate = rate; }}
      >
        {trackSrc && <track kind="captions" srcLang="en" label="Captions" src={trackSrc} default />}
      </video>
      <div className="mt-3 flex flex-wrap items-center gap-3 text-[13px]">
        <label>
          Speed
          <select
            className="ml-2 rounded-field border border-line bg-space-1 px-2 py-1"
            value={rate}
            onChange={(e) => {
              const n = Number(e.target.value);
              setRate(n);
              if (ref.current) ref.current.playbackRate = n;
            }}
          >
            {[0.5, 0.75, 1, 1.25, 1.5, 2].map((n) => <option key={n} value={n}>{n}×</option>)}
          </select>
        </label>
        <button
          type="button"
          className="font-semibold text-yin-ink hover:underline"
          onClick={() => { ref.current?.requestFullscreen?.(); }}
        >
          Full screen
        </button>
        {v.downloadUrl && <a className="font-semibold text-yin-ink hover:underline" href={v.downloadUrl}>Download</a>}
      </div>
      {v.transcript && (
        <details className="mt-3">
          <summary className="cursor-pointer text-[13px] font-semibold text-yin-ink">Transcript</summary>
          <p className="mt-2 whitespace-pre-wrap text-[13.5px] leading-relaxed text-ink-2">{v.transcript}</p>
        </details>
      )}
    </Card>
  );
}

export function VideoView({ pub }: { pub: ResearchPublication }) {
  return (
    <div className="space-y-4">
      <section>
        <h2 className="text-[16px] font-bold">Presentation and video</h2>
        <p className="mt-1 text-[13px] leading-relaxed text-ink-3">
          Talks and explainer videos for this publication. Unpublished videos stay marked pending, with no stand-in file.
        </p>
      </section>
      {pub.videos.map((v) => (
        v.status === "live" && (v.src || v.embedUrl) ? <LivePlayer key={v.id} v={v} /> : <PendingVideo key={v.id} v={v} />
      ))}
    </div>
  );
}
