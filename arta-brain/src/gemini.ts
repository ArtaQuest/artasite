import { readFile } from "node:fs/promises";
import { extname } from "node:path";
import type { Config } from "./config";
import { type Engine, type EngineAnswer, EngineBusy, EngineDown, type FollowUp } from "./engine";
import { FILE_TYPES, sniffMime } from "./files";
import { type Fetch, timed } from "./http";
import { AllKeysExhaustedError, GeminiKeyPool, isQuotaExhaustedError } from "./keypool";
import type { OutFile } from "./types";

type GeminiInlineData = { mimeType?: string; mime_type?: string; data?: string };
type GeminiPart = { text?: string; thought?: boolean; inlineData?: GeminiInlineData; inline_data?: GeminiInlineData };
type GeminiContent = { role: "user" | "model"; parts: GeminiPart[] };
type GeminiCandidate = { content?: { role?: string; parts?: GeminiPart[] }; finishReason?: string };
type GeminiResponse = {
  candidates?: GeminiCandidate[];
  error?: { code?: number; message?: string; status?: string };
};

export type GeminiEngineOptions = {
  pool?: GeminiKeyPool;
  fetch?: Fetch;
  clock?: () => number;
};

const EXT_TO_MIME: Record<string, string> = Object.fromEntries(
  Object.entries(FILE_TYPES).map(([mime, ext]) => [`.${ext}`, mime]),
);

function mimeForFile(path: string, bytes: Uint8Array): string {
  const sniffed = sniffMime(bytes);
  if (sniffed) return sniffed;
  const ext = extname(path).toLowerCase();
  if (ext === ".jpeg") return "image/jpeg";
  return EXT_TO_MIME[ext] || "application/octet-stream";
}

function parseRetryAfterSec(header: string | null, nowMs: number, maxSec?: number): number | undefined {
  if (!header) return undefined;
  const clamp = (s: number) => (maxSec !== undefined && maxSec > 0 ? Math.min(s, maxSec) : s);
  const trimmed = header.trim();
  const secs = Number(trimmed);
  if (Number.isFinite(secs) && secs > 0) return clamp(secs);
  const when = Date.parse(trimmed);
  if (Number.isFinite(when)) {
    const diff = (when - nowMs) / 1000;
    if (diff > 0) return clamp(diff);
  }
  return undefined;
}

function extractParts(
  resp: GeminiResponse,
  outFileBytes: number,
  outFilesMax: number,
): { text: string; parts: GeminiPart[]; files: OutFile[] } {
  const parts = resp.candidates?.[0]?.content?.parts ?? [];
  const texts: string[] = [];
  const files: OutFile[] = [];
  let imgIndex = 0;

  for (const part of parts) {
    if (typeof part.text === "string" && part.text.length > 0 && !part.thought) {
      texts.push(part.text);
    }
    const inline = part.inlineData ?? part.inline_data;
    const rawMime = inline?.mimeType ?? inline?.mime_type ?? "";
    const rawData = inline?.data ?? "";
    if (rawMime && rawData && files.length < outFilesMax) {
      const bytes = Uint8Array.from(Buffer.from(rawData, "base64"));
      if (bytes.byteLength > 0 && bytes.byteLength <= outFileBytes) {
        const mime = sniffMime(bytes) || (FILE_TYPES[rawMime] ? rawMime : "");
        if (mime && mime.startsWith("image/")) {
          imgIndex += 1;
          const ext = FILE_TYPES[mime] || "png";
          files.push({ name: `generated-${imgIndex}.${ext}`, mime, bytes });
        }
      }
    }
  }

  return { text: texts.join("").trim(), parts, files };
}

/**
 * Gemini API engine with round-robin key rotation and 429/RESOURCE_EXHAUSTED failover
 * matching `relay/keypool.py`. Never logs, prints, or places API keys in URLs.
 */
export class GeminiEngine implements Engine {
  private readonly pool: GeminiKeyPool | null;
  private readonly f: Fetch;
  private readonly clock: () => number;
  private readonly apiBase: string;
  private readonly model: string;
  private readonly imageModel: string;

  constructor(
    private readonly cfg: Config,
    private readonly log: (msg: string) => void = () => {},
    opts: GeminiEngineOptions = {},
  ) {
    this.f = opts.fetch ?? fetch;
    this.clock = opts.clock ?? Date.now;
    this.apiBase = (cfg.geminiApiBase || "https://generativelanguage.googleapis.com").replace(/\/+$/, "");
    this.model = cfg.geminiModel || "gemini-3.5-flash-lite";
    this.imageModel = cfg.geminiImageModel || this.model;

    if (opts.pool) {
      this.pool = opts.pool;
    } else if (cfg.geminiKeys.length > 0) {
      this.pool = new GeminiKeyPool(cfg.geminiKeys, {
        stateFile: cfg.keypoolStateFile || undefined,
        baseCooldownSec: cfg.keyCooldownSec,
        maxCooldownSec: cfg.keyMaxCooldownSec,
        jitterSec: cfg.keyJitterSec,
        clock: this.clock,
      });
    } else {
      this.pool = null;
    }
  }

  private redact(text: string): string {
    return this.pool ? this.pool.redact(text) : text;
  }

  private safeLog(msg: string): void {
    this.log(this.redact(msg));
  }

  private requirePool(): GeminiKeyPool {
    if (!this.pool || this.pool.size === 0) {
      throw new EngineDown("no Gemini API keys configured (set GEMINI_API_KEY_1..5 or GEMINI_KEYS_FILE)");
    }
    return this.pool;
  }

  private async buildUserParts(prompt: string, files: string[]): Promise<GeminiPart[]> {
    const parts: GeminiPart[] = [];
    for (const filePath of files) {
      const buf = await readFile(filePath);
      const bytes = new Uint8Array(buf.buffer, buf.byteOffset, buf.byteLength);
      const mimeType = mimeForFile(filePath, bytes);
      parts.push({
        inlineData: {
          mimeType,
          data: buf.toString("base64"),
        },
      });
    }
    parts.push({ text: prompt });
    return parts;
  }

  private async generateWithRotation(
    model: string,
    contents: GeminiContent[],
    timeoutMs: number,
    generationConfig?: Record<string, unknown>,
  ): Promise<GeminiResponse> {
    const pool = this.requirePool();
    const url = `${this.apiBase}/v1beta/models/${encodeURIComponent(model)}:generateContent`;
    const payload: Record<string, unknown> = { contents };
    if (generationConfig) payload.generationConfig = generationConfig;
    const bodyJson = JSON.stringify(payload);

    const deadline = this.clock() + Math.max(1000, timeoutMs);
    const maxAttempts = pool.size;
    let authFailures = 0;

    for (let attempt = 0; attempt < maxAttempts; attempt++) {
      let acquired: { index: number; key: string; sha256Prefix: string };
      try {
        acquired = pool.acquireKey();
      } catch (e) {
        if (e instanceof AllKeysExhaustedError) {
          throw new EngineBusy(e.soonestAvailableMs, this.redact(e.message));
        }
        throw e;
      }

      const remainingMs = deadline - this.clock();
      if (remainingMs <= 0) {
        throw new Error("Gemini request timed out");
      }

      const label = pool.slotLabel(acquired.index);
      let resp: Response;
      let rawText = "";
      try {
        resp = await timed(
          this.f,
          url,
          {
            method: "POST",
            headers: {
              "Content-Type": "application/json",
              "x-goog-api-key": acquired.key,
              "User-Agent": "arta-brain/2",
            },
            body: bodyJson,
          },
          remainingMs,
        );
        rawText = await resp.text();
      } catch (e) {
        const msg = this.redact(e instanceof Error ? e.message : String(e));
        if (isQuotaExhaustedError(undefined, "", e)) {
          const delay = pool.quarantineKey(acquired.index, { errorCode: "429_RESOURCE_EXHAUSTED" });
          this.safeLog(`gemini ${label} quota error; quarantined ${Math.round(delay)}s, failing over`);
          continue;
        }
        throw new Error(`Gemini request failed (${label}): ${msg}`);
      }

      const safeBody = this.redact(rawText);
      if (resp.status === 429 || (!resp.ok && isQuotaExhaustedError(resp.status, rawText))) {
        const retryAfter = parseRetryAfterSec(
          resp.headers.get("retry-after"),
          this.clock(),
          this.cfg.keyMaxCooldownSec,
        );
        const delay = pool.quarantineKey(acquired.index, {
          errorCode: resp.status === 429 ? "429_RESOURCE_EXHAUSTED" : `${resp.status}_RESOURCE_EXHAUSTED`,
          cooldownSec: retryAfter,
        });
        this.safeLog(`gemini ${label} rate-limited (${resp.status}); quarantined ${Math.round(delay)}s, failing over`);
        continue;
      }

      if (resp.status === 401 || resp.status === 403) {
        authFailures += 1;
        pool.quarantineKey(acquired.index, {
          errorCode: `${resp.status}_AUTH`,
          cooldownSec: this.cfg.keyMaxCooldownSec,
        });
        this.safeLog(`gemini ${label} auth error (${resp.status}); quarantined, failing over`);
        continue;
      }

      if (!resp.ok) {
        throw new Error(`Gemini API ${resp.status} (${label}): ${safeBody.slice(0, 200)}`);
      }

      let parsed: GeminiResponse;
      try {
        parsed = JSON.parse(rawText) as GeminiResponse;
      } catch {
        throw new Error(`Gemini API returned invalid JSON (${label})`);
      }

      if (parsed.error) {
        const errStatus = parsed.error.status || "";
        const errMsg = this.redact(parsed.error.message || "");
        if (isQuotaExhaustedError(parsed.error.code, `${errStatus} ${errMsg}`)) {
          const delay = pool.quarantineKey(acquired.index, { errorCode: "429_RESOURCE_EXHAUSTED" });
          this.safeLog(`gemini ${label} RESOURCE_EXHAUSTED; quarantined ${Math.round(delay)}s, failing over`);
          continue;
        }
        throw new Error(`Gemini API error (${label}): ${errStatus || parsed.error.code || "error"} ${errMsg.slice(0, 200)}`.trim());
      }

      pool.markSuccess(acquired.index);
      return parsed;
    }

    if (authFailures === maxAttempts) {
      throw new EngineDown("all Gemini API keys rejected (authentication error)");
    }

    const snap = pool.statusSnapshot();
    const soonestSec = Math.min(
      ...snap.keys.map((k) => (k.healthy ? 0 : k.quarantine_remaining_s)),
    );
    const untilMs = this.clock() + Math.max(1000, Math.ceil(soonestSec * 1000));
    throw new EngineBusy(untilMs, `All ${pool.size} Gemini API key(s) are currently in cooldown`);
  }

  async ask(
    prompt: string,
    timeoutMs: number,
    files: string[] = [],
    followUp?: FollowUp,
  ): Promise<EngineAnswer> {
    this.requirePool();
    const userParts = await this.buildUserParts(prompt, files);
    const turn1User: GeminiContent = { role: "user", parts: userParts };

    const resp1 = await this.generateWithRotation(this.model, [turn1User], timeoutMs);
    const first = extractParts(resp1, this.cfg.outFileBytes, this.cfg.outFilesMax);
    if (!first.text) {
      throw new Error("Gemini returned an empty answer");
    }

    let outFiles = first.files;
    const nextPrompt = followUp?.(first.text);
    if (nextPrompt && nextPrompt.trim()) {
      const modelTurn1: GeminiContent = {
        role: "model",
        parts: first.parts.length ? first.parts : [{ text: first.text }],
      };
      const turn2User: GeminiContent = { role: "user", parts: [{ text: nextPrompt.trim() }] };
      try {
        const resp2 = await this.generateWithRotation(
          this.imageModel,
          [turn1User, modelTurn1, turn2User],
          timeoutMs,
          { responseModalities: ["IMAGE", "TEXT"] },
        );
        const second = extractParts(resp2, this.cfg.outFileBytes, this.cfg.outFilesMax);
        if (second.files.length > 0) {
          outFiles = second.files;
        }
      } catch (e) {
        if (e instanceof EngineBusy || e instanceof EngineDown) {
          throw e;
        }
        const msg = e instanceof Error ? e.message : String(e);
        this.safeLog(`gemini follow-up image generation failed (${this.imageModel}); returning text-only answer: ${msg}`);
      }
    }

    return { text: first.text, files: outFiles, mode: this.model };
  }

  /** Configuration and pool readiness check (sends no prompt and never logs keys). */
  async check(): Promise<{ ok: boolean; reason: string }> {
    if (!this.pool || this.pool.size === 0) {
      return { ok: false, reason: "no Gemini API keys configured (set GEMINI_API_KEY_1..5 or GEMINI_KEYS_FILE)" };
    }
    const snap = this.pool.statusSnapshot();
    const slots = snap.keys.map((k) => `#${k.index + 1}:${k.sha256_prefix}`).join(", ");
    return {
      ok: snap.healthy_keys > 0,
      reason: `model=${this.model}, ${snap.healthy_keys}/${snap.pool_size} key(s) healthy [${slots}]`,
    };
  }

  async close(): Promise<void> {
    // Stateless HTTPS client; nothing to tear down.
  }
}
