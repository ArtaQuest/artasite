/**
 * Channel 2: Participant -> Relay raw audio sender (Phase 2).
 * Transport-agnostic interface (`RawLegSender`) with WSS + Opus implementation so WHIP can
 * replace WSS later without touching the capture graph or server enhancer.
 *
 * TODO(phase-2b): Wire `WssRawAudioSender` into `RoomCall.tsx` / `LivePanel.tsx` when an
 * ArtaCast episode transitions to `starting`/`live`, fetch ticket via `POST artacast/live/audio-ticket`,
 * and display the raw-audio consent disclosure banner. Closing test: integration test in
 * `artaquest-web/src/lib/raw-audio-sender.test.ts` covering host+guest lifecycle.
 */

import type { RawLegMode } from "./edge-audio.ts";

export const RAW_AUDIO_MAX_BUFFERED_BYTES = 512 * 1024;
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

export class WssRawAudioSender implements RawLegSender {
  private ws: WebSocketLike | null = null;
  private state: RawSenderState = "idle";
  private sentFrames = 0;
  private droppedFrames = 0;
  private reconnects = 0;
  private closedByUser = false;
  private readonly createSocket: (url: string) => WebSocketLike;
  private readonly maxBufferedBytes: number;

  constructor(deps: { createSocket?: (url: string) => WebSocketLike; maxBufferedBytes?: number } = {}) {
    this.createSocket = deps.createSocket ?? ((url) => new WebSocket(url) as unknown as WebSocketLike);
    this.maxBufferedBytes = deps.maxBufferedBytes ?? RAW_AUDIO_MAX_BUFFERED_BYTES;
  }

  async start(opts: { url: string; ticket: string; rawLegMode: RawLegMode; codec: "opus" | "webm-opus" }): Promise<void> {
    this.closedByUser = false;
    this.state = "connecting";
    return new Promise<void>((resolve, reject) => {
      const ws = this.createSocket(opts.url);
      this.ws = ws;
      ws.binaryType = "arraybuffer";
      let settled = false;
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
          this.state = "streaming";
          resolve();
        } else if (msg?.t === "error" && !settled) {
          settled = true;
          this.state = "error";
          reject(new Error(msg.message || "relay-audio-error"));
        }
      };
      ws.onerror = () => {
        if (!settled) {
          settled = true;
          this.state = "error";
          reject(new Error("relay-audio-socket-error"));
        }
      };
      ws.onclose = () => {
        if (!settled) {
          settled = true;
          this.state = "error";
          reject(new Error("relay-audio-closed-before-ready"));
          return;
        }
        if (this.closedByUser) {
          this.state = "stopped";
          return;
        }
        this.state = "error";
      };
    });
  }

  sendFrame(seq: number, sampleOffset: number, payload: Uint8Array): boolean {
    if (!this.ws || this.state !== "streaming" || this.ws.readyState !== 1) {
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
