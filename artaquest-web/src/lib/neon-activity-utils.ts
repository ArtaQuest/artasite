export type NeonLetter = "A" | "B" | "C" | "D" | "E" | "F";
export type NeonRange = "24h" | "7d" | "30d";

export const NEON_LETTERS: readonly NeonLetter[] = ["A", "B", "C", "D", "E", "F"];
export const NEON_RANGES: readonly NeonRange[] = ["24h", "7d", "30d"];

export type NeonSeriesPoint = {
  hour_ts: number;
  iso: string;
  total_tokens: number;
  output_tokens: number;
  input_tokens: number;
  calls: number;
  errors: number;
  by_neon: Record<NeonLetter, number>;
  by_neon_output: Record<NeonLetter, number>;
};

export type NeonToolStat = {
  tool: string;
  calls: number;
  tokens: number;
  errors: number;
};

export type NeonCardSummary = {
  letter: NeonLetter;
  label: string;
  current_tokens_per_hour: number;
  avg_tokens_per_hour: number;
  tokens_24h: number;
  total_tokens: number;
  output_tokens: number;
  input_tokens: number;
  calls: number;
  calls_per_hour: number;
  errors: number;
  error_rate: number;
  last_active_ts: number;
  last_active_iso: string | null;
  idle_seconds: number | null;
  idle: boolean;
  top_tools: NeonToolStat[];
};

export type NeonActivityTotals = {
  tokens: number;
  output_tokens: number;
  input_tokens: number;
  tokens_24h: number;
  current_tokens_per_hour: number;
  calls: number;
  errors: number;
  error_rate: number;
};

export type NeonActivityHealth = {
  status: "ok" | "warn" | "idle";
  active_count: number;
  total_count: number;
  idle_neons: NeonLetter[];
  idle_threshold_min: number;
  uniformity: number;
};

export type NeonActivitySnapshot = {
  range: NeonRange;
  hours: number;
  now: number;
  from_ts: number;
  to_ts: number;
  idle_threshold_min: number;
  series: NeonSeriesPoint[];
  neons: NeonCardSummary[];
  totals: NeonActivityTotals;
  health: NeonActivityHealth;
};

export function formatCompactTokens(n: number): string {
  const v = Math.max(0, Number.isFinite(n) ? n : 0);
  if (v >= 1_000_000) return `${(v / 1_000_000).toFixed(1)}M`;
  if (v >= 10_000) return `${Math.round(v / 1_000)}K`;
  if (v >= 1_000) return `${(v / 1_000).toFixed(1)}K`;
  return Math.round(v).toLocaleString("en");
}

export function formatIdleAge(seconds: number | null): string {
  if (seconds === null || !Number.isFinite(seconds) || seconds < 0) return "Never";
  if (seconds < 60) return "<1m ago";
  const mins = Math.floor(seconds / 60);
  if (mins < 60) return `${mins}m ago`;
  const hrs = Math.floor(mins / 60);
  const remMins = mins % 60;
  if (hrs < 24) return remMins > 0 ? `${hrs}h ${remMins}m ago` : `${hrs}h ago`;
  const days = Math.floor(hrs / 24);
  return `${days}d ago`;
}

export function seriesValues(series: readonly NeonSeriesPoint[], mode: "total" | NeonLetter): number[] {
  return series.map((pt) => (mode === "total" ? pt.total_tokens : (pt.by_neon[mode] ?? 0)));
}

export function formatHourLabel(iso: string, range: NeonRange): string {
  if (!iso || iso.length < 16) return iso || "";
  if (range === "24h") return `${iso.slice(11, 16)} UTC`;
  return `${iso.slice(5, 10)} ${iso.slice(11, 13)}h`;
}

export function chartTickLabels(
  series: readonly NeonSeriesPoint[],
  range: NeonRange,
): { start: string; mid: string; end: string } {
  if (!series.length) return { start: "", mid: "", end: "" };
  const midIdx = Math.floor((series.length - 1) / 2);
  return {
    start: formatHourLabel(series[0].iso, range),
    mid: formatHourLabel(series[midIdx].iso, range),
    end: formatHourLabel(series[series.length - 1].iso, range),
  };
}
