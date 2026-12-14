#!/usr/bin/env node
// Synthetic CPU/RTF benchmark for audio_enhancer_worker.py on artacast-relay (Standard_D4s_v4).
// Usage: node bench-audio.mjs [--speakers 2] [--seconds 30] [--backend df3|stub]
import { spawn } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

const dir = path.dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const getArg = (k, d) => {
  const i = args.indexOf(k);
  return i >= 0 && args[i + 1] ? args[i + 1] : d;
};
const speakers = Number(getArg("--speakers", "2"));
const seconds = Number(getArg("--seconds", "30"));
const backend = String(getArg("--backend", process.env.CAST_AUDIO_ENHANCER_BACKEND || "stub"));

const FRAME_SAMPLES = 960; // 20 ms @ 48 kHz
const FRAME_BYTES = FRAME_SAMPLES * 2;
const TOTAL_FRAMES = Math.floor((seconds * 1000) / 20);

const worker = spawn("python3", [path.join(dir, "audio_enhancer_worker.py")], {
  env: { ...process.env, CAST_AUDIO_ENHANCER_BACKEND: backend },
  stdio: ["pipe", "pipe", "pipe"],
});

const pcm = Buffer.alloc(FRAME_BYTES);
for (let i = 0; i < FRAME_SAMPLES; i++) {
  pcm.writeInt16LE(Math.round(Math.sin((2 * Math.PI * 440 * i) / 48000) * 8000), i * 2);
}

let received = 0;
const expectedBytes = speakers * TOTAL_FRAMES * (12 + FRAME_BYTES);
const t0 = performance.now();

worker.stdout.on("data", (chunk) => { received += chunk.length; });
worker.stderr.on("data", (d) => process.stderr.write(d));

worker.on("close", (code) => {
  const elapsedSec = (performance.now() - t0) / 1000;
  const totalAudioSec = speakers * seconds;
  const rtf = elapsedSec / totalAudioSec;
  const verdict = code === 0 && received === expectedBytes && rtf <= 0.65 ? "GO" : "NO-GO";
  console.log(JSON.stringify({
    verdict, backend, speakers, seconds,
    elapsedSec: Number(elapsedSec.toFixed(3)),
    rtf: Number(rtf.toFixed(4)),
    expectedBytes, received,
  }));
  process.exit(verdict === "GO" ? 0 : 1);
});

for (let f = 0; f < TOTAL_FRAMES; f++) {
  for (let s = 1; s <= speakers; s++) {
    const hdr = Buffer.alloc(12);
    hdr.writeUInt32LE(s, 0);
    hdr.writeUInt32LE(f, 4);
    hdr.writeUInt32LE(FRAME_BYTES, 8);
    worker.stdin.write(Buffer.concat([hdr, pcm]));
  }
}
worker.stdin.end();
