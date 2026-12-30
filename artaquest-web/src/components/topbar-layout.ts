/**
 * Pure geometry helper for the sticky Topbar's search field at lg+ (`useWide()`).
 *
 * `getBoundingClientRect()` always returns physical viewport coordinates (`left`, `right`),
 * regardless of `dir="ltr"` or `dir="rtl"`. In LTR the start zone (`startRects`, logo) sits
 * on the physical left and the end zone (`endRects`, controls) sits on the physical right;
 * in RTL they swap physical sides. Computing physical bounds from `rtl` prevents the search
 * bar from collapsing to 160px off the right edge of the viewport on RTL locales (#530).
 */
export interface HorizontalRect {
  left: number;
  right: number;
}

export interface ContentFrameRect {
  left: number;
  width: number;
}

export interface TopbarFieldStyle {
  left: number;
  width: number;
}

const GAP = 8;
const MIN_WIDTH = 160;

export function computeTopbarFieldStyle(params: {
  frame: ContentFrameRect;
  startRects: readonly HorizontalRect[];
  endRects: readonly HorizontalRect[];
  viewportWidth: number;
  rtl: boolean;
}): TopbarFieldStyle {
  const { frame, startRects, endRects, viewportWidth, rtl } = params;
  // Physical-left and physical-right zone rects: start/end swap sides under dir="rtl".
  const leftZone = rtl ? endRects : startRects;
  const rightZone = rtl ? startRects : endRects;

  const minLeft = (leftZone.length ? Math.max(...leftZone.map((r) => r.right)) : 0) + GAP;
  const maxRight = (rightZone.length ? Math.min(...rightZone.map((r) => r.left)) : viewportWidth) - GAP;

  const rawLeft = Math.max(frame.left, minLeft);
  const rawRight = Math.min(frame.left + frame.width, maxRight);

  if (rawRight - rawLeft >= MIN_WIDTH) {
    return { left: rawLeft, width: rawRight - rawLeft };
  }

  // Fallback when the available gap is tight: keep the field inside the viewport.
  const avail = Math.max(0, maxRight - minLeft);
  const width = Math.min(Math.max(MIN_WIDTH, avail), Math.max(0, viewportWidth - 2 * GAP));
  const maxLeft = Math.max(GAP, viewportWidth - width - GAP);
  const preferredLeft = Math.min(Math.max(minLeft, rawLeft), maxRight - width);
  const left = Math.max(GAP, Math.min(preferredLeft, maxLeft));
  return { left, width };
}
