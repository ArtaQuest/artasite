import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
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

test("happyRingGeometry computes exact arc length for 0, 50, and 100", () => {
  const g0 = happyRingGeometry(0);
  const g50 = happyRingGeometry(50);
  const g100 = happyRingGeometry(100);
  const expectedCirc = 2 * Math.PI * g0.radius;

  assert.equal(g0.clampedScore, 0);
  assert.ok(Math.abs(g0.circumference - expectedCirc) < 1e-9);
  assert.equal(g0.arcLength, 0);
  assert.ok(Math.abs(g0.dashOffset - expectedCirc) < 1e-9);

  assert.equal(g50.clampedScore, 50);
  assert.ok(Math.abs(g50.arcLength - expectedCirc / 2) < 1e-9);
  assert.ok(Math.abs(g50.dashOffset - expectedCirc / 2) < 1e-9);

  assert.equal(g100.clampedScore, 100);
  assert.ok(Math.abs(g100.arcLength - expectedCirc) < 1e-9);
  assert.ok(Math.abs(g100.dashOffset) < 1e-9);
});

test("clampHappyScore bounds out-of-range and non-finite inputs", () => {
  assert.equal(clampHappyScore(-15), 0);
  assert.equal(clampHappyScore(142.8), 100);
  assert.equal(clampHappyScore(72.6), 73);
  assert.equal(clampHappyScore(Number.NaN), 0);
});

test("isHappyScored renders no ring for null, no_face, unscored, or opted_out", () => {
  assert.equal(isHappyScored(null, "unscored"), false);
  assert.equal(isHappyScored(undefined, undefined), false);
  assert.equal(isHappyScored(Number.NaN, "scored"), false);
  assert.equal(isHappyScored(0, "no_face"), false);
  assert.equal(isHappyScored(80, "no_face"), false);
  assert.equal(isHappyScored(0, "unscored"), false);
  assert.equal(isHappyScored(92, "opted_out"), false);
  assert.equal(isHappyScored(null, "scored"), false);

  assert.equal(isHappyScored(0, "scored"), true);
  assert.equal(isHappyScored(73, "scored"), true);
  assert.equal(isHappyScored(100, undefined), true);
});

test("happyProps extracts snake_case or camelCase and stays empty when absent", () => {
  assert.deepEqual(happyProps(null), {});
  assert.deepEqual(happyProps({ name: "Ada" }), {});
  assert.deepEqual(happyProps({ happy_score: 73, happy_status: "scored" }), {
    happyScore: 73,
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

test("formatHappyPercent and happyScoreAriaLabel format locale percentages", () => {
  assert.equal(formatHappyPercent(73, "en"), "73%");
  assert.equal(happyScoreAriaLabel(73, "en"), "Happy score 73%");
  const faPct = formatHappyPercent(73, "fa");
  assert.ok(faPct.length > 0 && faPct !== "NaN");
});

test("normalizeHappyLeaderboard orders by happy_score DESC, id ASC and handles empty state", () => {
  assert.deepEqual(normalizeHappyLeaderboard([]), []);
  assert.deepEqual(normalizeHappyLeaderboard(null), []);

  const raw: HappyLeaderboardItem[] = [
    { rank: 9, id: 12, name: "Bob", slug: "bob", avatar: "/b.jpg", happy_score: 80, happy_status: "scored" },
    { rank: 8, id: 5, name: "Ada", slug: "ada", avatar: "/a.jpg", happy_score: 80, happy_status: "scored" },
    { rank: 7, id: 2, name: "Cara", slug: "cara", avatar: "/c.jpg", happy_score: 95, happy_status: "scored" },
    { rank: 6, id: 3, name: "Opted", slug: "opted", avatar: "/o.jpg", happy_score: 99, happy_status: "opted_out" },
    { rank: 5, id: 4, name: "NoFace", slug: "nf", avatar: "/n.jpg", happy_score: null, happy_status: "no_face" },
  ];

  const sorted = normalizeHappyLeaderboard(raw);
  assert.equal(sorted.length, 3);
  assert.deepEqual(
    sorted.map((r) => [r.rank, r.id, r.happy_score]),
    [
      [1, 2, 95],
      [2, 5, 80],
      [3, 12, 80],
    ],
  );
});
