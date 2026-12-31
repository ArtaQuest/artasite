/**
 * ArtaCall — 1:1 video calling with no server in the middle.
 *
 * WHY THIS AND NOT JITSI. Calls used to be an embedded meet.jit.si room, which meant the one part
 * of ArtaChat that went through a third party was the part where you can see someone's face: the
 * media went to that party's bridge, and the panel had to say so. Self-hosting Jitsi instead
 * would only move that bridge to a server the Foundation pays for and patches — the media still
 * leaves the two people having the call.
 *
 * So there is no bridge. Two browsers connect DIRECTLY (WebRTC), media is encrypted by DTLS-SRTP
 * between them, and the keys are negotiated inside an SDP that travels as an ORDINARY CHAT MESSAGE.
 * ArtaChat is not encrypted (since 2026-12-14; ArtaQuest is radically transparent), so the server
 * stores that handshake — DTLS fingerprints and ICE candidates (IP addresses) included — as plain
 * text. The media itself still goes directly between the browsers and no server carries it, but
 * the claim is "peer-to-peer", not "nobody could ever interpose".
 *
 * THE TWO HONEST COSTS, both surfaced in the UI rather than buried here:
 *
 *  1. PEER-TO-PEER MEANS THE OTHER PERSON LEARNS YOUR IP ADDRESS. That is not a leak in the
 *     implementation, it is what "direct connection" means — packets need somewhere to go. A relay
 *     would hide it, and a relay is exactly the thing we removed. The call UI says so before the
 *     first call, because someone deciding whether to answer a stranger deserves to know.
 *  2. STUN. A browser cannot discover its own public address+port without asking something outside
 *     the network, so ICE needs a STUN server. It is a single stateless UDP round trip that reveals
 *     an IP — the same IP every website already sees — and carries no media, no identity and no
 *     conversation. Public STUN is used rather than a self-hosted one because self-hosting it means
 *     the server we just got rid of; several are listed so one being down is not a failed call.
 *
 * NON-TRICKLE ICE, deliberately. The signalling channel is a polled message thread, so every
 * signalling message costs a poll interval. Trickling candidates one at a time would be N round
 * trips at seconds each; waiting for gathering to finish bundles them all into the SDP, so a call
 * is exactly TWO messages — an offer and an answer — whatever the network looks like.
 *
 * THE THIRD COST, and the one this file spends most of its length on: WITHOUT A BRIDGE, EVERY
 * PARTICIPANT IS THEIR OWN UPLOAD SERVER. Five people in a mesh is four separate copies of your
 * camera leaving your phone, and a phone's uplink on a train is not four copies of anything. The
 * whole quality apparatus below — modes, encoder ceilings, Opus settings, the getStats ladder —
 * exists to keep ONE promise: the voice gets there. Everything else is negotiable and gets
 * negotiated away, early, in that order, and the member is told why in words.
 */

/**
 * ICE servers. STUN by default, so two devices find each other's public address; a TURN RELAY,
 * when the server hands one out (`rooms/ice`, from the Vault), for the pairs that STUN cannot
 * join — symmetric NAT, a carrier's CGNAT, a corporate firewall that allows nothing but 443. A
 * relay carries only the encrypted media packets and can read none of them, so it costs nothing
 * that matters here. `setIceServers` is called by the call surface before its first offer; until
 * then, and whenever the fetch fails, the STUN list below is what a connection is built with.
 */
import { dress } from "./look";
import {
  AUDIO_BPS,
  STUDIO_AUDIO_BPS,
  computeAudioLatencyMs,
  micConstraints,
  opusParams as buildOpusParams,
  readAudioJitterCounters,
  type AudioJitterCounters,
  type AudioLatencyBreakdown,
} from "./webrtc-audio";
import {
  createEdgeAudioPipeline,
  EDGE_WASM_SHA256,
  getEdgeAudioMode,
  registerEdgeHandle,
  type TrackControlLike,
} from "./edge-audio";
import {
  inferCameraFacing,
  nextCameraFacing,
  pickCameraForFacing,
} from "./device-select";
import {
  MAX_CONSECUTIVE_RESTARTS,
  canTriggerRestart,
  createRestartGate,
  detectIcePathType,
  normalizeIceServers,
  recordRestart,
  resetRestartGate,
  shouldResetStatsAfterSleep,
  type IcePathType,
  type RestartGate,
} from "./webrtc-quality";
import {
  ABR_AUDIO_RESERVE_ORDINARY_KBPS,
  ABR_AUDIO_RESERVE_STUDIO_KBPS,
  computeHarmonicAbr,
  createAbrState,
  decodeBwPacket,
  decodeTileRolePacket,
  decodeVideoPausePacket,
  effectiveVideoBudgetKbps,
  encodeBwPacket,
  encodeTileRolePacket,
  encodeVideoPausePacket,
  initialAbrVideoKbps,
  isMobileOrCellular,
  isPeerBwFresh,
  measureDownKbps,
  mobileCaptureConstraints,
  perPeerMaxVideoKbps,
  stepAbrState,
  tileVideoCap,
  type AbrState,
  type BwPacket,
  type FacingMode,
  type MobileHintInput,
  type TileRole,
  type TileVideoPlan,
} from "./webrtc-abr";

export {
  AUDIO_CAPTURE_FIXED_MS,
  AUDIO_JITTER_BUDGET_MS,
  AUDIO_LATENCY_TARGET_MS,
  AUDIO_NETWORK_BUDGET_MS,
  AUDIO_PACKETIZE_FIXED_MS,
  AUDIO_PLAYOUT_FIXED_MS,
  computeAudioLatencyMs,
  readAudioJitterCounters,
  setStudioAudio,
  type AudioJitterCounters,
  type AudioLatencyBreakdown,
  type AudioLatencyOptions,
  type AudioTrackLike,
  type StatsReportLike,
} from "./webrtc-audio";
export {
  ABR_AUDIO_RESERVE_ORDINARY_KBPS,
  ABR_AUDIO_RESERVE_STUDIO_KBPS,
  ABR_CAP_FACTOR,
  ABR_DOWN_SAMPLES,
  ABR_DOWNLINK_HEADROOM,
  ABR_H_FACTOR,
  ABR_HEADROOM_MAX_LOSS_PCT,
  ABR_HYSTERESIS_RATIO,
  ABR_PEER_STALE_MS,
  ABR_RTT_STABLE_DELTA_MS,
  ABR_UP_SAMPLES,
  ABR_VIDEO_FLOOR_KBPS,
  BACKGROUND_TILE_CAP_KBPS,
  BACKGROUND_TILE_FPS,
  CELLULAR_START_VIDEO_KBPS,
  CELLULAR_UPLINK_CAP_KBPS,
  MOBILE_START_VIDEO_KBPS,
  MOBILE_UPLINK_CAP_KBPS,
  computeHarmonicAbr,
  createAbrState,
  decodeBwPacket,
  decodeTileRolePacket,
  decodeVideoPausePacket,
  effectiveVideoBudgetKbps,
  encodeBwPacket,
  encodeTileRolePacket,
  encodeVideoPausePacket,
  initialAbrVideoKbps,
  isCellularConnection,
  isMobileOrCellular,
  isRttStable,
  measureDownKbps,
  mobileCaptureConstraints,
  perPeerMaxVideoKbps,
  stepAbrState,
  tileVideoCap,
  type AbrGovernor,
  type AbrInput,
  type AbrResult,
  type AbrState,
  type AbrStepOutput,
  type BwPacket,
  type DownlinkSampleInput,
  type FacingMode,
  type MobileHintInput,
  type TileRole,
  type TileRolePacket,
  type TileVideoPlan,
  type VideoPausePacket,
} from "./webrtc-abr";
export {
  inferCameraFacing,
  nextCameraFacing,
  pickCameraForFacing,
  type CameraFacing,
} from "./device-select";
export {
  MAX_CONSECUTIVE_RESTARTS,
  STATS_SLEEP_GAP_MS,
  canTriggerRestart,
  createRestartGate,
  detectIcePathType,
  normalizeIceServers,
  rankIceUrl,
  recordRestart,
  resetRestartGate,
  shouldResetStatsAfterSleep,
  type IcePathType,
  type RestartGate,
} from "./webrtc-quality";

const STUN_SERVERS: RTCIceServer[] = [
  { urls: ["stun:stun.l.google.com:19302", "stun:stun1.l.google.com:19302"] },
  { urls: ["stun:stun.cloudflare.com:3478"] },
];
let ICE_SERVERS: RTCIceServer[] = STUN_SERVERS;
/** Install the servers the backend handed out. An empty or malformed list leaves STUN in place. */
export function setIceServers(list: unknown): void {
  // P2P (host / server-reflexive) always outranks a relay in ICE's own priorities; among relay
  // transports UDP is listed first so it is tried first — TURN over TCP/TLS (443) is the last
  // resort for a network that allows nothing else. Preserves STUN fallback if server omits it.
  const normalized = normalizeIceServers(list, STUN_SERVERS);
  if (normalized) ICE_SERVERS = normalized;
}
/** True when a relay is among the servers — the UI words a failure differently with one. */
export function hasRelay(): boolean {
  return ICE_SERVERS.some((s) => ([] as string[]).concat(s.urls as string | string[]).some((u) => /^turns?:/i.test(u)));
}

/** How long to wait for ICE gathering before sending anyway. Gathering "completes" only after every
 *  server has answered or timed out, and one unreachable STUN server should not hold a call. Once a
 *  usable reflexive/relay candidate lands we wait only a short quiet window for stragglers, bounded
 *  by GATHER_MS overall. */
const GATHER_MS = 1200;
const GATHER_QUIET_MS = 220;
const GATHER_RELAY_GRACE_MS = 550;

/** Debounce & cooldown for Wi-Fi <-> cellular / online ICE restarts so rapid flaps never spam signalling. */
const NET_RESTART_DEBOUNCE_MS = 800;
const NET_RESTART_COOLDOWN_MS = 4000;

/**
 * ── WHAT THE CALL IS ALLOWED TO SEND ────────────────────────────────────────────────────────────
 *
 * A mesh call has no server in the middle, so every participant uploads their own camera to every
 * other participant separately: five people is four uplinks each. On a phone on a bad connection
 * that is the whole problem, and it has exactly one honest answer — SOUND IS THE CALL. A meeting
 * where the picture freezes is a meeting; a meeting where the audio breaks up is nothing at all.
 * So video is what gets sacrificed, always, and it is sacrificed early rather than after the link
 * has already started dropping the words.
 */
export type CallMode =
  | "auto"    // decide from the device and link, then keep deciding as it changes
  | "audio"   // voice only — no camera opened, nothing to upload but speech
  | "low"     // a small, slow picture that leaves room for the voice
  | "full";   // as good as the link will carry

/** A resolved mode: what is actually going out, once "auto" has made up its mind. */
type SendMode = Exclude<CallMode, "auto">;

/** What the link is actually doing, sampled from getStats — the basis for every automatic choice. */
export type LinkReport = {
  /** Round trip in milliseconds, 0 when not yet known. */
  rttMs: number;
  /** Outbound packet loss, percent. This is the number that decides whether video stays. */
  lossPct: number;
  /** The bandwidth estimate the browser will admit to, in kbit/s. 0 when unavailable. */
  kbps: number;
  /** What is being sent RIGHT NOW. Never "auto" — this is the resolved answer, not the preference. */
  sending: Exclude<CallMode, "auto">;
  /** False once video has been shed, whatever the member asked for. */
  videoOn: boolean;
  /** Why, in words a member can read. Empty when nothing needs saying. */
  reason: string;
  /** Estimated mouth-to-ear audio latency in ms, sampled every 2 s. Omitted when unavailable. */
  audioLatencyMs?: number;
  /** Breakdown of mouth-to-ear audio latency (ms). */
  audioLatency?: { networkMs: number; jitterMs: number; fixedMs: number; degraded: boolean };
  /** Active ICE transport path type (non-PII: never includes IPs or ports). */
  iceType?: IcePathType;
  /** Total ICE restarts requested on this connection. */
  restarts?: number;
  /** Initial connection setup latency (ms from offer/answer start to first connected state). */
  setupMs?: number;
};

export type CallState =
  | "idle"          // nothing happening
  | "calling"       // we made an offer, waiting for them
  | "ringing"       // an offer arrived, waiting for us
  | "connecting"    // both sides have exchanged SDP; ICE is doing its work
  | "live"          // media flowing
  | "reconnecting"  // the path dropped; ICE is looking for another, and a restart is on its way
  | "ended"
  | "failed";       // ICE gave up — almost always symmetric NAT with no relay to fall back to

export type CallHandlers = {
  onState: (s: CallState) => void;
  /** The connection has been lost for long enough that only a fresh ICE exchange can bring it
   *  back. Whoever owns the signalling decides which side sends the restart offer (`restart()`)
   *  and how often to try; the engine only says that it is time. */
  onRestart?: () => void;
  /** The link, about every two seconds. What the UI tells the member with it is its business. */
  onLink?: (r: LinkReport) => void;
  /** Direct peer-to-peer RTCDataChannel message (~15ms latency, zero server round-trips). */
  onData?: (msg: string) => void;
  onRemote: (stream: MediaStream | null) => void;
  onLocal: (stream: MediaStream | null) => void;
};

/* ── THE NUMBERS ───────────────────────────────────────────────────────────────────────────────
 *
 * All of the quality policy is here, in one block, so it can be argued with as a set rather than
 * hunted for as constants sprinkled through the class.
 */

/**
 * WHAT WE ASK THE CAMERA FOR. Not 720p — a 720p request in a five-way mesh asks a phone to encode
 * four copies of a picture no tile on anybody's screen is large enough to show, and to upload them
 * over a link that has one. 360p is the honest top end for a mesh; 180p is what survives a train.
 *
 * The frame rate is capped at capture rather than only at the encoder because an uncapped camera
 * hands the encoder 30fps of work whatever it does with them afterwards, and on a modest phone that
 * heat and battery is paid before a single packet leaves.
 *
 * `facingMode: { ideal: "user" }` and never `exact`: a call wants the front camera, but a laptop
 * with one camera that reports no facing mode must not have getUserMedia throw OverconstrainedError
 * at it. Ideal degrades quietly, which is the rule for every capability in this file.
 */
const CAPTURE: Record<"low" | "full", MediaTrackConstraints> = {
  low: {
    width: { ideal: 320 }, height: { ideal: 180 },
    frameRate: { ideal: 12, max: 15 },
    facingMode: { ideal: "user" },
  },
  full: {
    width: { ideal: 640 }, height: { ideal: 360 },
    frameRate: { ideal: 24, max: 30 },
    facingMode: { ideal: "user" },
  },
};

/** TOTAL video uplink this device will spend, kbit/s, SHARED across every peer it is talking to.
 *  A mesh means the budget is per device, not per connection — four peers get a quarter each. */
const VIDEO_BUDGET: Record<"low" | "full", number> = { low: 240, full: 900 };

/**
 * THE STUDIO PROFILE — an ArtaCast recording, and nothing else.
 *
 * A call is voice-first and 360p is right for it. A recording that will be cut into a 1920×1080
 * episode is a different bargain: the couple's windows are 912px wide, and a 640×360 feed scaled
 * up 2.5× is not a picture anyone would publish. A cast call has at most three people, so each
 * device encodes for two peers, and a laptop can carry 720p at that. `setStudio(true)` swaps the
 * "full" capture to 1280×720@30 and lifts the full-mode video budget and SDP rails to match;
 * `setStudio(false)` puts everything back. Called by the call surface BEFORE it opens media (the
 * capture profile is read when the camera opens, the rails when the SDP is written), and undone
 * when that surface unmounts. The adaptive ladder is untouched: a bad link still sheds video, and
 * the local capture — which is what the recorder draws from — stays sharp regardless of the wire.
 */
const STUDIO = {
  // 1080p30 where the camera has it (ideal, so a 720p webcam still opens). The guest's window in
  // the episode/live frame is drawn from the RECEIVED copy of their camera, so what crosses the
  // wire is what the audience sees: 1:1, one peer, so the whole budget goes to that one copy.
  capture: { width: { ideal: 1920 }, height: { ideal: 1080 }, frameRate: { ideal: 30, max: 30 }, facingMode: { ideal: "user" } } as MediaTrackConstraints,
  budget: 6000, rail: 6000,
  /** Opus for the interview: 128 kbit/s full-band, no DTX (silence suppression is audible as
   *  pumping in a recording), FEC on, 10 ms frames allowed. */
  audioBps: STUDIO_AUDIO_BPS,
};
const PLAIN = { capture: null as MediaTrackConstraints | null, budget: 900, rail: 800 };
/** True while an ArtaCast episode is the call (setStudio). Read by the Opus, frame-rate and codec choices. */
let studioOn = false;
/** A camera that opened BEFORE setStudio (the episode spec can arrive after the call surface has
 *  mounted) is asked again for the current "full" capture. Bypasses the shaped-once cache. */
export async function reshapeCapture(track: MediaStreamTrack): Promise<void> {
  SHAPED.delete(track);
  await shapeCapture(track, "full");
}
export function setStudio(on: boolean): void {
  studioOn = on;
  if (!PLAIN.capture) PLAIN.capture = CAPTURE.full;
  CAPTURE.full = on ? STUDIO.capture : PLAIN.capture;
  VIDEO_BUDGET.full = on ? STUDIO.budget : PLAIN.budget;
  RAIL_UP.full = on ? STUDIO.rail : PLAIN.rail;
  RAIL_DOWN.full = on ? STUDIO.rail : PLAIN.rail;
}

/** Below this a picture is not a picture, so rather than starve four streams we shrink them. */
const VIDEO_FLOOR_KBPS = 60;

/** Harmonic-mean ABR constants (ABR_H_FACTOR, ABR_CAP_FACTOR, etc.) live in `./webrtc-abr` and are re-exported above. */

/** Video rails written into the SDP (see `tuneSdp`). These are safety ceilings fixed at negotiation
 *  time, never the working limit — the working limit is `setParameters`, which adapts every 2s. */
const RAIL_UP: Record<SendMode, number> = { audio: 64, low: 250, full: 800 };    // what we may send
const RAIL_DOWN: Record<SendMode, number> = { audio: 128, low: 300, full: 800 }; // what they may send us

/** How often the link is sampled. Two seconds is long enough for a delta to mean something and
 *  short enough that a member does not sit through six seconds of broken words. */
const STATS_MS = 2000;

/** How long a "disconnected" connection is given to heal itself before an ICE restart is asked
 *  for. Browsers report disconnected on a few seconds of missing packets and recover most of them
 *  unaided; restarting sooner throws away a path that was about to come back. */
const LOST_MS = 6000;

/** Sustained samples before a step. DOWN is fast — by the time loss is visible the words are
 *  already going. UP is slow, and gets slower each time recovery turns out to have been premature,
 *  because nothing is worse than a picture that returns for four seconds every half minute. */
const DOWN_SAMPLES = 2;      // ~4 s of genuinely bad before video goes
const STRAIN_SAMPLES = 3;    // ~6 s of strain before the picture shrinks
const RECOVER_SAMPLES = 8;   // ~16 s of good before anything comes back
const RECOVER_MAX = 60;      // ~2 min, the ceiling on that doubling

/** The ladder, as numbers, so "step down one" is arithmetic. */
const RUNG: Record<SendMode, number> = { audio: 0, low: 1, full: 2 };
const BY_RUNG: SendMode[] = ["audio", "low", "full"];

/** Packets a sample must carry before its loss rate means anything — see the DTX note below. */
const LOSS_FLOOR = 20;

/* ── THE LINK, JUDGED ─────────────────────────────────────────────────────────────────────────── */

/** 0 = fine, 1 = under strain, 2 = the voice itself is at risk.
 *
 *  WHY THESE NUMBERS. Opus in-band FEC covers roughly single-digit loss; past ~8% the redundancy is
 *  being lost too and words start disappearing, so 8% is where video stops being defensible. 400ms
 *  round trip is where people begin talking over each other and 700ms is where they give up and
 *  type instead. And a browser that will only admit to 150 kbit/s of headroom is telling us it does
 *  not have a video call in it — that is a whole estimate, not a blip, which is why the caller
 *  requires several consecutive samples before acting on any of this. */
function classify(rttMs: number, lossPct: number, kbps: number, wantKbps: number): 0 | 1 | 2 {
  // BANDWIDTH IS JUDGED AGAINST WHAT WE ARE ASKING FOR, never against a fixed number. The estimate
  // follows the ceiling we ourselves imposed, and that ceiling is the per-device video budget DIVIDED
  // BY THE NUMBER OF PEERS — so in a room of four, a perfectly healthy link reports a couple of
  // hundred kbit/s per connection and an absolute threshold reads it as starving. The ladder would
  // then shed video, lowering the ceiling again, and read that as worse still. A link is short when
  // it cannot carry what we asked of it; asking for little and getting little is not a fault.
  const short = wantKbps > 0 && kbps > 0 && kbps < wantKbps * 0.5;
  const tight = wantKbps > 0 && kbps > 0 && kbps < wantKbps * 0.8;
  // With no video on the wire there is nothing to compare against, so only an estimate too small to
  // carry SPEECH counts — and Opus at our ceiling needs about 32 kbit/s plus overhead.
  const voiceAtRisk = wantKbps === 0 && kbps > 0 && kbps < 50;
  if (lossPct >= 8 || rttMs >= 700 || short || voiceAtRisk) return 2;
  if (lossPct >= 3 || rttMs >= 400 || tight) return 1;
  return 0;
}

/** Read a getStats value that may be absent, null, or a string on some browser somewhere. */
function num(v: unknown): number {
  return typeof v === "number" && Number.isFinite(v) ? v : 0;
}

/* ── WHAT THIS DEVICE SHOULD START WITH ───────────────────────────────────────────────────────── */

type NetInfo = {
  saveData?: boolean;
  type?: string;
  effectiveType?: string;
  downlink?: number;
  addEventListener?: (t: string, fn: () => void) => void;
  removeEventListener?: (t: string, fn: () => void) => void;
};

/** The Network Information API and its friends are not in every browser (Safari has none of them),
 *  so every read is optional and absence means "no opinion", never "bad". */
function netInfo(): NetInfo | undefined {
  if (typeof navigator === "undefined") return undefined;
  return (navigator as unknown as { connection?: NetInfo }).connection;
}

/** Snapshot of browser network and device hints for mobile/cellular ABR and capture policy. */
function mobileHint(): MobileHintInput {
  const conn = netInfo();
  const coarsePointer = typeof matchMedia === "function" && matchMedia("(pointer: coarse)").matches;
  const userAgent = typeof navigator !== "undefined" ? (navigator.userAgent || "") : "";
  return {
    saveData: conn?.saveData,
    connectionType: conn?.type,
    effectiveType: conn?.effectiveType,
    downlinkMbps: conn?.downlink,
    coarsePointer,
    userAgent,
  };
}

/** Compact signature of the current network interface so Wi-Fi <-> cellular switches are detected. */
function netSignature(): string {
  const conn = netInfo();
  return `${conn?.type ?? ""}|${conn?.effectiveType ?? ""}`;
}

/** Build capture constraints for `low` or `full` mode, applying mobile ideal-only 640×360@24 while
 *  preserving studio 1080p30 and desktop defaults. */
function captureConstraintsFor(
  mode: "low" | "full",
  opts: { facingMode?: FacingMode; deviceId?: string } = {},
): MediaTrackConstraints {
  if (studioOn && mode === "full") {
    return opts.deviceId ? { ...STUDIO.capture, deviceId: { ideal: opts.deviceId } } : STUDIO.capture;
  }
  return mobileCaptureConstraints(mode, {
    mobile: isMobileOrCellular(mobileHint()),
    facingMode: opts.facingMode,
    deviceId: opts.deviceId,
  });
}

/** A phone, as far as anything can tell. Coarse pointer + a short side is the honest test — user
 *  agent sniffing gets iPadOS wrong (it claims to be a Mac), so touch points settle that one. */
function isHandheld(): boolean {
  if (typeof navigator === "undefined") return false;
  const touch = (navigator.maxTouchPoints ?? 0) > 1;
  const coarse = typeof matchMedia === "function" && matchMedia("(pointer: coarse)").matches;
  const shortSide = typeof screen !== "undefined" ? Math.min(screen.width || 0, screen.height || 0) : 0;
  if (coarse && shortSide > 0 && shortSide <= 500) return true;   // phone-sized, finger-driven
  return touch && /iPhone|iPad|iPod|Android/i.test(navigator.userAgent || "");
}

/** The highest mode this DEVICE should ever reach, however good the link turns out to be. A link
 *  can improve; two CPU cores cannot, and neither can a member who has asked for data saver. */
function deviceCeiling(): SendMode {
  const conn = netInfo();
  if (conn?.saveData === true) return "audio";   // the browser is telling us not to. Believe it
  const mem = (navigator as unknown as { deviceMemory?: number }).deviceMemory ?? 0;
  const cores = navigator?.hardwareConcurrency ?? 0;
  // Encoding four copies of a live picture on two cores costs the audio thread the CPU it needs.
  if ((mem > 0 && mem <= 2) || (cores > 0 && cores <= 2)) return "low";
  return "full";
}

/**
 * What to start with on THIS device and link — the mode a member would have picked if they had
 * known what a mesh costs. Getting this right is what stops most members ever touching a control.
 *
 * It is the STARTING rung, not a life sentence: a call in "auto" climbs from here when the link
 * proves itself (and never above `deviceCeiling`), and drops from here the moment it does not.
 */
export function suggestedMode(): CallMode {
  if (typeof navigator === "undefined") return "low";
  const conn = netInfo();
  const top = RUNG[deviceCeiling()];
  let start = 2;
  const et = conn?.effectiveType;
  if (conn?.saveData === true || et === "slow-2g" || et === "2g") start = 0;
  else if (et === "3g") start = 1;
  else if (typeof conn?.downlink === "number" && conn.downlink > 0 && conn.downlink < 1.5) start = 1;
  else if (isHandheld()) start = 1;   // a phone starts modest and earns its way up
  return BY_RUNG[Math.min(start, top)];
}

/**
 * Open the camera and microphone for a call at a given mode — the one place capture is decided.
 *
 * A mesh opens the camera ONCE and hands the same stream to every `Call`, so this belongs to
 * whoever owns the call UI rather than to a connection. Note that constraints are a REQUEST: what
 * came back is checked and, where a camera has ignored a polite `ideal`, insisted on with `max`.
 */
export async function openCallMedia(
  mode: CallMode = "auto",
  opts: { onEdgeFallback?: (reason: string, sourceTrack: MediaStreamTrack) => void; facingMode?: FacingMode } = {},
): Promise<MediaStream> {
  const m = mode === "auto" ? (suggestedMode() as SendMode) : mode;
  const pref = devicePrefs();
  const edgeMode = getEdgeAudioMode();
  const mic = micConstraints(studioOn, { edgeEnhancer: edgeMode !== "off" });
  const ask = (withPref: boolean): MediaStreamConstraints => ({
    audio: withPref && pref.mic ? { ...mic, deviceId: { ideal: pref.mic } } : mic,
    video: m === "audio" ? false
      : captureConstraintsFor(m, {
        facingMode: opts.facingMode,
        deviceId: withPref && pref.cam ? pref.cam : undefined,
      }),
  });
  let stream: MediaStream;
  try { stream = await navigator.mediaDevices.getUserMedia(ask(true)); }
  catch (e) {
    // A remembered device that is no longer plugged in must not cost the call: ask again for
    // whatever the browser has. `ideal` already degrades quietly on most browsers; this is for the
    // ones that do not.
    if (!pref.mic && !pref.cam) throw e;
    stream = await navigator.mediaDevices.getUserMedia(ask(false));
  }
  const rawAudioTrack = stream.getAudioTracks()[0];
  if (rawAudioTrack && edgeMode !== "off") {
    const handle = await createEdgeAudioPipeline(rawAudioTrack as unknown as TrackControlLike, {
      mode: edgeMode,
      expectedSha256: EDGE_WASM_SHA256,
      onFallback: (reason, srcTrack) => opts.onEdgeFallback?.(reason, srcTrack as unknown as MediaStreamTrack),
    });
    registerEdgeHandle(handle);
    if (handle.outputTrack !== handle.sourceTrack) {
      stream.removeTrack(rawAudioTrack);
      stream.addTrack(handle.outputTrack as unknown as MediaStreamTrack);
    }
  }
  const track = stream.getVideoTracks()[0];
  if (track && m !== "audio") {
    await shapeCapture(track, m);
    dressInto(stream, track);
  }
  return stream;
}

/**
 * THE LOOK GOES ON HERE. Every camera track a call uses passes through one of the openers in
 * this file, and each hands the raw track to lib/look's `dress` before anybody else sees it. The
 * dressed track is what the stream carries, what every sender sends, what the tile and the recorder
 * draw — and it answers `applyConstraints`/`getSettings` like the camera, so `shapeCapture` above
 * keeps shaping it without knowing. Where the browser cannot dress (no WebGL), `dress` returns the
 * raw track and nothing here notices.
 */
function dressInto(stream: MediaStream, raw: MediaStreamTrack): MediaStreamTrack {
  const t = dress(raw);
  if (t !== raw) { stream.removeTrack(raw); stream.addTrack(t); }
  return t;
}

/**
 * The camera again, mid-call — after sound-only, or when the shared stream has only a microphone.
 * A remembered camera is asked for with `ideal`, so one that is unplugged costs nothing; the track
 * comes back shaped to the mode and dressed.
 */
export async function openCamera(
  deviceId: string | undefined,
  mode: CallMode = "auto",
  facingMode?: FacingMode,
): Promise<MediaStreamTrack> {
  const m = mode === "auto" ? (suggestedMode() as SendMode) : mode;
  const cap = captureConstraintsFor(m === "audio" ? "full" : m, { deviceId, facingMode });
  const s = await navigator.mediaDevices.getUserMedia({ audio: false, video: cap });
  const t = s.getVideoTracks()[0];
  if (!t) throw new Error("no track");
  if (m !== "audio") await shapeCapture(t, m);
  return dressInto(s, t);
}

/**
 * Open a camera for a target `facingMode` (`"user"` front or `"environment"` rear).
 * Requests `facingMode: { ideal }` first; if the browser returned the same sensor (common on some
 * Android WebViews and iOS builds), falls back to `pickCameraForFacing()` across enumerated cameras.
 */
export async function openCameraFacing(
  facing: FacingMode,
  mode: CallMode = "auto",
  currentTrack?: MediaStreamTrack | null,
  prevDeviceId?: string,
): Promise<MediaStreamTrack> {
  const m = mode === "auto" ? (suggestedMode() as SendMode) : mode;
  const targetMode: "low" | "full" = m === "audio" ? "full" : m;
  const prevId = prevDeviceId || currentTrack?.getSettings?.()?.deviceId || "";
  const firstCap = captureConstraintsFor(targetMode, { facingMode: facing });
  let s = await navigator.mediaDevices.getUserMedia({ audio: false, video: firstCap });
  let t = s.getVideoTracks()[0];
  if (!t) throw new Error("no track");

  const gotId = t.getSettings?.()?.deviceId || "";
  const gotFacing = inferCameraFacing(t);
  const unchanged = (prevId !== "" && gotId === prevId) || gotFacing !== facing;
  if (unchanged) {
    const { cams } = await listDevices();
    const fallbackId = pickCameraForFacing(cams, facing, prevId || gotId);
    if (fallbackId && fallbackId !== gotId) {
      t.stop();
      const fallbackCap = captureConstraintsFor(targetMode, { facingMode: facing, deviceId: fallbackId });
      s = await navigator.mediaDevices.getUserMedia({ audio: false, video: fallbackCap });
      t = s.getVideoTracks()[0];
      if (!t) throw new Error("no track");
    }
  }
  if (m !== "audio") await shapeCapture(t, targetMode);
  return dressInto(s, t);
}

/**
 * Switch between front (`"user"`) and rear (`"environment"`) cameras mid-call with ZERO
 * renegotiation: swaps the video track in `stream` (if provided) and calls `replaceTrack` on every
 * live `Call` peer connection.
 */
export async function switchCameraFacing(
  stream: MediaStream | null,
  mode: CallMode = "auto",
  targetFacing?: FacingMode,
): Promise<{ track: MediaStreamTrack; facing: FacingMode }> {
  const prevTrack = stream?.getVideoTracks()[0] ?? null;
  const prevId = prevTrack?.getSettings?.()?.deviceId || "";
  const prevEnabled = prevTrack ? prevTrack.enabled : undefined;
  const currentFacing = inferCameraFacing(prevTrack);
  const facing: FacingMode = targetFacing ?? nextCameraFacing(currentFacing);
  let nextTrack: MediaStreamTrack;
  try {
    nextTrack = await openCameraFacing(facing, mode, prevTrack, prevId);
  } catch (err) {
    // Some Android/iOS hardware only allows one camera sensor open at a time and throws
    // NotReadableError/AbortError until the current track is stopped first.
    const name = (err as { name?: string } | null)?.name;
    if (prevTrack && (name === "NotReadableError" || name === "AbortError")) {
      if (stream) {
        for (const old of stream.getVideoTracks()) {
          stream.removeTrack(old);
          old.stop();
        }
      } else {
        prevTrack.stop();
      }
      nextTrack = await openCameraFacing(facing, mode, null, prevId);
    } else {
      throw err;
    }
  }
  if (prevEnabled !== undefined) nextTrack.enabled = prevEnabled;
  if (stream) {
    for (const old of stream.getVideoTracks()) {
      stream.removeTrack(old);
      old.stop();
    }
    stream.addTrack(nextTrack);
  }
  Call.replaceSharedVideo(nextTrack);
  return { track: nextTrack, facing };
}

/* ── WHICH CAMERA, WHICH MICROPHONE, WHICH SPEAKER ────────────────────────────────────────────
 * A device choice is a fact about this computer, not about a meeting, so it is remembered here per
 * browser. Empty means "whatever the browser picks", which is right for almost everyone. */
const DEVICES_KEY = "aq_call_devices";
export type DevicePrefs = { cam?: string; mic?: string; out?: string };
export function devicePrefs(): DevicePrefs {
  try {
    const v = JSON.parse(localStorage.getItem(DEVICES_KEY) || "{}") as DevicePrefs;
    return v && typeof v === "object" ? v : {};
  } catch { return {}; }
}
export function rememberDevices(p: DevicePrefs): void {
  try { localStorage.setItem(DEVICES_KEY, JSON.stringify({ ...devicePrefs(), ...p })); } catch { /* private mode */ }
}
/** Every camera, microphone and speaker the browser will name. Labels are empty until a
 *  permission has been granted once, which is why the pre-join preview asks first. */
export async function listDevices(): Promise<{ cams: MediaDeviceInfo[]; mics: MediaDeviceInfo[]; outs: MediaDeviceInfo[] }> {
  const empty = { cams: [], mics: [], outs: [] };
  if (typeof navigator === "undefined" || !navigator.mediaDevices?.enumerateDevices) return empty;
  try {
    const all = await navigator.mediaDevices.enumerateDevices();
    return {
      cams: all.filter((d) => d.kind === "videoinput"),
      mics: all.filter((d) => d.kind === "audioinput"),
      outs: all.filter((d) => d.kind === "audiooutput"),
    };
  } catch { return empty; }
}
/** Open ONE replacement track of a kind on a named device — for switching mid-call. */
export async function openDevice(
  kind: "cam" | "mic",
  deviceId: string,
  mode: CallMode = "auto",
  opts: { onEdgeFallback?: (reason: string, sourceTrack: MediaStreamTrack) => void } = {},
): Promise<MediaStreamTrack> {
  const m = mode === "auto" ? (suggestedMode() as SendMode) : mode;
  const edgeMode = getEdgeAudioMode();
  const micBase = micConstraints(studioOn, { edgeEnhancer: edgeMode !== "off" });
  const videoBase = captureConstraintsFor(m === "audio" ? "low" : m);
  const cons: MediaStreamConstraints = kind === "mic"
    ? { audio: deviceId ? { ...micBase, deviceId: { exact: deviceId } } : micBase, video: false }
    : { audio: false, video: deviceId ? { ...videoBase, deviceId: { exact: deviceId } } : videoBase };
  const s = await navigator.mediaDevices.getUserMedia(cons);
  const t = kind === "mic" ? s.getAudioTracks()[0] : s.getVideoTracks()[0];
  if (!t) throw new Error("no track");
  if (kind !== "cam") {
    if (edgeMode === "off") return t;
    const handle = await createEdgeAudioPipeline(t as unknown as TrackControlLike, {
      mode: edgeMode,
      expectedSha256: EDGE_WASM_SHA256,
      onFallback: (reason, srcTrack) => opts.onEdgeFallback?.(reason, srcTrack as unknown as MediaStreamTrack),
    });
    registerEdgeHandle(handle);
    return handle.outputTrack as unknown as MediaStreamTrack;
  }
  if (m !== "audio") await shapeCapture(t, m);
  return dressInto(s, t);
}

/** Remember what a shared track was last shaped to, so retuning a five-way mesh does not hit the
 *  camera five times with the same request (each one is a real reconfiguration on some hardware). */
const SHAPED = new WeakMap<MediaStreamTrack, "low" | "full">();

/**
 * Make a capture track match a mode, and verify it did.
 *
 * `getUserMedia`/`applyConstraints` treat `ideal` as a preference, and plenty of Android cameras
 * answer a request for 320×180@12 with 1280×720@30 because that is the mode their sensor likes.
 * That is not a failure we can ignore — it is the phone we were trying to protect, encoding 720p
 * for four peers. So we read `getSettings()` back and, if it is wildly over, ask again with `max`,
 * which a camera may only satisfy or refuse.
 */
async function shapeCapture(track: MediaStreamTrack, mode: "low" | "full"): Promise<void> {
  try { if (!track.contentHint) track.contentHint = "motion"; } catch { /* readonly */ }
  if (SHAPED.get(track) === mode) return;
  SHAPED.set(track, mode);
  const want = captureConstraintsFor(mode, { facingMode: inferCameraFacing(track) });
  const w = (want.width as { ideal?: number } | undefined)?.ideal ?? (mode === "full" ? 640 : 320);
  const h = (want.height as { ideal?: number } | undefined)?.ideal ?? (mode === "full" ? 360 : 180);
  const fr = want.frameRate as { ideal?: number; max?: number } | undefined;
  const fps = fr?.max ?? fr?.ideal ?? (mode === "full" ? 24 : 12);
  try { await track.applyConstraints(want); } catch { /* fixed-format camera — the encoder still caps */ }
  let got: MediaTrackSettings = {};
  try { got = track.getSettings(); } catch { /* not implemented — nothing more we can check */ }
  if (num(got.width) > w * 1.5 || num(got.frameRate) > fps + 5) {
    try {
      await track.applyConstraints({ width: { max: w }, height: { max: h }, frameRate: { max: fps } });
    } catch { /* it cannot. The per-connection encoder ceiling is the backstop, and it is enough */ }
  }
}

/* ── THE VOICE ITSELF: SDP ────────────────────────────────────────────────────────────────────── */

const OPUS_RE = /^a=rtpmap:(\d+)\s+opus\/48000/i;

/** Opus parameters worth arguing about, per mode. DTX stops sending during silence (most of a
 *  meeting, per person); in-band FEC carries a redundant copy of the previous frame so a single
 *  lost packet is not a lost syllable; mono halves the bill for a second copy of one voice. On a
 *  good link these cost nothing measurable — which is why they are on for every mode, not just the
 *  bad ones. */
function opusParams(mode: SendMode): Record<string, string> {
  return buildOpusParams(mode, studioOn);
}

type Sect = { kind: string; start: number; end: number };

function sectionsOf(lines: string[]): Sect[] {
  const out: Sect[] = [];
  for (let i = 0; i < lines.length; i++) {
    if (!lines[i].startsWith("m=")) continue;
    if (out.length) out[out.length - 1].end = i;
    out.push({ kind: lines[i].slice(2).split(/\s/)[0], start: i, end: lines.length });
  }
  return out;
}

/** Merge parameters into (or create) the Opus `a=fmtp` line of one media section. */
function setOpusFmtp(lines: string[], s: Sect, params: Record<string, string>): void {
  let pt = "";
  let rtpmapAt = -1;
  for (let i = s.start; i < s.end; i++) {
    const m = OPUS_RE.exec(lines[i]);
    if (m) { pt = m[1]; rtpmapAt = i; break; }
  }
  if (!pt) return;                       // no Opus in this offer — nothing here we understand
  const head = `a=fmtp:${pt} `;
  let at = -1;
  for (let i = s.start; i < s.end; i++) if (lines[i].startsWith(head)) { at = i; break; }
  const merged: Record<string, string> = {};
  if (at >= 0) {
    for (const kv of lines[at].slice(head.length).split(";")) {
      const eq = kv.indexOf("=");
      const k = (eq < 0 ? kv : kv.slice(0, eq)).trim();
      if (k) merged[k] = eq < 0 ? "" : kv.slice(eq + 1).trim();
    }
  }
  Object.assign(merged, params);          // ours wins; everything else the peer asked for survives
  const line = head + Object.entries(merged).map(([k, v]) => (v === "" ? k : `${k}=${v}`)).join(";");
  if (at >= 0) lines[at] = line;
  else lines.splice(rtpmapAt + 1, 0, line);
}

/** Set `b=AS` (kbit/s) on one media section, in its RFC 4566 position: after `i=`/`c=`, before `a=`. */
function setBandwidth(lines: string[], s: Sect, kbps: number): void {
  for (let i = s.start + 1; i < s.end; i++) {
    if (lines[i].startsWith("b=AS:")) { lines[i] = `b=AS:${kbps}`; return; }
  }
  let at = s.start + 1;
  while (at < s.end && /^[ic]=/.test(lines[at])) at++;
  lines.splice(at, 0, `b=AS:${kbps}`);
}

/**
 * Rewrite an SDP so the voice survives — the one lever that works on every browser, including the
 * ones whose encoder API we cannot use.
 *
 * WHICH DIRECTION IT SHAPES, because this is routinely got backwards: `a=fmtp` and `b=AS` in a
 * description are a RECEIVER'S declaration. Parameters in OUR OWN local description tell the peer
 * how to encode what it sends US (`dir: "in"`); the same parameters written into THEIR description
 * before we apply it tell OUR encoder how to send to them (`dir: "out"`). Both sides of this app
 * run this code, so either one alone would do the job — doing both means a call is protected even
 * against a peer running an older bundle.
 *
 * Anything unrecognised passes through untouched. A call that connects with default Opus is
 * infinitely better than a call whose SDP we broke, so every step here is skippable and the whole
 * function is wrapped: if the shape surprises us, we hand back exactly what we were given.
 */
function tuneSdp(sdp: string | undefined, mode: SendMode, dir: "in" | "out", rail: SendMode): string | undefined {
  if (typeof sdp !== "string" || !sdp.includes("m=")) return sdp;
  try {
    const eol = sdp.includes("\r\n") ? "\r\n" : "\n";
    const lines = sdp.split(/\r\n|\n|\r/);
    const sects = sectionsOf(lines);
    // Backwards, because inserting a line into an early section would shift every index after it.
    for (let i = sects.length - 1; i >= 0; i--) {
      const s = sects[i];
      if (s.kind === "audio") setOpusFmtp(lines, s, opusParams(mode));
      else if (s.kind === "video") setBandwidth(lines, s, dir === "in" ? RAIL_DOWN[rail] : RAIL_UP[rail]);
    }
    return lines.join(eol);
  } catch {
    return sdp;   // an SDP we do not recognise is not ours to edit
  }
}

/**
 * THE INTERVIEW'S VIDEO CODEC. H.264 first: it is hardware-encoded on nearly every laptop (Apple
 * VideoToolbox, Intel/AMD/NVIDIA), so 1080p30 at several Mbit/s costs the host's CPU little while
 * the same machine also composes and records the episode — and a hardware encoder adds the least
 * latency. VP9 next (better per bit, but usually software at 1080p), then VP8 and the rest in the
 * browser's own order. Studio calls only; ordinary meetings keep the browser default. A browser
 * without setCodecPreferences simply negotiates as before.
 */
function preferStudioCodecs(pc: RTCPeerConnection): void {
  if (!studioOn) return;
  try {
    const caps = (RTCRtpReceiver as unknown as { getCapabilities?: (k: string) => RTCRtpCapabilities | null }).getCapabilities?.("video");
    if (!caps?.codecs?.length) return;
    const score = (c: RTCRtpCodec) => {
      const m = c.mimeType.toLowerCase();
      if (m === "video/h264") return /profile-level-id=42e01f/i.test(c.sdpFmtpLine || "") && /packetization-mode=1/i.test(c.sdpFmtpLine || "") ? 0 : 1;
      if (m === "video/vp9") return 2;
      if (m === "video/vp8") return 3;
      return 4; // rtx, red, ulpfec, AV1 … keep them, after
    };
    const ordered = [...caps.codecs].sort((a, b) => score(a) - score(b));
    for (const t of pc.getTransceivers()) {
      if (t.receiver?.track?.kind === "video" && typeof t.setCodecPreferences === "function") t.setCodecPreferences(ordered);
    }
  } catch { /* the browser's own order is a fine fallback */ }
}

/**
 * One call. Created when a call starts (either direction), destroyed when it ends — never reused,
 * because a half-torn-down RTCPeerConnection that gets a second offer is a class of bug not worth
 * having.
 */
export class Call {
  readonly sid: string;
  private pc: RTCPeerConnection | null = null;
  private local: MediaStream | null = null;
  /** False when the stream was handed in from outside (a mesh shares ONE camera across every peer
   *  connection). Closing must then not stop tracks this call does not own, or leaving one peer
   *  would blank everybody's video. */
  private ownsMedia = true;
  private remote: MediaStream | null = null;
  private h: CallHandlers;
  private done = false;

  /**
   * EVERY LIVE CALL ON THIS DEVICE, because the thing being rationed is one uplink and one camera,
   * not one connection. A five-way mesh is five `Call` objects sharing a single phone: the video
   * budget is divided between them (so a third participant joining halves everybody's ceiling
   * without anybody being told to), and the camera is shaped once, for the most demanding of them.
   */
  private static live = new Set<Call>();

  /** Replace the shared video track across every live peer connection without renegotiating. */
  static replaceSharedVideo(track: MediaStreamTrack): void {
    for (const c of Call.live) c.replaceVideo(track);
  }

  /** The member's PREFERENCE. May be "auto", in which case the link decides within a device ceiling. */
  private pref: CallMode;
  /** What is actually going out. Never "auto". */
  private send: SendMode;
  /** The top of the ladder while in "auto" — a device fact, re-read when the network changes. */
  private autoTop: SendMode = "full";

  private audioSender: RTCRtpSender | null = null;
  private videoSender: RTCRtpSender | null = null;
  /** What we WOULD send if video were on. Held across a shed so recovery costs no renegotiation. */
  private videoTrack: MediaStreamTrack | null = null;
  private dc: RTCDataChannel | null = null;

  private timer: number | null = null;
  /** Counts down from "disconnected" to asking for a restart. */
  private lostTimer: number | null = null;
  private clearLostTimer(): void {
    if (this.lostTimer !== null) { window.clearTimeout(this.lostTimer); this.lostTimer = null; }
  }
  /** Debounces and coalesces ICE restarts across network flaps, failures, and tab wake. */
  private netRestartTimer: number | null = null;
  private restartGate: RestartGate = createRestartGate(NET_RESTART_COOLDOWN_MS, MAX_CONSECUTIVE_RESTARTS);
  private lastNetSig = "";
  private setupStartAt = 0;
  private setupMs: number | null = null;
  private lastIceType: IcePathType = "unknown";
  private abortGather: (() => void) | null = null;
  private clearNetRestartTimer(): void {
    if (this.netRestartTimer !== null) { window.clearTimeout(this.netRestartTimer); this.netRestartTimer = null; }
  }
  private requestRestart(bypassCap = false): void {
    if (this.done || !this.pc || this.pc.connectionState === "closed") return;
    const now = Date.now();
    if (!canTriggerRestart(this.restartGate, now, bypassCap)) return;
    this.restartGate = recordRestart(this.restartGate, now);
    this.h.onRestart?.();
  }
  /** False until the encoder plan has actually been accepted. Safari hands back a sender with no
   *  encodings until negotiation has settled, so the first attempt can silently do nothing — the
   *  sampler keeps retrying until one lands rather than leaving a call uncapped forever. */
  private applied = false;
  /** Last applied encoder parameter signatures so redundant setParameters() re-encodes are skipped. */
  private lastAudioParamsKey = "";
  private lastVideoParamsKey = "";
  /** Outgoing tile layer role requested by the remote peer via `{ t: "tile", role }` packets. */
  private peerTileRole: TileRole = "active";
  /** True when the remote peer asked us to pause outgoing video via `{ t: "vp", on: false }`. */
  private peerVideoPaused = false;
  /** True while our own browser tab/page is hidden (`document.hidden === true`). */
  private pageHidden = false;
  private prev: { at: number; bytes: number; sent: number; lost: number } | null = null;
  private bad = 0;      // consecutive samples where the voice is at risk
  private hurt = 0;     // consecutive samples of strain or worse
  private good = 0;     // consecutive samples with nothing wrong
  private recoverAt = RECOVER_SAMPLES;
  private climbed = false;   // we have restored something at least once: recovery gets sceptical
  /** The last numbers we saw, so a report can be emitted on a decision that did not come from a
   *  sample (a member changing mode, the browser changing network) without inventing a link. */
  private lastRtt = 0;
  private lastLoss = 0;
  private lastKbps = 0;
  private lastAudioLatency: AudioLatencyBreakdown | null = null;
  private lastLatencyLogAt = 0;
  private prevJitter: AudioJitterCounters | null = null;
  private prevIn: { bytes: number; videoBytes: number; pkts: number; lost: number } | null = null;
  private prevRtt = 0;
  private peerBw: (BwPacket & { receivedAt: number }) | null = null;
  private abr: AbrState = createAbrState();

  constructor(sid: string, h: CallHandlers, mode: CallMode = "auto") {
    this.sid = sid;
    this.h = h;
    this.pref = mode;
    this.autoTop = deviceCeiling();
    this.send = mode === "auto" ? (suggestedMode() as SendMode) : mode;
  }

  /** True once this call has been closed — callers use it to ignore late signalling. */
  get closed() { return this.done; }

  /** The member's preference — "auto" until they say otherwise. */
  get mode(): CallMode { return this.pref; }

  /** What is on the wire right now. Never "auto": this is the resolved answer. */
  get sending(): SendMode { return this.send; }

  /**
   * Change a LIVE call without renegotiating.
   *
   * Everything this touches — encoder parameters, whether the video sender carries a track, what
   * the camera is asked for — is changeable on an established connection. No offer, no answer, no
   * poll interval: the sealed-message signalling channel is far too slow to put a quality control
   * on, so nothing here is allowed to need it.
   *
   * A deliberate choice also RESETS the automatic ladder: whatever the link had talked us down to,
   * the member's new ask is honoured immediately and has to be argued out of again from scratch.
   *
   * One thing it cannot conjure: a call that started as voice has no camera. Open one and hand it
   * to `replaceVideo` — the video m-line was negotiated up front precisely so that costs nothing.
   */
  setMode(m: CallMode): void {
    if (this.done) return;
    this.pref = m;
    this.autoTop = deviceCeiling();
    this.bad = this.hurt = this.good = 0;
    this.recoverAt = RECOVER_SAMPLES;
    this.climbed = false;
    this.abr = createAbrState();
    this.send = m === "auto" ? (suggestedMode() as SendMode) : m;
    void this.applySend();
    Call.retune();
    this.emit(this.lastRtt, this.lastLoss, this.lastKbps);
  }

  /** Ask the remote peer to pause (`paused = true`) or resume (`paused = false`) sending video to
   *  us (e.g. when their tile is scrolled off-screen or hidden). */
  setRemoteVideoPaused(paused: boolean): boolean {
    return this.sendData(encodeVideoPausePacket(!paused));
  }

  /** Tell the remote peer what visibility layer (`"active"`, `"background"`, or `"hidden"`) their
   *  tile currently occupies on our screen so they cap or pause their outgoing video accordingly. */
  setTileRole(role: TileRole): boolean {
    return this.sendData(encodeTileRolePacket(role));
  }

  /** Switch front/back camera on this call via `replaceTrack` with zero renegotiation. */
  async switchCamera(facing?: FacingMode): Promise<FacingMode | null> {
    if (this.done) return null;
    const res = await switchCameraFacing(this.local, this.pref, facing);
    if (!this.local && !Call.live.has(this)) this.replaceVideo(res.track);
    return res.facing;
  }

  /** The highest rung this call may currently reach. */
  private ceiling(): SendMode {
    return this.pref === "auto" ? this.autoTop : this.pref;
  }

  private setup() {
    // max-bundle + rtcp-mux + pre-warmed ICE pool: one transport for audio/video/data, fast pair discovery.
    const pc = new RTCPeerConnection({
      iceServers: ICE_SERVERS,
      iceCandidatePoolSize: 2,
      bundlePolicy: "max-bundle",
      rtcpMuxPolicy: "require",
    });
    // ONE remote stream, filled as tracks arrive. Building it here rather than trusting
    // `event.streams[0]` means a peer that negotiates audio and video as separate streams still
    // renders as one <video>.
    this.remote = new MediaStream();
    pc.ontrack = (e) => {
      const rx = e.receiver as RTCRtpReceiver & {
        playoutDelayHint?: number;
        jitterBufferTarget?: number;
      };
      const isAudio = e.track.kind === "audio";
      try { if ("playoutDelayHint" in rx) rx.playoutDelayHint = isAudio ? 0.02 : 0.03; } catch { /* unsupported */ }
      try { if ("jitterBufferTarget" in rx) rx.jitterBufferTarget = isAudio ? 20 : 30; } catch { /* unsupported */ }
      this.remote?.addTrack(e.track);
      this.h.onRemote(this.remote);
    };
    const armLostTimer = () => {
      this.clearLostTimer();
      this.lostTimer = window.setTimeout(() => {
        this.lostTimer = null;
        if (this.done || !this.pc) return;
        const cs = this.pc.connectionState;
        const is = this.pc.iceConnectionState;
        if (cs === "disconnected" || cs === "failed" || is === "disconnected" || is === "failed") {
          this.requestRestart();
        }
      }, LOST_MS);
    };
    pc.onconnectionstatechange = () => {
      if (this.done) return;
      switch (pc.connectionState) {
        case "connected":
          this.clearLostTimer();
          this.clearNetRestartTimer();
          this.restartGate = resetRestartGate(this.restartGate);
          if (this.setupMs === null && this.setupStartAt > 0) {
            this.setupMs = Math.max(0, Date.now() - this.setupStartAt);
          }
          this.h.onState("live");
          break;
        // `failed` is terminal for THIS ICE session — but not for the call. An ICE restart asks
        // both sides for fresh candidates (a relay among them, if there is one) on the same
        // negotiated media, and it is the difference between a phone that changed networks in a
        // lift and a phone that is told "Couldn't connect" for the rest of the meeting.
        case "failed": this.clearLostTimer(); this.h.onState("failed"); this.requestRestart(); break;
        // Transient more often than not — wifi to 5G, a router hiccup — and ICE heals many of
        // these on its own within a few seconds. Say "reconnecting", then, if it has not healed
        // by LOST_MS, ask for a restart rather than sitting on a dead path in silence.
        case "disconnected":
          this.h.onState("reconnecting");
          armLostTimer();
          break;
        case "closed": this.clearLostTimer(); this.clearNetRestartTimer(); this.h.onState("ended"); break;
      }
    };
    // Safari/WebKit can transition `iceConnectionState` to failed/disconnected before `connectionState`.
    pc.oniceconnectionstatechange = () => {
      if (this.done || !this.pc) return;
      const is = pc.iceConnectionState;
      if (is === "failed" && pc.connectionState !== "failed") {
        this.clearLostTimer();
        this.h.onState("failed");
        this.requestRestart();
      } else if (is === "disconnected" && pc.connectionState !== "disconnected" && this.lostTimer === null) {
        this.h.onState("reconnecting");
        armLostTimer();
      }
    };
    this.pc = pc;
    this.pageHidden = typeof document !== "undefined" && document.hidden === true;
    this.lastNetSig = netSignature();
    Call.live.add(this);
    netInfo()?.addEventListener?.("change", this.onNetChange);
    if (typeof document !== "undefined") {
      document.addEventListener("visibilitychange", this.onVisibilityChange);
    }
    if (typeof window !== "undefined") {
      window.addEventListener("online", this.onOnline);
    }
    this.startSampling();
    return pc;
  }

  /** Schedule a debounced ICE restart after a network switch (Wi-Fi <-> cellular or `online`)
   *  without dropping the room or tearing down negotiated media. */
  private scheduleNetworkRestart(): void {
    if (this.done || !this.pc || this.pc.connectionState === "closed" || this.pc.signalingState !== "stable") return;
    if (!canTriggerRestart(this.restartGate, Date.now(), true)) return;
    this.clearNetRestartTimer();
    this.netRestartTimer = window.setTimeout(() => {
      this.netRestartTimer = null;
      if (this.done || !this.pc || this.pc.connectionState === "closed" || this.pc.signalingState !== "stable") return;
      this.h.onState("reconnecting");
      this.requestRestart(true);
    }, NET_RESTART_DEBOUNCE_MS);
  }

  /**
   * The browser has noticed the network changed (wifi lost, cellular switch, data saver on).
   *
   * Mode adjustments only ever act DOWNWARDS (climbing back stays the stats ladder's job). When
   * the network interface itself switches (e.g. Wi-Fi to cellular), trigger a debounced ICE restart
   * so media migrates cleanly without dropping the room.
   */
  private onNetChange = () => {
    if (this.done) return;
    const sig = netSignature();
    const ifaceChanged = sig !== this.lastNetSig;
    this.lastNetSig = sig;
    if (this.pref === "auto") {
      this.autoTop = deviceCeiling();
      const want = Math.min(RUNG[this.ceiling()], RUNG[suggestedMode() as SendMode]);
      if (want < RUNG[this.send]) {
        this.send = BY_RUNG[want];
        this.bad = this.hurt = this.good = 0;
        void this.applySend();
        Call.retune();
        this.emit(this.lastRtt, this.lastLoss, this.lastKbps);
      } else if (ifaceChanged) {
        // Mobile/cellular uplink budget may have tightened even at the same rung.
        void this.applySend();
      }
    }
    if (ifaceChanged) this.scheduleNetworkRestart();
  };

  /** Browser regained connectivity after a drop or Wi-Fi <-> cellular handoff: request ICE restart. */
  private onOnline = () => {
    if (this.done) return;
    this.lastNetSig = netSignature();
    this.scheduleNetworkRestart();
  };

  /**
   * Pause outgoing video when the tab/page is hidden (`visibilitychange`) to save mobile battery
   * and CPU, and resume cleanly when visible — respecting audio-only, camera-off (`track.enabled`
   * is never mutated), and studio recording states.
   */
  private onVisibilityChange = () => {
    if (this.done || typeof document === "undefined") return;
    const hidden = document.hidden === true;
    if (hidden === this.pageHidden) return;
    this.pageHidden = hidden;
    if (!hidden) {
      // Returning from background/sleep: reset delta counters so sleep duration never distorts
      // the first bitrate/loss sample, and recover immediately if the ICE path dropped while asleep.
      this.prev = null;
      this.prevIn = null;
      if (this.pc && (this.pc.connectionState === "disconnected" || this.pc.connectionState === "failed"
        || this.pc.iceConnectionState === "disconnected" || this.pc.iceConnectionState === "failed")) {
        this.requestRestart(true);
      }
    }
    if (studioOn || this.send === "audio") return;
    void this.applySend();
  };

  /** Open the pre-negotiated SCTP data channel (`id: 0`) for low-latency P2P captions and telemetry. */
  private openDataChannel(pc: RTCPeerConnection): void {
    if (this.dc) return;
    try {
      const dc = pc.createDataChannel("arta", { negotiated: true, id: 0, ordered: true });
      dc.onmessage = (e) => {
        if (this.done) return;
        if (typeof e.data === "string") {
          const bw = decodeBwPacket(e.data);
          if (bw) {
            this.peerBw = { ...bw, receivedAt: Date.now() };
            return;
          }
          const vp = decodeVideoPausePacket(e.data);
          if (vp) {
            const paused = !vp.on;
            if (paused !== this.peerVideoPaused) {
              this.peerVideoPaused = paused;
              void this.applySend();
            }
            return;
          }
          const tile = decodeTileRolePacket(e.data);
          if (tile) {
            if (tile.role !== this.peerTileRole) {
              this.peerTileRole = tile.role;
              void this.applySend();
            }
            return;
          }
          this.h.onData?.(e.data);
        }
      };
      dc.onerror = () => { /* closed during teardown */ };
      this.dc = dc;
    } catch { /* SCTP unavailable — room signalling remains as backstop */ }
  }

  /** Send a small UTF-8 packet directly to this peer (~15ms, zero database writes). */
  sendData(msg: string): boolean {
    if (this.done || !this.dc || this.dc.readyState !== "open") return false;
    if (this.dc.bufferedAmount > 65536) return false;
    try {
      this.dc.send(msg);
      return true;
    } catch {
      return false;
    }
  }

  /** Camera + microphone. Separated so a permission refusal is reported as itself, not as a
   *  mysterious failure to connect. */
  private async media(video: boolean): Promise<MediaStream> {
    if (this.local) return this.local;
    const s = await openCallMedia(video && this.send !== "audio" ? this.send : "audio");
    if (this.done) {
      // Call was closed while getUserMedia was pending — release hardware immediately.
      s.getTracks().forEach((t) => t.stop());
      throw new Error("call_closed");
    }
    this.local = s;
    this.h.onLocal(s);
    return s;
  }

  /** Use a stream somebody else opened — a mesh call opens the camera ONCE and shares it. */
  private adopt(s: MediaStream): MediaStream {
    this.local = s;
    this.ownsMedia = false;
    return s;
  }

  /**
   * Put our tracks on the connection, and make sure there is a video m-line either way.
   *
   * A voice call that can never become a video call without a fresh offer/answer would be a quality
   * control the signalling channel is too slow to serve, so even with no camera we negotiate a
   * sendrecv video transceiver. Turning video on later is then one `replaceTrack` — instant, and
   * incapable of failing the way a handshake can.
   */
  private attach(pc: RTCPeerConnection, s: MediaStream): void {
    for (const t of s.getTracks()) {
      const sender = pc.addTrack(t, s);
      if (t.kind === "audio") this.audioSender = sender;
      else { this.videoSender = sender; this.videoTrack = t; }
    }
    if (!this.videoSender) {
      // Answering side: setRemoteDescription has already made a transceiver for their video.
      const theirs = pc.getTransceivers().find((t) => t.receiver?.track?.kind === "video");
      if (theirs) {
        try { theirs.direction = "sendrecv"; } catch { /* direction fixed — no upgrade path, fine */ }
        this.videoSender = theirs.sender;
      } else if (typeof pc.addTransceiver === "function") {
        try { this.videoSender = pc.addTransceiver("video", { direction: "sendrecv" }).sender; }
        catch { /* no transceiver API here: this call is voice for its lifetime */ }
      }
    }
  }

  /**
   * Apply the sending policy to THIS connection — the per-connection half of the job (the camera is
   * the shared half, see `retune`). Everything here is `setParameters` and `replaceTrack`, so it is
   * free of renegotiation and safe to call on a live call as often as we like.
   */
  private async applySend(): Promise<void> {
    const pc = this.pc;
    if (!pc || this.done) return;
    const mode = this.send;
    let landed = true;

    // AUDIO OUTRANKS VIDEO ON THE WIRE. This is the whole ask, in two properties: the browser's own
    // bandwidth allocator prefers the high-priority stream when the pipe is full, and the DSCP mark
    // asks the network to do the same. `priority` is the older name for the same field and is still
    // what some builds read, so both are set.
    if (this.audioSender) {
      const audioBitrate = studioOn && mode === "full" ? STUDIO.audioBps : AUDIO_BPS[mode];
      const audioKey = String(audioBitrate);
      if (!this.applied || audioKey !== this.lastAudioParamsKey) {
        try {
          const p = this.audioSender.getParameters();
          if (p.encodings && p.encodings.length) {
            for (const e of p.encodings) {
              e.active = true;
              e.networkPriority = "high";
              e.priority = "high";
              e.maxBitrate = audioBitrate;
            }
            await this.audioSender.setParameters(p);
            this.lastAudioParamsKey = audioKey;
          } else landed = false;
        } catch { landed = false; /* Safari can refuse encodings; the SDP ceiling still applies */ }
      }
    }

    if (this.videoSender) {
      const want = mode === "audio" ? null : this.videoTrack;
      const have = this.videoSender.track;
      // SHEDDING VIDEO IS `replaceTrack(null)`, NOT stopping the track: the track is the shared
      // camera every other peer connection is also sending, and the audio track is never touched.
      // Nothing renegotiates, and the picture returns the moment the link earns it.
      if (want !== have) {
        this.lastVideoParamsKey = "";
        try { await this.videoSender.replaceTrack(want); } catch { /* stale sender; the next pass retries */ }
      }
      if (mode !== "audio") {
        const effectiveRole: TileRole = (this.pageHidden && !studioOn) || this.peerVideoPaused || this.peerTileRole === "hidden"
          ? "hidden"
          : this.peerTileRole;
        const plan = Call.videoPlan(mode, this.abr.appliedVideoKbps, effectiveRole);
        const videoKey = `${plan.active ? 1 : 0}:${plan.bps}:${plan.fps}:${plan.scale}`;
        if (!this.applied || videoKey !== this.lastVideoParamsKey) {
          try {
            const p = this.videoSender.getParameters();
            if (p.encodings && p.encodings.length) {
              for (const e of p.encodings) {
                e.active = plan.active;
                if (plan.active) {
                  e.maxBitrate = plan.bps;
                  e.maxFramerate = plan.fps;
                  e.scaleResolutionDownBy = plan.scale;
                  e.networkPriority = "low";
                  e.priority = "low";
                }
              }
              // A FROZEN FACE IS WORSE THAN A SOFT ONE. maintain-framerate spends the shortfall on
              // resolution and keeps the motion, so a struggling call looks blurred rather than dead.
              p.degradationPreference = "maintain-framerate";
              await this.videoSender.setParameters(p);
              this.lastVideoParamsKey = videoKey;
            } else landed = false;
          } catch { landed = false; /* older Safari: the SDP rail is the ceiling there, and it holds */ }
        }
      }
    }
    this.applied = landed;
  }

  /** The video budget, divided by however many peers this device is uploading to right now,
   *  capped for mobile/cellular links and shaped by tile visibility role. */
  private static videoPlan(
    mode: "low" | "full",
    abrKbps?: number | null,
    role: TileRole = "active",
  ): TileVideoPlan {
    const peers = Math.max(1, Call.live.size);
    const hint = mobileHint();
    const budget = effectiveVideoBudgetKbps(mode, VIDEO_BUDGET[mode], hint, studioOn);
    const maxKbps = perPeerMaxVideoKbps(budget, peers);
    const startKbps = abrKbps === null || abrKbps === undefined
      ? initialAbrVideoKbps(maxKbps, hint, studioOn)
      : null;
    const kbps = abrKbps !== null && abrKbps !== undefined && abrKbps >= VIDEO_FLOOR_KBPS
      ? Math.min(maxKbps, Math.round(abrKbps))
      : (startKbps ?? maxKbps);
    const baseFps = mode === "full" ? (studioOn ? 30 : 24) : 12;
    return tileVideoCap(role, kbps, baseFps, mode);
  }

  /**
   * Shape the SHARED camera for the most demanding live call, and re-apply every connection's
   * encoder plan.
   *
   * The split matters: `adopt()` means one camera track is feeding every peer connection, so
   * capture is a decision for the whole device (the loosest live requirement wins — a connection
   * that wants less scales down its own copy, but no connection can get back pixels the camera was
   * never asked for). Encoder parameters are per connection and stay per connection.
   *
   * It deliberately never touches `track.enabled`: that is the member's camera button, and a
   * quality engine that quietly switched a camera back on would be a bug worth apologising for.
   */
  private static retune(): void {
    const tracks = new Set<MediaStreamTrack>();
    let want: "low" | "full" | null = null;
    for (const c of Call.live) {
      const t = c.local?.getVideoTracks()[0];
      if (t) tracks.add(t);
      if (c.send === "full") want = "full";
      else if (c.send === "low" && want !== "full") want = "low";
    }
    // Every live call is voice-only: leave the camera exactly as whoever opened it left it. Closing
    // it is the call UI's decision, not ours — we do not own it and it may be feeding a preview.
    if (!want) return;
    for (const t of tracks) void shapeCapture(t, want);
  }

  /** A peer joined or left: the uplink is divided differently now, for everybody. */
  private static rebalance(): void {
    Call.retune();
    for (const c of Call.live) void c.applySend();
  }

  /** Resolve as soon as ICE finishes gathering, or shortly after a reflexive/relay candidate lands,
   *  bounded by GATHER_MS so a slow secondary STUN server never stalls call setup for 3 seconds. */
  private gathered(pc: RTCPeerConnection): Promise<void> {
    if (pc.iceGatheringState === "complete") return Promise.resolve();
    const wantRelay = hasRelay();
    return new Promise((resolve) => {
      let quiet: ReturnType<typeof setTimeout> | null = null;
      const schedule = (ms: number) => {
        if (quiet !== null) clearTimeout(quiet);
        quiet = setTimeout(finish, ms);
      };
      const finish = () => {
        if (this.abortGather === finish) this.abortGather = null;
        clearTimeout(hard);
        if (quiet !== null) clearTimeout(quiet);
        pc.removeEventListener("icegatheringstatechange", check);
        pc.removeEventListener("icecandidate", onCand);
        resolve();
      };
      this.abortGather = finish;
      const check = () => { if (pc.iceGatheringState === "complete") finish(); };
      const onCand = (e: RTCPeerConnectionIceEvent) => {
        if (!e.candidate) { finish(); return; }
        const line = e.candidate.candidate || "";
        const typ = e.candidate.type || (/\btyp\s+(\S+)/i.exec(line)?.[1]?.toLowerCase() ?? "");
        if (typ === "relay") schedule(GATHER_QUIET_MS);
        else if (typ === "srflx") schedule(wantRelay ? GATHER_RELAY_GRACE_MS : GATHER_QUIET_MS);
      };
      const hard = setTimeout(finish, GATHER_MS);
      pc.addEventListener("icegatheringstatechange", check);
      pc.addEventListener("icecandidate", onCand);
    });
  }

  /**
   * Which mode the SDP RAILS are written for — deliberately not the mode we are sending at.
   *
   * An SDP bandwidth line cannot be revised without a renegotiation, and renegotiation here costs a
   * poll interval on a sealed message thread. So the rail is cut for the BEST this call could ever
   * become: writing the voice-mode rail into a call that later climbs back to a picture would cap
   * that picture at 64 kbit/s for the rest of the call, with nothing in the live encoder plan able
   * to explain why. Never below "low" for the same reason. The live limit is `setParameters`.
   */
  private railMode(): SendMode {
    return BY_RUNG[Math.max(RUNG[this.send], RUNG[this.ceiling()], RUNG.low)];
  }

  /** Apply our own description, tuned — falling back to the untouched one if this browser refuses
   *  the edit. A munged SDP is an optimisation; connecting is not. */
  private async setLocal(pc: RTCPeerConnection, d: RTCSessionDescriptionInit): Promise<void> {
    const tuned = tuneSdp(d.sdp, this.send, "in", this.railMode());
    if (tuned && tuned !== d.sdp) {
      try { await pc.setLocalDescription({ type: d.type, sdp: tuned }); return; }
      catch { /* strict browser: use what it gave us */ }
    }
    await pc.setLocalDescription(d);
  }

  /** Same, for their description — which is what tells OUR encoder to use FEC, DTX and mono. */
  private async setRemote(pc: RTCPeerConnection, d: RTCSessionDescriptionInit): Promise<void> {
    const tuned = tuneSdp(d.sdp, this.send, "out", this.railMode());
    if (tuned && tuned !== d.sdp) {
      try { await pc.setRemoteDescription({ type: d.type, sdp: tuned }); return; }
      catch { /* strict browser: use what they sent */ }
    }
    await pc.setRemoteDescription(d);
  }

  /** CALLER: build the offer, candidates and all. The returned SDP is what gets sealed and sent. */
  async offer(video = true, shared?: MediaStream): Promise<string> {
    // A caller who asks for a voice call is stating a PREFERENCE, not reporting a symptom — so it
    // becomes the mode, and the recovery ladder can never quietly turn their camera on later.
    if (!video) this.pref = this.send = "audio";
    this.setupStartAt = Date.now();
    const pc = this.setup();
    const s = shared ? this.adopt(shared) : await this.media(video);
    if (this.done) return "";
    this.attach(pc, s);
    this.openDataChannel(pc);
    preferStudioCodecs(pc);
    await this.setLocal(pc, await pc.createOffer());
    if (this.done) return "";
    Call.rebalance();
    await this.gathered(pc);
    if (this.done) return "";
    this.h.onState("calling");
    return JSON.stringify(pc.localDescription);
  }

  /** CALLEE: take their offer and produce an answer. */
  async answer(offerSdp: string, video = true, shared?: MediaStream): Promise<string> {
    if (!video) this.pref = this.send = "audio";   // as in offer(): their ask, not our diagnosis
    this.setupStartAt = Date.now();
    const pc = this.setup();
    const remoteDesc = JSON.parse(offerSdp) as RTCSessionDescriptionInit;
    await this.setRemote(pc, remoteDesc);
    if (this.done) return "";
    const s = shared ? this.adopt(shared) : await this.media(video);
    if (this.done) return "";
    this.attach(pc, s);
    if (typeof remoteDesc.sdp === "string" && remoteDesc.sdp.includes("m=application")) {
      this.openDataChannel(pc);
    }
    preferStudioCodecs(pc);
    await this.setLocal(pc, await pc.createAnswer());
    if (this.done) return "";
    Call.rebalance();
    await this.gathered(pc);
    if (this.done) return "";
    this.h.onState("connecting");
    return JSON.stringify(pc.localDescription);
  }

  /**
   * AN ICE RESTART, from the offering side — the same media, a new path.
   *
   * `iceRestart: true` makes the browser gather candidates afresh (and, with a relay configured,
   * allocate a relay again), without touching the negotiated tracks or codecs. The answering side
   * takes this offer through `renegotiate()`. It is only sent from a settled state: an offer on top
   * of an offer is the one thing WebRTC cannot untangle, so a restart that finds signalling mid-way
   * simply reports nothing and the caller tries again on its next beat.
   */
  async restart(): Promise<string> {
    const pc = this.pc;
    if (!pc || this.done || pc.signalingState !== "stable") return "";
    this.prev = null;                                    // the old path's counters mean nothing now
    this.prevIn = null;
    this.prevRtt = 0;
    await this.setLocal(pc, await pc.createOffer({ iceRestart: true }));
    await this.gathered(pc);
    this.h.onState("connecting");
    return JSON.stringify(pc.localDescription);
  }

  /** The answering side of a restart (or any renegotiation) on an existing connection. */
  async renegotiate(offerSdp: string): Promise<string> {
    const pc = this.pc;
    if (!pc || this.done) return "";
    // Glare on a restart: both sides decided the path was dead at once. The offerer in this file is
    // fixed by uid, so this side can only ever be the answerer — roll back anything half-made.
    if (pc.signalingState === "have-local-offer") {
      try { await pc.setLocalDescription({ type: "rollback" }); } catch { /* not supported; fall through */ }
    }
    await this.setRemote(pc, JSON.parse(offerSdp) as RTCSessionDescriptionInit);
    await this.setLocal(pc, await pc.createAnswer());
    await this.gathered(pc);
    this.prev = null;
    this.prevIn = null;
    this.prevRtt = 0;
    this.h.onState("connecting");
    return JSON.stringify(pc.localDescription);
  }

  /** A different microphone, mid-call: the new track goes into the sender that already exists.
   *  No renegotiation — the same act as swapping the camera. */
  replaceAudio(track: MediaStreamTrack): void {
    this.lastAudioParamsKey = "";
    if (!this.audioSender) return;
    void this.audioSender.replaceTrack(track).then(() => {
      if (!this.done) void this.applySend();
    }).catch(() => undefined);
  }

  /** CALLER: apply their answer. After this ICE connects the two directly. */
  async accept(answerSdp: string): Promise<void> {
    if (!this.pc || this.done) return;
    // Late or duplicate answers are ignored rather than throwing: the thread poll can legitimately
    // hand us the same row twice, and setRemoteDescription in the wrong state is fatal.
    if (this.pc.signalingState !== "have-local-offer") return;
    await this.setRemote(this.pc, JSON.parse(answerSdp) as RTCSessionDescriptionInit);
    // The encoder plan only becomes settable once the sender has negotiated parameters.
    void this.applySend();
    this.h.onState("connecting");
  }

  /* ── ADAPTING ─────────────────────────────────────────────────────────────────────────────── */

  private startSampling(): void {
    if (this.timer !== null) return;
    this.timer = setInterval(() => { void this.sample(); }, STATS_MS) as unknown as number;
  }

  /**
   * Read the link and, if it has been genuinely bad for long enough, step down the ladder.
   *
   * Loss is measured from `remote-inbound-rtp` — the receiver's own report of what failed to
   * arrive, which is the only honest source for it — and as a DELTA over the interval, because the
   * cumulative counter would keep punishing a call for a lift it went through ten minutes ago.
   */
  private async sample(): Promise<void> {
    const pc = this.pc;
    if (!pc || this.done) return;
    let stats: RTCStatsReport;
    try { stats = await pc.getStats(); } catch { return; }
    if (this.done) return;

    let rtt = 0, avail = 0, availIn = 0, bytes = 0, inBytes = 0, inVideoBytes = 0, inPkts = 0, inLost = 0, sent = 0, lost = 0;
    stats.forEach((raw) => {
      const r = raw as unknown as Record<string, unknown>;
      const type = String(r.type);
      if (type === "outbound-rtp") {
        bytes += num(r.bytesSent);
        sent += num(r.packetsSent);
      } else if (type === "inbound-rtp") {
        inBytes += num(r.bytesReceived);
        if (r.kind === "video" || r.mediaType === "video") inVideoBytes += num(r.bytesReceived);
        inPkts += num(r.packetsReceived);
        inLost += num(r.packetsLost);
      } else if (type === "remote-inbound-rtp") {
        lost += num(r.packetsLost);
        rtt = Math.max(rtt, num(r.roundTripTime) * 1000);
      } else if (type === "candidate-pair" && (r.nominated === true || r.state === "succeeded")) {
        avail = Math.max(avail, num(r.availableOutgoingBitrate) / 1000);
        availIn = Math.max(availIn, num(r.availableIncomingBitrate) / 1000);
        if (rtt === 0) rtt = num(r.currentRoundTripTime) * 1000;
      }
    });

    this.lastIceType = detectIcePathType(stats);
    const at = Date.now();
    const prev = this.prev;
    this.prev = { at, bytes, sent, lost };
    if (!prev || shouldResetStatsAfterSleep(prev.at, at)) {
      this.prevIn = { bytes: inBytes, videoBytes: inVideoBytes, pkts: inPkts, lost: inLost };
      this.prevRtt = rtt;
      return;                                            // one sample (or post-sleep jump) is not a trend
    }
    const secs = Math.max(0.5, (at - prev.at) / 1000);
    const dSent = Math.max(0, sent - prev.sent);
    // packetsLost is allowed to go DOWN (a late packet arrives), and a negative loss rate is not a
    // thing — clamp rather than report a link as impossibly good.
    const dLost = Math.max(0, lost - prev.lost);
    const measured = ((bytes - prev.bytes) * 8) / 1000 / secs;
    // DTX MAKES A SILENT SPEAKER LOOK LIKE A BROKEN LINK. This same file turns Opus discontinuous
    // transmission on, so a member who is listening rather than talking sends almost nothing — and
    // two stray losses out of five packets is 40%, which would shed everyone's video because
    // somebody stopped speaking. Below a floor of packets the sample says nothing and is reported
    // as nothing.
    const seen = dSent + dLost;
    const lossPct = seen >= LOSS_FLOOR ? (dLost / seen) * 100 : 0;
    const kbps = avail > 0 ? avail : measured;
    const prevIn = this.prevIn;
    const receivingVideo = prevIn !== null && inVideoBytes > prevIn.videoBytes;
    const dInPkts = prevIn ? Math.max(0, inPkts - prevIn.pkts) : 0;
    const dInLost = prevIn ? Math.max(0, inLost - prevIn.lost) : 0;
    const inSeen = dInPkts + dInLost;
    const inLossPct = inSeen >= LOSS_FLOOR ? (dInLost / inSeen) * 100 : 0;
    const downKbps = measureDownKbps({
      bytesReceived: inBytes,
      prevBytesReceived: prevIn ? prevIn.bytes : null,
      elapsedSec: secs,
      availInKbps: availIn,
      lossPct: inLossPct,
      rttMs: rtt,
      prevRttMs: this.prevRtt,
    });
    this.prevIn = { bytes: inBytes, videoBytes: inVideoBytes, pkts: inPkts, lost: inLost };
    this.prevRtt = rtt;

    this.lastRtt = rtt; this.lastLoss = lossPct; this.lastKbps = kbps;
    const audioTrack = this.local?.getAudioTracks()[0];
    const rawCapLat = (audioTrack?.getSettings?.() as { latency?: number } | undefined)?.latency;
    const audioLat = computeAudioLatencyMs(stats, { captureLatencySec: rawCapLat, prevJitter: this.prevJitter });
    const nextJitter = readAudioJitterCounters(stats);
    if (nextJitter) this.prevJitter = nextJitter;
    this.lastAudioLatency = audioLat;
    if (audioLat && at - this.lastLatencyLogAt >= 10000) {
      this.lastLatencyLogAt = at;
      console.debug(
        `[artacall] audio latency ${audioLat.totalMs}ms (net=${audioLat.networkMs}ms, jitter=${audioLat.jitterMs}ms, fixed=${audioLat.fixedMs}ms${audioLat.degraded ? ", degraded" : ""})`,
      );
    }
    if (!this.applied) void this.applySend();   // the plan never landed — keep offering it

    // THE BANDWIDTH NUMBER IS ONLY EVIDENCE WHILE THERE IS VIDEO ON THE WIRE. A browser's estimate
    // follows what it is actually sending, so a voice-only call sits at ~40 kbit/s of "available"
    // bandwidth on a perfect fibre link. Judging that would condemn every call that shed its video
    // to stay voice-only forever, which is exactly the bug that makes automatic quality hated.
    // Loss and round trip stay meaningful with no video, so recovery is decided on those.
    const carrying = this.send !== "audio" && !!this.videoSender?.track;
    this.sendData(encodeBwPacket({ upKbps: kbps, downKbps, carryingVideo: receivingVideo || availIn > 0, lossPct, rttMs: rtt }));

    // In the studio the plan is a CEILING (6 Mbit/s) the encoder grows into as the bandwidth
    // estimate ramps up; judging the link against it would call a healthy 3 Mbit/s uplink "short"
    // and shed the guest's picture. Below ~600 kbit/s is where a studio picture stops being one, so
    // it is judged against 1.2 Mbit/s; in between, the encoder itself trades resolution for frames.
    // Intentionally paused/hidden video (tab hidden or peer-paused tile) leaves `videoSender.track`
    // attached with `e.active = false`, so uplink drops to audio-only (~32 kbps); gate bandwidth-
    // deficit and ABR shedding on `sendingVideo` so hiding the tab never sheds video to audio-only.
    const effectiveRole: TileRole = (this.pageHidden && !studioOn) || this.peerVideoPaused || this.peerTileRole === "hidden"
      ? "hidden"
      : this.peerTileRole;
    const sendingVideo = carrying && effectiveRole !== "hidden";
    const plan = sendingVideo && this.send !== "audio"
      ? Call.videoPlan(this.send, this.abr.appliedVideoKbps, effectiveRole).bps / 1000
      : 0;
    const wantKbps = studioOn ? Math.min(plan, 1200) : plan;
    const level = classify(rtt, lossPct, sendingVideo ? kbps : 0, wantKbps);
    this.bad = level >= 2 ? this.bad + 1 : 0;
    this.hurt = level >= 1 ? this.hurt + 1 : 0;
    this.good = level === 0 ? this.good + 1 : 0;

    const top = RUNG[this.ceiling()];
    const now = RUNG[this.send];
    let target = now;
    if (this.bad >= DOWN_SAMPLES) target = 0;                              // the words are at risk
    else if (this.hurt >= STRAIN_SAMPLES && now > 1) target = 1;           // shrink before shedding
    else if (this.good >= this.recoverAt && now < top) target = now + 1;   // earn it back, slowly
    if (target > top) target = top;

    let abrChanged = false;
    const freshPeer = this.peerBw && isPeerBwFresh(this.peerBw.receivedAt, at) ? this.peerBw : null;
    if (effectiveRole !== "hidden") {
      if ((sendingVideo || this.abr.shedActive) && freshPeer) {
        const audioReserveKbps = studioOn
          ? ABR_AUDIO_RESERVE_STUDIO_KBPS
          : ABR_AUDIO_RESERVE_ORDINARY_KBPS;
        const modeKey = this.send === "full" ? "full" : "low";
        const budgetKbps = effectiveVideoBudgetKbps(modeKey, VIDEO_BUDGET[modeKey], mobileHint(), studioOn);
        const maxVideoKbps = perPeerMaxVideoKbps(budgetKbps, Call.live.size);
        const abrRes = computeHarmonicAbr({
          localUpKbps: kbps,
          peerDownKbps: freshPeer.downKbps,
          peerCarryingVideo: freshPeer.carryingVideo,
          audioReserveKbps,
          maxVideoKbps,
        });
        const step = stepAbrState(this.abr, abrRes);
        this.abr = step.state;
        abrChanged = step.changed;
        if (step.state.shedActive && target > 0) target = 0;
      } else if (!freshPeer && (this.abr.appliedVideoKbps !== null || this.abr.shedActive)) {
        this.abr = createAbrState();
        abrChanged = true;
      }
    }

    if (target !== now) {
      if (target < now && this.climbed) {
        // We put this back once and the link took it away again: assume the next recovery is also
        // premature, and make it prove itself for twice as long. This is the anti-flap.
        this.recoverAt = Math.min(this.recoverAt * 2, RECOVER_MAX);
      }
      if (target > now) this.climbed = true;
      this.send = BY_RUNG[target];
      this.bad = this.hurt = this.good = 0;
      if (!this.abr.shedActive && (target === 0 || now === 0)) this.abr = createAbrState();
      await this.applySend();
      Call.retune();
    } else if (abrChanged) {
      await this.applySend();
    }
    this.emit(rtt, lossPct, kbps);
  }

  /** Why the picture is not what the member asked for, in words they can read. Empty when there is
   *  nothing to explain — including when they chose voice themselves. */
  private reason(): string {
    const want = RUNG[this.ceiling()];
    const have = RUNG[this.send];
    if (have >= want) return "";
    if (have === 0) return "Video is off while your connection is weak — the sound comes first";
    return "Your connection is under strain, so the picture is smaller — the sound is unaffected";
  }

  private emit(rtt: number, lossPct: number, kbps: number): void {
    if (this.done || !this.h.onLink) return;
    const lat = this.lastAudioLatency;
    this.h.onLink({
      rttMs: Math.round(rtt),
      lossPct: Math.round(lossPct * 10) / 10,
      kbps: Math.round(kbps),
      sending: this.send,
      videoOn: !!this.videoSender?.track,
      reason: this.reason(),
      iceType: this.lastIceType,
      restarts: this.restartGate.totalRestarts,
      ...(this.setupMs !== null ? { setupMs: this.setupMs } : {}),
      ...(lat ? {
        audioLatencyMs: lat.totalMs,
        audioLatency: { networkMs: lat.networkMs, jitterMs: lat.jitterMs, fixedMs: lat.fixedMs, degraded: lat.degraded },
      } : {}),
    });
  }

  /** Mute/unmute the microphone. Returns the new enabled state. */
  toggleMic(): boolean {
    const t = this.local?.getAudioTracks()[0];
    if (!t) return false;
    t.enabled = !t.enabled;
    return t.enabled;
  }

  /**
   * Swap the outgoing video track — screen sharing or camera flip, without renegotiating.
   *
   * `RTCRtpSender.replaceTrack` changes what is being sent on an ESTABLISHED connection with no new
   * offer/answer, so a share or camera flip starts instantly and cannot fail the way a fresh
   * handshake can. The receiving side sees the picture change and nothing else.
   *
   * While video is shed the new track is REMEMBERED rather than sent: the link is not able to carry
   * a picture, and a screen share is a picture. It goes out by itself the moment video returns.
   */
  replaceVideo(track: MediaStreamTrack): void {
    this.videoTrack = track;
    this.lastVideoParamsKey = "";
    if (this.send === "audio" || !this.videoSender) return;
    void this.videoSender.replaceTrack(track).then(() => {
      if (!this.done) void this.applySend();
    }).catch(() => undefined);
  }

  /** Camera on/off. Returns the new enabled state. */
  toggleCam(): boolean {
    const t = this.local?.getVideoTracks()[0];
    if (!t) return false;
    t.enabled = !t.enabled;
    return t.enabled;
  }

  /**
   * Tear everything down.
   *
   * STOPPING THE TRACKS IS THE LOAD-BEARING PART. Closing the peer connection alone leaves the
   * camera and microphone open — the hardware light stays on after a call the member believes they
   * have left, which is the single worst thing a calling feature can do.
   */
  close(): void {
    if (this.done) return;
    this.done = true;
    if (this.timer !== null) { clearInterval(this.timer); this.timer = null; }
    this.clearLostTimer();
    this.clearNetRestartTimer();
    this.abortGather?.();
    this.abortGather = null;
    netInfo()?.removeEventListener?.("change", this.onNetChange);
    if (typeof document !== "undefined") {
      document.removeEventListener("visibilitychange", this.onVisibilityChange);
    }
    if (typeof window !== "undefined") {
      window.removeEventListener("online", this.onOnline);
    }
    Call.live.delete(this);
    if (this.ownsMedia) this.local?.getTracks().forEach((t) => t.stop());
    this.remote?.getTracks().forEach((t) => t.stop());
    try { this.dc?.close(); } catch { /* already gone */ }
    this.dc = null;
    try { this.pc?.close(); } catch { /* already gone */ }
    this.pc = null;
    this.local = null;
    this.remote = null;
    this.audioSender = null;
    this.videoSender = null;
    this.videoTrack = null;
    this.lastAudioParamsKey = "";
    this.lastVideoParamsKey = "";
    this.peerTileRole = "active";
    this.peerVideoPaused = false;
    this.pageHidden = false;
    this.lastAudioLatency = null;
    this.lastLatencyLogAt = 0;
    this.prevJitter = null;
    this.prevIn = null;
    this.prevRtt = 0;
    this.peerBw = null;
    this.abr = createAbrState();
    this.h.onLocal(null);
    this.h.onRemote(null);
    this.h.onState("ended");
    // One fewer uplink to divide the budget between: everybody still talking gets their share back.
    Call.rebalance();
  }
}

/** A call session id: distinguishes this call from an earlier one in the same conversation, so
 *  signalling left over from a call that already ended is ignored instead of half-reviving it. */
export function newCallSid(): string {
  const b = crypto.getRandomValues(new Uint8Array(8));
  return [...b].map((x) => x.toString(16).padStart(2, "0")).join("");
}

/** True when this browser can place a call at all — WebRTC plus a camera/mic API, over HTTPS. */
export function callSupported(): boolean {
  return typeof RTCPeerConnection !== "undefined"
    && typeof navigator !== "undefined"
    && !!navigator.mediaDevices?.getUserMedia;
}

/** Why getUserMedia refused, in words a member can act on. */
export function mediaErrorMessage(e: unknown): string {
  const name = (e as { name?: string })?.name || "";
  if (name === "NotAllowedError") return "Your browser blocked the camera and microphone. Allow them for artaquest.com and try again.";
  if (name === "NotFoundError") return "No camera or microphone found on this device.";
  if (name === "NotReadableError") return "Your camera or microphone is already in use by another app.";
  return "Couldn’t start your camera and microphone.";
}
