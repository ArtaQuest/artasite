import { memo, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { roomsCall, roomsIce, roomsMessages, roomsSend, type Room } from "../../lib/api";
import { decodePayload, encodePayload, type ChatPayload } from "../../lib/chatpayload";
import {
  Call, callSupported, devicePrefs, hasRelay, listDevices, mediaErrorMessage, newCallSid, openCallMedia,
  openCamera, openDevice, rememberDevices, setIceServers,
  type CallMode, type CallState, type LinkReport,
} from "../../lib/webrtc";
import { WINDOW, elect, publishAnchor, score as linkScore, type Sample, type ScoreTable } from "../../lib/anchor";
import { Avatar } from "../ui";
import { CallModeChoice, LinkNote } from "./CallPanel";
import { callModePref, deviceSuggestedMode, linkShortfall, rememberCallMode, useVideoLive } from "./callmode";
import {
  DARK_SURFACE_CLASS,
  NOISE_FILTER_OPTIONS,
  audioButtonLabel,
  clampPipPosition,
  detectCameraFacing,
  findRoomComposer,
  handleCallEscape,
  inspectLocalTracks,
  isNoiseFilterActive,
  linkGrade,
  linkGradeLabel,
  participantsButtonLabel,
  pickActiveSpeaker,
  pipCornerCoords,
  resolveCallLayout,
  shouldEnableSpeakerDetection,
  shouldMirrorVideo,
  shouldShowPaceMeters,
  snapPipCorner,
  stageMaxWidthPx,
  toggleBoardView,
  toggleMenu,
  toggleStageView,
  videoButtonLabel,
  type CallMenu,
  type CallView,
  type PipCorner,
  type PipPosition,
} from "./call-toolbar";
import { Whiteboard, type Ping, type Stroke } from "./Whiteboard";
import { EpisodeRecorder } from "../cast/EpisodeRecorder";
import { IsoRecorder } from "../cast/IsoRecorder";
import { TranscriptPanel } from "../cast/TranscriptPanel";
import { WpmSpeedPill } from "../cast/WpmSpeedometer";
import { MeetingRecorder } from "./MeetingRecorder";
import { Appearance } from "./Appearance";
import { reshapeCapture, setStudio } from "../../lib/webrtc";
import {
  getEdgeAudioMode, getEdgeHandle, persistEdgeAudioMode, releaseAudioTrack, setStreamMicEnabled, type EdgeAudioMode,
} from "../../lib/edge-audio";
import { applyEdgeFallbackToStream, replaceStreamAudioTrack } from "../../lib/edge-audio-stream";
import { physicalMicId, selectedMicValue } from "../../lib/device-select";
import { RAW_AUDIO_CONSENT_COPY, RawAudioLegController, type RawLegState } from "../../lib/raw-audio-leg";
import { useLiveTranscript } from "../../lib/live-transcript";
import type { EpisodeSpec } from "../../lib/episode-frame";
import { NeonCMeters } from "../../features/golive/NeonCMeters";
import { useTranscriptSpeechAdapter } from "../../features/golive/speechAdapter";

/**
 * A group call — a MESH, with no server anywhere in it.
 *
 * Every participant holds one peer connection PER other participant, so the media still goes
 * directly between people exactly as a 1:1 call does (lib/webrtc). There is no bridge to relay it
 * and nobody in the middle, which is the whole reason group calling could be added at all without
 * standing up a server that would see everyone's camera. (A TURN relay, when the Vault holds one,
 * forwards encrypted packets for the pairs that cannot reach each other — it sees nothing.)
 */

type Peer = { uid: number; call: Call; stream: MediaStream | null; state: CallState | string };

/** The three sending modes in order, for "which of these is the better one". */
const RUNG: Record<Exclude<CallMode, "auto">, number> = { audio: 0, low: 1, full: 2 };

/** Older than this and the roster is UNKNOWN rather than unchanged — three missed 4s polls. */
const ROSTER_STALE_MS = 12000;

/** Root-mean-square level above which a voice counts as talking, and how long a new voice has to
 *  hold the floor before it takes the big tile. */
const SPEAK_MIN = 0.045;
const SPEAK_HOLD_MS = 1200;

/** ICE restarts per peer before giving up, and the pause before each (ms). */
const RESTART_WAIT_MS = [0, 3000, 6000, 12000, 20000, 30000];
/** The ANSWERING side's patience: reconnecting this long with no restart offer means the other
 *  side never noticed, and a fresh connection is asked for. */
const ANSWERER_PATIENCE_MS = 15000;

/** The reactions on offer. Six, on purpose: a palette is a picker, a row is a reflex. */
const CHEERS = ["👍", "👏", "❤️", "😂", "🎉", "🤔"];
const CHEER_MS = 3500;

const FOCUSABLE_SEL =
  'button:not([disabled]), select:not([disabled]), input:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])';

const PIP_CORNERS: readonly PipCorner[] = ["bottom-right", "bottom-left", "top-left", "top-right"];

/** How many remote cameras this device should DECODE at once. */
function decodeBudget(peers: number, mode: CallMode, sending: Exclude<CallMode, "auto">, wide: boolean): number {
  if (peers <= 0) return 0;
  if (mode === "audio") return 0;
  const nav = navigator as Navigator & {
    deviceMemory?: number;
    connection?: { saveData?: boolean; effectiveType?: string };
  };
  const conn = nav.connection;
  if (conn?.saveData === true) return Math.min(1, peers);
  if (conn?.effectiveType === "2g" || conn?.effectiveType === "slow-2g") return Math.min(1, peers);
  if (sending === "audio") return Math.min(1, peers);
  const cores = nav.hardwareConcurrency || 0;
  const mem = nav.deviceMemory;
  const modest = (cores > 0 && cores <= 4) || (mem !== undefined && mem <= 4);
  let n = wide ? 4 : 2;
  if (sending === "low") n = Math.min(n, 2);
  if (modest) n = Math.min(n, wide ? 3 : 2);
  return Math.min(n, peers);
}

/** WHO IS TALKING, read from the audio itself via Web Audio AnalyserNodes. */
function useSpeakers(entries: { uid: number; stream: MediaStream | null }[], enabled: boolean) {
  const [speaking, setSpeaking] = useState<number[]>([]);
  const [speaker, setSpeaker] = useState(0);
  const key = entries.map((e) => `${e.uid}:${e.stream?.id || ""}`).join(",") + (enabled ? "|on" : "|off");
  const streams = useRef(entries);
  streams.current = entries;

  useEffect(() => {
    if (!enabled) { setSpeaking([]); setSpeaker(0); return; }
    const Ctor = window.AudioContext
      || (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (!Ctor) return;
    let ctx: AudioContext;
    try { ctx = new Ctor(); } catch { return; }
    void ctx.resume?.().catch(() => undefined);

    const taps: { uid: number; src: MediaStreamAudioSourceNode; an: AnalyserNode }[] = [];
    for (const e of streams.current) {
      if (!e.stream || e.stream.getAudioTracks().length === 0) continue;
      try {
        const src = ctx.createMediaStreamSource(e.stream);
        const an = ctx.createAnalyser();
        an.fftSize = 256;
        src.connect(an);
        taps.push({ uid: e.uid, src, an });
      } catch { /* a browser that will not tap this stream — one quiet tile, not a failure */ }
    }
    if (taps.length === 0) { void ctx.close().catch(() => undefined); return; }

    const buf = new Uint8Array(taps[0].an.fftSize);
    const level: Record<number, number> = {};
    let held = 0;
    let candidate = 0;
    let since = 0;

    const iv = window.setInterval(() => {
      let best = 0;
      let bestLevel = SPEAK_MIN;
      const loud: number[] = [];
      for (const t of taps) {
        t.an.getByteTimeDomainData(buf);
        let sum = 0;
        for (let i = 0; i < buf.length; i++) { const v = (buf[i] - 128) / 128; sum += v * v; }
        const rms = Math.sqrt(sum / buf.length);
        const smoothed = (level[t.uid] || 0) * 0.6 + rms * 0.4;
        level[t.uid] = smoothed;
        if (smoothed > SPEAK_MIN) loud.push(t.uid);
        if (smoothed > bestLevel) { bestLevel = smoothed; best = t.uid; }
      }
      setSpeaking((cur) => (cur.join(",") === loud.join(",") ? cur : loud));
      const now = Date.now();
      if (best && best !== held) {
        if (candidate !== best) { candidate = best; since = now; }
        else if (now - since >= SPEAK_HOLD_MS) { held = best; candidate = 0; setSpeaker(best); }
      } else {
        candidate = 0;
      }
    }, 200);

    return () => {
      window.clearInterval(iv);
      for (const t of taps) { try { t.src.disconnect(); t.an.disconnect(); } catch { /* already gone */ } }
      void ctx.close().catch(() => undefined);
    };
  }, [key, enabled]);

  return { speaking, speaker };
}

/** The size of the box a grid lives in, read by a ResizeObserver rather than on every render. */
function useBox(ref: React.RefObject<HTMLElement | null>): { w: number; h: number } {
  const [box, setBox] = useState({ w: 0, h: 0 });
  useEffect(() => {
    const el = ref.current;
    if (!el || typeof ResizeObserver === "undefined") return;
    const ro = new ResizeObserver((entries) => {
      const r = entries[0]?.contentRect;
      if (r) setBox((cur) => (Math.abs(cur.w - r.width) < 2 && Math.abs(cur.h - r.height) < 2 ? cur : { w: r.width, h: r.height }));
    });
    ro.observe(el);
    return () => ro.disconnect();
  }, [ref]);
  return box;
}

/** How many columns give N 16:9 tiles the most pixels inside a W×H box. */
function fitColumns(n: number, w: number, h: number): { cols: number; tileW: number; tileH: number } {
  if (n <= 0 || w <= 0 || h <= 0) return { cols: 1, tileW: 0, tileH: 0 };
  let best = { cols: 1, tileW: 0, tileH: 0 };
  for (let cols = 1; cols <= n; cols++) {
    const rows = Math.ceil(n / cols);
    const tw = Math.min((w - (cols - 1) * 6) / cols, ((h - (rows - 1) * 6) / rows) * 16 / 9);
    const th = tw * 9 / 16;
    if (tw > best.tileW) best = { cols, tileW: tw, tileH: th };
  }
  return best;
}

/** A clock that ticks on its own, so the whole call is not re-rendered once a second to move it. */
function Elapsed({ since }: { since: number }) {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => { const t = window.setInterval(() => setNow(Date.now()), 1000); return () => window.clearInterval(t); }, []);
  const s = Math.max(0, Math.floor((now - since) / 1000));
  const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
  const text = (h ? `${h}:${String(m).padStart(2, "0")}` : String(m)) + ":" + String(sec).padStart(2, "0");
  return <span className="tabular-nums" data-ay-skip="1" title="How long you have been in this call">{text}</span>;
}

/** Isolated countdown pill so a running 5-minute timer does not re-render all of RoomCall twice a second. */
const CountdownPill = memo(function CountdownPill({ ends }: { ends: number }) {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const t = window.setInterval(() => setNow(Date.now()), 500);
    return () => window.clearInterval(t);
  }, [ends]);
  const left = Math.max(0, Math.round((ends - now) / 1000));
  return (
    <span
      className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums sm:px-2.5 sm:py-1 sm:text-[11.5px] ${
        left <= 10 ? "bg-yang text-on-accent" : "bg-white/10 text-white"
      }`}
      aria-live="polite"
      data-ay-skip="1"
    >
      <span aria-hidden="true">⏱️</span>
      {Math.floor(left / 60)}:{String(left % 60).padStart(2, "0")}
    </span>
  );
});

/** Live device list hook, refreshed on `devicechange` while any device popover is open. */
function useMediaDevices(active: boolean) {
  const [list, setList] = useState<{ cams: MediaDeviceInfo[]; mics: MediaDeviceInfo[]; outs: MediaDeviceInfo[] } | null>(null);
  useEffect(() => {
    if (!active) return;
    let dead = false;
    const read = () => { void listDevices().then((l) => { if (!dead) setList(l); }); };
    read();
    navigator.mediaDevices?.addEventListener?.("devicechange", read);
    return () => { dead = true; navigator.mediaDevices?.removeEventListener?.("devicechange", read); };
  }, [active]);
  return list;
}

export function RoomCall({ room, me, onLeft, episode, meeting }: {
  room: Room;
  me: number;
  onLeft: () => void;
  /** Present when this call IS a meeting and not an ArtaCast episode. */
  meeting?: { id: number; title: string; hostId: number } | null;
  /** Present when this call is an ArtaCast recording. */
  episode?: EpisodeSpec | null;
}) {
  const [peers, setPeers] = useState<Record<number, Peer>>({});
  const [recOn, setRecOn] = useState(false);
  const [liveOn, setLiveOn] = useState(false);
  const [liveUrl, setLiveUrl] = useState("");
  const [local, setLocal] = useState<MediaStream | null>(null);
  const [micOn, setMicOn] = useState(true);
  const [camOn, setCamOn] = useState(true);
  const [edgeMode, setEdgeMode] = useState<EdgeAudioMode>(getEdgeAudioMode);
  const [edgeFallback, setEdgeFallback] = useState<string | null>(null);
  const [rawState, setRawState] = useState<RawLegState>("idle");
  const rawLegRef = useRef<RawAudioLegController | null>(null);
  const micOnRef = useRef(micOn);
  const [err, setErr] = useState<string | null>(null);
  const [note, setNote] = useState<string | null>(null);
  const [sharing, setSharing] = useState(false);
  const [strokes, setStrokes] = useState<Stroke[]>([]);
  const [pings, setPings] = useState<Ping[]>([]);
  const camTrack = useRef<MediaStreamTrack | null>(null);
  const [focus, setFocus] = useState(false);
  const [view, setView] = useState<CallView>("grid");
  const [sharer, setSharer] = useState(0);
  const [hands, setHands] = useState<Record<number, boolean>>({});
  const [mics, setMics] = useState<Record<number, boolean>>({});
  const [cheers, setCheers] = useState<Record<number, { emoji: string; at: number }>>({});
  const [timerEnds, setTimerEnds] = useState<number | null>(null);
  const [mode, setMode] = useState<CallMode>(callModePref);
  const [suggested] = useState(deviceSuggestedMode);
  const modeRef = useRef(mode);
  const [links, setLinks] = useState<Record<number, LinkReport>>({});
  const scores = useRef<ScoreTable>({});
  const samples = useRef<Sample[]>([]);
  const anchorRef = useRef(0);
  const held = useRef(0);
  const sendingVideo = Object.values(links).every((l) => l.videoOn !== false);
  const [pins, setPins] = useState<number[]>([]);
  const [openTileUid, setOpenTileUid] = useState<number | null>(null);
  const [openMenu, setOpenMenu] = useState<CallMenu>("");
  const [paceOpen, setPaceOpen] = useState(false);
  const [gaugesOpen, setGaugesOpen] = useState(true);
  const [pipCorner, setPipCorner] = useState<PipCorner>("bottom-right");
  const [pipPos, setPipPos] = useState<PipPosition | null>(null);
  const [pipDragging, setPipDragging] = useState(false);
  const [, setTrackTick] = useState(0);
  const mobileStageRef = useRef<HTMLDivElement | null>(null);
  const pipRef = useRef<HTMLDivElement | null>(null);
  const pipDragRef = useRef<{ pointerId: number; dx: number; dy: number } | null>(null);
  const callSectionRef = useRef<HTMLElement | null>(null);
  const toolbarRef = useRef<HTMLDivElement | null>(null);
  const menuTriggerRef = useRef<HTMLButtonElement | null>(null);
  const tileMenuTriggerRef = useRef<HTMLButtonElement | null>(null);
  const popoverRef = useRef<HTMLDivElement | null>(null);
  const chatFocusTimerRef = useRef<number | null>(null);
  const calls = useRef(new Map<number, Call>());
  const seen = useRef(new Set<number>());
  const media = useRef<MediaStream | null>(null);
  const opening = useRef<Promise<MediaStream | null> | null>(null);
  const torn = useRef(false);
  const lastSig = useRef(0);
  const sid = useRef(newCallSid());
  const remoteSid = useRef(new Map<number, string>());
  const begunAt = useRef(new Map<number, number>());
  const restarts = useRef(new Map<number, number>());
  const restartTimers = useRef(new Map<number, number>());
  const [retryTick, setRetryTick] = useState(0);
  const [iceReady, setIceReady] = useState(false);
  const startedAt = useRef(Date.now());
  const videoEls = useRef(new Map<number, HTMLVideoElement>());
  const [sinkId, setSinkId] = useState(() => devicePrefs().out || "");
  const [micChoice, setMicChoice] = useState("");
  const committedMicRef = useRef(devicePrefs().mic || "");
  const micSwitchSeq = useRef(0);
  const hostId = episode?.host_id || room.owner;
  const isHost = hostId === me;

  const deviceList = useMediaDevices(openMenu === "audio" || openMenu === "video");

  function togglePopover(target: Exclude<CallMenu, "">, trigger: HTMLButtonElement | null) {
    const next = toggleMenu(openMenu, target);
    setOpenMenu(next);
    if (!next) {
      (trigger ?? menuTriggerRef.current)?.focus();
      return;
    }
    menuTriggerRef.current = trigger;
  }

  function closePopover(restoreFocus = false) {
    setOpenMenu("");
    if (restoreFocus) menuTriggerRef.current?.focus();
  }

  useEffect(() => {
    if (!openMenu) return;
    const pop = popoverRef.current;
    if (pop) {
      const first = pop.querySelector<HTMLElement>(FOCUSABLE_SEL);
      (first ?? pop).focus();
    }
    const onOutside = (e: PointerEvent) => {
      if (toolbarRef.current && !toolbarRef.current.contains(e.target as Node)) {
        setOpenMenu("");
      }
    };
    document.addEventListener("pointerdown", onOutside);
    return () => document.removeEventListener("pointerdown", onOutside);
  }, [openMenu]);

  useEffect(() => () => {
    if (chatFocusTimerRef.current !== null) {
      window.clearTimeout(chatFocusTimerRef.current);
      chatFocusTimerRef.current = null;
    }
  }, []);

  useEffect(() => {
    micOnRef.current = micOn;
    rawLegRef.current?.setMuted(!micOn);
  }, [micOn]);

  const episodeId = Number(episode?.request_id ?? 0);
  const rawMicDeviceId = physicalMicId(local?.getAudioTracks()[0], getEdgeHandle)
    || committedMicRef.current
    || devicePrefs().mic
    || undefined;
  const rawMicDeviceIdRef = useRef(rawMicDeviceId);
  rawMicDeviceIdRef.current = rawMicDeviceId;

  useEffect(() => {
    if (!liveOn || !(episodeId > 0)) {
      rawLegRef.current?.stop();
      rawLegRef.current = null;
      setRawState("idle");
      return;
    }
    const ctrl = new RawAudioLegController({
      episodeId,
      deviceId: rawMicDeviceIdRef.current,
      muted: !micOnRef.current,
      onStateChange: setRawState,
    });
    rawLegRef.current = ctrl;
    void ctrl.probe();
    return () => {
      ctrl.stop();
      if (rawLegRef.current === ctrl) rawLegRef.current = null;
    };
  }, [liveOn, episodeId]);

  useEffect(() => {
    if (!liveOn || !(episodeId > 0)) return;
    void rawLegRef.current?.switchDevice(rawMicDeviceId);
  }, [liveOn, episodeId, rawMicDeviceId]);

  const handleEdgeFallback = useCallback((reason: string, sourceTrack: MediaStreamTrack) => {
    setEdgeFallback(reason);
    const s = media.current;
    if (!s || !applyEdgeFallbackToStream(s, sourceTrack, micOnRef.current)) return;
    for (const c of calls.current.values()) c.replaceAudio(sourceTrack);
    setLocal(new MediaStream(s.getTracks()));
  }, []);

  async function changeEdgeMode(next: EdgeAudioMode) {
    persistEdgeAudioMode(next);
    setEdgeMode(next);
    setEdgeFallback(null);
    const s = media.current;
    if (!s) return;
    const reqId = ++micSwitchSeq.current;
    const prefMic = committedMicRef.current || devicePrefs().mic || "";
    try {
      let track: MediaStreamTrack;
      let usedMic = prefMic;
      try {
        track = await openDevice("mic", prefMic, modeRef.current, { onEdgeFallback: handleEdgeFallback });
      } catch (e) {
        if (!prefMic) throw e;
        usedMic = "";
        track = await openDevice("mic", "", modeRef.current, { onEdgeFallback: handleEdgeFallback });
      }
      if (reqId !== micSwitchSeq.current || torn.current) {
        void releaseAudioTrack(track);
        return;
      }
      replaceStreamAudioTrack(s, track);
      setStreamMicEnabled(s, micOnRef.current);
      for (const c of calls.current.values()) c.replaceAudio(track);
      committedMicRef.current = usedMic;
      setMicChoice(usedMic);
      if (usedMic !== prefMic) rememberDevices({ mic: "" });
      setLocal(new MediaStream(s.getTracks()));
    } catch (e) {
      setErr(mediaErrorMessage(e));
    }
  }

  const studioWanted = !!episode || recOn || liveOn;
  const broadcastRef = useRef(studioWanted);
  useEffect(() => { broadcastRef.current = studioWanted; }, [studioWanted]);
  useEffect(() => {
    setStudio(studioWanted);
    if (studioWanted) for (const t of media.current?.getVideoTracks() ?? []) void reshapeCapture(t);
    return () => setStudio(false);
  }, [studioWanted]);

  useEffect(() => {
    let done = false;
    const go = () => { if (!done) { done = true; setIceReady(true); } };
    roomsIce().then((r) => { setIceServers(r.servers); go(); }).catch(go);
    const t = window.setTimeout(go, 1500);
    return () => { window.clearTimeout(t); };
  }, []);

  const [wide, setWide] = useState(() => {
    try { return window.matchMedia("(min-width: 640px)").matches; } catch { return true; }
  });
  useEffect(() => {
    let mq: MediaQueryList;
    try { mq = window.matchMedia("(min-width: 640px)"); } catch { return; }
    const on = () => setWide(mq.matches);
    on();
    if (mq.addEventListener) { mq.addEventListener("change", on); return () => mq.removeEventListener("change", on); }
    mq.addListener(on);
    return () => mq.removeListener(on);
  }, []);

  const [roster, setRoster] = useState<number[]>(room.in_call);
  const rosterOkAt = useRef(Date.now());
  const hiddenFrom = useRef<CallMode | null>(null);
  useEffect(() => { setRoster((cur) => (cur.join() === room.in_call.join() ? cur : room.in_call)); }, [room.in_call]);
  const others = roster.filter((u) => u !== me);
  const othersRef = useRef(others);
  othersRef.current = others;

  useEffect(() => {
    if (!me) return;
    let stop = false;
    const beat = window.setInterval(() => {
      if (stop) return;
      const mine = linkScore(samples.current);
      scores.current[me] = { score: mine, at: Date.now() };
      if (mine > 0) void signal({ v: 2, t: "link", score: mine });
      const r = elect(scores.current, anchorRef.current, held.current, Date.now());
      held.current = r.held;
      anchorRef.current = r.anchor;
      publishAnchor(room.id, r.anchor);
    }, 20000);
    return () => { stop = true; window.clearInterval(beat); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [me, room.id]);

  async function signal(p: ChatPayload) {
    const body = encodePayload(p);
    const tries = p.t === "rtc" ? 4 : 2;
    for (let i = 0; i < tries; i++) {
      const ok = await roomsSend(room.id, { body, notify: 0 }).then(() => true).catch(() => false);
      if (ok) return;
      await new Promise((r) => window.setTimeout(r, 1500 * 2 ** i));
    }
  }

  function say(text: string, ms = 6000) {
    setNote(text);
    window.setTimeout(() => setNote((cur) => (cur === text ? null : cur)), ms);
  }

  const localMedia = useCallback(async (): Promise<MediaStream | null> => {
    if (media.current) return media.current;
    if (opening.current) return opening.current;
    const p = (async () => {
      try {
        const s = await openCallMedia(modeRef.current, { onEdgeFallback: handleEdgeFallback });
        if (torn.current) { s.getTracks().forEach((t) => { if (t.kind === "audio") void releaseAudioTrack(t); else t.stop(); }); return null; }
        media.current = s;
        setLocal(s);
        setCamOn(s.getVideoTracks().length > 0);
        return s;
      } catch (e) {
        setErr(mediaErrorMessage(e));
        return null;
      } finally { opening.current = null; }
    })();
    opening.current = p;
    return p;
  }, [handleEdgeFallback]);

  const canShare = typeof navigator !== "undefined"
    && typeof navigator.mediaDevices?.getDisplayMedia === "function";

  async function toggleShare() {
    if (sharing) { await stopShare(); return; }
    try {
      const disp = await navigator.mediaDevices.getDisplayMedia({ video: true, audio: false });
      const screen = disp.getVideoTracks()[0];
      if (!screen) return;
      camTrack.current = media.current?.getVideoTracks()[0] ?? null;
      for (const c of calls.current.values()) c.replaceVideo(screen);
      if (media.current) {
        media.current.getVideoTracks().forEach((t) => media.current?.removeTrack(t));
        media.current.addTrack(screen);
        setLocal(new MediaStream(media.current.getTracks()));
      }
      screen.onended = () => { void stopShare(); };
      setSharing(true);
      setSharer(me);
      setView("stage");
      void signal({ v: 2, t: "share", on: true });
    } catch (e) {
      if ((e as { name?: string })?.name !== "NotAllowedError") setErr(mediaErrorMessage(e));
    }
  }

  async function stopShare() {
    const cam = camTrack.current;
    for (const c of calls.current.values()) if (cam) c.replaceVideo(cam);
    if (media.current) {
      media.current.getVideoTracks().forEach((t) => { if (t !== cam) { t.stop(); media.current?.removeTrack(t); } });
      if (cam) media.current.addTrack(cam);
      setLocal(new MediaStream(media.current.getTracks()));
    }
    setSharing(false);
    setSharer((cur) => (cur === me ? 0 : cur));
    setView((v) => (v === "stage" ? "grid" : v));
    void signal({ v: 2, t: "share", on: false });
  }

  function forget(uid: number) {
    calls.current.get(uid)?.close();
    calls.current.delete(uid);
    remoteSid.current.delete(uid);
    const t = restartTimers.current.get(uid);
    if (t) { window.clearTimeout(t); restartTimers.current.delete(uid); }
    restarts.current.delete(uid);
    setOpenTileUid((cur) => (cur === uid ? null : cur));
    setPeers((cur) => { const n = { ...cur }; delete n[uid]; return n; });
    setLinks((cur) => { const n = { ...cur }; delete n[uid]; return n; });
  }

  function onPathLost(uid: number) {
    const c = calls.current.get(uid);
    if (!c || c.closed) return;
    if (restartTimers.current.has(uid)) return;
    const n = restarts.current.get(uid) || 0;
    if (me < uid) {
      const wait = RESTART_WAIT_MS[Math.min(n, RESTART_WAIT_MS.length - 1)];
      restartTimers.current.set(uid, window.setTimeout(async () => {
        restartTimers.current.delete(uid);
        const live = calls.current.get(uid);
        if (!live || live.closed) return;
        restarts.current.set(uid, n + 1);
        if (n >= RESTART_WAIT_MS.length) {
          forget(uid);
          setRetryTick((t) => t + 1);
          return;
        }
        try {
          const sdp = await live.restart();
          if (sdp) await signal({ v: 2, t: "rtc", kind: "offer", sid: live.sid, sdp, to: uid, restart: true });
        } catch { /* the next lost report tries again */ }
      }, wait));
    } else {
      restartTimers.current.set(uid, window.setTimeout(() => {
        restartTimers.current.delete(uid);
        const live = calls.current.get(uid);
        if (!live || live.closed) return;
        const p = peersRef.current[uid];
        if (p && p.state === "live") return;
        forget(uid);
        void signal({ v: 2, t: "rtc", kind: "bye", sid: sid.current, to: uid, retry: true });
      }, ANSWERER_PATIENCE_MS));
    }
  }
  const peersRef = useRef(peers);
  peersRef.current = peers;

  function safeYoutubeUrl(u: unknown): string {
    if (typeof u !== "string") return "";
    return /^https:\/\/(www\.youtube\.com\/(watch\?v=|live\/)|youtu\.be\/)[A-Za-z0-9_-]{6,}/.test(u) ? u : "";
  }

  function broadcastData(pkt: Record<string, unknown>): void {
    const raw = JSON.stringify(pkt);
    for (const c of calls.current.values()) c.sendData(raw);
  }

  const memberName = useCallback(
    (uid: number) => room.members.find((m2) => m2.id === uid)?.name || (uid === me ? "You" : "Guest"),
    [room.members, me],
  );
  const localAudioTrack = local?.getAudioTracks()[0] ?? null;
  const physicalAudioTrack = localAudioTrack
    ? ((getEdgeHandle(localAudioTrack)?.sourceTrack as unknown as MediaStreamTrack | undefined) ?? localAudioTrack)
    : null;
  const transcript = useLiveTranscript({
    enabled: true,
    micOn,
    me,
    myName: memberName(me),
    callStartedAt: startedAt.current,
    nameFor: memberName,
    audioTrack: physicalAudioTrack,
    broadcastCaption: (pkt) => broadcastData(pkt as unknown as Record<string, unknown>),
  });
  const paceAdapter = useTranscriptSpeechAdapter({
    lines: transcript.lines,
    hostUid: hostId,
    enabled: shouldShowPaceMeters(gaugesOpen),
  });
  const myWpmStat = transcript.wpmStats[me];
  const pillSpeakers = Object.entries(transcript.wpmStats)
    .map(([u, st]) => {
      const uid = Number(u);
      return {
        name: uid === 0 ? "Live mix" : memberName(uid),
        wpm: transcript.speakerWpm[uid] ?? 0,
        mean: st.mean,
        std: st.std,
        n: st.n,
      };
    })
    .filter((s) => s.wpm > 0 || s.n > 0);

  const onPeerDataRef = useRef<(uid: number, raw: string) => void>(() => {});
  onPeerDataRef.current = (uid: number, raw: string) => {
    let pkt: Record<string, unknown>;
    try { pkt = JSON.parse(raw) as Record<string, unknown>; } catch { return; }
    if (!pkt || typeof pkt.t !== "string") return;
    if (pkt.t === "caption") {
      transcript.onPeerCaption(uid, pkt);
    } else if (pkt.t === "live" && uid === hostId) {
      const on = !!pkt.on;
      setLiveOn(on);
      setLiveUrl(on ? safeYoutubeUrl(pkt.url) : "");
    } else if (pkt.t === "rec" && uid === hostId) {
      setRecOn(!!pkt.on);
    }
  };

  function peerFor(uid: number): Call {
    const have = calls.current.get(uid);
    if (have && !have.closed) return have;
    const c = new Call(sid.current + ":" + uid, {
      onState: (st) => {
        if (st === "live") { restarts.current.delete(uid); const t = restartTimers.current.get(uid); if (t) { window.clearTimeout(t); restartTimers.current.delete(uid); } }
        setPeers((cur) => (cur[uid] ? { ...cur, [uid]: { ...cur[uid], state: st } } : cur));
      },
      onRestart: () => onPathLost(uid),
      onRemote: (stream) => setPeers((cur) => (cur[uid] ? { ...cur, [uid]: { ...cur[uid], stream } } : cur)),
      onLocal: () => {},
      onData: (raw) => onPeerDataRef.current(uid, raw),
      onLink: (r) => {
        setLinks((cur) => (same(cur[uid], r) ? cur : { ...cur, [uid]: r }));
        samples.current = [...samples.current.slice(-(WINDOW - 1)),
          { kbps: r.kbps, lossPct: r.lossPct, rttMs: r.rttMs, shed: r.videoOn === false }];
      },
    }, modeRef.current);
    calls.current.set(uid, c);
    begunAt.current.set(uid, Date.now());
    setPeers((cur) => ({ ...cur, [uid]: { uid, call: c, stream: null, state: "connecting" } }));
    return c;
  }

  const HANDSHAKE_MS = 25000;
  useEffect(() => {
    const t = window.setInterval(() => {
      const now = Date.now();
      for (const [uid, c] of calls.current) {
        if (c.closed) continue;
        const p = peersRef.current[uid];
        if (p && (p.state === "live" || p.state === "reconnecting" || p.state === "failed")) continue;
        const began = begunAt.current.get(uid) || now;
        if (now - began < HANDSHAKE_MS) continue;
        if (!others.includes(uid)) continue;
        forget(uid);
        if (me < uid) setRetryTick((x) => x + 1);
        else void signal({ v: 2, t: "rtc", kind: "bye", sid: sid.current, to: uid, retry: true });
      }
    }, 5000);
    return () => window.clearInterval(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [others.join(",")]);

  function tellCall(c: Call, m: CallMode) {
    try { c.setMode(m); } catch { /* no encoding control here — the call still runs */ }
  }

  useEffect(() => {
    const onVis = () => {
      if (document.visibilityState === "hidden") {
        if (broadcastRef.current) return;
        if (modeRef.current !== "audio") { hiddenFrom.current = modeRef.current; applyMode("audio", false); }
      } else if (hiddenFrom.current) {
        const back = hiddenFrom.current;
        hiddenFrom.current = null;
        applyMode(back, false);
      }
    };
    document.addEventListener("visibilitychange", onVis);
    return () => document.removeEventListener("visibilitychange", onVis);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function applyMode(next: CallMode, remember = true) {
    if (next === modeRef.current) { if (remember) closePopover(true); return; }
    modeRef.current = next;
    setMode(next);
    if (remember) rememberCallMode(next);
    for (const c of calls.current.values()) tellCall(c, next);
    const hasCam = !!media.current?.getVideoTracks().length;
    if (next !== "audio" && !hasCam) void addCamera();
    else if (next === "audio" && hasCam) dropCamera();
  }

  function dropCamera() {
    if (sharing) void stopShare();
    const s = media.current;
    if (!s) return;
    s.getVideoTracks().forEach((t) => { t.stop(); s.removeTrack(t); });
    camTrack.current = null;
    setLocal(new MediaStream(s.getTracks()));
    setCamOn(false);
  }

  async function addCamera(deviceId?: string) {
    const s = media.current;
    if (!s) return;
    try {
      const track = await openCamera(deviceId || devicePrefs().cam, modeRef.current);
      s.getVideoTracks().forEach((t) => { t.stop(); s.removeTrack(t); });
      s.addTrack(track);
      for (const c of calls.current.values()) { c.replaceVideo(track); tellCall(c, modeRef.current); }
      setLocal(new MediaStream(s.getTracks()));
      setCamOn(true);
    } catch (e) {
      setErr(mediaErrorMessage(e));
    }
  }

  async function switchDevice(kind: "cam" | "mic", deviceId: string): Promise<boolean> {
    const s = media.current;
    if (kind === "cam") {
      rememberDevices({ cam: deviceId });
      if (!s) return false;
      try {
        const track = await openDevice(kind, deviceId, modeRef.current, { onEdgeFallback: handleEdgeFallback });
        track.enabled = camOn;
        if (sharing) {
          camTrack.current?.stop();
          camTrack.current = track;
        } else {
          s.getVideoTracks().forEach((t) => { t.stop(); s.removeTrack(t); });
          s.addTrack(track);
          for (const c of calls.current.values()) { c.replaceVideo(track); tellCall(c, modeRef.current); }
        }
        setLocal(new MediaStream(s.getTracks()));
        return true;
      } catch (e) {
        setErr(mediaErrorMessage(e));
      }
      return false;
    }
    if (!s) return false;
    const reqId = ++micSwitchSeq.current;
    setMicChoice(deviceId);
    try {
      const track = await openDevice("mic", deviceId, modeRef.current, { onEdgeFallback: handleEdgeFallback });
      if (reqId !== micSwitchSeq.current || torn.current) {
        void releaseAudioTrack(track);
        return false;
      }
      if (getEdgeHandle(track)?.getMetrics().activeMode !== "native-fallback") setEdgeFallback(null);
      replaceStreamAudioTrack(s, track);
      setStreamMicEnabled(s, micOnRef.current);
      for (const c of calls.current.values()) c.replaceAudio(track);
      committedMicRef.current = deviceId;
      rememberDevices({ mic: deviceId });
      setLocal(new MediaStream(s.getTracks()));
      return true;
    } catch (e) {
      if (reqId === micSwitchSeq.current) {
        setMicChoice(committedMicRef.current);
        setErr(mediaErrorMessage(e));
      }
      return false;
    }
  }

  useEffect(() => {
    type Sentinel = { release: () => Promise<void> };
    const nav = navigator as Navigator & { wakeLock?: { request: (t: "screen") => Promise<Sentinel> } };
    if (!nav.wakeLock) return;
    let heldLock: Sentinel | null = null;
    let dead = false;
    const take = () => {
      if (dead || document.visibilityState !== "visible") return;
      nav.wakeLock?.request("screen").then((sn) => { if (dead) void sn.release(); else heldLock = sn; }).catch(() => undefined);
    };
    take();
    document.addEventListener("visibilitychange", take);
    return () => {
      dead = true;
      document.removeEventListener("visibilitychange", take);
      void heldLock?.release().catch(() => undefined);
    };
  }, []);

  useEffect(() => {
    if (!callSupported()) { setErr("This browser can’t make calls."); return; }
    torn.current = false;
    void localMedia();
    void roomsCall(room.id, "join").then((r) => { rosterOkAt.current = Date.now(); setRoster(r.in_call); }).catch(() => undefined);
    const t = setInterval(() => { void roomsCall(room.id, "join").then((r) => { rosterOkAt.current = Date.now(); setRoster(r.in_call); }).catch(() => undefined); }, 4000);
    const open = calls.current;
    const mine = media;
    const timers = restartTimers.current;
    return () => {
      clearInterval(t);
      void roomsCall(room.id, "leave");
      open.forEach((c) => c.close());
      open.clear();
      timers.forEach((id) => window.clearTimeout(id));
      timers.clear();
      torn.current = true;
      rawLegRef.current?.stop();
      rawLegRef.current = null;
      mine.current?.getTracks().forEach((t2) => { if (t2.kind === "audio") void releaseAudioTrack(t2); else t2.stop(); });
      mine.current = null;
    };
  }, [room.id, localMedia]);

  async function offerTo(uid: number) {
    const s = await localMedia();
    if (!s) return;
    const c = peerFor(uid);
    try {
      const sdp = await c.offer(true, s);
      await signal({ v: 2, t: "rtc", kind: "offer", sid: c.sid, sdp, to: uid });
    } catch (e) { setErr(mediaErrorMessage(e)); }
  }

  useEffect(() => {
    if (!iceReady) return;
    for (const uid of others) {
      if (me > uid) continue;
      if (calls.current.has(uid)) continue;
      void offerTo(uid);
    }
    const rosterFresh = Date.now() - rosterOkAt.current < ROSTER_STALE_MS;
    for (const [uid] of rosterFresh ? calls.current : []) {
      if (!others.includes(uid)) {
        forget(uid);
        setPins((cur) => (cur.includes(uid) ? cur.filter((u) => u !== uid) : cur));
        setSharer((cur) => (cur === uid ? 0 : cur));
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [others.join(","), iceReady, retryTick]);

  useEffect(() => {
    void signal({ v: 2, t: "mic", on: micOn });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [micOn]);

  useEffect(() => {
    let stop = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let inFlight = false;
    async function tick() {
      if (inFlight || stop) return;
      inFlight = true;
      timer = undefined;
      try {
        const page = await roomsMessages(room.id, lastSig.current ? { after: lastSig.current } : {});
        if (stop) return;
        const items = lastSig.current ? page.items : [...page.items].reverse();
        for (const m of items) {
          lastSig.current = Math.max(lastSig.current, m.id);
          if (m.sender === me || seen.current.has(m.id)) continue;
          seen.current.add(m.id);
          if (m.legacy) continue;
          const p = decodePayload(m.body);
          if (p.t === "draw") {
            if (p.clear) setStrokes([]);
            else if (p.undo) setStrokes((cur) => {
              const i = [...cur].reverse().findIndex((st) => st.by === m.sender);
              return i < 0 ? cur : cur.filter((_, j) => j !== cur.length - 1 - i);
            });
            else if (p.stroke) setStrokes((cur) => [...cur, { ...(p.stroke as Stroke), by: m.sender }]);
            continue;
          }
          if (p.t === "point") { setPings((cur) => [...cur.slice(-6), { x: p.x, y: p.y, at: Date.now(), by: m.sender }]); continue; }
          if (p.t === "hand") { setHands((cur) => ({ ...cur, [m.sender]: p.up })); continue; }
          if (p.t === "mic") { setMics((cur) => ({ ...cur, [m.sender]: p.on })); continue; }
          if (p.t === "timer") { setTimerEnds(p.ends); continue; }
          if (p.t === "rec") { if (m.sender === hostId) setRecOn(!!p.on); continue; }
          if (p.t === "live") {
            if (m.sender === hostId) {
              setLiveOn(!!p.on);
              setLiveUrl(p.on ? safeYoutubeUrl(p.url) : "");
            }
            continue;
          }
          if (p.t === "link") { scores.current[m.sender] = { score: p.score, at: Date.now() }; continue; }
          if (p.t === "cheer") {
            if (Date.now() - m.at * 1000 < 20000) showCheer(m.sender, p.emoji);
            continue;
          }
          if (p.t === "share") {
            setSharer((cur) => (p.on ? m.sender : (cur === m.sender ? 0 : cur)));
            if (p.on) setView("stage");
            else setView((v) => (v === "stage" && !pins.length ? "grid" : v));
            continue;
          }
          if (p.t === "hush") {
            if (m.sender !== hostId) continue;
            if (p.to && p.to !== me) continue;
            if (Date.now() - m.at * 1000 > 20000) continue;
            setMic(false);
            say(p.to ? "The host muted you. Unmute whenever you want to speak." : "The host muted everyone. Unmute whenever you want to speak.");
            continue;
          }
          if (p.t === "end") {
            if (m.sender !== hostId || Date.now() - m.at * 1000 > 20000) continue;
            void signal({ v: 2, t: "rtc", kind: "bye", sid: sid.current });
            onLeft();
            continue;
          }
          if (p.t !== "rtc" || p.to !== me) continue;
          if (p.kind === "offer" && p.sdp) {
            const have = calls.current.get(m.sender);
            if (p.restart && have && !have.closed) {
              const answer = await have.renegotiate(p.sdp).catch(() => "");
              if (answer) await signal({ v: 2, t: "rtc", kind: "answer", sid: p.sid, sdp: answer, to: m.sender });
              continue;
            }
            if (have) forget(m.sender);
            remoteSid.current.set(m.sender, p.sid);
            const s = await localMedia();
            if (!s) continue;
            const c = peerFor(m.sender);
            const answer = await c.answer(p.sdp, true, s).catch(() => null);
            if (answer) await signal({ v: 2, t: "rtc", kind: "answer", sid: p.sid, sdp: answer, to: m.sender });
          } else if (p.kind === "answer" && p.sdp) {
            await calls.current.get(m.sender)?.accept(p.sdp).catch(() => undefined);
          } else if (p.kind === "bye") {
            if (m.sender === hostId) { setRecOn(false); setLiveOn(false); setLiveUrl(""); }
            forget(m.sender);
            if (p.retry) setRetryTick((x) => x + 1);
            else { setSharer((cur) => (cur === m.sender ? 0 : cur)); setHands((cur) => ({ ...cur, [m.sender]: false })); }
          }
        }
      } catch { /* transient */ }
      inFlight = false;
      if (!stop && !timer) {
        const handshaking = othersRef.current.length === 0
          || othersRef.current.some((u) => peersRef.current[u]?.state !== "live");
        timer = setTimeout(() => { void tick(); }, handshaking ? 600 : 1500);
      }
    }
    void tick();
    const onVis = () => { if (!document.hidden && !inFlight) { clearTimeout(timer); timer = undefined; void tick(); } };
    document.addEventListener("visibilitychange", onVis);
    return () => {
      stop = true;
      clearTimeout(timer);
      document.removeEventListener("visibilitychange", onVis);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [room.id, me]);

  const myHand = !!hands[me];

  function showCheer(uid: number, emoji: string) {
    const at = Date.now();
    setCheers((cur) => ({ ...cur, [uid]: { emoji, at } }));
    window.setTimeout(() => setCheers((cur) => (cur[uid]?.at === at ? (() => { const n = { ...cur }; delete n[uid]; return n; })() : cur)), CHEER_MS);
  }
  function cheer(emoji: string) {
    showCheer(me, emoji);
    void signal({ v: 2, t: "cheer", emoji });
    closePopover(true);
  }

  // Re-inspect local track liveness if the OS revokes a track on mobile screen lock / backgrounding.
  useEffect(() => {
    if (!local) return;
    const checkTracks = () => {
      setTrackTick((n) => n + 1);
      const status = inspectLocalTracks(local);
      if (status.audioEnded && micOnRef.current) {
        setMicOn(false);
        say("Your microphone was interrupted — tap Audio to reconnect.");
      }
      if (status.videoEnded) {
        setCamOn((wasOn) => {
          if (wasOn) say("Your camera was interrupted — tap Video to turn it back on.");
          return false;
        });
      }
    };
    const tracks = local.getTracks();
    tracks.forEach((t) => t.addEventListener("ended", checkTracks));
    const onVis = () => {
      if (document.visibilityState === "visible") checkTracks();
    };
    document.addEventListener("visibilitychange", onVis);
    window.addEventListener("pageshow", checkTracks);
    return () => {
      tracks.forEach((t) => t.removeEventListener("ended", checkTracks));
      document.removeEventListener("visibilitychange", onVis);
      window.removeEventListener("pageshow", checkTracks);
    };
  }, [local]);

  const localTracks = inspectLocalTracks(local);

  function setMic(on: boolean) {
    micOnRef.current = on;
    setStreamMicEnabled(media.current, on);
    setMicOn(on);
  }
  function toggleMic() {
    if (!micOn && localTracks.audioEnded) {
      void switchDevice("mic", committedMicRef.current || devicePrefs().mic || "").then((ok) => {
        if (ok) setMic(true);
      });
      return;
    }
    setMic(!micOn);
  }

  const hasCam = localTracks.hasLiveVideo;
  function toggleCam() {
    if (!hasCam) {
      if (mode === "audio") applyMode("auto"); else void addCamera();
      return;
    }
    setCamOn((v) => { media.current?.getVideoTracks().forEach((t) => (t.enabled = !v)); return !v; });
  }
  function toggleHand() {
    setHands((cur) => ({ ...cur, [me]: !myHand }));
    void signal({ v: 2, t: "hand", up: !myHand });
  }

  function openChat() {
    setOpenMenu("");
    if (focus) setFocus(false);
    if (chatFocusTimerRef.current !== null) window.clearTimeout(chatFocusTimerRef.current);
    chatFocusTimerRef.current = window.setTimeout(() => {
      chatFocusTimerRef.current = null;
      const boxEl = findRoomComposer<HTMLTextAreaElement>(callSectionRef.current);
      if (boxEl) {
        boxEl.scrollIntoView({ behavior: "smooth", block: "nearest" });
        boxEl.focus();
      }
    }, 50);
  }

  // Escape closes any open tile menu, toolbar popover, pace panel, or focus mode in the
  // capture phase and stops propagation so surrounding room/dock Escape handlers do not also fire.
  useEffect(() => {
    if (openTileUid === null && !openMenu && !paceOpen && !focus) return;
    const onEscape = (e: KeyboardEvent) => {
      if (e.key !== "Escape" || e.metaKey || e.ctrlKey || e.altKey || e.defaultPrevented) return;
      const hadTileMenu = openTileUid !== null;
      const hadMenu = !!openMenu;
      const res = handleCallEscape({ openTileUid, openMenu, paceOpen, focus });
      if (!res.handled) return;
      e.stopPropagation();
      e.preventDefault();
      setOpenTileUid(res.openTileUid);
      setOpenMenu(res.openMenu);
      setPaceOpen(res.paceOpen);
      setFocus(res.focus);
      if (hadTileMenu && res.openTileUid === null) {
        tileMenuTriggerRef.current?.focus();
        tileMenuTriggerRef.current = null;
      } else if (hadMenu && !res.openMenu) {
        menuTriggerRef.current?.focus();
      }
    };
    document.addEventListener("keydown", onEscape, true);
    return () => document.removeEventListener("keydown", onEscape, true);
  }, [openTileUid, openMenu, paceOpen, focus]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.metaKey || e.ctrlKey || e.altKey) return;
      const t = e.target as HTMLElement | null;
      if (t && (t.tagName === "INPUT" || t.tagName === "TEXTAREA" || t.tagName === "SELECT" || t.isContentEditable)) return;
      const k = e.key.toLowerCase();
      if (k === "m") { toggleMic(); e.preventDefault(); }
      else if (k === "v") { toggleCam(); e.preventDefault(); }
      else if (k === "h") { toggleHand(); e.preventDefault(); }
      else if (k === "f") { setFocus((f) => !f); e.preventDefault(); }
    };
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [micOn, hasCam, mode, myHand]);

  const tiles = Object.values(peers);
  const episodePeers = useMemo(
    () => Object.values(peers).map((p) => ({ uid: p.uid, stream: p.stream })),
    [peers],
  );
  const meetingPeers = useMemo(
    () => Object.values(peers).map((p) => ({
      uid: p.uid,
      stream: p.stream,
      name: room.members.find((m2) => m2.id === p.uid)?.name || "Guest",
    })),
    [peers, room.members],
  );
  const reports = Object.values(links);
  const worst = reports.reduce<LinkReport | null>((a, r) => {
    if (!a) return r;
    if (a.videoOn !== r.videoOn) return a.videoOn ? r : a;
    return r.lossPct > a.lossPct ? r : a;
  }, null);
  const hasLinkShortfall = !!worst && !!linkShortfall(worst, mode);
  const shed = reports.filter((r) => !r.videoOn).length;
  const coping: Exclude<CallMode, "auto"> = reports.length
    ? reports.reduce<Exclude<CallMode, "auto">>((b, r) => (RUNG[r.sending] > RUNG[b] ? r.sending : b), "audio")
    : (mode === "auto" ? "full" : mode);

  const budget = decodeBudget(tiles.length, mode, coping, wide);
  const { speaking, speaker } = useSpeakers(
    tiles.map((p) => ({ uid: p.uid, stream: p.stream })),
    shouldEnableSpeakerDetection(tiles.length),
  );
  const layoutMode = resolveCallLayout(view, wide);
  const stageUid = pickActiveSpeaker({
    pins,
    sharer,
    speaker,
    peerUids: tiles.map((p) => p.uid),
    me,
  });
  const shown = new Set<number>();
  const cap = Math.min(Math.max(budget, pins.length), tiles.length);
  for (const uid of [...pins, ...(stageUid ? [stageUid] : []), ...(speaker ? [speaker] : []), ...tiles.map((p) => p.uid)]) {
    if (shown.size >= cap) break;
    if (peers[uid]) shown.add(uid);
  }
  const hidden = tiles.length - shown.size;
  const constrained = hidden > 0 || pins.length > 0;

  const togglePin = useCallback((uid: number) => {
    setPins((cur) => (cur.includes(uid) ? cur.filter((u) => u !== uid) : [...cur, uid].slice(-3)));
  }, []);

  const nameOf = (uid: number) => room.members.find((m2) => m2.id === uid);

  const handleTileMenuToggle = useCallback((uid: number, trigger: HTMLButtonElement | null) => {
    setOpenTileUid((cur) => {
      const next = cur === uid ? null : uid;
      tileMenuTriggerRef.current = next === null ? null : trigger;
      return next;
    });
  }, []);

  const handleTileMenuClose = useCallback((uid: number) => {
    setOpenTileUid((cur) => (cur === uid ? null : cur));
    tileMenuTriggerRef.current = null;
  }, []);

  const handleTileVideo = useCallback((uid: number, el: HTMLVideoElement | null) => {
    if (el) videoEls.current.set(uid, el);
    else videoEls.current.delete(uid);
  }, []);

  const hushPeerRef = useRef<(uid: number) => void>(() => undefined);
  hushPeerRef.current = (uid: number) => {
    const who = nameOf(uid);
    void signal({ v: 2, t: "hush", to: uid });
    say(`Asked ${who?.name || "them"} to mute.`);
  };
  const handleTileHush = useCallback((uid: number) => {
    hushPeerRef.current(uid);
  }, []);

  const pipOk = typeof document !== "undefined" && !!(document as Document & { pictureInPictureEnabled?: boolean }).pictureInPictureEnabled;
  async function popOut() {
    const doc = document as Document & { pictureInPictureElement?: Element | null; exitPictureInPicture?: () => Promise<void> };
    if (doc.pictureInPictureElement) { await doc.exitPictureInPicture?.().catch(() => undefined); return; }
    const want = [stageUid, speaker, ...tiles.map((p) => p.uid)].find((u) => u && videoEls.current.get(u)?.srcObject);
    const el = want ? videoEls.current.get(want) : undefined;
    if (!el) { say("Nobody's picture to pop out yet."); return; }
    try { await (el as HTMLVideoElement & { requestPictureInPicture: () => Promise<unknown> }).requestPictureInPicture(); }
    catch { say("This browser wouldn’t pop the picture out."); }
  }

  const tileFor = (p: Peer, big: boolean) => {
    const who = nameOf(p.uid);
    return <Tile key={p.uid} uid={p.uid} stream={p.stream} label={who?.name || "Member"} name={who?.name}
      avatar={who?.avatar} state={p.state} hand={!!hands[p.uid]} micOff={mics[p.uid] === false}
      video={shown.has(p.uid)} pinned={pins.includes(p.uid)}
      speaking={speaking.includes(p.uid)} cheer={cheers[p.uid]?.emoji} cheerAt={cheers[p.uid]?.at}
      grade={linkGrade(links[p.uid])} sinkId={sinkId} sharing={sharer === p.uid}
      big={big}
      note="Not shown here"
      menuOpen={openTileUid === p.uid}
      onMenuToggle={handleTileMenuToggle}
      onMenuClose={handleTileMenuClose}
      onToggle={constrained ? togglePin : undefined}
      onPin={togglePin}
      onHush={isHost ? handleTileHush : undefined}
      onVideo={handleTileVideo} />;
  };
  const myMirror = shouldMirrorVideo(sharing, detectCameraFacing(local?.getVideoTracks()[0]));
  const myTile = (
    <Tile key="me" uid={me} stream={local} label="You" muted mirror={myMirror} name={nameOf(me)?.name || "You"} hand={myHand} micOff={!micOn}
      video={hasCam} note="Sound only" cheer={cheers[me]?.emoji} cheerAt={cheers[me]?.at} sharing={sharing}
      big={stageUid === me} />
  );

  const boardEl = (
    <Whiteboard
      strokes={strokes} pings={pings} tall={focus}
      canUndo={strokes.some((st) => st.by === me)}
      onStroke={(st) => { setStrokes((cur) => [...cur, { ...st, by: me }]); void signal({ v: 2, t: "draw", stroke: st }); }}
      onClear={() => { setStrokes([]); void signal({ v: 2, t: "draw", clear: true }); }}
      onUndo={() => {
        setStrokes((cur) => {
          const i = [...cur].reverse().findIndex((st) => st.by === me);
          return i < 0 ? cur : cur.filter((_, j) => j !== cur.length - 1 - i);
        });
        void signal({ v: 2, t: "draw", undo: true });
      }}
      onPoint={(x, y) => { setPings((cur) => [...cur.slice(-6), { x, y, at: Date.now(), by: me }]); void signal({ v: 2, t: "point", x, y }); }} />
  );

  const participantIds = Array.from(new Set([me, ...roster, ...tiles.map((p) => p.uid)]));
  const participantCount = participantIds.length;
  const total = tiles.length + 1;
  const gridCols = total <= 1 ? "grid-cols-1"
    : total === 2 ? "grid-cols-1 sm:grid-cols-2"
    : total <= 4 ? "grid-cols-2"
    : "grid-cols-2 sm:grid-cols-3";

  const gridRef = useRef<HTMLDivElement | null>(null);
  const box = useBox(gridRef);
  const fit = focus && layoutMode === "desktop-grid" ? fitColumns(total, box.w, box.h) : null;
  const fitStyle = fit && fit.tileW > 0
    ? { gridTemplateColumns: `repeat(${fit.cols}, ${Math.floor(fit.tileW)}px)`, justifyContent: "center", alignContent: "center" } as React.CSSProperties
    : undefined;

  const anyHand = Object.entries(hands).some(([, up]) => up);
  const relay = hasRelay();
  const failedPeers = tiles.filter((p) => p.state === "failed" || p.state === "reconnecting");

  const focusRing = "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus";
  const tbBtn = `inline-flex min-h-[44px] min-w-[48px] shrink-0 flex-col items-center justify-center gap-0.5 rounded-xl px-2 py-1 text-ink transition-colors sm:min-h-[48px] sm:min-w-[56px] sm:px-2.5 sm:py-1.5 ${focusRing}`;
  const tbSecondaryBtn = `hidden sm:inline-flex min-h-[44px] min-w-[48px] shrink-0 flex-col items-center justify-center gap-0.5 rounded-xl px-2 py-1 text-ink transition-colors sm:min-h-[48px] sm:min-w-[56px] sm:px-2.5 sm:py-1.5 ${focusRing}`;
  const tbIdle = "hover:bg-white/10 text-ink/90";
  const tbActive = "bg-white/15 text-white";
  const tbAlert = "bg-red-500/20 text-red-300 hover:bg-red-500/30";
  const caretBtn = `inline-flex min-h-[44px] min-w-[44px] shrink-0 items-center justify-center rounded-xl text-[12px] text-ink-2 transition-colors hover:bg-white/10 hover:text-white sm:min-h-[48px] sm:min-w-0 sm:w-9 ${focusRing}`;
  const desktopPopH = focus ? "sm:max-h-[65dvh]" : "sm:max-h-[50dvh]";
  const mobilePopBottom = focus ? "bottom-[calc(4rem+env(safe-area-inset-bottom))]" : "bottom-16";
  const menuShell = `fixed inset-x-2 ${mobilePopBottom} z-[100] max-h-[65dvh] overflow-y-auto rounded-2xl border border-white/15 bg-[#1b1b1f]/95 p-3 text-ink shadow-2xl backdrop-blur-md focus:outline-none sm:absolute sm:inset-x-auto sm:bottom-full sm:start-3 sm:z-30 sm:mb-2 ${desktopPopH} sm:w-[360px] [@media(max-height:500px)]:max-h-[75dvh]`;

  const stagePeer = stageUid === me ? null : peers[stageUid];
  const showMobilePip = layoutMode === "mobile-stage" && stageUid !== me;

  // Keep draggable mobile self-view PiP anchored to its snapped corner across resizes and rotations.
  useEffect(() => {
    if (!showMobilePip) return;
    const syncCorner = () => {
      if (pipDragRef.current) return;
      const stage = mobileStageRef.current;
      const pip = pipRef.current;
      if (!stage || !pip) return;
      const sr = stage.getBoundingClientRect();
      const pr = pip.getBoundingClientRect();
      if (sr.width <= 0 || sr.height <= 0 || pr.width <= 0 || pr.height <= 0) return;
      setPipPos(pipCornerCoords(pipCorner, sr.width, sr.height, pr.width, pr.height));
    };
    syncCorner();
    const ro = typeof ResizeObserver !== "undefined" ? new ResizeObserver(syncCorner) : null;
    if (ro && mobileStageRef.current) ro.observe(mobileStageRef.current);
    window.addEventListener("orientationchange", syncCorner);
    return () => {
      ro?.disconnect();
      window.removeEventListener("orientationchange", syncCorner);
    };
  }, [showMobilePip, pipCorner, focus]);

  function onPipPointerDown(e: React.PointerEvent<HTMLDivElement>) {
    const stage = mobileStageRef.current;
    const pip = pipRef.current;
    if (!stage || !pip) return;
    const sr = stage.getBoundingClientRect();
    const pr = pip.getBoundingClientRect();
    const curX = pr.left - sr.left;
    const curY = pr.top - sr.top;
    pipDragRef.current = { pointerId: e.pointerId, dx: e.clientX - sr.left - curX, dy: e.clientY - sr.top - curY };
    setPipDragging(true);
    setPipPos(clampPipPosition({ x: curX, y: curY }, sr.width, sr.height, pr.width, pr.height));
    try { e.currentTarget.setPointerCapture(e.pointerId); } catch { /* synthetic pointer */ }
  }

  function onPipPointerMove(e: React.PointerEvent<HTMLDivElement>) {
    const drag = pipDragRef.current;
    if (!drag || drag.pointerId !== e.pointerId) return;
    const stage = mobileStageRef.current;
    const pip = pipRef.current;
    if (!stage || !pip) return;
    const sr = stage.getBoundingClientRect();
    const pr = pip.getBoundingClientRect();
    const next = clampPipPosition(
      { x: e.clientX - sr.left - drag.dx, y: e.clientY - sr.top - drag.dy },
      sr.width,
      sr.height,
      pr.width,
      pr.height,
    );
    setPipPos(next);
  }

  function endPipDrag(e: React.PointerEvent<HTMLDivElement>) {
    const drag = pipDragRef.current;
    if (!drag || drag.pointerId !== e.pointerId) return;
    pipDragRef.current = null;
    setPipDragging(false);
    try {
      if (e.currentTarget.hasPointerCapture?.(e.pointerId)) e.currentTarget.releasePointerCapture(e.pointerId);
    } catch { /* fine */ }
    const stage = mobileStageRef.current;
    const pip = pipRef.current;
    if (!stage || !pip) return;
    const sr = stage.getBoundingClientRect();
    const pr = pip.getBoundingClientRect();
    const cur = clampPipPosition(
      { x: e.clientX - sr.left - drag.dx, y: e.clientY - sr.top - drag.dy },
      sr.width,
      sr.height,
      pr.width,
      pr.height,
    );
    const corner = snapPipCorner(cur, sr.width, sr.height, pr.width, pr.height);
    setPipCorner(corner);
    setPipPos(pipCornerCoords(corner, sr.width, sr.height, pr.width, pr.height));
  }

  function cancelPipDrag(e: React.PointerEvent<HTMLDivElement>) {
    const drag = pipDragRef.current;
    if (!drag || drag.pointerId !== e.pointerId) return;
    pipDragRef.current = null;
    setPipDragging(false);
    try {
      if (e.currentTarget.hasPointerCapture?.(e.pointerId)) e.currentTarget.releasePointerCapture(e.pointerId);
    } catch { /* fine */ }
    const stage = mobileStageRef.current;
    const pip = pipRef.current;
    if (!stage || !pip) return;
    const sr = stage.getBoundingClientRect();
    const pr = pip.getBoundingClientRect();
    if (sr.width <= 0 || sr.height <= 0 || pr.width <= 0 || pr.height <= 0) return;
    setPipPos(pipCornerCoords(pipCorner, sr.width, sr.height, pr.width, pr.height));
  }

  function cyclePipCorner() {
    setPipCorner((cur) => PIP_CORNERS[(PIP_CORNERS.indexOf(cur) + 1) % PIP_CORNERS.length]);
  }

  const stageMaxW = focus ? stageMaxWidthPx(box.h) : undefined;
  const stageEl = (
    <div className={`flex min-h-0 w-full flex-1 flex-col gap-1.5 overflow-y-auto p-1.5`}>
      <div className={`min-h-0 w-full ${focus ? "flex flex-1 items-center justify-center" : ""}`}>
        <div className={focus ? "max-h-full w-full" : "w-full"} style={stageMaxW ? { maxWidth: stageMaxW } : undefined}>
          {stageUid === me ? myTile : stagePeer ? tileFor(stagePeer, true) : myTile}
        </div>
      </div>
      <div className="flex shrink-0 gap-1.5 overflow-x-auto">
        {stageUid !== me && <div className="w-28 shrink-0 sm:w-40">{myTile}</div>}
        {tiles.filter((p) => p.uid !== stageUid).map((p) => <div key={p.uid} className="w-28 shrink-0 sm:w-40">{tileFor(p, false)}</div>)}
      </div>
    </div>
  );

  const stripPeers = tiles.filter((p) => p.uid !== stageUid);
  const mobileStageEl = (
    <div className="flex min-h-0 w-full flex-1 flex-col gap-1.5 overflow-y-auto p-1.5">
      <div ref={mobileStageRef} className={`relative min-h-0 w-full ${focus ? "flex flex-1 items-center justify-center" : ""}`}>
        <div className={focus ? "max-h-full w-full" : "w-full"} style={stageMaxW ? { maxWidth: stageMaxW } : undefined}>
          {stageUid === me ? myTile : stagePeer ? tileFor(stagePeer, true) : myTile}
        </div>
        {showMobilePip && (
          <div
            ref={pipRef}
            role="region"
            aria-label="Your camera preview — drag to move"
            onPointerDown={onPipPointerDown}
            onPointerMove={onPipPointerMove}
            onPointerUp={endPipDrag}
            onPointerCancel={cancelPipDrag}
            style={pipPos ? { left: pipPos.x, top: pipPos.y } : undefined}
            className={`absolute z-20 w-28 touch-none select-none overflow-hidden rounded-xl border border-white/20 bg-[#161619] shadow-lg ${
              pipPos ? "" : "bottom-2 end-2"
            } ${pipDragging ? "cursor-grabbing ring-2 ring-yang" : "cursor-grab"}`}
          >
            {myTile}
            <button
              type="button"
              onClick={(e) => { e.stopPropagation(); cyclePipCorner(); }}
              onPointerDown={(e) => e.stopPropagation()}
              className="sr-only focus:not-sr-only focus:absolute focus:inset-x-1 focus:top-1 focus:z-10 focus:rounded-md focus:bg-black/85 focus:px-2 focus:py-1 focus:text-[11px] focus:font-semibold focus:text-white"
            >
              Move preview corner
            </button>
          </div>
        )}
      </div>
      {stripPeers.length > 0 && (
        <div className="flex shrink-0 snap-x snap-mandatory gap-1.5 overflow-x-auto pb-0.5" aria-label="Other participants">
          {stripPeers.map((p) => (
            <div key={p.uid} className="w-28 shrink-0 snap-start">{tileFor(p, false)}</div>
          ))}
        </div>
      )}
    </div>
  );

  return (
    <section
      ref={callSectionRef}
      className={focus
        ? `fixed inset-0 z-[95] flex h-[100dvh] flex-col overflow-hidden bg-[#0d0d0f] pt-[env(safe-area-inset-top)] pl-[env(safe-area-inset-left)] pr-[env(safe-area-inset-right)] text-ink ${DARK_SURFACE_CLASS}`
        : `flex shrink-0 flex-col border-b border-line bg-[#0d0d0f] text-ink ${DARK_SURFACE_CLASS}`}
      aria-label="Room call">

      {/* Dedicated non-overlapping call status header bar — never overlaps the whiteboard toolbar */}
      <div
        role="region"
        aria-label="Call status"
        className="flex shrink-0 flex-wrap items-center gap-1.5 border-b border-white/10 bg-[#121215] px-2 py-1.5 sm:px-3"
      >
        <span className="inline-flex items-center gap-1 rounded-full bg-white/10 px-2 py-0.5 text-[11px] font-medium text-white/90 sm:gap-1.5 sm:px-2.5 sm:py-1 sm:text-[11.5px]">
          <Elapsed since={startedAt.current} />
          {tiles.length === 0 && (
            <>
              <span className="text-white/70 sm:hidden">· Waiting</span>
              <span className="hidden text-white/70 sm:inline">· Waiting for others</span>
            </>
          )}
        </span>
        {recOn && (
          <span
            className="inline-flex items-center gap-1.5 rounded-full bg-red-600/90 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-white sm:px-2.5 sm:py-1"
            role="status"
            aria-label="Recording in progress"
          >
            <span className="h-2 w-2 animate-pulse rounded-full bg-white" aria-hidden="true" />
            <span>REC</span>
          </span>
        )}
        {liveOn && (
          <span
            className="inline-flex items-center gap-1.5 rounded-full bg-red-600 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-white sm:px-2.5 sm:py-1"
            role="status"
            aria-label="Live stream in progress"
          >
            <span className="h-2 w-2 animate-pulse rounded-full bg-white" aria-hidden="true" />
            <span>LIVE</span>
          </span>
        )}
        {timerEnds && <CountdownPill ends={timerEnds} />}
        {(rawState === "connecting" || rawState === "streaming" || rawState === "reconnecting") && (
          <span className="inline-flex items-center gap-1.5 rounded-full bg-white/10 px-2 py-0.5 text-[11px] font-medium text-white sm:px-2.5 sm:py-1" role="status">
            <span
              className={`h-2 w-2 rounded-full ${rawState === "streaming" ? "bg-emerald-500" : "bg-amber-500"}`}
              aria-hidden="true"
            />
            <span>
              {rawState === "streaming"
                ? "Studio audio"
                : rawState === "reconnecting"
                  ? "Studio audio: reconnecting"
                  : "Studio audio: connecting"}
            </span>
            <button
              type="button"
              onClick={() => rawLegRef.current?.stop()}
              className="inline-flex min-h-[44px] items-center px-1.5 font-semibold underline underline-offset-2 sm:min-h-[32px]"
            >
              Stop
            </button>
          </span>
        )}
        {anyHand && (
          <span className="inline-flex max-w-[160px] items-center gap-1 truncate rounded-full bg-yang/90 px-2 py-0.5 text-[11px] font-semibold text-on-accent shadow-sm sm:max-w-none sm:px-2.5 sm:py-1 sm:text-[11.5px]" data-ay-skip="1">
            <span aria-hidden="true">✋</span>
            <span className="truncate">
              {Object.entries(hands).filter(([, up]) => up).map(([u]) => (Number(u) === me ? "You" : nameOf(Number(u))?.name || "Someone")).join(", ")}
            </span>
          </span>
        )}
        <div className="ms-auto flex items-center gap-1.5">
          <button
            type="button"
            onClick={() => setGaugesOpen((v) => !v)}
            aria-pressed={gaugesOpen}
            aria-label={gaugesOpen ? "Hide pace gauges" : "Show pace gauges"}
            className={`inline-flex min-h-[44px] items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold transition-colors sm:min-h-[32px] ${
              gaugesOpen ? "bg-white/15 text-white" : "bg-white/[0.06] text-ink-2 hover:bg-white/10 hover:text-white"
            } ${focusRing}`}
          >
            <span aria-hidden="true">🎛️</span>
            <span>Gauges</span>
          </button>
          <button
            type="button"
            onClick={() => setPaceOpen((v) => !v)}
            aria-expanded={paceOpen}
            aria-label="Toggle speaking speedometer and auto-transcript"
            className={`inline-flex min-h-[44px] items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold tabular-nums transition-colors sm:min-h-[32px] ${
              paceOpen ? "bg-yang text-on-accent" : "bg-white/[0.06] text-ink-2 hover:bg-white/10 hover:text-white"
            } ${focusRing}`}
            data-ay-skip="1"
          >
            <span aria-hidden="true">⏱</span>
            <span>{transcript.wpm > 0 ? `${transcript.wpm} WPM` : "Pace"}</span>
          </button>
        </div>
      </div>

      {/* Edge-to-edge video / whiteboard stage */}
      <div className={`relative flex min-h-0 w-full flex-col bg-black ${focus ? "flex-1 overflow-y-auto" : view === "board" ? "overflow-y-auto" : "max-h-[54dvh] overflow-hidden [@media(max-height:500px)]:max-h-[58dvh]"}`}>
        {view === "board" && focus && (
          <div className="flex min-h-0 flex-1 flex-col">{boardEl}</div>
        )}
        {view === "board" && !focus && (
          <div className="flex min-h-0 flex-col">
            {boardEl}
            <div className="flex shrink-0 gap-1.5 overflow-x-auto border-t border-white/10 p-1.5">
              <div className="w-28 shrink-0 sm:w-36">{myTile}</div>
              {tiles.map((p) => <div key={p.uid} className="w-28 shrink-0 sm:w-36">{tileFor(p, false)}</div>)}
            </div>
          </div>
        )}
        {view === "stage" && stageEl}
        {layoutMode === "mobile-stage" && mobileStageEl}
        {/* HIDDEN, NEVER UNMOUNTED — preserves remote audio playback while whiteboard/stage is active. */}
        <div
          ref={gridRef}
          className={`grid grid-flow-row-dense w-full gap-1.5 p-1.5 ${
            layoutMode !== "desktop-grid" ? "hidden" : focus ? "min-h-0 flex-1 overflow-y-auto" : "max-h-[54dvh] min-h-0 flex-1 overflow-y-auto"
          } ${fitStyle ? "" : gridCols}`}
          style={fitStyle}
        >
          {layoutMode === "desktop-grid" && myTile}
          {layoutMode === "desktop-grid" && tiles.map((p) => tileFor(p, p.uid === speaker && tiles.length >= 2 && !fit))}
        </div>

        {focus && view === "board" && (
          <div className="flex shrink-0 gap-1.5 overflow-x-auto border-t border-white/10 p-1.5 sm:grid sm:grid-flow-row-dense sm:grid-cols-6 sm:overflow-visible">
            <div className="w-24 shrink-0 sm:w-auto">{myTile}</div>
            {tiles.map((p) => <div key={p.uid} className="w-24 shrink-0 sm:w-auto">{tileFor(p, false)}</div>)}
          </div>
        )}
      </div>

      {/* Transient notices, link warnings, and broadcast/recording banners */}
      {err && (
        <p role="alert" className="flex shrink-0 flex-wrap items-center gap-2 border-t border-white/10 bg-[#161619] px-3 py-1.5 text-[12px] text-yang">
          <span>{err}</span>
          <button type="button" onClick={() => setErr(null)} className={`inline-flex min-h-[44px] items-center px-2 font-semibold underline underline-offset-2 sm:min-h-0 sm:px-0 ${focusRing}`}>Dismiss</button>
        </p>
      )}
      {(hasLinkShortfall || failedPeers.length > 0 || (shed > 0 && shed < reports.length) || hidden > 0 || note) && (
        <div className="flex shrink-0 flex-col gap-1 border-t border-white/10 bg-[#161619] px-3 py-1.5">
          {hasLinkShortfall && <LinkNote link={worst} mode={mode} />}
          {failedPeers.length > 0 && (
            <p className="text-[12px] leading-relaxed text-ink-2" role="status">
              Reconnecting to <span data-ay-skip="1">{failedPeers.map((p) => nameOf(p.uid)?.name || "someone").join(", ")}</span>…
              {!relay && failedPeers.some((p) => p.state === "failed") && " Some networks only connect through a relay, and this call has none — a different network on either side usually fixes it."}
            </p>
          )}
          {shed > 0 && shed < reports.length && (
            <p className="text-[12px] leading-relaxed text-ink-3">
              Your camera is paused towards <span data-ay-skip="1">{shed}</span> of{" "}
              <span data-ay-skip="1">{reports.length}</span> — everyone else still sees you
            </p>
          )}
          {hidden > 0 && (
            <p className="text-[12px] leading-relaxed text-ink-3">
              Showing <span data-ay-skip="1">{shown.size}</span> of{" "}
              <span data-ay-skip="1">{tiles.length}</span> cameras. Everyone is still heard — you can open any tile.
            </p>
          )}
          {note && <p className="text-[12.5px] leading-relaxed text-ink" role="status">{note}</p>}
        </div>
      )}

      {liveOn && rawState === "awaiting-consent" && (
        <div className="flex shrink-0 flex-wrap items-center gap-2 border-t border-line px-3 py-2 text-[12px] text-ink" role="region" aria-label={RAW_AUDIO_CONSENT_COPY.title}>
          <div className="min-w-0 flex-1">
            <p className="font-semibold">{RAW_AUDIO_CONSENT_COPY.title}</p>
            <p className="text-[11.5px] opacity-90">{RAW_AUDIO_CONSENT_COPY.body}</p>
          </div>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={() => void rawLegRef.current?.accept()}
              className={`inline-flex min-h-[44px] items-center rounded bg-ink px-3 py-1 text-[11.5px] font-semibold text-paper sm:min-h-0 sm:px-2.5 ${focusRing}`}
            >
              {RAW_AUDIO_CONSENT_COPY.allowLabel}
            </button>
            <button
              type="button"
              onClick={() => rawLegRef.current?.decline()}
              className={`inline-flex min-h-[44px] items-center rounded border border-line px-3 py-1 text-[11.5px] font-semibold text-ink sm:min-h-0 sm:px-2.5 ${focusRing}`}
            >
              {RAW_AUDIO_CONSENT_COPY.declineLabel}
            </button>
          </div>
        </div>
      )}
      {liveOn && !isHost && (
        <p className="flex shrink-0 flex-wrap items-center gap-2 border-t border-line px-3 py-1.5 text-[12.5px] font-semibold text-ink" role="status">
          <span className="h-2.5 w-2.5 animate-pulse rounded-full bg-red-500" aria-hidden="true" />
          <span>{episode ? "This episode is streaming live on YouTube" : "This meeting is streaming live on YouTube"}</span>
          {liveUrl && (
            <a href={liveUrl} target="_blank" rel="noopener noreferrer" data-ay-skip="1"
              className="ms-auto text-[12px] text-yin-ink underline underline-offset-2">
              Watch on YouTube ↗
            </a>
          )}
        </p>
      )}
      {recOn && (episode ? episode.host_id !== me : meeting ? meeting.hostId !== me : false) && (
        <p className="flex shrink-0 items-center gap-2 border-t border-line px-3 py-1.5 text-[12.5px] font-semibold text-ink" role="status">
          <span className="h-2.5 w-2.5 animate-pulse rounded-full bg-red-500" aria-hidden="true" /> {episode ? "The host is recording this episode" : "The host is recording this meeting"}
        </p>
      )}
      {shouldShowPaceMeters(gaugesOpen) && (
        <NeonCMeters adapter={paceAdapter} />
      )}
      {episode && episode.host_id !== me && (
        <IsoRecorder local={local} on={recOn} meetId={episode.meet_id} me={me} spec={episode} />
      )}
      {episode && episode.host_id === me && (
        <EpisodeRecorder spec={episode} local={local} me={me} meetId={episode.meet_id}
          peers={episodePeers}
          onRecState={(on) => {
            setRecOn(on);
            broadcastData({ t: "rec", on });
            void signal({ v: 2, t: "rec", on });
          }}
          onLiveState={(on, url) => {
            const safe = on ? safeYoutubeUrl(url) : "";
            setLiveOn((prev) => {
              if (prev !== on) {
                broadcastData({ t: "live", on, url: safe });
                void signal({ v: 2, t: "live", on, ...(safe ? { url: safe } : {}) });
              }
              return on;
            });
            setLiveUrl(safe);
          }} />
      )}
      {!episode && meeting && meeting.hostId === me && (
        <MeetingRecorder meetId={meeting.id} title={meeting.title} local={local} me={me}
          myName={nameOf(me)?.name || "You"}
          peers={meetingPeers}
          onRecState={(on) => {
            setRecOn(on);
            broadcastData({ t: "rec", on });
            void signal({ v: 2, t: "rec", on });
          }} />
      )}
      {!episode && meeting && meeting.hostId !== me && (
        <IsoRecorder local={local} on={recOn} meetId={meeting.id} me={me} spec={null} who={nameOf(me)?.name || "guest"} />
      )}

      {paceOpen && (
        <div className={`shrink-0 border-t border-white/10 bg-[#161619] p-2.5 ${focus ? "max-h-[28dvh] overflow-y-auto" : ""}`}>
          <TranscriptPanel
            lines={transcript.lines}
            interims={transcript.interims}
            wpm={transcript.wpm}
            avgWpm={transcript.avgWpm}
            speakerWpm={transcript.speakerWpm}
            wpmStats={transcript.wpmStats}
            asrActive={transcript.asrActive}
            nameFor={memberName}
            requestId={episode?.request_id}
            meetId={episode?.meet_id || meeting?.id}
            canSave={isHost}
          />
        </div>
      )}

      {/* Zoom-style bottom toolbar + anchored popovers (toolbar before popovers in DOM order) */}
      <div ref={toolbarRef} className={`relative shrink-0 border-t border-white/10 bg-[#161619] ${focus ? "pb-[env(safe-area-inset-bottom)]" : ""}`}>
        {/* Single Zoom-style bottom toolbar row: scrollable controls + pinned red ❌ Leave */}
        <div
          role="toolbar"
          aria-label="Call controls"
          className={`flex items-center gap-1.5 px-1.5 py-1.5 sm:px-3 sm:py-2 ${focus ? "" : "pe-16 sm:pe-3"}`}
        >
          <div className="flex min-w-0 flex-1 items-center gap-1 overflow-x-auto sm:gap-1.5">
            {/* 🎤 Audio + ^ caret */}
            <div className="inline-flex shrink-0 items-center rounded-xl bg-white/[0.04]">
              <button
                type="button"
                onClick={toggleMic}
                title="M"
                aria-label={audioButtonLabel(micOn)}
                aria-pressed={!micOn}
                className={`${tbBtn} ${micOn ? tbIdle : tbAlert}`}
              >
                <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">{micOn ? "🎤" : "🔇"}</span>
                <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Audio</span>
              </button>
              <button
                type="button"
                onClick={(e) => togglePopover("audio", e.currentTarget)}
                aria-label="Audio settings"
                aria-expanded={openMenu === "audio"}
                aria-haspopup="dialog"
                className={`${caretBtn} ${openMenu === "audio" ? "bg-white/15 text-white" : ""}`}
              >
                <span aria-hidden="true">^</span>
              </button>
            </div>

            {/* 📹 Video + ^ caret */}
            <div className="inline-flex shrink-0 items-center rounded-xl bg-white/[0.04]">
              <button
                type="button"
                onClick={toggleCam}
                title="V"
                aria-label={videoButtonLabel(hasCam, camOn)}
                aria-pressed={!(hasCam && camOn)}
                className={`${tbBtn} ${hasCam && camOn ? tbIdle : tbAlert}`}
              >
                <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">📹</span>
                <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Video</span>
              </button>
              <button
                type="button"
                onClick={(e) => togglePopover("video", e.currentTarget)}
                aria-label="Video settings"
                aria-expanded={openMenu === "video"}
                aria-haspopup="dialog"
                className={`${caretBtn} ${openMenu === "video" ? "bg-white/15 text-white" : ""}`}
              >
                <span aria-hidden="true">^</span>
              </button>
            </div>

            {/* 👥 Participants (with live count) */}
            <button
              type="button"
              onClick={(e) => togglePopover("participants", e.currentTarget)}
              aria-label={participantsButtonLabel(participantCount)}
              aria-expanded={openMenu === "participants"}
              aria-haspopup="dialog"
              className={`${tbBtn} ${openMenu === "participants" ? tbActive : tbIdle}`}
            >
              <span className="inline-flex items-baseline gap-1 text-[18px] leading-none sm:text-[20px]">
                <span aria-hidden="true">👥</span>
                <span className="text-[11px] font-bold tabular-nums text-white/90" data-ay-skip="1">{participantCount}</span>
              </span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Participants</span>
            </button>

            {/* 💬 Chat (desktop primary; grouped into More overflow sheet on mobile < 640px) */}
            <button
              type="button"
              onClick={openChat}
              aria-label="Open chat"
              className={`${tbSecondaryBtn} ${tbIdle}`}
            >
              <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">💬</span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Chat</span>
            </button>

            {/* ❤️ React */}
            <button
              type="button"
              onClick={(e) => togglePopover("react", e.currentTarget)}
              aria-label="Reactions"
              aria-expanded={openMenu === "react"}
              aria-haspopup="dialog"
              className={`${tbSecondaryBtn} ${openMenu === "react" || myHand ? tbActive : tbIdle}`}
            >
              <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">❤️</span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">React</span>
            </button>

            {/* 🧑‍🏫 Whiteboard */}
            <button
              type="button"
              onClick={() => setView((v) => toggleBoardView(v))}
              aria-label="Toggle whiteboard"
              aria-pressed={view === "board"}
              className={`${tbSecondaryBtn} ${view === "board" ? tbActive : tbIdle}`}
            >
              <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">🧑‍🏫</span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Whiteboard</span>
            </button>

            {/* 🔊 Speaker view */}
            <button
              type="button"
              onClick={() => setView((v) => toggleStageView(v))}
              aria-label={sharer ? "Toggle shared screen view" : "Toggle speaker view"}
              aria-pressed={view === "stage"}
              className={`${tbSecondaryBtn} ${view === "stage" ? tbActive : tbIdle}`}
            >
              <span className="inline-flex items-center gap-1 text-[18px] leading-none sm:text-[20px]">
                <span aria-hidden="true">🔊</span>
                {sharing && (
                  <span className={`h-2 w-2 rounded-full ${sendingVideo ? "bg-yang" : "bg-ink-3"}`} aria-hidden="true" />
                )}
              </span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">Speaker</span>
            </button>

            {/* ⋯ More */}
            <button
              type="button"
              onClick={(e) => togglePopover("more", e.currentTarget)}
              aria-label="More options"
              aria-expanded={openMenu === "more"}
              aria-haspopup="dialog"
              className={`${tbBtn} ${openMenu === "more" ? tbActive : tbIdle}`}
            >
              <span className="text-[18px] leading-none sm:text-[20px]" aria-hidden="true">⋯</span>
              <span className="whitespace-nowrap text-[10.5px] font-medium leading-tight sm:text-[11px]">More</span>
            </button>
          </div>

          {/* Red ❌ Leave pinned outside horizontal scroller at right */}
          <button
            type="button"
            onClick={() => { void signal({ v: 2, t: "rtc", kind: "bye", sid: sid.current }); onLeft(); }}
            aria-label="Leave call"
            className={`inline-flex min-h-[44px] min-w-[52px] shrink-0 flex-col items-center justify-center gap-0.5 rounded-xl bg-red-600 px-2.5 py-1 text-white transition-colors hover:bg-red-500 sm:min-h-[48px] sm:min-w-[60px] sm:px-3.5 sm:py-1.5 ${focusRing}`}
          >
            <span className="text-[16px] leading-none sm:text-[18px]" aria-hidden="true">❌</span>
            <span className="whitespace-nowrap text-[10.5px] font-semibold leading-tight sm:text-[11px]">Leave</span>
          </button>
        </div>

        {openMenu === "audio" && (
          <div ref={popoverRef} tabIndex={-1} className={menuShell} role="dialog" aria-label="Audio settings">
            <AudioMenu
              local={local}
              list={deviceList}
              micChoice={micChoice}
              sinkId={sinkId}
              edgeMode={edgeMode}
              edgeFallback={edgeFallback}
              onMic={(id) => void switchDevice("mic", id)}
              onOut={(id) => { setSinkId(id); rememberDevices({ out: id }); }}
              onEdgeMode={(m) => void changeEdgeMode(m)}
            />
          </div>
        )}

        {openMenu === "video" && (
          <div ref={popoverRef} tabIndex={-1} className={menuShell} role="dialog" aria-label="Video settings">
            <VideoMenu
              local={local}
              list={deviceList}
              onCam={(id) => void switchDevice("cam", id)}
              onNote={say}
            />
          </div>
        )}

        {openMenu === "participants" && (
          <div ref={popoverRef} tabIndex={-1} className={menuShell} role="dialog" aria-label="Participants">
            <div className="mb-2 flex items-center justify-between gap-2">
              <h3 className="text-[13px] font-semibold text-white">
                Participants <span className="text-ink-3" data-ay-skip="1">({participantCount})</span>
              </h3>
              <button
                type="button"
                onClick={() => closePopover(true)}
                aria-label="Close participants"
                className={`grid h-11 w-11 place-items-center rounded-full text-ink-2 hover:bg-white/10 hover:text-white sm:h-8 sm:w-8 ${focusRing}`}
              >
                ✕
              </button>
            </div>
            <ul className="flex flex-col gap-1.5" data-ay-skip="1">
              {participantIds.map((uid) => {
                const who = nameOf(uid);
                const isSelf = uid === me;
                const muted = isSelf ? !micOn : mics[uid] === false;
                const raised = !!hands[uid];
                const talking = !isSelf && speaking.includes(uid);
                return (
                  <li key={uid} className="flex items-center gap-2.5 rounded-xl bg-white/[0.04] px-2.5 py-2">
                    <Avatar src={who?.avatar} name={who?.name || (isSelf ? "You" : "Guest")} className="h-7 w-7 shrink-0" />
                    <span className="min-w-0 flex-1 truncate text-[13px] text-white">
                      {who?.name || (isSelf ? "You" : "Guest")}
                      {isSelf && <span className="ms-1 text-[11.5px] text-ink-3">(You)</span>}
                      {uid === hostId && <span className="ms-1.5 rounded bg-white/10 px-1.5 py-0.5 text-[10px] uppercase tracking-wide text-ink-2">Host</span>}
                    </span>
                    {talking && <span className="text-[11px] font-semibold text-yang">Speaking</span>}
                    {raised && <span title="Hand raised" aria-label="Hand raised">✋</span>}
                    <span aria-label={muted ? "Muted" : "Audio on"} title={muted ? "Muted" : "Audio on"}>
                      {muted ? "🔇" : "🎤"}
                    </span>
                    {isHost && !isSelf && (
                      <button
                        type="button"
                        onClick={() => { void signal({ v: 2, t: "hush", to: uid }); say(`Asked ${who?.name || "them"} to mute.`); }}
                        className={`inline-flex min-h-[44px] items-center rounded-lg border border-white/15 px-3 py-1 text-[11px] font-semibold text-ink-2 hover:bg-white/10 hover:text-white sm:min-h-0 sm:px-2 ${focusRing}`}
                      >
                        Mute
                      </button>
                    )}
                  </li>
                );
              })}
            </ul>
            <p className="mt-2.5 text-[11.5px] leading-relaxed text-ink-3">
              {participantCount <= 1
                ? "You’re the only one here — invite someone, or just sit for a while."
                : <>Direct between all <span data-ay-skip="1">{participantCount}</span> of you — no server in between{relay ? ", a relay only where two devices can’t reach each other" : ""}.</>}
            </p>
            {(isHost && tiles.length > 0) && (
              <div className="mt-3 flex flex-wrap gap-2 border-t border-white/10 pt-2.5">
                <button
                  type="button"
                  onClick={() => { void signal({ v: 2, t: "hush" }); say("Asked everyone to mute."); closePopover(true); }}
                  className={`inline-flex min-h-[44px] items-center gap-1.5 rounded-xl border border-white/15 px-3 text-[12px] font-semibold text-white hover:bg-white/10 sm:h-10 sm:min-h-0 ${focusRing}`}
                >
                  <span aria-hidden="true">🔇</span> Mute everyone
                </button>
                <button
                  type="button"
                  onClick={() => {
                    if (!window.confirm("End the call for everyone here?")) return;
                    void signal({ v: 2, t: "end" }).then(() => { void signal({ v: 2, t: "rtc", kind: "bye", sid: sid.current }); onLeft(); });
                  }}
                  className={`inline-flex min-h-[44px] items-center gap-1.5 rounded-xl bg-red-600/90 px-3 text-[12px] font-semibold text-white hover:bg-red-500 sm:h-10 sm:min-h-0 ${focusRing}`}
                >
                  <span aria-hidden="true">❌</span> End for everyone
                </button>
              </div>
            )}
          </div>
        )}

        {openMenu === "react" && (
          <div
            ref={popoverRef}
            tabIndex={-1}
            className={`fixed inset-x-2 ${mobilePopBottom} z-[100] max-h-[65dvh] overflow-y-auto rounded-2xl border border-white/15 bg-[#1b1b1f]/95 p-3 text-ink shadow-2xl backdrop-blur-md focus:outline-none sm:absolute sm:inset-x-auto sm:bottom-full sm:start-1/2 sm:z-30 sm:mb-2 sm:w-auto sm:-translate-x-1/2 [@media(max-height:500px)]:max-h-[75dvh]`}
            role="dialog"
            aria-label="Reactions"
          >
            <div className="flex flex-wrap items-center justify-center gap-1.5" role="group" aria-label="Quick reactions">
              {CHEERS.map((e) => (
                <button
                  key={e}
                  type="button"
                  onClick={() => cheer(e)}
                  aria-label={`React ${e}`}
                  className={`grid h-11 w-11 place-items-center rounded-xl text-[24px] transition-transform hover:scale-110 hover:bg-white/10 ${focusRing}`}
                >
                  <span data-ay-skip="1">{e}</span>
                </button>
              ))}
            </div>
            <div className="mt-2.5 border-t border-white/10 pt-2.5">
              <button
                type="button"
                onClick={() => { toggleHand(); closePopover(true); }}
                aria-pressed={myHand}
                className={`flex h-11 w-full items-center justify-center gap-2 rounded-xl px-3 text-[13px] font-semibold transition-colors ${
                  myHand ? "bg-yang text-on-accent" : "bg-white/[0.06] text-white hover:bg-white/10"
                } ${focusRing}`}
              >
                <span aria-hidden="true">✋</span>
                <span>{myHand ? "Lower hand" : "Raise hand"}</span>
              </button>
            </div>
          </div>
        )}

        {openMenu === "more" && (
          <div
            ref={popoverRef}
            tabIndex={-1}
            className={`fixed inset-x-2 ${mobilePopBottom} z-[100] max-h-[65dvh] overflow-y-auto rounded-2xl border border-white/15 bg-[#1b1b1f]/95 p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] text-ink shadow-2xl backdrop-blur-md focus:outline-none sm:absolute sm:inset-x-auto sm:bottom-full sm:end-3 sm:z-30 sm:mb-2 sm:pb-3 ${desktopPopH} sm:w-[360px] [@media(max-height:500px)]:max-h-[75dvh]`}
            role="dialog"
            aria-label="More call controls"
          >
            <div className="mb-2 grid grid-cols-2 gap-1.5 border-b border-white/10 pb-2.5 sm:hidden" role="group" aria-label="Mobile call controls">
              <button
                type="button"
                onClick={openChat}
                aria-label="Open chat"
                className={`flex min-h-[44px] items-center gap-2 rounded-xl bg-white/[0.06] px-3 text-start text-[12.5px] font-semibold text-white transition-colors hover:bg-white/10 ${focusRing}`}
              >
                <span aria-hidden="true">💬</span>
                <span>Chat</span>
              </button>
              <button
                type="button"
                onClick={() => setOpenMenu("react")}
                aria-label="Reactions"
                className={`flex min-h-[44px] items-center gap-2 rounded-xl px-3 text-start text-[12.5px] font-semibold transition-colors ${
                  myHand ? "bg-yang text-on-accent" : "bg-white/[0.06] text-white hover:bg-white/10"
                } ${focusRing}`}
              >
                <span aria-hidden="true">❤️</span>
                <span>Reactions</span>
              </button>
              <button
                type="button"
                onClick={() => { setView((v) => toggleBoardView(v)); closePopover(true); }}
                aria-pressed={view === "board"}
                className={`flex min-h-[44px] items-center gap-2 rounded-xl px-3 text-start text-[12.5px] font-semibold transition-colors ${
                  view === "board" ? "bg-yang text-on-accent" : "bg-white/[0.06] text-white hover:bg-white/10"
                } ${focusRing}`}
              >
                <span aria-hidden="true">🧑‍🏫</span>
                <span>Whiteboard</span>
              </button>
            </div>
            <div className="grid grid-cols-1 gap-1.5 min-[360px]:grid-cols-2">
              <button
                type="button"
                onClick={() => { toggleHand(); closePopover(true); }}
                aria-pressed={myHand}
                className={`flex min-h-[44px] items-center gap-2 rounded-xl px-3 text-start text-[12.5px] font-semibold transition-colors ${
                  myHand ? "bg-yang text-on-accent" : "bg-white/[0.06] text-white hover:bg-white/10"
                } ${focusRing}`}
              >
                <span aria-hidden="true">✋</span>
                <span>{myHand ? "Lower hand" : "Raise hand"}</span>
              </button>
              <button
                type="button"
                disabled={!canShare}
                title={canShare ? undefined : "Your browser can’t share a screen — the whiteboard works here"}
                onClick={() => { closePopover(true); void toggleShare(); }}
                aria-pressed={sharing}
                className={`flex min-h-[44px] items-center gap-2 rounded-xl px-3 text-start text-[12.5px] font-semibold transition-colors disabled:opacity-40 ${
                  sharing ? "bg-yang text-on-accent" : "bg-white/[0.06] text-white hover:bg-white/10"
                } ${focusRing}`}
              >
                <span aria-hidden="true">🖥️</span>
                <span>{sharing ? "Stop sharing" : canShare ? "Share screen" : "Share (n/a)"}</span>
              </button>
              <button
                type="button"
                onClick={() => {
                  const ends = timerEnds ? null : Date.now() + 5 * 60 * 1000;
                  setTimerEnds(ends);
                  void signal({ v: 2, t: "timer", ends });
                  closePopover(true);
                }}
                aria-pressed={!!timerEnds}
                title="A five-minute countdown everybody sees — for an exercise, or a break"
                className={`flex min-h-[44px] items-center gap-2 rounded-xl px-3 text-start text-[12.5px] font-semibold transition-colors ${
                  timerEnds ? "bg-yang text-on-accent" : "bg-white/[0.06] text-white hover:bg-white/10"
                } ${focusRing}`}
              >
                <span aria-hidden="true">⏱️</span>
                <span>{timerEnds ? "Stop timer" : "5 min timer"}</span>
              </button>
              <button
                type="button"
                onClick={() => { setFocus((f) => !f); closePopover(true); }}
                aria-pressed={focus}
                title="F"
                className={`flex min-h-[44px] items-center gap-2 rounded-xl px-3 text-start text-[12.5px] font-semibold transition-colors ${
                  focus ? "bg-yang text-on-accent" : "bg-white/[0.06] text-white hover:bg-white/10"
                } ${focusRing}`}
              >
                <span aria-hidden="true">🔲</span>
                <span>{focus ? "Exit full screen" : "Full screen"}</span>
              </button>
              {pipOk && (
                <button
                  type="button"
                  onClick={() => { closePopover(true); void popOut(); }}
                  className={`flex min-h-[44px] items-center gap-2 rounded-xl bg-white/[0.06] px-3 text-start text-[12.5px] font-semibold text-white hover:bg-white/10 ${focusRing}`}
                >
                  <span aria-hidden="true">🪟</span>
                  <span>Pop out</span>
                </button>
              )}
              {room.managed && typeof navigator !== "undefined" && !!navigator.clipboard && (
                <button
                  type="button"
                  onClick={() => {
                    navigator.clipboard.writeText(window.location.href.split("#")[0])
                      .then(() => say("Link copied. Only people on the guest list can open it."))
                      .catch(() => say("Couldn’t copy — the address bar has the link."));
                    closePopover(true);
                  }}
                  className={`flex min-h-[44px] items-center gap-2 rounded-xl bg-white/[0.06] px-3 text-start text-[12.5px] font-semibold text-white hover:bg-white/10 ${focusRing}`}
                >
                  <span aria-hidden="true">🔗</span>
                  <span>Copy link</span>
                </button>
              )}
            </div>

            <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-white/10 pt-3">
              <span className="text-[12px] font-semibold text-ink-2">🗣️ Speaking pace & transcript</span>
              <WpmSpeedPill
                wpm={transcript.wpm}
                avgWpm={transcript.avgWpm}
                mean={myWpmStat?.mean}
                std={myWpmStat?.std}
                samples={myWpmStat?.n}
                status={transcript.asrStatus}
                error={transcript.asrError}
                speakers={pillSpeakers}
                open={paceOpen}
                onClick={() => { setPaceOpen((v) => !v); closePopover(true); }}
              />
            </div>

            <div className="mt-3 border-t border-white/10 pt-3">
              <p className="mb-2 text-[12px] font-semibold text-ink-2">📶 Call quality</p>
              <CallModeChoice value={mode} onChange={applyMode} compact suggested={suggested} />
            </div>
          </div>
        )}
      </div>
    </section>
  );
}

/** Two link reports say the same thing when nothing a member could act on has changed. */
function same(a: LinkReport | undefined, b: LinkReport): boolean {
  return !!a && a.sending === b.sending && a.videoOn === b.videoOn && a.reason === b.reason
    && Math.round(a.rttMs / 20) === Math.round(b.rttMs / 20)
    && Math.round(a.lossPct) === Math.round(b.lossPct)
    && Math.round(a.kbps / 50) === Math.round(b.kbps / 50);
}

/** Audio ^ caret menu: microphone picker, speaker picker (where supported), and noise filter. */
function AudioMenu({ local, list, micChoice, sinkId, edgeMode, edgeFallback, onMic, onOut, onEdgeMode }: {
  local: MediaStream | null;
  list: { cams: MediaDeviceInfo[]; mics: MediaDeviceInfo[]; outs: MediaDeviceInfo[] } | null;
  micChoice: string;
  sinkId: string;
  edgeMode: EdgeAudioMode;
  edgeFallback: string | null;
  onMic: (id: string) => void;
  onOut: (id: string) => void;
  onEdgeMode: (m: EdgeAudioMode) => void;
}) {
  const micTrack = local?.getAudioTracks()[0];
  const liveMic = physicalMicId(micTrack, getEdgeHandle);
  const curMic = list
    ? selectedMicValue({
        liveId: liveMic,
        chosenId: micChoice,
        prefId: devicePrefs().mic || "",
        mics: list.mics,
      })
    : "";
  const canSink = typeof HTMLMediaElement !== "undefined" && "setSinkId" in HTMLMediaElement.prototype;
  const sel = "mt-1 min-h-[44px] w-full rounded-xl border border-white/15 bg-[#0d0d0f] px-2.5 text-[13px] text-white focus:border-focus focus:outline-none sm:h-10 sm:min-h-0";
  const nameFor = (d: MediaDeviceInfo, i: number, what: string) => d.label || `${what} ${i + 1}`;
  const micInList = !!list && curMic !== "" && list.mics.some((d) => d.deviceId === curMic);

  return (
    <div className="flex flex-col gap-3" data-ay-skip="1">
      {!list ? (
        <p className="text-[12px] text-ink-3">Looking for your audio devices…</p>
      ) : (
        <>
          {list.mics.length > 0 && (
            <label className="block text-[12px] font-medium text-ink-2">
              🎤 Microphone
              <select className={sel} value={micInList ? curMic : ""} onChange={(e) => onMic(e.target.value)}>
                {!micInList && <option value="">Default</option>}
                {list.mics.map((d, i) => <option key={d.deviceId || i} value={d.deviceId}>{nameFor(d, i, "Microphone")}</option>)}
              </select>
            </label>
          )}
          {canSink && list.outs.length > 0 && (
            <label className="block text-[12px] font-medium text-ink-2">
              🔊 Speaker
              <select className={sel} value={sinkId} onChange={(e) => onOut(e.target.value)}>
                <option value="">Default</option>
                {list.outs.filter((d) => d.deviceId !== "default").map((d, i) => <option key={d.deviceId || i} value={d.deviceId}>{nameFor(d, i, "Speaker")}</option>)}
              </select>
            </label>
          )}
          {list.mics.length === 0 && (!canSink || list.outs.length === 0) && (
            <p className="text-[12px] text-ink-3">No audio devices to choose between.</p>
          )}
        </>
      )}

      <div className="border-t border-white/10 pt-2.5" role="group" aria-label="Voice noise filter">
        <div className="flex items-center justify-between gap-2">
          <span className="text-[12px] font-semibold text-ink-2">Noise filter</span>
          {edgeFallback && (
            <span className="text-[11px] text-yang" role="status">Native fallback active</span>
          )}
        </div>
        <div className="mt-2 grid grid-cols-3 gap-1.5">
          {NOISE_FILTER_OPTIONS.map((opt) => {
            const active = isNoiseFilterActive(edgeMode, opt.value);
            return (
              <button
                key={opt.value}
                type="button"
                aria-pressed={active}
                onClick={() => onEdgeMode(opt.value)}
                className={`min-h-[44px] rounded-xl text-[12px] font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus sm:h-9 sm:min-h-0 ${
                  active ? "bg-yang text-on-accent" : "border border-white/15 bg-white/[0.04] text-white hover:bg-white/10"
                }`}
              >
                {opt.label}
              </button>
            );
          })}
        </div>
      </div>
    </div>
  );
}

/** Video ^ caret menu: camera picker, optional hardware background blur, and Appearance controls. */
function VideoMenu({ local, list, onCam, onNote }: {
  local: MediaStream | null;
  list: { cams: MediaDeviceInfo[]; mics: MediaDeviceInfo[]; outs: MediaDeviceInfo[] } | null;
  onCam: (id: string) => void;
  onNote: (s: string) => void;
}) {
  const [blur, setBlur] = useState<boolean | null>(null);
  const camTrack = local?.getVideoTracks()[0];
  const curCam = camTrack?.getSettings?.().deviceId || "";

  useEffect(() => {
    if (!camTrack) { setBlur(null); return; }
    try {
      const caps = (camTrack.getCapabilities?.() || {}) as { backgroundBlur?: boolean[] };
      if (Array.isArray(caps.backgroundBlur) && caps.backgroundBlur.includes(true)) {
        const s = camTrack.getSettings() as { backgroundBlur?: boolean };
        setBlur(!!s.backgroundBlur);
      } else setBlur(null);
    } catch { setBlur(null); }
  }, [camTrack]);

  const sel = "mt-1 min-h-[44px] w-full rounded-xl border border-white/15 bg-[#0d0d0f] px-2.5 text-[13px] text-white focus:border-focus focus:outline-none sm:h-10 sm:min-h-0";
  const nameFor = (d: MediaDeviceInfo, i: number, what: string) => d.label || `${what} ${i + 1}`;

  return (
    <div className="flex flex-col gap-3" data-ay-skip="1">
      {!list ? (
        <p className="text-[12px] text-ink-3">Looking for your cameras…</p>
      ) : list.cams.length > 0 ? (
        <label className="block text-[12px] font-medium text-ink-2">
          📹 Camera
          <select className={sel} value={curCam} onChange={(e) => onCam(e.target.value)}>
            {!curCam && <option value="">Default</option>}
            {list.cams.map((d, i) => <option key={d.deviceId || i} value={d.deviceId}>{nameFor(d, i, "Camera")}</option>)}
          </select>
        </label>
      ) : (
        <p className="text-[12px] text-ink-3">No cameras to choose between.</p>
      )}

      {blur !== null && camTrack && (
        <label className="flex min-h-[44px] cursor-pointer items-center gap-2 text-[12.5px] text-white sm:min-h-[36px]">
          <input
            type="checkbox"
            checked={blur}
            className="h-4 w-4 accent-yang"
            onChange={(e) => {
              const on = e.target.checked;
              camTrack.applyConstraints({ backgroundBlur: on } as MediaTrackConstraints)
                .then(() => setBlur(on))
                .catch(() => onNote("This camera wouldn’t blur the background."));
            }}
          />
          Blur my background
        </label>
      )}

      <div className="border-t border-white/10 pt-2.5">
        <h3 className="mb-1 text-[12px] font-semibold text-ink-2">Appearance</h3>
        <Appearance track={camTrack} />
      </div>
    </div>
  );
}

/** One face tile on the stage, with bottom-left participant name tag.
 *  Memoized with uid-keyed stable callbacks and guarded srcObject assignment to avoid
 *  needless React re-renders and video element churn across multi-participant calls. */
const Tile = memo(function Tile({ uid, stream, label, muted, mirror, name, avatar, state, hand, micOff, video, note, pinned, speaking, big, cheer, cheerAt, grade, sinkId, sharing, menuOpen, onMenuToggle, onMenuClose, onToggle, onPin, onHush, onVideo }: {
  uid: number;
  stream: MediaStream | null; label: string; muted?: boolean; mirror?: boolean;
  name?: string; avatar?: string; state?: string; hand?: boolean; micOff?: boolean;
  video?: boolean; note?: string; pinned?: boolean; speaking?: boolean; big?: boolean;
  cheer?: string; cheerAt?: number; grade?: 0 | 1 | 2 | 3; sinkId?: string; sharing?: boolean;
  menuOpen?: boolean;
  onMenuToggle?: (uid: number, trigger: HTMLButtonElement | null) => void;
  onMenuClose?: (uid: number) => void;
  onToggle?: (uid: number) => void; onPin?: (uid: number) => void; onHush?: (uid: number) => void;
  onVideo?: (uid: number, el: HTMLVideoElement | null) => void;
}) {
  const vid = useRef<HTMLVideoElement | null>(null);
  const aud = useRef<HTMLAudioElement | null>(null);
  const menuWrapRef = useRef<HTMLDivElement | null>(null);
  const live = useVideoLive(video ? stream : null);
  useEffect(() => {
    const el: HTMLMediaElement | null = video ? vid.current : aud.current;
    if (!el) return;
    if (el.srcObject !== stream) el.srcObject = stream;
    const play = () => {
      if (el.srcObject) el.play().catch(() => undefined);
    };
    if (stream) play();
    const onVis = () => {
      if (document.visibilityState === "visible") play();
    };
    document.addEventListener("visibilitychange", onVis);
    window.addEventListener("pageshow", play);
    window.addEventListener("orientationchange", play);
    return () => {
      document.removeEventListener("visibilitychange", onVis);
      window.removeEventListener("pageshow", play);
      window.removeEventListener("orientationchange", play);
    };
  }, [stream, video]);
  useEffect(() => { onVideo?.(uid, video ? vid.current : null); return () => onVideo?.(uid, null); }, [uid, video, onVideo]);
  useEffect(() => {
    const el = (video ? vid.current : aud.current) as (HTMLMediaElement & { setSinkId?: (id: string) => Promise<void> }) | null;
    if (!el || muted || typeof el.setSinkId !== "function") return;
    el.setSinkId(sinkId || "").catch(() => undefined);
  }, [sinkId, video, muted]);
  useEffect(() => {
    if (!menuOpen) return;
    const onOutside = (e: PointerEvent) => {
      if (menuWrapRef.current && !menuWrapRef.current.contains(e.target as Node)) {
        onMenuClose?.(uid);
      }
    };
    document.addEventListener("pointerdown", onOutside);
    return () => {
      document.removeEventListener("pointerdown", onOutside);
    };
  }, [uid, menuOpen, onMenuClose]);
  const reconnecting = state === "reconnecting" || state === "failed";
  const gradeLabel = grade ? linkGradeLabel(grade) : "";
  const bars = grade ? (
    <span className="absolute top-2 start-2 flex items-end gap-px rounded bg-black/60 px-1.5 py-1" aria-label={gradeLabel} title={gradeLabel}>
      {[1, 2, 3].map((i) => <span key={i} className={`w-1 rounded-sm ${i <= grade ? (grade === 1 ? "bg-yang" : "bg-white") : "bg-white/30"}`} style={{ height: 3 + i * 3 }} />)}
    </span>
  ) : null;
  return (
    <div className={`group relative aspect-video w-full overflow-hidden rounded-xl bg-[#161619] ${
      big ? "col-span-2 sm:col-span-1" : ""} ${speaking && !micOff ? "ring-2 ring-yang" : ""}`}>
      {video ? (
        <video ref={vid} autoPlay playsInline muted={muted} aria-label={label}
          className={`h-full w-full ${sharing ? "object-contain" : "object-cover"} ${mirror ? "-scale-x-100" : ""}`} />
      ) : (
        <audio ref={aud} autoPlay muted={muted} aria-label={label} />
      )}
      {(!stream || !video || !live) && (
        <div className="absolute inset-0 grid place-items-center px-2" data-ay-skip="1">
          <div className="text-center">
            <Avatar src={avatar} name={name} className="mx-auto h-12 w-12" />
            <p className="mt-1.5 text-[11.5px] leading-tight text-white/85">
              {!stream ? (state === "failed" ? "Reconnecting…" : "Connecting…") : reconnecting ? "Reconnecting…" : !video ? note : "Camera off"}
            </p>
          </div>
        </div>
      )}
      {stream && reconnecting && live && (
        <div className="absolute inset-x-0 top-0 bg-black/65 px-2 py-1 text-center text-[11px] text-white/90" data-ay-skip="1">Reconnecting…</div>
      )}
      {cheer && (
        <span key={cheerAt || 0} className="pointer-events-none absolute inset-0 grid place-items-center text-[48px] drop-shadow-lg" aria-hidden="true"
          style={{ animation: "aq-cheer 3.4s ease-out forwards" }}>{cheer}</span>
      )}
      {/* Zoom-style bottom-left participant name tag */}
      <span className="absolute bottom-2 start-2 flex max-w-[82%] items-center gap-1.5 rounded-md bg-black/70 px-2.5 py-1 text-[12px] font-medium text-white shadow-sm backdrop-blur-sm" data-ay-skip="1">
        {micOff && <span aria-label="Muted" title="Muted" className="text-red-400">🔇</span>}
        <span className="truncate">{name || label}</span>
        {pinned && <span aria-label="Pinned" title="Pinned">📌</span>}
      </span>
      {bars}
      {onToggle && stream && (
        <button type="button" onClick={() => onToggle(uid)}
          className="absolute bottom-1 end-1 inline-flex min-h-[44px] items-center rounded-lg bg-black/60 px-2.5 text-[11px] font-semibold text-white/90 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus sm:h-10 sm:min-h-0">
          {video ? (pinned ? "Close" : "Keep open") : "Show"}
        </button>
      )}
      {(onPin || onHush) && stream && !onToggle && (
        <div ref={menuWrapRef} className="absolute end-2 top-2 flex items-center gap-1">
          {menuOpen && (
            <span className="flex items-center gap-1 rounded-pill bg-black/75 p-0.5 backdrop-blur-sm">
              {onPin && <button type="button" onClick={() => { onPin(uid); onMenuClose?.(uid); }} className="inline-flex min-h-[44px] items-center rounded-pill px-3 py-1 text-[11px] font-semibold text-white hover:bg-white/15 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus sm:min-h-0 sm:px-2.5">{pinned ? "Unpin" : "Pin"}</button>}
              {onHush && <button type="button" onClick={() => { onHush(uid); onMenuClose?.(uid); }} className="inline-flex min-h-[44px] items-center rounded-pill px-3 py-1 text-[11px] font-semibold text-white hover:bg-white/15 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus sm:min-h-0 sm:px-2.5">Mute</button>}
            </span>
          )}
          <button type="button" onClick={(e) => onMenuToggle?.(uid, e.currentTarget)} aria-expanded={!!menuOpen} aria-label={`Options for ${name || label}`}
            className={`grid h-11 w-11 place-items-center rounded-full bg-black/60 text-[14px] text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus sm:h-8 sm:w-8 ${menuOpen ? "" : "opacity-0 group-hover:opacity-100 focus:opacity-100 [@media(pointer:coarse)]:opacity-100"}`}>⋯</button>
        </div>
      )}
      {hand && <span className="absolute bottom-2 end-2 rounded-full bg-yang px-2 py-0.5 text-[11px] font-semibold text-on-accent" title="Hand raised">✋</span>}
    </div>
  );
});
