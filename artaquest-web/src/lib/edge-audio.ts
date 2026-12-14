/**
 * Browser edge audio capture graph (Phase 2a):
 *   mic (AEC3 on, NS off, AGC off in studio)
 *     -> AudioContext (48 kHz, interactive)
 *     -> [Tap R: post-AEC raw leg for Channel 2]
 *     -> [AudioWorklet: RNNoise WASM, same-origin] -> processedTrack for Channel 1 (P2P)
 *
 * All DOM/WebAudio APIs are injectable so this module is unit-tested under `node --test`.
 * Defaults to `"rnnoise"` (Phase 2a); users who explicitly stored `"off"` keep `"off"`.
 * Any load error, suspended context, checksum mismatch, or sustained CPU overrun (>6 ms/frame
 * for 3 s) swaps peers back to `sourceTrack`, closes the `AudioContext`, and restores native
 * browser `noiseSuppression: true`.
 */

import { edgeEnhancerLatencyMs, type AudioTrackLike } from "./webrtc-audio.ts";

export type EdgeAudioMode = "off" | "rnnoise" | "dfn3" | "auto";
export type RawLegMode = "aec" | "none";

export const DEFAULT_EDGE_AUDIO_MODE: EdgeAudioMode = "rnnoise";
export const EDGE_WORKLET_URL = "/wp-content/themes/artaquest-theme/app/audio/rnnoise-worklet.js";
export const EDGE_WASM_URL = "/wp-content/themes/artaquest-theme/app/audio/rnnoise.wasm";
export const EDGE_WASM_SHA256 = "677147b9248aedc0a00de79dc090d1ecead37c08c8bb773a790da16109d2c487";
export const EDGE_FRAME_BUDGET_MS = 6.0; // 60% of 10 ms (480 samples @ 48 kHz)
export const EDGE_OVERRUN_WINDOW_MS = 3000;

const STORAGE_KEY_MODE = "arta.edgeAudioMode";
const STORAGE_KEY_RAW_MODE = "arta.rawLegMode";

let modeOverride: EdgeAudioMode | null = null;
let rawLegModeOverride: RawLegMode | null = null;

export function parseEdgeAudioMode(raw: unknown): EdgeAudioMode {
  if (raw === "rnnoise" || raw === "dfn3" || raw === "auto" || raw === "off") return raw;
  return DEFAULT_EDGE_AUDIO_MODE;
}

export function getEdgeAudioMode(): EdgeAudioMode {
  if (modeOverride) return modeOverride;
  try {
    if (typeof localStorage !== "undefined") {
      return parseEdgeAudioMode(localStorage.getItem(STORAGE_KEY_MODE));
    }
  } catch { /* storage blocked */ }
  return DEFAULT_EDGE_AUDIO_MODE;
}

export function setEdgeAudioMode(mode: EdgeAudioMode | null): void {
  modeOverride = mode;
}

export function persistEdgeAudioMode(mode: EdgeAudioMode): void {
  modeOverride = mode;
  try {
    if (typeof localStorage !== "undefined") {
      localStorage.setItem(STORAGE_KEY_MODE, mode);
    }
  } catch { /* storage blocked */ }
}

export function getRawLegMode(): RawLegMode {
  if (rawLegModeOverride) return rawLegModeOverride;
  try {
    if (typeof localStorage !== "undefined") {
      const v = localStorage.getItem(STORAGE_KEY_RAW_MODE);
      if (v === "none" || v === "aec") return v;
    }
  } catch { /* storage blocked */ }
  return "aec";
}

export function setRawLegMode(mode: RawLegMode | null): void {
  rawLegModeOverride = mode;
}

export interface TrackControlLike extends AudioTrackLike {
  id?: string;
  enabled: boolean;
  stop(): void;
}

export interface AudioNodeLike {
  connect(dest: AudioNodeLike): AudioNodeLike | void;
  disconnect?(): void;
}

export interface GainNodeLike extends AudioNodeLike {
  gain: { value: number };
}

export interface WorkletPortLike {
  onmessage: ((ev: { data: unknown }) => void) | null;
  postMessage(msg: unknown): void;
}

export interface WorkletNodeLike extends AudioNodeLike {
  port: WorkletPortLike;
}

export interface MediaDestLike extends AudioNodeLike {
  stream: { getAudioTracks(): TrackControlLike[] };
}

export interface AudioContextLike {
  state?: string;
  resume?(): Promise<void>;
  close(): Promise<void>;
  audioWorklet?: { addModule(url: string): Promise<void> };
  createMediaStreamSource(stream: unknown): AudioNodeLike;
  createGain(): GainNodeLike;
  createMediaStreamDestination(): MediaDestLike;
}

export interface EdgePipelineDeps {
  createContext?: () => AudioContextLike;
  createWorkletNode?: (ctx: AudioContextLike, name: string, opts: { processorOptions: { wasmBytes: ArrayBuffer } }) => WorkletNodeLike;
  fetchWasm?: (url: string) => Promise<ArrayBuffer>;
  wrapTrack?: (track: TrackControlLike) => unknown;
  now?: () => number;
}

export interface EdgeAudioMetrics {
  requestedMode: EdgeAudioMode;
  activeMode: "off" | "rnnoise" | "dfn3" | "native-fallback";
  fallbackReason: string | null;
  avgFrameMs: number;
  maxFrameMs: number;
  algorithmicLatencyMs: number;
}

export interface EdgeAudioHandle {
  readonly sourceTrack: TrackControlLike;
  readonly outputTrack: TrackControlLike;
  readonly rawTapTrack: TrackControlLike | null;
  setMuted(muted: boolean): void;
  getMetrics(): EdgeAudioMetrics;
  destroy(): Promise<void>;
}

async function verifySha256Hex(bytes: ArrayBuffer, expectedHex: string): Promise<void> {
  if (typeof crypto === "undefined" || !crypto.subtle) {
    throw new Error("wasm-checksum-unavailable");
  }
  const digest = await crypto.subtle.digest("SHA-256", bytes);
  const actual = Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, "0")).join("");
  if (actual !== expectedHex.toLowerCase()) {
    throw new Error("wasm-checksum-mismatch");
  }
}

export async function createEdgeAudioPipeline(
  sourceTrack: TrackControlLike,
  opts: {
    mode?: EdgeAudioMode;
    workletUrl?: string;
    wasmUrl?: string;
    expectedSha256?: string;
    resumeTimeoutMs?: number;
    onFallback?: (reason: string, sourceTrack: TrackControlLike) => void;
    deps?: EdgePipelineDeps;
  } = {},
): Promise<EdgeAudioHandle> {
  const requestedMode = opts.mode ?? getEdgeAudioMode();
  const now = opts.deps?.now ?? (() => Date.now());

  const passthrough = (activeMode: "off" | "native-fallback", fallbackReason: string | null): EdgeAudioHandle => ({
    sourceTrack,
    outputTrack: sourceTrack,
    rawTapTrack: sourceTrack,
    setMuted(muted: boolean) {
      sourceTrack.enabled = !muted;
    },
    getMetrics(): EdgeAudioMetrics {
      return {
        requestedMode,
        activeMode,
        fallbackReason,
        avgFrameMs: 0,
        maxFrameMs: 0,
        algorithmicLatencyMs: 0,
      };
    },
    async destroy() {
      sourceTrack.stop();
    },
  });

  if (requestedMode === "off") {
    return passthrough("off", null);
  }

  // Phase 1b opt-in dfn3 falls back to rnnoise until non-blob dfn3 worklet is shipped.
  const resolvedEngine = "rnnoise" as const;

  const restoreNativeNs = async () => {
    if (typeof sourceTrack.applyConstraints === "function" && sourceTrack.readyState !== "ended") {
      try { await sourceTrack.applyConstraints({ noiseSuppression: true }); } catch { /* best-effort */ }
    }
  };

  let ctx: AudioContextLike | null = null;
  try {
    ctx = opts.deps?.createContext
      ? opts.deps.createContext()
      : new (globalThis as unknown as { AudioContext: new (o: { sampleRate: number; latencyHint: string }) => AudioContextLike }).AudioContext({
          sampleRate: 48000,
          latencyHint: "interactive",
        });
    if (ctx.state === "suspended") {
      if (typeof ctx.resume === "function") {
        const timeoutMs = opts.resumeTimeoutMs ?? 1500;
        let timer: ReturnType<typeof setTimeout> | undefined;
        try {
          await Promise.race([
            ctx.resume(),
            new Promise<void>((_, reject) => {
              timer = setTimeout(() => reject(new Error("audiocontext-resume-timeout")), timeoutMs);
            }),
          ]);
        } finally {
          if (timer !== undefined) clearTimeout(timer);
        }
      }
      if (ctx.state === "suspended") {
        throw new Error("audiocontext-suspended");
      }
    }
    if (!ctx.audioWorklet || typeof ctx.audioWorklet.addModule !== "function") {
      throw new Error("AudioWorklet unsupported");
    }
    const workletUrl = opts.workletUrl ?? EDGE_WORKLET_URL;
    const wasmUrl = opts.wasmUrl ?? EDGE_WASM_URL;
    const fetchWasm = opts.deps?.fetchWasm ?? (async (u: string) => {
      const res = await fetch(u, { credentials: "same-origin" });
      if (!res.ok) throw new Error(`WASM fetch HTTP ${res.status}`);
      const buf = await res.arrayBuffer();
      const hdr = new Uint8Array(buf, 0, Math.min(4, buf.byteLength));
      if (hdr.length < 4 || hdr[0] !== 0x00 || hdr[1] !== 0x61 || hdr[2] !== 0x73 || hdr[3] !== 0x6d) {
        throw new Error("invalid-wasm-magic");
      }
      return buf;
    });
    const [, wasmBytes] = await Promise.all([ctx.audioWorklet.addModule(workletUrl), fetchWasm(wasmUrl)]);
    if (opts.expectedSha256) {
      await verifySha256Hex(wasmBytes, opts.expectedSha256);
    }

    const wrap = opts.deps?.wrapTrack ?? ((t: TrackControlLike) => new MediaStream([t as unknown as MediaStreamTrack]));
    const src = ctx.createMediaStreamSource(wrap(sourceTrack));
    const rawGain = ctx.createGain();
    rawGain.gain.value = sourceTrack.enabled ? 1 : 0;
    const rawDest = ctx.createMediaStreamDestination();
    src.connect(rawGain);
    rawGain.connect(rawDest);

    const worklet = opts.deps?.createWorkletNode
      ? opts.deps.createWorkletNode(ctx, "arta-rnnoise-processor", { processorOptions: { wasmBytes } })
      : new (globalThis as unknown as { AudioWorkletNode: new (c: AudioContextLike, n: string, o: unknown) => WorkletNodeLike }).AudioWorkletNode(
          ctx,
          "arta-rnnoise-processor",
          { numberOfInputs: 1, numberOfOutputs: 1, outputChannelCount: [1], processorOptions: { wasmBytes } },
        );
    const outDest = ctx.createMediaStreamDestination();
    src.connect(worklet);
    worklet.connect(outDest);

    const rawTapTrack = rawDest.stream.getAudioTracks()[0] ?? null;
    const workletOutputTrack = outDest.stream.getAudioTracks()[0] ?? sourceTrack;
    workletOutputTrack.enabled = sourceTrack.enabled;

    let currentOutputTrack: TrackControlLike = workletOutputTrack;
    let currentRawTapTrack: TrackControlLike | null = rawTapTrack;
    let activeMode: "rnnoise" | "native-fallback" = resolvedEngine;
    let fallbackReason: string | null = null;
    let avgFrameMs = 0;
    let maxFrameMs = 0;
    let overrunSince: number | null = null;

    const triggerFallback = (reason: string) => {
      if (activeMode === "native-fallback") return;
      activeMode = "native-fallback";
      fallbackReason = reason;
      currentOutputTrack = sourceTrack;
      currentRawTapTrack = sourceTrack;
      try { worklet.port.postMessage({ t: "bypass", value: true }); } catch { /* closed */ }
      try { worklet.port.postMessage({ t: "destroy" }); } catch { /* closed */ }
      try { src.disconnect?.(); } catch { /* ignore */ }
      try { worklet.disconnect?.(); } catch { /* ignore */ }
      try { rawGain.disconnect?.(); } catch { /* ignore */ }
      void restoreNativeNs();
      opts.onFallback?.(reason, sourceTrack);
      if (workletOutputTrack !== sourceTrack) workletOutputTrack.stop();
      if (rawTapTrack && rawTapTrack !== sourceTrack) rawTapTrack.stop();
      if (ctx) {
        const closing = ctx;
        ctx = null;
        void closing.close().catch(() => undefined);
      }
    };

    worklet.port.onmessage = (ev) => {
      const m = ev?.data as { t?: string; avgMs?: number; maxMs?: number; error?: string } | null;
      if (!m) return;
      if (m.t === "error") {
        triggerFallback(m.error || "worklet-runtime-error");
        return;
      }
      if (m.t === "metrics") {
        avgFrameMs = Number(m.avgMs || 0);
        maxFrameMs = Number(m.maxMs || 0);
        if (avgFrameMs > EDGE_FRAME_BUDGET_MS) {
          if (overrunSince === null) overrunSince = now();
          else if (now() - overrunSince >= EDGE_OVERRUN_WINDOW_MS) {
            triggerFallback(`cpu-overrun:${avgFrameMs.toFixed(1)}ms`);
          }
        } else {
          overrunSince = null;
        }
      }
    };

    return {
      sourceTrack,
      get outputTrack() { return currentOutputTrack; },
      get rawTapTrack() { return currentRawTapTrack; },
      setMuted(muted: boolean) {
        sourceTrack.enabled = !muted;
        if (activeMode !== "native-fallback") {
          workletOutputTrack.enabled = !muted;
          rawGain.gain.value = muted ? 0 : 1;
          if (rawTapTrack) rawTapTrack.enabled = !muted;
        }
      },
      getMetrics(): EdgeAudioMetrics {
        return {
          requestedMode,
          activeMode,
          fallbackReason,
          avgFrameMs,
          maxFrameMs,
          algorithmicLatencyMs: activeMode === "native-fallback" ? 0 : edgeEnhancerLatencyMs(activeMode),
        };
      },
      async destroy() {
        try { worklet.port.postMessage({ t: "destroy" }); } catch { /* ignore */ }
        try { src.disconnect?.(); } catch { /* ignore */ }
        try { worklet.disconnect?.(); } catch { /* ignore */ }
        try { rawGain.disconnect?.(); } catch { /* ignore */ }
        sourceTrack.stop();
        if (workletOutputTrack !== sourceTrack) workletOutputTrack.stop();
        if (rawTapTrack && rawTapTrack !== sourceTrack) rawTapTrack.stop();
        if (ctx) {
          const closing = ctx;
          ctx = null;
          await closing.close().catch(() => undefined);
        }
      },
    };
  } catch (err) {
    if (ctx) {
      await ctx.close().catch(() => undefined);
      ctx = null;
    }
    const reason = err instanceof Error ? err.message : "edge-init-failed";
    await restoreNativeNs();
    opts.onFallback?.(reason, sourceTrack);
    return passthrough("native-fallback", reason);
  }
}

// Registry linking output MediaStreamTrack -> EdgeAudioHandle so RoomCall mute/switchDevice
// can control both legs without changing Call's public RTCPeerConnection signatures.
const trackHandles = new WeakMap<object, EdgeAudioHandle>();

export function registerEdgeHandle(handle: EdgeAudioHandle): void {
  trackHandles.set(handle.outputTrack, handle);
  trackHandles.set(handle.sourceTrack, handle);
}

export function getEdgeHandle(track: object | null | undefined): EdgeAudioHandle | undefined {
  return track ? trackHandles.get(track) : undefined;
}

export function setStreamMicEnabled(stream: { getAudioTracks(): TrackControlLike[] } | null | undefined, on: boolean): void {
  if (!stream) return;
  for (const t of stream.getAudioTracks()) {
    const h = getEdgeHandle(t);
    if (h) h.setMuted(!on);
    else t.enabled = on;
  }
}

export async function releaseAudioTrack(track: TrackControlLike): Promise<void> {
  const h = getEdgeHandle(track);
  if (h) {
    await h.destroy();
  } else {
    track.stop();
  }
}
