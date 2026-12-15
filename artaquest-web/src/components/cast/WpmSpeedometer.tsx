import {
  TARGET_WPM,
  classifyPace,
  useLivePaceMeta,
  type AccelDirection,
  type AccelState,
} from "../../lib/live-transcript";
import { cx } from "../ui";

/**
 * Car-dashboard speedometer gauge for realtime speaking rate (0..300 WPM, 150 WPM dead-centre).
 *
 * Geometry:
 *   - 240° sweep from −120° (0 WPM, bottom-left) through 0° (150 WPM target, top 12 o'clock)
 *     to +120° (300 WPM, bottom-right).
 *   - Colour bands follow Orbit v2 (TEDx-calibrated):
 *       0–120 WPM   Yin blue (#42A6FF)   — unhurried / pausing
 *       120–180 WPM Emerald  (#22C55E)   — optimal 150 WPM cruising zone
 *       180–225 WPM Yang     (#FFA642)   — brisk / high RPM
 *       225–300 WPM Redline  (#EF4444)   — rushing
 *   - Needle renders the 30 s trailing speed (`feltSpeedWpm`, 2 s display delay, no EMA);
 *     acceleration arrow renders `feltAccelWpmPerS` (calm < 1 WPM/s, alert > 2.5 WPM/s held >= 3 s).
 */

const MAX_WPM = 300;
const START_DEG = -120;
const SWEEP_DEG = 240;
const CX = 130;
const CY = 132;
const R_ARC = 98;
const R_OUTER = 104;

function wpmToDeg(wpm: number): number {
  const clamped = Math.max(0, Math.min(MAX_WPM, wpm));
  return START_DEG + (clamped / MAX_WPM) * SWEEP_DEG;
}

function polar(r: number, degFromTop: number): { x: number; y: number } {
  const rad = ((degFromTop - 90) * Math.PI) / 180;
  return { x: CX + r * Math.cos(rad), y: CY + r * Math.sin(rad) };
}

function arcPath(r: number, wpmFrom: number, wpmTo: number): string {
  const a0 = wpmToDeg(wpmFrom);
  const a1 = wpmToDeg(wpmTo);
  const p0 = polar(r, a0);
  const p1 = polar(r, a1);
  const large = Math.abs(a1 - a0) > 180 ? 1 : 0;
  return `M ${p0.x.toFixed(2)} ${p0.y.toFixed(2)} A ${r} ${r} 0 ${large} 1 ${p1.x.toFixed(2)} ${p1.y.toFixed(2)}`;
}

const MAJOR_TICKS = [0, 30, 60, 90, 120, 150, 180, 210, 240, 270, 300];
const MINOR_TICKS = Array.from({ length: 31 }, (_, i) => i * 10).filter((v) => v % 30 !== 0);

function accelBadge(
  state: AccelState,
  direction: AccelDirection,
): { arrow: string; label: string; tone: string } | null {
  if (state === "warmup") return null;
  if (state === "calm") return { arrow: "→", label: "Steady", tone: "text-[#9E9EAA]" };
  if (state === "alert") {
    return direction === "up"
      ? { arrow: "↑", label: "Speeding up", tone: "text-red-400 font-bold" }
      : { arrow: "↓", label: "Slowing down", tone: "text-red-400 font-bold" };
  }
  return direction === "up"
    ? { arrow: "↗", label: "Rising", tone: "text-yang" }
    : { arrow: "↘", label: "Easing", tone: "text-yang" };
}

export function WpmSpeedometer({
  wpm,
  avgWpm,
  asrActive,
  warmingUp,
  accelState,
  accelDirection,
  className,
}: {
  wpm: number;
  avgWpm: number;
  asrActive?: boolean;
  warmingUp?: boolean;
  accelState?: AccelState;
  accelDirection?: AccelDirection;
  className?: string;
}) {
  const liveMeta = useLivePaceMeta();
  const isWarmingUp = warmingUp ?? liveMeta.warmingUp;
  const resolvedAccelState = accelState ?? liveMeta.accelState;
  const resolvedAccelDir = accelDirection ?? liveMeta.accelDirection;

  const displayWpm = isWarmingUp ? 0 : wpm;
  const angle = wpmToDeg(displayWpm);
  const zone = classifyPace(displayWpm);
  const delta = displayWpm - TARGET_WPM;
  const zoneLabel = isWarmingUp
    ? "Warming up…"
    : zone === "idle" ? (asrActive ? "Listening…" : "Idle")
    : zone === "slow" ? "Below cruise"
    : zone === "target" ? "On target · 150 cruise"
    : "High pace";

  const zoneTone = isWarmingUp
    ? "text-ink-3"
    : zone === "target" ? "text-emerald-400"
    : zone === "slow" ? "text-yin-ink"
    : zone === "fast" ? "text-yang"
    : "text-ink-3";

  const badge = isWarmingUp ? null : accelBadge(resolvedAccelState, resolvedAccelDir);
  const targetTop = polar(R_OUTER + 7, 0);

  return (
    <div
      className={cx(
        "flex flex-col items-center rounded-card border border-line bg-[#0D0D0F] px-3 pt-2.5 pb-3 text-[#F4F4F5] shadow-card",
        className,
      )}
      data-ay-skip="1"
      aria-label={
        isWarmingUp
          ? `Speaking speed warming up, target ${TARGET_WPM} words per minute`
          : `Speaking speed ${displayWpm} words per minute, target ${TARGET_WPM}`
      }>
      <svg viewBox="0 0 260 192" className="h-44 w-64 select-none overflow-visible" role="img" aria-hidden>
        <defs>
          <radialGradient id="aq-speedo-face" cx="50%" cy="58%" r="56%">
            <stop offset="0%" stopColor="#1D1D24" />
            <stop offset="70%" stopColor="#121216" />
            <stop offset="100%" stopColor="#0D0D0F" />
          </radialGradient>
        </defs>

        {/* Outer bezel */}
        <path d={arcPath(R_OUTER + 4, 0, 300)} fill="none" stroke="#26262E" strokeWidth="2" strokeLinecap="round" />
        <circle cx={CX} cy={CY} r={R_OUTER} fill="url(#aq-speedo-face)" opacity="0.88" />

        {/* Track background */}
        <path d={arcPath(R_ARC, 0, 300)} fill="none" stroke="#23232B" strokeWidth="10" strokeLinecap="round" />

        {/* Automotive RPM / speed colour bands */}
        <path d={arcPath(R_ARC, 0, 120)} fill="none" stroke="#42A6FF" strokeOpacity="0.65" strokeWidth="8" strokeLinecap="butt" />
        <path d={arcPath(R_ARC, 120, 180)} fill="none" stroke="#22C55E" strokeOpacity="0.92" strokeWidth="9.5" strokeLinecap="butt" />
        <path d={arcPath(R_ARC, 180, 225)} fill="none" stroke="#FFA642" strokeOpacity="0.85" strokeWidth="8" strokeLinecap="butt" />
        <path d={arcPath(R_ARC, 225, 300)} fill="none" stroke="#EF4444" strokeOpacity="0.88" strokeWidth="8" strokeLinecap="butt" />

        {/* 150 WPM dead-centre 12 o'clock target chevron */}
        <polygon
          points={`${targetTop.x},${targetTop.y + 8} ${targetTop.x - 5.5},${targetTop.y - 2} ${targetTop.x + 5.5},${targetTop.y - 2}`}
          fill="#22C55E"
        />

        {/* Minor 10-WPM ticks */}
        {MINOR_TICKS.map((v) => {
          const deg = wpmToDeg(v);
          const p0 = polar(R_ARC - 7, deg);
          const p1 = polar(R_ARC - 12, deg);
          return <line key={v} x1={p0.x} y1={p0.y} x2={p1.x} y2={p1.y} stroke="#52525E" strokeWidth="1.2" />;
        })}

        {/* Major 30-WPM ticks + dial numerals */}
        {MAJOR_TICKS.map((v) => {
          const deg = wpmToDeg(v);
          const isTarget = v === TARGET_WPM;
          const p0 = polar(R_ARC - 5, deg);
          const p1 = polar(R_ARC - (isTarget ? 18 : 15), deg);
          const labelPos = polar(R_ARC - 29, deg);
          return (
            <g key={v}>
              <line
                x1={p0.x}
                y1={p0.y}
                x2={p1.x}
                y2={p1.y}
                stroke={isTarget ? "#22C55E" : v >= 240 ? "#EF4444" : "#D4D4DC"}
                strokeWidth={isTarget ? "2.6" : "1.8"}
                strokeLinecap="round"
              />
              <text
                x={labelPos.x}
                y={labelPos.y + 3.5}
                textAnchor="middle"
                fill={isTarget ? "#4ADE80" : "#B8B8C4"}
                fontSize={isTarget ? "11.5" : "9.5"}
                fontWeight={isTarget ? "800" : "600"}
                fontFamily="ui-sans-serif, system-ui, -apple-system, sans-serif">
                {v}
              </text>
            </g>
          );
        })}

        {/* Speedometer needle — CSS transition (~0.4s) on 30 s trailing speed, no extra EMA */}
        <g
          style={{
            transform: `rotate(${angle.toFixed(1)}deg)`,
            transformOrigin: `${CX}px ${CY}px`,
            transition: "transform 400ms cubic-bezier(0.22, 1, 0.36, 1)",
          }}>
          <polygon
            points={`${CX},${CY - (R_ARC - 10)} ${CX - 3.6},${CY + 12} ${CX + 3.6},${CY + 12}`}
            fill="#FFA642"
          />
          <line x1={CX} y1={CY - (R_ARC - 12)} x2={CX} y2={CY - 16} stroke="#FFF7ED" strokeWidth="1.2" strokeLinecap="round" />
        </g>

        {/* Automotive centre hub cap */}
        <circle cx={CX} cy={CY} r="13" fill="#202028" stroke="#3F3F4C" strokeWidth="2" />
        <circle cx={CX} cy={CY} r="5" fill="#FFA642" />

        {/* Digital dashboard readout */}
        <text
          x={CX}
          y={CY + 38}
          textAnchor="middle"
          fill="#F4F4F5"
          fontSize="26"
          fontWeight="800"
          fontFamily="ui-monospace, SFMono-Regular, Menlo, monospace">
          {isWarmingUp ? "–" : displayWpm}
        </text>
        <text
          x={CX}
          y={CY + 51}
          textAnchor="middle"
          fill="#9E9EAA"
          fontSize="9.5"
          fontWeight="700"
          letterSpacing="1.6"
          fontFamily="ui-sans-serif, system-ui, -apple-system, sans-serif">
          WPM · TARGET {TARGET_WPM}
        </text>
      </svg>

      <div className="mt-0.5 flex w-full flex-wrap items-center justify-between gap-x-2 gap-y-1 border-t border-white/10 pt-2 text-[11.5px]">
        <span className={cx("font-semibold", zoneTone)}>{zoneLabel}</span>
        <span className="flex flex-wrap items-center justify-end gap-x-1.5 gap-y-0.5 tabular-nums text-[#B8B8C2]">
          {badge && (
            <span className={badge.tone} title={`Pace trend: ${badge.label}`}>
              {badge.arrow} {badge.label}
            </span>
          )}
          <span>
            {!isWarmingUp && displayWpm > 0 ? `${delta >= 0 ? "+" : ""}${delta} vs ${TARGET_WPM}` : `Target ${TARGET_WPM}`}
            {avgWpm > 0 ? ` · Avg ${avgWpm}` : ""}
          </span>
        </span>
      </div>
    </div>
  );
}

/** Compact car-gauge pill for the call toolbar so live WPM is always visible at a glance. */
export function WpmSpeedPill({
  wpm,
  avgWpm,
  mean,
  std,
  samples,
  status,
  error,
  warmingUp,
  accelState,
  accelDirection,
  speakers,
  open,
  onClick,
}: {
  wpm: number;
  avgWpm: number;
  mean?: number;
  std?: number;
  samples?: number;
  status?: string;
  error?: string | null;
  warmingUp?: boolean;
  accelState?: AccelState;
  accelDirection?: AccelDirection;
  speakers?: Array<{ name: string; wpm: number; mean?: number; std?: number; n?: number }>;
  open: boolean;
  onClick: () => void;
}) {
  const liveMeta = useLivePaceMeta();
  const isWarmingUp = warmingUp ?? liveMeta.warmingUp;
  const resolvedAccelState = accelState ?? liveMeta.accelState;
  const resolvedAccelDir = accelDirection ?? liveMeta.accelDirection;

  const displayWpm = isWarmingUp ? 0 : wpm;
  const zone = classifyPace(displayWpm);
  const angle = wpmToDeg(displayWpm);
  const dotColor = isWarmingUp
    ? "#8B8E98"
    : zone === "target" ? "#22C55E"
    : zone === "slow" ? "#42A6FF"
    : zone === "fast" ? "#FFA642"
    : "#8B8E98";

  const unavailable = (status === "unsupported" || status === "error") && displayWpm === 0 && !isWarmingUp;
  const n = samples ?? 0;
  const statLabel =
    n >= 2 && mean !== undefined && std !== undefined
      ? ` · μ ${Math.round(mean)} σ ${Math.round(std)}`
      : n >= 1 && mean !== undefined
        ? ` · μ ${Math.round(mean)}`
        : "";
  const trendArrow =
    !isWarmingUp && (resolvedAccelState === "alert" || resolvedAccelState === "amber")
      ? resolvedAccelState === "alert"
        ? (resolvedAccelDir === "up" ? " ↑" : " ↓")
        : (resolvedAccelDir === "up" ? " ↗" : " ↘")
      : "";
  const label = unavailable
    ? "– WPM"
    : isWarmingUp
      ? "Warming up…"
      : `${displayWpm} WPM${trendArrow}${statLabel}`;

  const speakerNote =
    speakers && speakers.length > 0
      ? ` · ${speakers
          .map((s) => {
            const sn = s.n ?? 0;
            const sStat =
              sn >= 2 && s.mean !== undefined && s.std !== undefined
                ? ` (μ ${Math.round(s.mean)} σ ${Math.round(s.std)}, n=${sn})`
                : sn >= 1 && s.mean !== undefined
                  ? ` (μ ${Math.round(s.mean)}, n=${sn})`
                  : "";
            return `${s.name}: ${s.wpm} WPM${sStat}`;
          })
          .join(", ")}`
      : "";

  const title =
    unavailable && status === "unsupported"
      ? "No speech recognition in this browser — click for speedometer & auto-transcript"
      : unavailable && status === "error"
        ? `Speech recognition failed${error ? `: ${error}` : ""} — click for speedometer & auto-transcript`
        : isWarmingUp
          ? `Warming up 30 s speaking speed window (target ${TARGET_WPM} WPM) — click for speedometer & auto-transcript`
          : `Live speaking speed (${displayWpm} WPM · target ${TARGET_WPM} WPM${
              n >= 2 && mean !== undefined && std !== undefined
                ? ` · μ ${Math.round(mean)} σ ${Math.round(std)} (n=${n})`
                : n >= 1 && mean !== undefined
                  ? ` · μ ${Math.round(mean)} (n=${n})`
                  : avgWpm > 0
                    ? ` · avg ${avgWpm} WPM`
                    : ""
            })${speakerNote} — click for speedometer & auto-transcript`;

  return (
    <button
      type="button"
      onClick={onClick}
      aria-expanded={open}
      title={title}
      className={cx(
        "inline-flex h-10 shrink-0 items-center gap-2 rounded-pill px-3 text-[12.5px] font-semibold tabular-nums",
        open ? "bg-yang text-on-accent" : "border border-line text-ink-2 hover:border-yin-ink hover:text-ink",
      )}>
      <svg viewBox="0 0 28 20" className="h-4 w-6 shrink-0" aria-hidden>
        <path d="M 3 17 A 11 11 0 0 1 25 17" fill="none" stroke="currentColor" strokeOpacity="0.28" strokeWidth="2.4" strokeLinecap="round" />
        <path d="M 9.2 7.2 A 11 11 0 0 1 18.8 7.2" fill="none" stroke="#22C55E" strokeWidth="2.6" strokeLinecap="round" />
        <g style={{ transform: `rotate(${angle.toFixed(1)}deg)`, transformOrigin: "14px 17px", transition: "transform 400ms ease-out" }}>
          <line x1="14" y1="17" x2="14" y2="7" stroke={open ? "currentColor" : dotColor} strokeWidth="2" strokeLinecap="round" />
        </g>
        <circle cx="14" cy="17" r="2" fill={open ? "currentColor" : dotColor} />
      </svg>
      <span data-ay-skip="1">{label}</span>
    </button>
  );
}
