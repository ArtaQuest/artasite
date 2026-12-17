/**
 * Pure, DOM-free geometry and pointer helpers for the shared call whiteboard.
 *
 * Kept separate from Whiteboard.tsx so react-refresh stays clean and `node --test`
 * can verify coordinate normalization, backing-store sizing, and pointer-capture
 * commit rules without a browser DOM.
 */

export interface CanvasRectLike {
  left: number;
  top: number;
  width: number;
  height: number;
}

/**
 * Convert client pointer coordinates into clamped `[0..1, 0..1]` canvas coordinates.
 * Returns `null` when the canvas has zero/invalid dimensions so collapsed layouts
 * never emit `NaN` or `Infinity` strokes.
 */
export function normalizePoint(
  clientX: number,
  clientY: number,
  rect: CanvasRectLike,
): [number, number] | null {
  if (
    !Number.isFinite(clientX) ||
    !Number.isFinite(clientY) ||
    !Number.isFinite(rect.left) ||
    !Number.isFinite(rect.top) ||
    !Number.isFinite(rect.width) ||
    !Number.isFinite(rect.height) ||
    rect.width <= 0 ||
    rect.height <= 0
  ) {
    return null;
  }
  const x = Math.max(0, Math.min(1, (clientX - rect.left) / rect.width));
  const y = Math.max(0, Math.min(1, (clientY - rect.top) / rect.height));
  return [x, y];
}

/**
 * Compute integer canvas backing-store dimensions from CSS pixels and devicePixelRatio.
 * Returns `null` when the element is not laid out (`width <= 0` or `height <= 0`) so
 * hidden/collapsed states do not zero out and wipe the canvas buffer.
 */
export function computeBackingSize(
  rectWidth: number,
  rectHeight: number,
  dpr: number,
): { width: number; height: number } | null {
  if (
    !Number.isFinite(rectWidth) ||
    !Number.isFinite(rectHeight) ||
    rectWidth <= 0 ||
    rectHeight <= 0
  ) {
    return null;
  }
  const safeDpr = Number.isFinite(dpr) ? Math.max(1, Math.min(2, dpr)) : 1;
  return {
    width: Math.max(1, Math.round(rectWidth * safeDpr)),
    height: Math.max(1, Math.round(rectHeight * safeDpr)),
  };
}

/**
 * When the canvas holds pointer capture, `pointerleave` can fire while the user drags
 * past the edge — `pointerup` / `pointercancel` will still fire reliably, so leave
 * must not prematurely split the stroke.
 */
export function shouldCommitOnLeave(hasPointerCapture: boolean): boolean {
  return !hasPointerCapture;
}
