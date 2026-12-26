/**
 * Happy leaderboard (/happy) — public ranking of members by their on-device
 * profile-picture happy score. Matches Rankings.tsx layout without modifying it.
 */
import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { getHappyLeaderboard } from "../lib/happy-api";
import {
  formatHappyPercent,
  happyScoreAriaLabel,
  type HappyLeaderboardItem,
} from "../components/happy-ring";
import { Avatar, Button, cx, EmptyState, PageHero } from "../components/ui";
import { isLoggedIn } from "../lib/auth";
import { nameClass } from "../lib/fmt";
import { profileNameDir, resolveProfileName } from "../lib/profile-names";

export default function Happy() {
  const [items, setItems] = useState<HappyLeaderboardItem[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    let active = true;
    setItems(null);
    setError(null);
    getHappyLeaderboard(50)
      .then((res) => {
        if (!active) return;
        setItems(res.items);
      })
      .catch((err: unknown) => {
        if (!active) return;
        setError(err instanceof Error ? err.message : "Could not load leaderboard.");
        setItems([]);
      });
    return () => {
      active = false;
    };
  }, []);

  useEffect(() => load(), [load]);

  return (
    <main className="mx-auto flex w-full max-w-4xl flex-col gap-5 px-4 py-6">
      <PageHero
        title="Happy leaderboard"
        lede="Members ranked by the happy score computed on-device from their profile picture."
        aside={
          isLoggedIn() ? (
            <Button href="/user-account/">Your happy score</Button>
          ) : (
            <Button href="/login/">Sign in</Button>
          )
        }
      />

      {items === null ? (
        <div className="h-40 animate-pulse rounded-2xl bg-veil/[0.06]" aria-hidden />
      ) : error ? (
        <EmptyState
          title="Could not load the happy leaderboard"
          body={
            <div className="flex flex-col items-center gap-3">
              <span>{error}</span>
              <Button onClick={() => load()}>Try again</Button>
            </div>
          }
        />
      ) : items.length ? (
        <ol className="flex list-none flex-col gap-2 p-0">
          {items.map((row) => {
            const displayName = resolveProfileName(row);
            const nameDir = profileNameDir(row);
            const score = row.happy_score ?? 0;
            const pct = formatHappyPercent(score);
            return (
              <li key={row.id}>
                <Link
                  to={`/u/${row.slug}`}
                  className={cx(
                    "flex items-center gap-3 rounded-2xl border px-4 py-3 transition-colors hover:border-yin-ink motion-reduce:transition-none",
                    row.rank === 1 ? "border-yang/60 bg-yang/[0.07]" : "border-line bg-space-2",
                  )}
                >
                  <span
                    className={cx(
                      "w-8 shrink-0 text-center text-lg font-extrabold tabular-nums",
                      row.rank === 1 ? "text-yang" : "text-ink-3",
                    )}
                  >
                    {row.rank}
                  </span>
                  <span data-ay-skip="1" className="inline-flex shrink-0">
                    <Avatar
                      name={displayName}
                      src={row.avatar}
                      happyScore={row.happy_score}
                      happyStatus={row.happy_status}
                      showHappyPct
                      className="h-11 w-11 text-[13px]"
                    />
                  </span>
                  <div className="min-w-0 flex-1 text-start">
                    <p
                      data-ay-skip="1"
                      dir={nameDir}
                      className={cx("font-semibold text-ink", nameClass(displayName, 15))}
                    >
                      {displayName}
                    </p>
                  </div>
                  <span
                    aria-label={happyScoreAriaLabel(score)}
                    data-ay-skip="1"
                    className={cx(
                      "w-16 shrink-0 text-end text-base font-extrabold tabular-nums",
                      row.rank === 1 ? "text-yang-ink" : "text-ink-2",
                    )}
                  >
                    {pct}
                  </span>
                </Link>
              </li>
            );
          })}
        </ol>
      ) : (
        <EmptyState
          title="No happy scores yet"
          body={
            <span>
              Scores appear once members have a scored profile picture.{" "}
              {isLoggedIn() && (
                <Link className="text-yin-ink hover:underline" to="/user-account/">
                  Check your account
                </Link>
              )}
            </span>
          }
        />
      )}
    </main>
  );
}
