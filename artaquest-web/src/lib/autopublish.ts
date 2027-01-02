/**
 * Auto-publish status & earnings types and pure UI helpers (#357, #450).
 *
 * Shared by Creator Studio pages (`Studio.tsx`, `Film.tsx`, `Illustration.tsx`,
 * `NotebookStudio.tsx`, `LyricVideoStudio.tsx`, `Library.tsx`) and the Admin
 * auto-publish overview panel. Pure functions here are unit-tested directly
 * under Node (`autopublish.test.ts`).
 */

export type AutoPublishPlatformStatus =
  | "pending"
  | "published"
  | "failed"
  | "not_connected"
  | "skipped";

export type AutoPublishPlatformEntry = {
  platform: string;
  status: AutoPublishPlatformStatus;
  raw_status?: string;
  url: string;
  external_post_id?: string;
  attempts?: number;
  updated_at?: number;
  next_attempt_at?: number;
  error?: string;
};

export type AutoPublishItemEarnings = {
  credited_coins: number;
  net_coins: number;
  entries: number;
  tier: string;
  tier_share: number;
  by_platform?: Record<string, number>;
};

export type AutoPublishItem = {
  kind: string;
  item_id: number;
  studio: string;
  title: string;
  public_url: string;
  outbox_status: string;
  publish_at?: string | null;
  created: number;
  updated: number;
  platforms: AutoPublishPlatformEntry[];
  earnings: AutoPublishItemEarnings;
};

export type AutoPublishScheduledItem = {
  kind: string;
  item_id: number;
  title: string;
  publish_at: string;
  publish_at_ts: number;
  public_url: string;
};

export type AutoPublishMineResponse = {
  ok: boolean;
  tier: string;
  tier_share: number;
  enabled: boolean;
  totals: {
    items: number;
    published_posts: number;
    pending_posts: number;
    failed_posts: number;
    credited_coins: number;
    net_coins: number;
  };
  items: AutoPublishItem[];
  stubbed: {
    outbox: boolean;
    queue: boolean;
    revenue: boolean;
  };
};

export type AutoPublishPlatformConnection = {
  platform: string;
  configured: boolean;
  status: "configured" | "not_connected";
  required_secrets: string[];
  missing_secrets: string[];
};

export type AutoPublishAdminJob = {
  id: number;
  kind: string;
  item_id: number;
  platform: string;
  status: AutoPublishPlatformStatus;
  raw_status: string;
  url: string;
  attempts: number;
  error: string;
  updated_at: number;
  next_attempt_at?: number;
};

export type AutoPublishAdminResponse = {
  ok: boolean;
  enabled: boolean;
  kill_switch: {
    option: string;
    enabled: boolean;
    paused: boolean;
  };
  outbox: {
    total: number;
    pending: number;
    unpublished: number;
  };
  queue: {
    available: boolean;
    total: number;
    counts: Record<string, number>;
    recent: AutoPublishAdminJob[];
  };
  scheduled?: AutoPublishScheduledItem[];
  platforms: AutoPublishPlatformConnection[];
  revenue: {
    available: boolean;
    rows: number;
    total_net_coins: number;
    credited_coins: number;
    foundation_coins: number;
    last_import_at: number;
    last_period: string;
    by_platform: Array<{
      platform: string;
      rows: number;
      credited_coins: number;
    }>;
  };
  stubbed: {
    outbox: boolean;
    queue: boolean;
    revenue: boolean;
  };
};

export type AutoPublishToggleResponse = {
  ok: boolean;
  option: string;
  enabled: boolean;
  paused: boolean;
};

export type AutoPublishPreflightPlatform = {
  platform: string;
  configured: boolean;
  status: "ready" | "broken" | "needs_owner_oauth" | string;
  required_secrets: string[];
  missing_secrets: string[];
  account: string;
  account_id: string;
  scopes: string[];
  limits: string[];
  expires_at: number;
  detail: string;
  error: string;
};

export type AutoPublishPreflightResponse = {
  ok: boolean;
  published: boolean;
  global: {
    kill_switch: { option: string; enabled: boolean; paused: boolean };
    cron: { hook: string; next_scheduled: number; last_ok: number; last_err: string; last_run: number };
    uploads: { aq_releases_writable: boolean };
    distrokid: {
      available: boolean;
      pending: number;
      oldest_pending_age: number;
      last_claimed_at: number;
      worker_configured: boolean;
    };
    site: { channel: string; status: string; detail: string };
  };
  platforms: AutoPublishPreflightPlatform[];
  summary: { ready: number; broken: number; needs_owner_oauth: number; total: number };
};

export const AUTOPUBLISH_STATUS_LABELS: Record<AutoPublishPlatformStatus, string> = {
  pending: "Pending",
  published: "Published",
  failed: "Failed",
  not_connected: "Not connected",
  skipped: "Skipped",
};

export const AUTOPUBLISH_PLATFORM_LABELS: Record<string, string> = {
  youtube: "YouTube",
  shorts: "YouTube Shorts",
  instagram: "Instagram",
  facebook: "Facebook",
  x: "X",
  bsky: "Bluesky",
  tiktok: "TikTok",
  soundcloud: "SoundCloud",
  linkedin: "LinkedIn",
  threads: "Threads",
};

export const AUTOPUBLISH_KIND_LABELS: Record<string, string> = {
  track: "Track",
  film: "Film",
  animation: "Animation",
  illustration: "Illustration",
  book: "Book",
  notebook: "Notebook",
  lyric_video: "Lyric Video",
  discussion: "Discussion",
};

/** Normalize any raw backend/queue status string to one of the 5 canonical UI statuses. */
export function normalizeAutoPublishStatus(raw: string | null | undefined): AutoPublishPlatformStatus {
  const s = String(raw ?? "").trim().toLowerCase();
  switch (s) {
    case "published":
      return "published";
    case "failed":
    case "dead":
    case "error":
      return "failed";
    case "not_connected":
    case "unconfigured":
      return "not_connected";
    case "skipped":
    case "unpublished":
    case "local_export_required":
      return "skipped";
    case "queued":
    case "running":
    case "retry":
    case "pending":
    default:
      return "pending";
  }
}

/** Human-readable platform display name. */
export function platformDisplayName(platform: string): string {
  const key = platform.trim().toLowerCase();
  return AUTOPUBLISH_PLATFORM_LABELS[key] || (key ? key.charAt(0).toUpperCase() + key.slice(1) : "Platform");
}

/** Human-readable content kind label. */
export function kindDisplayName(kind: string): string {
  const key = kind.trim().toLowerCase();
  return AUTOPUBLISH_KIND_LABELS[key] || (key ? key.charAt(0).toUpperCase() + key.slice(1) : "Work");
}

/** Format a tier revenue share ratio (0..1) as a whole percentage string, e.g. 0.7 -> "70%". */
export function formatTierSharePct(share: number): string {
  if (!Number.isFinite(share)) return "0%";
  const clamped = Math.max(0, Math.min(1, share));
  return `${Math.round(clamped * 100)}%`;
}

/** Format an integer ArtaCoin total with the canonical ₳ prefix. */
export function formatCoins(coins: number): string {
  const n = Number.isFinite(coins) ? Math.max(0, Math.trunc(coins)) : 0;
  return `₳${n.toLocaleString("en")}`;
}

/** Allow only http(s) URLs for external platform links; reject javascript:/data:/malformed URLs. */
export function safeExternalUrl(url: string | null | undefined): string | null {
  const u = String(url ?? "").trim();
  if (!u) return null;
  try {
    const parsed = new URL(u);
    if (parsed.protocol !== "https:" && parsed.protocol !== "http:") return null;
    return parsed.toString();
  } catch {
    return null;
  }
}

/** Summarize platform statuses for one auto-published item. */
export function summarizeItemStatuses(platforms: readonly AutoPublishPlatformEntry[]): {
  published: number;
  pending: number;
  failed: number;
  not_connected: number;
  skipped: number;
  total: number;
} {
  const out = {
    published: 0,
    pending: 0,
    failed: 0,
    not_connected: 0,
    skipped: 0,
    total: platforms.length,
  };
  for (const p of platforms) {
    const st = normalizeAutoPublishStatus(p.status);
    out[st] += 1;
  }
  return out;
}

/** Roll up raw queue status counts for the Admin overview header cards. */
export function summarizeAdminQueue(counts: Record<string, number> | null | undefined): {
  active: number;
  published: number;
  failed: number;
  skippedOrDisconnected: number;
  total: number;
} {
  const c = counts ?? {};
  const n = (k: string) => (Number.isFinite(c[k]) ? Math.max(0, Math.trunc(c[k])) : 0);
  const active = n("queued") + n("running") + n("retry");
  const published = n("published");
  const failed = n("failed") + n("dead");
  const skippedOrDisconnected = n("not_connected") + n("skipped");
  return {
    active,
    published,
    failed,
    skippedOrDisconnected,
    total: active + published + failed + skippedOrDisconnected,
  };
}

/** Filter creator auto-publish items by search needle and optional content kind. */
export function filterAutoPublishItems(
  items: readonly AutoPublishItem[],
  query: string,
  kind?: string,
): AutoPublishItem[] {
  const needle = query.trim().toLowerCase();
  const wantKind = (kind ?? "").trim().toLowerCase();
  return items.filter((it) => {
    if (wantKind && it.kind.toLowerCase() !== wantKind) return false;
    if (!needle) return true;
    if (it.title.toLowerCase().includes(needle)) return true;
    if (it.kind.toLowerCase().includes(needle)) return true;
    if (kindDisplayName(it.kind).toLowerCase().includes(needle)) return true;
    return it.platforms.some(
      (p) =>
        p.platform.toLowerCase().includes(needle) ||
        platformDisplayName(p.platform).toLowerCase().includes(needle) ||
        normalizeAutoPublishStatus(p.status).includes(needle),
    );
  });
}
