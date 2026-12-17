/**
 * ArtaCast Live — the host's browser → the relay → YouTube.
 *
 * YouTube Live ingests RTMP(S), HLS or DASH; a browser can speak none of them. So the host's
 * browser does what it already does for the recording — draws the composed interview on a canvas
 * and mixes every voice — and hands that to MediaRecorder as WebM, sending each chunk over a
 * WebSocket to the ArtaCast relay (tools/artacast-live-relay), which re-encodes it with ffmpeg
 * and pushes RTMPS to the broadcast's ingest address.
 *
 * THE STREAM KEY NEVER REACHES THE BROWSER. The server hands the browser a TICKET: the ingest URL
 * sealed with AES-256-GCM under a secret only the server and the relay hold (CastLive::seal). The
 * browser forwards it as the first message; the relay opens it.
 *
 * Protocol (one WebSocket per go-live / reconnect):
 *   → text  {"t":"hello","ticket":"…","mime":"video/webm;codecs=vp8,opus","expected_speaker_uids":[…]}
 *   ← text  {"t":"ready"}                   relay opened the ticket and started ffmpeg
 *   → text  {"t":"speakers","expected_speaker_uids":[…]}  mid-stream participant updates
 *   → binary WebM chunks, strictly in FIFO order, every CHUNK_MS
 *   ← text  {"t":"stats","kbps":…,"s":…}    now and then
 *   ← text  {"t":"error","message":"…"}     then the relay closes
 *   → close (code 1000) = End live
 */

import { emitRelayTranscript, type RelayTranscriptMsg } from "./relay-transcript-bus.ts";

export type { RelayTranscriptMsg };

export type LivePhase = "idle" | "connecting" | "reconnecting" | "streaming" | "stopping" | "error";
export type LiveStatus = {
  phase: LivePhase;
  note: string;
  kbps: number;
  seconds: number;
  sentBytes: number;
  postproc?: string;
  reconnectAttempt?: number;
};

export interface LiveWebSocketLike {
  readyState: number;
  bufferedAmount: number;
  binaryType: string;
  onopen: (() => void) | null;
  onmessage: ((ev: { data: unknown }) => void) | null;
  onerror: (() => void) | null;
  onclose: ((ev: { code?: number; reason?: string }) => void) | null;
  send(data: string | ArrayBuffer | ArrayBufferView): void;
  close(code?: number, reason?: string): void;
}

export interface LiveRecorderChunkLike {
  size: number;
  arrayBuffer(): Promise<ArrayBuffer>;
}

export interface LiveRecorderLike {
  state: string;
  ondataavailable: ((ev: { data?: LiveRecorderChunkLike | null }) => void) | null;
  onerror: (() => void) | null;
  onstop: (() => void) | null;
  start(timeslice?: number): void;
  stop(): void;
}

export interface LiveSenderDeps {
  createSocket?: (url: string) => LiveWebSocketLike;
  createRecorder?: (stream: MediaStream, opts: MediaRecorderOptions) => LiveRecorderLike;
  pickMime?: () => string | null;
  handshakeTimeoutMs?: number;
  stopFlushTimeoutMs?: number;
  now?: () => number;
  setTimeoutFn?: (fn: () => void, ms: number) => number;
  clearTimeoutFn?: (id: number) => void;
  setIntervalFn?: (fn: () => void, ms: number) => number;
  clearIntervalFn?: (id: number) => void;
}

export interface LiveStartOptions {
  expectedSpeakerUids?: number[];
  ticketIssuedAt?: number;
  ticketMaxAgeMs?: number;
  refreshTicket?: () => Promise<{ url: string; ticket: string }>;
  autoReconnect?: boolean;
  maxReconnectAttempts?: number;
  reconnectBaseMs?: number;
  reconnectMaxMs?: number;
}

export interface LivePanelControls {
  isLive: boolean;
  sendingNow: boolean;
  connecting: boolean;
  reconnecting: boolean;
  showPrivacy: boolean;
  showStartButton: boolean;
  startLabel: string;
  startDisabled: boolean;
  showEndButton: boolean;
}

export interface AudioTrackLike {
  id: string;
  readyState: string;
}

export interface AudioStreamLike {
  getAudioTracks(): AudioTrackLike[];
}

export interface AudioNodeLike {
  connect(dest: AudioNodeLike): unknown;
  disconnect(): void;
}

export interface AudioContextLike {
  createMediaStreamSource(stream: MediaStream): AudioNodeLike;
}

const WS_OPEN = 1;
const CHUNK_MS = 250;
/** Browser → relay. High enough that the relay's 10 Mbit/s 1080p30 H.264 for YouTube is not
 *  re-encoding mush, low enough to sit beside the ~6 Mbit/s interview call on a home uplink. */
const VIDEO_BPS = 8_000_000;
const AUDIO_BPS = 256_000;
/** If the socket's send buffer grows past this, the uplink is too slow for the picture: say so. */
const BACKLOG_WARN = 8 * 1024 * 1024;
/** CastLive::TICKET_TTL_S is 6 hours; refresh proactively after 5 hours on auto-reconnect. */
export const DEFAULT_TICKET_MAX_AGE_MS = 5 * 3600 * 1000;
export const DEFAULT_MAX_RECONNECT_ATTEMPTS = 5;
export const DEFAULT_RECONNECT_BASE_MS = 1000;
export const DEFAULT_RECONNECT_MAX_MS = 16_000;

export function normalizeSpeakerUids(uids: Iterable<number> | null | undefined): number[] {
  if (!uids) return [];
  const seen = new Set<number>();
  for (const raw of uids) {
    const n = Number(raw);
    if (Number.isFinite(n) && n > 0) seen.add(Math.trunc(n));
  }
  return Array.from(seen).sort((a, b) => a - b);
}

function sameSpeakerUids(a: number[], b: number[]): boolean {
  if (a.length !== b.length) return false;
  for (let i = 0; i < a.length; i += 1) {
    if (a[i] !== b[i]) return false;
  }
  return true;
}

export function getLivePanelControls(params: {
  ytState: string;
  sendPhase: LivePhase;
  busy: "" | "start" | "stop";
  connected: boolean;
}): LivePanelControls {
  const { ytState, sendPhase, busy, connected } = params;
  const isLive = ytState === "live";
  const sendingNow = sendPhase === "streaming";
  const connecting = sendPhase === "connecting";
  const reconnecting = sendPhase === "reconnecting";
  const isReconnectState = (isLive || ytState === "starting") && !sendingNow;
  const showPrivacy = !isLive && ytState !== "complete";
  const showStartButton = ytState !== "complete" && (!isLive || !sendingNow);
  const startLabel = isReconnectState
    ? (busy === "start" ? "Reconnecting…" : "Reconnect stream")
    : (busy === "start" ? "Starting…" : ytState === "starting" ? "Restart" : "Go live");
  const startDisabled = busy === "start"
    || busy === "stop"
    || sendingNow
    || connecting
    || (!connected && ytState !== "");
  const showEndButton = isLive || ytState === "starting" || sendingNow || connecting || reconnecting;

  return {
    isLive,
    sendingNow,
    connecting,
    reconnecting,
    showPrivacy,
    showStartButton,
    startLabel,
    startDisabled,
    showEndButton,
  };
}

/**
 * Synchronize a WebAudio mix map (`trackId -> MediaStreamAudioSourceNode`) against the current
 * active MediaStreams: disconnect & prune nodes whose tracks are missing or ended, and connect
 * any newly arrived live tracks without double-mixing existing ones.
 */
export function syncAudioMix(
  ctx: AudioContextLike,
  dest: AudioNodeLike,
  streams: Array<AudioStreamLike | null | undefined>,
  mixed: Map<string, AudioNodeLike>,
  wrapTrack: (track: AudioTrackLike) => MediaStream = (track) => new MediaStream([track as unknown as MediaStreamTrack]),
): void {
  const liveTracks = new Map<string, AudioTrackLike>();
  for (const s of streams) {
    if (!s) continue;
    for (const tr of s.getAudioTracks()) {
      if (tr.readyState === "ended") continue;
      if (!liveTracks.has(tr.id)) liveTracks.set(tr.id, tr);
    }
  }
  for (const [id, node] of Array.from(mixed.entries())) {
    if (!liveTracks.has(id)) {
      try { node.disconnect(); } catch { /* already disconnected */ }
      mixed.delete(id);
    }
  }
  for (const [id, tr] of liveTracks.entries()) {
    if (mixed.has(id)) continue;
    try {
      const node = ctx.createMediaStreamSource(wrapTrack(tr));
      node.connect(dest);
      mixed.set(id, node);
    } catch { /* not live */ }
  }
}

export function clearAudioMix(mixed: Map<string, AudioNodeLike>): void {
  for (const node of mixed.values()) {
    try { node.disconnect(); } catch { /* already disconnected */ }
  }
  mixed.clear();
}

export function pickLiveType(): string | null {
  const MR = (globalThis as unknown as { MediaRecorder?: { isTypeSupported?: (t: string) => boolean } }).MediaRecorder;
  if (!MR?.isTypeSupported) return null;
  // H.264 first: hardware-encoded on most laptops, which matters on a machine that is also running
  // the call, the composite and the local recording. VP8 next, VP9 (heavy in software) after.
  for (const t of ["video/webm;codecs=h264,opus", "video/x-matroska;codecs=avc1,opus", "video/webm;codecs=vp8,opus", "video/webm;codecs=vp9,opus", "video/webm"]) {
    try { if (MR.isTypeSupported(t)) return t; } catch { /* next */ }
  }
  return null;
}

export class LiveSender {
  private ws: LiveWebSocketLike | null = null;
  private mr: LiveRecorderLike | null = null;
  private started = 0;
  private sent = 0;
  private timer: number | null = null;
  private reconnectTimer: number | null = null;
  private sendChain: Promise<void> = Promise.resolve();
  private sessionGen = 0;
  private flushingGen: number | null = null;
  private hasStreamed = false;
  private reconnectAttempt = 0;
  private forceRefreshTicket = false;
  private activeStream: MediaStream | null = null;
  private activeMime = "";
  private activeRelayUrl = "";
  private activeTicket = "";
  private ticketIssuedAt = 0;
  private ticketMaxAgeMs = DEFAULT_TICKET_MAX_AGE_MS;
  private refreshTicket?: () => Promise<{ url: string; ticket: string }>;
  private autoReconnect = true;
  private maxReconnectAttempts = DEFAULT_MAX_RECONNECT_ATTEMPTS;
  private reconnectBaseMs = DEFAULT_RECONNECT_BASE_MS;
  private reconnectMaxMs = DEFAULT_RECONNECT_MAX_MS;
  private expectedSpeakerUids: number[] = [];
  private lastSentSpeakerUids: number[] = [];
  private status: LiveStatus = { phase: "idle", note: "", kbps: 0, seconds: 0, sentBytes: 0 };
  private onStatus: (s: LiveStatus) => void;
  private onTranscript?: (ev: RelayTranscriptMsg) => void;
  private deps: Required<LiveSenderDeps>;

  constructor(
    onStatus: (s: LiveStatus) => void,
    onTranscript?: (ev: RelayTranscriptMsg) => void,
    deps: LiveSenderDeps = {},
  ) {
    this.onStatus = onStatus;
    this.onTranscript = onTranscript;
    this.deps = {
      createSocket: deps.createSocket ?? ((url) => new WebSocket(url) as unknown as LiveWebSocketLike),
      createRecorder: deps.createRecorder ?? ((stream, opts) => new MediaRecorder(stream, opts) as unknown as LiveRecorderLike),
      pickMime: deps.pickMime ?? pickLiveType,
      handshakeTimeoutMs: deps.handshakeTimeoutMs ?? 15_000,
      stopFlushTimeoutMs: deps.stopFlushTimeoutMs ?? 1_500,
      now: deps.now ?? (() => Date.now()),
      setTimeoutFn: deps.setTimeoutFn ?? ((fn, ms) => globalThis.setTimeout(fn, ms) as unknown as number),
      clearTimeoutFn: deps.clearTimeoutFn ?? ((id) => globalThis.clearTimeout(id)),
      setIntervalFn: deps.setIntervalFn ?? ((fn, ms) => globalThis.setInterval(fn, ms) as unknown as number),
      clearIntervalFn: deps.clearIntervalFn ?? ((id) => globalThis.clearInterval(id)),
    };
  }

  private set(p: Partial<LiveStatus>) {
    this.status = { ...this.status, ...p };
    this.onStatus(this.status);
  }

  get phase(): LivePhase { return this.status.phase; }

  /** Update expected speaker UIDs for hello and live mid-stream `{"t":"speakers"}` messages. */
  setExpectedSpeakers(uids: Iterable<number>): boolean {
    const normalized = normalizeSpeakerUids(uids);
    this.expectedSpeakerUids = normalized;
    const ws = this.ws;
    if (!ws || ws.readyState !== WS_OPEN || this.status.phase !== "streaming") return false;
    if (sameSpeakerUids(normalized, this.lastSentSpeakerUids)) return false;
    try {
      ws.send(JSON.stringify({ t: "speakers", expected_speaker_uids: normalized }));
      this.lastSentSpeakerUids = normalized;
      return true;
    } catch {
      return false;
    }
  }

  /** Start sending `stream` (one video + one audio track) to the relay. Resolves once the relay
   *  has accepted the ticket and the first chunk is on its way; rejects with a sentence. */
  start(stream: MediaStream, relayUrl: string, ticket: string, opts: LiveStartOptions = {}): Promise<void> {
    const mime = this.deps.pickMime();
    if (!mime) return Promise.reject(new Error("This browser cannot stream. Use Chrome or Edge on a laptop."));
    if (!/^wss:\/\//i.test(relayUrl)) return Promise.reject(new Error("The relay address must be wss://."));

    this.cancelReconnect();
    this.flushingGen = null;
    this.sessionGen += 1;
    const gen = this.sessionGen;
    this.teardownTransport();

    this.activeStream = stream;
    this.activeMime = mime;
    this.activeRelayUrl = relayUrl;
    this.activeTicket = ticket;
    this.ticketIssuedAt = opts.ticketIssuedAt ?? this.deps.now();
    this.ticketMaxAgeMs = opts.ticketMaxAgeMs ?? DEFAULT_TICKET_MAX_AGE_MS;
    this.refreshTicket = opts.refreshTicket;
    this.autoReconnect = opts.autoReconnect ?? true;
    this.maxReconnectAttempts = Math.max(0, opts.maxReconnectAttempts ?? DEFAULT_MAX_RECONNECT_ATTEMPTS);
    this.reconnectBaseMs = Math.max(10, opts.reconnectBaseMs ?? DEFAULT_RECONNECT_BASE_MS);
    this.reconnectMaxMs = Math.max(this.reconnectBaseMs, opts.reconnectMaxMs ?? DEFAULT_RECONNECT_MAX_MS);
    this.hasStreamed = false;
    this.reconnectAttempt = 0;
    this.forceRefreshTicket = false;
    this.started = 0;
    this.sent = 0;
    if (opts.expectedSpeakerUids !== undefined) {
      this.expectedSpeakerUids = normalizeSpeakerUids(opts.expectedSpeakerUids);
    }

    this.set({ phase: "connecting", note: "Connecting to the relay…", kbps: 0, seconds: 0, sentBytes: 0, reconnectAttempt: 0 });
    return this.openConnection(gen, false);
  }

  private openConnection(gen: number, isReconnect: boolean): Promise<void> {
    return new Promise<void>((resolve, reject) => {
      if (gen !== this.sessionGen || !this.activeStream) {
        resolve();
        return;
      }
      const stream = this.activeStream;
      const mime = this.activeMime;
      const relayUrl = this.activeRelayUrl;
      const ticket = this.activeTicket;
      let settled = false;
      let handledDrop = false;

      const fail = (msg: string, allowReconnect: boolean) => {
        if (handledDrop) return;
        handledDrop = true;
        if (gen !== this.sessionGen) {
          if (!settled) { settled = true; resolve(); }
          return;
        }
        this.teardownTransport();
        if (allowReconnect && this.hasStreamed && this.autoReconnect && this.reconnectAttempt < this.maxReconnectAttempts) {
          if (!settled) { settled = true; resolve(); }
          this.scheduleReconnect(gen, msg);
          return;
        }
        this.set({ phase: "error", note: msg });
        if (!settled) { settled = true; reject(new Error(msg)); }
      };

      let ws: LiveWebSocketLike;
      try {
        ws = this.deps.createSocket(relayUrl);
      } catch {
        fail("Couldn’t reach the relay.", isReconnect);
        return;
      }
      ws.binaryType = "arraybuffer";
      this.ws = ws;
      this.sendChain = Promise.resolve();
      this.lastSentSpeakerUids = [];

      const giveUp = this.deps.setTimeoutFn(
        () => fail("The relay did not answer within 15 seconds.", isReconnect),
        this.deps.handshakeTimeoutMs,
      );

      ws.onopen = () => {
        if (this.ws !== ws || gen !== this.sessionGen) return;
        const helloPayload: Record<string, unknown> = { t: "hello", ticket, mime };
        if (this.expectedSpeakerUids.length > 0) {
          helloPayload.expected_speaker_uids = this.expectedSpeakerUids;
        }
        try {
          ws.send(JSON.stringify(helloPayload));
          this.lastSentSpeakerUids = [...this.expectedSpeakerUids];
        } catch {
          this.deps.clearTimeoutFn(giveUp);
          fail("The connection to the relay failed.", isReconnect);
        }
      };

      ws.onmessage = (ev) => {
        if (this.ws !== ws || gen !== this.sessionGen || typeof ev.data !== "string") return;
        let m: { t?: string; message?: string; kbps?: number; postproc?: string; text?: string; final?: boolean; start_s?: number; end_s?: number; wpm?: number; wpm_avg?: number };
        try { m = JSON.parse(ev.data); } catch { return; }
        if (m.t === "ready") {
          this.deps.clearTimeoutFn(giveUp);
          try {
            this.record(stream, mime, ws, gen);
          } catch (e) {
            fail(`Couldn’t start the encoder: ${(e as Error)?.message || "unknown error"}`, false);
            return;
          }
          this.hasStreamed = true;
          this.reconnectAttempt = 0;
          this.forceRefreshTicket = false;
          this.set({ phase: "streaming", note: "Sending the picture to YouTube…", postproc: m.postproc, reconnectAttempt: 0 });
          if (this.expectedSpeakerUids.length > 0 && !sameSpeakerUids(this.expectedSpeakerUids, this.lastSentSpeakerUids)) {
            this.setExpectedSpeakers(this.expectedSpeakerUids);
          }
          if (!settled) { settled = true; resolve(); }
        } else if (m.t === "stats") {
          this.set({ kbps: Math.round(Number(m.kbps) || 0), ...(m.postproc ? { postproc: m.postproc } : {}) });
        } else if (m.t === "transcript" && typeof m.text === "string") {
          const pkt: RelayTranscriptMsg = {
            t: "transcript",
            text: m.text,
            final: !!m.final,
            start_s: m.start_s,
            end_s: m.end_s,
            wpm: m.wpm,
            wpm_avg: m.wpm_avg,
          };
          emitRelayTranscript(pkt);
          this.onTranscript?.(pkt);
        } else if (m.t === "error") {
          this.deps.clearTimeoutFn(giveUp);
          const msg = m.message || "The relay stopped.";
          if (/ticket|expired/i.test(msg)) this.forceRefreshTicket = true;
          fail(msg, this.hasStreamed);
        }
      };

      ws.onerror = () => {
        this.deps.clearTimeoutFn(giveUp);
        if (this.ws !== ws || gen !== this.sessionGen) return;
        if (this.status.phase !== "stopping") {
          fail("The connection to the relay failed.", this.hasStreamed || isReconnect);
        }
      };

      ws.onclose = (ev) => {
        this.deps.clearTimeoutFn(giveUp);
        if (this.ws !== ws || gen !== this.sessionGen) return;
        if (this.status.phase === "stopping" || this.status.phase === "idle") {
          this.teardownTransport();
          this.set({ phase: "idle", note: "", reconnectAttempt: 0 });
          if (!settled) { settled = true; resolve(); }
          return;
        }
        const replaced = ev.reason === "replaced";
        const msg = ev.reason ? `The relay closed: ${ev.reason}` : "The connection to the relay closed.";
        fail(msg, !replaced && (this.hasStreamed || isReconnect));
      };
    });
  }

  private scheduleReconnect(gen: number, lastError: string) {
    if (gen !== this.sessionGen) return;
    this.reconnectAttempt += 1;
    const attempt = this.reconnectAttempt;
    const delayMs = Math.min(this.reconnectMaxMs, this.reconnectBaseMs * Math.pow(2, attempt - 1));
    this.set({
      phase: "reconnecting",
      note: `${lastError} Reconnecting (${attempt}/${this.maxReconnectAttempts})…`,
      reconnectAttempt: attempt,
    });

    this.cancelReconnect();
    this.reconnectTimer = this.deps.setTimeoutFn(() => {
      this.reconnectTimer = null;
      if (gen !== this.sessionGen) return;
      void this.runReconnectAttempt(gen);
    }, delayMs);
  }

  private async runReconnectAttempt(gen: number): Promise<void> {
    if (gen !== this.sessionGen || !this.activeStream) return;
    const ticketAge = this.deps.now() - this.ticketIssuedAt;
    const needsFreshTicket = this.forceRefreshTicket || ticketAge >= this.ticketMaxAgeMs;
    if (needsFreshTicket && this.refreshTicket) {
      try {
        const fresh = await this.refreshTicket();
        if (gen !== this.sessionGen) return;
        if (!/^wss:\/\//i.test(fresh.url) || !fresh.ticket) {
          throw new Error("The relay ticket could not be refreshed.");
        }
        this.activeRelayUrl = fresh.url;
        this.activeTicket = fresh.ticket;
        this.ticketIssuedAt = this.deps.now();
        this.forceRefreshTicket = false;
      } catch (e) {
        if (gen !== this.sessionGen) return;
        const msg = e instanceof Error && e.message ? e.message : "Couldn’t refresh the relay ticket.";
        if (this.reconnectAttempt < this.maxReconnectAttempts) {
          this.scheduleReconnect(gen, msg);
        } else {
          this.set({ phase: "error", note: `${msg} Press Reconnect stream to try again.` });
        }
        return;
      }
    }
    try {
      await this.openConnection(gen, true);
    } catch {
      // openConnection already transitioned phase to error when attempts were exhausted.
    }
  }

  private record(stream: MediaStream, mime: string, ws: LiveWebSocketLike, gen: number) {
    const mr = this.deps.createRecorder(stream, {
      mimeType: mime,
      videoBitsPerSecond: VIDEO_BPS,
      audioBitsPerSecond: AUDIO_BPS,
    });
    this.mr = mr;
    if (!this.started) this.started = this.deps.now();
    this.sendChain = Promise.resolve();

    mr.ondataavailable = (ev) => {
      const chunk = ev.data;
      if (!chunk || !chunk.size) return;
      if (this.ws !== ws || ws.readyState !== WS_OPEN || (gen !== this.sessionGen && gen !== this.flushingGen)) return;
      const bufPromise = chunk.arrayBuffer().then(
        (buf) => ({ ok: true as const, buf }),
        () => ({ ok: false as const, buf: null }),
      );
      this.sendChain = this.sendChain.then(async () => {
        const res = await bufPromise;
        if (!res.ok || !res.buf) return;
        if (this.ws !== ws || ws.readyState !== WS_OPEN || (gen !== this.sessionGen && gen !== this.flushingGen)) return;
        try {
          ws.send(res.buf);
          this.sent += res.buf.byteLength;
          if (ws.bufferedAmount > BACKLOG_WARN) {
            this.set({ note: "Your upload is slower than the picture — close other tabs or move closer to the router." });
          }
        } catch {
          /* socket closed mid-send; ws.onclose / ws.onerror handles recovery */
        }
      });
    };

    mr.onerror = () => {
      if (this.mr !== mr || gen !== this.sessionGen || this.status.phase === "stopping") return;
      this.teardownTransport();
      if (this.hasStreamed && this.autoReconnect && this.reconnectAttempt < this.maxReconnectAttempts) {
        this.scheduleReconnect(gen, "The encoder stopped with an error.");
        return;
      }
      this.set({ phase: "error", note: "The encoder stopped with an error." });
    };

    mr.start(CHUNK_MS);
    this.timer = this.deps.setIntervalFn(() => {
      const s = Math.round((this.deps.now() - this.started) / 1000);
      this.set({ seconds: s, sentBytes: this.sent });
    }, 1000);
  }

  /** End live: stop the encoder, flush any in-flight FIFO chunk reads, close the socket cleanly. */
  stop(quiet = false): Promise<void> {
    this.cancelReconnect();
    const prevGen = this.sessionGen;
    this.sessionGen += 1;
    const ws = this.ws;
    const mr = this.mr;
    this.activeStream = null;

    if (!ws && !mr) {
      this.flushingGen = null;
      if (!quiet) this.set({ phase: "idle", note: "", reconnectAttempt: 0 });
      return Promise.resolve();
    }

    this.flushingGen = prevGen;
    if (quiet) {
      this.status.phase = "stopping";
    } else {
      this.set({ phase: "stopping", note: "Stopping…", reconnectAttempt: 0 });
    }
    if (this.timer !== null) {
      this.deps.clearIntervalFn(this.timer);
      this.timer = null;
    }
    this.mr = null;

    const flushAndClose = async () => {
      await new Promise<void>((resolve) => {
        let done = false;
        const finish = () => {
          if (done) return;
          done = true;
          this.deps.clearTimeoutFn(guard);
          resolve();
        };
        const guard = this.deps.setTimeoutFn(finish, this.deps.stopFlushTimeoutMs);
        void this.sendChain.then(finish, finish);
      });
      if (this.flushingGen === prevGen) this.flushingGen = null;
      if (this.ws === ws) this.ws = null;
      try { ws?.close(1000, "end"); } catch { /* gone */ }
      if (!quiet && this.status.phase === "stopping") {
        this.set({ phase: "idle", note: "", reconnectAttempt: 0 });
      }
    };

    if (mr && mr.state !== "inactive") {
      return new Promise<void>((resolve) => {
        let finished = false;
        const complete = () => {
          if (finished) return;
          finished = true;
          this.deps.clearTimeoutFn(stopGuard);
          void flushAndClose().then(resolve);
        };
        const stopGuard = this.deps.setTimeoutFn(complete, this.deps.stopFlushTimeoutMs);
        mr.onstop = complete;
        try { mr.stop(); } catch { complete(); }
      });
    }

    return flushAndClose();
  }

  private cancelReconnect() {
    if (this.reconnectTimer !== null) {
      this.deps.clearTimeoutFn(this.reconnectTimer);
      this.reconnectTimer = null;
    }
  }

  private teardownTransport() {
    this.flushingGen = null;
    if (this.timer !== null) {
      this.deps.clearIntervalFn(this.timer);
      this.timer = null;
    }
    const mr = this.mr;
    this.mr = null;
    if (mr) {
      mr.ondataavailable = null;
      mr.onerror = null;
      mr.onstop = null;
      if (mr.state !== "inactive") {
        try { mr.stop(); } catch { /* fine */ }
      }
    }
    const ws = this.ws;
    this.ws = null;
    if (ws && ws.readyState <= WS_OPEN) {
      try { ws.close(); } catch { /* fine */ }
    }
  }
}
