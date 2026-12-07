// The relay's self-test — what WordPress asks for ~30 minutes before an episode (AQ\CastRelay).
// It proves, on the relay's own CPU, that the production encode keeps up in real time:
//
//   ffmpeg #1  a 1080p30 camera-like source (moving test pattern + grain + a tone), paced in real
//              time (-re), encoded the way Chrome sends it (H.264 + Opus in Matroska)
//      │ pipe
//   ffmpeg #2  THE production encode (encode.mjs: x264 CBR 10 Mbit/s, AAC 320k, FLV)
//      │ rtmp://127.0.0.1 (never leaves the machine)
//   ffmpeg #3  an RTMP listener standing in for YouTube, counting the frames it receives
//
// Pass = the stand-in received ≥ 97% of the frames and the encode finished within 3 s of the
// source (a CPU that cannot keep up falls further behind every second, so it finishes late).
import { spawn } from "node:child_process";
import { ffmpegArgs } from "./encode.mjs";

export const SELFTEST_SECONDS = 8;

export function selfTest({ ffmpeg = "ffmpeg", seconds = SELFTEST_SECONDS, port = 19351 } = {}) {
  return new Promise((resolve) => {
    const expected = Math.round(seconds * 30);
    const url = `rtmp://127.0.0.1:${port}/live2/selftest`;
    const t0 = Date.now();
    let sinkLog = "", encLog = "", srcErr = "", done = false, encEnd = 0;
    const kill = (p) => { try { p.kill("SIGKILL"); } catch { /* gone */ } };
    const sink = spawn(ffmpeg, ["-hide_banner", "-loglevel", "info", "-listen", "1", "-timeout", String(seconds + 20), "-i", url, "-f", "null", "-"], { stdio: ["ignore", "ignore", "pipe"] });
    sink.stderr.on("data", (d) => { sinkLog = (sinkLog + String(d)).slice(-20000); });
    let src = null, enc = null;
    const finish = (note) => {
      if (done) return; done = true;
      clearTimeout(guard);
      [src, enc, sink].forEach((p) => p && kill(p));
      const frames = Number((sinkLog.match(/frame=\s*(\d+)/g) || []).pop()?.replace(/\D/g, "") || 0);
      const encodeS = encEnd ? (encEnd - t0) / 1000 : 0;
      const video = /Video: h264 \(High\)/.test(sinkLog) && /1920x1080/.test(sinkLog);
      const ok = !note && video && frames >= Math.floor(expected * 0.97) && encodeS > 0 && encodeS <= seconds + 3 + 1.5;
      resolve({ ok, frames, expected, seconds, encode_s: Math.round(encodeS * 10) / 10, h264_1080p: video,
        note: note || (ok ? "kept up in real time" : !video ? "the stand-in got no 1080p H.264" : frames < Math.floor(expected * 0.97) ? "frames were lost" : "the encode fell behind real time") });
    };
    const guard = setTimeout(() => finish("timed out"), (seconds + 25) * 1000);
    // Let the listener bind before anything connects to it.
    setTimeout(() => {
      if (done) return;
      src = spawn(ffmpeg, ["-hide_banner", "-loglevel", "error", "-re",
        "-f", "lavfi", "-i", `testsrc2=size=1920x1080:rate=30,noise=alls=10:allf=t+u`,
        "-f", "lavfi", "-i", "sine=frequency=440:sample_rate=48000",
        "-t", String(seconds), "-c:v", "libx264", "-preset", "ultrafast", "-tune", "zerolatency", "-b:v", "6M",
        "-c:a", "libopus", "-b:a", "128k", "-ac", "2", "-f", "matroska", "pipe:1"], { stdio: ["ignore", "pipe", "pipe"] });
      src.stderr.on("data", (d) => { srcErr += String(d); });
      enc = spawn(ffmpeg, ffmpegArgs(url), { stdio: ["pipe", "ignore", "pipe"] });
      enc.stderr.on("data", (d) => { encLog = (encLog + String(d)).slice(-4000); });
      enc.stdin.on("error", () => { /* encoder gone; its exit decides */ });
      src.stdout.pipe(enc.stdin);
      src.on("error", () => finish("could not start ffmpeg"));
      enc.on("error", () => finish("could not start ffmpeg"));
      enc.on("exit", (code) => {
        encEnd = Date.now();
        if (code !== 0) { finish(`the encoder exited with ${code}: ${encLog.trim().split("\n").pop()?.slice(0, 160) || ""}`); return; }
        // The listener closes when the publisher does; give it a moment to print its last count.
        sink.on("exit", () => finish(""));
        setTimeout(() => finish(""), 3000);
      });
    }, 700);
  });
}
