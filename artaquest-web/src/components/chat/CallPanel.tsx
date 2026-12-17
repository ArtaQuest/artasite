import { useEffect, useRef, useState } from "react";
import type { CallMode, CallState, LinkReport } from "../../lib/webrtc";
import { Avatar } from "../ui";
import { nameClass } from "../../lib/fmt";
import { CALL_MODES, callModePref, linkShortfall, useVideoLive } from "./callmode";
import { DARK_SURFACE_CLASS } from "./call-toolbar";

/**
 * The 1:1 call surface — edge-to-edge stage, bottom-left name tags, and emoji toolbar.
 *
 * Also hosts the two shared call-quality components (`CallModeChoice` and `LinkNote`) imported
 * by `RoomCall` and `Meet`.
 */

const FOCUSABLE_SEL =
  'button:not([disabled]), select:not([disabled]), input:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])';

export function CallModeChoice({ value, onChange, compact, suggested }: {
  value: CallMode;
  onChange: (m: CallMode) => void;
  compact?: boolean;
  /** Marked as suggested, so the default is visible as a recommendation rather than as a mystery. */
  suggested?: CallMode;
}) {
  if (compact) {
    return (
      <div role="radiogroup" aria-label="Call quality" className="flex flex-wrap gap-1.5">
        {CALL_MODES.map((m) => (
          <button key={m.value} type="button" role="radio" aria-checked={value === m.value}
            title={m.blurb} onClick={() => onChange(m.value)}
            className={`inline-flex h-10 items-center rounded-pill border px-3 text-[12.5px] font-semibold transition-colors ${
              value === m.value ? "border-yin-ink bg-yin/15 text-yang" : "border-line text-ink-2 hover:border-yin-ink hover:text-ink"}`}>
            {m.label}
          </button>
        ))}
      </div>
    );
  }
  return (
    <div role="radiogroup" aria-label="How to join" className="flex flex-col gap-1.5">
      {CALL_MODES.map((m) => (
        <button key={m.value} type="button" role="radio" aria-checked={value === m.value}
          onClick={() => onChange(m.value)}
          className={`flex min-h-[44px] w-full items-start gap-2.5 rounded-card border px-3 py-2 text-start transition-colors ${
            value === m.value ? "border-yin-ink bg-yin/10" : "border-line hover:border-yin-ink"}`}>
          <span aria-hidden className={`mt-1 h-3.5 w-3.5 shrink-0 rounded-full border-2 ${
            value === m.value ? "border-yang bg-yang" : "border-line"}`} />
          <span className="min-w-0">
            <span className="block text-[13.5px] font-semibold text-ink">
              {m.label}
              {suggested === m.value && (
                <span className="ms-1.5 align-middle text-[11px] font-semibold text-ink-3">suggested here</span>
              )}
            </span>
            <span className="mt-0.5 block text-[12px] leading-relaxed text-ink-3">{m.blurb}</span>
          </span>
        </button>
      ))}
    </div>
  );
}

export function LinkNote({ link, mode, className }: {
  link: LinkReport | null | undefined; mode: CallMode; className?: string;
}) {
  const [open, setOpen] = useState(false);
  const head = link ? linkShortfall(link, mode) : "";
  if (!link || !head) return null;
  return (
    <div className={`flex flex-col gap-1 ${className || ""}`}>
      <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[12px] leading-relaxed text-ink-2">
        <span aria-live="polite">{head}</span>
        <button type="button" onClick={() => setOpen((o) => !o)} aria-expanded={open}
          className="shrink-0 font-semibold text-ink-3 underline underline-offset-2 hover:text-ink">
          {open ? "Hide the detail" : "Why"}
        </button>
      </p>
      {open && (
        <div className="rounded-card border border-line bg-veil/[0.04] px-2.5 py-2">
          {link.reason && <p className="text-[12px] leading-relaxed text-ink-2" data-ay-skip="1">{link.reason}</p>}
          <p className="mt-1 text-[11.5px] leading-relaxed text-ink-3">
            <span data-ay-skip="1">{Math.round(link.rttMs)}</span> ms there and back
            {" · "}<span data-ay-skip="1">{link.lossPct.toFixed(1)}</span>% of packets lost
            {link.kbps > 0 && <>{" · "}<span data-ay-skip="1">{Math.round(link.kbps)}</span> kbit/s</>}
          </p>
          <p className="mt-1 text-[11.5px] leading-relaxed text-ink-3">
            There is no server in a call, so this is your own link to the device at the other end — nothing
            here can route around it
          </p>
        </div>
      )}
    </div>
  );
}

/** Attach a MediaStream to a <video> without React fighting it — srcObject is not an attribute. */
function Video({ stream, muted, mirror, className, label }: {
  stream: MediaStream | null; muted?: boolean; mirror?: boolean; className?: string; label: string;
}) {
  const ref = useRef<HTMLVideoElement | null>(null);
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    el.srcObject = stream;
    if (stream) el.play().catch(() => undefined);
  }, [stream]);
  return (
    <video ref={ref} autoPlay playsInline muted={muted} aria-label={label}
      className={`${className || ""} ${mirror ? "-scale-x-100" : ""} bg-black/60 object-cover`} />
  );
}

export function CallPanel({
  state, local, remote, peerName, peerAvatar, micOn, camOn, onMic, onCam, onHangup,
  link, mode, onMode,
}: {
  state: CallState;
  local: MediaStream | null;
  remote: MediaStream | null;
  peerName: string;
  peerAvatar?: string;
  micOn: boolean;
  camOn: boolean;
  onMic: () => void;
  onCam: () => void;
  onHangup: () => void;
  link?: LinkReport | null;
  mode?: CallMode;
  onMode?: (m: CallMode) => void;
}) {
  const [full, setFull] = useState(false);
  const [quality, setQuality] = useState(false);
  const toolbarRef = useRef<HTMLDivElement | null>(null);
  const qualityTriggerRef = useRef<HTMLButtonElement | null>(null);
  const qualityPopoverRef = useRef<HTMLDivElement | null>(null);
  const remoteVideo = useVideoLive(remote);
  const [prefMode] = useState(callModePref);
  const effMode = mode ?? prefMode;
  const showQuality = !!onMode;
  const hasLinkShortfall = !!link && !!linkShortfall(link, effMode);

  useEffect(() => {
    if (!quality) return;
    const pop = qualityPopoverRef.current;
    if (pop) {
      const first = pop.querySelector<HTMLElement>(FOCUSABLE_SEL);
      (first ?? pop).focus();
    }
    const onOutside = (e: PointerEvent) => {
      if (toolbarRef.current && !toolbarRef.current.contains(e.target as Node)) {
        setQuality(false);
      }
    };
    document.addEventListener("pointerdown", onOutside);
    return () => document.removeEventListener("pointerdown", onOutside);
  }, [quality]);

  // Escape closes the quality menu first, then exits full screen — claimed here so it does not also
  // close the surrounding dock and drop the member out of a live call.
  useEffect(() => {
    if (!full && !quality) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== "Escape") return;
      e.stopPropagation();
      e.preventDefault();
      if (quality) {
        setQuality(false);
        qualityTriggerRef.current?.focus();
      } else if (full) {
        setFull(false);
      }
    };
    document.addEventListener("keydown", onKey, true);
    return () => document.removeEventListener("keydown", onKey, true);
  }, [full, quality]);

  const status =
    state === "calling" ? "Ringing…"
    : state === "connecting" ? "Connecting…"
    : state === "live" ? "Connected — direct, peer to peer"
    : state === "failed" ? "Couldn’t connect"
    : "";

  const focusRing = "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus";
  const tbBtn = `inline-flex min-h-[44px] min-w-[48px] shrink-0 flex-col items-center justify-center gap-0.5 rounded-xl px-2 py-1 text-ink transition-colors sm:min-h-[48px] sm:min-w-[56px] sm:px-2.5 sm:py-1.5 ${focusRing}`;

  return (
    <section
      className={full
        ? `fixed inset-0 z-[90] flex h-[100dvh] flex-col overflow-hidden bg-[#0d0d0f] pt-[env(safe-area-inset-top)] pl-[env(safe-area-inset-left)] pr-[env(safe-area-inset-right)] text-ink ${DARK_SURFACE_CLASS}`
        : `flex flex-col overflow-hidden border-b border-line bg-[#0d0d0f] text-ink ${DARK_SURFACE_CLASS}`}
      aria-label="Call">
      <div className={`relative ${full ? "min-h-0 flex-1" : "h-[42dvh] max-h-[360px] min-h-[200px] sm:h-[340px] [@media(max-height:500px)]:h-[52dvh] [@media(max-height:500px)]:min-h-[160px]"} w-full overflow-hidden bg-black`}>
        <Video stream={remote} label="The other person" className="h-full w-full" />
        {(!remote || !remoteVideo) && (
          <div className="absolute inset-0 grid place-items-center bg-[#121215] px-6 text-center">
            <div>
              <span className="mx-auto mb-3 block w-fit" data-ay-skip="1">
                <Avatar src={peerAvatar} name={peerName} className="h-16 w-16" />
              </span>
              <p className="text-[15px] font-semibold text-white" data-ay-skip="1">{peerName}</p>
              <p className="mt-1 text-[13px] text-white/75">
                {!remote ? (status || "Starting…") : state === "live" ? "Sound only from their side" : (status || "Starting…")}
              </p>
              {state === "failed" && (
                <p className="mx-auto mt-3 max-w-xs text-[12px] leading-relaxed text-white/70">
                  A direct connection couldn’t be made — this usually means one of you is on a network that
                  blocks peer-to-peer traffic. Messages are unaffected.
                </p>
              )}
            </div>
          </div>
        )}

        {/* Top-left subtle connection pill */}
        <span
          className="pointer-events-none absolute start-2 top-2 max-w-[calc(100%-1rem)] truncate rounded-full bg-black/65 px-2.5 py-1 text-[11px] font-medium text-white/85 backdrop-blur-sm"
          aria-live="polite"
        >
          {state === "live" ? "Direct, no server in between" : status || "Connecting…"}
        </span>

        {/* Bottom-left participant name tag */}
        <span
          className="absolute bottom-2 start-2 flex max-w-[60%] items-center gap-1.5 rounded-md bg-black/70 px-2.5 py-1 text-[12px] font-medium text-white shadow-sm backdrop-blur-sm sm:max-w-[75%]"
          data-ay-skip="1"
        >
          <span className="truncate">{peerName}</span>
        </span>

        {/* Local PiP tile with its own bottom-left tag */}
        {local && local.getVideoTracks().length > 0 && (
          <div className="absolute bottom-2 end-2 h-[68px] w-[96px] overflow-hidden rounded-xl border border-white/15 bg-[#161619] shadow-card sm:h-[84px] sm:w-[118px]">
            <Video stream={local} muted mirror label="Your camera" className="h-full w-full" />
            {!camOn && (
              <div className="absolute inset-0 grid place-items-center bg-[#161619]/90 text-[10.5px] font-semibold text-white/80">
                Camera off
              </div>
            )}
            <span className="absolute bottom-1 start-1 flex items-center gap-1 rounded bg-black/70 px-1.5 py-0.5 text-[10px] font-medium text-white" data-ay-skip="1">
              {!micOn && <span aria-label="Muted">🔇</span>}
              <span>You</span>
            </span>
          </div>
        )}
      </div>

      {hasLinkShortfall && (
        <div className="shrink-0 border-t border-white/10 bg-[#161619] px-3 py-1.5">
          <LinkNote link={link} mode={effMode} />
        </div>
      )}

      {/* Zoom-style dark bottom toolbar (toolbar before popovers in DOM order for keyboard Tab flow) */}
      <div ref={toolbarRef} className={`relative shrink-0 border-t border-white/10 bg-[#161619] ${full ? "pb-[env(safe-area-inset-bottom)]" : ""}`}>
        <div role="toolbar" aria-label="Call controls" className="flex items-center gap-1.5 px-2 py-1.5 sm:px-3 sm:py-2">
          <div className="flex min-w-0 flex-1 items-center gap-1 overflow-x-auto sm:gap-1.5">
            <button
              type="button"
              onClick={onMic}
              aria-label={micOn ? "Mute audio" : "Unmute audio"}
              aria-pressed={!micOn}
              title={micOn ? "Mute" : "Unmute"}
              className={`${tbBtn} ${micOn ? "text-ink/90 hover:bg-white/10" : "bg-red-500/20 text-red-300 hover:bg-red-500/30"}`}
            >
              <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">{micOn ? "🎤" : "🔇"}</span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Audio</span>
            </button>

            <button
              type="button"
              onClick={onCam}
              aria-label={camOn ? "Stop video" : "Start video"}
              aria-pressed={!camOn}
              title={camOn ? "Camera off" : "Camera on"}
              className={`${tbBtn} ${camOn ? "text-ink/90 hover:bg-white/10" : "bg-red-500/20 text-red-300 hover:bg-red-500/30"}`}
            >
              <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">📹</span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Video</span>
            </button>

            {showQuality && (
              <button
                ref={qualityTriggerRef}
                type="button"
                onClick={() => {
                  const closing = quality;
                  setQuality(!closing);
                  if (closing) qualityTriggerRef.current?.focus();
                }}
                aria-expanded={quality}
                aria-haspopup="dialog"
                aria-label="Call quality"
                className={`${tbBtn} ${quality ? "bg-white/15 text-white" : "text-ink/90 hover:bg-white/10"}`}
              >
                <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">📶</span>
                <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Quality</span>
              </button>
            )}

            <button
              type="button"
              onClick={() => setFull((f) => !f)}
              aria-label={full ? "Exit full screen" : "Full screen"}
              aria-pressed={full}
              className={`${tbBtn} ${full ? "bg-white/15 text-white" : "text-ink/90 hover:bg-white/10"}`}
            >
              <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">🖥️</span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">{full ? "Exit" : "Full"}</span>
            </button>
          </div>

          <button
            type="button"
            onClick={onHangup}
            aria-label="Leave call"
            className={`inline-flex min-h-[44px] min-w-[52px] shrink-0 flex-col items-center justify-center gap-0.5 rounded-xl bg-red-600 px-2.5 py-1 text-white transition-colors hover:bg-red-500 sm:min-h-[48px] sm:min-w-[60px] sm:px-3.5 sm:py-1.5 ${focusRing}`}
          >
            <span className="text-[16px] leading-none sm:text-[18px]" aria-hidden="true">❌</span>
            <span className="whitespace-nowrap text-[10.5px] font-semibold leading-tight sm:text-[11px]">Leave</span>
          </button>
        </div>

        {showQuality && quality && (
          <div
            ref={qualityPopoverRef}
            tabIndex={-1}
            className={`fixed inset-x-2 ${full ? "bottom-[calc(4rem+env(safe-area-inset-bottom))]" : "bottom-16"} z-[100] max-h-[65dvh] overflow-y-auto rounded-2xl border border-white/15 bg-[#1b1b1f]/95 p-3 text-ink shadow-2xl backdrop-blur-md focus:outline-none sm:absolute sm:inset-x-auto sm:bottom-full sm:start-3 sm:z-30 sm:mb-2 sm:w-[340px] [@media(max-height:500px)]:max-h-[75dvh]`}
            role="dialog"
            aria-label="Call quality"
          >
            <CallModeChoice
              value={effMode}
              onChange={(m) => {
                onMode?.(m);
                setQuality(false);
                qualityTriggerRef.current?.focus();
              }}
              compact
            />
            <p className="mt-2 text-[12px] leading-relaxed text-ink-3">
              Sound is what a call is. Everything above trades picture for it, and none of it interrupts the call.
            </p>
          </div>
        )}
      </div>
    </section>
  );
}

export function IncomingCall({ name, avatar, onAnswer, onDismiss }: {
  name: string; avatar?: string; onAnswer: () => void; onDismiss: () => void;
}) {
  return (
    <div role="alert"
      className="pointer-events-auto flex items-center gap-3 rounded-card border border-yang/60 bg-space-2 px-3 py-2.5 shadow-card">
      <span className="relative shrink-0" data-ay-skip="1">
        <Avatar src={avatar} name={name} className="h-10 w-10" />
        <span className="absolute -inset-1 animate-ping rounded-full border border-yang/50" aria-hidden />
      </span>
      <span className="min-w-0 flex-1">
        <span className={`block font-semibold text-ink ${nameClass(name, 13)}`} data-ay-skip="1">{name}</span>
        <span className="block text-[11.5px] text-ink-3">is calling you</span>
      </span>
      <button type="button" onClick={onDismiss}
        className="rounded-pill border border-line px-2.5 py-1 text-[11.5px] font-semibold text-ink-3 hover:text-ink">Ignore</button>
      <button type="button" onClick={onAnswer}
        className="rounded-pill bg-yang px-3 py-1 text-[11.5px] font-bold text-on-accent hover:opacity-90">Answer</button>
    </div>
  );
}

export function CallPrivacyNote({ onAccept, onCancel, peerName }: {
  onAccept: () => void; onCancel: () => void; peerName: string;
}) {
  return (
    <div className="border-b border-line bg-veil/[0.04] px-4 py-3">
      <p className="text-[13px] font-semibold text-ink">Calls connect your two devices directly</p>
      <p className="mt-1 text-[12.5px] leading-relaxed text-ink-2">
        Nothing passes through ArtaQuest or anyone else, so nobody can see or hear a call — the same promise your
        messages carry. The cost of going direct is that{" "}
        <span data-ay-skip="1" className="font-semibold">{peerName}</span>
        <span>’s device will see your IP address, as yours will see theirs. Only call people you’re willing to share that with.</span>
      </p>
      <div className="mt-2.5 flex gap-2">
        <button type="button" onClick={onCancel}
          className="rounded-pill border border-line px-3 py-1 text-[12px] font-semibold text-ink-2 hover:text-ink">Not now</button>
        <button type="button" onClick={onAccept}
          className="rounded-pill bg-yang px-3.5 py-1 text-[12px] font-bold text-on-accent hover:opacity-90">Got it — call</button>
      </div>
    </div>
  );
}
