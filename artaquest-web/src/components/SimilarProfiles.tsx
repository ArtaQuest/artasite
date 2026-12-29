import { useEffect, useId, useState } from "react";
import { Link } from "react-router-dom";
import { Avatar, Pill, cx } from "./ui";
import { VerifyApi, type SimilarProfileItem } from "../lib/verify";
import { clampSimilarityPercent, isHappyRingScored } from "../lib/id-verify-edge";
import { localePath } from "../lib/wp";
import { profileNameDir, resolveProfileName } from "../lib/profile-names";
import { nameClass } from "../lib/fmt";

function MiniHappyRing({ score, children }: { score: number; children: React.ReactNode }) {
  const gradId = useId();
  const clamped = Math.round(Math.min(100, Math.max(0, score)));
  const r = 46;
  const c = 2 * Math.PI * r;
  const dashOffset = c - (clamped / 100) * c;
  return (
    <span
      className="relative inline-flex shrink-0 items-center justify-center"
      title={`Happy score ${clamped}%`}
    >
      {children}
      <svg
        viewBox="0 0 100 100"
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
          cx={50}
          cy={50}
          r={r}
          fill="none"
          stroke="currentColor"
          strokeOpacity="0.24"
          strokeWidth={7}
          className="text-ink-3"
        />
        <circle
          cx={50}
          cy={50}
          r={r}
          fill="none"
          stroke={`url(#${gradId})`}
          strokeWidth={7}
          strokeLinecap={clamped > 0 ? "round" : "butt"}
          strokeDasharray={c}
          strokeDashoffset={dashOffset}
          transform="rotate(-90 50 50)"
        />
      </svg>
    </span>
  );
}

/**
 * Horizontal strip of members with similar profile pictures (`GET /profile/similar`).
 * Independent of profile load — silently hides on network/endpoint error and renders
 * a calm empty state when the member has no fingerprint or no matches yet.
 */
export function SimilarProfiles({ slug, isOwn }: { slug: string; isOwn?: boolean }) {
  const [items, setItems] = useState<SimilarProfileItem[] | null>(null);
  const [status, setStatus] = useState<"loading" | "ready" | "unavailable" | "error">("loading");

  useEffect(() => {
    if (!slug) return;
    let live = true;
    setStatus("loading");
    setItems(null);
    VerifyApi.similarProfiles(slug, 12)
      .then((res) => {
        if (!live) return;
        if (!res || res.error) {
          setStatus("error");
          return;
        }
        if (res.status === "unavailable") {
          setItems([]);
          setStatus("unavailable");
          return;
        }
        setItems(Array.isArray(res.items) ? res.items : []);
        setStatus("ready");
      })
      .catch(() => {
        if (live) setStatus("error");
      });
    return () => {
      live = false;
    };
  }, [slug]);

  // Never block or clutter profile load on backend errors or while unavailable.
  if (status === "loading" || status === "error") return null;

  return (
    <section
      aria-labelledby="aq-similar-pics-heading"
      className="rounded-card border border-line bg-space-2 p-4"
    >
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="aq-similar-pics-heading" className="text-[17px] font-bold tracking-tight">
          Similar profile pics
        </h2>
        {items && items.length > 0 && (
          <span className="text-[12px] text-ink-3">
            Matched on-device by facial similarity
          </span>
        )}
      </div>

      {!items || items.length === 0 ? (
        <p className="mt-2 text-[13px] text-ink-3">
          {status === "unavailable"
            ? isOwn
              ? "No facial fingerprint on file yet. Upload a clear profile photo or enable facial fingerprinting in Account settings."
              : "No similar profile pictures available for this member yet."
            : "No similar profile pictures found yet."}
        </p>
      ) : (
        <ul className="mt-3 flex list-none gap-3 overflow-x-auto pb-1.5 snap-x">
          {items.map((item) => {
            const displayName = resolveProfileName(item);
            const dir = profileNameDir(item);
            const pct = clampSimilarityPercent(item.similarity);
            const avatarEl = (
              <span data-ay-skip="1" className="inline-flex shrink-0">
                <Avatar src={item.avatar} name={displayName} className="h-14 w-14 text-[18px]" />
              </span>
            );
            return (
              <li key={item.id} className="w-[8.25rem] shrink-0 snap-start">
                <Link
                  to={localePath(`/u/${encodeURIComponent(item.slug)}/`)}
                  className="group flex h-full flex-col items-center gap-2 rounded-card border border-line/70 bg-space-1/60 px-2.5 py-3 text-center transition-colors hover:border-yang/60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-yang"
                >
                  {isHappyRingScored(item.happy_score, item.happy_status) ? (
                    <MiniHappyRing score={item.happy_score}>{avatarEl}</MiniHappyRing>
                  ) : (
                    avatarEl
                  )}
                  <span
                    data-ay-skip="1"
                    dir={dir}
                    className={cx(
                      "line-clamp-1 w-full font-semibold text-ink transition-colors group-hover:text-yang",
                      nameClass(displayName, 13),
                    )}
                  >
                    {displayName}
                  </span>
                  <Pill
                    className="px-2 py-0.5 text-[11.5px] tabular-nums"
                  >
                    <span data-ay-skip="1">{pct}%</span>
                    <span className="sr-only"> similar</span>
                  </Pill>
                </Link>
              </li>
            );
          })}
        </ul>
      )}
    </section>
  );
}
