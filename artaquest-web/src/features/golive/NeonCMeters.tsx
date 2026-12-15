import { useEffect, useRef, useState } from "react";
import { countSpokenWords } from "../../lib/pace-meter";
import {
  formatSteadinessZoneLabel,
  NEON_C_TARGETS,
  type SpeakerMetricsSnapshot,
  SpeakerStatsTracker,
  type SpeechStreamAdapter,
} from "./neonCStats";

const YIN_BLUE = "#42A6FF";
const YANG_ORANGE = "#FFA642";
const RARE_PURPLE = "#A642FF";
const SPREAD_LAG_MS = 14_000;

function insertSorted(arr: number[], value: number): void {
  if (arr.length === 0 || value >= arr[arr.length - 1]) {
    arr.push(value);
    return;
  }
  let lo = 0;
  let hi = arr.length;
  while (lo < hi) {
    const mid = (lo + hi) >>> 1;
    if (arr[mid] <= value) lo = mid + 1;
    else hi = mid;
  }
  arr.splice(lo, 0, value);
}

function valueToAngle(value: number, min: number, max: number): number {
  const clamped = Math.max(min, Math.min(max, value));
  const ratio = (clamped - min) / (max - min);
  return -115 + ratio * 230;
}

function describeArc(cx: number, cy: number, r: number, startAngle: number, endAngle: number): string {
  const rad = (deg: number) => ((deg - 90) * Math.PI) / 180;
  const x1 = cx + r * Math.cos(rad(startAngle));
  const y1 = cy + r * Math.sin(rad(startAngle));
  const x2 = cx + r * Math.cos(rad(endAngle));
  const y2 = cy + r * Math.sin(rad(endAngle));
  const largeArc = Math.abs(endAngle - startAngle) > 180 ? 1 : 0;
  return `M ${x1.toFixed(2)} ${y1.toFixed(2)} A ${r} ${r} 0 ${largeArc} 1 ${x2.toFixed(2)} ${y2.toFixed(2)}`;
}

function MeterGauge({ kind, snapshot }: { kind: "pace" | "steadiness"; snapshot: SpeakerMetricsSnapshot }) {
  const needleRef = useRef<SVGGElement | null>(null);
  const currentAngleRef = useRef<number>(0);
  const velocityRef = useRef<number>(0);
  const rafIdRef = useRef<number | null>(null);

  const isPace = kind === "pace";
  const value = isPace ? snapshot.emaMeanWpm : snapshot.emaStdWpm;
  const inZone = isPace ? snapshot.paceInZone : snapshot.steadinessInZone;
  const inZonePct = isPace ? snapshot.paceInZonePct : snapshot.steadinessInZonePct;

  const min = isPace ? NEON_C_TARGETS.pace.min : NEON_C_TARGETS.steadiness.min;
  const max = isPace ? NEON_C_TARGETS.pace.max : NEON_C_TARGETS.steadiness.max;

  const targetAngle = valueToAngle(value, min, max);
  const targetAngleRef = useRef<number>(targetAngle);
  targetAngleRef.current = targetAngle;

  // Spring the needle with rAF, and stop the loop once it has settled.
  useEffect(() => {
    if (rafIdRef.current !== null) {
      cancelAnimationFrame(rafIdRef.current);
      rafIdRef.current = null;
    }

    let lastTime = performance.now();

    const step = (now: number) => {
      const dt = Math.min(0.05, Math.max(0.001, (now - lastTime) / 1000));
      lastTime = now;

      const stiffness = 130;
      const damping = 18;
      const displacement = targetAngleRef.current - currentAngleRef.current;
      const force = displacement * stiffness;
      velocityRef.current = (velocityRef.current + force * dt) * Math.exp(-damping * dt);
      currentAngleRef.current += velocityRef.current * dt;

      if (needleRef.current) {
        needleRef.current.style.transform = `rotate(${currentAngleRef.current.toFixed(2)}deg)`;
      }

      if (Math.abs(displacement) < 0.05 && Math.abs(velocityRef.current) < 0.05) {
        currentAngleRef.current = targetAngleRef.current;
        velocityRef.current = 0;
        if (needleRef.current) {
          needleRef.current.style.transform = `rotate(${currentAngleRef.current.toFixed(2)}deg)`;
        }
        rafIdRef.current = null;
        return;
      }

      rafIdRef.current = requestAnimationFrame(step);
    };

    rafIdRef.current = requestAnimationFrame(step);

    return () => {
      if (rafIdRef.current !== null) {
        cancelAnimationFrame(rafIdRef.current);
        rafIdRef.current = null;
      }
    };
  }, [targetAngle]);

  const cx = 100;
  const cy = 96;
  const r = 72;

  const activeColor = inZone ? YIN_BLUE : YANG_ORANGE;

  const fullTrack = describeArc(cx, cy, r, -115, 115);

  const paceZoneArc = describeArc(
    cx,
    cy,
    r,
    valueToAngle(NEON_C_TARGETS.pace.zoneLow, min, max),
    valueToAngle(NEON_C_TARGETS.pace.zoneHigh, min, max),
  );
  const paceTargetTickAngle = valueToAngle(NEON_C_TARGETS.pace.targetCenter, min, max);

  const acceptableArc = describeArc(
    cx,
    cy,
    r,
    valueToAngle(NEON_C_TARGETS.steadiness.acceptableLow, min, max),
    valueToAngle(NEON_C_TARGETS.steadiness.acceptableHigh, min, max),
  );
  const engagingArc = describeArc(
    cx,
    cy,
    r,
    valueToAngle(NEON_C_TARGETS.steadiness.engagingLow, min, max),
    valueToAngle(NEON_C_TARGETS.steadiness.engagingHigh, min, max),
  );
  const monotoneArc = describeArc(
    cx,
    cy,
    r,
    -115,
    valueToAngle(NEON_C_TARGETS.steadiness.acceptableLow, min, max),
  );
  const erraticArc = describeArc(
    cx,
    cy,
    r,
    valueToAngle(NEON_C_TARGETS.steadiness.acceptableHigh, min, max),
    115,
  );
  const steadinessMedianAngle = valueToAngle(NEON_C_TARGETS.steadiness.medianCenter, min, max);

  const zoneStatusLabel = isPace
    ? inZone
      ? `TARGET ${NEON_C_TARGETS.pace.zoneLow}–${NEON_C_TARGETS.pace.zoneHigh}`
      : value < NEON_C_TARGETS.pace.zoneLow
        ? "SLOW"
        : "FAST"
    : formatSteadinessZoneLabel(snapshot.steadinessZoneState);

  return (
    <div className="flex flex-col items-center select-none">
      <div className="mb-1 flex items-center gap-1.5 font-sans text-[11px] font-medium tracking-[0.14em] text-zinc-400 uppercase">
        <span>{isPace ? "PACE" : "STEADINESS"}</span>
        <span
          className="rounded px-1.5 py-0.5 text-[9px] font-semibold tracking-wider"
          style={{
            color: activeColor,
            backgroundColor: `${activeColor}1A`,
          }}
        >
          {zoneStatusLabel}
        </span>
      </div>

      <svg viewBox="0 0 200 132" className="w-44 overflow-visible">
        <path d={fullTrack} fill="none" stroke="#1E2028" strokeWidth="10" strokeLinecap="round" />

        {isPace ? (
          <>
            <path
              d={paceZoneArc}
              fill="none"
              stroke={YIN_BLUE}
              strokeOpacity={0.38}
              strokeWidth="10"
              strokeLinecap="butt"
            />
            <g transform={`rotate(${paceTargetTickAngle} ${cx} ${cy})`}>
              <line x1={cx} y1={cy - r - 7} x2={cx} y2={cy - r + 7} stroke="#E4E4E7" strokeWidth="1.75" />
            </g>
          </>
        ) : (
          <>
            <path
              d={monotoneArc}
              fill="none"
              stroke={YANG_ORANGE}
              strokeOpacity={0.28}
              strokeWidth="10"
              strokeLinecap="round"
            />
            <path
              d={erraticArc}
              fill="none"
              stroke={YANG_ORANGE}
              strokeOpacity={0.28}
              strokeWidth="10"
              strokeLinecap="round"
            />
            <path
              d={acceptableArc}
              fill="none"
              stroke="#52525B"
              strokeOpacity={0.45}
              strokeWidth="10"
              strokeLinecap="butt"
            />
            <path
              d={engagingArc}
              fill="none"
              stroke={YIN_BLUE}
              strokeOpacity={0.5}
              strokeWidth="10"
              strokeLinecap="butt"
            />
            <g transform={`rotate(${steadinessMedianAngle} ${cx} ${cy})`}>
              <line x1={cx} y1={cy - r - 7} x2={cx} y2={cy - r + 7} stroke="#E4E4E7" strokeWidth="1.75" />
            </g>
            <text x="16" y="114" fill="#A1A1AA" fontSize="8" fontFamily="Inter, sans-serif">
              MONOTONE
            </text>
            <text x="148" y="114" fill="#A1A1AA" fontSize="8" fontFamily="Inter, sans-serif">
              ERRATIC
            </text>
          </>
        )}

        <g
          ref={needleRef}
          style={{
            transformOrigin: `${cx}px ${cy}px`,
            willChange: "transform",
          }}
        >
          <line
            x1={cx}
            y1={cy + 8}
            x2={cx}
            y2={cy - r + 4}
            stroke={activeColor}
            strokeWidth="2.75"
            strokeLinecap="round"
          />
          <circle cx={cx} cy={cy} r="5.5" fill={activeColor} />
          <circle cx={cx} cy={cy} r="2" fill="#0B0C10" />
        </g>

        <text
          x={cx}
          y={cy + 25}
          textAnchor="middle"
          fill="#F4F4F5"
          fontFamily="Montserrat, sans-serif"
          fontWeight="700"
          fontSize="18"
        >
          {value.toFixed(0)}
          <tspan fill="#71717A" fontSize="10" fontWeight="500">
            {isPace ? " WPM" : " SD"}
          </tspan>
        </text>
      </svg>

      <div className="mt-0.5 flex items-center gap-3 font-sans text-[11px] text-zinc-400">
        <span>
          Talk{" "}
          <strong className="font-display font-semibold text-zinc-200">
            {(isPace ? snapshot.cumulativeMeanWpm : snapshot.cumulativeStdWpm).toFixed(1)}
          </strong>
        </span>
        <span className="text-zinc-600">•</span>
        <span>
          In zone{" "}
          <strong
            className="font-display font-semibold"
            style={{ color: inZonePct >= 50 ? YIN_BLUE : YANG_ORANGE }}
          >
            {inZonePct}%
          </strong>
        </span>
      </div>
    </div>
  );
}

function SpeakerCluster({
  label,
  snapshot,
  mirrored = false,
}: {
  label: string;
  snapshot: SpeakerMetricsSnapshot;
  mirrored?: boolean;
}) {
  const pace = <MeterGauge key="pace" kind="pace" snapshot={snapshot} />;
  const steadiness = <MeterGauge key="steadiness" kind="steadiness" snapshot={snapshot} />;

  return (
    <div
      className="relative flex flex-col items-center rounded-2xl border border-zinc-800/80 bg-[#0D0E14]/90 px-5 py-3.5 transition-shadow duration-500"
      style={{
        boxShadow: snapshot.bothInZone
          ? `0 0 24px -4px ${RARE_PURPLE}55, inset 0 0 12px ${RARE_PURPLE}18`
          : "none",
        borderColor: snapshot.bothInZone ? `${RARE_PURPLE}66` : undefined,
      }}
    >
      <div className="mb-2 flex items-center gap-2 font-sans text-xs font-semibold tracking-[0.18em] text-zinc-300 uppercase">
        <span>{label}</span>
        {snapshot.bothInZone && (
          <span
            className="inline-block h-1.5 w-1.5 rounded-full"
            style={{ backgroundColor: RARE_PURPLE, boxShadow: `0 0 8px ${RARE_PURPLE}` }}
          />
        )}
      </div>

      <div className="flex items-center gap-6">{mirrored ? <>{steadiness}{pace}</> : <>{pace}{steadiness}</>}</div>
    </div>
  );
}

export function NeonCMeters({ adapter }: { adapter: SpeechStreamAdapter }) {
  const hostTrackerRef = useRef(new SpeakerStatsTracker("host"));
  const guestTrackerRef = useRef(new SpeakerStatsTracker("guest"));
  const hostPendingRef = useRef<number[]>([]);
  const guestPendingRef = useRef<number[]>([]);
  const hostWatermarkRef = useRef<number>(Number.NEGATIVE_INFINITY);
  const guestWatermarkRef = useRef<number>(Number.NEGATIVE_INFINITY);

  const [snapshots, setSnapshots] = useState<{
    host: SpeakerMetricsSnapshot;
    guest: SpeakerMetricsSnapshot;
  }>(() => ({
    host: hostTrackerRef.current.getSnapshot(),
    guest: guestTrackerRef.current.getSnapshot(),
  }));

  useEffect(() => {
    const unsubscribe = adapter.subscribe((token) => {
      const words = countSpokenWords(token.text);
      if (words === 0) return;

      const isHost = token.speakerId === "host";
      const pending = isHost ? hostPendingRef.current : guestPendingRef.current;
      const watermark = isHost ? hostWatermarkRef.current : guestWatermarkRef.current;

      const hasSpan =
        token.startMs !== undefined &&
        token.endMs !== undefined &&
        Number.isFinite(token.startMs) &&
        Number.isFinite(token.endMs) &&
        token.endMs > token.startMs;

      if (hasSpan) {
        const end = Math.max(token.endMs as number, watermark);
        const start = Math.max(token.startMs as number, watermark, end - SPREAD_LAG_MS);
        const span = end - start;
        if (span <= 0) {
          for (let i = 0; i < words; i += 1) insertSorted(pending, end);
        } else {
          for (let i = 0; i < words; i += 1) {
            insertSorted(pending, start + ((i + 0.5) * span) / words);
          }
        }
      } else {
        const ts = Math.max(token.timestampMs, watermark);
        for (let i = 0; i < words; i += 1) insertSorted(pending, ts);
      }
    });

    // 1 Hz on the same monotonic clock as WordToken (performance.now), delayed by SPREAD_LAG_MS
    // (14 s to match asr_worker MAX_UTTER_FRAMES) so utterance-spread words flush in monotonic order.
    const intervalId = window.setInterval(() => {
      const cut = performance.now() - SPREAD_LAG_MS;
      const flush = (
        tracker: SpeakerStatsTracker,
        pending: number[],
        wmRef: { current: number },
      ) => {
        let consumed = 0;
        while (consumed < pending.length && pending[consumed] <= cut) {
          tracker.pushWord(pending[consumed], 1);
          consumed += 1;
        }
        if (consumed > 0) pending.splice(0, consumed);
        if (cut > wmRef.current) wmRef.current = cut;
        tracker.tick(cut);
      };
      flush(hostTrackerRef.current, hostPendingRef.current, hostWatermarkRef);
      flush(guestTrackerRef.current, guestPendingRef.current, guestWatermarkRef);
      setSnapshots({
        host: hostTrackerRef.current.getSnapshot(),
        guest: guestTrackerRef.current.getSnapshot(),
      });
    }, 1000);

    return () => {
      unsubscribe();
      window.clearInterval(intervalId);
    };
  }, [adapter]);

  return (
    <section
      aria-label="Speaking pace and steadiness telemetry"
      data-ay-skip="1"
      className="flex w-full flex-wrap items-center justify-center gap-x-8 gap-y-4 bg-[#07080C] px-4 py-4 text-zinc-100"
    >
      <SpeakerCluster label="HOST" snapshot={snapshots.host} />
      <div className="hidden h-28 w-px bg-gradient-to-b from-transparent via-zinc-800 to-transparent sm:block" />
      <SpeakerCluster label="GUEST" snapshot={snapshots.guest} mirrored />
    </section>
  );
}
