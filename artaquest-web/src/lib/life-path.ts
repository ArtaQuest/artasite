/**
 * Guest Life Path — derivation, validation, and monotone cubic (PCHIP) interpolation.
 *
 * Pure TypeScript (no DOM/React imports) so Node unit tests and browser components share one source
 * of truth. Mirrors `AQ\LifePath` in `wp-content/plugins/aquest/src/LifePath.php`.
 */

export type LifePathVisibility = "public" | "hosts_only";
export type LifePathPointType = "low" | "high";

export type LifePathPoint = {
  year: number;
  type: LifePathPointType;
  label?: string;
};

export type LifePathKnot = {
  year: number;
  value: number;
  type: "birth" | LifePathPointType;
  derived: boolean;
  label: string;
};

export type LifePathPayload = {
  birth_date: string;
  birth_year?: number;
  current_year?: number;
  visibility: LifePathVisibility;
  points: LifePathPoint[];
  knots?: LifePathKnot[];
};

export const MIN_LOWS = 1;
export const MAX_LOWS = 10;
export const MAX_POINTS = 12;
export const LABEL_MAX = 40;

export const BIRTH_VALUE = 4;
export const LOW_VALUE = 2;
export const HIGH_START = 6;
export const HIGH_CAP = 9.5;

/** Owner's worked example — used as test fixture and form placeholder/example. */
export const ARASH_WORKED_EXAMPLE: {
  birthDate: string;
  currentYear: number;
  points: LifePathPoint[];
} = {
  birthDate: "1994-02-15",
  currentYear: 2026,
  points: [
    { year: 2002, type: "low", label: "" },
    { year: 2014, type: "low", label: "" },
    { year: 2026, type: "low", label: "" },
  ],
};

function roundN(v: number, digits: number): number {
  const f = 10 ** digits;
  return Math.round(v * f) / f;
}

/** Parse YYYY-MM-DD into a fractional calendar year (e.g. 1994-02-15 -> 1994.1233), or null. */
export function parseBirthYear(birthDate: string): number | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(birthDate || "").trim());
  if (!m) return null;
  const y = Number(m[1]);
  const mo = Number(m[2]);
  const d = Number(m[3]);
  if (y < 1900 || mo < 1 || mo > 12) return null;
  const leap = y % 4 === 0 && (y % 100 !== 0 || y % 400 === 0);
  const dim = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
  if (d < 1 || d > dim[mo - 1]) return null;
  let doy = d - 1;
  for (let i = 0; i < mo - 1; i++) doy += dim[i];
  return roundN(y + doy / (leap ? 366 : 365), 4);
}

export type LifePathValidation =
  | { ok: true; points: LifePathPoint[] }
  | { ok: false; code: string; message: string };

/** Validate guest-entered points against birth year, current year, and count limits. */
export function validateLifePath(
  points: readonly LifePathPoint[],
  birthDate: string,
  currentYear = new Date().getUTCFullYear(),
): LifePathValidation {
  if (!points.length) {
    return { ok: true, points: [] };
  }
  if (points.length > MAX_POINTS) {
    return {
      ok: false,
      code: "too_many_points",
      message: `You can mark at most ${MAX_POINTS} points in total.`,
    };
  }
  const birthFrac = parseBirthYear(birthDate);
  const minYear = birthFrac !== null ? Math.floor(birthFrac) : 1900;
  const seen = new Set<number>();
  let lowCount = 0;
  const clean: LifePathPoint[] = [];

  for (const pt of points) {
    if (!Number.isInteger(pt.year)) {
      return { ok: false, code: "bad_year", message: "Each life-path year must be a whole four-digit year." };
    }
    if (pt.year < minYear || pt.year > currentYear) {
      return {
        ok: false,
        code: "year_out_of_range",
        message: `Years must be between ${minYear} and ${currentYear}.`,
      };
    }
    if (seen.has(pt.year)) {
      return { ok: false, code: "duplicate_year", message: "Each marked year can only appear once." };
    }
    seen.add(pt.year);
    if (pt.type !== "low" && pt.type !== "high") {
      return { ok: false, code: "bad_type", message: "Each point must be a low or a high." };
    }
    if (pt.type === "low") lowCount += 1;
    clean.push({
      year: pt.year,
      type: pt.type,
      label: String(pt.label || "").replace(/\s+/g, " ").trim().slice(0, LABEL_MAX),
    });
  }

  if (lowCount < MIN_LOWS) {
    return { ok: false, code: "need_low", message: "Add at least one low year." };
  }
  if (lowCount > MAX_LOWS) {
    return { ok: false, code: "too_many_lows", message: `You can add at most ${MAX_LOWS} low years.` };
  }

  clean.sort((a, b) => a.year - b.year);
  return { ok: true, points: clean };
}

/**
 * Derive alternating low/high knots from entered points, birth date, and current year.
 *
 * Rules:
 * - Sort entered points by year.
 * - Whenever two consecutive points share a type, insert the opposite type at the midpoint year.
 * - Apply the same rule at the ends (birth -> first point, last point -> today).
 * - Birth sits at neutral (4), lows stay constant (2), highs strictly increase from 6 capped at 9.5.
 */
export function deriveLifePathKnots(
  points: readonly LifePathPoint[],
  birthDate: string,
  currentYear = new Date().getUTCFullYear(),
): { birthYear: number; currentYear: number; knots: LifePathKnot[] } {
  const byYear = new Map<number, { year: number; type: LifePathPointType; label: string }>();
  for (const pt of points) {
    const y = Math.trunc(pt.year);
    if (!Number.isFinite(y) || y < 1900 || y > currentYear) continue;
    byYear.set(y, {
      year: y,
      type: pt.type === "high" ? "high" : "low",
      label: String(pt.label || "").replace(/\s+/g, " ").trim().slice(0, LABEL_MAX),
    });
  }
  const entered = Array.from(byYear.values()).sort((a, b) => a.year - b.year);

  const parsedBirth = parseBirthYear(birthDate);
  const birthYear = parsedBirth !== null
    ? parsedBirth
    : entered.length > 0
      ? Math.max(1900, entered[0].year - 5)
      : currentYear - 25;
  const birthInt = Math.floor(birthYear);

  if (entered.length === 0) {
    return {
      birthYear,
      currentYear,
      knots: [
        { year: birthYear, value: BIRTH_VALUE, type: "birth", derived: false, label: "Birth" },
        { year: currentYear, value: BIRTH_VALUE, type: "high", derived: true, label: "" },
      ],
    };
  }

  type RawSeq = { year: number; type: LifePathPointType; derived: boolean; label: string };
  const seq: RawSeq[] = [];

  const first = entered[0];
  let firstX = first.year;
  if (firstX <= birthInt) {
    firstX = roundN(Math.max(birthYear + 0.25, first.year + 0.5), 4);
  } else if (first.type === "low") {
    seq.push({
      year: roundN((birthYear + firstX) / 2, 4),
      type: "high",
      derived: true,
      label: "",
    });
  }

  seq.push({
    year: firstX,
    type: first.type,
    derived: false,
    label: first.label,
  });

  let prevX = firstX;
  let prevType: LifePathPointType = first.type;

  for (let i = 1; i < entered.length; i++) {
    const cur = entered[i];
    let curX = cur.year;
    if (curX <= prevX) {
      curX = roundN(prevX + 0.25, 4);
    }
    if (cur.type === prevType) {
      seq.push({
        year: roundN((prevX + curX) / 2, 4),
        type: prevType === "low" ? "high" : "low",
        derived: true,
        label: "",
      });
    }
    seq.push({
      year: curX,
      type: cur.type,
      derived: false,
      label: cur.label,
    });
    prevX = curX;
    prevType = cur.type;
  }

  if (prevX < currentYear - 0.01) {
    if (prevType === "low") {
      seq.push({
        year: currentYear,
        type: "high",
        derived: true,
        label: "",
      });
    } else {
      seq.push({
        year: roundN((prevX + currentYear) / 2, 4),
        type: "low",
        derived: true,
        label: "",
      });
      seq.push({
        year: currentYear,
        type: "high",
        derived: true,
        label: "",
      });
    }
  }

  let highCount = 0;
  for (const s of seq) if (s.type === "high") highCount += 1;
  const highStep = highCount <= 1
    ? 0
    : Math.min(1, (HIGH_CAP - HIGH_START) / (highCount - 1));

  const knots: LifePathKnot[] = [
    { year: birthYear, value: BIRTH_VALUE, type: "birth", derived: false, label: "Birth" },
  ];

  let highIdx = 0;
  for (const s of seq) {
    const value = s.type === "high"
      ? roundN(HIGH_START + highIdx++ * highStep, 2)
      : LOW_VALUE;
    knots.push({
      year: s.year,
      value,
      type: s.type,
      derived: s.derived,
      label: s.label,
    });
  }

  return { birthYear, currentYear, knots };
}

/**
 * Fritsch-Carlson / PCHIP monotone cubic Hermite slopes.
 * Guarantees zero overshoot past any local extremum (m_k = 0 at every low/high).
 */
export function computePchipSlopes(knots: readonly { year: number; value: number }[]): number[] {
  const n = knots.length;
  if (n === 0) return [];
  if (n === 1) return [0];

  const h: number[] = new Array(n - 1);
  const delta: number[] = new Array(n - 1);
  for (let i = 0; i < n - 1; i++) {
    h[i] = knots[i + 1].year - knots[i].year;
    delta[i] = h[i] !== 0 ? (knots[i + 1].value - knots[i].value) / h[i] : 0;
  }

  if (n === 2) {
    return [delta[0], delta[0]];
  }

  const m: number[] = new Array(n).fill(0);

  // Interior slopes: weighted harmonic mean when secants share a sign, else 0.
  for (let i = 1; i < n - 1; i++) {
    if (delta[i - 1] * delta[i] <= 0) {
      m[i] = 0;
    } else {
      const w1 = 2 * h[i] + h[i - 1];
      const w2 = h[i] + 2 * h[i - 1];
      m[i] = (w1 + w2) / (w1 / delta[i - 1] + w2 / delta[i]);
    }
  }

  // Non-centered 3-point endpoint slopes, clamped for shape preservation.
  let d0 = ((2 * h[0] + h[1]) * delta[0] - h[0] * delta[1]) / (h[0] + h[1]);
  if (Math.sign(d0) !== Math.sign(delta[0])) {
    d0 = 0;
  } else if (Math.sign(delta[0]) !== Math.sign(delta[1]) && Math.abs(d0) > 3 * Math.abs(delta[0])) {
    d0 = 3 * delta[0];
  }
  m[0] = d0;

  let dn = ((2 * h[n - 2] + h[n - 3]) * delta[n - 2] - h[n - 2] * delta[n - 3]) / (h[n - 2] + h[n - 3]);
  if (Math.sign(dn) !== Math.sign(delta[n - 2])) {
    dn = 0;
  } else if (Math.sign(delta[n - 2]) !== Math.sign(delta[n - 3]) && Math.abs(dn) > 3 * Math.abs(delta[n - 2])) {
    dn = 3 * delta[n - 2];
  }
  m[n - 1] = dn;

  return m;
}

/** Evaluate the PCHIP spline at year `x`. */
export function evaluatePchip(
  knots: readonly { year: number; value: number }[],
  x: number,
  precomputedSlopes?: readonly number[],
): number {
  const n = knots.length;
  if (n === 0) return 0;
  if (n === 1 || x <= knots[0].year) return knots[0].value;
  if (x >= knots[n - 1].year) return knots[n - 1].value;

  const m = precomputedSlopes ?? computePchipSlopes(knots);
  let i = 0;
  while (i < n - 2 && x > knots[i + 1].year) i += 1;

  const h = knots[i + 1].year - knots[i].year;
  if (h <= 0) return knots[i].value;
  const t = (x - knots[i].year) / h;
  const t2 = t * t;
  const t3 = t2 * t;

  const h00 = 2 * t3 - 3 * t2 + 1;
  const h10 = t3 - 2 * t2 + t;
  const h01 = -2 * t3 + 3 * t2;
  const h11 = t3 - t2;

  return h00 * knots[i].value + h10 * h * m[i] + h01 * knots[i + 1].value + h11 * h * m[i + 1];
}

/**
 * Convert a PCHIP spline into an exact SVG cubic Bezier path string (`M ... C ...`).
 * Because cubic Hermite basis polynomials are algebraically identical to cubic Beziers with
 * control points at (x_k + h/3, y_k + h*m_k/3) and (x_{k+1} - h/3, y_{k+1} - h*m_{k+1}/3),
 * the SVG curve reproduces the exact PCHIP function with zero sampling error.
 */
export function pchipToSvgPath(
  knots: readonly { year: number; value: number }[],
  mapX: (year: number) => number,
  mapY: (value: number) => number,
): string {
  const n = knots.length;
  if (n === 0) return "";
  const fmt = (v: number) => Number(v.toFixed(2));
  if (n === 1) {
    return `M ${fmt(mapX(knots[0].year))} ${fmt(mapY(knots[0].value))}`;
  }
  const m = computePchipSlopes(knots);
  const parts: string[] = [`M ${fmt(mapX(knots[0].year))} ${fmt(mapY(knots[0].value))}`];
  for (let i = 0; i < n - 1; i++) {
    const x0 = knots[i].year;
    const y0 = knots[i].value;
    const x1 = knots[i + 1].year;
    const y1 = knots[i + 1].value;
    const h = x1 - x0;
    const cx1 = mapX(x0 + h / 3);
    const cy1 = mapY(y0 + (h * m[i]) / 3);
    const cx2 = mapX(x1 - h / 3);
    const cy2 = mapY(y1 - (h * m[i + 1]) / 3);
    parts.push(`C ${fmt(cx1)} ${fmt(cy1)}, ${fmt(cx2)} ${fmt(cy2)}, ${fmt(mapX(x1))} ${fmt(mapY(y1))}`);
  }
  return parts.join(" ");
}

/** Whole-year age at a given calendar year relative to fractional birth year. */
export function ageAtYear(year: number, birthYear: number): number {
  return Math.max(0, Math.round(year - birthYear));
}
