import { readFile } from "node:fs/promises";
import { extname } from "node:path";
import type { Config } from "./config";
import { type Engine, type EngineAnswer, EngineBusy, EngineDown, type FollowUp } from "./engine";
import { FILE_TYPES, sniffMime } from "./files";
import { type Fetch, timed } from "./http";
import { AllKeysExhaustedError, GeminiKeyPool, isQuotaExhaustedError } from "./keypool";
import type { OutFile } from "./types";

type GeminiPart = {
  text?: string;
  thought?: boolean;
  inlineData?: { mimeType?: string; data?: string };
  inline_data?: { mime_type?: string; data?: string };
};

type GeminiContent = {
  role: "user" | "model";
  parts: GeminiPart[];
};

type GeminiResponse = {
  candidates?: Array<{
    content?: { role?: string; parts?: GeminiPart[] };
    finishReason?: string;
  }>;
  error?: { code?: number; message?: string; status?: string };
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

function parseRetryAfterMs(headerVal: string | null): number | undefined {
  if (!headerVal) return undefined;
  const sec = Number(headerVal.trim());
  if (Number.isFinite(sec) && sec > 0) return sec * 1000;
  const when = Date.parse(headerVal);
  if (Number.isFinite(when)) {
    const diff = when - Date.now();
    if (diff > 0) return diff;
  }
  return undefined;
}

function extractParts(
  resp: GeminiResponse,
  outFileBytes: number,
  outFilesMax: number,
): { text: string; files: OutFile[]; modelParts: GeminiPart[] } {
  const parts = resp.candidates?.[0]?.content?.parts ?? [];
  const textChunks: string[] = [];
  const files: OutFile[] = [];

  for (const p of parts) {
    if (typeof p.text === "string" && !p.thought) {
      textChunks.push(p.text);
    }
    const inline = p.inlineData ?? (p.inline_data ? { mimeType: p.inline_data.mime_type, data: p.inline_data.data } : undefined);
    if (inline?.data && inline.mimeType?.startsWith("image/") && files.length < outFilesMax) {
      const bytes = new Uint8Array(Buffer.from(inline.data, "base64"));
      if (bytes.byteLength > 0 && bytes.byteLength <= outFileBytes) {
        const mime = sniffMime(bytes) || (FILE_TYPES[inline.mimeType] ? inline.mimeType : "");
        if (mime && mime.startsWith("image/")) {
          const ext = FILE_TYPES[mime] || "png";
          files.push({ name: `generated-${files.length + 1}.${ext}`, mime, bytes });
        }
      }
    }
  }

  return { text: textChunks.join("").trim(), files, modelParts: parts };
}

export type GeminiEngineOptions = {
  fetch?: Fetch;
  pool?: GeminiKeyPool;
  clock?: () => number;
};

/**
 * Gemini API engine rotating across configured AI Studio keys (`GEMINI_API_KEY_1..5`) via
 * `GeminiKeyPool`. Sends keys only in the `x-goog-api-key` header (never in URLs or logs),
 * fails over on 429 / `RESOURCE_EXHAUSTED`, raises `EngineBusy` when all keys are cooling down,
 * and raises `EngineDown` when no keys are configured or all keys are rejected.
 */
export class GeminiEngine implements Engine {
  private readonly pool: GeminiKeyPool | null;
  private readonly f: Fetch;
  private readonly clock: () => number;

  constructor(
    private readonly cfg: Config,
    private readonly log: (s: string) => void = () => {},
    opts: GeminiEngineOptions = {},
  ) {
    this.f = opts.fetch ?? fetch;
    this.clock = opts.clock ?? Date.now;
    if (opts.pool) {
      this.pool = opts.pool;
    } else if (cfg.geminiKeys.length > 0) {
      this.pool = new GeminiKeyPool(cfg.geminiKeys, {
        stateFile: cfg.keypoolStateFile,
        baseCooldownMs: cfg.geminiCooldownSec * 1000,
        maxCooldownMs: cfg.geminiMaxCooldownSec * 1000,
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

  async ask(
    prompt: string,
    timeoutMs: number,
    files: string[] = [],
    followUp?: FollowUp,
  ): Promise<EngineAnswer> {
    if (!this.pool || this.pool.size === 0) {
      throw new EngineDown("no Gemini API keys configured");
    }

    const userParts: GeminiPart[] = [{ text: prompt }];
    for (const filePath of files) {
      const bytes = new Uint8Array(await readFile(filePath));
      userParts.push({
        inlineData: {
          mimeType: mimeForFile(filePath, bytes),
          data: Buffer.from(bytes).toString("base64"),
        },
      });
    }

    const contents: GeminiContent[] = [{ role: "user", parts: userParts }];
    const resp1 = await this.callGenerateContent(this.cfg.geminiModel, contents, timeoutMs);
    const turn1 = extractParts(resp1, this.cfg.outFileBytes, this.cfg.outFilesMax);
    let outFiles = turn1.files;

    if (followUp) {
      const nextPrompt = followUp(turn1.text);
      if (nextPrompt) {
        const modelParts: GeminiPart[] = turn1.modelParts.length ? turn1.modelParts : [{ text: turn1.text }];
        const conv: GeminiContent[] = [
          ...contents,
          { role: "model", parts: modelParts },
          { role: "user", parts: [{ text: nextPrompt }] },
        ];
        const imageModel = this.cfg.geminiImageModel || this.cfg.geminiModel;
        const resp2 = await this.callGenerateContent(imageModel, conv, timeoutMs, {
          responseModalities: ["TEXT", "IMAGE"],
        });
        const turn2 = extractParts(resp2, this.cfg.outFileBytes, this.cfg.outFilesMax);
        if (turn2.files.length) outFiles = turn2.files;
      }
    }

    return { text: turn1.text, files: outFiles, mode: this.cfg.geminiModel };
  }

  /** Verify keys are configured and the configured Gemini model endpoint is reachable without sending a prompt. */
  async check(): Promise<{ ok: boolean; reason: string }> {
    if (!this.pool || this.pool.size === 0) {
      return { ok: false, reason: "no Gemini API keys configured (set GEMINI_API_KEY_1..5)" };
    }
    let slot: { index: number; key: string; fingerprint: string };
    try {
      slot = this.pool.acquireKey();
    } catch (e) {
      if (e instanceof AllKeysExhaustedError) {
        return { ok: false, reason: `all ${this.pool.size} key(s) in cooldown until ${new Date(e.soonestUntil).toISOString()}` };
      }
      return { ok: false, reason: this.redact((e as Error).message) };
    }
    const url = `${this.cfg.geminiApiBase}/v1beta/models/${encodeURIComponent(this.cfg.geminiModel)}`;
    try {
      const r = await timed(
        this.f,
        url,
        { method: "GET", headers: { "x-goog-api-key": slot.key, "User-Agent": "arta-brain/2" } },
        15_000,
      );
      if (r.ok) {
        this.pool.markSuccess(slot.index);
        return { ok: true, reason: `${this.pool.size} key(s) configured; model ${this.cfg.geminiModel} reachable (key #${slot.index + 1}, fp=${slot.fingerprint})` };
      }
      return { ok: false, reason: `Gemini model check HTTP ${r.status} (key #${slot.index + 1}, fp=${slot.fingerprint})` };
    } catch (e) {
      return { ok: false, reason: this.redact(`Gemini check failed: ${(e as Error).message}`) };
    }
  }

  async close(): Promise<void> {
    // Stateless HTTPS client — nothing to tear down.
  }

  private async callGenerateContent(
    model: string,
    contents: GeminiContent[],
    timeoutMs: number,
    generationConfig?: Record<string, unknown>,
  ): Promise<GeminiResponse> {
    if (!this.pool || this.pool.size === 0) {
      throw new EngineDown("no Gemini API keys configured");
    }

    const deadline = this.clock() + Math.max(1_000, timeoutMs);
    const url = `${this.cfg.geminiApiBase}/v1beta/models/${encodeURIComponent(model)}:generateContent`;
    const body = JSON.stringify(generationConfig ? { contents, generationConfig } : { contents });
    let authFailures = 0;
    let lastError: Error | null = null;

    // Loop up to pool.size + 1 so that after quarantining the final healthy key,
    // the next acquireKey() raises AllKeysExhaustedError -> EngineBusy.
    for (let attempt = 0; attempt <= this.pool.size; attempt++) {
      let slot: { index: number; key: string; fingerprint: string };
      try {
        slot = this.pool.acquireKey();
      } catch (e) {
        if (e instanceof AllKeysExhaustedError) {
          if (authFailures >= this.pool.size) {
            throw new EngineDown("all Gemini API keys rejected");
          }
          const until = Math.max(e.soonestUntil, this.clock() + 1_000);
          throw new EngineBusy(until, `all ${this.pool.size} Gemini API key(s) in cooldown`);
        }
        throw e;
      }

      const remaining = deadline - this.clock();
      if (remaining <= 0) {
        throw new Error("Gemini API request timed out");
      }

      let res: Response;
      try {
        res = await timed(
          this.f,
          url,
          {
            method: "POST",
            headers: {
              "Content-Type": "application/json",
              "x-goog-api-key": slot.key,
              "User-Agent": "arta-brain/2",
            },
            body,
          },
          remaining,
        );
      } catch (e) {
        const msg = this.redact(e instanceof Error ? e.message : String(e));
        this.pool.quarantineKey(slot.index, {
          errorCode: "NETWORK_ERROR",
          cooldownMs: this.cfg.geminiCooldownSec * 1000,
        });
        this.safeLog(`Gemini key #${slot.index + 1} (${slot.fingerprint}) network error: ${msg}`);
        lastError = new Error(`Gemini API network error: ${msg}`);
        continue;
      }

      const rawText = await res.text();
      if (res.status === 429 || isQuotaExhaustedError(null, res.status, rawText)) {
        const retryAfterMs = parseRetryAfterMs(res.headers.get("retry-after"));
        const delayMs = this.pool.quarantineKey(slot.index, {
          errorCode: "429_RESOURCE_EXHAUSTED",
          cooldownMs: retryAfterMs,
        });
        this.safeLog(
          `Gemini key #${slot.index + 1} (${slot.fingerprint}) quota exhausted (HTTP ${res.status}); cooling down ${Math.ceil(delayMs / 1000)}s`,
        );
        lastError = new Error(`Gemini API HTTP ${res.status} (quota exhausted)`);
        continue;
      }

      if (res.status === 401 || res.status === 403) {
        authFailures += 1;
        this.pool.quarantineKey(slot.index, {
          errorCode: `HTTP_${res.status}`,
          cooldownMs: this.cfg.geminiMaxCooldownSec * 1000,
        });
        this.safeLog(`Gemini key #${slot.index + 1} (${slot.fingerprint}) rejected (HTTP ${res.status}); trying next key`);
        lastError = new EngineDown(`Gemini API rejected key (HTTP ${res.status})`);
        continue;
      }

      if (res.status >= 500) {
        this.pool.quarantineKey(slot.index, {
          errorCode: `HTTP_${res.status}`,
          cooldownMs: this.cfg.geminiCooldownSec * 1000,
        });
        this.safeLog(`Gemini key #${slot.index + 1} (${slot.fingerprint}) server error (HTTP ${res.status}); failing over`);
        lastError = new Error(`Gemini API HTTP ${res.status}`);
        continue;
      }

      if (!res.ok) {
        throw new Error(this.redact(`Gemini API HTTP ${res.status}: ${rawText.slice(0, 200)}`));
      }

      let parsed: GeminiResponse;
      try {
        parsed = JSON.parse(rawText) as GeminiResponse;
      } catch {
        throw new Error("Gemini API returned invalid JSON");
      }

      if (parsed.error && isQuotaExhaustedError(null, parsed.error.code, JSON.stringify(parsed.error))) {
        const delayMs = this.pool.quarantineKey(slot.index, { errorCode: "429_RESOURCE_EXHAUSTED" });
        this.safeLog(
          `Gemini key #${slot.index + 1} (${slot.fingerprint}) RESOURCE_EXHAUSTED in body; cooling down ${Math.ceil(delayMs / 1000)}s`,
        );
        lastError = new Error("Gemini API RESOURCE_EXHAUSTED");
        continue;
      }

      this.pool.markSuccess(slot.index);
      this.safeLog(`Gemini key #${slot.index + 1} (${slot.fingerprint}) ok (${model})`);
      return parsed;
    }

    if (authFailures >= this.pool.size) {
      throw new EngineDown("all Gemini API keys rejected");
    }
    throw lastError ?? new Error("Gemini API request failed");
  }
}
