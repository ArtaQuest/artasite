/**
 * Background-resilient frame clock for the 1920×1080@30 live/recording canvas.
 *
 * Browsers throttle main-thread `setInterval` to ≤ 1 Hz once a tab is backgrounded, which drops a
 * live YouTube broadcast or local recording from 30 fps to 1 fps whenever the host checks notes or
 * YouTube Studio in another tab. A dedicated Worker timer is exempt from 1 Hz tab throttling; when
 * CSP, WebKit blob loading, or the environment forbids or breaks Blob workers, `setInterval`
 * remains as the seamless fallback.
 */

export const WORKER_STARTUP_WATCHDOG_MS = 500;

export interface FrameClockWorkerLike {
  onmessage: ((ev: unknown) => void) | null;
  onerror: ((ev: unknown) => void) | null;
  postMessage(msg: unknown): void;
  terminate(): void;
}

export interface FrameClockDeps {
  createWorker?: (url: string) => FrameClockWorkerLike;
  createObjectURL?: (blob: Blob) => string;
  revokeObjectURL?: (url: string) => void;
  setIntervalFn?: (fn: () => void, ms: number) => number;
  clearIntervalFn?: (id: number) => void;
  setTimeoutFn?: (fn: () => void, ms: number) => number;
  clearTimeoutFn?: (id: number) => void;
  watchdogMs?: number;
}

export function startFrameClock(
  fps: number,
  onTick: () => void,
  deps: FrameClockDeps = {},
): () => void {
  const ms = Math.max(10, Math.round(1000 / Math.max(1, fps)));
  const setIntervalFn = deps.setIntervalFn ?? ((fn, interval) => globalThis.setInterval(fn, interval) as unknown as number);
  const clearIntervalFn = deps.clearIntervalFn ?? ((id) => globalThis.clearInterval(id));
  const setTimeoutFn = deps.setTimeoutFn ?? ((fn, delay) => globalThis.setTimeout(fn, delay) as unknown as number);
  const clearTimeoutFn = deps.clearTimeoutFn ?? ((id) => globalThis.clearTimeout(id));

  const hasNativeWorker = typeof Worker !== "undefined"
    && typeof Blob !== "undefined"
    && typeof URL?.createObjectURL === "function";
  const createWorker = deps.createWorker ?? (hasNativeWorker ? (url: string) => new Worker(url) : undefined);
  const createObjectURL = deps.createObjectURL ?? (typeof URL?.createObjectURL === "function" ? (b: Blob) => URL.createObjectURL(b) : undefined);
  const revokeObjectURL = deps.revokeObjectURL ?? (typeof URL?.revokeObjectURL === "function" ? (u: string) => URL.revokeObjectURL(u) : undefined);

  if (createWorker && createObjectURL && typeof Blob !== "undefined") {
    let url = "";
    let revoked = false;
    const revokeOnce = () => {
      if (revoked || !url) return;
      revoked = true;
      try { revokeObjectURL?.(url); } catch { /* ignore */ }
    };

    try {
      const code = `let t=setInterval(()=>postMessage(0),${ms});onmessage=(e)=>{if(e.data==="stop"){clearInterval(t);close();}};`;
      url = createObjectURL(new Blob([code], { type: "text/javascript" }));
      const w = createWorker(url);
      let stopped = false;
      let gotFirstTick = false;
      let fallbackId: number | null = null;
      let watchdogId: number | null = null;

      const teardownWorker = () => {
        w.onmessage = null;
        w.onerror = null;
        try { w.postMessage("stop"); } catch { /* already closed */ }
        try { w.terminate(); } catch { /* already closed */ }
        revokeOnce();
      };

      const switchToFallback = () => {
        if (stopped || fallbackId !== null) return;
        if (watchdogId !== null) {
          clearTimeoutFn(watchdogId);
          watchdogId = null;
        }
        teardownWorker();
        fallbackId = setIntervalFn(onTick, ms);
      };

      w.onmessage = () => {
        if (stopped || fallbackId !== null) return;
        if (!gotFirstTick) {
          gotFirstTick = true;
          if (watchdogId !== null) {
            clearTimeoutFn(watchdogId);
            watchdogId = null;
          }
          revokeOnce();
        }
        onTick();
      };

      w.onerror = () => {
        switchToFallback();
      };

      const watchdogMs = deps.watchdogMs ?? Math.max(WORKER_STARTUP_WATCHDOG_MS, ms + 200);
      watchdogId = setTimeoutFn(() => {
        watchdogId = null;
        if (!gotFirstTick) switchToFallback();
      }, watchdogMs);

      return () => {
        stopped = true;
        if (watchdogId !== null) {
          clearTimeoutFn(watchdogId);
          watchdogId = null;
        }
        if (fallbackId !== null) {
          clearIntervalFn(fallbackId);
          fallbackId = null;
        }
        teardownWorker();
      };
    } catch {
      revokeOnce();
      // Fall back to setInterval below when Blob workers are disallowed by CSP.
    }
  }

  const id = setIntervalFn(onTick, ms);
  return () => clearIntervalFn(id);
}
