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

/** Pace meters are on unless NEON_C_OVERLAY is 0, false, off, or no. */
export function paceOverlayEnabled(env = process.env) {
  const v = String(env.NEON_C_OVERLAY ?? "").trim().toLowerCase();
  return v !== "0" && v !== "false" && v !== "off" && v !== "no";
}

const YIN_BLUE = "#42A6FF";
const YANG_ORANGE = "#FFA642";
const RARE_PURPLE = "#A642FF";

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

function drawBroadcastMeter(ctx, cx, cy, kind, snap) {
  const r = 42;
  const isPace = kind === "pace";
  const val = isPace ? snap.emaMeanWpm : snap.emaStdWpm;
  const inZone = isPace ? snap.paceInZone : snap.steadinessInZone;
  const inZonePct = isPace ? snap.paceInZonePct : snap.steadinessInZonePct;
  const min = isPace ? NEON_C_TARGETS.pace.min : NEON_C_TARGETS.steadiness.min;
  const max = isPace ? NEON_C_TARGETS.pace.max : NEON_C_TARGETS.steadiness.max;
  const activeColor = inZone ? YIN_BLUE : YANG_ORANGE;

  drawArc(ctx, cx, cy, r, -115, 115, "rgba(30, 32, 40, 0.95)", 8);

  if (isPace) {
    drawArc(
      ctx, cx, cy, r,
      mapAngle(NEON_C_TARGETS.pace.zoneLow, min, max),
      mapAngle(NEON_C_TARGETS.pace.zoneHigh, min, max),
      "rgba(66, 166, 255, 0.45)",
      8,
    );
    const tickRad = degToRad(mapAngle(NEON_C_TARGETS.pace.targetCenter, min, max));
    ctx.beginPath();
    ctx.moveTo(cx + (r - 6) * Math.cos(tickRad), cy + (r - 6) * Math.sin(tickRad));
    ctx.lineTo(cx + (r + 6) * Math.cos(tickRad), cy + (r + 6) * Math.sin(tickRad));
    ctx.strokeStyle = "#F4F4F5";
    ctx.lineWidth = 2;
    ctx.stroke();
  } else {
    drawArc(ctx, cx, cy, r, -115, mapAngle(NEON_C_TARGETS.steadiness.acceptableLow, min, max), "rgba(255, 166, 66, 0.35)", 8);
    drawArc(ctx, cx, cy, r, mapAngle(NEON_C_TARGETS.steadiness.acceptableHigh, min, max), 115, "rgba(255, 166, 66, 0.35)", 8);
    drawArc(
      ctx, cx, cy, r,
      mapAngle(NEON_C_TARGETS.steadiness.acceptableLow, min, max),
      mapAngle(NEON_C_TARGETS.steadiness.acceptableHigh, min, max),
      "rgba(113, 113, 122, 0.5)",
      8,
    );
    drawArc(
      ctx, cx, cy, r,
      mapAngle(NEON_C_TARGETS.steadiness.engagingLow, min, max),
      mapAngle(NEON_C_TARGETS.steadiness.engagingHigh, min, max),
      "rgba(66, 166, 255, 0.58)",
      8,
    );
    const tickRad = degToRad(mapAngle(NEON_C_TARGETS.steadiness.medianCenter, min, max));
    ctx.beginPath();
    ctx.moveTo(cx + (r - 6) * Math.cos(tickRad), cy + (r - 6) * Math.sin(tickRad));
    ctx.lineTo(cx + (r + 6) * Math.cos(tickRad), cy + (r + 6) * Math.sin(tickRad));
    ctx.strokeStyle = "#F4F4F5";
    ctx.lineWidth = 2;
    ctx.stroke();
  }

  const needleRad = degToRad(mapAngle(val, min, max));
  ctx.beginPath();
  ctx.moveTo(cx - 5 * Math.cos(needleRad), cy - 5 * Math.sin(needleRad));
  ctx.lineTo(cx + (r - 3) * Math.cos(needleRad), cy + (r - 3) * Math.sin(needleRad));
  ctx.strokeStyle = activeColor;
  ctx.lineWidth = 3;
  ctx.lineCap = "round";
  ctx.stroke();

  ctx.beginPath();
  ctx.arc(cx, cy, 4.5, 0, Math.PI * 2);
  ctx.fillStyle = activeColor;
  ctx.fill();

  ctx.font = "700 11px Inter, sans-serif";
  ctx.fillStyle = "#A1A1AA";
  ctx.textAlign = "center";
  ctx.fillText(isPace ? "PACE" : "STEADINESS", cx, cy - r - 11);

  ctx.font = "700 18px Montserrat, sans-serif";
  ctx.fillStyle = "#FAFAFA";
  ctx.fillText(`${Math.round(val)}`, cx, cy + 22);

  ctx.font = "600 11px Inter, sans-serif";
  ctx.fillStyle = activeColor;
  const subLabel = isPace
    ? `${inZonePct}% IN ZONE`
    : snap.steadinessZoneState === "engaging"
      ? `ENGAGING · ${inZonePct}%`
      : snap.steadinessZoneState === "monotone"
        ? `MONOTONE · ${inZonePct}%`
        : snap.steadinessZoneState === "erratic"
          ? `ERRATIC · ${inZonePct}%`
          : `ACCEPTABLE · ${inZonePct}%`;
  ctx.fillText(subLabel, cx, cy + 37);
}

function renderOverlayPng(host, guest) {
  const ctx = ensureCanvas();
  ctx.clearRect(0, 0, OVERLAY_WIDTH, OVERLAY_HEIGHT);

  ctx.fillStyle = "rgba(10, 11, 16, 0.86)";
  ctx.beginPath();
  ctx.roundRect(36, 10, 390, 126, 14);
  ctx.fill();
  ctx.strokeStyle = host.bothInZone ? RARE_PURPLE : "rgba(63, 63, 70, 0.85)";
  ctx.lineWidth = host.bothInZone ? 2 : 1.25;
  ctx.stroke();

  ctx.font = "700 12px Inter, sans-serif";
  ctx.fillStyle = host.bothInZone ? RARE_PURPLE : "#E4E4E7";
  ctx.textAlign = "left";
  ctx.fillText(host.bothInZone ? "HOST · IN SYNC" : "HOST", 54, 30);

  drawBroadcastMeter(ctx, 142, 82, "pace", host);
  drawBroadcastMeter(ctx, 320, 82, "steadiness", host);

  ctx.fillStyle = "rgba(10, 11, 16, 0.86)";
  ctx.beginPath();
  ctx.roundRect(854, 10, 390, 126, 14);
  ctx.fill();
  ctx.strokeStyle = guest.bothInZone ? RARE_PURPLE : "rgba(63, 63, 70, 0.85)";
  ctx.lineWidth = guest.bothInZone ? 2 : 1.25;
  ctx.stroke();

  ctx.font = "700 12px Inter, sans-serif";
  ctx.fillStyle = guest.bothInZone ? RARE_PURPLE : "#E4E4E7";
  ctx.textAlign = "right";
  ctx.fillText(guest.bothInZone ? "IN SYNC · GUEST" : "GUEST", 1226, 30);

  drawBroadcastMeter(ctx, 960, 82, "steadiness", guest);
  drawBroadcastMeter(ctx, 1138, 82, "pace", guest);

  return sharedCanvas.toBuffer("image/png");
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
 * Renders the lower-third and writes it. Under backpressure the render still
 * happens so the frame flushed on 'drain' is the newest one, not a dropped tick.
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
 * Opens the write end of a fifo without blocking the event loop. Retries while
 * ffmpeg has not opened the read end yet (ENXIO on a non-blocking open).
 */
export function openOverlayFifoWriter(pipePath, { attempts = 50, delayMs = 20 } = {}) {
  return new Promise((resolve, reject) => {
    const tryOpen = (left) => {
      try {
        const fd = fs.openSync(pipePath, fs.constants.O_WRONLY | fs.constants.O_NONBLOCK);
        resolve(fs.createWriteStream(null, { fd, autoClose: true }));
      } catch (err) {
        if (left <= 1) {
          reject(err);
          return;
        }
        setTimeout(() => tryOpen(left - 1), delayMs);
      }
    };
    tryOpen(attempts);
  });
}

/** 1 Hz pump driven by the combined WpmTracker. First frame is written immediately so ffmpeg's image2pipe input does not wait a full second. */
export function startOverlayPump(destStream, wpmTracker, nowMs = () => Date.now()) {
  const tick = () => {
    try {
      const now = nowMs();
      writeOverlayPngToStream(destStream, wpmTracker.snapshot(now));
    } catch {
      /* a failed frame must not take the encode down */
    }
  };
  tick();
  const timer = setInterval(tick, 1000);
  if (typeof timer.unref === "function") timer.unref();
  return () => clearInterval(timer);
}
