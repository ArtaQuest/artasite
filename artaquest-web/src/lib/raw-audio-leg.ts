/**
 * Channel 2 client raw-audio leg controller (Phase 2a):
 *   - Captures a SEPARATE microphone track (`echoCancellation: true, noiseSuppression: false,
 *     autoGainControl: false` in `"aec"` mode; all processing off in `"none"` mode) via `getRawLegMode()`.
 *   - Probes `POST artacast/live/audio-ticket { id }` only during a live Go-live episode when
 *     `isRawAudioEnabled()` is true. 403 `cast_raw_audio_disabled` stays completely silent;
 *     409 `cast_not_live` waits without surfacing consent or opening a mic.
 *   - Displays a consent notice before opening the raw mic or streaming; declining leaves the
 *     P2P call untouched.
 *   - Encodes with WebCodecs `AudioEncoder` (Opus 48 kHz mono, 20 ms) or falls back to
 *     `MediaRecorder` (`audio/webm;codecs=opus`), disabling Channel 2 if neither is supported.
 *   - Reconnects with bounded exponential backoff and a FRESH ticket on every attempt.
 *   - Never blocks or degrades the 1:1 P2P call.
 */

import { getRawLegMode, type RawLegMode, type TrackControlLike } from "./edge-audio.ts";
import {
  isRawAudioEnabled,
  WssRawAudioSender,
  type RawLegSender,
  type WebSocketLike,
} from "./raw-audio-sender.ts";

export const RAW_AUDIO_SAMPLE_RATE = 48000;
export const RAW_RECONNECT_MAX_ATTEMPTS = 5;
export const RAW_RECONNECT_BASE_MS = 1000;
export const RAW_RECONNECT_MAX_MS = 16000;
export const RAW_NOT_LIVE_MAX_RETRIES = 3;
export const RAW_TICKET_STALE_MS = 60_000;

export const RAW_AUDIO_CONSENT_COPY = {
  title: "Studio voice enhancement is available for this live show",
  body: "Send unprocessed microphone audio to the ArtaCast live server for studio voice enhancement. It is sent only while this live show is on air and is not stored beyond the show.",
  allowLabel: "Allow studio audio",
  declineLabel: "Decline",
} as const;

export type RawLegState =
  | "idle"
  | "probing"
  | "awaiting-consent"
  | "declined"
  | "connecting"
  | "streaming"
  | "reconnecting"
  | "disabled"
  | "unsupported"
  | "stopped";

export interface RawAudioTicket {
  url: string;
  ticket: string;
  role?: "host" | "guest";
  expires_at?: number;
}

export type RawAudioTicketResult =
  | { ok: true; ticket: RawAudioTicket }
  | {
      ok: false;
      kind: "disabled" | "not_live" | "forbidden" | "unconfigured" | "error";
      status?: number;
      code?: string;
      message?: string;
    };

export interface RawAudioEncoder {
  readonly codec: "opus" | "webm-opus";
  start(
    onFrame: (payload: Uint8Array, sampleOffset: number) => void,
    onError: (err: Error) => void,
  ): Promise<void>;
  stop(): Promise<void>;
}

export interface MediaStreamLike {
  getAudioTracks(): TrackControlLike[];
}

export interface RawAudioLegDeps {
  isEnabled?: () => boolean;
  getRawLegMode?: () => RawLegMode;
  fetchTicket?: (episodeId: number) => Promise<RawAudioTicketResult>;
  getUserMedia?: (constraints: MediaStreamConstraints) => Promise<MediaStreamLike>;
  selectEncoder?: (track: TrackControlLike) => Promise<RawAudioEncoder | null>;
  createSender?: (hooks: {
    onClose: (ev: { code?: number; reason?: string; byUser: boolean }) => void;
    onError: (err: Error) => void;
  }) => RawLegSender;
  createSocket?: (url: string) => WebSocketLike;
  scheduleTimer?: (fn: () => void, ms: number) => ReturnType<typeof setTimeout>;
  cancelTimer?: (id: ReturnType<typeof setTimeout>) => void;
  now?: () => number;
  maxReconnectAttempts?: number;
  reconnectBaseMs?: number;
  reconnectMaxMs?: number;
  maxNotLiveRetries?: number;
}

export interface RawAudioLegOptions {
  episodeId: number;
  deviceId?: string;
  muted?: boolean;
  onStateChange?: (state: RawLegState) => void;
  deps?: RawAudioLegDeps;
}

/**
 * Capture constraints for the separate Channel 2 raw microphone track.
 * Uses `getRawLegMode()` (default `"aec"`):
 *   - `"aec"`: echoCancellation ON, noiseSuppression OFF, autoGainControl OFF.
 *   - `"none"`: all browser APM processing OFF (headphone-only mode).
 */
export function rawMicConstraints(mode?: RawLegMode, deviceId?: string): MediaTrackConstraints {
  const resolved: RawLegMode = mode ?? getRawLegMode();
  const c: Record<string, unknown> = {
    echoCancellation: resolved === "aec",
    noiseSuppression: false,
    autoGainControl: false,
    channelCount: { ideal: 1 },
    sampleRate: { ideal: RAW_AUDIO_SAMPLE_RATE },
  };
  if (deviceId) {
    c.deviceId = { ideal: deviceId };
  }
  return c as MediaTrackConstraints;
}

export async function openRawLegTrack(opts: {
  mode?: RawLegMode;
  deviceId?: string;
  getUserMedia?: (constraints: MediaStreamConstraints) => Promise<MediaStreamLike>;
} = {}): Promise<TrackControlLike> {
  const gum = opts.getUserMedia ?? ((c: MediaStreamConstraints) => navigator.mediaDevices.getUserMedia(c) as unknown as Promise<MediaStreamLike>);
  let stream: MediaStreamLike;
  try {
    stream = await gum({ audio: rawMicConstraints(opts.mode, opts.deviceId), video: false });
  } catch (err) {
    if (!opts.deviceId) throw err;
    stream = await gum({ audio: rawMicConstraints(opts.mode), video: false });
  }
  const track = stream.getAudioTracks()[0];
  if (!track) throw new Error("raw-leg-no-audio-track");
  return track;
}

export function computeReconnectDelayMs(
  attempt: number,
  baseMs = RAW_RECONNECT_BASE_MS,
  maxMs = RAW_RECONNECT_MAX_MS,
): number {
  const exp = Math.max(0, attempt - 1);
  return Math.min(maxMs, baseMs * Math.pow(2, exp));
}

export function isUnrecoverableHelloError(err: unknown): boolean {
  const msg = (err instanceof Error ? err.message : String(err || "")).toLowerCase();
  return (
    msg.includes("disabled")
    || msg.includes("unsupported")
    || msg.includes("codec")
    || msg.includes("max-speakers-reached")
    || msg.includes("wrong-ticket-kind")
    || msg.includes("invalid-role")
  );
}

interface FetchLikeResponse {
  ok: boolean;
  status: number;
  json(): Promise<unknown>;
}

type FetchLike = (url: string, init: {
  method: string;
  credentials: RequestCredentials;
  headers: Record<string, string>;
  body: string;
}) => Promise<FetchLikeResponse>;

function resolveRestConfig(): { roots: string[]; nonce: string } {
  const g = globalThis as unknown as {
    wpApiSettings?: { root?: string; nonce?: string };
    AQUEST?: { rest?: string; api?: string; nonce?: string };
    ARTA?: { rest?: string; nonce?: string };
    document?: { querySelector?: (sel: string) => { getAttribute?: (a: string) => string | null } | null };
  };
  const nonce =
    g.wpApiSettings?.nonce
    || g.AQUEST?.nonce
    || g.ARTA?.nonce
    || g.document?.querySelector?.('meta[name="aq-rest-nonce"]')?.getAttribute?.("content")
    || "";
  const explicit = g.AQUEST?.rest || g.AQUEST?.api || g.ARTA?.rest || "";
  if (explicit) {
    return { roots: [explicit.replace(/\/+$/, "")], nonce };
  }
  const wpRoot = (g.wpApiSettings?.root || "/wp-json/").replace(/\/+$/, "");
  return {
    roots: [`${wpRoot}/aquest/v1`, `${wpRoot}/aq/v1`],
    nonce,
  };
}

export async function fetchRawAudioTicket(
  episodeId: number,
  deps: { fetchFn?: FetchLike; endpointUrl?: string; nonce?: string } = {},
): Promise<RawAudioTicketResult> {
  const fetchFn: FetchLike | undefined =
    deps.fetchFn ?? (typeof fetch === "function" ? (fetch as unknown as FetchLike) : undefined);
  if (!fetchFn) {
    return { ok: false, kind: "error", message: "fetch-unavailable" };
  }

  const cfg = resolveRestConfig();
  const urls = deps.endpointUrl
    ? [deps.endpointUrl]
    : cfg.roots.map((r) => `${r}/artacast/live/audio-ticket`);
  const nonce = deps.nonce ?? cfg.nonce;

  for (let i = 0; i < urls.length; i++) {
    try {
      const headers: Record<string, string> = { "Content-Type": "application/json" };
      if (nonce) headers["X-WP-Nonce"] = nonce;
      const res = await fetchFn(urls[i], {
        method: "POST",
        credentials: "same-origin",
        headers,
        body: JSON.stringify({ id: episodeId }),
      });
      let body: Record<string, unknown> = {};
      try {
        const parsed = await res.json();
        if (parsed && typeof parsed === "object") body = parsed as Record<string, unknown>;
      } catch { /* non-JSON error body */ }

      const code = typeof body.code === "string" ? body.code : undefined;
      const message = typeof body.message === "string" ? body.message : undefined;

      if (res.status === 404 && code === "rest_no_route" && i + 1 < urls.length) {
        continue;
      }
      if (res.ok && typeof body.url === "string" && typeof body.ticket === "string") {
        const role = body.role === "host" || body.role === "guest" ? body.role : undefined;
        const expiresAt = typeof body.expires_at === "number" ? body.expires_at : undefined;
        return {
          ok: true,
          ticket: { url: body.url, ticket: body.ticket, role, expires_at: expiresAt },
        };
      }
      if (res.status === 403 && code === "cast_raw_audio_disabled") {
        return { ok: false, kind: "disabled", status: 403, code, message };
      }
      if (res.status === 409 && code === "cast_not_live") {
        return { ok: false, kind: "not_live", status: 409, code, message };
      }
      if (res.status === 403) {
        return { ok: false, kind: "forbidden", status: 403, code, message };
      }
      if (res.status === 503) {
        return { ok: false, kind: "unconfigured", status: 503, code, message };
      }
      return { ok: false, kind: "error", status: res.status, code, message };
    } catch (err) {
      return {
        ok: false,
        kind: "error",
        message: err instanceof Error ? err.message : "network-error",
      };
    }
  }

  return { ok: false, kind: "error", message: "ticket-fetch-failed" };
}

interface EncodedAudioChunkLike {
  byteLength: number;
  duration?: number | null;
  copyTo(dest: Uint8Array): void;
}

interface AudioEncoderCtorLike {
  isConfigSupported(config: Record<string, unknown>): Promise<{ supported?: boolean }>;
  new (init: {
    output: (chunk: EncodedAudioChunkLike) => void;
    error: (err: Error) => void;
  }): {
    state?: string;
    configure(config: Record<string, unknown>): void;
    encode(data: unknown): void;
    close(): void;
  };
}

interface TrackProcessorCtorLike {
  new (init: { track: unknown }): {
    readable: {
      getReader(): {
        read(): Promise<{ value?: { close?: () => void }; done: boolean }>;
        cancel(): Promise<void>;
      };
    };
  };
}

interface MediaRecorderCtorLike {
  isTypeSupported(mimeType: string): boolean;
  new (stream: unknown, opts: { mimeType: string; audioBitsPerSecond: number }): {
    state: string;
    ondataavailable: ((ev: { data: { size: number; arrayBuffer(): Promise<ArrayBuffer> } }) => void) | null;
    onerror: ((ev: { error?: Error }) => void) | null;
    start(timesliceMs: number): void;
    stop(): void;
  };
}

export async function selectRawAudioEncoder(
  track: TrackControlLike,
  deps: {
    AudioEncoderCtor?: AudioEncoderCtorLike | null;
    MediaStreamTrackProcessorCtor?: TrackProcessorCtorLike | null;
    MediaRecorderCtor?: MediaRecorderCtorLike | null;
    wrapTrack?: (t: TrackControlLike) => unknown;
    now?: () => number;
  } = {},
): Promise<RawAudioEncoder | null> {
  const g = globalThis as unknown as {
    AudioEncoder?: AudioEncoderCtorLike;
    MediaStreamTrackProcessor?: TrackProcessorCtorLike;
    MediaRecorder?: MediaRecorderCtorLike;
  };
  const AudioEncoderCtor = deps.AudioEncoderCtor !== undefined ? deps.AudioEncoderCtor : g.AudioEncoder;
  const ProcessorCtor = deps.MediaStreamTrackProcessorCtor !== undefined
    ? deps.MediaStreamTrackProcessorCtor
    : g.MediaStreamTrackProcessor;

  if (AudioEncoderCtor && ProcessorCtor && typeof AudioEncoderCtor.isConfigSupported === "function") {
    const config = {
      codec: "opus",
      sampleRate: RAW_AUDIO_SAMPLE_RATE,
      numberOfChannels: 1,
      bitrate: 96_000,
      opus: { frameDuration: 20_000 },
    };
    try {
      const support = await AudioEncoderCtor.isConfigSupported(config);
      if (support?.supported) {
        let stopped = false;
        let sampleOffset = 0;
        let encoder: InstanceType<AudioEncoderCtorLike> | null = null;
        let reader: ReturnType<InstanceType<TrackProcessorCtorLike>["readable"]["getReader"]> | null = null;

        return {
          codec: "opus",
          async start(onFrame, onError) {
            stopped = false;
            sampleOffset = 0;
            encoder = new AudioEncoderCtor({
              output(chunk) {
                if (stopped) return;
                const buf = new Uint8Array(chunk.byteLength);
                chunk.copyTo(buf);
                const offset = sampleOffset;
                const durUs = typeof chunk.duration === "number" && chunk.duration > 0 ? chunk.duration : 20_000;
                sampleOffset += Math.round((durUs / 1_000_000) * RAW_AUDIO_SAMPLE_RATE);
                onFrame(buf, offset);
              },
              error(err) {
                if (!stopped) onError(err instanceof Error ? err : new Error(String(err)));
              },
            });
            encoder.configure(config);
            const proc = new ProcessorCtor({ track });
            reader = proc.readable.getReader();
            void (async () => {
              try {
                while (!stopped && reader) {
                  const { value, done } = await reader.read();
                  if (done || !value) break;
                  try {
                    if (!stopped && encoder && encoder.state !== "closed") {
                      encoder.encode(value);
                    }
                  } finally {
                    value.close?.();
                  }
                }
              } catch (err) {
                if (!stopped) onError(err instanceof Error ? err : new Error(String(err)));
              }
            })();
          },
          async stop() {
            stopped = true;
            try { await reader?.cancel(); } catch { /* ignore */ }
            reader = null;
            try {
              if (encoder && encoder.state !== "closed") encoder.close();
            } catch { /* ignore */ }
            encoder = null;
          },
        };
      }
    } catch { /* fall through to MediaRecorder */ }
  }

  const RecorderCtor = deps.MediaRecorderCtor !== undefined ? deps.MediaRecorderCtor : g.MediaRecorder;
  const mime = "audio/webm;codecs=opus";
  if (RecorderCtor && typeof RecorderCtor.isTypeSupported === "function" && RecorderCtor.isTypeSupported(mime)) {
    const now = deps.now ?? (() => Date.now());
    const wrap = deps.wrapTrack ?? ((t: TrackControlLike) => new MediaStream([t as unknown as MediaStreamTrack]));
    let stopped = false;
    let startedAt = 0;
    let recorder: InstanceType<MediaRecorderCtorLike> | null = null;

    return {
      codec: "webm-opus",
      async start(onFrame, onError) {
        stopped = false;
        startedAt = now();
        recorder = new RecorderCtor(wrap(track), { mimeType: mime, audioBitsPerSecond: 128_000 });
        recorder.ondataavailable = (ev) => {
          if (stopped || !ev?.data || ev.data.size <= 0) return;
          const elapsedMs = Math.max(0, now() - startedAt);
          const offset = Math.round((elapsedMs / 1000) * RAW_AUDIO_SAMPLE_RATE);
          void ev.data.arrayBuffer().then((ab) => {
            if (!stopped) onFrame(new Uint8Array(ab), offset);
          }).catch(() => undefined);
        };
        recorder.onerror = (ev) => {
          if (!stopped) onError(ev?.error instanceof Error ? ev.error : new Error("mediarecorder-error"));
        };
        recorder.start(100);
      },
      async stop() {
        stopped = true;
        try {
          if (recorder && recorder.state !== "inactive") recorder.stop();
        } catch { /* ignore */ }
        recorder = null;
      },
    };
  }

  return null;
}

export class RawAudioLegController {
  private readonly episodeId: number;
  private deviceId: string | undefined;
  private muted: boolean;
  private readonly onStateChange?: (state: RawLegState) => void;
  private readonly deps: RawAudioLegDeps;

  private state: RawLegState = "idle";
  private gen = 0;
  private consented = false;
  private pendingTicket: RawAudioTicket | null = null;
  private pendingTicketAt = 0;
  private rawTrack: TrackControlLike | null = null;
  private encoder: RawAudioEncoder | null = null;
  private sender: RawLegSender | null = null;
  private seq = 0;
  private reconnectAttempts = 0;
  private notLiveRetries = 0;
  private timer: ReturnType<typeof setTimeout> | null = null;

  constructor(opts: RawAudioLegOptions) {
    this.episodeId = opts.episodeId;
    this.deviceId = opts.deviceId;
    this.muted = Boolean(opts.muted);
    this.onStateChange = opts.onStateChange;
    this.deps = opts.deps ?? {};
  }

  getState(): RawLegState {
    return this.state;
  }

  getReconnectAttempts(): number {
    return this.reconnectAttempts;
  }

  private setState(next: RawLegState): void {
    if (this.state === next) return;
    this.state = next;
    this.onStateChange?.(next);
  }

  private clearTimer(): void {
    if (this.timer !== null) {
      const cancel = this.deps.cancelTimer ?? clearTimeout;
      cancel(this.timer);
      this.timer = null;
    }
  }

  private schedule(fn: () => void, ms: number): void {
    this.clearTimer();
    const sched = this.deps.scheduleTimer ?? setTimeout;
    this.timer = sched(() => {
      this.timer = null;
      fn();
    }, ms);
  }

  private fetchTicket(): Promise<RawAudioTicketResult> {
    return this.deps.fetchTicket
      ? this.deps.fetchTicket(this.episodeId)
      : fetchRawAudioTicket(this.episodeId);
  }

  /**
   * Probe whether the server flag is enabled for this live episode.
   * 403 `cast_raw_audio_disabled` -> silent `"disabled"` (no consent notice, no mic).
   * 409 `cast_not_live` -> bounded quiet retry without showing consent notice.
   * 200 -> transitions to `"awaiting-consent"` so UI can display the disclosure banner.
   */
  async probe(): Promise<void> {
    const enabled = this.deps.isEnabled ? this.deps.isEnabled() : isRawAudioEnabled();
    if (!enabled || !(this.episodeId > 0)) {
      this.setState("disabled");
      return;
    }
    const g = ++this.gen;
    this.notLiveRetries = 0;
    this.setState("probing");
    await this.runProbe(g);
  }

  private async runProbe(g: number): Promise<void> {
    const res = await this.fetchTicket();
    if (g !== this.gen) return;
    if (res.ok) {
      const now = this.deps.now ?? (() => Date.now());
      this.pendingTicket = res.ticket;
      this.pendingTicketAt = now();
      this.setState("awaiting-consent");
      return;
    }
    if (res.kind === "not_live") {
      const maxRetries = this.deps.maxNotLiveRetries ?? RAW_NOT_LIVE_MAX_RETRIES;
      if (this.notLiveRetries < maxRetries) {
        this.notLiveRetries++;
        const delay = computeReconnectDelayMs(
          this.notLiveRetries,
          this.deps.reconnectBaseMs ?? RAW_RECONNECT_BASE_MS,
          this.deps.reconnectMaxMs ?? RAW_RECONNECT_MAX_MS,
        );
        this.schedule(() => {
          if (g === this.gen) void this.runProbe(g);
        }, delay);
        return;
      }
      this.setState("disabled");
      return;
    }
    // 403 cast_raw_audio_disabled, forbidden, unconfigured, or network error: stay silent.
    this.setState("disabled");
  }

  /** User declines raw audio transmission; P2P call remains unaffected. */
  decline(): void {
    this.gen++;
    this.clearTimer();
    this.consented = false;
    this.pendingTicket = null;
    this.setState("declined");
  }

  /** User accepts the consent notice; opens separate raw mic and begins streaming. */
  async accept(): Promise<void> {
    if (this.state !== "awaiting-consent") return;
    const g = ++this.gen;
    this.consented = true;
    this.reconnectAttempts = 0;
    const now = this.deps.now ?? (() => Date.now());
    let ticket = this.pendingTicket;
    this.pendingTicket = null;
    if (!ticket || now() - this.pendingTicketAt > RAW_TICKET_STALE_MS) {
      this.setState("connecting");
      const fresh = await this.fetchTicket();
      if (g !== this.gen) return;
      if (!fresh.ok) {
        this.setState("disabled");
        return;
      }
      ticket = fresh.ticket;
    }
    await this.connectAndStream(g, ticket);
  }

  private async ensureRawTrack(): Promise<TrackControlLike> {
    if (this.rawTrack && this.rawTrack.readyState !== "ended") {
      this.rawTrack.enabled = !this.muted;
      return this.rawTrack;
    }
    const mode = this.deps.getRawLegMode ? this.deps.getRawLegMode() : getRawLegMode();
    const track = await openRawLegTrack({
      mode,
      deviceId: this.deviceId,
      getUserMedia: this.deps.getUserMedia,
    });
    track.enabled = !this.muted;
    this.rawTrack = track;
    return track;
  }

  private async connectAndStream(g: number, ticket: RawAudioTicket): Promise<void> {
    if (g !== this.gen) return;
    this.setState(this.reconnectAttempts > 0 ? "reconnecting" : "connecting");

    let track: TrackControlLike;
    try {
      track = await this.ensureRawTrack();
    } catch {
      if (g === this.gen) this.setState("disabled");
      return;
    }
    if (g !== this.gen) {
      this.stopRawTrack();
      return;
    }

    const encoder = this.deps.selectEncoder
      ? await this.deps.selectEncoder(track)
      : await selectRawAudioEncoder(track);
    if (g !== this.gen) {
      await encoder?.stop().catch(() => undefined);
      return;
    }
    if (!encoder) {
      this.stopRawTrack();
      this.setState("unsupported");
      return;
    }

    const rawLegMode = this.deps.getRawLegMode ? this.deps.getRawLegMode() : getRawLegMode();
    const sender = this.deps.createSender
      ? this.deps.createSender({
          onClose: (ev) => {
            if (!ev.byUser && g === this.gen) {
              void this.handleDisconnect(g);
            }
          },
          onError: () => {
            if (g === this.gen) {
              void this.handleDisconnect(g);
            }
          },
        })
      : new WssRawAudioSender({
          createSocket: this.deps.createSocket,
          onClose: (ev) => {
            if (!ev.byUser && g === this.gen) {
              void this.handleDisconnect(g);
            }
          },
          onError: () => {
            if (g === this.gen) {
              void this.handleDisconnect(g);
            }
          },
        });

    this.sender = sender;
    this.encoder = encoder;

    try {
      await sender.start({
        url: ticket.url,
        ticket: ticket.ticket,
        rawLegMode,
        codec: encoder.codec,
      });
    } catch (err) {
      if (g !== this.gen) return;
      await this.teardownTransport();
      if (isUnrecoverableHelloError(err)) {
        this.stopRawTrack();
        this.setState("unsupported");
        return;
      }
      this.scheduleReconnect(g);
      return;
    }

    if (g !== this.gen) {
      await this.teardownTransport();
      return;
    }

    this.reconnectAttempts = 0;
    this.setState("streaming");

    try {
      await encoder.start(
        (payload, sampleOffset) => {
          if (g !== this.gen || !this.sender) return;
          this.seq = (this.seq + 1) >>> 0;
          this.sender.sendFrame(this.seq, sampleOffset, payload);
        },
        () => {
          if (g === this.gen) void this.handleDisconnect(g);
        },
      );
    } catch {
      if (g === this.gen) {
        await this.teardownTransport();
        this.scheduleReconnect(g);
      }
    }
  }

  private async handleDisconnect(g: number): Promise<void> {
    if (g !== this.gen || !this.consented) return;
    await this.teardownTransport();
    if (g !== this.gen) return;
    this.scheduleReconnect(g);
  }

  private scheduleReconnect(g: number): void {
    if (g !== this.gen || !this.consented) return;
    const maxAttempts = this.deps.maxReconnectAttempts ?? RAW_RECONNECT_MAX_ATTEMPTS;
    if (this.reconnectAttempts >= maxAttempts) {
      this.stopRawTrack();
      this.setState("stopped");
      return;
    }
    this.reconnectAttempts++;
    this.setState("reconnecting");
    const delay = computeReconnectDelayMs(
      this.reconnectAttempts,
      this.deps.reconnectBaseMs ?? RAW_RECONNECT_BASE_MS,
      this.deps.reconnectMaxMs ?? RAW_RECONNECT_MAX_MS,
    );
    this.schedule(() => {
      if (g !== this.gen) return;
      void (async () => {
        // Always fetch a FRESH ticket on every reconnect (tickets expire).
        const fresh = await this.fetchTicket();
        if (g !== this.gen) return;
        if (fresh.ok) {
          await this.connectAndStream(g, fresh.ticket);
          return;
        }
        if (fresh.kind === "disabled" || fresh.kind === "not_live" || fresh.kind === "forbidden") {
          this.stopRawTrack();
          this.setState("disabled");
          return;
        }
        this.scheduleReconnect(g);
      })();
    }, delay);
  }

  setMuted(muted: boolean): void {
    this.muted = muted;
    if (this.rawTrack) {
      this.rawTrack.enabled = !muted;
    }
  }

  /** Re-capture the separate raw mic track on a newly selected device without disturbing P2P. */
  async switchDevice(deviceId: string): Promise<void> {
    this.deviceId = deviceId || undefined;
    if (!this.consented) return;
    if (this.state !== "streaming" && this.state !== "connecting" && this.state !== "reconnecting") {
      return;
    }
    const g = ++this.gen;
    this.clearTimer();
    await this.teardownTransport();
    this.stopRawTrack();
    if (g !== this.gen) return;
    const fresh = await this.fetchTicket();
    if (g !== this.gen) return;
    if (!fresh.ok) {
      this.setState("disabled");
      return;
    }
    await this.connectAndStream(g, fresh.ticket);
  }

  private async teardownTransport(): Promise<void> {
    const enc = this.encoder;
    this.encoder = null;
    if (enc) {
      await enc.stop().catch(() => undefined);
    }
    const snd = this.sender;
    this.sender = null;
    if (snd) {
      try { snd.stop(); } catch { /* ignore */ }
    }
  }

  private stopRawTrack(): void {
    if (this.rawTrack) {
      try { this.rawTrack.stop(); } catch { /* ignore */ }
      this.rawTrack = null;
    }
  }

  stop(): void {
    this.gen++;
    this.clearTimer();
    this.consented = false;
    this.pendingTicket = null;
    void this.teardownTransport();
    this.stopRawTrack();
    this.setState("stopped");
  }
}
