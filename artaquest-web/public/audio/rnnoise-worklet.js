/**
 * Same-origin AudioWorkletProcessor for RNNoise WASM (48 kHz mono, 480-sample = 10 ms frames).
 * Loaded from `/wp-content/themes/artaquest-theme/app/audio/rnnoise-worklet.js` (NO blob: URLs; CSP-safe).
 * Single-threaded WASM (no SharedArrayBuffer / COOP-COEP required).
 */

const FRAME_SIZE = 480; // 10 ms @ 48 kHz
const METRICS_INTERVAL_FRAMES = 50; // report every 500 ms

function nowMs() {
  return typeof performance !== "undefined" && typeof performance.now === "function"
    ? performance.now()
    : Date.now();
}

/**
 * Detects the minified Emscripten ABI of `@jitsi/rnnoise-wasm@0.2.1` (`dist/rnnoise.wasm`):
 *   imports: a.a (_emscripten_resize_heap), a.b (_emscripten_memcpy_big)
 *   exports: c (memory), d (___wasm_call_ctors), e (_rnnoise_init), f (_rnnoise_create),
 *            g (_malloc), h (_rnnoise_destroy), i (_free), j (_rnnoise_process_frame), k (table)
 */
function isJitsiMinifiedAbi(mod) {
  const expKinds = Object.create(null);
  for (const e of WebAssembly.Module.exports(mod)) expKinds[e.name] = e.kind;
  if (
    expKinds.c !== "memory"
    || expKinds.d !== "function"
    || expKinds.e !== "function"
    || expKinds.f !== "function"
    || expKinds.g !== "function"
    || expKinds.h !== "function"
    || expKinds.i !== "function"
    || expKinds.j !== "function"
    || expKinds.k !== "table"
  ) {
    return false;
  }
  const imps = WebAssembly.Module.imports(mod);
  return (
    imps.length === 2
    && imps.some((imp) => imp.module === "a" && imp.name === "a" && imp.kind === "function")
    && imps.some((imp) => imp.module === "a" && imp.name === "b" && imp.kind === "function")
  );
}

function buildWasmImports(mod, getMemory, jitsiMinified) {
  let tempRet0 = 0;
  const memcpyBig = (dest, src, num) => {
    const mem = getMemory();
    if (mem) new Uint8Array(mem.buffer).copyWithin(dest, src, src + num);
  };
  const resizeHeap = (requestedSize) => {
    const mem = getMemory();
    if (!mem) return 0;
    const req = requestedSize >>> 0;
    if (req > 2147483648) return 0;
    const oldSize = mem.buffer.byteLength;
    if (req <= oldSize) return 1;
    const pages = Math.ceil((req - oldSize) / 65536);
    try {
      mem.grow(pages);
      return 1;
    } catch {
      return 0;
    }
  };
  const env = {
    abort() { throw new Error("rnnoise-wasm-abort"); },
    _abort() { throw new Error("rnnoise-wasm-abort"); },
    emscripten_memcpy_big: memcpyBig,
    emscripten_memcpy_js: memcpyBig,
    emscripten_resize_heap: resizeHeap,
    setTempRet0(v) { tempRet0 = v | 0; },
    getTempRet0() { return tempRet0 | 0; },
  };
  const wasi = {
    proc_exit() { throw new Error("rnnoise-wasm-exit"); },
    fd_close() { return 0; },
    fd_write() { return 0; },
    fd_seek() { return 0; },
  };
  const imports = { env, wasi_snapshot_preview1: wasi };
  if (jitsiMinified) {
    imports.a = { a: resizeHeap, b: memcpyBig };
  }
  for (const imp of WebAssembly.Module.imports(mod)) {
    if (!imports[imp.module]) imports[imp.module] = {};
    if (imports[imp.module][imp.name] === undefined && imp.kind === "function") {
      imports[imp.module][imp.name] = () => 0;
    }
  }
  return imports;
}

class ArtaRnnoiseProcessor extends AudioWorkletProcessor {
  constructor(options) {
    super();
    this.bypass = false;
    this.ready = false;
    this.destroyed = false;
    this.inBuf = new Float32Array(FRAME_SIZE);
    this.outBuf = new Float32Array(FRAME_SIZE * 2);
    this.inPos = 0;
    this.outRead = 0;
    this.outWrite = 0;
    this.frameCount = 0;
    this.sumMs = 0;
    this.maxMs = 0;
    this.wasm = null;
    this.memory = null;
    this.fnCreate = null;
    this.fnProcess = null;
    this.fnDestroy = null;
    this.fnMalloc = null;
    this.fnFree = null;
    this.heapF32 = null;
    this.statePtr = 0;
    this.pcmPtr = 0;

    this.port.onmessage = (ev) => {
      const m = ev.data;
      if (!m) return;
      if (m.t === "bypass") this.bypass = Boolean(m.value);
      else if (m.t === "destroy") this._destroy();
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
    const mod = await WebAssembly.compile(bytes);
    const jitsiMinified = isJitsiMinifiedAbi(mod);
    let memoryRef = null;
    const imports = buildWasmImports(mod, () => memoryRef, jitsiMinified);
    const instance = await WebAssembly.instantiate(mod, imports);
    const ex = instance.exports;
    const memory = jitsiMinified ? ex.c : (ex.memory || null);
    memoryRef = memory;
    if (jitsiMinified) {
      if (typeof ex.d === "function") ex.d();
    } else if (typeof ex._initialize === "function") {
      ex._initialize();
    } else if (typeof ex.__wasm_call_ctors === "function") {
      ex.__wasm_call_ctors();
    } else if (typeof ex.___wasm_call_ctors === "function") {
      ex.___wasm_call_ctors();
    }

    const fnCreate = jitsiMinified ? ex.f : (ex.rnnoise_create || ex._rnnoise_create);
    const fnProcess = jitsiMinified ? ex.j : (ex.rnnoise_process_frame || ex._rnnoise_process_frame);
    const fnDestroy = jitsiMinified ? ex.h : (ex.rnnoise_destroy || ex._rnnoise_destroy || null);
    const fnMalloc = jitsiMinified ? ex.g : (ex.malloc || ex._malloc);
    const fnFree = jitsiMinified ? ex.i : (ex.free || ex._free || null);
    if (
      typeof fnCreate !== "function"
      || typeof fnProcess !== "function"
      || typeof fnMalloc !== "function"
      || !memory
      || !memory.buffer
    ) {
      throw new Error("invalid-rnnoise-wasm-exports");
    }
    this.wasm = ex;
    this.memory = memory;
    this.fnCreate = fnCreate;
    this.fnProcess = fnProcess;
    this.fnDestroy = fnDestroy;
    this.fnMalloc = fnMalloc;
    this.fnFree = fnFree;
    this.statePtr = fnCreate(0);
    this.pcmPtr = fnMalloc(FRAME_SIZE * 4);
    if (!this.statePtr || !this.pcmPtr) throw new Error("rnnoise-alloc-failed");
    this.heapF32 = new Float32Array(this.memory.buffer, this.pcmPtr, FRAME_SIZE);
    this.ready = !this.destroyed;
  }

  _destroy() {
    if (this.destroyed) return;
    this.destroyed = true;
    this.ready = false;
    try {
      if (this.statePtr && typeof this.fnDestroy === "function") this.fnDestroy(this.statePtr);
    } catch { /* ignore */ }
    try {
      if (this.pcmPtr && typeof this.fnFree === "function") this.fnFree(this.pcmPtr);
    } catch { /* ignore */ }
    this.statePtr = 0;
    this.pcmPtr = 0;
    this.heapF32 = null;
  }

  _ensureHeapView() {
    if (!this.heapF32 || this.heapF32.buffer !== this.memory.buffer) {
      this.heapF32 = new Float32Array(this.memory.buffer, this.pcmPtr, FRAME_SIZE);
    }
    return this.heapF32;
  }

  _processFrame() {
    const t0 = nowMs();
    const heap = this._ensureHeapView();
    for (let i = 0; i < FRAME_SIZE; i++) heap[i] = this.inBuf[i] * 32768.0;
    this.fnProcess(this.statePtr, this.pcmPtr, this.pcmPtr);
    const outHeap = this._ensureHeapView();
    for (let i = 0; i < FRAME_SIZE; i++) {
      this.outBuf[this.outWrite] = outHeap[i] / 32768.0;
      this.outWrite = (this.outWrite + 1) % this.outBuf.length;
    }
    const dt = Math.max(0, nowMs() - t0);
    this.sumMs += dt;
    if (dt > this.maxMs) this.maxMs = dt;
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
    if (this.destroyed) return false;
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
