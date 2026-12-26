/**
 * Pure status helpers and URL sanitization for the DistroKid music auto-publish target (#378).
 */

export type DistroKidJobStatus =
  | "pending"
  | "processing"
  | "needs_verification"
  | "published"
  | "failed"
  | "unpublished";

export type DistroKidStatusTone = "neutral" | "info" | "warn" | "success" | "danger";

export type DistroKidStatusMeta = {
  status: DistroKidJobStatus;
  label: string;
  description: string;
  tone: DistroKidStatusTone;
  retryable: boolean;
  actionLabel: string;
};

export type DistroKidCounts = Record<DistroKidJobStatus, number>;

const ALLOWED_HOSTS = new Set([
  "distrokid.com",
  "www.distrokid.com",
  "hyperfollow.com",
  "www.hyperfollow.com",
]);

const STATUS_TABLE: Record<DistroKidJobStatus, DistroKidStatusMeta> = {
  pending: {
    status: "pending",
    label: "Queued",
    description: "Waiting for the DistroKid worker to pick up this release.",
    tone: "neutral",
    retryable: false,
    actionLabel: "",
  },
  processing: {
    status: "processing",
    label: "Submitting…",
    description: "The browser worker is uploading audio, cover art, and release credits to DistroKid.",
    tone: "info",
    retryable: false,
    actionLabel: "",
  },
  needs_verification: {
    status: "needs_verification",
    label: "Needs 2FA",
    description: "Paused for DistroKid two-factor or email verification. Complete verification, then resume.",
    tone: "warn",
    retryable: true,
    actionLabel: "Resume after 2FA",
  },
  published: {
    status: "published",
    label: "Submitted",
    description: "Submitted to DistroKid for streaming distribution (Spotify and partner stores).",
    tone: "success",
    retryable: false,
    actionLabel: "",
  },
  failed: {
    status: "failed",
    label: "Failed",
    description: "Submission failed. Review the error note and retry when ready.",
    tone: "danger",
    retryable: true,
    actionLabel: "Retry submission",
  },
  unpublished: {
    status: "unpublished",
    label: "Unpublished",
    description: "Skipped because the track is no longer published on ArtaQuest.",
    tone: "neutral",
    retryable: false,
    actionLabel: "",
  },
};

export function getDistroKidStatusMeta(status: string): DistroKidStatusMeta {
  const key = (status || "").toLowerCase() as DistroKidJobStatus;
  return STATUS_TABLE[key] ?? STATUS_TABLE.pending;
}

export function canRetryDistroKidJob(status: string): boolean {
  return getDistroKidStatusMeta(status).retryable;
}

/**
 * Only allow https:// links on DistroKid or HyperFollow hosts so untrusted worker callbacks
 * can never inject javascript: or phishing URLs into Studio/Admin UI.
 */
export function safeDistroKidHref(raw: string | null | undefined): string {
  const trimmed = (raw ?? "").trim();
  if (!trimmed) return "";
  try {
    const parsed = new URL(trimmed);
    if (parsed.protocol !== "https:") return "";
    if (!ALLOWED_HOSTS.has(parsed.hostname.toLowerCase())) return "";
    return parsed.toString();
  } catch {
    return "";
  }
}

export function formatDistroKidSummary(counts: Partial<DistroKidCounts> | null | undefined): Array<{
  key: DistroKidJobStatus;
  label: string;
  count: number;
  tone: DistroKidStatusTone;
}> {
  const order: DistroKidJobStatus[] = [
    "pending",
    "processing",
    "needs_verification",
    "published",
    "failed",
  ];
  return order.map((key) => ({
    key,
    label: STATUS_TABLE[key].label,
    count: Math.max(0, Number(counts?.[key] ?? 0) || 0),
    tone: STATUS_TABLE[key].tone,
  }));
}
