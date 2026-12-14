/**
 * Channel 2: Participant -> Relay raw audio sender (Phase 2a).
 * Transport-agnostic interface (`RawLegSender`) with WSS + Opus implementation so WHIP can
 * replace WSS later without touching the capture graph or server enhancer.
 */

import type { RawLegMode } from "./edge-audio.ts";

export const RAW_AUDIO_MAX_BUFFERED_BYTES = 512 * 1024;
export const RAW_AUDIO_MAX_FRAME_BYTES = 32 * 1024;
export const RAW_AUDIO_HANDSHAKE_TIMEOUT_MS = 10_000;
export const RAW_AUDIO_STORAGE_FLAG = "arta.rawAudioEnabled";

export type RawSenderState = "idle" | "connecting" | "streaming" | "reconnecting" | "stopped" | "error";

export interface RawAudioStats {
  state: RawSenderState;
  sentFrames: number;
  droppedFrames: number;
  bufferedBytes: number;
  reconnects: number;
}

export interface RawLegSender {
  start(opts: { url: string; ticket: string; rawLegMode: RawLegMode; codec: "opus" | "webm-opus" }): Promise<void>;
  sendFrame(seq: number, sampleOffset: number, payload: Uint8Array): boolean;
  stop(): void;
  getStats(): RawAudioStats;
}

export interface WebSocketLike {
  readyState: number;
  bufferedAmount: number;
  binaryType?: string;
  onopen: (() => void) | null;
  onmessage: ((ev: { data: unknown }) => void) | null;
  onerror: (() => void) | null;
  onclose: ((ev: { code?: number; reason?: string }) => void) | null;
  send(data: string | Uint8Array): void;
  close(code?: number, reason?: string): void;
}

export function isRawAudioEnabled(): boolean {
  try {
    return typeof localStorage !== "undefined" && localStorage.getItem(RAW_AUDIO_STORAGE_FLAG) === "1";
  } catch {
    return false;
  }
}

/** 12-byte little-endian binary frame header: [seq: u32][sampleOffsetLo: u32][payloadLen: u32] + payload */
export function packAudioFrame(seq: number, sampleOffset: number, payload: Uint8Array): Uint8Array {
  const out = new Uint8Array(12 + payload.byteLength);
  const view = new DataView(out.buffer);
  view.setUint32(0, seq >>> 0, true);
  view.setUint32(4, sampleOffset >>> 0, true);
  view.setUint32(8, payload.byteLength >>> 0, true);
  out.set(payload, 12);
  return out;
}

function isAllowedRelayUrl(rawUrl: string): boolean {
  let parsed: URL;
  try {
    parsed = new URL(rawUrl);
  } catch {
    return false;
  }
  if (parsed.protocol === "wss:") return true;
  return parsed.protocol === "ws:" && (parsed.hostname === "localhost" || parsed.hostname === "127.0.0.1");
}

export interface WssRawAudioSenderDeps {
  createSocket?: (url: string) => WebSocketLike;
  maxBufferedBytes?: number;
  maxFrameBytes?: number;
  handshakeTimeoutMs?: number;
  onClose?: (ev: { code?: number; reason?: string; byUser: boolean }) => void;
  onError?: (err: Error) => void;
}

export class WssRawAudioSender implements RawLegSender {
  private ws: WebSocketLike | null = null;
  private state: RawSenderState = "idle";
  private sentFrames = 0;
  private droppedFrames = 0;
  private reconnects = 0;
  private closedByUser = false;
  private clearHandshakeTimer: (() => void) | null = null;
  private readonly createSocket: (url: string) => WebSocketLike;
  private readonly maxBufferedBytes: number;
  private readonly maxFrameBytes: number;
  private readonly handshakeTimeoutMs: number;
  private readonly onCloseCb?: (ev: { code?: number; reason?: string; byUser: boolean }) => void;
  private readonly onErrorCb?: (err: Error) => void;

  constructor(deps: WssRawAudioSenderDeps = {}) {
    this.createSocket = deps.createSocket ?? ((url) => new WebSocket(url) as unknown as WebSocketLike);
    this.maxBufferedBytes = deps.maxBufferedBytes ?? RAW_AUDIO_MAX_BUFFERED_BYTES;
    this.maxFrameBytes = deps.maxFrameBytes ?? RAW_AUDIO_MAX_FRAME_BYTES;
    this.handshakeTimeoutMs = deps.handshakeTimeoutMs ?? RAW_AUDIO_HANDSHAKE_TIMEOUT_MS;
    this.onCloseCb = deps.onClose;
    this.onErrorCb = deps.onError;
  }

  async start(opts: { url: string; ticket: string; rawLegMode: RawLegMode; codec: "opus" | "webm-opus" }): Promise<void> {
    if (!isAllowedRelayUrl(opts.url)) {
      this.state = "error";
      throw new Error("insecure-relay-url");
    }
    this.closedByUser = false;
    this.state = "connecting";
    return new Promise<void>((resolve, reject) => {
      const ws = this.createSocket(opts.url);
      this.ws = ws;
      ws.binaryType = "arraybuffer";
      let settled = false;
      let handshakeSucceeded = false;
      let handshakeTimer: ReturnType<typeof setTimeout> | null = null;
      const clearHandshakeTimer = () => {
        if (handshakeTimer !== null) {
          clearTimeout(handshakeTimer);
          handshakeTimer = null;
        }
        if (this.clearHandshakeTimer === clearHandshakeTimer) {
          this.clearHandshakeTimer = null;
        }
      };
      this.clearHandshakeTimer = clearHandshakeTimer;
      if (this.handshakeTimeoutMs > 0) {
        handshakeTimer = setTimeout(() => {
          if (settled) return;
          settled = true;
          clearHandshakeTimer();
          this.state = "error";
          try { ws.close(1000, "handshake-timeout"); } catch { /* closed */ }
          if (this.ws === ws) this.ws = null;
          reject(new Error("relay-audio-handshake-timeout"));
        }, this.handshakeTimeoutMs);
      }
      ws.onopen = () => {
        ws.send(JSON.stringify({
          t: "hello",
          kind: "raw-audio",
          ticket: opts.ticket,
          sampleRate: 48000,
          channels: 1,
          codec: opts.codec,
          rawLegMode: opts.rawLegMode,
        }));
      };
      ws.onmessage = (ev) => {
        let msg: { t?: string; message?: string } | null;
        try { msg = JSON.parse(String(ev.data)); } catch { return; }
        if (msg?.t === "ready" && !settled) {
          settled = true;
          handshakeSucceeded = true;
          clearHandshakeTimer();
          this.state = "streaming";
          resolve();
        } else if (msg?.t === "error") {
          const err = new Error(msg.message || "relay-audio-error");
          this.state = "error";
          if (!settled) {
            settled = true;
            clearHandshakeTimer();
            reject(err);
          } else if (handshakeSucceeded) {
            this.onErrorCb?.(err);
          }
        }
      };
      ws.onerror = () => {
        const err = new Error("relay-audio-socket-error");
        if (!settled) {
          settled = true;
          clearHandshakeTimer();
          this.state = "error";
          reject(err);
        } else if (handshakeSucceeded) {
          this.onErrorCb?.(err);
        }
      };
      ws.onclose = (ev) => {
        if (!settled) {
          settled = true;
          clearHandshakeTimer();
          this.state = this.closedByUser ? "stopped" : "error";
          reject(new Error("relay-audio-closed-before-ready"));
          return;
        }
        if (!handshakeSucceeded) return;
        if (this.closedByUser) {
          this.state = "stopped";
          this.onCloseCb?.({ code: ev?.code, reason: ev?.reason, byUser: true });
          return;
        }
        this.state = "error";
        this.onCloseCb?.({ code: ev?.code, reason: ev?.reason, byUser: false });
      };
    });
  }

  sendFrame(seq: number, sampleOffset: number, payload: Uint8Array): boolean {
    if (!this.ws || this.state !== "streaming" || this.ws.readyState !== 1) {
      this.droppedFrames++;
      return false;
    }
    if (12 + payload.byteLength > this.maxFrameBytes) {
      // Respect relay maxFrameBytes (32 KiB) so oversized chunks never close the socket.
      this.droppedFrames++;
      return false;
    }
    if (this.ws.bufferedAmount > this.maxBufferedBytes) {
      // Never block or stall the P2P leg; drop raw frames when uplink is saturated.
      this.droppedFrames++;
      return false;
    }
    this.ws.send(packAudioFrame(seq, sampleOffset, payload));
    this.sentFrames++;
    return true;
  }

  stop(): void {
    this.closedByUser = true;
    this.clearHandshakeTimer?.();
    this.state = "stopped";
    try { this.ws?.close(1000, "done"); } catch { /* closed */ }
    this.ws = null;
  }

  getStats(): RawAudioStats {
    return {
      state: this.state,
      sentFrames: this.sentFrames,
      droppedFrames: this.droppedFrames,
      bufferedBytes: this.ws?.bufferedAmount ?? 0,
      reconnects: this.reconnects,
    };
  }
}
