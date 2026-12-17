// Pace-meter checks that ride along with `node test.mjs` (the relay suite preflight runs).
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { Writable } from "node:stream";
import { ffmpegArgs, OVERLAY_X, OVERLAY_Y, withNeonCOverlay } from "./encode.mjs";
import {
  ensureOverlayFifo,
  openOverlayFifoWriter,
  OVERLAY_HEIGHT,
  OVERLAY_WIDTH,
  paceOverlayEnabled,
  preflightOverlayCanvas,
  startOverlayPump,
  TRANSPARENT_1X1_PNG,
  writeOverlayPngToStream,
  writePngBufferToStream,
} from "./neonCOverlayGenerator.mjs";
import { WpmTracker, WPM_CONSTANTS } from "./wpm.mjs";
import { classifySteadiness, NEON_C_TARGETS } from "./neonCStats.mjs";

const PNG_SIG = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]);

function mockStream() {
  const handlers = {};
  let accept = true;
  const writes = [];
  const stream = {
    destroyed: false,
    writableEnded: false,
    closed: false,
    writes,
    on(ev, fn) {
      (handlers[ev] ||= []).push(fn);
      return this;
    },
    emit(ev) {
      for (const fn of handlers[ev] || []) fn();
    },
    write(buf) {
      writes.push(Buffer.from(buf));
      return accept;
    },
    setAccept(v) { accept = v; },
  };
  return stream;
}

export async function runNeonCChecks(ok) {
  // ── backpressure: keep only the newest frame, flush it on drain ──
  {
    const stream = mockStream();
    const a = Buffer.from("frame-a");
    const b = Buffer.from("frame-b");
    const c = Buffer.from("frame-c");
    const d = Buffer.from("frame-d-newest");
    ok(writePngBufferToStream(stream, a) === true, "backpressure: a frame is written while the pipe accepts");
    ok(stream.writes.length === 1 && stream.writes[0].equals(a), "backpressure: the accepted frame is the one passed in");
    stream.setAccept(false);
    ok(writePngBufferToStream(stream, b) === true, "backpressure: the write that fills the pipe is still handed to write()");
    ok(stream.writes.length === 2 && stream.writes[1].equals(b), "backpressure: that filling write is not dropped");
    ok(writePngBufferToStream(stream, c) === false, "backpressure: a frame that arrives while draining is not written yet");
    ok(writePngBufferToStream(stream, d) === false, "backpressure: a newer frame replaces the one waiting");
    ok(stream.writes.length === 2, "backpressure: waiting frames are not queued — only one slot");
    stream.setAccept(true);
    stream.emit("drain");
    ok(stream.writes.length === 3 && stream.writes[2].equals(d), "backpressure: drain writes the newest pending frame, not the dropped one");
    ok(writePngBufferToStream(stream, Buffer.from("frame-e")) === true && stream.writes.length === 4, "backpressure: the pipe accepts again after drain");
  }
  {
    const stream = mockStream();
    stream.destroyed = true;
    ok(writePngBufferToStream(stream, Buffer.from("nope")) === false && stream.writes.length === 0, "backpressure: a destroyed stream accepts nothing");
    stream.destroyed = false;
    stream.closed = true;
    ok(writePngBufferToStream(stream, Buffer.from("nope")) === false && stream.writes.length === 0, "backpressure: a closed stream accepts nothing");
  }
  {
    const handlers = {};
    const stream = {
      destroyed: false,
      writableEnded: false,
      closed: false,
      on(ev, fn) { (handlers[ev] ||= []).push(fn); return this; },
      write() { throw new Error("broken pipe"); },
    };
    ok(writePngBufferToStream(stream, Buffer.from("x")) === false, "backpressure: a throw from write() is contained");
    ok(writePngBufferToStream(stream, Buffer.from("y")) === false, "backpressure: the stream stays closed after a throw");
  }

  // ── opt-in default-off gate & safe-zone geometry ──
  {
    const plain = ffmpegArgs("rtmps://a.rtmps.youtube.com/live2/k", {}).join(" ");
    ok(
      paceOverlayEnabled({}) === false
        && paceOverlayEnabled({ NEON_C_OVERLAY: "" }) === false
        && paceOverlayEnabled({ NEON_C_OVERLAY: "0" }) === false
        && paceOverlayEnabled({ NEON_C_OVERLAY: "false" }) === false
        && paceOverlayEnabled({ NEON_C_OVERLAY: "off" }) === false
        && paceOverlayEnabled({ NEON_C_OVERLAY: "no" }) === false,
      "overlay: paceOverlayEnabled() defaults to false unless explicitly opted in",
    );
    ok(
      paceOverlayEnabled({ NEON_C_OVERLAY: "1" }) === true
        && paceOverlayEnabled({ NEON_C_OVERLAY: "true" }) === true
        && paceOverlayEnabled({ NEON_C_OVERLAY: "on" }) === true
        && paceOverlayEnabled({ NEON_C_OVERLAY: "YES" }) === true,
      "overlay: paceOverlayEnabled() enables only on 1|true|on|yes",
    );
    ok(!plain.includes("image2pipe") && !plain.includes("filter_complex"), "overlay: ffmpegArgs() stays bare until the server adds the PNG");
    const over = withNeonCOverlay(ffmpegArgs("rtmps://a.rtmps.youtube.com/live2/k", {}), "/dev/shm/neon_c_overlay_7.pipe");
    const joined = over.join(" ");
    ok(joined.includes("-f image2pipe -vcodec png -r 1 -i /dev/shm/neon_c_overlay_7.pipe"), "overlay: image2pipe reads the meter fifo at 1 fps");
    ok(
      joined.includes(`overlay=x=${OVERLAY_X}:y=${OVERLAY_Y}:eof_action=repeat`)
        && !joined.includes("shortest=1")
        && OVERLAY_Y + OVERLAY_HEIGHT <= 960,
      `overlay: strip sits at x=${OVERLAY_X}, y=${OVERLAY_Y}..${OVERLAY_Y + OVERLAY_HEIGHT} (above y=960 YouTube controls safe zone) without shortest=1`,
    );
    ok(!over.includes("0:v:0") && over.includes("[outv]"), "overlay: the composited picture replaces the raw video map");
    ok(/-c:v libx264/.test(joined) && /-b:v 10000k/.test(joined), "overlay: the shipping H.264 rate control stays");
  }

  // ── preflight check & mid-stream render failure heartbeat ──
  {
    const failed = preflightOverlayCanvas({ loader: () => { throw new Error("missing @napi-rs/canvas"); } });
    ok(failed.ok === false && /missing @napi-rs\/canvas/.test(failed.reason), "overlay: preflightOverlayCanvas reports missing canvas cleanly");
    const badPng = preflightOverlayCanvas({ loader: () => ({ createCanvas: () => ({ toBuffer: () => Buffer.from("not-a-png") }) }) });
    ok(badPng.ok === false, "overlay: preflightOverlayCanvas rejects invalid PNG output");

    const stream = mockStream();
    const tr = new WpmTracker();
    const stop = startOverlayPump(stream, tr, () => 60_000, {
      renderFrame: () => { throw new Error("canvas crashed mid-stream"); },
    });
    stop();
    ok(
      stream.writes.length >= 1 && stream.writes[0].equals(TRANSPARENT_1X1_PNG) && stream.writes[0].subarray(0, 8).equals(PNG_SIG),
      "overlay: startOverlayPump writes a 1×1 transparent PNG heartbeat instead of 0 bytes when render throws",
    );
  }

  // ── FIFO ENXIO race: delayed reader (>1.5 s) & abort signal ──
  {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), "relay-fifo-test-"));
    const fifoPath = path.join(tmpDir, "overlay.pipe");
    let fifoCreated = false;
    try {
      ensureOverlayFifo(fifoPath);
      fifoCreated = true;
    } catch {
      console.log("SKIP  FIFO ENXIO race check (mkfifo unavailable)");
    }
    if (fifoCreated) {
      // 1. Reader opens after 1.6 s (> old 1.0 s ENXIO timeout) — writer must wait and succeed.
      let readerStream = null;
      const writerPromise = openOverlayFifoWriter(fifoPath, { timeoutMs: 5000, delayMs: 25 });
      const readPromise = new Promise((resolve, reject) => {
        setTimeout(() => {
          try {
            readerStream = fs.createReadStream(fifoPath);
            const chunks = [];
            readerStream.on("data", (c) => chunks.push(c));
            readerStream.on("end", () => resolve(Buffer.concat(chunks)));
            readerStream.on("error", reject);
          } catch (err) {
            reject(err);
          }
        }, 1600);
      });
      let writerStream = null;
      let received = Buffer.alloc(0);
      try {
        writerStream = await writerPromise;
        writePngBufferToStream(writerStream, TRANSPARENT_1X1_PNG);
        writerStream.end();
        received = await readPromise;
      } finally {
        try { writerStream?.destroy(); } catch { /* gone */ }
        try { readerStream?.destroy(); } catch { /* gone */ }
      }
      ok(received.equals(TRANSPARENT_1X1_PNG), "overlay: openOverlayFifoWriter survives >1.5 s delayed reader open without ENXIO deadlock");

      // 2. AbortSignal cancels openOverlayFifoWriter promptly when ffmpeg exits before opening FIFO.
      const ctrl = new AbortController();
      const t0 = Date.now();
      setTimeout(() => ctrl.abort(), 100);
      let abortedCode = "";
      try {
        await openOverlayFifoWriter(fifoPath, { timeoutMs: 30_000, delayMs: 25, signal: ctrl.signal });
      } catch (err) {
        abortedCode = err?.code || "";
      }
      ok(abortedCode === "ABORT_ERR" && Date.now() - t0 < 1500, "overlay: openOverlayFifoWriter aborts promptly when signal fires");
    }
    try { fs.rmSync(tmpDir, { recursive: true, force: true }); } catch { /* fine */ }
  }

  // ── unified targets (Mean 150 / 117–183, Std 18 / 12–24) ──
  ok(
    NEON_C_TARGETS.pace.targetCenter === WPM_CONSTANTS.MEAN_TARGET
      && NEON_C_TARGETS.pace.zoneLow === WPM_CONSTANTS.MEAN_GREEN_MIN
      && NEON_C_TARGETS.pace.zoneHigh === WPM_CONSTANTS.MEAN_GREEN_MAX
      && NEON_C_TARGETS.steadiness.medianCenter === WPM_CONSTANTS.STD_TARGET
      && NEON_C_TARGETS.steadiness.engagingLow === WPM_CONSTANTS.STD_GREEN_MIN
      && NEON_C_TARGETS.steadiness.engagingHigh === WPM_CONSTANTS.STD_GREEN_MAX,
    "stats: NEON_C_TARGETS matches shared Mean 150 (117–183) and Std 18 (12–24)",
  );
  ok(classifySteadiness(11) === "monotone" && classifySteadiness(12) === "engaging" && classifySteadiness(24) === "engaging" && classifySteadiness(25) === "erratic", "stats: classifySteadiness edges match 12 / 24");

  // ── one PNG, when the canvas package is installed ──
  const tr = new WpmTracker();
  for (let i = 0; i < 6; i++) tr.addWords(25, i * 10_000);
  const snap = tr.snapshot(60_000);
  const sink = new Writable({
    write(chunk, _enc, cb) { sink.bytes = Buffer.concat([sink.bytes || Buffer.alloc(0), chunk]); cb(); },
  });
  try {
    const wrote = writeOverlayPngToStream(sink, snap);
    const png = sink.bytes;
    ok(wrote === true && png && png.length > 32 && png.subarray(0, 8).equals(PNG_SIG), "overlay: a meter frame is a PNG");
    ok(OVERLAY_WIDTH === 1280 && OVERLAY_HEIGHT === 148, "overlay: the frame is the 1280×148 lower third");
  } catch (err) {
    const missing = err && (err.code === "MODULE_NOT_FOUND" || /napi-rs\/canvas|Cannot find module/.test(String(err.message || err)));
    if (missing) ok(true, "overlay: PNG render skipped (canvas package not installed)");
    else ok(false, `overlay: PNG render failed (${err instanceof Error ? err.message : err})`);
  }
}
