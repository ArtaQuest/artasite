#!/usr/bin/env node
// 4-vCPU (Standard_D4s_v4) CPU & RTF benchmark + GO/NO-GO gate for audio_enhancer_worker.py.
//
// Usage:
//   node bench-audio.mjs [--speakers 2] [--sweep 1,2,3] [--seconds 30] [--backend df3|rnnoise|stub]
//                        [--with-x264] [--video-recording <path.webm>] [--realtime]
//                        [--max-rtf 0.65] [--max-cpu 60] [--allow-fallback]
//
// Gate (docs/ARTACAST-AUDIO.md section 12):
//   GO iff every tested speaker count exits 0, returns all expected PCM bytes, honors the requested
//   backend (unless --allow-fallback), holds aggregate wall-clock RTF & p95 RTF <= --max-rtf
//   (default 0.65), and (when --with-x264 or --video-recording or --check-cpu is active) keeps the
//   video load process healthy and holds VM CPU p95 <= --max-cpu (60%).
import { spawn } from "node:child_process";
import { readFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

const dir = path.dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const hasFlag = (k) => args.includes(k);
const getArg = (k, d) => {
  const i = args.indexOf(k);
  return i >= 0 && args[i + 1] ? args[i + 1] : d;
};

const sweepArg = getArg("--sweep", "");
const speakerCounts = sweepArg
  ? sweepArg.split(",").map((s) => Number(s.trim())).filter((n) => Number.isInteger(n) && n > 0)
  : [Number(getArg("--speakers", "2"))];
const seconds = Number(getArg("--seconds", "30"));
const backend = String(getArg("--backend", process.env.CAST_AUDIO_ENHANCER_BACKEND || "stub"));
const withX264 = hasFlag("--with-x264");
const videoRecording = getArg("--video-recording", "");
const realtime = hasFlag("--realtime");
const checkCpu = withX264 || Boolean(videoRecording) || hasFlag("--check-cpu");
const allowFallback = hasFlag("--allow-fallback");
const maxRtf = Number(getArg("--max-rtf", "0.65"));
const maxCpu = Number(getArg("--max-cpu", "60"));
const ffmpegBin = process.env.FFMPEG || "ffmpeg";
const x264Preset = process.env.X264_PRESET || "veryfast";

const FRAME_SAMPLES = 960; // 20 ms @ 48 kHz
const FRAME_BYTES = FRAME_SAMPLES * 2;
const TOTAL_FRAMES = Math.max(1, Math.floor((seconds * 1000) / 20));

const pcm = Buffer.alloc(FRAME_BYTES);
for (let i = 0; i < FRAME_SAMPLES; i++) {
  pcm.writeInt16LE(Math.round(Math.sin((2 * Math.PI * 440 * i) / 48000) * 8000), i * 2);
}

function sampleCpuTotals() {
  try {
    const line = readFileSync("/proc/stat", "utf8").split("\n")[0].trim().split(/\s+/).slice(1).map(Number);
    return { idle: line[3] + line[4], total: line.reduce((a, b) => a + b, 0) };
  } catch {
    let idle = 0;
    let total = 0;
    for (const c of os.cpus()) {
      idle += c.times.idle;
      total += c.times.user + c.times.nice + c.times.sys + c.times.idle + c.times.irq;
    }
    return { idle, total };
  }
}

function pct(values, q) {
  if (!values.length) return 0;
  const s = [...values].sort((a, b) => a - b);
  return s[Math.min(s.length - 1, Math.floor(s.length * q))];
}

function startVideoLoad(durationSec) {
  if (videoRecording) {
    return spawn(process.execPath, [path.join(dir, "bench.mjs"), videoRecording, String(Math.max(10, durationSec + 5))], {
      env: { ...process.env, X264_PRESET: x264Preset },
      stdio: ["ignore", "ignore", "ignore"],
    });
  }
  if (withX264) {
    const kbps = Number(process.env.VIDEO_KBPS || 10000);
    return spawn(ffmpegBin, [
      "-hide_banner", "-loglevel", "error", "-re",
      "-f", "lavfi", "-i", "testsrc2=size=1920x1080:rate=30",
      "-t", String(Math.max(5, durationSec + 5)),
      "-c:v", "libx264", "-preset", x264Preset, "-profile:v", "high", "-level:v", "4.2", "-bf", "2",
      "-pix_fmt", "yuv420p", "-g", "60", "-keyint_min", "60", "-sc_threshold", "0",
      "-b:v", `${kbps}k`, "-minrate", `${kbps}k`, "-maxrate", `${kbps}k`, "-bufsize", `${kbps * 2}k`,
      "-x264-params", "nal-hrd=cbr:force-cfr=1",
      "-f", "null", "-",
    ], { stdio: ["ignore", "ignore", "ignore"] });
  }
  return null;
}

function runSingleCase(speakers) {
  return new Promise((resolve) => {
    let workerDone = false;
    let settled = false;
    let stdinError = null;
    let workerSpawnError = null;
    let pumpTimer = null;
    let videoFailedReason = null;
    const videoProc = startVideoLoad(seconds + 10);
    if (videoProc) {
      videoProc.on("error", (err) => {
        if (!workerDone && !videoFailedReason) {
          videoFailedReason = `video-load-error:${err?.code || err?.message || "spawn"}`;
        }
      });
      videoProc.on("exit", (code, signal) => {
        if (!workerDone && !videoFailedReason) {
          videoFailedReason = `video-load-exit:${signal ?? code ?? "unknown"}`;
        }
      });
    }

    const worker = spawn(process.env.PYTHON || "python3", [path.join(dir, "audio_enhancer_worker.py")], {
      env: { ...process.env, CAST_AUDIO_ENHANCER_BACKEND: backend, CAST_AUDIO_MAX_SPEAKERS: String(Math.max(3, speakers)) },
      stdio: ["pipe", "pipe", "pipe"],
    });

    worker.stdin.on("error", (err) => {
      if (!stdinError) stdinError = err?.code || err?.message || "stdin-error";
    });

    const cpuSamples = [];
    let prevCpu = sampleCpuTotals();
    const cpuTimer = setInterval(() => {
      const cur = sampleCpuTotals();
      const dTot = cur.total - prevCpu.total;
      const dIdle = cur.idle - prevCpu.idle;
      prevCpu = cur;
      if (dTot > 0) cpuSamples.push(((1 - dIdle / dTot) * 100));
    }, 500);

    let received = 0;
    const expectedBytes = speakers * TOTAL_FRAMES * (12 + FRAME_BYTES);
    const windowRtfs = [];
    let activeBackend = backend;
    let fellBack = false;
    let fallbackReason = null;
    let errBuf = "";
    const t0 = performance.now();

    worker.stdout.on("data", (chunk) => { received += chunk.length; });
    worker.stderr.on("data", (d) => {
      errBuf += String(d);
      let nl;
      while ((nl = errBuf.indexOf("\n")) >= 0) {
        const line = errBuf.slice(0, nl).trim();
        errBuf = errBuf.slice(nl + 1);
        if (!line) continue;
        try {
          const ev = JSON.parse(line);
          if (ev.event === "ready" && ev.backend) activeBackend = ev.backend;
          if (ev.event === "fallback") {
            fellBack = true;
            activeBackend = ev.to || activeBackend;
            fallbackReason = ev.reason || "fallback";
          }
          if (ev.event === "telemetry" && typeof ev.rtf === "number") {
            windowRtfs.push(ev.rtf);
          }
        } catch {
          process.stderr.write(line + "\n");
        }
      }
    });

    function finish(code, signal = null) {
      if (settled) return;
      settled = true;
      workerDone = true;
      clearInterval(cpuTimer);
      if (pumpTimer) { clearTimeout(pumpTimer); pumpTimer = null; }
      if (videoProc) { try { videoProc.kill("SIGTERM"); } catch { /* gone */ } }
      const elapsedSec = (performance.now() - t0) / 1000;
      // Aggregate wall-clock RTF of the single-threaded worker across all active speakers.
      const rtf = elapsedSec / Math.max(seconds, 1e-6);
      const rtfPerSpeaker = rtf / Math.max(1, speakers);
      const p95Rtf = windowRtfs.length ? pct(windowRtfs, 0.95) : rtf;
      const cpuMeanPct = cpuSamples.length
        ? cpuSamples.reduce((a, b) => a + b, 0) / cpuSamples.length
        : 0;
      const cpuP95Pct = pct(cpuSamples, 0.95);

      const reasons = [];
      if (workerSpawnError) reasons.push(`worker-spawn-error:${workerSpawnError}`);
      if (signal) reasons.push(`worker-exit-${signal}`);
      else if (code !== 0) reasons.push(`worker-exit-${code}`);
      if (stdinError) reasons.push(`stdin-error:${stdinError}`);
      if (received !== expectedBytes) reasons.push(`byte-mismatch:${received}/${expectedBytes}`);
      if (!allowFallback && (fellBack || activeBackend !== backend)) reasons.push(`backend-fallback:${activeBackend}`);
      if (videoFailedReason) reasons.push(videoFailedReason);
      if (p95Rtf > maxRtf) reasons.push(`p95-rtf:${p95Rtf.toFixed(4)}>${maxRtf}`);
      if (!realtime && rtf > maxRtf) reasons.push(`agg-rtf:${rtf.toFixed(4)}>${maxRtf}`);
      if (checkCpu && cpuP95Pct > maxCpu) reasons.push(`cpu-p95:${cpuP95Pct.toFixed(1)}>${maxCpu}`);

      resolve({
        verdict: reasons.length === 0 ? "GO" : "NO-GO",
        reasons,
        requestedBackend: backend,
        activeBackend,
        fellBack,
        fallbackReason,
        speakers,
        seconds,
        realtime,
        withVideoLoad: Boolean(videoProc),
        excludedProductionLoads: ["faster-whisper-asr", "neon-c-overlay", "opus-decoders", "host-webm-tap"],
        x264Preset: withX264 || videoRecording ? x264Preset : null,
        cpus: os.cpus().length,
        elapsedSec: Number(elapsedSec.toFixed(3)),
        rtf: Number(rtf.toFixed(4)),
        rtfPerSpeaker: Number(rtfPerSpeaker.toFixed(4)),
        p95Rtf: Number(p95Rtf.toFixed(4)),
        cpuMeanPct: Number(cpuMeanPct.toFixed(1)),
        cpuP95Pct: Number(cpuP95Pct.toFixed(1)),
        expectedBytes,
        received,
      });
    }

    worker.on("error", (err) => {
      if (!workerSpawnError) workerSpawnError = err?.code || err?.message || "spawn-error";
      finish(-1, null);
    });
    worker.on("close", (code, signal) => finish(code, signal));

    let f = 0;
    function canWriteStdin() {
      return !workerDone && worker.exitCode === null && worker.signalCode === null && !worker.stdin.destroyed && !worker.stdin.writableEnded;
    }
    function pump() {
      pumpTimer = null;
      if (!canWriteStdin()) return;
      while (f < TOTAL_FRAMES) {
        if (!canWriteStdin()) return;
        let ok = true;
        for (let s = 1; s <= speakers; s++) {
          if (!canWriteStdin()) return;
          const hdr = Buffer.alloc(12);
          hdr.writeUInt32LE(s, 0);
          hdr.writeUInt32LE(f, 4);
          hdr.writeUInt32LE(FRAME_BYTES, 8);
          try {
            ok = worker.stdin.write(Buffer.concat([hdr, pcm]));
          } catch (err) {
            if (!stdinError) stdinError = err?.code || err?.message || "write-error";
            return;
          }
        }
        f++;
        if (realtime && f < TOTAL_FRAMES) {
          const waitMs = Math.max(0, t0 + f * 20 - performance.now());
          if (!ok) {
            worker.stdin.once("drain", () => {
              if (!canWriteStdin()) return;
              pumpTimer = setTimeout(pump, Math.max(0, t0 + f * 20 - performance.now()));
            });
          } else {
            pumpTimer = setTimeout(pump, waitMs);
          }
          return;
        }
        if (!ok) {
          worker.stdin.once("drain", pump);
          return;
        }
      }
      if (canWriteStdin()) {
        worker.stdin.end();
      }
    }
    pump();
  });
}

const results = [];
for (const spk of speakerCounts) {
  results.push(await runSingleCase(spk));
}

if (results.length === 1) {
  const r = results[0];
  console.log(JSON.stringify(r));
  process.exit(r.verdict === "GO" ? 0 : 1);
} else {
  const allGo = results.every((r) => r.verdict === "GO");
  console.log(JSON.stringify({
    verdict: allGo ? "GO" : "NO-GO",
    gate: { maxRtf, maxCpu, checkCpu, allowFallback, realtime },
    results,
  }));
  process.exit(allGo ? 0 : 1);
}
