import { createHash } from "node:crypto";
import {
  chmodSync,
  closeSync,
  mkdirSync,
  openSync,
  readFileSync,
  renameSync,
  statSync,
  unlinkSync,
  writeFileSync,
} from "node:fs";
import { dirname, join } from "node:path";

/**
 * Raised when every key in the pool is currently in cooldown and no healthy key is available.
 */
export class AllKeysExhaustedError extends Error {
  constructor(
    public readonly soonestUntil: number,
    message = "All Gemini API keys are currently in cooldown",
  ) {
    super(message);
    this.name = "AllKeysExhaustedError";
  }
}

/** Non-reversible sha256 prefix for logs and status JSON without exposing key material. */
export function keyFingerprint(apiKey: string): string {
  return createHash("sha256").update(apiKey, "utf8").digest("hex").slice(0, 12);
}

/**
 * Normalize one raw key line (from env or a keys file): strip comments, optional
 * `GEMINI_API_KEY*=` / `KEY=` / `API_KEY=` prefixes, surrounding quotes, and reject placeholders.
 */
export function normalizeKeyEntry(rawLine: string): string | null {
  let s = rawLine.trim();
  if (!s || s.startsWith("#")) return null;
  const eq = s.indexOf("=");
  if (eq !== -1) {
    const name = s.slice(0, eq).trim();
    const val = s.slice(eq + 1).trim();
    if (!name.startsWith("GEMINI_API_KEY") && name !== "KEY" && name !== "API_KEY") return null;
    s = val;
  }
  if (s.length >= 2 && ((s.startsWith('"') && s.endsWith('"')) || (s.startsWith("'") && s.endsWith("'")))) {
    s = s.slice(1, -1).trim();
  }
  if (!s || s.toUpperCase() === "REPLACE_ME") return null;
  return s;
}

/** Parse key lines, stripping optional GEMINI_API_KEY*= prefixes and deduplicating. */
export function parseKeyLines(rawText: string): string[] {
  const keys: string[] = [];
  for (const line of rawText.split(/\r?\n/)) {
    const cleaned = normalizeKeyEntry(line);
    if (cleaned !== null && !keys.includes(cleaned)) keys.push(cleaned);
  }
  return keys;
}

/** Detect 429 / RESOURCE_EXHAUSTED quota errors across HTTP statuses, payloads, and exceptions. */
export function isQuotaExhaustedError(err: unknown, status?: number, bodyText = ""): boolean {
  if (status === 429) return true;
  if (err && typeof err === "object") {
    const rec = err as Record<string, unknown>;
    const code = rec.status ?? rec.statusCode ?? rec.code;
    if (code === 429 || String(code) === "429") return true;
  }
  const errText = err instanceof Error ? `${err.name}: ${err.message}` : err ? String(err) : "";
  const combined = `${errText} ${bodyText}`.toUpperCase();
  return combined.includes("429") || combined.includes("RESOURCE_EXHAUSTED") || combined.includes("QUOTA");
}

export type KeySlotStatus = {
  index: number;
  sha256_prefix: string;
  active: boolean;
  healthy: boolean;
  quarantine_remaining_ms: number;
  quarantined_until_ms: number;
  consecutive_failures: number;
  total_429s: number;
  total_failures: number;
  last_error_code: string;
};

export type KeyPoolStatus = {
  pool_size: number;
  healthy_keys: number;
  active_key_index: number;
  cursor: number;
  saved_at_ms: number;
  keys: KeySlotStatus[];
};

export type KeyPoolOptions = {
  stateFile?: string;
  baseCooldownMs?: number;
  maxCooldownMs?: number;
  jitterMs?: number;
  clock?: () => number;
  rng?: () => number;
};

type InternalSlot = {
  index: number;
  sha256Prefix: string;
  quarantinedUntil: number;
  consecutiveFailures: number;
  total429s: number;
  totalFailures: number;
  lastErrorCode: string;
  lastUsedAt: number | null;
};

const LOCK_STALE_MS = 10_000;
const LOCK_WAIT_MS = 2_000;

function withFileLock<T>(lockPath: string | null, fn: () => T): T {
  if (!lockPath) return fn();
  mkdirSync(dirname(lockPath), { recursive: true });
  const deadline = Date.now() + LOCK_WAIT_MS;
  let fd: number | null = null;
  while (fd === null) {
    try {
      fd = openSync(lockPath, "wx", 0o600);
    } catch (e) {
      const code = (e as NodeJS.ErrnoException).code;
      if (code !== "EEXIST") throw e;
      try {
        const st = statSync(lockPath);
        if (Date.now() - st.mtimeMs > LOCK_STALE_MS) {
          try { unlinkSync(lockPath); } catch { /* raced */ }
          continue;
        }
      } catch {
        continue;
      }
      if (Date.now() >= deadline) {
        try { unlinkSync(lockPath); } catch { /* best effort */ }
        fd = openSync(lockPath, "wx", 0o600);
        break;
      }
      // Brief synchronous pause before retrying lock acquisition.
      const waitUntil = Date.now() + 10;
      while (Date.now() < waitUntil) { /* spin */ }
    }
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
 * - round-robin selection across configured keys;
 * - exponential backoff + jitter quarantine on 429 / RESOURCE_EXHAUSTED;
 * - optional atomic disk state file (mode 0600) so concurrent callers share cursor & cooldowns;
 * - never logs, serializes, or exposes raw API key strings.
 */
export class GeminiKeyPool {
  private readonly slots: InternalSlot[];
  private readonly secrets: Map<number, string>;
  private readonly stateFile: string | null;
  private readonly lockFile: string | null;
  private readonly baseCooldownMs: number;
  private readonly maxCooldownMs: number;
  private readonly jitterMs: number;
  private readonly clock: () => number;
  private readonly rng: () => number;
  private cursor = 0;
  private activeIndex = 0;

  constructor(keys: string[], opts: KeyPoolOptions = {}) {
    const sanitized: string[] = [];
    for (const raw of keys) {
      const cleaned = normalizeKeyEntry(raw);
      if (cleaned !== null && !sanitized.includes(cleaned)) sanitized.push(cleaned);
    }
    if (!sanitized.length) {
      throw new Error("Expected at least 1 non-placeholder Gemini API key, got 0");
    }

    this.clock = opts.clock ?? Date.now;
    this.rng = opts.rng ?? Math.random;
    this.baseCooldownMs = Math.max(100, opts.baseCooldownMs ?? 30_000);
    this.maxCooldownMs = Math.max(this.baseCooldownMs, opts.maxCooldownMs ?? 300_000);
    this.jitterMs = Math.max(0, opts.jitterMs ?? 5_000);

    this.secrets = new Map();
    this.slots = sanitized.map((key, index) => {
      this.secrets.set(index, key);
      return {
        index,
        sha256Prefix: keyFingerprint(key),
        quarantinedUntil: 0,
        consecutiveFailures: 0,
        total429s: 0,
        totalFailures: 0,
        lastErrorCode: "",
        lastUsedAt: null,
      };
    });

    const sf = (opts.stateFile ?? "").trim();
    this.stateFile = sf || null;
    this.lockFile = this.stateFile ? join(dirname(this.stateFile), `.${this.stateFile.split(/[\\/]/).pop()}.lock`) : null;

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

  /** Replace every raw API key in `text` with `[REDACTED]`. */
  redact(text: string): string {
    let out = text;
    for (const key of this.secrets.values()) {
      if (key && out.includes(key)) out = out.split(key).join("[REDACTED]");
    }
    return out;
  }

  /** Select the next healthy key via round-robin, sharing cursor and cooldowns across processes. */
  acquireKey(preferredIndex?: number): { index: number; key: string; fingerprint: string } {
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
        if (now >= slot.quarantinedUntil) {
          slot.lastUsedAt = now;
          this.activeIndex = idx;
          this.cursor = (idx + 1) % total;
          this.writeStateUnlocked(now);
          return { index: idx, key: this.secrets.get(idx)!, fingerprint: slot.sha256Prefix };
        }
      }
      const soonestUntil = Math.min(...this.slots.map((s) => s.quarantinedUntil));
      throw new AllKeysExhaustedError(soonestUntil, `All ${total} Gemini API key(s) are currently in cooldown`);
    });
  }

  markSuccess(index: number): void {
    this.validateIndex(index);
    withFileLock(this.lockFile, () => {
      const now = this.clock();
      this.syncFromDiskUnlocked(now);
      const slot = this.slots[index];
      slot.consecutiveFailures = 0;
      slot.quarantinedUntil = 0;
      this.writeStateUnlocked(now);
    });
  }

  /** Put a key into cooldown with exponential backoff + jitter and advance the round-robin cursor. */
  quarantineKey(index: number, opts: { errorCode?: string; cooldownMs?: number } = {}): number {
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

      let delayMs: number;
      if (opts.cooldownMs !== undefined && Number.isFinite(opts.cooldownMs)) {
        delayMs = Math.max(100, opts.cooldownMs);
      } else {
        const expDelay = this.baseCooldownMs * 2 ** Math.max(0, slot.consecutiveFailures - 1);
        const capped = Math.min(this.maxCooldownMs, expDelay);
        const jitter = this.jitterMs > 0 ? this.rng() * this.jitterMs : 0;
        delayMs = capped + jitter;
      }

      slot.quarantinedUntil = now + delayMs;
      if (this.activeIndex === index) {
        this.cursor = (index + 1) % this.slots.length;
      }
      this.writeStateUnlocked(now);
      return delayMs;
    });
  }

  /** Safe status snapshot containing only slot indices and sha256 prefixes — never raw keys. */
  statusSnapshot(): KeyPoolStatus {
    return withFileLock(this.lockFile, () => {
      const now = this.clock();
      this.syncFromDiskUnlocked(now);
      return this.buildStatusUnlocked(now);
    });
  }

  private validateIndex(index: number): void {
    if (!Number.isInteger(index) || index < 0 || index >= this.slots.length) {
      throw new RangeError(`Key slot index ${index} out of range (expected 0..${this.slots.length - 1})`);
    }
  }

  private buildStatusUnlocked(now: number): KeyPoolStatus {
    const keys: KeySlotStatus[] = this.slots.map((s) => {
      const remaining = Math.max(0, Math.round(s.quarantinedUntil - now));
      return {
        index: s.index,
        sha256_prefix: s.sha256Prefix,
        active: s.index === this.activeIndex,
        healthy: now >= s.quarantinedUntil,
        quarantine_remaining_ms: remaining,
        quarantined_until_ms: s.quarantinedUntil,
        consecutive_failures: s.consecutiveFailures,
        total_429s: s.total429s,
        total_failures: s.totalFailures,
        last_error_code: s.lastErrorCode,
      };
    });
    return {
      pool_size: this.slots.length,
      healthy_keys: keys.filter((k) => k.healthy).length,
      active_key_index: this.activeIndex,
      cursor: this.cursor,
      saved_at_ms: now,
      keys,
    };
  }

  private syncFromDiskUnlocked(now: number): void {
    if (!this.stateFile) return;
    let data: Record<string, unknown>;
    try {
      data = JSON.parse(readFileSync(this.stateFile, "utf8")) as Record<string, unknown>;
    } catch {
      return;
    }
    if (!data || typeof data !== "object") return;
    if (typeof data.cursor === "number" && Number.isInteger(data.cursor)) {
      this.cursor = ((data.cursor % this.slots.length) + this.slots.length) % this.slots.length;
    }
    if (typeof data.active_key_index === "number" && Number.isInteger(data.active_key_index)) {
      this.activeIndex = ((data.active_key_index % this.slots.length) + this.slots.length) % this.slots.length;
    }
    if (!Array.isArray(data.keys)) return;
    const byPrefix = new Map<string, Record<string, unknown>>();
    for (const item of data.keys) {
      if (item && typeof item === "object" && typeof (item as Record<string, unknown>).sha256_prefix === "string") {
        byPrefix.set((item as Record<string, unknown>).sha256_prefix as string, item as Record<string, unknown>);
      }
    }
    const savedAt = typeof data.saved_at_ms === "number" ? data.saved_at_ms : null;
    for (const slot of this.slots) {
      const rec = byPrefix.get(slot.sha256Prefix);
      if (!rec) continue;
      if (typeof rec.quarantined_until_ms === "number" && savedAt !== null) {
        const rem = Math.max(0, rec.quarantined_until_ms - savedAt);
        slot.quarantinedUntil = rem > 0 ? now + rem : 0;
      } else if (typeof rec.quarantine_remaining_ms === "number") {
        slot.quarantinedUntil = rec.quarantine_remaining_ms > 0 ? now + rec.quarantine_remaining_ms : 0;
      }
      slot.consecutiveFailures = Number(rec.consecutive_failures) || 0;
      slot.total429s = Number(rec.total_429s) || 0;
      slot.totalFailures = Number(rec.total_failures) || 0;
      slot.lastErrorCode = String(rec.last_error_code || "");
    }
  }

  private writeStateUnlocked(now: number): void {
    if (!this.stateFile) return;
    const payload = this.buildStatusUnlocked(now);
    mkdirSync(dirname(this.stateFile), { recursive: true });
    const tmp = `${this.stateFile}.${process.pid}.${Math.random().toString(36).slice(2)}.tmp`;
    writeFileSync(tmp, JSON.stringify(payload, null, 2) + "\n", { mode: 0o600 });
    try { chmodSync(tmp, 0o600); } catch { /* best effort on non-posix */ }
    renameSync(tmp, this.stateFile);
  }
}
