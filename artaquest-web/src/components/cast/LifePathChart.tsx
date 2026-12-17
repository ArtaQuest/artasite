import { useCallback, useEffect, useId, useMemo, useRef, useState } from "react";
import {
  ARASH_WORKED_EXAMPLE,
  LABEL_MAX,
  MAX_LOWS,
  MAX_POINTS,
  ageAtYear,
  deriveLifePathKnots,
  parseBirthYear,
  pchipToSvgPath,
  validateLifePath,
  type LifePathKnot,
  type LifePathPoint,
  type LifePathVisibility,
} from "../../lib/life-path";
import { Button, Input, Segmented, cx } from "../ui";

const VIEW_W = 640;
const VIEW_H = 248;
const PAD_L = 44;
const PAD_R = 24;
const PAD_T = 28;
const PAD_B = 42;
const PLOT_W = VIEW_W - PAD_L - PAD_R;
const PLOT_H = VIEW_H - PAD_T - PAD_B;
const MIN_LABEL_GAP = 48;

function formatKnotYear(k: LifePathKnot): string {
  if (k.type === "birth") return String(Math.floor(k.year));
  return Number.isInteger(k.year) ? String(k.year) : k.year.toFixed(1).replace(/\.0$/, "");
}

function yearTicks(minY: number, maxY: number): number[] {
  const start = Math.floor(minY);
  const end = Math.ceil(maxY);
  const span = Math.max(1, end - start);
  const step = span <= 10 ? 2 : span <= 25 ? 4 : span <= 45 ? 6 : 10;
  const ticks: number[] = [start];
  const first = Math.ceil((start + 1) / step) * step;
  for (let y = first; y < end; y += step) {
    if (y - start >= step * 0.5 && end - y >= step * 0.5) ticks.push(y);
  }
  if (ticks[ticks.length - 1] !== end) ticks.push(end);
  return ticks;
}

export type LifePathChartProps = {
  birthDate: string;
  points: readonly LifePathPoint[];
  knots?: readonly LifePathKnot[];
  currentYear?: number;
  visibility?: LifePathVisibility;
  guestName?: string;
  compact?: boolean;
  isExample?: boolean;
  className?: string;
};

/**
 * Responsive SVG chart of a guest's life path (degrees of freedom over years).
 * Uses exact monotone cubic (PCHIP) Bezier segments so the curve passes through every knot with
 * zero overshoot. Hovering or focusing any knot displays the year, age, and optional label.
 */
export function LifePathChart({
  birthDate,
  points,
  knots: providedKnots,
  currentYear,
  visibility,
  guestName,
  compact = false,
  isExample = false,
  className,
}: LifePathChartProps) {
  const uid = useId().replace(/:/g, "");
  const [activeIdx, setActiveIdx] = useState<number | null>(null);

  const nowYear = currentYear ?? new Date().getUTCFullYear();
  const derived = useMemo(() => {
    if (providedKnots && providedKnots.length >= 2) {
      const by = parseBirthYear(birthDate) ?? providedKnots[0].year;
      return { birthYear: by, currentYear: nowYear, knots: providedKnots };
    }
    return deriveLifePathKnots(points, birthDate, nowYear);
  }, [providedKnots, points, birthDate, nowYear]);

  const knots = derived.knots;
  const minX = knots[0]?.year ?? derived.birthYear;
  const maxX = Math.max(minX + 1, knots[knots.length - 1]?.year ?? nowYear);

  const mapX = useCallback(
    (yr: number) => PAD_L + ((yr - minX) / (maxX - minX)) * PLOT_W,
    [minX, maxX],
  );
  const mapY = useCallback(
    (val: number) => PAD_T + (1 - Math.max(0, Math.min(10, val)) / 10) * PLOT_H,
    [],
  );

  const linePath = useMemo(() => pchipToSvgPath(knots, mapX, mapY), [knots, mapX, mapY]);
  const areaPath = useMemo(() => {
    if (!linePath || knots.length < 2) return "";
    const xFirst = mapX(knots[0].year).toFixed(2);
    const xLast = mapX(knots[knots.length - 1].year).toFixed(2);
    const yBase = mapY(0).toFixed(2);
    return `${linePath} L ${xLast} ${yBase} L ${xFirst} ${yBase} Z`;
  }, [linePath, knots, mapX, mapY]);

  // Suppress inline SVG labels on crowded knots so adjacent labels do not collide on narrow
  // viewports; every knot remains readable via the tap/focus readout bar above the chart.
  const shownLabels = useMemo(() => {
    const shown = new Set<number>();
    let lastX = -Infinity;
    knots.forEach((k, i) => {
      const eligible = !k.derived || k.type === "birth" || Boolean(k.label);
      if (!eligible) return;
      const x = mapX(k.year);
      if (x - lastX >= MIN_LABEL_GAP) {
        shown.add(i);
        lastX = x;
      }
    });
    return shown;
  }, [knots, mapX]);

  const ticks = useMemo(() => yearTicks(minX, maxX), [minX, maxX]);
  const active = activeIdx !== null ? knots[activeIdx] ?? null : null;
  const ariaLabel = guestName
    ? `${guestName}’s life path — degrees of freedom from ${Math.floor(minX)} to ${Math.round(maxX)}`
    : `Life path — degrees of freedom from ${Math.floor(minX)} to ${Math.round(maxX)}`;

  return (
    <div className={cx("rounded-card border border-line bg-space p-3 sm:p-4", className)}>
      <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-[13px] font-semibold text-ink">Life path</span>
          {isExample && (
            <span className="inline-flex h-5 items-center rounded-pill border border-line bg-space-2 px-2 text-[11px] font-semibold text-ink-3">
              Example
            </span>
          )}
          {visibility === "hosts_only" && (
            <span className="inline-flex h-5 items-center rounded-pill border border-yang/40 bg-yang/10 px-2 text-[11px] font-semibold text-yang">
              Hosts only
            </span>
          )}
        </div>
        <div className="min-h-[18px] text-[12px] text-ink-2 tabular-nums" aria-live="polite" data-ay-skip="1">
          {active ? (
            <>
              <span className="font-semibold text-ink">{formatKnotYear(active)}</span>
              {" · "}Age {ageAtYear(active.year, derived.birthYear)}
              {" · "}
              {active.type === "birth"
                ? "Birth"
                : active.type === "low"
                  ? active.derived
                    ? "Derived low"
                    : "Low"
                  : active.derived
                    ? "Derived high"
                    : "High"}
              {active.label && active.type !== "birth" ? ` — ${active.label}` : ""}
            </>
          ) : (
            <span className="text-ink-3">Hover or tap a point for age</span>
          )}
        </div>
      </div>

      <svg
        viewBox={`0 0 ${VIEW_W} ${VIEW_H}`}
        className={cx("block w-full select-none", compact ? "max-h-[210px]" : "max-h-[280px]")}
        role="img"
        aria-label={ariaLabel}
        onMouseLeave={() => setActiveIdx(null)}
      >
        <defs>
          <linearGradient id={`lp-fill-${uid}`} x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stopColor="#FFA642" stopOpacity="0.24" />
            <stop offset="100%" stopColor="#FFA642" stopOpacity="0.01" />
          </linearGradient>
        </defs>

        {/* Horizontal gridlines */}
        {[2, 4, 6, 8, 10].map((v) => {
          const y = mapY(v);
          return (
            <g key={v}>
              <line
                x1={PAD_L}
                y1={y}
                x2={VIEW_W - PAD_R}
                y2={y}
                stroke="currentColor"
                strokeOpacity={v === 2 ? "0.14" : "0.08"}
                strokeDasharray={v === 2 ? "3 3" : undefined}
              />
              <text
                x={PAD_L - 8}
                y={y + 3.5}
                textAnchor="end"
                fontSize="10"
                fill="currentColor"
                fillOpacity="0.45"
              >
                {v}
              </text>
            </g>
          );
        })}

        {/* Y-axis label */}
        <text
          x={13}
          y={PAD_T + PLOT_H / 2}
          textAnchor="middle"
          fontSize="10.5"
          fill="currentColor"
          fillOpacity="0.55"
          transform={`rotate(-90 13 ${PAD_T + PLOT_H / 2})`}
        >
          Degrees of freedom
        </text>

        {/* X-axis baseline & year ticks */}
        <line
          x1={PAD_L}
          y1={mapY(0)}
          x2={VIEW_W - PAD_R}
          y2={mapY(0)}
          stroke="currentColor"
          strokeOpacity="0.2"
        />
        {ticks.map((yr) => {
          const x = mapX(yr);
          return (
            <g key={yr}>
              <line x1={x} y1={mapY(0)} x2={x} y2={mapY(0) + 4} stroke="currentColor" strokeOpacity="0.25" />
              <text
                x={x}
                y={VIEW_H - 18}
                textAnchor="middle"
                fontSize="10.5"
                fill="currentColor"
                fillOpacity="0.6"
              >
                {yr}
              </text>
            </g>
          );
        })}

        {/* Area & PCHIP curve */}
        {areaPath && <path d={areaPath} fill={`url(#lp-fill-${uid})`} />}
        {linePath && (
          <path
            d={linePath}
            fill="none"
            stroke="#FFA642"
            strokeWidth="2.5"
            strokeLinecap="round"
            strokeLinejoin="round"
          />
        )}

        {/* Knot markers */}
        {knots.map((k, i) => {
          const cxPos = mapX(k.year);
          const cyPos = mapY(k.value);
          const isActive = activeIdx === i;
          const color = k.type === "low" ? "#42A6FF" : k.type === "high" ? "#FFA642" : "#A1A1AA";
          const radius = isActive ? 6.5 : k.derived ? 4 : 5.2;
          const labelY = k.type === "low" ? Math.min(mapY(0) - 6, cyPos + 16) : Math.max(13, cyPos - 11);
          const age = ageAtYear(k.year, derived.birthYear);
          const yrText = formatKnotYear(k);
          const showDotLabel = isActive || shownLabels.has(i);

          return (
            <g
              key={`${k.type}-${k.year}-${i}`}
              tabIndex={0}
              role="button"
              aria-label={`${yrText}, age ${age}, ${k.type}${k.label ? `, ${k.label}` : ""}`}
              className="cursor-pointer outline-none"
              onMouseEnter={() => setActiveIdx(i)}
              onFocus={() => setActiveIdx(i)}
              onBlur={() => setActiveIdx((cur) => (cur === i ? null : cur))}
              onClick={() => setActiveIdx((cur) => (cur === i ? null : i))}
            >
              <title>{`${yrText} (Age ${age}) · ${k.type}${k.label ? `: ${k.label}` : ""}`}</title>
              {/* Invisible hit target for touch */}
              <circle cx={cxPos} cy={cyPos} r={14} fill="transparent" />
              <circle
                cx={cxPos}
                cy={cyPos}
                r={radius}
                fill={k.derived ? "var(--aq-space, #161619)" : color}
                stroke={color}
                strokeWidth={k.derived ? 2 : 1.5}
              />
              {showDotLabel && (
                <text
                  x={cxPos}
                  y={labelY}
                  textAnchor={i === 0 ? "start" : i === knots.length - 1 ? "end" : "middle"}
                  fontSize="10"
                  fontWeight={k.derived ? "500" : "600"}
                  fill="currentColor"
                  fillOpacity={isActive ? "1" : "0.78"}
                >
                  {k.label && k.type !== "birth" ? `${yrText} · ${k.label.slice(0, 14)}` : yrText}
                </text>
              )}
            </g>
          );
        })}
      </svg>

      <div className="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11.5px] text-ink-3">
        <span className="inline-flex items-center gap-1.5">
          <span aria-hidden className="inline-block h-2.5 w-2.5 rounded-full bg-[#42A6FF]" />
          Marked low
        </span>
        <span className="inline-flex items-center gap-1.5">
          <span aria-hidden className="inline-block h-2.5 w-2.5 rounded-full border-2 border-[#FFA642]" />
          High (rising)
        </span>
      </div>
    </div>
  );
}

type DraftRow = { id: number; year: string; label: string; type: "low" | "high" };

function toDraftRows(points: readonly LifePathPoint[]): DraftRow[] {
  return points.map((p, i) => ({
    id: i + 1,
    year: p.year ? String(p.year) : "",
    label: p.label || "",
    type: p.type,
  }));
}

export type LifePathEditorProps = {
  birthDate: string;
  points: LifePathPoint[];
  visibility: LifePathVisibility;
  onChange: (next: { points: LifePathPoint[]; visibility: LifePathVisibility }) => void;
};

/**
 * Guest form editor for the life path: asks ONLY for low years by default (1–10, optional short
 * labels), with optional high years tucked behind "Add highs (optional)" and a public / hosts-only
 * privacy toggle.
 */
export function LifePathEditor({ birthDate, points, visibility, onChange }: LifePathEditorProps) {
  const nowYear = new Date().getUTCFullYear();
  const minYear = useMemo(() => {
    const by = parseBirthYear(birthDate);
    return by !== null ? Math.floor(by) : 1900;
  }, [birthDate]);

  const dirtyRef = useRef(false);
  const [rows, setRows] = useState<DraftRow[]>(() => {
    const init = toDraftRows(points);
    return init.length > 0 ? init : [{ id: 1, year: "", label: "", type: "low" }];
  });
  const [nextId, setNextId] = useState(() => Math.max(2, points.length + 2));
  const [showHighs, setShowHighs] = useState(() => points.some((p) => p.type === "high"));

  // Sync saved points that hydrate asynchronously (e.g. from getLifePath()) before the guest edits.
  useEffect(() => {
    if (dirtyRef.current || points.length === 0) return;
    const hydrated = toDraftRows(points);
    setRows(hydrated);
    setNextId(Math.max(2, hydrated.length + 2));
    if (points.some((p) => p.type === "high")) setShowHighs(true);
  }, [points]);

  const lows = rows.filter((r) => r.type === "low");
  const highs = rows.filter((r) => r.type === "high");

  const parsedPoints = useMemo<LifePathPoint[]>(() => {
    const out: LifePathPoint[] = [];
    for (const r of rows) {
      const y = Number(r.year.trim());
      if (r.year.trim().length === 4 && Number.isInteger(y)) {
        out.push({ year: y, type: r.type, label: r.label.trim().slice(0, LABEL_MAX) });
      }
    }
    return out;
  }, [rows]);

  const validation = useMemo(
    () => validateLifePath(parsedPoints, birthDate, nowYear),
    [parsedPoints, birthDate, nowYear],
  );

  function commitRows(nextRows: DraftRow[], nextVis: LifePathVisibility = visibility) {
    dirtyRef.current = true;
    setRows(nextRows);
    const pts: LifePathPoint[] = [];
    for (const r of nextRows) {
      const y = Number(r.year.trim());
      if (r.year.trim().length === 4 && Number.isInteger(y)) {
        pts.push({ year: y, type: r.type, label: r.label.trim().slice(0, LABEL_MAX) });
      }
    }
    // Avoid destructive autosave mid-edit (e.g. backspacing a digit on a single saved low):
    // only emit an empty points array when no row still holds partial input.
    const hasPartialInput = nextRows.some((r) => {
      const yr = r.year.trim();
      return (yr.length > 0 && yr.length < 4) || (yr.length === 0 && r.label.trim().length > 0);
    });
    const check = validateLifePath(pts, birthDate, nowYear);
    if (check.ok) {
      if (check.points.length === 0 && hasPartialInput) return;
      onChange({ points: check.points, visibility: nextVis });
    }
  }

  function updateRow(id: number, patch: Partial<DraftRow>) {
    commitRows(rows.map((r) => (r.id === id ? { ...r, ...patch } : r)));
  }

  function removeRow(id: number) {
    const next = rows.filter((r) => r.id !== id);
    commitRows(next.length > 0 ? next : [{ id: nextId, year: "", label: "", type: "low" }]);
    if (next.length === 0) setNextId((n) => n + 1);
  }

  function addRow(type: "low" | "high") {
    if (rows.length >= MAX_POINTS) return;
    if (type === "low" && lows.length >= MAX_LOWS) return;
    dirtyRef.current = true;
    const id = nextId;
    setNextId((n) => n + 1);
    setRows((cur) => [...cur, { id, year: "", label: "", type }]);
  }

  const hasValidPreview = validation.ok && validation.points.length > 0;
  const previewBirth = hasValidPreview ? birthDate : ARASH_WORKED_EXAMPLE.birthDate;
  const previewPoints = hasValidPreview ? validation.points : ARASH_WORKED_EXAMPLE.points;
  const previewCurrent = hasValidPreview ? nowYear : ARASH_WORKED_EXAMPLE.currentYear;

  return (
    <div className="flex flex-col gap-3">
      <LifePathChart
        birthDate={previewBirth}
        points={previewPoints}
        currentYear={previewCurrent}
        visibility={hasValidPreview ? visibility : undefined}
        isExample={!hasValidPreview}
        compact
      />

      <p className="text-[12.5px] leading-snug text-ink-3">
        Mark the years life felt most constrained (1–10 lows, e.g. <span data-ay-skip="1">2002, 2014, 2026</span>).
        Highs are placed automatically at the midpoints and rise over time.
      </p>

      {/* Low years (required) */}
      <div className="flex flex-col gap-2">
        {lows.map((r, i) => (
          <div key={r.id} className="flex items-center gap-2">
            <span className="w-5 shrink-0 text-center text-[12px] font-semibold text-[#42A6FF]" aria-hidden data-ay-skip="1">
              L{i + 1}
            </span>
            <Input
              inputMode="numeric"
              value={r.year}
              placeholder={i === 0 ? "2002" : i === 1 ? "2014" : i === 2 ? "2026" : String(nowYear)}
              aria-label={`Low ${i + 1} year`}
              className="w-24 shrink-0 tabular-nums"
              onChange={(e) => updateRow(r.id, { year: e.target.value.replace(/\D/g, "").slice(0, 4) })}
            />
            <Input
              value={r.label}
              placeholder="Optional short label"
              aria-label={`Low ${i + 1} label`}
              maxLength={LABEL_MAX}
              className="min-w-0 flex-1"
              onChange={(e) => updateRow(r.id, { label: e.target.value })}
            />
            {lows.length > 1 && (
              <button
                type="button"
                aria-label={`Remove low ${i + 1}`}
                onClick={() => removeRow(r.id)}
                className="grid h-9 w-9 shrink-0 place-items-center rounded-field border border-line text-[14px] text-ink-3 transition-colors hover:border-yang hover:text-ink"
              >
                ×
              </button>
            )}
          </div>
        ))}
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <Button
          size="sm"
          variant="outline"
          disabled={lows.length >= MAX_LOWS || rows.length >= MAX_POINTS}
          onClick={() => addRow("low")}
        >
          + Add low year
        </Button>
        <button
          type="button"
          aria-expanded={showHighs}
          onClick={() => {
            setShowHighs((v) => !v);
            if (!showHighs && highs.length === 0 && rows.length < MAX_POINTS) {
              addRow("high");
            }
          }}
          className="text-[12.5px] font-semibold text-ink-2 underline-offset-2 hover:text-ink hover:underline"
        >
          {showHighs ? "Hide optional highs" : `Add highs (optional)${highs.length ? ` · ${highs.length}` : ""}`}
        </button>
      </div>

      {/* Optional highs */}
      {showHighs && (
        <div className="rounded-card border border-line bg-space p-3">
          <p className="mb-2 text-[12px] text-ink-3">
            Optional: pin specific peak years (max {MAX_POINTS} total points). Any interval without one uses the midpoint.
          </p>
          <div className="flex flex-col gap-2">
            {highs.map((r, i) => (
              <div key={r.id} className="flex items-center gap-2">
                <span className="w-5 shrink-0 text-center text-[12px] font-semibold text-yang" aria-hidden data-ay-skip="1">
                  H{i + 1}
                </span>
                <Input
                  inputMode="numeric"
                  value={r.year}
                  placeholder="Year"
                  aria-label={`High ${i + 1} year`}
                  className="w-24 shrink-0 tabular-nums"
                  onChange={(e) => updateRow(r.id, { year: e.target.value.replace(/\D/g, "").slice(0, 4) })}
                />
                <Input
                  value={r.label}
                  placeholder="Optional short label"
                  aria-label={`High ${i + 1} label`}
                  maxLength={LABEL_MAX}
                  className="min-w-0 flex-1"
                  onChange={(e) => updateRow(r.id, { label: e.target.value })}
                />
                <button
                  type="button"
                  aria-label={`Remove high ${i + 1}`}
                  onClick={() => removeRow(r.id)}
                  className="grid h-9 w-9 shrink-0 place-items-center rounded-field border border-line text-[14px] text-ink-3 transition-colors hover:border-yang hover:text-ink"
                >
                  ×
                </button>
              </div>
            ))}
          </div>
          <div className="mt-2">
            <Button
              size="sm"
              variant="outline"
              disabled={rows.length >= MAX_POINTS}
              onClick={() => addRow("high")}
            >
              + Add high year
            </Button>
          </div>
        </div>
      )}

      {!validation.ok && parsedPoints.length > 0 && (
        <p role="alert" className="text-[12.5px] font-medium text-yang">
          {validation.message} (Valid range: {minYear}–{nowYear})
        </p>
      )}

      {/* Privacy toggle */}
      <div className="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3">
        <span className="text-[12.5px] text-ink-2">Chart visibility</span>
        <Segmented
          label="Life path visibility"
          value={visibility}
          onChange={(v) => commitRows(rows, v === "hosts_only" ? "hosts_only" : "public")}
          options={[
            { value: "public", label: "Public" },
            { value: "hosts_only", label: "Hosts only" },
          ]}
        />
      </div>
    </div>
  );
}
