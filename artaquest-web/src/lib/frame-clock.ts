/**
 * Background-resilient frame clock for the 1920×1080@30 live/recording canvas.
 *
 * Browsers throttle main-thread `setInterval` to ≤ 1 Hz once a tab is backgrounded, which drops a
 * live YouTube broadcast or local recording from 30 fps to 1 fps whenever the host checks notes or
 * YouTube Studio in another tab. A dedicated Worker timer is exempt from 1 Hz tab throttling; when
 * CSP or the environment forbids Blob workers, `window.setInterval` remains as the seamless fallback.
 */
export function startFrameClock(fps: number, onTick: () => void): () => void {
  const ms = Math.max(10, Math.round(1000 / Math.max(1, fps)));
  if (typeof Worker !== "undefined" && typeof Blob !== "undefined" && typeof URL?.createObjectURL === "function") {
    try {
      const code = `let t=setInterval(()=>postMessage(0),${ms});onmessage=(e)=>{if(e.data==="stop"){clearInterval(t);close();}};`;
      const url = URL.createObjectURL(new Blob([code], { type: "text/javascript" }));
      const w = new Worker(url);
      URL.revokeObjectURL(url);
      w.onmessage = () => onTick();
      return () => {
        w.onmessage = null;
        try { w.postMessage("stop"); } catch { /* already closed */ }
        try { w.terminate(); } catch { /* already closed */ }
      };
    } catch {
      // Fall back to window.setInterval below when Blob workers are disallowed by CSP.
    }
  }
  const id = window.setInterval(onTick, ms);
  return () => window.clearInterval(id);
}
