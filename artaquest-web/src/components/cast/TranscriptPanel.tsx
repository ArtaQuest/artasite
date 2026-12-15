import { useEffect, useRef, useState } from "react";
import {
  TARGET_WPM,
  formatPlainTranscript,
  formatWebVtt,
  speechRecognitionSupported,
  type AccelDirection,
  type AccelState,
  type InterimLine,
  type TranscriptLine,
} from "../../lib/live-transcript";
import { liveTranscriptGet, liveTranscriptSave } from "../../lib/api";
import { WpmSpeedometer } from "./WpmSpeedometer";

function fmtStamp(ms: number): string {
  const s = Math.max(0, Math.floor(ms / 1000));
  const m = Math.floor(s / 60);
  const sec = s % 60;
  return `${String(m).padStart(2, "0")}:${String(sec).padStart(2, "0")}`;
}

function downloadText(content: string, filename: string, mime: string) {
  const blob = new Blob([content], { type: mime });
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  a.rel = "noopener";
  document.body.appendChild(a);
  a.click();
  a.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 3000);
}

export function TranscriptPanel({
  lines,
  interims,
  wpm,
  avgWpm,
  warmingUp,
  accelState,
  accelDirection,
  speakerWpm,
  wpmStats,
  asrActive,
  nameFor,
  requestId,
  meetId,
  canSave,
}: {
  lines: TranscriptLine[];
  interims: InterimLine[];
  wpm: number;
  avgWpm: number;
  warmingUp?: boolean;
  accelState?: AccelState;
  accelDirection?: AccelDirection;
  speakerWpm: Record<number, number>;
  wpmStats?: Record<number, { n: number; mean: number; std: number }>;
  asrActive: boolean;
  nameFor: (uid: number) => string;
  requestId?: number;
  meetId?: number;
  canSave?: boolean;
}) {
  const scroller = useRef<HTMLDivElement | null>(null);
  const [note, setNote] = useState("");
  const [saving, setSaving] = useState(false);
  const supported = speechRecognitionSupported();

  useEffect(() => {
    const el = scroller.current;
    if (el) el.scrollTop = el.scrollHeight;
  }, [lines.length, interims.length]);

  const speakerEntries = Object.entries(speakerWpm)
    .map(([u, rate]) => ({ uid: Number(u), rate }))
    .filter((e) => e.rate > 0);

  async function saveNow() {
    if (!lines.length) return;
    setSaving(true);
    setNote("");
    try {
      const plain = formatPlainTranscript(lines);
      const vtt = formatWebVtt(lines);
      await liveTranscriptSave({
        ...(requestId ? { id: requestId } : {}),
        ...(meetId ? { meet: meetId } : {}),
        transcript: plain,
        wpm_avg: avgWpm || wpm,
        vtt,
      });
      setNote("Transcript saved.");
    } catch {
      setNote("Couldn’t save transcript right now — you can still download .vtt or .txt.");
    } finally {
      setSaving(false);
    }
  }

  const chip = "inline-flex h-8 items-center rounded-pill border border-line px-2.5 text-[11.5px] font-semibold text-ink-2 hover:border-yin-ink hover:text-ink disabled:opacity-40";

  return (
    <div className="grid gap-3 rounded-card border border-line bg-veil/[0.04] p-3 md:grid-cols-[272px_minmax(0,1fr)]" aria-label="Live pace and auto-transcript">
      <div className="flex flex-col items-center gap-2">
        <WpmSpeedometer
          wpm={wpm}
          avgWpm={avgWpm}
          asrActive={asrActive}
          warmingUp={warmingUp}
          accelState={accelState}
          accelDirection={accelDirection}
          className="w-full"
        />
        {speakerEntries.length > 0 && (
          <div className="flex w-full flex-wrap gap-1.5" data-ay-skip="1">
            {speakerEntries.map((s) => (
              <span
                key={s.uid}
                className="inline-flex items-center gap-1 rounded-pill border border-line bg-space-1 px-2.5 py-0.5 text-[11px] tabular-nums text-ink-2">
                <span className="max-w-[110px] truncate font-semibold text-ink">{s.uid === 0 ? "Live mix" : nameFor(s.uid)}</span>
                <span>· {s.rate} WPM{wpmStats?.[s.uid]?.n ? ` · μ ${Math.round(wpmStats[s.uid].mean)}${wpmStats[s.uid].n >= 2 ? ` / σ ${Math.round(wpmStats[s.uid].std)}` : ""} (${wpmStats[s.uid].n})` : ""}</span>
              </span>
            ))}
          </div>
        )}
      </div>

      <div className="flex min-h-[210px] flex-col rounded-card border border-line bg-space-1 p-2.5">
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-2">
          <div className="flex items-center gap-2">
            <span className={`h-2 w-2 rounded-full ${asrActive ? "bg-emerald-500 animate-pulse" : "bg-ink-3"}`} aria-hidden />
            <h3 className="text-[12.5px] font-semibold text-ink">
              Auto-transcript · <span data-ay-skip="1">{lines.length}</span> {lines.length === 1 ? "line" : "lines"}
            </h3>
          </div>
          <div className="flex flex-wrap items-center gap-1.5">
            <button
              type="button"
              className={chip}
              disabled={!lines.length}
              onClick={() => {
                const plain = formatPlainTranscript(lines);
                navigator.clipboard?.writeText(plain).then(() => setNote("Copied to clipboard.")).catch(() => setNote("Couldn’t copy."));
              }}>
              Copy
            </button>
            <button
              type="button"
              className={chip}
              disabled={!lines.length}
              onClick={() => downloadText(formatWebVtt(lines), `artacast-transcript-${meetId || requestId || "call"}.vtt`, "text/vtt;charset=utf-8")}>
              .vtt
            </button>
            <button
              type="button"
              className={chip}
              disabled={!lines.length}
              onClick={() => downloadText(formatPlainTranscript(lines), `artacast-transcript-${meetId || requestId || "call"}.txt`, "text/plain;charset=utf-8")}>
              .txt
            </button>
            {canSave && (requestId || meetId) ? (
              <button type="button" className={chip} disabled={!lines.length || saving} onClick={() => void saveNow()}>
                {saving ? "Saving…" : "Save"}
              </button>
            ) : null}
          </div>
        </div>

        <div ref={scroller} className="mt-2 flex-1 overflow-y-auto pe-1 text-[12.5px] leading-relaxed" style={{ maxHeight: 220 }} data-ay-skip="1">
          {lines.length === 0 && interims.length === 0 ? (
            <p className="py-8 text-center text-[12px] text-ink-3">
              {supported
                ? `Speak with your microphone unmuted — live captions and your ${TARGET_WPM} WPM cruise gauge update automatically.`
                : "Live captions arrive automatically from peers using Chrome/Edge/Safari or from the Azure live relay while on air."}
            </p>
          ) : (
            <ol className="flex flex-col gap-1.5">
              {lines.map((l) => (
                <li key={l.id} className="text-ink">
                  <span className="me-1.5 font-mono text-[11px] text-ink-3">{fmtStamp(l.startMs)}</span>
                  <span className="font-semibold text-yin-ink">{l.speaker}:</span>{" "}
                  <span>{l.text}</span>
                </li>
              ))}
              {interims.map((im) => (
                <li key={`im-${im.uid}`} className="italic text-ink-3">
                  <span className="font-semibold">{im.speaker}:</span> {im.text}…
                </li>
              ))}
            </ol>
          )}
        </div>
        {note && <p className="mt-1.5 text-[11.5px] text-ink-2" role="status">{note}</p>}
      </div>
    </div>
  );
}

/** Compact badge + expandable saved-transcript viewer for episode and meeting pages. */
export function SavedTranscriptViewer({
  requestId,
  meetId,
  wpmAvg,
  hasTranscript,
}: {
  requestId?: number;
  meetId?: number;
  wpmAvg?: number;
  hasTranscript?: boolean;
}) {
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [text, setText] = useState<string | null>(null);
  const [wpm, setWpm] = useState(wpmAvg || 0);

  if (!hasTranscript && !(wpmAvg && wpmAvg > 0)) return null;

  async function toggle() {
    if (open) { setOpen(false); return; }
    setOpen(true);
    if (text !== null || !hasTranscript) return;
    setBusy(true);
    try {
      const r = await liveTranscriptGet({ ...(requestId ? { id: requestId } : {}), ...(meetId ? { meet: meetId } : {}) });
      setText(r.transcript || "");
      if (r.wpm_avg > 0) setWpm(r.wpm_avg);
    } catch {
      setText("");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="mt-2 text-[12.5px]" data-ay-skip="1">
      <div className="flex flex-wrap items-center gap-2 text-ink-2">
        {(wpm || wpmAvg) ? (
          <span className="inline-flex items-center rounded-pill border border-line px-2.5 py-0.5 text-[11.5px] font-semibold tabular-nums text-ink">
            {wpm || wpmAvg} WPM avg (target {TARGET_WPM})
          </span>
        ) : null}
        {hasTranscript && (
          <button type="button" onClick={() => void toggle()} className="font-semibold text-yin-ink underline underline-offset-2">
            {open ? "Hide transcript" : "View transcript"}
          </button>
        )}
        {open && text && (
          <button
            type="button"
            onClick={() => downloadText(text, `transcript-${meetId || requestId || "session"}.txt`, "text/plain;charset=utf-8")}
            className="text-ink-2 underline underline-offset-2">
            Download .txt
          </button>
        )}
      </div>
      {open && hasTranscript && (
        <pre className="mt-2 max-h-56 overflow-y-auto whitespace-pre-wrap rounded-card border border-line bg-space-1 p-3 font-sans text-[12.5px] leading-relaxed text-ink">
          {busy ? "Loading transcript…" : text || "No transcript lines stored."}
        </pre>
      )}
    </div>
  );
}
