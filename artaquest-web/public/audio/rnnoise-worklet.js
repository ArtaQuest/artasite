/**
 * Same-origin AudioWorkletProcessor for RNNoise WASM (48 kHz mono, 480-sample = 10 ms frames).
 * Loaded from `/wp-content/lite/static/audio/rnnoise-worklet.js` (NO blob: URLs; CSP-safe).
 * Single-threaded WASM (no SharedArrayBuffer / COOP-COEP required).
 */

const FRAME_SIZE = 480; // 10 ms @ 48 kHz
const METRICS_INTERVAL_FRAMES = 50; // report every 500 ms

class ArtaRnnoiseProcessor extends AudioWorkletProcessor {
  constructor(options) {
    super();
    this.bypass = false;
    this.ready = false;
    this.inBuf = new Float32Array(FRAME_SIZE);
    this.outBuf = new Float32Array(FRAME_SIZE * 2);
    this.inPos = 0;
    this.outRead = 0;
    this.outWrite = 0;
    this.frameCount = 0;
    this.sumMs = 0;
    this.maxMs = 0;
    this.wasm = null;
    this.statePtr = 0;
    this.pcmPtr = 0;

    this.port.onmessage = (ev) => {
      const m = ev.data;
      if (m && m.t === "bypass") this.bypass = Boolean(m.value);
    };

    const bytes = options && options.processorOptions && options.processorOptions.wasmBytes;
    if (bytes) {
      this._initWasm(bytes).catch((err) => {
        this.bypass = true;
        this.port.postMessage({ t: "error", error: String(err && err.message ? err.message : err) });
      });
    } else {
      this.bypass = true;
      this.port.postMessage({ t: "error", error: "missing-wasm-bytes" });
    }
  }

  async _initWasm(bytes) {
    const { instance } = await WebAssembly.instantiate(bytes, {});
    const ex = instance.exports;
    if (typeof ex.rnnoise_create !== "function" || typeof ex.rnnoise_process_frame !== "function") {
      throw new Error("invalid-rnnoise-wasm-exports");
    }
    this.wasm = ex;
    this.statePtr = ex.rnnoise_create(0);
    this.pcmPtr = ex.malloc(FRAME_SIZE * 4);
    if (!this.statePtr || !this.pcmPtr) throw new Error("rnnoise-alloc-failed");
    this.ready = true;
  }

  _processFrame() {
    const t0 = typeof performance !== "undefined" ? performance.now() : 0;
    const heap = new Float32Array(this.wasm.memory.buffer, this.pcmPtr, FRAME_SIZE);
    for (let i = 0; i < FRAME_SIZE; i++) heap[i] = this.inBuf[i] * 32768.0;
    this.wasm.rnnoise_process_frame(this.statePtr, this.pcmPtr, this.pcmPtr);
    const outHeap = new Float32Array(this.wasm.memory.buffer, this.pcmPtr, FRAME_SIZE);
    for (let i = 0; i < FRAME_SIZE; i++) {
      this.outBuf[this.outWrite] = outHeap[i] / 32768.0;
      this.outWrite = (this.outWrite + 1) % this.outBuf.length;
    }
    if (t0 > 0) {
      const dt = performance.now() - t0;
      this.sumMs += dt;
      if (dt > this.maxMs) this.maxMs = dt;
    }
    this.frameCount++;
    if (this.frameCount >= METRICS_INTERVAL_FRAMES) {
      this.port.postMessage({
        t: "metrics",
        avgMs: this.sumMs / this.frameCount,
        maxMs: this.maxMs,
      });
      this.frameCount = 0;
      this.sumMs = 0;
      this.maxMs = 0;
    }
  }

  process(inputs, outputs) {
    const input = inputs[0] && inputs[0][0];
    const output = outputs[0] && outputs[0][0];
    if (!input || !output) return true;

    if (this.bypass || !this.ready) {
      output.set(input);
      return true;
    }

    for (let i = 0; i < input.length; i++) {
      this.inBuf[this.inPos++] = input[i];
      if (this.inPos === FRAME_SIZE) {
        this._processFrame();
        this.inPos = 0;
      }
      if (this.outRead !== this.outWrite) {
        output[i] = this.outBuf[this.outRead];
        this.outRead = (this.outRead + 1) % this.outBuf.length;
      } else {
        output[i] = 0;
      }
    }
    return true;
  }
}

registerProcessor("arta-rnnoise-processor", ArtaRnnoiseProcessor);
