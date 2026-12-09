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
 * Protocol (one WebSocket per go-live):
 *   → text  {"t":"hello","ticket":"…","mime":"video/webm;codecs=vp8,opus"}
 *   ← text  {"t":"ready"}                   relay opened the ticket and started ffmpeg
 *   → binary WebM chunks, in order, every CHUNK_MS
 *   ← text  {"t":"stats","kbps":…,"s":…}    now and then
 *   ← text  {"t":"error","message":"…"}     then the relay closes
 *   → close (code 1000) = End live
 */

import { emitRelayTranscript } from "./live-transcript";

export type LivePhase = "idle" | "connecting" | "streaming" | "stopping" | "error";
export type LiveStatus = {
  phase: LivePhase;
  note: string;
  kbps: number;
  seconds: number;
  sentBytes: number;
  postproc?: string;
};
export type RelayTranscriptMsg = {
  t: "transcript";
  text: string;
  final: boolean;
  start_s?: number;
  end_s?: number;
  wpm?: number;
  wpm_avg?: number;
};

const CHUNK_MS = 250;
/** Browser → relay. High enough that the relay's 10 Mbit/s 1080p30 H.264 for YouTube is not
 *  re-encoding mush, low enough to sit beside the ~6 Mbit/s interview call on a home uplink. */
const VIDEO_BPS = 8_000_000;
const AUDIO_BPS = 256_000;
/** If the socket's send buffer grows past this, the uplink is too slow for the picture: say so. */
const BACKLOG_WARN = 8 * 1024 * 1024;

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
  private ws: WebSocket | null = null;
  private mr: MediaRecorder | null = null;
  private started = 0;
  private sent = 0;
  private timer = 0;
  private status: LiveStatus = { phase: "idle", note: "", kbps: 0, seconds: 0, sentBytes: 0 };
  private onStatus: (s: LiveStatus) => void;
  private onTranscript?: (ev: RelayTranscriptMsg) => void;

  constructor(onStatus: (s: LiveStatus) => void, onTranscript?: (ev: RelayTranscriptMsg) => void) {
    this.onStatus = onStatus;
    this.onTranscript = onTranscript;
  }

  private set(p: Partial<LiveStatus>) {
    this.status = { ...this.status, ...p };
    this.onStatus(this.status);
  }

  get phase(): LivePhase { return this.status.phase; }

  /** Start sending `stream` (one video + one audio track) to the relay. Resolves once the relay
   *  has accepted the ticket and the first chunk is on its way; rejects with a sentence. */
  start(stream: MediaStream, relayUrl: string, ticket: string): Promise<void> {
    const mime = pickLiveType();
    if (!mime) return Promise.reject(new Error("This browser cannot stream. Use Chrome or Edge on a laptop."));
    if (!/^wss:\/\//i.test(relayUrl)) return Promise.reject(new Error("The relay address must be wss://."));
    this.stop(true);
    this.set({ phase: "connecting", note: "Connecting to the relay…", kbps: 0, seconds: 0, sentBytes: 0 });
    return new Promise<void>((resolve, reject) => {
      let settled = false;
      const fail = (msg: string) => {
        this.set({ phase: "error", note: msg });
        this.teardown();
        if (!settled) { settled = true; reject(new Error(msg)); }
      };
      let ws: WebSocket;
      try { ws = new WebSocket(relayUrl); } catch { fail("Couldn’t reach the relay."); return; }
      ws.binaryType = "arraybuffer";
      this.ws = ws;
      const giveUp = window.setTimeout(() => fail("The relay did not answer within 15 seconds."), 15000);
      ws.onopen = () => ws.send(JSON.stringify({ t: "hello", ticket, mime }));
      ws.onmessage = (ev) => {
        if (this.ws !== ws || typeof ev.data !== "string") return;
        let m: { t?: string; message?: string; kbps?: number; postproc?: string; text?: string; final?: boolean; start_s?: number; end_s?: number; wpm?: number; wpm_avg?: number };
        try { m = JSON.parse(ev.data); } catch { return; }
        if (m.t === "ready") {
          window.clearTimeout(giveUp);
          try { this.record(stream, mime); } catch (e) { fail(`Couldn’t start the encoder: ${(e as Error)?.message || "unknown error"}`); return; }
          this.set({ phase: "streaming", note: "Sending the picture to YouTube…", postproc: m.postproc });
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
          window.clearTimeout(giveUp);
          fail(m.message || "The relay stopped.");
        }
      };
      ws.onerror = () => { window.clearTimeout(giveUp); if (this.ws !== ws) return; if (this.status.phase !== "stopping") fail("The connection to the relay failed."); };
      ws.onclose = (ev) => {
        window.clearTimeout(giveUp);
        if (this.ws !== ws) return; // an earlier socket, replaced by a restart
        if (this.status.phase === "stopping" || this.status.phase === "idle") { this.set({ phase: "idle", note: "" }); this.teardown(); return; }
        fail(ev.reason ? `The relay closed: ${ev.reason}` : "The connection to the relay closed.");
      };
    });
  }

  private record(stream: MediaStream, mime: string) {
    const mr = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: VIDEO_BPS, audioBitsPerSecond: AUDIO_BPS });
    this.mr = mr;
    this.started = Date.now();
    this.sent = 0;
    mr.ondataavailable = async (ev) => {
      const ws = this.ws;
      if (!ev.data || !ev.data.size || !ws || ws.readyState !== WebSocket.OPEN) return;
      const buf = await ev.data.arrayBuffer();
      ws.send(buf);
      this.sent += buf.byteLength;
      if (ws.bufferedAmount > BACKLOG_WARN) this.set({ note: "Your upload is slower than the picture — close other tabs or move closer to the router." });
    };
    mr.onerror = () => { this.set({ phase: "error", note: "The encoder stopped with an error." }); this.teardown(); };
    mr.start(CHUNK_MS);
    this.timer = window.setInterval(() => {
      const s = Math.round((Date.now() - this.started) / 1000);
      this.set({ seconds: s, sentBytes: this.sent });
    }, 1000);
  }

  /** End live: stop the encoder, flush, close the socket cleanly. */
  stop(quiet = false) {
    if (!this.ws && !this.mr) { if (!quiet) this.set({ phase: "idle", note: "" }); return; }
    this.set({ phase: "stopping", note: "Stopping…" });
    const ws = this.ws;
    const mr = this.mr;
    if (mr && mr.state !== "inactive") {
      mr.onstop = () => { window.setTimeout(() => { try { ws?.close(1000, "end"); } catch { /* gone */ } }, 300); };
      try { mr.stop(); } catch { /* already stopped */ }
    } else {
      try { ws?.close(1000, "end"); } catch { /* gone */ }
    }
    window.clearInterval(this.timer);
    this.mr = null;
  }

  private teardown() {
    window.clearInterval(this.timer);
    if (this.mr && this.mr.state !== "inactive") { try { this.mr.stop(); } catch { /* fine */ } }
    this.mr = null;
    if (this.ws && this.ws.readyState <= WebSocket.OPEN) { try { this.ws.close(); } catch { /* fine */ } }
    this.ws = null;
  }
}
