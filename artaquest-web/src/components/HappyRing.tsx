import { useId, type ReactNode } from "react";
import {
  formatHappyPercent,
  happyRingGeometry,
  happyScoreAriaLabel,
} from "./happy-ring";

type HappyRingProps = {
  /** Scored happy value (0–100). Caller must gate on `isHappyScored`. */
  score: number;
  /** Show visible percentage pill on larger avatars (profile header, account, leaderboard rows). */
  showPercent?: boolean;
  className?: string;
  children: ReactNode;
};

/**
 * SVG circular progress ring rendered around a person's avatar starting at 12 o'clock.
 * Uses brand gold (#FFA642) → blue (#42A6FF) over a visible track, keeps pointer events
 * off the overlay so FlipAvatar tap-to-flip and links work normally, and avoids
 * `overflow-hidden` so avatar FlagBadges are never clipped.
 */
export function HappyRing({
  score,
  showPercent = false,
  className,
  children,
}: HappyRingProps) {
  const gradId = useId();
  const { viewBox, cx, cy, radius, strokeWidth, circumference, dashOffset, clampedScore } =
    happyRingGeometry(score);
  const pct = formatHappyPercent(clampedScore);
  const label = happyScoreAriaLabel(clampedScore);

  return (
    <span
      className={
        className
          ? `relative inline-flex shrink-0 items-center justify-center ${className}`
          : "relative inline-flex shrink-0 items-center justify-center"
      }
      title={label}
    >
      {children}
      <svg
        viewBox={`0 0 ${viewBox} ${viewBox}`}
        aria-hidden="true"
        className="pointer-events-none absolute -inset-[3px] z-10 h-[calc(100%+6px)] w-[calc(100%+6px)] overflow-visible"
      >
        <defs>
          <linearGradient id={gradId} x1="0%" y1="0%" x2="100%" y2="100%">
            <stop offset="0%" stopColor="#FFA642" />
            <stop offset="100%" stopColor="#42A6FF" />
          </linearGradient>
        </defs>
        <circle
          cx={cx}
          cy={cy}
          r={radius}
          fill="none"
          stroke="currentColor"
          strokeOpacity="0.24"
          strokeWidth={strokeWidth}
          className="text-ink-3"
        />
        <circle
          cx={cx}
          cy={cy}
          r={radius}
          fill="none"
          stroke={`url(#${gradId})`}
          strokeWidth={strokeWidth}
          strokeLinecap={clampedScore > 0 ? "round" : "butt"}
          strokeDasharray={circumference}
          strokeDashoffset={dashOffset}
          transform={`rotate(-90 ${cx} ${cy})`}
          className="transition-[stroke-dashoffset] duration-500 ease-out motion-reduce:transition-none"
        />
      </svg>
      <span className="sr-only">{label}</span>
      {showPercent && (
        <span
          aria-hidden="true"
          data-ay-skip="1"
          className="pointer-events-none absolute -top-1.5 -end-1.5 z-20 rounded-full border border-yang/60 bg-space-1/95 px-1.5 py-0.5 text-[10px] font-bold leading-none tabular-nums text-yang shadow-sm"
        >
          {pct}
        </span>
      )}
    </span>
  );
}
