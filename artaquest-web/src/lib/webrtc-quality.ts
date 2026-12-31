/**
 * Pure, DOM-free WebRTC connection quality, ICE normalization, restart coalescing,
 * and tab-sleep detection helpers for 1:1 and mesh calls (#584).
 *
 * Kept zero-import so Node's native test runner (`node --test`) can verify ICE fallback
 * ordering, non-PII candidate-path classification, restart storm suppression, and sleep
 * gap recovery without browser globals. Re-exported from `lib/webrtc.ts`.
 */

export type IcePathType = "direct" | "relay" | "unknown";

export type StatsReportLike = {
  forEach(callback: (report: unknown) => void): void;
};

export type RestartGate = {
  cooldownMs: number;
  maxConsecutive: number;
  lastRestartAt: number;
  consecutive: number;
  totalRestarts: number;
};

/** Default threshold (ms) above which a stats tick gap indicates tab sleep or device suspend. */
export const STATS_SLEEP_GAP_MS = 15_000;

/** Default maximum consecutive ICE restarts before waiting for a network/visibility event or connect. */
export const MAX_CONSECUTIVE_RESTARTS = 4;

/**
 * Rank ICE server URLs so UDP is tried before TCP, and TLS/443 (`turns:`) is last resort
 * (avoids TCP head-of-line latency on healthy networks while preserving carrier-NAT traversal).
 */
export function rankIceUrl(url: string): number {
  if (/^turns:/i.test(url)) return 2;
  if (/transport=tcp/i.test(url)) return 1;
  return 0;
}

/**
 * Validate and normalize an ICE server list handed out by `GET rooms/ice`.
 * - Filters malformed entries.
 * - Sorts multi-URL entries by transport preference (UDP -> TCP -> TURNS).
 * - Preserves `fallbackStun` when the server list contains no `stun:` URL so direct P2P
 *   never breaks if a TURN relay is slow or unreachable.
 */
export function normalizeIceServers(
  list: unknown,
  fallbackStun: RTCIceServer[],
): RTCIceServer[] | null {
  if (!Array.isArray(list)) return null;
  const ok = list.filter(
    (x): x is RTCIceServer =>
      !!x
      && typeof x === "object"
      && (typeof (x as RTCIceServer).urls === "string" || Array.isArray((x as RTCIceServer).urls)),
  );
  if (!ok.length) return null;

  const normalized = ok.map((x) => {
    if (!Array.isArray(x.urls)) return { ...x, urls: x.urls.trim() };
    const seen = new Set<string>();
    const urls: string[] = [];
    for (const raw of x.urls) {
      if (typeof raw !== "string") continue;
      const u = raw.trim();
      if (u && !seen.has(u)) {
        seen.add(u);
        urls.push(u);
      }
    }
    urls.sort((a, b) => rankIceUrl(a) - rankIceUrl(b));
    return { ...x, urls };
  }).filter((x) => (Array.isArray(x.urls) ? x.urls.length > 0 : String(x.urls).trim().length > 0));

  if (!normalized.length) return null;

  const hasStun = normalized.some((s) =>
    ([] as string[]).concat(s.urls as string | string[]).some((u) => /^stun:/i.test(u)),
  );
  return hasStun ? normalized : [...fallbackStun, ...normalized];
}

/**
 * Classify the active nominated ICE candidate pair as `"direct"`, `"relay"`, or `"unknown"`.
 * Strictly non-PII: inspects only `candidateType` (`host`/`srflx`/`prflx` vs `relay`),
 * never reads or returns IP addresses, ports, or hostnames.
 */
export function detectIcePathType(stats: StatsReportLike | null | undefined): IcePathType {
  if (!stats || typeof stats.forEach !== "function") return "unknown";
  const candidates = new Map<string, string>();
  let localId = "";
  let remoteId = "";

  stats.forEach((raw) => {
    if (!raw || typeof raw !== "object") return;
    const r = raw as Record<string, unknown>;
    const type = String(r.type || "");
    if (type === "local-candidate" || type === "remote-candidate") {
      const id = typeof r.id === "string" ? r.id : "";
      const ctype = typeof r.candidateType === "string" ? r.candidateType.toLowerCase() : "";
      if (id && ctype) candidates.set(id, ctype);
    } else if (type === "candidate-pair" && (r.nominated === true || r.state === "succeeded")) {
      if (!localId || r.nominated === true) {
        if (typeof r.localCandidateId === "string") localId = r.localCandidateId;
        if (typeof r.remoteCandidateId === "string") remoteId = r.remoteCandidateId;
      }
    }
  });

  const lt = localId ? candidates.get(localId) : undefined;
  const rt = remoteId ? candidates.get(remoteId) : undefined;
  if (!lt && !rt) return "unknown";
  if (lt === "relay" || rt === "relay") return "relay";
  return "direct";
}

/** Create a restart coalescing gate that prevents ICE restart storms during network flaps. */
export function createRestartGate(
  cooldownMs: number,
  maxConsecutive = MAX_CONSECUTIVE_RESTARTS,
): RestartGate {
  return {
    cooldownMs: Math.max(0, cooldownMs),
    maxConsecutive: Math.max(1, maxConsecutive),
    lastRestartAt: 0,
    consecutive: 0,
    totalRestarts: 0,
  };
}

/** True when a new ICE restart is allowed right now (outside cooldown and below consecutive cap). */
export function canTriggerRestart(gate: RestartGate, nowMs: number, bypassCap = false): boolean {
  if (!Number.isFinite(nowMs) || nowMs < 0) return false;
  if (gate.lastRestartAt > 0 && nowMs - gate.lastRestartAt < gate.cooldownMs) return false;
  if (!bypassCap && gate.consecutive >= gate.maxConsecutive) return false;
  return true;
}

/** Record an ICE restart trigger, advancing cooldown and counters. */
export function recordRestart(gate: RestartGate, nowMs: number): RestartGate {
  return {
    ...gate,
    lastRestartAt: nowMs,
    consecutive: gate.consecutive + 1,
    totalRestarts: gate.totalRestarts + 1,
  };
}

/** Reset consecutive restart count once the peer connection reaches `"connected"`. */
export function resetRestartGate(gate: RestartGate): RestartGate {
  return { ...gate, consecutive: 0 };
}

/**
 * True when the elapsed wall-clock time between two `getStats()` samples indicates the tab
 * slept or was heavily throttled in the background, so delta counters must be reset rather
 * than treated as a 2-second bitrate/loss spike.
 */
export function shouldResetStatsAfterSleep(
  prevAtMs: number,
  nowMs: number,
  thresholdMs = STATS_SLEEP_GAP_MS,
): boolean {
  if (!Number.isFinite(prevAtMs) || !Number.isFinite(nowMs) || prevAtMs <= 0) return false;
  return nowMs - prevAtMs >= thresholdMs;
}
