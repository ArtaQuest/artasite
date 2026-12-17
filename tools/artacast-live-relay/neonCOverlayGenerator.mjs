// 1280×148 pace/steadiness lower-third for the CPU ffmpeg relay.
// One module-scoped canvas, reused every tick. While destStream.write reports
// backpressure, only the newest PNG is kept and written on 'drain'.
import { createRequire } from "node:module";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { WPM_CONSTANTS } from "./wpm.mjs";

const require = createRequire(import.meta.url);

export const OVERLAY_WIDTH = 1280;
export const OVERLAY_HEIGHT = 148;

const PNG_SIG = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]);

/** Minimal valid 1×1 transparent RGBA PNG used as a heartbeat if rendering fails mid-stream. */
export const TRANSPARENT_1X1_PNG = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==",
  "base64",
);

/** Pace meters are opt-in: enabled only when NEON_C_OVERLAY is 1, true, on, or yes. */
export function paceOverlayEnabled(env = process.env) {
  const v = String(env.NEON_C_OVERLAY ?? "").trim().toLowerCase();
  return v === "1" || v === "true" || v === "on" || v === "yes";
}

const YIN_BLUE = "#42A6FF";
const YANG_ORANGE = "#FFA642";

let sharedCanvas = null;
let sharedCtx = null;

function ensureCanvas() {
  if (sharedCtx) return sharedCtx;
  const { createCanvas, GlobalFonts } = require("@napi-rs/canvas");
  const fonts = path.join(
    path.dirname(fileURLToPath(import.meta.url)),
    "../../wp-content/plugins/aquest/assets/fonts",
  );
  const bold = path.join(fonts, "Inter-Bold.ttf");
  const regular = path.join(fonts, "Inter-Regular.ttf");
  // Montserrat is loaded in the SPA from the font host. The relay image only
  // ships Inter, so the numeric readout uses Inter Bold under both family names.
  if (fs.existsSync(bold) && GlobalFonts) {
    GlobalFonts.registerFromPath(bold, "Montserrat");
    GlobalFonts.registerFromPath(bold, "Inter");
  }
  if (fs.existsSync(regular) && GlobalFonts) {
    GlobalFonts.registerFromPath(regular, "Inter");
  }
  sharedCanvas = createCanvas(OVERLAY_WIDTH, OVERLAY_HEIGHT);
  sharedCtx = sharedCanvas.getContext("2d");
  return sharedCtx;
}

/**
 * Preflight check that `@napi-rs/canvas` loads and encodes a 1×1 PNG cleanly.
 * Must be called before creating the overlay FIFO or adding `-i <fifo>` to ffmpeg.
 */
export function preflightOverlayCanvas({ loader } = {}) {
  try {
    const mod = loader ? loader() : require("@napi-rs/canvas");
    if (!mod || typeof mod.createCanvas !== "function") {
      return { ok: false, reason: "@napi-rs/canvas createCanvas is unavailable" };
    }
    const probe = mod.createCanvas(1, 1);
    const png = probe.toBuffer("image/png");
    if (!Buffer.isBuffer(png) || png.length < 8 || !png.subarray(0, 8).equals(PNG_SIG)) {
      return { ok: false, reason: "@napi-rs/canvas 1x1 PNG encode failed" };
    }
    if (!loader) ensureCanvas();
    return { ok: true };
  } catch (err) {
    return { ok: false, reason: err instanceof Error ? err.message : String(err) };
  }
}

function mapAngle(val, min, max) {
  const clamped = Math.max(min, Math.min(max, val));
  return -115 + ((clamped - min) / (max - min)) * 230;
}

function degToRad(deg) {
  return ((deg - 90) * Math.PI) / 180;
}

function drawArc(ctx, cx, cy, r, startDeg, endDeg, color, width = 8) {
  ctx.beginPath();
  ctx.arc(cx, cy, r, degToRad(startDeg), degToRad(endDeg));
  ctx.strokeStyle = color;
  ctx.lineWidth = width;
  ctx.lineCap = "butt";
  ctx.stroke();
}

/**
 * Per-stream backpressure. `pending` is the single newest frame that arrived
 * while `write()` returned false. It is the only buffer; older frames are replaced.
 */
const streamStates = new WeakMap();

function getOrAttachStreamState(destStream) {
  let state = streamStates.get(destStream);
  if (state) return state;

  state = {
    draining: false,
    closed: Boolean(destStream.destroyed || destStream.writableEnded || destStream.closed),
    pending: null,
  };
  streamStates.set(destStream, state);

  const markClosed = () => {
    state.closed = true;
    state.draining = false;
    state.pending = null;
  };

  destStream.on("drain", () => {
    if (state.closed) return;
    state.draining = false;
    const next = state.pending;
    state.pending = null;
    if (!next) return;
    try {
      const canContinue = destStream.write(next);
      if (!canContinue) state.draining = true;
    } catch {
      state.closed = true;
      state.draining = false;
      state.pending = null;
    }
  });
  destStream.on("error", markClosed);
  destStream.on("close", markClosed);
  destStream.on("finish", markClosed);

  return state;
}

function streamBlocked(destStream, state) {
  return Boolean(
    state.closed
    || destStream.destroyed
    || destStream.writableEnded
    || destStream.closed,
  );
}

/**
 * Writes one PNG. Returns true when the bytes were handed to `write()`.
 * While a previous write is waiting for 'drain', keeps only `pngBuffer` and
 * returns false — that buffer is written from the drain handler.
 */
export function writePngBufferToStream(destStream, pngBuffer) {
  const state = getOrAttachStreamState(destStream);
  if (streamBlocked(destStream, state)) {
    state.closed = true;
    state.pending = null;
    state.draining = false;
    return false;
  }

  if (state.draining) {
    state.pending = pngBuffer;
    return false;
  }

  try {
    const canContinue = destStream.write(pngBuffer);
    if (!canContinue) state.draining = true;
    return true;
  } catch {
    state.closed = true;
    state.draining = false;
    state.pending = null;
    return false;
  }
}

/**
 * Renders the lower-third and returns a PNG buffer.
 * Driven directly by the combined 60 s WpmTracker snapshot (Mean 150 / Std 18).
 */
export function renderCombinedOverlayPng(snap) {
  const ctx = ensureCanvas();
  ctx.clearRect(0, 0, OVERLAY_WIDTH, OVERLAY_HEIGHT);

  // Lower-third pill backdrop
  ctx.fillStyle = "rgba(12, 14, 20, 0.86)";
  ctx.fillRect(0, 0, OVERLAY_WIDTH, OVERLAY_HEIGHT);

  const meanVal = Number.isFinite(snap?.mean) ? snap.mean : 0;
  const stdVal = snap?.std !== null && snap?.std !== undefined && Number.isFinite(snap.std) ? snap.std : null;
  const meanInGreen = snap?.meanZone === "green";
  const stdInGreen = snap?.stdZone === "green";

  const drawGauge = (cx, cy, label, valueText, subText, val, min, max, greenMin, greenMax, target, inGreen) => {
    const r = 42;
    drawArc(ctx, cx, cy, r, -115, 115, "rgba(30, 32, 40, 0.95)", 8);
    drawArc(ctx, cx, cy, r, mapAngle(greenMin, min, max), mapAngle(greenMax, min, max), "rgba(66, 166, 255, 0.55)", 8);
    const tickRad = degToRad(mapAngle(target, min, max));
    ctx.beginPath();
    ctx.moveTo(cx + (r - 6) * Math.cos(tickRad), cy + (r - 6) * Math.sin(tickRad));
    ctx.lineTo(cx + (r + 6) * Math.cos(tickRad), cy + (r + 6) * Math.sin(tickRad));
    ctx.strokeStyle = "#F4F4F5";
    ctx.lineWidth = 2;
    ctx.stroke();

    if (val !== null) {
      const needleRad = degToRad(mapAngle(val, min, max));
      ctx.beginPath();
      ctx.moveTo(cx - 5 * Math.cos(needleRad), cy - 5 * Math.sin(needleRad));
      ctx.lineTo(cx + (r - 3) * Math.cos(needleRad), cy + (r - 3) * Math.sin(needleRad));
      ctx.strokeStyle = inGreen ? YIN_BLUE : YANG_ORANGE;
      ctx.lineWidth = 3;
      ctx.lineCap = "round";
      ctx.stroke();
    }

    ctx.fillStyle = "#F4F4F5";
    ctx.font = "bold 22px Montserrat, Inter, sans-serif";
    ctx.textAlign = "center";
    ctx.fillText(valueText, cx, cy + 8);
    ctx.fillStyle = "#A1A1AA";
    ctx.font = "bold 12px Inter, sans-serif";
    ctx.fillText(label, cx, cy + 28);
    ctx.fillText(subText, cx, cy + 44);
  };

  drawGauge(
    440, 74,
    `MEAN (${WPM_CONSTANTS.MEAN_GREEN_MIN}-${WPM_CONSTANTS.MEAN_GREEN_MAX})`,
    `${meanVal}`,
    `TARGET ${WPM_CONSTANTS.MEAN_TARGET} WPM`,
    meanVal,
    70, 230,
    WPM_CONSTANTS.MEAN_GREEN_MIN, WPM_CONSTANTS.MEAN_GREEN_MAX, WPM_CONSTANTS.MEAN_TARGET,
    meanInGreen,
  );
  drawGauge(
    840, 74,
    `STD (${WPM_CONSTANTS.STD_GREEN_MIN}-${WPM_CONSTANTS.STD_GREEN_MAX})`,
    stdVal === null ? "--" : stdVal.toFixed(1),
    `TARGET ${WPM_CONSTANTS.STD_TARGET} WPM`,
    stdVal,
    0, 50,
    WPM_CONSTANTS.STD_GREEN_MIN, WPM_CONSTANTS.STD_GREEN_MAX, WPM_CONSTANTS.STD_TARGET,
    stdInGreen,
  );

  return sharedCanvas.toBuffer("image/png");
}

export function writeOverlayPngToStream(destStream, snap) {
  const state = getOrAttachStreamState(destStream);
  if (streamBlocked(destStream, state)) {
    state.closed = true;
    state.pending = null;
    return false;
  }
  const pngBuffer = renderCombinedOverlayPng(snap);
  return writePngBufferToStream(destStream, pngBuffer);
}

export function ensureOverlayFifo(pipePath) {
  if (fs.existsSync(pipePath)) {
    if (!fs.statSync(pipePath).isFIFO()) {
      throw new Error(`${pipePath} exists and is not a fifo`);
    }
    return;
  }
  fs.mkdirSync(path.dirname(pipePath), { recursive: true });
  const mk = spawnSync("mkfifo", [pipePath], { encoding: "utf8" });
  if (mk.status !== 0) {
    throw new Error(mk.stderr || `mkfifo ${pipePath} failed`);
  }
}

/**
 * Opens the write end of a fifo without blocking the event loop. Retries on ENXIO while
 * ffmpeg finishes probing pipe:0 before opening the read end (up to 30 s by default, or
 * until `signal` aborts).
 */
export function openOverlayFifoWriter(
  pipePath,
  { timeoutMs = 30_000, delayMs = 25, attempts, signal } = {},
) {
  return new Promise((resolve, reject) => {
    const deadline = Date.now() + Math.max(0, timeoutMs);
    let tries = 0;
    let timer = null;
    let settled = false;

    const cleanup = () => {
      if (timer) {
        clearTimeout(timer);
        timer = null;
      }
      if (signal) signal.removeEventListener("abort", onAbort);
    };

    const fail = (err) => {
      if (settled) return;
      settled = true;
      cleanup();
      reject(err);
    };

    const onAbort = () => {
      const err = new Error("overlay fifo open aborted");
      err.code = "ABORT_ERR";
      fail(err);
    };

    if (signal?.aborted) {
      onAbort();
      return;
    }
    if (signal) signal.addEventListener("abort", onAbort, { once: true });

    const tryOpen = () => {
      if (settled) return;
      if (signal?.aborted) {
        onAbort();
        return;
      }
      tries += 1;
      try {
        const fd = fs.openSync(pipePath, fs.constants.O_WRONLY | fs.constants.O_NONBLOCK);
        settled = true;
        cleanup();
        resolve(fs.createWriteStream(null, { fd, autoClose: true }));
      } catch (err) {
        const retryable = err && err.code === "ENXIO";
        const exhausted = typeof attempts === "number"
          ? tries >= attempts
          : Date.now() >= deadline;
        if (!retryable || exhausted) {
          fail(err);
          return;
        }
        timer = setTimeout(tryOpen, delayMs);
        if (typeof timer.unref === "function") timer.unref();
      }
    };
    tryOpen();
  });
}

/**
 * 1 Hz pump driven by the combined WpmTracker. First frame is written immediately so
 * ffmpeg's image2pipe input does not wait a full second. If rendering fails mid-stream,
 * writes the last good PNG (or a 1×1 transparent PNG heartbeat) so ffmpeg never stalls
 * on an empty FIFO descriptor.
 */
export function startOverlayPump(
  destStream,
  wpmTracker,
  nowMs = () => Date.now(),
  { renderFrame = renderCombinedOverlayPng } = {},
) {
  let lastGoodPng = TRANSPARENT_1X1_PNG;
  const tick = () => {
    try {
      const now = nowMs();
      const pngBuffer = renderFrame(wpmTracker.snapshot(now));
      if (Buffer.isBuffer(pngBuffer) && pngBuffer.length >= 8 && pngBuffer.subarray(0, 8).equals(PNG_SIG)) {
        lastGoodPng = pngBuffer;
      }
      writePngBufferToStream(destStream, lastGoodPng);
    } catch {
      /* feed cached PNG / 1×1 transparent heartbeat so image2pipe never stalls on 0 bytes */
      writePngBufferToStream(destStream, lastGoodPng);
    }
  };
  tick();
  const timer = setInterval(tick, 1000);
  if (typeof timer.unref === "function") timer.unref();
  return () => clearInterval(timer);
}
