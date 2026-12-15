// Pace-meter checks that ride along with `node test.mjs` (the relay suite preflight runs).
import { Writable } from "node:stream";
import { ffmpegArgs, withNeonCOverlay } from "./encode.mjs";
import { writePngBufferToStream, writeOverlayPngToStream, OVERLAY_WIDTH, OVERLAY_HEIGHT, paceOverlayEnabled } from "./neonCOverlayGenerator.mjs";
import { WpmTracker, WPM_CONSTANTS } from "./wpm.mjs";
import { classifySteadiness, NEON_C_TARGETS } from "./neonCStats.mjs";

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

  // ── the opt-in graph does not change the default encode ──
  {
    const plain = ffmpegArgs("rtmps://a.rtmps.youtube.com/live2/k", {}).join(" ");
    ok(paceOverlayEnabled({}) === true && paceOverlayEnabled({ NEON_C_OVERLAY: "0" }) === false, "overlay: meters are on unless NEON_C_OVERLAY is 0");
    ok(!plain.includes("image2pipe") && !plain.includes("filter_complex"), "overlay: ffmpegArgs() stays bare until the server adds the PNG");
    const over = withNeonCOverlay(ffmpegArgs("rtmps://a.rtmps.youtube.com/live2/k", {}), "/dev/shm/neon_c_overlay_7.pipe");
    const joined = over.join(" ");
    ok(joined.includes("-f image2pipe -vcodec png -r 1 -i /dev/shm/neon_c_overlay_7.pipe"), "overlay: image2pipe reads the meter fifo at 1 fps");
    ok(joined.includes("overlay=x=320:y=932:eof_action=repeat") && !joined.includes("shortest=1"), "overlay: the strip is centered on 1080p and a stalled pipe does not end the show");
    ok(!over.includes("0:v:0") && over.includes("[outv]"), "overlay: the composited picture replaces the raw video map");
    ok(/-c:v libx264/.test(joined) && /-b:v 10000k/.test(joined), "overlay: the shipping H.264 rate control stays");
  }

  // ── unified TEDx targets (Mean 150 / 120–180, Std 27 / 24–32) ──
  ok(
    NEON_C_TARGETS.pace.targetCenter === WPM_CONSTANTS.MEAN_TARGET
      && NEON_C_TARGETS.pace.zoneLow === WPM_CONSTANTS.MEAN_GREEN_MIN
      && NEON_C_TARGETS.pace.zoneHigh === WPM_CONSTANTS.MEAN_GREEN_MAX
      && NEON_C_TARGETS.steadiness.medianCenter === WPM_CONSTANTS.STD_TARGET
      && NEON_C_TARGETS.steadiness.engagingLow === WPM_CONSTANTS.STD_GREEN_MIN
      && NEON_C_TARGETS.steadiness.engagingHigh === WPM_CONSTANTS.STD_GREEN_MAX,
    "stats: NEON_C_TARGETS matches shared Mean 150 (120–180) and Std 27 (24–32)",
  );
  ok(
    classifySteadiness(23) === "monotone"
      && classifySteadiness(24) === "engaging"
      && classifySteadiness(32) === "engaging"
      && classifySteadiness(33) === "erratic",
    "stats: classifySteadiness edges match 24 / 32",
  );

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
    ok(wrote === true && png && png.length > 32 && png.subarray(0, 8).equals(Buffer.from([137, 80, 78, 71, 13, 10, 26, 10])), "overlay: a meter frame is a PNG");
    ok(OVERLAY_WIDTH === 1280 && OVERLAY_HEIGHT === 148, "overlay: the frame is the 1280×148 lower third");
  } catch (err) {
    const missing = err && (err.code === "MODULE_NOT_FOUND" || /napi-rs\/canvas|Cannot find module/.test(String(err.message || err)));
    if (missing) ok(true, "overlay: PNG render skipped (canvas package not installed)");
    else ok(false, `overlay: PNG render failed (${err instanceof Error ? err.message : err})`);
  }
}
