import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  ARASH_WORKED_EXAMPLE,
  BIRTH_VALUE,
  LOW_VALUE,
  ageAtYear,
  computePchipSlopes,
  deriveLifePathKnots,
  evaluatePchip,
  parseBirthYear,
  pchipToSvgPath,
  validateLifePath,
  type LifePathPoint,
} from "./life-path.ts";

describe("life-path derivation", () => {
  it("matches the owner's worked example (born 1994-02-15, lows 2002, 2014, 2026)", () => {
    const { birthYear, knots } = deriveLifePathKnots(
      ARASH_WORKED_EXAMPLE.points,
      ARASH_WORKED_EXAMPLE.birthDate,
      ARASH_WORKED_EXAMPLE.currentYear,
    );

    assert.ok(Math.abs(birthYear - 1994.1233) < 0.01);
    assert.equal(knots.length, 7);

    // Birth 1994.1 at 4
    assert.equal(knots[0].type, "birth");
    assert.ok(Math.abs(knots[0].year - 1994.1233) < 0.01);
    assert.equal(knots[0].value, BIRTH_VALUE);

    // Derived high ~1998 at 6
    assert.equal(knots[1].type, "high");
    assert.equal(knots[1].derived, true);
    assert.ok(Math.abs(knots[1].year - 1998.0617) < 0.1);
    assert.equal(knots[1].value, 6);

    // Low 2002 at 2
    assert.equal(knots[2].type, "low");
    assert.equal(knots[2].derived, false);
    assert.equal(knots[2].year, 2002);
    assert.equal(knots[2].value, LOW_VALUE);

    // Derived high 2008 at 7
    assert.equal(knots[3].type, "high");
    assert.equal(knots[3].derived, true);
    assert.equal(knots[3].year, 2008);
    assert.equal(knots[3].value, 7);

    // Low 2014 at 2
    assert.equal(knots[4].type, "low");
    assert.equal(knots[4].derived, false);
    assert.equal(knots[4].year, 2014);
    assert.equal(knots[4].value, LOW_VALUE);

    // Derived high 2020 at 8
    assert.equal(knots[5].type, "high");
    assert.equal(knots[5].derived, true);
    assert.equal(knots[5].year, 2020);
    assert.equal(knots[5].value, 8);

    // Low 2026 at 2 (ends on a low since 2026 is currentYear)
    assert.equal(knots[6].type, "low");
    assert.equal(knots[6].derived, false);
    assert.equal(knots[6].year, 2026);
    assert.equal(knots[6].value, LOW_VALUE);
  });

  it("inserts a derived midpoint low between consecutive entered highs", () => {
    const pts: LifePathPoint[] = [
      { year: 2002, type: "low" },
      { year: 2006, type: "high", label: "Peak A" },
      { year: 2014, type: "high", label: "Peak B" },
      { year: 2026, type: "low" },
    ];
    const { knots } = deriveLifePathKnots(pts, "1994-02-15", 2026);
    const derivedLows = knots.filter((k) => k.type === "low" && k.derived);
    assert.equal(derivedLows.length, 1);
    assert.equal(derivedLows[0].year, 2010);
    assert.equal(derivedLows[0].value, LOW_VALUE);

    // Verify strict low/high alternation after birth
    for (let i = 2; i < knots.length; i++) {
      assert.notEqual(knots[i].type, knots[i - 1].type);
    }
  });

  it("uses an entered high's year in its interval without inserting an extra midpoint", () => {
    const pts: LifePathPoint[] = [
      { year: 2002, type: "low" },
      { year: 2011, type: "high", label: "Breakthrough" },
      { year: 2014, type: "low" },
      { year: 2026, type: "low" },
    ];
    const { knots } = deriveLifePathKnots(pts, "1994-02-15", 2026);
    const highs = knots.filter((k) => k.type === "high");
    assert.equal(highs.length, 3);
    assert.equal(highs[1].year, 2011);
    assert.equal(highs[1].derived, false);
    assert.equal(highs[1].label, "Breakthrough");
    assert.ok(highs[0].value < highs[1].value && highs[1].value < highs[2].value);
  });

  it("keeps highs strictly increasing and capped below 10 even with 10 lows", () => {
    const pts: LifePathPoint[] = [];
    for (let y = 2000; y <= 2018; y += 2) pts.push({ year: y, type: "low" });
    const { knots } = deriveLifePathKnots(pts, "1994-02-15", 2026);
    const highs = knots.filter((k) => k.type === "high");
    assert.ok(highs.length >= 10);
    for (let i = 1; i < highs.length; i++) {
      assert.ok(highs[i].value > highs[i - 1].value, `high ${i} must exceed high ${i - 1}`);
    }
    assert.ok(highs[highs.length - 1].value < 10);
  });

  it("handles edge cases: empty points, one low, low in birth year, low in current year", () => {
    // Empty points -> 1-knot birth-only array
    const empty = deriveLifePathKnots([], "1994-02-15", 2026);
    assert.equal(empty.knots.length, 1);
    assert.equal(empty.knots[0].type, "birth");
    assert.equal(empty.knots[0].value, BIRTH_VALUE);

    // One low before current year -> ends on derived high at currentYear
    const oneLow = deriveLifePathKnots([{ year: 2010, type: "low" }], "1994-02-15", 2026);
    assert.equal(oneLow.knots.length, 4);
    assert.equal(oneLow.knots[3].year, 2026);
    assert.equal(oneLow.knots[3].type, "high");

    // Low in birth year -> strictly increasing x, no midpoint inserted before it
    const birthLow = deriveLifePathKnots([{ year: 1994, type: "low" }], "1994-02-15", 2026);
    assert.equal(birthLow.knots[0].type, "birth");
    assert.equal(birthLow.knots[1].type, "low");
    assert.ok(birthLow.knots[1].year > birthLow.knots[0].year);
    assert.equal(birthLow.knots[birthLow.knots.length - 1].year, 2026);

    // Low in current year only -> birth -> midpoint high -> low at current year
    const currentLow = deriveLifePathKnots([{ year: 2026, type: "low" }], "1994-02-15", 2026);
    assert.equal(currentLow.knots.length, 3);
    assert.equal(currentLow.knots[2].year, 2026);
    assert.equal(currentLow.knots[2].type, "low");
  });
});

describe("PCHIP monotone cubic interpolation", () => {
  const cases: { name: string; points: LifePathPoint[] }[] = [
    { name: "worked example", points: ARASH_WORKED_EXAMPLE.points },
    { name: "one low", points: [{ year: 2010, type: "low" }] },
    { name: "low in birth year", points: [{ year: 1994, type: "low" }, { year: 2015, type: "low" }] },
    { name: "low in current year", points: [{ year: 2026, type: "low" }] },
  ];

  for (const tc of cases) {
    it(`passes through every knot with zero overshoot (${tc.name})`, () => {
      const { knots } = deriveLifePathKnots(tc.points, "1994-02-15", 2026);
      const slopes = computePchipSlopes(knots);

      // Exact interpolation at every knot
      for (const k of knots) {
        const y = evaluatePchip(knots, k.year, slopes);
        assert.ok(Math.abs(y - k.value) < 1e-9, `expected ${k.value} at ${k.year}, got ${y}`);
      }

      // Zero overshoot & monotonicity inside every interval
      for (let i = 0; i < knots.length - 1; i++) {
        const a = knots[i];
        const b = knots[i + 1];
        const lo = Math.min(a.value, b.value);
        const hi = Math.max(a.value, b.value);
        const dir = Math.sign(b.value - a.value);
        let prev = a.value;
        const steps = 40;
        for (let s = 1; s <= steps; s++) {
          const x = a.year + ((b.year - a.year) * s) / steps;
          const y = evaluatePchip(knots, x, slopes);
          assert.ok(y >= lo - 1e-9 && y <= hi + 1e-9, `overshoot in [${a.year}, ${b.year}]: ${y} outside [${lo}, ${hi}]`);
          if (dir > 0) assert.ok(y >= prev - 1e-9, `non-monotone rise at ${x}`);
          if (dir < 0) assert.ok(y <= prev + 1e-9, `non-monotone fall at ${x}`);
          prev = y;
        }
      }

      // Valid SVG path with finite coordinates
      const d = pchipToSvgPath(
        knots,
        (yr) => ((yr - 1994) / 32) * 600,
        (val) => 200 - (val / 10) * 180,
      );
      assert.ok(d.startsWith("M "));
      assert.ok(d.includes(" C "));
      assert.ok(!d.includes("NaN") && !d.includes("Infinity"));
    });
  }
});

describe("life-path validation & helpers", () => {
  it("parses birth dates and computes age", () => {
    const by = parseBirthYear("1994-02-15");
    assert.ok(by !== null && Math.abs(by - 1994.1233) < 0.001);
    assert.equal(parseBirthYear("not-a-date"), null);
    assert.equal(parseBirthYear("1994-02-30"), null);
    assert.equal(ageAtYear(2026, by), 32);
  });

  it("rejects invalid years, duplicates, missing lows, and over-limit counts", () => {
    assert.equal(validateLifePath([{ year: 1993, type: "low" }], "1994-02-15", 2026).ok, false);
    assert.equal(validateLifePath([{ year: 2027, type: "low" }], "1994-02-15", 2026).ok, false);
    assert.equal(validateLifePath([{ year: 2010.5, type: "low" }], "1994-02-15", 2026).ok, false);
    assert.equal(
      validateLifePath([{ year: 2010, type: "low" }, { year: 2010, type: "high" }], "1994-02-15", 2026).ok,
      false,
    );
    assert.equal(validateLifePath([{ year: 2010, type: "high" }], "1994-02-15", 2026).ok, false);

    const elevenLows: LifePathPoint[] = Array.from({ length: 11 }, (_, i) => ({ year: 2000 + i, type: "low" }));
    assert.equal(validateLifePath(elevenLows, "1994-02-15", 2026).ok, false);

    const thirteenPoints: LifePathPoint[] = [
      ...Array.from({ length: 10 }, (_, i) => ({ year: 2000 + i, type: "low" as const })),
      { year: 2015, type: "high" },
      { year: 2016, type: "high" },
      { year: 2017, type: "high" },
    ];
    assert.equal(validateLifePath(thirteenPoints, "1994-02-15", 2026).ok, false);

    const valid = validateLifePath(
      [
        { year: 2014, type: "low", label: "  Grad school  " },
        { year: 2002, type: "low" },
        { year: 2020, type: "high", label: "Founded" },
      ],
      "1994-02-15",
      2026,
    );
    assert.equal(valid.ok, true);
    if (valid.ok) {
      assert.deepEqual(valid.points.map((p) => p.year), [2002, 2014, 2020]);
      assert.equal(valid.points[1].label, "Grad school");
    }
  });
});
