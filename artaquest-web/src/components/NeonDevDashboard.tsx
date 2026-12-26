import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { fetchNeonActivity } from "../lib/neon-activity";
import {
  NEON_LETTERS,
  NEON_RANGES,
  chartTickLabels,
  formatCompactTokens,
  formatHourLabel,
  formatIdleAge,
  seriesValues,
  type NeonActivitySnapshot,
  type NeonLetter,
  type NeonRange,
  type NeonSeriesPoint,
} from "../lib/neon-activity-utils";
import { Button, Card, StatusNote, cx } from "./ui";

const NEON_COLORS: Record<NeonLetter, string> = {
  A: "#FFA642", // Solar Orange
  B: "#42A6FF", // Azure Blue
  C: "#A642FF", // Rare Purple
  D: "#42E3B8", // Mint Teal
  E: "#FF6B9D", // Coral Rose
  F: "#FFD166", // Warm Gold
};

type ChartView = "total" | "by_neon" | NeonLetter;

function TokensChart({
  series,
  range,
  view,
}: {
  series: readonly NeonSeriesPoint[];
  range: NeonRange;
  view: ChartView;
}) {
  const [hoverIdx, setHoverIdx] = useState<number | null>(null);
  const W = 720;
  const H = 220;
  const padX = 8;
  const padY = 14;

  const lines = useMemo(() => {
    if (!series.length) return [];
    if (view === "total") {
      return [{ key: "total", label: "Total", color: "#FFA642", values: seriesValues(series, "total") }];
    }
    if (view === "by_neon") {
      return NEON_LETTERS.map((l) => ({
        key: l,
        label: `Neon ${l}`,
        color: NEON_COLORS[l],
        values: seriesValues(series, l),
      }));
    }
    return [{ key: view, label: `Neon ${view}`, color: NEON_COLORS[view], values: seriesValues(series, view) }];
  }, [series, view]);

  const maxVal = useMemo(() => {
    let m = 1;
    for (const l of lines) {
      for (const v of l.values) {
        if (v > m) m = v;
      }
    }
    return m;
  }, [lines]);

  const n = series.length;
  const xAt = (i: number) => (n <= 1 ? W / 2 : padX + (i / (n - 1)) * (W - padX * 2));
  const yAt = (v: number) => H - padY - (v / maxVal) * (H - padY * 2);
  const ticks = chartTickLabels(series, range);
  const activePt = hoverIdx !== null && series[hoverIdx] ? series[hoverIdx] : null;

  return (
    <div className="flex flex-col gap-2">
      <div className="relative">
        <svg
          viewBox={`0 0 ${W} ${H}`}
          className="block h-[220px] w-full select-none"
          role="img"
          aria-label={`Tokens per hour over ${range}`}
          onMouseLeave={() => setHoverIdx(null)}
          onMouseMove={(e) => {
            if (n < 2) return;
            const rect = e.currentTarget.getBoundingClientRect();
            const ratio = Math.max(0, Math.min(1, (e.clientX - rect.left) / Math.max(1, rect.width)));
            setHoverIdx(Math.round(ratio * (n - 1)));
          }}
        >
          <defs>
            <linearGradient id="aqNeonAreaFill" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stopColor={lines[0]?.color ?? "#FFA642"} stopOpacity="0.28" />
              <stop offset="100%" stopColor={lines[0]?.color ?? "#FFA642"} stopOpacity="0" />
            </linearGradient>
          </defs>

          {[0, 0.5, 1].map((frac) => {
            const y = yAt(maxVal * frac);
            return (
              <g key={frac}>
                <line
                  x1={padX}
                  y1={y}
                  x2={W - padX}
                  y2={y}
                  stroke="currentColor"
                  strokeOpacity={frac === 0 ? "0.2" : "0.09"}
                  strokeWidth="1"
                  vectorEffect="non-scaling-stroke"
                />
                <text x={padX + 2} y={Math.max(11, y - 3)} fill="currentColor" fillOpacity="0.5" fontSize="10">
                  {formatCompactTokens(Math.round(maxVal * frac))}/hr
                </text>
              </g>
            );
          })}

          {lines.map((line) => {
            const d = line.values
              .map((v, i) => `${i === 0 ? "M" : "L"}${xAt(i).toFixed(1)},${yAt(v).toFixed(1)}`)
              .join(" ");
            const showArea = lines.length === 1;
            const areaD = `${d} L${xAt(n - 1).toFixed(1)},${(H - padY).toFixed(1)} L${xAt(0).toFixed(1)},${(H - padY).toFixed(1)} Z`;
            return (
              <g key={line.key}>
                {showArea && <path d={areaD} fill="url(#aqNeonAreaFill)" />}
                <path
                  d={d}
                  fill="none"
                  stroke={line.color}
                  strokeWidth={lines.length === 1 ? "2.2" : "1.8"}
                  vectorEffect="non-scaling-stroke"
                />
              </g>
            );
          })}

          {hoverIdx !== null && series[hoverIdx] && (
            <line
              x1={xAt(hoverIdx)}
              y1={padY}
              x2={xAt(hoverIdx)}
              y2={H - padY}
              stroke="currentColor"
              strokeOpacity="0.35"
              strokeDasharray="3 3"
              strokeWidth="1"
              vectorEffect="non-scaling-stroke"
            />
          )}
        </svg>
      </div>

      <div className="flex justify-between text-[11px] font-medium text-ink-3">
        <span>{ticks.start}</span>
        <span>{ticks.mid}</span>
        <span>{ticks.end}</span>
      </div>

      {activePt ? (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-field border border-line bg-veil/[0.03] px-3 py-2 text-[12px] text-ink-2">
          <span className="font-mono font-semibold text-ink">{formatHourLabel(activePt.iso, range)}</span>
          <span className="tabular-nums">
            <strong className="text-ink">{formatCompactTokens(activePt.total_tokens)}</strong> tok/hr
          </span>
          <span className="tabular-nums text-ink-3">
            {activePt.calls} calls{activePt.errors > 0 ? ` · ${activePt.errors} err` : ""}
          </span>
          <span className="flex flex-wrap gap-2">
            {NEON_LETTERS.map((l) => (
              <span key={l} className="inline-flex items-center gap-1 tabular-nums">
                <span className="h-2 w-2 rounded-full" style={{ backgroundColor: NEON_COLORS[l] }} aria-hidden="true" />
                <span>{l}: {formatCompactTokens(activePt.by_neon[l] ?? 0)}</span>
              </span>
            ))}
          </span>
        </div>
      ) : (
        <div className="flex flex-wrap items-center justify-between gap-2 text-[11.5px] text-ink-3">
          <span>Hover over the chart to inspect any UTC hour bucket.</span>
          <span className="flex flex-wrap gap-3">
            {NEON_LETTERS.map((l) => (
              <span key={l} className="inline-flex items-center gap-1.5">
                <span className="h-2 w-2 rounded-full" style={{ backgroundColor: NEON_COLORS[l] }} aria-hidden="true" />
                <span>Neon {l}</span>
              </span>
            ))}
          </span>
        </div>
      )}
    </div>
  );
}

export function NeonDevDashboard() {
  const [range, setRange] = useState<NeonRange>("24h");
  const [view, setView] = useState<ChartView>("total");
  const [data, setData] = useState<NeonActivitySnapshot | null>(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const reqIdRef = useRef(0);

  const load = useCallback(async (r: NeonRange) => {
    const reqId = ++reqIdRef.current;
    setBusy(true);
    setErr("");
    try {
      const next = await fetchNeonActivity(r);
      if (reqId !== reqIdRef.current) return;
      setData(next);
    } catch (e) {
      if (reqId !== reqIdRef.current) return;
      setErr(e instanceof Error ? e.message : "Could not load Neon activity telemetry.");
    } finally {
      if (reqId === reqIdRef.current) {
        setBusy(false);
      }
    }
  }, []);

  useEffect(() => {
    load(range);
    return () => {
      reqIdRef.current += 1;
    };
  }, [load, range]);

  const hasActivity = (data?.totals.calls ?? 0) > 0;

  return (
    <div className="flex flex-col gap-5">
      {/* Header controls */}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="text-lg font-semibold text-ink">Neon Dev Dashboard</h2>
          <p className="mt-0.5 text-[13px] text-ink-3">
            Hourly MCP token production and call telemetry across Neons A–F (admin only).
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <div role="group" aria-label="Time range" className="inline-flex rounded-pill border border-line bg-veil/[0.03] p-0.5">
            {NEON_RANGES.map((r) => (
              <button
                key={r}
                type="button"
                onClick={() => setRange(r)}
                aria-pressed={range === r}
                className={cx(
                  "rounded-pill px-3 py-1 text-[12.5px] font-semibold transition-colors",
                  range === r ? "bg-yang text-on-accent" : "text-ink-2 hover:text-ink",
                )}
              >
                {r}
              </button>
            ))}
          </div>
          <Button variant="outline" size="sm" onClick={() => load(range)} disabled={busy} tip="Refresh telemetry now">
            {busy ? "Refreshing…" : "Refresh"}
          </Button>
        </div>
      </div>

      {err && <StatusNote error>{err}</StatusNote>}

      {/* Health & summary strip */}
      {data && (
        <Card className="grid gap-4 p-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Fleet status</div>
            <div className="mt-1 flex items-center gap-2">
              <span
                className={cx(
                  "h-2.5 w-2.5 rounded-full",
                  data.health.status === "ok"
                    ? "bg-yin"
                    : data.health.status === "warn"
                      ? "bg-yang"
                      : "bg-ink-3/50",
                )}
                aria-hidden="true"
              />
              <span className="text-lg font-bold tabular-nums text-ink">
                {data.health.active_count}/{data.health.total_count} active
              </span>
            </div>
            <div className="mt-0.5 text-[12px] text-ink-3">
              {data.health.idle_neons.length === 0
                ? `All Neons active within ${data.health.idle_threshold_min}m`
                : `Idle >${data.health.idle_threshold_min}m: ${data.health.idle_neons.join(", ")}`}
            </div>
          </div>

          <div>
            <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Current throughput</div>
            <div className="mt-1 text-lg font-bold tabular-nums text-ink">
              {formatCompactTokens(data.totals.current_tokens_per_hour)} <span className="text-[13px] font-medium text-ink-3">tok/hr</span>
            </div>
            <div className="mt-0.5 text-[12px] tabular-nums text-ink-3">
              24h total: {formatCompactTokens(data.totals.tokens_24h)} tokens
            </div>
          </div>

          <div>
            <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">{data.range} volume</div>
            <div className="mt-1 text-lg font-bold tabular-nums text-ink">
              {formatCompactTokens(data.totals.tokens)} <span className="text-[13px] font-medium text-ink-3">tokens</span>
            </div>
            <div className="mt-0.5 text-[12px] tabular-nums text-ink-3">
              {data.totals.calls.toLocaleString("en")} calls · {(data.totals.error_rate * 100).toFixed(1)}% err
            </div>
          </div>

          <div>
            <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Uniformity</div>
            <div className="mt-1 text-lg font-bold tabular-nums text-ink">
              {(data.health.uniformity * 100).toFixed(0)}%
            </div>
            <div className="mt-0.5 text-[12px] text-ink-3">
              Balance across Neons A–F (100% = even)
            </div>
          </div>
        </Card>
      )}

      {/* Time-series chart */}
      <Card className="flex flex-col gap-4 p-5">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 className="text-[15px] font-bold text-ink">Tokens per hour ({range})</h3>
            <p className="text-[12px] text-ink-3">Estimated from MCP tool argument and response sizes (ceil(bytes / 4)).</p>
          </div>
          <div className="flex flex-wrap gap-1.5">
            {([["total", "Total"], ["by_neon", "By Neon"], ...NEON_LETTERS.map((l) => [l, l] as [ChartView, string])] as [ChartView, string][]).map(
              ([k, label]) => (
                <button
                  key={k}
                  type="button"
                  onClick={() => setView(k)}
                  aria-pressed={view === k}
                  className={cx(
                    "rounded-pill border px-2.5 py-1 text-[12px] font-semibold transition-colors",
                    view === k
                      ? "border-yang bg-yang/15 text-ink"
                      : "border-line text-ink-3 hover:border-ink-3/60 hover:text-ink",
                  )}
                >
                  {label}
                </button>
              ),
            )}
          </div>
        </div>

        {!data && busy ? (
          <div className="grid h-[220px] place-items-center text-[13px] text-ink-3">Loading telemetry…</div>
        ) : data && !hasActivity ? (
          <div className="grid h-[180px] place-items-center rounded-field border border-dashed border-line px-4 text-center">
            <div>
              <div className="text-[14px] font-semibold text-ink">No Neon activity recorded yet</div>
              <p className="mt-1 text-[12.5px] text-ink-3">
                Once Neons A–F call ArtaSite MCP tools, hourly token throughput and per-Neon stats will appear here.
              </p>
            </div>
          </div>
        ) : data ? (
          <TokensChart series={data.series} range={data.range} view={view} />
        ) : null}
      </Card>

      {/* Per-Neon summary cards (A–F) */}
      {data && (
        <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,15rem),1fr))] gap-3">
          {data.neons.map((n) => (
            <Card key={n.letter} className="flex flex-col gap-3 p-4">
              <div className="flex items-center justify-between gap-2">
                <span className="flex items-center gap-2">
                  <span
                    className="h-2.5 w-2.5 rounded-full"
                    style={{ backgroundColor: NEON_COLORS[n.letter] }}
                    aria-hidden="true"
                  />
                  <span className="font-bold text-ink">{n.label}</span>
                </span>
                <span
                  className={cx(
                    "rounded-pill px-2 py-0.5 text-[11px] font-semibold",
                    n.idle ? "bg-yang/15 text-yang" : "bg-yin/15 text-yin-ink",
                  )}
                >
                  {n.idle ? "Idle" : "Active"}
                </span>
              </div>

              <div className="grid grid-cols-2 gap-2 text-[12.5px]">
                <div>
                  <div className="text-[11px] text-ink-3">Current</div>
                  <div className="font-semibold tabular-nums text-ink">{formatCompactTokens(n.current_tokens_per_hour)}/hr</div>
                </div>
                <div>
                  <div className="text-[11px] text-ink-3">{data.range} total</div>
                  <div className="font-semibold tabular-nums text-ink">{formatCompactTokens(n.total_tokens)}</div>
                </div>
                <div>
                  <div className="text-[11px] text-ink-3">Calls</div>
                  <div className="font-semibold tabular-nums text-ink">
                    {n.calls.toLocaleString("en")} <span className="font-normal text-ink-3">({n.calls_per_hour}/hr)</span>
                  </div>
                </div>
                <div>
                  <div className="text-[11px] text-ink-3">Error rate</div>
                  <div className={cx("font-semibold tabular-nums", n.error_rate > 0.1 ? "text-yang" : "text-ink")}>
                    {(n.error_rate * 100).toFixed(1)}%
                  </div>
                </div>
              </div>

              <div className="flex items-center justify-between border-t border-line pt-2 text-[11.5px] text-ink-3">
                <span>Last seen</span>
                <span className="font-medium text-ink-2" title={n.last_active_iso ?? undefined}>
                  {formatIdleAge(n.idle_seconds)}
                </span>
              </div>

              {n.top_tools.length > 0 && (
                <div className="flex flex-wrap gap-1 pt-0.5">
                  {n.top_tools.slice(0, 3).map((t) => (
                    <span
                      key={t.tool}
                      className="rounded-field border border-line bg-veil/[0.03] px-1.5 py-0.5 font-mono text-[10.5px] text-ink-3"
                      title={`${t.calls} calls · ${formatCompactTokens(t.tokens)} tokens`}
                    >
                      {t.tool} ({t.calls})
                    </span>
                  ))}
                </div>
              )}
            </Card>
          ))}
        </div>
      )}
    </div>
  );
}
