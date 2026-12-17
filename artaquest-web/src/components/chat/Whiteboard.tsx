import { useEffect, useRef, useState } from "react";
import { computeBackingSize, normalizePoint, shouldCommitOnLeave } from "./whiteboard-math";

/**
 * A shared whiteboard — carried by room messages, like everything else in the room.
 *
 * WHAT TRAVELS IS A STROKE, NOT AN IMAGE. Each completed stroke is a short list of points sent as an
 * ordinary room message (`{t:"draw"}`) — stored as plain text like a sentence, so the server can read it. Sending pixels instead would have meant either a plaintext image or a
 * megabyte per change.
 *
 * POINTS ARE STORED 0..1, not in pixels. Two people on a laptop and a phone have different canvas
 * sizes, and a stroke recorded in device pixels would land somewhere else on the other screen.
 * Normalising means the drawing is the same shape for everybody, at any size — and it is what lets
 * the same board be a strip beside a video grid or the whole stage.
 *
 * A stroke is emitted ON RELEASE rather than per-move: at 60 points a second, live streaming would
 * be a message per frame per person. The line you are drawing is shown locally while you draw, so
 * it still feels immediate to the person drawing it, and lands as one message for everyone else.
 */

export type Stroke = { pts: [number, number][]; color: string; w: number; by?: number };
export type Ping = { x: number; y: number; at: number; by?: number };

/** Brand only — gold and blue — plus ink and the board's own background, which is the eraser. */
const COLORS = ["#FFA642", "#42A6FF", "#F5F7FA", "#0C1E32"];
const TOOLS = [
  { k: "pen" as const, label: "Pen", hint: "Draw" },
  { k: "point" as const, label: "Point", hint: "Tap to show everyone where you mean" },
];

export function Whiteboard({ strokes, pings, onStroke, onClear, onUndo, onPoint, canUndo, tall }: {
  strokes: Stroke[];
  pings: Ping[];
  onStroke: (s: Stroke) => void;
  onClear: () => void;
  onUndo: () => void;
  onPoint: (x: number, y: number) => void;
  canUndo: boolean;
  /** True on the focus stage, where the board is the whole surface rather than a strip. */
  tall?: boolean;
}) {
  const canvas = useRef<HTMLCanvasElement | null>(null);
  const drawing = useRef<[number, number][] | null>(null);
  const activePointerId = useRef<number | null>(null);
  const paintRef = useRef<() => void>(() => {});
  const [color, setColor] = useState(COLORS[0]);
  const [width, setWidth] = useState(4);
  const [tool, setTool] = useState<"pen" | "point">("pen");

  /** Repaint everything. Cheap at whiteboard scale, and it means there is exactly one code path for
   *  "what the board looks like" — no incremental state to drift out of step. */
  function paint() {
    const c = canvas.current;
    const ctx = c?.getContext("2d");
    if (!c || !ctx || c.width <= 0 || c.height <= 0) return;
    const { width: w, height: h } = c;
    ctx.clearRect(0, 0, w, h);
    ctx.lineCap = "round";
    ctx.lineJoin = "round";
    const all = drawing.current ? [...strokes, { pts: drawing.current, color, w: width }] : strokes;
    for (const s of all) {
      if (s.pts.length < 1) continue;
      ctx.strokeStyle = s.color;
      ctx.lineWidth = s.w * (w / 1000);
      ctx.beginPath();
      ctx.moveTo(s.pts[0][0] * w, s.pts[0][1] * h);
      for (const [x, y] of s.pts.slice(1)) ctx.lineTo(x * w, y * h);
      if (s.pts.length === 1) ctx.lineTo(s.pts[0][0] * w + 0.1, s.pts[0][1] * h);
      ctx.stroke();
    }
    // Pointer pulses fade over their lifetime, so "look here" reads as a gesture rather than a mark.
    const now = Date.now();
    for (const p of pings) {
      const age = (now - p.at) / 2000;
      if (age < 0 || age > 1) continue;
      ctx.beginPath();
      ctx.arc(p.x * w, p.y * h, (10 + age * 26) * (w / 1000), 0, Math.PI * 2);
      ctx.strokeStyle = `rgba(255,166,66,${(1 - age).toFixed(2)})`;
      ctx.lineWidth = 3 * (w / 1000);
      ctx.stroke();
    }
  }

  function syncBackingStore(c: HTMLCanvasElement) {
    const r = c.getBoundingClientRect();
    const next = computeBackingSize(r.width, r.height, window.devicePixelRatio || 1);
    if (!next) return;
    if (c.width !== next.width || c.height !== next.height) {
      c.width = next.width;
      c.height = next.height;
    }
    paintRef.current();
  }

  useEffect(() => {
    paintRef.current = paint;
    paint();
  });

  // Pulses need repainting while they fade, and only then — an always-on loop would burn a frame
  // budget on a static board.
  useEffect(() => {
    if (!pings.some((p) => Date.now() - p.at < 2000)) return;
    const t = setInterval(() => paintRef.current(), 60);
    return () => clearInterval(t);
  }, [pings]);

  // Match the backing store to the displayed size, so lines are crisp rather than scaled.
  useEffect(() => {
    const c = canvas.current;
    if (!c) return;
    const fit = () => syncBackingStore(c);
    fit();
    const ro = new ResizeObserver(fit);
    ro.observe(c);
    return () => ro.disconnect();
  }, []);

  function at(e: React.PointerEvent<HTMLCanvasElement>): [number, number] | null {
    return normalizePoint(e.clientX, e.clientY, e.currentTarget.getBoundingClientRect());
  }

  function commitStroke() {
    const pts = drawing.current;
    drawing.current = null;
    activePointerId.current = null;
    if (pts && pts.length) onStroke({ pts, color, w: width });
    paint();
  }

  const btn = "inline-flex min-h-[44px] items-center rounded-pill px-2.5 py-0.5 text-[11.5px] font-semibold sm:min-h-[36px] sm:px-3";
  return (
    <div className={tall ? "flex min-h-0 flex-1 flex-col bg-space-1" : "flex shrink-0 flex-col bg-space-1"}>
      <div className="flex shrink-0 flex-wrap items-center gap-1 border-b border-line bg-space-2 px-1.5 py-1.5 sm:gap-1.5 sm:px-2">
        {TOOLS.map((t) => (
          <button key={t.k} type="button" onClick={() => setTool(t.k)} title={t.hint}
            className={`${btn} ${tool === t.k ? "bg-yang text-on-accent" : "border border-line text-ink-2 hover:text-ink"}`}>
            {t.label}
          </button>
        ))}
        <span className="mx-0.5 hidden h-4 w-px bg-line sm:mx-1 sm:inline-block" aria-hidden />
        {COLORS.map((c) => (
          <button key={c} type="button" onClick={() => { setColor(c); setTool("pen"); }} aria-label={`Colour ${c}`}
            className={`grid h-11 w-11 place-items-center rounded-full sm:h-9 sm:w-9 ${color === c ? "ring-2 ring-ink" : ""}`}
            ><span className="h-5 w-5 rounded-full border-2 border-line sm:h-6 sm:w-6" style={{ background: c }} /></button>
        ))}
        {[2, 4, 8].map((w) => (
          <button key={w} type="button" onClick={() => { setWidth(w); setTool("pen"); }} aria-label={`Pen ${w}`}
            className={`grid h-11 w-11 place-items-center rounded-full sm:h-9 sm:w-9 ${width === w ? "bg-veil/[0.14]" : "hover:bg-veil/[0.07]"}`}>
            <span className="rounded-full bg-ink-2" style={{ width: w + 2, height: w + 2 }} />
          </button>
        ))}
        <div className="ms-auto flex items-center gap-1">
          <button type="button" onClick={onUndo} disabled={!canUndo}
            className={`${btn} border border-line text-ink-2 hover:text-ink disabled:opacity-40`}>Undo</button>
          <button type="button" onClick={onClear}
            className={`${btn} border border-line text-ink-2 hover:text-ink`}>Clear</button>
        </div>
      </div>
      <canvas
        ref={canvas}
        className={`w-full cursor-crosshair touch-none bg-[#0C1E32] ${
          tall
            ? "min-h-[120px] flex-1 sm:min-h-[180px] [@media(max-height:500px)]:min-h-[88px]"
            : "h-[220px] shrink-0 sm:h-[260px] [@media(max-height:500px)]:h-[160px]"
        }`}
        aria-label="Shared whiteboard"
        onPointerDown={(e) => {
          if (activePointerId.current !== null && activePointerId.current !== e.pointerId) return;
          const c = e.currentTarget;
          if (c.width <= 0 || c.height <= 0) syncBackingStore(c);
          const pt = at(e);
          if (!pt) return;
          if (tool === "point") { onPoint(pt[0], pt[1]); return; }
          e.preventDefault();
          activePointerId.current = e.pointerId;
          try { c.setPointerCapture(e.pointerId); } catch { /* synthetic or unsupported pointerId */ }
          drawing.current = [pt];
          paint();
        }}
        onPointerMove={(e) => {
          if (!drawing.current || activePointerId.current !== e.pointerId) return;
          const pt = at(e);
          if (!pt) return;
          drawing.current.push(pt);
          paint();
        }}
        onPointerUp={(e) => {
          if (activePointerId.current !== e.pointerId) return;
          commitStroke();
        }}
        onPointerCancel={(e) => {
          if (activePointerId.current !== e.pointerId) return;
          commitStroke();
        }}
        onPointerLeave={(e) => {
          if (!drawing.current || activePointerId.current !== e.pointerId) return;
          const captured = typeof e.currentTarget.hasPointerCapture === "function"
            && e.currentTarget.hasPointerCapture(e.pointerId);
          if (!shouldCommitOnLeave(captured)) return;
          commitStroke();
        }}
      />
      <p className="shrink-0 px-2 py-1 text-[10.5px] leading-snug text-ink-3 sm:text-[11px]">
        Strokes travel as room messages — the board is exactly as (un)private as the room: not encrypted.
      </p>
    </div>
  );
}
