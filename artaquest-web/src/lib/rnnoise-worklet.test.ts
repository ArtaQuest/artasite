import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { existsSync, readFileSync } from "node:fs";
import { dirname, resolve } from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";
import vm from "node:vm";

const HERE = dirname(fileURLToPath(import.meta.url));
const WORKLET_PATH = resolve(HERE, "../../public/audio/rnnoise-worklet.js");
const VENDORED_WASM_PATH = resolve(HERE, "../../public/audio/rnnoise.wasm");
const PINNED_RNNOISE_SHA256 = "677147b9248aedc0a00de79dc090d1ecead37c08c8bb773a790da16109d2c487";

function uleb(v: number): number[] {
  const out: number[] = [];
  let n = v >>> 0;
  do {
    let b = n & 0x7f;
    n >>>= 7;
    if (n !== 0) b |= 0x80;
    out.push(b);
  } while (n !== 0);
  return out;
}

function wasmStr(s: string): number[] {
  const b = [...Buffer.from(s, "utf8")];
  return [...uleb(b.length), ...b];
}

function wasmSec(id: number, body: number[]): number[] {
  return [id, ...uleb(body.length), ...body];
}

function f32Le(n: number): number[] {
  const b = Buffer.alloc(4);
  b.writeFloatLE(n, 0);
  return [...b];
}

function funcBody(locals: number[], code: number[]): number[] {
  const b = [...locals, ...code, 0x0b];
  return [...uleb(b.length), ...b];
}

/**
 * Minimal valid WebAssembly binary matching Emscripten/WASI RNNoise ABI:
 * imports env.abort + wasi_snapshot_preview1.fd_write, exports memory + _rnnoise_* + _malloc/_free,
 * and scales all 480 float32 PCM samples by 0.5 inside _rnnoise_process_frame.
 */
function buildSmokeRnnoiseWasm(): Uint8Array {
  const typeSec = wasmSec(1, [
    5,
    0x60, 0, 0,
    0x60, 4, 0x7f, 0x7f, 0x7f, 0x7f, 1, 0x7f,
    0x60, 1, 0x7f, 1, 0x7f,
    0x60, 1, 0x7f, 0,
    0x60, 3, 0x7f, 0x7f, 0x7f, 1, 0x7d,
  ]);
  const importSec = wasmSec(2, [
    2,
    ...wasmStr("env"), ...wasmStr("abort"), 0x00, 0,
    ...wasmStr("wasi_snapshot_preview1"), ...wasmStr("fd_write"), 0x00, 1,
  ]);
  const funcSec = wasmSec(3, [5, 2, 3, 2, 3, 4]);
  const memSec = wasmSec(5, [1, 0x00, 1]);
  const exportSec = wasmSec(7, [
    6,
    ...wasmStr("memory"), 0x02, 0,
    ...wasmStr("_rnnoise_create"), 0x00, 2,
    ...wasmStr("_rnnoise_destroy"), 0x00, 3,
    ...wasmStr("_malloc"), 0x00, 4,
    ...wasmStr("_free"), 0x00, 5,
    ...wasmStr("_rnnoise_process_frame"), 0x00, 6,
  ]);
  const processCode = [
    0x41, 0x00, 0x21, 0x03,
    0x03, 0x40,
    0x20, 0x01, 0x20, 0x03, 0x6a,
    0x20, 0x02, 0x20, 0x03, 0x6a,
    0x2a, 0x02, 0x00,
    0x43, ...f32Le(0.5),
    0x94,
    0x38, 0x02, 0x00,
    0x20, 0x03, 0x41, 0x04, 0x6a, 0x22, 0x03,
    0x41, ...uleb(1920), 0x49,
    0x0d, 0x00,
    0x0b,
    0x43, ...f32Le(0.9),
  ];
  const codeSec = wasmSec(10, [
    5,
    ...funcBody([0], [0x41, ...uleb(1024)]),
    ...funcBody([0], []),
    ...funcBody([0], [0x41, ...uleb(4096)]),
    ...funcBody([0], []),
    ...funcBody([1, 1, 0x7f], processCode),
  ]);
  return new Uint8Array([
    0x00, 0x61, 0x73, 0x6d, 0x01, 0x00, 0x00, 0x00,
    ...typeSec, ...importSec, ...funcSec, ...memSec, ...exportSec, ...codeSec,
  ]);
}

interface WorkletInstance {
  ready: boolean;
  bypass: boolean;
  port: { onmessage: ((ev: { data: unknown }) => void) | null; postMessage(m: unknown): void };
  process(inputs: Float32Array[][], outputs: Float32Array[][]): boolean;
}

function loadWorkletClass(dateNowImpl: () => number) {
  const src = readFileSync(WORKLET_PATH, "utf8");
  const messages: unknown[] = [];
  let registered: (new (opts: unknown) => WorkletInstance) | null = null;
  class FakeAudioWorkletProcessor {
    port = {
      onmessage: null as ((ev: { data: unknown }) => void) | null,
      postMessage(m: unknown) { messages.push(m); },
    };
  }
  const sandbox: Record<string, unknown> = {
    AudioWorkletProcessor: FakeAudioWorkletProcessor,
    registerProcessor(_name: string, ctor: new (opts: unknown) => WorkletInstance) { registered = ctor; },
    Float32Array,
    Uint8Array,
    WebAssembly,
    Date: { now: dateNowImpl },
    Math,
    Number,
    Boolean,
    String,
    Error,
    Object,
    Array,
    Promise,
    performance: undefined,
  };
  vm.runInNewContext(src, sandbox);
  assert.ok(registered, "processor must register");
  return { Ctor: registered, messages };
}

test("rnnoise-worklet instantiates real Emscripten/WASI WASM, reports metrics without performance global, and destroys cleanly", async () => {
  let fakeNow = 1000;
  const { Ctor, messages } = loadWorkletClass(() => {
    fakeNow += 2; // 2 ms between start and end of each frame
    return fakeNow;
  });
  const wasmBytes = buildSmokeRnnoiseWasm();
  const proc = new Ctor({ processorOptions: { wasmBytes: wasmBytes.buffer } });

  // Wait for async WebAssembly.compile + instantiate
  for (let i = 0; i < 20 && !proc.ready; i++) {
    await new Promise((r) => setTimeout(r, 5));
  }
  assert.equal(proc.ready, true);
  assert.equal(proc.bypass, false);

  // Feed 50 frames (24000 samples) in 128-sample WebAudio quanta
  const totalSamples = 480 * 50;
  const inQuantum = new Float32Array(128).fill(0.5);
  const outQuantum = new Float32Array(128);
  let lastNonZero = 0;
  for (let n = 0; n < totalSamples; n += 128) {
    const keepAlive = proc.process([[inQuantum]], [[outQuantum]]);
    assert.equal(keepAlive, true);
    if (n >= 512) lastNonZero = outQuantum[0];
  }
  // WASM kernel scales input 0.5 by 0.5 -> ~0.25
  assert.ok(Math.abs(lastNonZero - 0.25) < 1e-3, `expected ~0.25, got ${lastNonZero}`);

  const metricsMsg = messages.find((m) => (m as { t?: string }).t === "metrics") as
    | { t: string; avgMs: number; maxMs: number }
    | undefined;
  assert.ok(metricsMsg, "must emit metrics after 50 frames even when performance is undefined");
  assert.ok(metricsMsg.avgMs > 0, `expected avgMs > 0, got ${metricsMsg.avgMs}`);
  assert.ok(metricsMsg.maxMs >= metricsMsg.avgMs);

  // Destroy message frees WASM state and stops processor
  proc.port.onmessage?.({ data: { t: "destroy" } });
  assert.equal(proc.process([[inQuantum]], [[outQuantum]]), false);
});

test("rnnoise-worklet instantiates vendored rnnoise.wasm and round-trips a 480-sample frame", async () => {
  assert.equal(
    existsSync(VENDORED_WASM_PATH),
    true,
    "vendored public/audio/rnnoise.wasm is missing; run `node scripts/fetch-rnnoise-wasm.mjs`",
  );
  const bytes = readFileSync(VENDORED_WASM_PATH);
  const actualSha256 = createHash("sha256").update(bytes).digest("hex");
  assert.equal(actualSha256, PINNED_RNNOISE_SHA256, "vendored rnnoise.wasm SHA-256 mismatch");

  const { Ctor, messages } = loadWorkletClass(() => Date.now());
  const proc = new Ctor({
    processorOptions: {
      wasmBytes: bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength),
    },
  });
  for (let i = 0; i < 40 && !proc.ready && messages.length === 0; i++) {
    await new Promise((r) => setTimeout(r, 10));
  }
  assert.equal(proc.ready, true, `vendored wasm failed to init: ${JSON.stringify(messages)}`);
  assert.equal(proc.bypass, false);
  assert.equal(
    messages.some((m) => (m as { t?: string }).t === "error"),
    false,
    `unexpected worklet error: ${JSON.stringify(messages)}`,
  );

  // Feed 8 x 128-sample WebAudio quanta (1024 samples > 2 x 480-sample frames) of a 440 Hz
  // speech-band sine wave so at least one full 480-sample RNNoise frame is processed and drained.
  const outQ = new Float32Array(128);
  let maxAbsOut = 0;
  let sampleIdx = 0;
  for (let q = 0; q < 8; q++) {
    const inQ = new Float32Array(128);
    for (let i = 0; i < 128; i++, sampleIdx++) {
      inQ[i] = 0.25 * Math.sin((2 * Math.PI * 440 * sampleIdx) / 48000);
    }
    assert.equal(proc.process([[inQ]], [[outQ]]), true);
    for (let i = 0; i < 128; i++) {
      assert.ok(Number.isFinite(outQ[i]), `non-finite sample at q=${q}, i=${i}: ${outQ[i]}`);
      const a = Math.abs(outQ[i]);
      if (a > maxAbsOut) maxAbsOut = a;
    }
  }
  assert.ok(maxAbsOut > 1e-4, `expected non-zero denoised output from 480-sample frame, got maxAbs=${maxAbsOut}`);
  assert.ok(maxAbsOut <= 1.5, `expected bounded audio output, got maxAbs=${maxAbsOut}`);

  proc.port.onmessage?.({ data: { t: "destroy" } });
  assert.equal(proc.process([[new Float32Array(128)]], [[outQ]]), false);
});
