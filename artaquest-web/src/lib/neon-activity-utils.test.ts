import test from "node:test";
import assert from "node:assert/strict";
import {
  formatCompactTokens,
  formatIdleAge,
  formatHourLabel,
  seriesValues,
  chartTickLabels,
  type NeonSeriesPoint,
} from "./neon-activity-utils.ts";

test("formatCompactTokens formats counts across scales", () => {
  assert.equal(formatCompactTokens(0), "0");
  assert.equal(formatCompactTokens(-5), "0");
  assert.equal(formatCompactTokens(420), "420");
  assert.equal(formatCompactTokens(1_250), "1.3K");
  assert.equal(formatCompactTokens(25_400), "25K");
  assert.equal(formatCompactTokens(2_450_000), "2.5M");
});

test("formatIdleAge handles null, seconds, minutes, hours, and days", () => {
  assert.equal(formatIdleAge(null), "Never");
  assert.equal(formatIdleAge(15), "<1m ago");
  assert.equal(formatIdleAge(600), "10m ago");
  assert.equal(formatIdleAge(3600), "1h ago");
  assert.equal(formatIdleAge(5400), "1h 30m ago");
  assert.equal(formatIdleAge(172800), "2d ago");
});

test("seriesValues extracts total and per-Neon token series", () => {
  const pts: NeonSeriesPoint[] = [
    {
      hour_ts: 1797724800,
      iso: "2026-12-20T00:00:00Z",
      total_tokens: 300,
      output_tokens: 100,
      input_tokens: 200,
      calls: 3,
      errors: 0,
      by_neon: { A: 100, B: 200, C: 0, D: 0, E: 0 },
      by_neon_output: { A: 40, B: 60, C: 0, D: 0, E: 0 },
    },
    {
      hour_ts: 1797728400,
      iso: "2026-12-20T01:00:00Z",
      total_tokens: 500,
      output_tokens: 250,
      input_tokens: 250,
      calls: 5,
      errors: 1,
      by_neon: { A: 0, B: 150, C: 350, D: 0, E: 0 },
      by_neon_output: { A: 0, B: 50, C: 200, D: 0, E: 0 },
    },
  ];
  assert.deepEqual(seriesValues(pts, "total"), [300, 500]);
  assert.deepEqual(seriesValues(pts, "B"), [200, 150]);
  assert.deepEqual(seriesValues(pts, "C"), [0, 350]);
  assert.equal(formatHourLabel(pts[0].iso, "24h"), "00:00 UTC");
  assert.equal(formatHourLabel(pts[0].iso, "7d"), "12-20 00h");
  assert.deepEqual(chartTickLabels(pts, "24h"), {
    start: "00:00 UTC",
    mid: "00:00 UTC",
    end: "01:00 UTC",
  });
});
