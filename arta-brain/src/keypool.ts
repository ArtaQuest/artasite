import { createHash } from "node:crypto";
import {
  chmodSync,
  closeSync,
  existsSync,
  fsyncSync,
  mkdirSync,
  openSync,
  readFileSync,
  renameSync,
  statSync,
  unlinkSync,
  writeSync,
} from "node:fs";
import { basename, dirname, join } from "node:path";

/** Raised when every configured Gemini API key is currently in cooldown. */
export class AllKeysExhaustedError extends Error {
  constructor(
    public readonly soonestAvailableMs: number,
    message = "All Gemini API keys are currently in cooldown",
  ) {
    super(message);
    this.name = "AllKeysExhaustedError";
  }
}

/** Non-reversible SHA-256 prefix for logs and monitoring — never exposes raw key material. */
export function keyFingerprint(apiKey: string): string {
  return createHash("sha256").update(apiKey, "utf8").digest("hex").slice(0, 12);
}

/**
 * Normalize one line from a key file or env value, matching `relay/keypool.py`:
 * strips whitespace, ignores comments/empty lines, extracts values from `GEMINI_API_KEY*=`
 * (or `KEY=` / `API_KEY=`), removes surrounding quotes, and rejects `REPLACE_ME`.
 */
export function normalizeKeyEntry(rawLine: string): string | null {
  let s = rawLine.trim();
  if (!s || s.startsWith("#")) return null;
  const eq = s.indexOf("=");
  if (eq !== -1) {
    const keyName = s.slice(0, eq).trim();
    const val = s.slice(eq + 1).trim();
    if (!keyName.startsWith("GEMINI_API_KEY") && keyName !== "KEY" && keyName !== "API_KEY") {
      return null;
    }
    s = val;
  }
  if (s.length >= 2 && ((s.startsWith('"') && s.endsWith('"')) || (s.startsWith("'") && s.endsWith("'")))) {
    s = s.slice(1, -1).trim();
  }
  if (!s || s.toUpperCase() === "REPLACE_ME") return null;
  return s;
}

/** Parse multiline key text, deduplicating while preserving order. */
export function parseKeyLines(rawText: string): string[] {
  const keys: string[] = [];
  for (const line of rawText.split(/\r?\n/)) {
    const normalized = normalizeKeyEntry(line);
    if (normalized !== null && !keys.includes(normalized)) {
      keys.push(normalized);
    }
  }
  return keys;
}

/**
 * Load Gemini API keys from `GEMINI_KEYS_FILE` (if set and readable; must be mode 0600 on POSIX)
 * and/or `GEMINI_API_KEY_1` … `GEMINI_API_KEY_5` (plus `GEMINI_API_KEY` fallback),
 * deduplicated in slot order. Never logs or prints raw key values.
 */
export function loadGeminiKeys(env: NodeJS.ProcessEnv = process.env): string[] {
  const keys: string[] = [];
  const add = (raw: string | undefined) => {
    if (!raw) return;
    const cleaned = normalizeKeyEntry(raw);
    if (cleaned !== null && !keys.includes(cleaned)) keys.push(cleaned);
  };

  const keysFile = (env.GEMINI_KEYS_FILE || "").trim();
  if (keysFile && existsSync(keysFile)) {
    if (process.platform !== "win32") {
      const mode = statSync(keysFile).mode & 0o777;
      if ((mode & 0o077) !== 0) {
        throw new Error(
          `GEMINI_KEYS_FILE must have 0600 permissions (no group/other access); found 0${mode.toString(8).padStart(3, "0")}`,
        );
      }
    }
    try {
      const content = readFileSync(keysFile, "utf8");
      for (const k of parseKeyLines(content)) {
        if (!keys.includes(k)) keys.push(k);
      }
    } catch {
      // Unreadable key file is treated as no keys from file; EngineDown reports missing keys.
    }
  }

  for (let i = 1; i <= 5; i++) {
    add(env[`GEMINI_API_KEY_${i}`]);
  }
  add(env.GEMINI_API_KEY);
  return keys;
}

/** Detect 429 / RESOURCE_EXHAUSTED quota errors across HTTP statuses, response bodies, and errors. */
export function isQuotaExhaustedError(status?: number, bodyText = "", err?: unknown): boolean {
  if (status === 429) return true;
  const errMsg = err instanceof Error ? `${err.name}: ${err.message}` : err ? String(err) : "";
  const combined = `${bodyText}\n${errMsg}`.toUpperCase();
  return combined.includes("429") || combined.includes("RESOURCE_EXHAUSTED") || combined.includes("QUOTA");
}

export type KeySlotStatus = {
  index: number;
  sha256_prefix: string;
  active: boolean;
  healthy: boolean;
  quarantine_remaining_s: number;
  consecutive_failures: number;
  total_429s: number;
  total_failures: number;
  last_error_code: string;
};

export type KeyPoolStatus = {
  pool_size: number;
  healthy_keys: number;
  active_key_index: number;
  keys: KeySlotStatus[];
};

export type KeyPoolOptions = {
  stateFile?: string;
  baseCooldownSec?: number;
  maxCooldownSec?: number;
  jitterSec?: number;
  /** Epoch milliseconds clock (injectable for tests). */
  clock?: () => number;
  /** Random float in [0, 1) (injectable for deterministic tests). */
  rng?: () => number;
};

type InternalSlot = {
  index: number;
  sha256Prefix: string;
  quarantinedUntilMs: number;
  consecutiveFailures: number;
  total429s: number;
  totalFailures: number;
  lastErrorCode: string;
  lastUsedMs: number | null;
};

type PersistedSlot = KeySlotStatus & { quarantined_until_ms?: number };
type PersistedState = {
  pool_size: number;
  healthy_keys: number;
  active_key_index: number;
  cursor: number;
  saved_at_ms: number;
  keys: PersistedSlot[];
};

const LOCK_STALE_MS = 10_000;
const LOCK_MAX_ATTEMPTS = 200;

/**
 * Advisory `O_EXCL` (`wx`) lockfile guard for concurrent `arta-brain` callers.
 * Note: because `arta-brain` uses an `O_EXCL` lockfile rather than POSIX `flock`,
 * do not point `GEMINI_KEYPOOL_STATE_FILE` at the same path used by `relay/keypool.py`.
 */
function withFileLock<T>(lockPath: string | null, fn: () => T): T {
  if (!lockPath) return fn();
  mkdirSync(dirname(lockPath), { recursive: true });
  let fd: number | null = null;
  for (let attempt = 0; attempt < LOCK_MAX_ATTEMPTS; attempt++) {
    try {
      fd = openSync(lockPath, "wx", 0o600);
      break;
    } catch (e) {
      const code = (e as NodeJS.ErrnoException).code;
      if (code !== "EEXIST") throw e;
      try {
        const st = statSync(lockPath);
        if (Date.now() - st.mtimeMs > LOCK_STALE_MS) {
          unlinkSync(lockPath);
          continue;
        }
      } catch {
        // Lock disappeared between EEXIST and stat; retry immediately.
      }
      // Brief pause (5ms) via Atomics.wait so the lock remains synchronous without busy-spinning.
      Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 5);
    }
  }
  if (fd === null) {
    throw new Error(`Timed out acquiring keypool lockfile after ${LOCK_MAX_ATTEMPTS} attempts: ${lockPath}`);
  }
  try {
    return fn();
  } finally {
    try { closeSync(fd); } catch { /* ignore */ }
    try { unlinkSync(lockPath); } catch { /* ignore */ }
  }
}

/**
 * Shared round-robin Gemini AI Studio key pool matching `relay/keypool.py`:
 * - round-robin cursor across configured keys;
 * - shared state file with atomic writes and `O_EXCL` lockfile so concurrent `arta-brain` callers coordinate
 *   (keep `GEMINI_KEYPOOL_STATE_FILE` separate from `relay/keypool.py`'s `flock`-locked state file);
 * - exponential backoff + jitter quarantine on 429 / RESOURCE_EXHAUSTED;
 * - never logs, prints, or persists raw API keys.
 */
export class GeminiKeyPool {
  private readonly slots: InternalSlot[];
  private readonly secrets: Map<number, string>;
  private cursor = 0;
  private activeIndex = 0;
  private readonly stateFile: string | null;
  private readonly lockFile: string | null;
  private readonly baseCooldownSec: number;
  private readonly maxCooldownSec: number;
  private readonly jitterSec: number;
  private readonly clock: () => number;
  private readonly rng: () => number;

  constructor(keys: string[], opts: KeyPoolOptions = {}) {
    const cleaned = keys
      .map((k) => normalizeKeyEntry(k))
      .filter((k): k is string => k !== null);
    const unique: string[] = [];
    for (const k of cleaned) {
      if (!unique.includes(k)) unique.push(k);
    }
    if (unique.length === 0) {
      throw new Error("GeminiKeyPool requires at least one non-placeholder API key");
    }

    this.secrets = new Map();
    this.slots = unique.map((key, index) => {
      this.secrets.set(index, key);
      return {
        index,
        sha256Prefix: keyFingerprint(key),
        quarantinedUntilMs: 0,
        consecutiveFailures: 0,
        total429s: 0,
        totalFailures: 0,
        lastErrorCode: "",
        lastUsedMs: null,
      };
    });

    this.baseCooldownSec = opts.baseCooldownSec ?? 30;
    this.maxCooldownSec = opts.maxCooldownSec ?? 300;
    this.jitterSec = opts.jitterSec ?? 5;
    this.clock = opts.clock ?? Date.now;
    this.rng = opts.rng ?? Math.random;

    const sf = (opts.stateFile ?? "").trim();
    this.stateFile = sf || null;
    this.lockFile = sf ? join(dirname(sf), `.${basename(sf)}.lock`) : null;

    if (this.stateFile) {
      withFileLock(this.lockFile, () => {
        const now = this.clock();
        this.syncFromDiskUnlocked(now);
        this.writeStateUnlocked(now);
      });
    }
  }

  get size(): number {
    return this.slots.length;
  }

  /** Replace every configured raw key in `text` with `[REDACTED]`. */
  redact(text: string): string {
    let out = text;
    for (const key of this.secrets.values()) {
      if (key && out.includes(key)) {
        out = out.split(key).join("[REDACTED]");
      }
    }
    return out;
  }

  /** Safe slot identifier for logs (1-based slot number + sha256 prefix). */
  slotLabel(index: number): string {
    const slot = this.slots[index];
    if (!slot) return `slot#${index + 1}`;
    return `slot#${index + 1}(${slot.sha256Prefix})`;
  }

  private validateIndex(index: number): void {
    if (!Number.isInteger(index) || index < 0 || index >= this.slots.length) {
      throw new RangeError(`Key slot index ${index} out of range (expected 0..${this.slots.length - 1})`);
    }
  }

  private isHealthy(slot: InternalSlot, now: number): boolean {
    return now >= slot.quarantinedUntilMs;
  }

  private toStatus(slot: InternalSlot, now: number): KeySlotStatus {
    const remainingSec = Math.max(0, Math.round(((slot.quarantinedUntilMs - now) / 1000) * 100) / 100);
    return {
      index: slot.index,
      sha256_prefix: slot.sha256Prefix,
      active: slot.index === this.activeIndex,
      healthy: this.isHealthy(slot, now),
      quarantine_remaining_s: remainingSec,
      consecutive_failures: slot.consecutiveFailures,
      total_429s: slot.total429s,
      total_failures: slot.totalFailures,
      last_error_code: slot.lastErrorCode,
    };
  }

  private syncFromDiskUnlocked(now: number): void {
    if (!this.stateFile || !existsSync(this.stateFile)) return;
    let parsed: unknown;
    try {
      parsed = JSON.parse(readFileSync(this.stateFile, "utf8"));
    } catch {
      return;
    }
    if (!parsed || typeof parsed !== "object") return;
    const data = parsed as Partial<PersistedState>;
    const total = this.slots.length;
    if (typeof data.cursor === "number" && Number.isInteger(data.cursor)) {
      this.cursor = ((data.cursor % total) + total) % total;
    }
    if (typeof data.active_key_index === "number" && Number.isInteger(data.active_key_index)) {
      this.activeIndex = ((data.active_key_index % total) + total) % total;
    }
    if (!Array.isArray(data.keys)) return;

    const byPrefix = new Map<string, PersistedSlot>();
    for (const item of data.keys) {
      if (item && typeof item === "object" && typeof item.sha256_prefix === "string") {
        byPrefix.set(item.sha256_prefix, item);
      }
    }

    const savedNow = typeof data.saved_at_ms === "number" ? data.saved_at_ms : null;
    for (const slot of this.slots) {
      const rec = byPrefix.get(slot.sha256Prefix);
      if (!rec) continue;
      if (typeof rec.quarantined_until_ms === "number") {
        slot.quarantinedUntilMs = rec.quarantined_until_ms > now ? rec.quarantined_until_ms : 0;
      } else if (typeof rec.quarantine_remaining_s === "number" && savedNow !== null) {
        const until = savedNow + rec.quarantine_remaining_s * 1000;
        slot.quarantinedUntilMs = until > now ? until : 0;
      } else {
        const remSec = Number(rec.quarantine_remaining_s || 0);
        slot.quarantinedUntilMs = remSec > 0 ? now + remSec * 1000 : 0;
      }
      slot.consecutiveFailures = Number(rec.consecutive_failures || 0);
      slot.total429s = Number(rec.total_429s || 0);
      slot.totalFailures = Number(rec.total_failures || 0);
      slot.lastErrorCode = String(rec.last_error_code || "");
    }
  }

  private writeStateUnlocked(now: number): void {
    if (!this.stateFile) return;
    const keysPayload: PersistedSlot[] = this.slots.map((s) => ({
      ...this.toStatus(s, now),
      quarantined_until_ms: s.quarantinedUntilMs,
    }));
    const healthyKeys = keysPayload.filter((k) => k.healthy).length;
    const payload: PersistedState = {
      pool_size: this.slots.length,
      healthy_keys: healthyKeys,
      active_key_index: this.activeIndex,
      cursor: this.cursor,
      saved_at_ms: now,
      keys: keysPayload,
    };

    const dir = dirname(this.stateFile);
    mkdirSync(dir, { recursive: true });
    const tmpPath = join(dir, `.${basename(this.stateFile)}.${process.pid}.${Math.random().toString(16).slice(2)}.tmp`);
    let fd: number | null = null;
    try {
      fd = openSync(tmpPath, "w", 0o600);
      writeSync(fd, JSON.stringify(payload, null, 2) + "\n", undefined, "utf8");
      fsyncSync(fd);
      closeSync(fd);
      fd = null;
      try {
        chmodSync(tmpPath, 0o600);
      } catch {
        // Ignore chmod errors on platforms without POSIX modes.
      }
      renameSync(tmpPath, this.stateFile);
    } catch (e) {
      if (fd !== null) {
        try { closeSync(fd); } catch { /* ignore */ }
      }
      try { unlinkSync(tmpPath); } catch { /* ignore */ }
      throw e;
    }
  }

  /** Select the next healthy key via round-robin, sharing cursor and cooldowns across callers. */
  acquireKey(preferredIndex?: number): { index: number; key: string; sha256Prefix: string } {
    return withFileLock(this.lockFile, () => {
      const now = this.clock();
      this.syncFromDiskUnlocked(now);
      const total = this.slots.length;
      const order: number[] = [];
      if (preferredIndex !== undefined && Number.isInteger(preferredIndex) && preferredIndex >= 0 && preferredIndex < total) {
        order.push(preferredIndex);
      }
      for (let offset = 0; offset < total; offset++) {
        const idx = (this.cursor + offset) % total;
        if (!order.includes(idx)) order.push(idx);
      }

      for (const idx of order) {
        const slot = this.slots[idx];
        if (this.isHealthy(slot, now)) {
          slot.lastUsedMs = now;
          this.activeIndex = idx;
          this.cursor = (idx + 1) % total;
          this.writeStateUnlocked(now);
          return { index: idx, key: this.secrets.get(idx)!, sha256Prefix: slot.sha256Prefix };
        }
      }

      const soonest = Math.min(...this.slots.map((s) => s.quarantinedUntilMs));
      throw new AllKeysExhaustedError(
        Math.max(now + 1000, soonest),
        `All ${total} Gemini API key(s) are currently in cooldown`,
      );
    });
  }

  /** Record a successful call on `index`, clearing its consecutive failure count and quarantine. */
  markSuccess(index: number): void {
    this.validateIndex(index);
    withFileLock(this.lockFile, () => {
      const now = this.clock();
      this.syncFromDiskUnlocked(now);
      const slot = this.slots[index];
      slot.consecutiveFailures = 0;
      slot.quarantinedUntilMs = 0;
      this.writeStateUnlocked(now);
    });
  }

  /** Quarantine `index` with exponential backoff + jitter (or an explicit `cooldownSec`). */
  quarantineKey(
    index: number,
    opts: { errorCode?: string; cooldownSec?: number } = {},
  ): number {
    this.validateIndex(index);
    return withFileLock(this.lockFile, () => {
      const now = this.clock();
      this.syncFromDiskUnlocked(now);
      const slot = this.slots[index];
      const errorCode = opts.errorCode ?? "429_RESOURCE_EXHAUSTED";
      slot.consecutiveFailures += 1;
      slot.totalFailures += 1;
      const upper = errorCode.toUpperCase();
      if (upper.includes("429") || upper.includes("RESOURCE_EXHAUSTED")) {
        slot.total429s += 1;
      }
      slot.lastErrorCode = errorCode.slice(0, 64);

      let delaySec: number;
      if (opts.cooldownSec !== undefined) {
        delaySec = Math.max(0.1, opts.cooldownSec);
      } else {
        const expDelay = this.baseCooldownSec * (2 ** Math.max(0, slot.consecutiveFailures - 1));
        const capped = Math.min(this.maxCooldownSec, expDelay);
        const jitter = this.jitterSec > 0 ? this.rng() * this.jitterSec : 0;
        delaySec = capped + jitter;
      }

      slot.quarantinedUntilMs = now + delaySec * 1000;
      if (this.activeIndex === index) {
        this.cursor = (index + 1) % this.slots.length;
      }
      this.writeStateUnlocked(now);
      return delaySec;
    });
  }

  /** Safe non-secret status summary containing only slot indices and sha256 prefixes. */
  statusSnapshot(): KeyPoolStatus {
    return withFileLock(this.lockFile, () => {
      const now = this.clock();
      this.syncFromDiskUnlocked(now);
      const keys = this.slots.map((s) => this.toStatus(s, now));
      return {
        pool_size: this.slots.length,
        healthy_keys: keys.filter((k) => k.healthy).length,
        active_key_index: this.activeIndex,
        keys,
      };
    });
  }
}
