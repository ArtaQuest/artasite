import { useCallback, useEffect, useMemo, useRef, useState, type RefObject } from "react";
import {
  ApiError, castFeed, castLiveStart, castLiveState, castLiveStop, castModerate,
  type CastLiveHost, type CastQuestion,
} from "../../lib/api";
import {
  LiveSender,
  clearAudioMix,
  getLivePanelControls,
  normalizeSpeakerUids,
  pickLiveType,
  syncAudioMix,
  type AudioNodeLike,
  type LiveStatus,
} from "../../lib/cast-live";
import { currentTranscriptSnapshot } from "../../lib/live-transcript";
import { localePath } from "../../lib/wp";
import { cx } from "../ui";

/**
 * The host's live desk for an academic ArtaCast episode, inside the meeting room (under the
 * episode recorder, whose canvas IS the picture that goes out).
 *
 *   · Go live — one press: the server makes sure the YouTube broadcast exists and hands back a
 *     sealed relay ticket; this browser streams the canvas + the mixed voices to the relay; the
 *     server flips the broadcast to LIVE once YouTube sees the picture (polled here).
 *   · Reconnect stream — if the relay WebSocket drops while live or starting, auto-reconnect
 *     retries with exponential backoff and a manual Reconnect stream button stays available
 *     without ending the YouTube broadcast.
 *   · End live — the broadcast completes; YouTube keeps the recording.
 *   · The audience's questions, ranked by votes, live. "Ask now" puts one ON AIR (shown on the
 *     stream and highlighted in the audience room); "Answered" and "Hide" moderate.
 *
 * Every failure is said in words, and none of them touches the call or the local recording.
 */

type Feed = { uid: number; stream: MediaStream | null };

function errText(e: unknown, fallback: string): string {
  return e instanceof ApiError && e.message ? e.message : fallback;
}
function clock(s: number) {
  const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), x = s % 60;
  return (h ? `${h}:` : "") + `${String(m).padStart(2, "0")}:${String(x).padStart(2, "0")}`;
}

export function LivePanel({ requestId, liveKey, canvas, local, peers, me, onOnAir, onLiveState, makeThumb, isRecording, onStartMaster, onStopMaster }: {
  requestId: number;
  liveKey: string;
  /** The episode recorder's canvas — the composed picture. */
  canvas: RefObject<HTMLCanvasElement | null>;
  local: MediaStream | null;
  peers: Feed[];
  /** Current host's user ID, included in expected_speaker_uids sent to the relay. */
  me?: number;
  /** The question on air now ('' for none) and who asked it (the Q&A's display name) — drawn on the stream by the recorder. */
  onOnAir: (text: string, askedBy?: string) => void;
  /** Announces live broadcast state to everyone in the room. */
  onLiveState?: (on: boolean, url?: string) => void;
  /** Generates the 1280×720 Orbit v2 custom thumbnail data URL for automatic YouTube upload. */
  makeThumb?: () => Promise<string>;
  /** Whether the local 12 Mbit/s master EpisodeRecorder is currently recording. */
  isRecording?: boolean;
  /** Starts the local 12 Mbit/s master recording so Kaggle finishing + YouTube final upload run automatically. */
  onStartMaster?: () => Promise<void> | void;
  /** Stops & saves the local 12 Mbit/s master recording when End live is pressed. */
  onStopMaster?: () => void;
}) {
  const [host, setHost] = useState<CastLiveHost | null>(null);
  const [privacy, setPrivacy] = useState<"public" | "unlisted" | "private">("unlisted");
  const [autoMaster, setAutoMaster] = useState(true);
  const startedMaster = useRef(false);
  const privacySynced = useRef(false);
  const [err, setErr] = useState("");
  const [busy, setBusy] = useState<"" | "start" | "stop">("");
  const [send, setSend] = useState<LiveStatus>({ phase: "idle", note: "", kbps: 0, seconds: 0, sentBytes: 0 });
  const [qs, setQs] = useState<CastQuestion[]>([]);
  const [showHidden, setShowHidden] = useState(false);
  const sender = useRef<LiveSender | null>(null);
  const audioCtx = useRef<AudioContext | null>(null);
  const audioDest = useRef<MediaStreamAudioDestinationNode | null>(null);
  const mixed = useRef<Map<string, AudioNodeLike>>(new Map());
  const canStream = !!pickLiveType();

  if (!sender.current) sender.current = new LiveSender(setSend);

  const expectedSpeakerUids = useMemo(
    () => normalizeSpeakerUids([...(me ? [me] : []), ...peers.map((p) => p.uid)]),
    [me, peers],
  );

  // The YouTube state: every 2s while going live, every 10s otherwise.
  const st = host?.live.state || "";
  const watchUrl = host?.live.watch_url || "";
  const sendingNow = send.phase === "streaming";
  useEffect(() => {
    const active = st === "live" || sendingNow;
    onLiveState?.(active, active ? watchUrl : "");
  }, [st, sendingNow, watchUrl, onLiveState]);
  useEffect(() => {
    let stop = false;
    let t = 0;
    const tick = async () => {
      try {
        const h = await castLiveState(requestId);
        if (!stop) {
          setHost(h);
          if (!privacySynced.current && h.live.privacy) {
            privacySynced.current = true;
            setPrivacy(h.live.privacy);
          }
        }
      } catch { /* next tick */ }
      if (!stop) t = window.setTimeout(tick, st === "starting" ? 2000 : 10000);
    };
    void tick();
    return () => { stop = true; window.clearTimeout(t); };
  }, [requestId, st]);

  // The questions, ranked, with the hidden ones (the host's view).
  const loadQs = useCallback(async () => {
    try {
      const f = await castFeed({ id: requestId, mod: true });
      setQs(f.questions);
      onOnAir(f.onair ? f.onair.body : "", f.onair ? f.onair.name : "");
    } catch { /* next tick */ }
  }, [requestId, onOnAir]);
  useEffect(() => {
    void loadQs();
    const iv = window.setInterval(() => void loadQs(), 3000);
    return () => window.clearInterval(iv);
  }, [loadQs]);

  /** Every voice in the call, mixed — prunes ended/replaced tracks and adds newcomers. */
  const feedMix = useCallback(() => {
    const ctx = audioCtx.current, dest = audioDest.current;
    if (!ctx || !dest) return;
    syncAudioMix(ctx, dest, [local, ...peers.map((p) => p.stream)], mixed.current);
  }, [local, peers]);
  useEffect(() => {
    if (send.phase === "streaming" || send.phase === "reconnecting") feedMix();
  }, [send.phase, feedMix]);

  // Keep relay informed of dynamic speaker UIDs as peers join/leave mid-broadcast.
  useEffect(() => {
    sender.current?.setExpectedSpeakers(expectedSpeakerUids);
  }, [expectedSpeakerUids, send.phase]);

  // Leaving the room ends the sending (YouTube keeps the broadcast until End live or the tick).
  useEffect(() => () => {
    void sender.current?.stop(true);
    clearAudioMix(mixed.current);
    void audioCtx.current?.close().catch(() => undefined);
  }, []);

  function buildStream(): MediaStream | null {
    const c = canvas.current;
    if (!c) return null;
    const out = c.captureStream(30);
    const AC = (window as unknown as { AudioContext?: typeof AudioContext }).AudioContext;
    if (AC) {
      clearAudioMix(mixed.current);
      void audioCtx.current?.close().catch(() => undefined);
      // 48 kHz end to end (WebRTC Opus → this mix → the relay's AAC): nothing is resampled.
      let ctx: AudioContext;
      try { ctx = new AC({ sampleRate: 48000 }); } catch { ctx = new AC(); }
      audioCtx.current = ctx;
      // Created after an await in the click handler: make sure it is running, or the voices go out silent.
      if (ctx.state === "suspended") void ctx.resume().catch(() => undefined);
      audioDest.current = ctx.createMediaStreamDestination();
      mixed.current = new Map();
      feedMix();
      const a = audioDest.current.stream.getAudioTracks()[0];
      if (a) out.addTrack(a);
    }
    return out;
  }

  async function goLive() {
    setErr(""); setBusy("start");
    try {
      const thumb = st === "live" ? "" : (await makeThumb?.().catch(() => "") || "");
      const h = await castLiveStart(requestId, { privacy, ...(thumb ? { thumb } : {}) });
      setHost(h);
      if (h.relay) {
        const stream = buildStream();
        if (!stream) throw new Error("The episode picture isn’t ready — open the recorder panel.");
        if (autoMaster && !isRecording && onStartMaster) {
          startedMaster.current = true;
          try { await onStartMaster(); } catch { /* live stream still proceeds */ }
        }
        await sender.current!.start(stream, h.relay.url, h.relay.ticket, {
          expectedSpeakerUids,
          refreshTicket: async () => {
            const refreshed = await castLiveStart(requestId, { privacy });
            setHost(refreshed);
            if (!refreshed.relay) throw new Error("The live relay isn’t available.");
            return refreshed.relay;
          },
        });
      } else {
        setErr("The live relay isn’t set up yet, so this browser can’t send the picture. Set CAST_LIVE_RELAY_URL and CAST_LIVE_RELAY_SECRET.");
      }
    } catch (e) {
      setErr(e instanceof Error && !(e instanceof ApiError) ? e.message : errText(e, "Couldn’t go live."));
    } finally { setBusy(""); }
  }

  async function endLive() {
    if (!window.confirm("End the live stream? YouTube keeps the recording; the stream cannot be restarted.")) return;
    setErr(""); setBusy("stop");
    await sender.current?.stop();
    clearAudioMix(mixed.current);
    void audioCtx.current?.close().catch(() => undefined);
    audioCtx.current = null;
    audioDest.current = null;
    if ((autoMaster || startedMaster.current) && isRecording && onStopMaster) {
      startedMaster.current = false;
      try { onStopMaster(); } catch { /* recorder closes independently */ }
    }
    try {
      const snap = currentTranscriptSnapshot();
      const thumb = await makeThumb?.().catch(() => "") || "";
      setHost(await castLiveStop(requestId, {
        ...(snap.avgWpm || snap.wpm ? { wpm_avg: snap.avgWpm || snap.wpm } : {}),
        ...(snap.plain ? { transcript: snap.plain } : {}),
        ...(snap.vtt ? { vtt: snap.vtt } : {}),
        ...(thumb ? { thumb } : {}),
      }));
    }
    catch (e) { setErr(errText(e, "Couldn’t end the broadcast — end it in YouTube Studio.")); }
    finally { setBusy(""); }
  }

  async function mod(q: CastQuestion, action: "onair" | "answered" | "hide" | "unhide" | "reopen") {
    try { await castModerate(q.id, action); await loadQs(); }
    catch (e) { setErr(errText(e, "That didn’t go through.")); }
  }

  const btn = "inline-flex min-h-[44px] shrink-0 items-center rounded-pill px-4 text-[12.5px] font-semibold disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus sm:h-10 sm:min-h-0";
  const controls = getLivePanelControls({
    ytState: st,
    sendPhase: send.phase,
    busy,
    connected: !!host?.connected,
  });
  const { isLive } = controls;
  const words: Record<string, string> = {
    "": "Checking YouTube…", off: "YouTube is not connected", pending: "Creating the broadcast…", failed: "The broadcast could not be created",
    ready: "Ready on YouTube", starting: "Going live — waiting for YouTube to see the picture…", live: "LIVE on YouTube", complete: "The live stream has ended", deleted: "The broadcast was removed",
  };
  const open = qs.filter((q) => q.state === "open" || q.state === "onair");
  const rest = qs.filter((q) => q.state === "answered" || (showHidden && q.state === "hidden"));
  const hiddenCount = qs.filter((q) => q.state === "hidden").length;

  return (
    <div className="flex flex-col gap-3 rounded-card border border-line p-3" aria-label="Live on YouTube">
      <div className="flex flex-wrap items-center gap-2">
        <span className={cx("inline-flex h-6 items-center rounded-pill px-2 text-[11px] font-bold uppercase tracking-wide", isLive ? "bg-red-600 text-white" : "bg-yang/15 text-yang")}>{isLive ? "Live" : "YouTube"}</span>
        <p className="min-w-0 flex-1 text-[13px] font-semibold text-ink">{words[st] ?? st}</p>
        {controls.showPrivacy && (
          <select
            aria-label="YouTube broadcast visibility"
            value={privacy}
            disabled={!!busy || controls.sendingNow || controls.connecting}
            onChange={(e) => setPrivacy(e.target.value as "public" | "unlisted" | "private")}
            className="min-h-[44px] rounded-pill border border-line bg-space-1 px-3 text-[12.5px] font-semibold text-ink sm:h-10 sm:min-h-0">
            <option value="public">Public</option>
            <option value="unlisted">Unlisted</option>
            <option value="private">Private</option>
          </select>
        )}
        {controls.showStartButton && (
          <button type="button" className={cx(btn, "bg-red-600 text-white")} disabled={controls.startDisabled} onClick={() => void goLive()}>
            {controls.startLabel}
          </button>
        )}
        {controls.showEndButton && (
          <button type="button" className={cx(btn, "border border-line text-ink")} disabled={busy === "stop"} onClick={() => void endLive()}>{busy === "stop" ? "Ending…" : "End live"}</button>
        )}
      </div>
      {host?.relay_check && host.relay_check.state !== "unmanaged" && !isLive && st !== "complete" && (
        <p role="status" data-ay-skip="1" className={cx("inline-flex w-fit items-center rounded-pill px-2.5 py-1 text-[12px] font-semibold",
          host.relay_check.state === "ready" ? "bg-emerald-600/10 text-emerald-700" : host.relay_check.state === "failed" ? "bg-red-600/10 text-red-700" : "bg-line/60 text-ink-2")}>
          {host.relay_check.label}
        </p>
      )}
      {onStartMaster && !isLive && st !== "complete" && (
        <label className="inline-flex w-fit cursor-pointer items-center gap-2 text-[12px] text-ink-2">
          <input
            type="checkbox"
            checked={autoMaster}
            onChange={(e) => setAutoMaster(e.target.checked)}
            className="h-3.5 w-3.5 accent-yang"
          />
          <span>Also record 12 Mbit/s master &amp; upload final mastered episode to YouTube on End live</span>
        </label>
      )}
      {host?.live.note && <p className="text-[12.5px] text-ink-2" data-ay-skip="1">{host.live.note}</p>}
      {send.phase !== "idle" && (
        <p className={cx("text-[12.5px]", send.phase === "error" || send.phase === "reconnecting" ? "text-yang" : "text-ink-2")} role="status">
          {send.phase === "streaming" && <>Sending · <span data-ay-skip="1">{clock(send.seconds)}</span>{send.kbps > 0 && <> · <span data-ay-skip="1">{send.kbps}</span> kbit/s at the Azure relay</>}{send.postproc && <> · <span data-ay-skip="1">Azure postproc ({send.postproc})</span></>} · </>}
          {send.note}
        </p>
      )}
      {!canStream && <p className="text-[12.5px] text-yang">This browser cannot stream. Use Chrome or Edge on a laptop.</p>}
      {err && <p className="text-[12.5px] text-yang" role="alert">{err}</p>}
      <p className="text-[12px] text-ink-3">
        {host?.live.watch_url && <><a className="underline" href={host.live.watch_url} target="_blank" rel="noreferrer">Open on YouTube</a> · </>}
        <a className="underline" href={localePath(`/artacast/live/${encodeURIComponent(liveKey)}/`)} target="_blank" rel="noreferrer">Audience room</a>
        {" · "}The picture that goes out is the frame above, with the question you put on air.
      </p>

      <div>
        <div className="flex items-center justify-between gap-2">
          <h3 className="text-[13.5px] font-semibold text-ink">Audience questions · <span data-ay-skip="1">{open.length}</span></h3>
          {hiddenCount > 0 && <button type="button" className="text-[12px] text-ink-2 underline" onClick={() => setShowHidden((v) => !v)}>{showHidden ? "Hide hidden" : `Show hidden (${hiddenCount})`}</button>}
        </div>
        {open.length === 0 ? <p className="mt-1 text-[12.5px] text-ink-3">No questions yet. Share the audience room link.</p> : (
          <ol className="mt-2 flex max-h-[320px] flex-col gap-1.5 overflow-y-auto pe-1">
            {open.map((q, i) => (
              <li key={q.id} className={cx("flex items-start gap-2 rounded-field border px-2 py-1.5", q.state === "onair" ? "border-yang bg-yang/[0.08]" : "border-line")}>
                <span className="w-10 shrink-0 text-center text-[12px] font-bold tabular-nums text-yang" data-ay-skip="1">▲{q.votes}</span>
                <div className="min-w-0 flex-1">
                  <p className="text-[13px] leading-snug text-ink" data-ay-skip="1">{q.body}</p>
                  <p className="text-[11.5px] text-ink-3"><span data-ay-skip="1">#{i + 1} · {q.name}</span>{q.state === "onair" && <span className="font-bold text-yang"> · ON AIR</span>}</p>
                </div>
                <div className="flex shrink-0 flex-col gap-1">
                  {q.state !== "onair"
                    ? <button type="button" className="inline-flex min-h-[44px] items-center justify-center rounded-pill bg-yang px-3 py-1 text-[11.5px] font-bold text-on-accent sm:min-h-0 sm:px-2" onClick={() => void mod(q, "onair")}>Ask now</button>
                    : <button type="button" className="inline-flex min-h-[44px] items-center justify-center rounded-pill border border-line px-3 py-1 text-[11.5px] font-semibold text-ink sm:min-h-0 sm:px-2" onClick={() => void mod(q, "answered")}>Done</button>}
                  <div className="flex gap-2 sm:gap-1">
                    {q.state !== "onair" && <button type="button" className="inline-flex min-h-[44px] min-w-[44px] items-center justify-center px-1 text-[11px] text-ink-2 underline sm:min-h-0 sm:min-w-0 sm:px-0" onClick={() => void mod(q, "answered")}>Answered</button>}
                    <button type="button" className="inline-flex min-h-[44px] min-w-[44px] items-center justify-center px-1 text-[11px] text-ink-2 underline sm:min-h-0 sm:min-w-0 sm:px-0" onClick={() => void mod(q, "hide")}>Hide</button>
                  </div>
                </div>
              </li>
            ))}
          </ol>
        )}
        {rest.length > 0 && (
          <details className="mt-2 text-[12.5px]">
            <summary className="cursor-pointer text-ink-2">Answered{showHidden ? " and hidden" : ""} · <span data-ay-skip="1">{rest.length}</span></summary>
            <ul className="mt-1 flex flex-col gap-1">
              {rest.map((q) => (
                <li key={q.id} className="flex items-start gap-2 text-ink-2">
                  <span className="min-w-0 flex-1" data-ay-skip="1">{q.state === "hidden" ? "(hidden) " : ""}{q.body}</span>
                  <button type="button" className="shrink-0 underline" onClick={() => void mod(q, q.state === "hidden" ? "unhide" : "reopen")}>{q.state === "hidden" ? "Unhide" : "Reopen"}</button>
                </li>
              ))}
            </ul>
          </details>
        )}
      </div>
    </div>
  );
}
