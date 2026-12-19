import { readFileSync } from "node:fs";
import { homedir } from "node:os";
import { join } from "node:path";
import { normalizeKeyEntry, parseKeyLines } from "./keypool";

/**
 * Every setting the brain reads, in one place. On a Linux host they come from the systemd
 * EnvironmentFile (~/.config/arta-brain/env, mode 600 — see deploy/install.sh); on a Mac from
 * ~/ArtaBrain/env (deploy/macos/arta-brain.sh). Nothing here ever logs a value; `missing()` reports
 * names only.
 *
 * Arta answers via the Gemini API (Google AI Studio) rotating across `GEMINI_API_KEY_1..5` (or a
 * keys file in `GEMINI_KEYS_FILE`). When every key is cooling down, mentions wait in the site's
 * queue — no placeholder reply is posted.
 */
export type Config = {
  wpBase: string;             // https://artaquest.com
  replyToken: string;         // = AQ_ARTA_REPLY_TOKEN on WordPress
  githubToken: string;        // fine-grained PAT, Issues read/write on githubRepo only
  githubRepo: string;         // owner/name
  bugsPerUserPerDay: number;
  bugsPerDay: number;
  dryRun: boolean;            // compose, but write nothing anywhere (smoke tests)

  geminiKeys: string[];       // rotated AI Studio keys (GEMINI_API_KEY_1..5, never logged)
  geminiModel: string;        // default free-tier model (GEMINI_MODEL)
  geminiImageModel: string;   // optional separate model for follow-up image generation (GEMINI_IMAGE_MODEL)
  geminiApiBase: string;      // https://generativelanguage.googleapis.com (overridable in tests)
  geminiCooldownSec: number;  // base cooldown after 429 / RESOURCE_EXHAUSTED
  geminiMaxCooldownSec: number; // max exponential backoff cooldown
  keypoolStateFile: string;   // shared cursor & cooldown state across processes (mode 0600)

  stateDir: string;           // pacer state, keypool state, heartbeat
  attachMax: number;          // files IN per mention
  attachBytes: number;
  outFilesMax: number;        // files OUT per reply (generated images)
  outFileBytes: number;

  minGapSec: number;          // at least this long between two prompts
  perHour: number;            // prompts per rolling hour
  perDay: number;             // prompts per rolling 24 h
  answerTimeoutSec: number;   // one answer may take this long before it is abandoned
  pollSec: number;            // poll interval while there is work
  idlePollSec: number;        // poll interval while the queue is empty
  busyPauseSec: number;       // fallback pause when keys report a limit without a reset time
  downPauseSec: number;       // pause after a configuration/auth error before trying again
};

const int = (v: string | undefined, d: number, min = 0) => {
  const n = Number.parseInt(String(v ?? ""), 10);
  return Number.isFinite(n) && n >= min ? n : d;
};

/** Collect unique non-placeholder Gemini API keys from GEMINI_API_KEY_1..5, GEMINI_KEYS_FILE, or GEMINI_API_KEY. */
export function loadGeminiKeys(env: NodeJS.ProcessEnv = process.env): string[] {
  const keys: string[] = [];
  const add = (raw: string | undefined) => {
    if (!raw) return;
    const cleaned = normalizeKeyEntry(raw);
    if (cleaned !== null && !keys.includes(cleaned)) keys.push(cleaned);
  };
  for (let i = 1; i <= 5; i++) add(env[`GEMINI_API_KEY_${i}`]);
  if (!keys.length && env.GEMINI_KEYS_FILE) {
    try {
      for (const k of parseKeyLines(readFileSync(env.GEMINI_KEYS_FILE, "utf8"))) {
        if (!keys.includes(k)) keys.push(k);
      }
    } catch { /* missing or unreadable file -> handled as missing keys */ }
  }
  if (!keys.length) add(env.GEMINI_API_KEY);
  return keys;
}

export function loadConfig(env: NodeJS.ProcessEnv = process.env): Config {
  const home = env.HOME || homedir();
  const stateDir = env.ARTA_STATE_DIR || join(home, ".local/state/arta-brain");
  return {
    wpBase: (env.WP_BASE_URL || "https://artaquest.com").replace(/\/+$/, ""),
    replyToken: env.ARTA_REPLY_TOKEN || "",
    githubToken: env.GITHUB_ISSUES_TOKEN || "",
    githubRepo: env.GITHUB_REPO || "ArtaQuest/artasite",
    bugsPerUserPerDay: int(env.BUGS_PER_USER_PER_DAY, 3),
    bugsPerDay: int(env.BUGS_PER_DAY, 40),
    dryRun: env.ARTA_DRY_RUN === "1",

    geminiKeys: loadGeminiKeys(env),
    geminiModel: (env.GEMINI_MODEL || "gemini-3.5-flash-lite").trim(),
    geminiImageModel: (env.GEMINI_IMAGE_MODEL || "").trim(),
    geminiApiBase: (env.GEMINI_API_BASE || "https://generativelanguage.googleapis.com").replace(/\/+$/, ""),
    geminiCooldownSec: int(env.GEMINI_COOLDOWN_SEC, 30, 1),
    geminiMaxCooldownSec: int(env.GEMINI_MAX_COOLDOWN_SEC, 300, 5),
    keypoolStateFile: (env.GEMINI_KEYPOOL_STATE_FILE || join(stateDir, "keypool.json")).trim(),

    stateDir,
    attachMax: int(env.ARTA_ATTACH_MAX, 4, 0),
    attachBytes: int(env.ARTA_ATTACH_MB, 20, 1) * 1024 * 1024,
    outFilesMax: int(env.ARTA_OUT_FILES_MAX, 4, 0),
    outFileBytes: int(env.ARTA_OUT_FILE_MB, 10, 1) * 1024 * 1024,

    minGapSec: int(env.ARTA_MIN_GAP_SEC, 45, 5),
    perHour: int(env.ARTA_PER_HOUR, 30, 1),
    perDay: int(env.ARTA_PER_DAY, 300, 1),
    answerTimeoutSec: int(env.ARTA_ANSWER_TIMEOUT_SEC, 120, 15),
    pollSec: int(env.ARTA_POLL_SEC, 10, 3),
    idlePollSec: int(env.ARTA_IDLE_POLL_SEC, 30, 5),
    busyPauseSec: int(env.ARTA_BUSY_PAUSE_SEC, 3600, 60),
    downPauseSec: int(env.ARTA_DOWN_PAUSE_SEC, 600, 60),
  };
}

/** Names of required settings that are missing — for `check`. Never values. */
export function missing(c: Config): string[] {
  const out: string[] = [];
  if (c.replyToken.length < 32) out.push("ARTA_REPLY_TOKEN");
  if (!c.geminiKeys.length) out.push("GEMINI_API_KEY_1..5");
  if (!c.githubToken) out.push("GITHUB_ISSUES_TOKEN");
  return out;
}
