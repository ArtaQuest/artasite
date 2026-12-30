import test from "node:test";
import assert from "node:assert/strict";
import { computeTopbarFieldStyle } from "./topbar-layout.ts";

test("LTR 1440px: aligns search bar to content column when clear of controls", () => {
  const style = computeTopbarFieldStyle({
    frame: { left: 320, width: 686 },
    startRects: [{ left: 40, right: 190 }],
    endRects: [
      { left: 1020, right: 1056 },
      { left: 1068, right: 1180 },
      { left: 1192, right: 1228 },
    ],
    viewportWidth: 1440,
    rtl: false,
  });

  assert.deepEqual(style, { left: 320, width: 686 });
});

test("LTR 1024px: clamps left edge clear of logo when content column starts under wordmark", () => {
  const style = computeTopbarFieldStyle({
    frame: { left: 92, width: 570 },
    startRects: [{ left: 23, right: 175 }],
    endRects: [{ left: 760, right: 1008 }],
    viewportWidth: 1024,
    rtl: false,
  });

  // minLeft = 175 + 8 = 183, right = min(662, 752) = 662
  assert.deepEqual(style, { left: 183, width: 479 });
});

test("RTL 1440px: aligns search bar to content column instead of clamping off-screen (#530)", () => {
  // In dir="rtl", start zone (logo) sits on the physical right and end zone (controls) on the physical left.
  const style = computeTopbarFieldStyle({
    frame: { left: 434, width: 686 },
    startRects: [{ left: 1250, right: 1400 }],
    endRects: [
      { left: 384, right: 420 },
      { left: 260, right: 372 },
      { left: 212, right: 248 },
    ],
    viewportWidth: 1440,
    rtl: true,
  });

  // minLeft = 420 + 8 = 428, maxRight = 1250 - 8 = 1242 -> frame [434, 1120] fits cleanly.
  assert.deepEqual(style, { left: 434, width: 686 });
});

test("RTL 1024px: clamps right edge clear of physical-right logo and stays inside viewport (#530)", () => {
  const style = computeTopbarFieldStyle({
    frame: { left: 362, width: 570 },
    startRects: [{ left: 849, right: 1001 }],
    endRects: [
      { left: 220, right: 264 },
      { left: 16, right: 208 },
    ],
    viewportWidth: 1024,
    rtl: true,
  });

  // minLeft = 264 + 8 = 272, maxRight = 849 - 8 = 841 -> [362, 841] -> width = 479
  assert.deepEqual(style, { left: 362, width: 479 });
  assert.ok(style.left >= 8 && style.left + style.width <= 1024 - 8);
});

test("tight viewport fallback never overflows right edge of viewport", () => {
  const style = computeTopbarFieldStyle({
    frame: { left: 700, width: 200 },
    startRects: [{ left: 900, right: 1010 }],
    endRects: [{ left: 20, right: 820 }],
    viewportWidth: 1024,
    rtl: true,
  });

  assert.ok(style.left >= 8);
  assert.ok(style.left + style.width <= 1024 - 8);
  assert.equal(style.width, 160);
});

test("RTL 1024px: clamps physical-left edge clear of endRects controls", () => {
  const style = computeTopbarFieldStyle({
    frame: { left: 180, width: 570 },
    startRects: [{ left: 849, right: 1001 }],
    endRects: [
      { left: 220, right: 264 },
      { left: 16, right: 208 },
    ],
    viewportWidth: 1024,
    rtl: true,
  });

  // minLeft = max(264, 208) + 8 = 272, maxRight = 849 - 8 = 841 -> [272, 750] -> width = 478
  assert.deepEqual(style, { left: 272, width: 478 });
});

test("empty startRects/endRects fallback clamps cleanly to viewport edges", () => {
  const ltrStyle = computeTopbarFieldStyle({
    frame: { left: 0, width: 1024 },
    startRects: [],
    endRects: [],
    viewportWidth: 1024,
    rtl: false,
  });
  const rtlStyle = computeTopbarFieldStyle({
    frame: { left: 0, width: 1024 },
    startRects: [],
    endRects: [],
    viewportWidth: 1024,
    rtl: true,
  });

  // minLeft = 0 + 8 = 8, maxRight = 1024 - 8 = 1016 -> [8, 1016] -> width = 1008
  assert.deepEqual(ltrStyle, { left: 8, width: 1008 });
  assert.deepEqual(rtlStyle, { left: 8, width: 1008 });
});
