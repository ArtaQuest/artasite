/**
 * Auto-publish Creator & Admin UI panels (#357, #450).
 *
 * Follows the Orbit design system (two accents: `yang` gold + `yin` blue on dark neutral
 * surfaces), RTL-safe logical spacing/alignment (`text-start`, `rtl:-scale-x-100`), and
 * `data-ay-skip="1"` on dynamic numbers, URLs, and secret names so the i18n mesh never
 * corrupts identifiers or metrics.
 */
import { useCallback, useEffect, useMemo, useState } from "react";
import { AutoPublishApi } from "../lib/autopublish-api";
import {
  AUTOPUBLISH_STATUS_LABELS,
  filterAutoPublishItems,
  formatCoins,
  formatTierSharePct,
  kindDisplayName,
  normalizeAutoPublishStatus,
  platformDisplayName,
  safeExternalUrl,
  summarizeAdminQueue,
  summarizeItemStatuses,
  type AutoPublishAdminResponse,
  type AutoPublishItem,
  type AutoPublishMineResponse,
  type AutoPublishPlatformEntry,
  type AutoPublishPlatformStatus,
  type AutoPublishPreflightResponse,
} from "../lib/autopublish";
import { uiLocale } from "../lib/wp";
import { Button, Card, EmptyState, Pill, SearchPill, SkeletonGrid, StatusNote, cx } from "./ui";

const STATUS_BADGE_CLS: Record<AutoPublishPlatformStatus, string> = {
  published: "border-yin/50 bg-yin/15 text-yin-ink",
  pending: "border-yang/40 bg-yang/10 text-yang",
  failed: "border-yang bg-yang/20 text-yang font-semibold",
  not_connected: "border-line bg-veil/[0.04] text-ink-3",
  skipped: "border-line bg-veil/[0.04] text-ink-3",
};

function fmtDate(ts: number): string {
  if (!ts) return "—";
  try {
    return new Date(ts * 1000).toLocaleString(uiLocale(), {
      year: "numeric",
      month: "short",
      day: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    });
  } catch {
    return "—";
  }
}

function PlatformStatusChip({ entry }: { entry: AutoPublishPlatformEntry }) {
  const st = normalizeAutoPublishStatus(entry.status);
  const label = AUTOPUBLISH_STATUS_LABELS[st];
  const liveUrl = safeExternalUrl(entry.url);

  return (
    <div
      className={cx(
        "flex flex-wrap items-center justify-between gap-2 rounded-field border px-2.5 py-1.5 text-[12px]",
        STATUS_BADGE_CLS[st],
      )}
    >
      <span className="flex items-center gap-1.5">
        <span className="font-semibold text-ink">{platformDisplayName(entry.platform)}</span>
        <span aria-hidden="true" className="text-ink-3">·</span>
        <span>{label}</span>
      </span>
      {liveUrl ? (
        <a
          href={liveUrl}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex items-center gap-1 font-semibold text-yin-ink underline-offset-2 hover:underline"
        >
          <span>View post</span>
          <span aria-hidden="true" className="inline-block rtl:-scale-x-100">↗</span>
        </a>
      ) : entry.error ? (
        <span className="max-w-[16rem] truncate text-[11px] text-ink-3" title={entry.error} data-ay-skip="1">
          {entry.error}
        </span>
      ) : null}
    </div>
  );
}

function ItemAutoPublishCard({ item }: { item: AutoPublishItem }) {
  const summary = useMemo(() => summarizeItemStatuses(item.platforms), [item.platforms]);
  const publicUrl = safeExternalUrl(item.public_url);

  return (
    <Card className="flex flex-col gap-3 p-4 text-start">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-2">
            <Pill>{kindDisplayName(item.kind)}</Pill>
            <span className="text-[12px] text-ink-3" data-ay-skip="1">
              #{item.item_id}
            </span>
            {item.publish_at && (
              <span className="rounded-full border border-yin/40 bg-yin/10 px-2 py-0.5 text-[11px] font-medium text-yin-ink">
                Scheduled · <span data-ay-skip="1">{item.publish_at}</span>
              </span>
            )}
            {item.outbox_status === "unpublished" && (
              <span className="rounded-full border border-line bg-veil/[0.06] px-2 py-0.5 text-[11px] text-ink-3">
                Unpublished
              </span>
            )}
          </div>
          <h3 className="mt-1 truncate text-[15px] font-bold text-ink" data-ay-skip="1">
            {publicUrl ? (
              <a href={publicUrl} className="hover:text-yang hover:underline">
                {item.title}
              </a>
            ) : (
              item.title
            )}
          </h3>
        </div>

        <div className="flex flex-col items-end gap-0.5 text-end">
          <span className="text-[15px] font-bold text-yang" data-ay-skip="1">
            {formatCoins(item.earnings.credited_coins)}
          </span>
          <span className="text-[11.5px] text-ink-3">
            <span data-ay-skip="1">{item.earnings.tier}</span> ·{" "}
            <span data-ay-skip="1">{formatTierSharePct(item.earnings.tier_share)}</span> share
          </span>
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2 text-[12px] text-ink-3">
        <span>
          <strong className="text-ink" data-ay-skip="1">{summary.published}</strong> published
        </span>
        <span aria-hidden="true">·</span>
        <span>
          <strong className="text-ink" data-ay-skip="1">{summary.pending}</strong> pending
        </span>
        {summary.failed > 0 && (
          <>
            <span aria-hidden="true">·</span>
            <span className="text-yang">
              <strong data-ay-skip="1">{summary.failed}</strong> failed
            </span>
          </>
        )}
        {summary.not_connected > 0 && (
          <>
            <span aria-hidden="true">·</span>
            <span>
              <strong className="text-ink" data-ay-skip="1">{summary.not_connected}</strong> not connected
            </span>
          </>
        )}
        {summary.skipped > 0 && (
          <>
            <span aria-hidden="true">·</span>
            <span>
              <strong className="text-ink" data-ay-skip="1">{summary.skipped}</strong> skipped
            </span>
          </>
        )}
      </div>

      <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,14rem),1fr))] gap-2">
        {item.platforms.map((pe) => (
          <PlatformStatusChip key={pe.platform} entry={pe} />
        ))}
      </div>
    </Card>
  );
}

/**
 * Per-item auto-publish status & earnings card for individual studio pages
 * (`Film.tsx`, `Illustration.tsx`, `NotebookStudio.tsx`).
 */
export function AutoPublishItemStatusCard({
  kind,
  itemId,
}: {
  kind: string;
  itemId: number;
}) {
  const [data, setData] = useState<AutoPublishMineResponse | null>(null);
  const [err, setErr] = useState("");

  useEffect(() => {
    if (!itemId) return;
    let alive = true;
    AutoPublishApi.mine({ kind, item_id: itemId, limit: 1 })
      .then((res: AutoPublishMineResponse) => {
        if (alive) setData(res);
      })
      .catch(() => {
        if (alive) setErr("Could not load auto-publish status for this work.");
      });
    return () => {
      alive = false;
    };
  }, [kind, itemId]);

  if (err) return <StatusNote error>{err}</StatusNote>;
  if (!data) {
    return (
      <Card className="p-4 text-[13px] text-ink-3" role="status" aria-live="polite">
        Loading auto-publish status…
      </Card>
    );
  }

  const item = data.items[0];
  if (!item) {
    return (
      <Card className="flex flex-col gap-1.5 p-4 text-start">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 className="text-[15px] font-bold text-ink">Auto-publish &amp; earnings</h3>
          <Pill>
            <span data-ay-skip="1">{data.tier}</span> ·{" "}
            <span data-ay-skip="1">{formatTierSharePct(data.tier_share)}</span> share
          </Pill>
        </div>
        <p className="text-[13px] text-ink-3">
          This work has not been queued for external auto-publishing yet. Only published AI works enter the distribution queue.
        </p>
      </Card>
    );
  }

  return (
    <div className="flex flex-col gap-2">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="text-[16px] font-bold text-ink">Auto-publish &amp; earnings</h3>
        {!data.enabled && (
          <span className="rounded-full border border-yang/40 bg-yang/10 px-2.5 py-0.5 text-[11.5px] font-medium text-yang">
            Distribution paused
          </span>
        )}
      </div>
      <ItemAutoPublishCard item={item} />
    </div>
  );
}

/**
 * Creator-scoped auto-publish dashboard (Studio "Auto-publish" tab, LyricVideoStudio, Library).
 */
export function CreatorAutoPublishPanel({
  kindFilter,
  compact = false,
}: {
  kindFilter?: string;
  compact?: boolean;
}) {
  const [data, setData] = useState<AutoPublishMineResponse | null>(null);
  const [err, setErr] = useState("");
  const [q, setQ] = useState("");
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setBusy(true);
    setErr("");
    try {
      const res = await AutoPublishApi.mine(kindFilter ? { kind: kindFilter, limit: 50 } : { limit: 50 });
      setData(res);
    } catch {
      setErr("Could not load your auto-publish status — please refresh.");
    } finally {
      setBusy(false);
    }
  }, [kindFilter]);

  useEffect(() => {
    void load();
  }, [load]);

  const filtered = useMemo(
    () => filterAutoPublishItems(data?.items ?? [], q, kindFilter),
    [data?.items, q, kindFilter],
  );

  return (
    <div className="flex flex-col gap-4 text-start">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className={cx("font-bold text-ink", compact ? "text-[16px]" : "text-lg")}>
            Auto-publish &amp; earnings
          </h2>
          <p className="mt-0.5 text-[13px] text-ink-3">
            Track where your published AI works were distributed and the ArtaCoins earned from external platforms.
          </p>
        </div>
        <Button variant="outline" size="sm" onClick={() => void load()} disabled={busy}>
          {busy ? "Refreshing…" : "Refresh"}
        </Button>
      </div>

      {err && <StatusNote error>{err}</StatusNote>}

      {data === null ? (
        <SkeletonGrid count={compact ? 2 : 4} media={false} />
      ) : (
        <>
          <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10rem),1fr))] gap-3">
            <Card className="p-3.5">
              <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Your tier share</div>
              <div className="mt-1 text-[20px] font-bold text-ink" data-ay-skip="1">
                {formatTierSharePct(data.tier_share)}
              </div>
              <div className="text-[12px] text-ink-3" data-ay-skip="1">{data.tier}</div>
            </Card>
            <Card className="p-3.5">
              <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Auto-publish earnings</div>
              <div className="mt-1 text-[20px] font-bold text-yang" data-ay-skip="1">
                {formatCoins(data.totals.credited_coins)}
              </div>
              <div className="text-[12px] text-ink-3">Credited to wallet</div>
            </Card>
            <Card className="p-3.5">
              <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Published posts</div>
              <div className="mt-1 text-[20px] font-bold text-yin-ink" data-ay-skip="1">
                {data.totals.published_posts}
              </div>
              <div className="text-[12px] text-ink-3">
                <span data-ay-skip="1">{data.totals.pending_posts}</span> pending ·{" "}
                <span data-ay-skip="1">{data.totals.failed_posts}</span> failed
              </div>
            </Card>
          </div>

          {!data.enabled && (
            <StatusNote>
              Platform-wide auto-publish distribution is currently paused by the administrator. Your items remain queued in the outbox.
            </StatusNote>
          )}

          {(data.stubbed.queue || data.stubbed.revenue) && (
            <StatusNote>
              Showing live outbox records with{" "}
              {data.stubbed.queue && data.stubbed.revenue
                ? "queue and revenue feeds"
                : data.stubbed.queue
                  ? "the queue feed"
                  : "the revenue ledger"}{" "}
              awaiting activation.
            </StatusNote>
          )}

          {!compact && data.items.length > 0 && (
            <SearchPill
              value={q}
              onChange={setQ}
              placeholder={`Search ${data.items.length} auto-published works…`}
              className="max-w-sm"
            />
          )}

          {filtered.length === 0 ? (
            <EmptyState
              title="No auto-published works yet"
              body={
                data.items.length === 0
                  ? "Publish an AI-generated track, film, animation, illustration, book, lyric video, or notebook and its distribution status and earnings will appear here."
                  : "No items match that filter."
              }
            />
          ) : (
            <div className="flex flex-col gap-3">
              {filtered.map((item) => (
                <ItemAutoPublishCard key={`${item.kind}:${item.item_id}`} item={item} />
              ))}
            </div>
          )}
        </>
      )}
    </div>
  );
}

/**
 * Admin-only (`manage_options`) auto-publish operations panel in Studio.tsx:
 *   - Kill switch toggle (`aq_autopublish_enabled`, default OFF)
 *   - Queue overview & recent jobs
 *   - Upcoming scheduled releases (#450)
 *   - Per-platform connection state (configured / not connected, secret names only)
 *   - Revenue import status
 */
export function AdminAutoPublishPanel() {
  const [data, setData] = useState<AutoPublishAdminResponse | null>(null);
  const [preflight, setPreflight] = useState<AutoPublishPreflightResponse | null>(null);
  const [preflightBusy, setPreflightBusy] = useState(false);
  const [loadedAtSec, setLoadedAtSec] = useState(0);
  const [err, setErr] = useState("");
  const [busy, setBusy] = useState(false);
  const [toggling, setToggling] = useState(false);

  const load = useCallback(async () => {
    setBusy(true);
    setErr("");
    try {
      const res = await AutoPublishApi.admin();
      setData(res);
      setLoadedAtSec(Math.floor(Date.now() / 1000));
    } catch {
      setErr("Could not load auto-publish admin overview. Verify you are signed in as an administrator.");
    } finally {
      setBusy(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const onRunPreflight = async () => {
    if (preflightBusy) return;
    setPreflightBusy(true);
    setErr("");
    try {
      const res = await AutoPublishApi.preflight();
      setPreflight(res);
    } catch {
      setErr("Could not run the live credential preflight. Verify you are signed in as an administrator.");
    } finally {
      setPreflightBusy(false);
    }
  };

  const onToggleKillSwitch = async () => {
    if (!data || toggling) return;
    const next = !data.enabled;
    setToggling(true);
    setErr("");
    try {
      await AutoPublishApi.toggle(next);
      await load();
    } catch {
      setErr("Could not update the auto-publish kill switch.");
    } finally {
      setToggling(false);
    }
  };

  const queueSummary = useMemo(
    () => summarizeAdminQueue(data?.queue.counts),
    [data?.queue.counts],
  );
  const scheduledItems = data?.scheduled ?? [];

  return (
    <div className="flex flex-col gap-5 text-start">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="text-lg font-bold text-ink">Auto-publish operations</h2>
          <p className="mt-0.5 text-[13px] text-ink-3">
            Monitor the distribution queue, scheduled releases, platform connections, kill switch, and external revenue imports.
          </p>
        </div>
        <Button variant="outline" size="sm" onClick={() => void load()} disabled={busy}>
          {busy ? "Refreshing…" : "Refresh"}
        </Button>
      </div>

      {err && <StatusNote error>{err}</StatusNote>}

      {data === null ? (
        <SkeletonGrid count={4} media={false} />
      ) : (
        <>
          {/* Kill switch */}
          <Card className="flex flex-wrap items-center justify-between gap-4 p-4">
            <div className="flex flex-col gap-1">
              <div className="flex flex-wrap items-center gap-2">
                <h3 className="text-[15px] font-bold text-ink">Distribution kill switch</h3>
                <Pill className={data.enabled ? "border-yin/50 bg-yin/15 text-yin-ink" : "border-yang/50 bg-yang/15 text-yang"}>
                  {data.enabled ? "Active (ON)" : "Paused (OFF)"}
                </Pill>
              </div>
              <p className="text-[13px] text-ink-3">
                Option <code className="text-[12px]" data-ay-skip="1">{data.kill_switch.option}</code> defaults OFF until enabled. Pausing halts all new job claims immediately.
              </p>
            </div>
            <Button
              variant={data.enabled ? "outline" : "primary"}
              onClick={() => void onToggleKillSwitch()}
              disabled={toggling}
            >
              {toggling
                ? "Updating…"
                : data.enabled
                  ? "Pause auto-publish"
                  : "Enable auto-publish"}
            </Button>
          </Card>

          {/* Queue & Outbox overview */}
          <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10rem),1fr))] gap-3">
            <Card className="p-3.5">
              <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Outbox pending</div>
              <div className="mt-1 text-[20px] font-bold text-ink" data-ay-skip="1">{data.outbox.pending}</div>
              <div className="text-[12px] text-ink-3">
                <span data-ay-skip="1">{data.outbox.total}</span> total ·{" "}
                <span data-ay-skip="1">{data.outbox.unpublished}</span> unpublished
              </div>
            </Card>
            <Card className="p-3.5">
              <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Queue active</div>
              <div className="mt-1 text-[20px] font-bold text-yang" data-ay-skip="1">{queueSummary.active}</div>
              <div className="text-[12px] text-ink-3">Queued, running, retry</div>
            </Card>
            <Card className="p-3.5">
              <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Published jobs</div>
              <div className="mt-1 text-[20px] font-bold text-yin-ink" data-ay-skip="1">{queueSummary.published}</div>
              <div className="text-[12px] text-ink-3">
                <span data-ay-skip="1">{queueSummary.failed}</span> failed/dead
              </div>
            </Card>
            <Card className="p-3.5">
              <div className="text-[11.5px] font-semibold uppercase tracking-wide text-ink-3">Revenue credited</div>
              <div className="mt-1 text-[20px] font-bold text-yang" data-ay-skip="1">
                {formatCoins(data.revenue.credited_coins)}
              </div>
              <div className="text-[12px] text-ink-3">
                <span data-ay-skip="1">{data.revenue.rows}</span> rows ·{" "}
                <span data-ay-skip="1">{data.revenue.last_period || "no imports yet"}</span>
              </div>
            </Card>
          </div>

          {(data.stubbed.queue || data.stubbed.revenue) && (
            <StatusNote>
              Stubbed tables active:{" "}
              {[
                data.stubbed.queue ? "aq_autopublish_jobs (#354)" : "",
                data.stubbed.revenue ? "aq_external_revenue (#356)" : "",
              ]
                .filter(Boolean)
                .join(", ")}
              . Counts will populate automatically once those migrations land.
            </StatusNote>
          )}

          {/* Upcoming scheduled releases (#450) */}
          {scheduledItems.length > 0 && (
            <Card className="flex flex-col gap-2.5 p-4">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-[15px] font-bold text-ink">Upcoming scheduled releases</h3>
                <Pill className="border-yin/40 bg-yin/10 text-yin-ink" data-ay-skip="1">
                  {scheduledItems.length}
                </Pill>
              </div>
              <div className="flex flex-col gap-2">
                {scheduledItems.map((s) => {
                  const link = safeExternalUrl(s.public_url);
                  return (
                    <div
                      key={`${s.kind}:${s.item_id}`}
                      className="flex flex-wrap items-center justify-between gap-2 rounded-field border border-line bg-veil/[0.02] px-3 py-2 text-[13px]"
                    >
                      <div className="flex flex-wrap items-center gap-2">
                        <Pill>{kindDisplayName(s.kind)}</Pill>
                        <span className="text-[12px] text-ink-3" data-ay-skip="1">#{s.item_id}</span>
                        <span className="font-semibold text-ink" data-ay-skip="1">
                          {link ? (
                            <a href={link} className="hover:text-yang hover:underline">
                              {s.title}
                            </a>
                          ) : (
                            s.title
                          )}
                        </span>
                      </div>
                      <span className="text-[12px] font-medium text-yin-ink" data-ay-skip="1">
                        {s.publish_at_ts ? fmtDate(s.publish_at_ts) : s.publish_at}
                      </span>
                    </div>
                  );
                })}
              </div>
            </Card>
          )}

          {/* Platform connections (names only — never values) */}
          <Card className="flex flex-col gap-3 p-4">
            <div>
              <h3 className="text-[15px] font-bold text-ink">Platform connections</h3>
              <p className="mt-0.5 text-[12.5px] text-ink-3">
                Official ArtaQuest channels only. “Configured” means the vault slots are non-empty. Run the live preflight to confirm each token, account, and publish limit.
              </p>
            </div>
            <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,15rem),1fr))] gap-2.5">
              {data.platforms.map((p) => (
                <div
                  key={p.platform}
                  className="flex flex-col gap-1.5 rounded-field border border-line bg-veil/[0.02] p-3"
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-semibold text-ink">{platformDisplayName(p.platform)}</span>
                    <span
                      className={cx(
                        "rounded-full border px-2 py-0.5 text-[11px] font-medium",
                        p.configured
                          ? "border-yin/50 bg-yin/15 text-yin-ink"
                          : "border-line bg-veil/[0.05] text-ink-3",
                      )}
                    >
                      {p.configured ? "Configured" : "Not connected"}
                    </span>
                  </div>
                  <div className="flex flex-wrap gap-1">
                    {p.required_secrets.map((secName) => {
                      const isMissing = p.missing_secrets.includes(secName);
                      return (
                        <code
                          key={secName}
                          data-ay-skip="1"
                          className={cx(
                            "rounded px-1.5 py-0.5 text-[10.5px]",
                            isMissing ? "bg-yang/10 text-yang" : "bg-veil/[0.06] text-ink-3",
                          )}
                        >
                          {secName}
                        </code>
                      );
                    })}
                  </div>
                </div>
              ))}
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <Button variant="outline" size="sm" onClick={() => void onRunPreflight()} disabled={preflightBusy}>
                {preflightBusy ? "Checking tokens…" : "Run live preflight"}
              </Button>
              <span className="text-[12px] text-ink-3">
                Read-only identity checks. Nothing is posted.
              </span>
            </div>
            {preflight && (
              <div className="flex flex-col gap-2">
                <p className="text-[12.5px] text-ink-3">
                  Kill switch{" "}
                  <strong className="text-ink">{preflight.global.kill_switch.enabled ? "ON" : "OFF"}</strong>
                  {" · "}
                  {preflight.summary.ready} ready, {preflight.summary.broken} broken, {preflight.summary.needs_owner_oauth} need owner OAuth.
                  Uploads {preflight.global.uploads.aq_releases_writable ? "writable" : "not writable"}.
                </p>
                <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,16rem),1fr))] gap-2.5">
                  {preflight.platforms.map((p) => (
                    <div key={`pf-${p.platform}`} className="flex flex-col gap-1 rounded-field border border-line bg-veil/[0.02] p-3">
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-semibold text-ink">{platformDisplayName(p.platform)}</span>
                        <span
                          className={cx(
                            "rounded-full border px-2 py-0.5 text-[11px] font-medium",
                            p.status === "ready"
                              ? "border-yin/50 bg-yin/15 text-yin-ink"
                              : p.status === "needs_owner_oauth"
                                ? "border-yang/40 bg-yang/10 text-yang"
                                : "border-yang bg-yang/20 text-yang",
                          )}
                        >
                          {p.status === "ready" ? "Ready" : p.status === "needs_owner_oauth" ? "Needs OAuth" : "Broken"}
                        </span>
                      </div>
                      {p.account ? (
                        <span className="text-[12px] text-ink-2" data-ay-skip="1">
                          {p.account}
                          {p.account_id ? ` · ${p.account_id}` : ""}
                        </span>
                      ) : null}
                      {p.limits.length > 0 && (
                        <ul className="list-disc ps-4 text-[11.5px] text-ink-3">
                          {p.limits.map((lim) => (
                            <li key={lim}>{lim}</li>
                          ))}
                        </ul>
                      )}
                      {p.error ? (
                        <span className="text-[11.5px] text-yang" data-ay-skip="1">{p.error}</span>
                      ) : p.detail ? (
                        <span className="text-[11.5px] text-ink-3">{p.detail}</span>
                      ) : null}
                    </div>
                  ))}
                </div>
              </div>
            )}
          </Card>

          {/* Revenue import status */}
          <Card className="flex flex-col gap-2.5 p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h3 className="text-[15px] font-bold text-ink">Revenue import status</h3>
              <span className="text-[12px] text-ink-3">
                Last import: <span data-ay-skip="1">{fmtDate(data.revenue.last_import_at)}</span>
              </span>
            </div>
            <div className="flex flex-wrap gap-4 text-[13px] text-ink-2">
              <span>
                Net coins: <strong className="text-ink" data-ay-skip="1">{formatCoins(data.revenue.total_net_coins)}</strong>
              </span>
              <span>
                Creator share: <strong className="text-yang" data-ay-skip="1">{formatCoins(data.revenue.credited_coins)}</strong>
              </span>
              <span>
                Foundation share: <strong className="text-ink" data-ay-skip="1">{formatCoins(data.revenue.foundation_coins)}</strong>
              </span>
            </div>
            {data.revenue.by_platform.length > 0 && (
              <div className="flex flex-wrap gap-2 pt-1">
                {data.revenue.by_platform.map((bp) => (
                  <span
                    key={bp.platform}
                    className="rounded-full border border-line bg-veil/[0.03] px-2.5 py-1 text-[12px] text-ink-2"
                  >
                    {platformDisplayName(bp.platform)}:{" "}
                    <strong className="text-yang" data-ay-skip="1">{formatCoins(bp.credited_coins)}</strong>{" "}
                    (<span data-ay-skip="1">{bp.rows}</span>)
                  </span>
                ))}
              </div>
            )}
          </Card>

          {/* Recent queue jobs */}
          {data.queue.recent.length > 0 && (
            <Card className="flex flex-col gap-2.5 p-4">
              <h3 className="text-[15px] font-bold text-ink">Recent distribution jobs</h3>
              <div className="overflow-x-auto">
                <table className="w-full border-collapse text-start text-[12.5px]">
                  <thead>
                    <tr className="border-b border-line text-ink-3">
                      <th className="py-1.5 pe-3 text-start font-semibold">Work</th>
                      <th className="py-1.5 pe-3 text-start font-semibold">Platform</th>
                      <th className="py-1.5 pe-3 text-start font-semibold">Status</th>
                      <th className="py-1.5 pe-3 text-start font-semibold">Attempts</th>
                      <th className="py-1.5 text-start font-semibold">Result</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.queue.recent.map((job) => {
                      const liveUrl = safeExternalUrl(job.url);
                      const normalized = normalizeAutoPublishStatus(job.status);
                      const futureNext =
                        normalized === "pending" &&
                        typeof job.next_attempt_at === "number" &&
                        loadedAtSec > 0 &&
                        job.next_attempt_at > loadedAtSec + 60;
                      return (
                        <tr key={job.id} className="border-b border-line/50 last:border-b-0">
                          <td className="py-2 pe-3 font-medium text-ink" data-ay-skip="1">
                            {kindDisplayName(job.kind)} #{job.item_id}
                          </td>
                          <td className="py-2 pe-3 text-ink-2">{platformDisplayName(job.platform)}</td>
                          <td className="py-2 pe-3">
                            <span
                              className={cx(
                                "rounded-full border px-2 py-0.5 text-[11px]",
                                STATUS_BADGE_CLS[normalized],
                              )}
                            >
                              {AUTOPUBLISH_STATUS_LABELS[normalized]}
                            </span>
                          </td>
                          <td className="py-2 pe-3 text-ink-3" data-ay-skip="1">{job.attempts}</td>
                          <td className="py-2 text-ink-3">
                            {liveUrl ? (
                              <a
                                href={liveUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="font-medium text-yin-ink hover:underline"
                              >
                                Live link <span aria-hidden="true" className="inline-block rtl:-scale-x-100">↗</span>
                              </a>
                            ) : job.error ? (
                              <span data-ay-skip="1">{job.error}</span>
                            ) : futureNext && job.next_attempt_at ? (
                              <span>
                                Scheduled <span data-ay-skip="1">{fmtDate(job.next_attempt_at)}</span>
                              </span>
                            ) : (
                              <span>—</span>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
        </>
      )}
    </div>
  );
}
