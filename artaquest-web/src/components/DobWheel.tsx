import { useEffect, useRef, useState } from "react";

const pad = (n: number) => String(n).padStart(2, "0");

function daysIn(year: number, month: number): number {
  if (!year || !month) return 31;
  return new Date(year, month, 0).getDate();
}

/**
 * Date of birth as three numeric inputs (DD / MM / YYYY) with auto-advance.
 * Emits `YYYY-MM-DD` once all three fields are a real calendar day, or `""` while incomplete.
 *
 * The parts stay local. A parent value of "" must not wipe a day the member already picked —
 * that is the incomplete date being reported, and clearing it made sign-up impossible. A complete
 * value (the saved birthday arriving after Settings loads) is adopted.
 */
export function DobWheel({
  value,
  onChange,
  minYear,
  maxYear,
  id,
  describedBy,
  invalid,
  large,
}: {
  /** `YYYY-MM-DD`, or "" when incomplete. */
  value: string;
  onChange: (ymd: string) => void;
  minYear: number;
  maxYear: number;
  id?: string;
  describedBy?: string;
  invalid?: boolean;
  /** Sign-up size: 48px rows — the whole step is this one control, so it gets the room. */
  large?: boolean;
}) {
  const parsed = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value || "");
  const [parts, setParts] = useState(() => ({
    d: parsed ? parsed[3] : "",
    mo: parsed ? parsed[2] : "",
    y: parsed ? parsed[1] : "",
  }));
  const dayRef = useRef<HTMLInputElement>(null);
  const monRef = useRef<HTMLInputElement>(null);
  const yrRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    const p = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value || "");
    if (!p) return;
    setParts((cur) => (cur.y === p[1] && cur.mo === p[2] && cur.d === p[3] ? cur : { d: p[3], mo: p[2], y: p[1] }));
  }, [value]);

  const emit = (nd: string, nm: string, ny: string) => {
    const dn = Number(nd), mn = Number(nm), yn = Number(ny);
    let day = nd;
    let complete = "";
    if (nd.length >= 1 && nm.length >= 1 && ny.length === 4 && dn >= 1 && dn <= 31 && mn >= 1 && mn <= 12 && yn >= minYear && yn <= maxYear) {
      const capped = Math.min(dn, daysIn(yn, mn));
      if (capped !== dn) day = String(capped);
      complete = `${ny}-${pad(mn)}-${pad(capped)}`;
    }
    setParts({ d: day, mo: nm, y: ny });
    onChange(complete);
  };

  const cls = `${large ? "h-12" : "h-11"} min-w-0 rounded-field border border-line bg-space-1 px-2.5 text-center font-mono text-[16px] sm:text-[15px] text-ink outline-none transition-colors hover:border-ink-3 focus:border-yin-ink aria-[invalid=true]:border-rose-400`;

  return (
    <div className="flex gap-2" id={id}>
      <input
        ref={dayRef}
        type="text"
        inputMode="numeric"
        pattern="[0-9]*"
        maxLength={2}
        placeholder="DD"
        aria-label="Day of birth"
        autoComplete="bday-day"
        aria-describedby={describedBy}
        aria-invalid={invalid || undefined}
        className={`${cls} w-20`}
        value={parts.d}
        onChange={(e) => {
          const v = e.target.value.replace(/\D/g, "").slice(0, 2);
          emit(v, parts.mo, parts.y);
          if (v.length === 2) monRef.current?.focus();
        }}
      />
      <input
        ref={monRef}
        type="text"
        inputMode="numeric"
        pattern="[0-9]*"
        maxLength={2}
        placeholder="MM"
        aria-label="Month of birth"
        autoComplete="bday-month"
        aria-describedby={describedBy}
        aria-invalid={invalid || undefined}
        className={`${cls} w-20`}
        value={parts.mo}
        onKeyDown={(e) => {
          if (e.key === "Backspace" && !parts.mo) dayRef.current?.focus();
        }}
        onChange={(e) => {
          const v = e.target.value.replace(/\D/g, "").slice(0, 2);
          emit(parts.d, v, parts.y);
          if (v.length === 2) yrRef.current?.focus();
        }}
      />
      <input
        ref={yrRef}
        type="text"
        inputMode="numeric"
        pattern="[0-9]*"
        maxLength={4}
        placeholder="YYYY"
        aria-label="Year of birth"
        autoComplete="bday-year"
        aria-describedby={describedBy}
        aria-invalid={invalid || undefined}
        className={`${cls} flex-1`}
        value={parts.y}
        onKeyDown={(e) => {
          if (e.key === "Backspace" && !parts.y) monRef.current?.focus();
        }}
        onChange={(e) => {
          const v = e.target.value.replace(/\D/g, "").slice(0, 4);
          emit(parts.d, parts.mo, v);
        }}
      />
    </div>
  );
}
