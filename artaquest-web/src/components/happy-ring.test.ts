import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
  HAPPY_SCORE_MAX,
  clampHappyScore,
  formatHappyPercent,
  happyProps,
  happyRingGeometry,
  happyScoreAriaLabel,
  isHappyScored,
  normalizeHappyLeaderboard,
  type HappyLeaderboardItem,
} from "./happy-ring.ts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));

test("happyRingGeometry computes exact arc length for 0, 50, and strictly < 100 max", () => {
  const g0 = happyRingGeometry(0);
  const g50 = happyRingGeometry(50);
  const gMax = happyRingGeometry(100);
  const expectedCirc = 2 * Math.PI * g0.radius;

  assert.equal(g0.clampedScore, 0);
  assert.ok(Math.abs(g0.circumference - expectedCirc) < 1e-9);
  assert.equal(g0.arcLength, 0);
  assert.ok(Math.abs(g0.dashOffset - expectedCirc) < 1e-9);

  assert.equal(g50.clampedScore, 50);
  assert.ok(Math.abs(g50.arcLength - expectedCirc / 2) < 1e-9);
  assert.ok(Math.abs(g50.dashOffset - expectedCirc / 2) < 1e-9);

  assert.equal(gMax.clampedScore, HAPPY_SCORE_MAX);
  assert.ok(gMax.clampedScore < 100);
  assert.ok(gMax.dashOffset > 0);
});

test("clampHappyScore preserves continuous float precision and enforces strictly < 100", () => {
  assert.equal(clampHappyScore(-15), 0);
  assert.equal(clampHappyScore(100), HAPPY_SCORE_MAX);
  assert.equal(clampHappyScore(142.8), HAPPY_SCORE_MAX);
  assert.equal(clampHappyScore(72.6341), 72.6341);
  assert.equal(clampHappyScore(99.7989), 99.7989);
  assert.equal(clampHappyScore(Number.NaN), 0);
});

test("isHappyScored renders no ring for null, no_face, unscored, or opted_out", () => {
  assert.equal(isHappyScored(null, "unscored"), false);
  assert.equal(isHappyScored(undefined, undefined), false);
  assert.equal(isHappyScored(Number.NaN, "scored"), false);
  assert.equal(isHappyScored(0, "no_face"), false);
  assert.equal(isHappyScored(80, "no_face"), false);
  assert.equal(isHappyScored(0, "unscored"), false);
  assert.equal(isHappyScored(92.4, "opted_out"), false);
  assert.equal(isHappyScored(null, "scored"), false);

  assert.equal(isHappyScored(4.4769, "scored"), true);
  assert.equal(isHappyScored(73.1234, "scored"), true);
  assert.equal(isHappyScored(99.7989, undefined), true);
});

test("happyProps extracts snake_case or camelCase and stays empty when absent", () => {
  assert.deepEqual(happyProps(null), {});
  assert.deepEqual(happyProps({ name: "Ada" }), {});
  assert.deepEqual(happyProps({ happy_score: 73.4567, happy_status: "scored" }), {
    happyScore: 73.4567,
    happyStatus: "scored",
  });
  assert.deepEqual(happyProps({ happyScore: null, happyStatus: "opted_out" }), {
    happyScore: null,
    happyStatus: "opted_out",
  });
});

test("Avatar keeps legacy markup path when happy props are absent", () => {
  const uiSrc = fs.readFileSync(path.join(__dirname, "ui.tsx"), "utf8");
  assert.match(uiSrc, /happyScore\?:\s*number\s*\|\s*null/);
  assert.match(uiSrc, /happyStatus\?:\s*string\s*\|\s*null/);
  assert.match(uiSrc, /isHappyScored\(happyScore,\s*happyStatus\)/);
  assert.equal(isHappyScored(undefined, undefined), false);
});

test("formatHappyPercent and happyScoreAriaLabel format 2-decimal locale percentages strictly below 100%", () => {
  assert.equal(formatHappyPercent(73.456, "en"), "73.46%");
  assert.equal(formatHappyPercent(4.4769, "en"), "4.48%");
  assert.equal(formatHappyPercent(99.7989, "en"), "99.80%");
  assert.equal(formatHappyPercent(99.999, "en"), "99.99%");
  assert.equal(formatHappyPercent(100, "en"), "99.99%");
  assert.equal(happyScoreAriaLabel(73.456, "en"), "Happy score 73.46%");
  const faPct = formatHappyPercent(73.456, "fa");
  assert.ok(faPct.length > 0 && faPct !== "NaN");
});

test("normalizeHappyLeaderboard sorts by full float happy_score DESC, id ASC without rounding ties", () => {
  assert.deepEqual(normalizeHappyLeaderboard([]), []);
  assert.deepEqual(normalizeHappyLeaderboard(null), []);

  const raw: HappyLeaderboardItem[] = [
    { rank: 9, id: 12, name: "Bob", slug: "bob", avatar: "/b.jpg", happy_score: 80.1234, happy_status: "scored" },
    { rank: 8, id: 5, name: "Ada", slug: "ada", avatar: "/a.jpg", happy_score: 80.1239, happy_status: "scored" },
    { rank: 7, id: 2, name: "Cara", slug: "cara", avatar: "/c.jpg", happy_score: 99.7989, happy_status: "scored" },
    { rank: 6, id: 3, name: "Opted", slug: "opted", avatar: "/o.jpg", happy_score: 99.9, happy_status: "opted_out" },
    { rank: 5, id: 4, name: "NoFace", slug: "nf", avatar: "/n.jpg", happy_score: null, happy_status: "no_face" },
  ];

  const sorted = normalizeHappyLeaderboard(raw);
  assert.equal(sorted.length, 3);
  assert.deepEqual(
    sorted.map((r) => [r.rank, r.id, r.happy_score]),
    [
      [1, 2, 99.7989],
      [2, 5, 80.1239],
      [3, 12, 80.1234],
    ],
  );
});
