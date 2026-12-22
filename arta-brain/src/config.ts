import { homedir } from "node:os";
import { join } from "node:path";
import { loadGeminiKeys } from "./keypool";

/**
 * Every setting the brain reads, in one place. On a Linux host they come from the systemd
 * EnvironmentFile (~/.config/arta-brain/env, mode 600 — see deploy/install.sh); on macOS
 * from ~/ArtaBrain/env (deploy/macos/arta-brain.sh). Nothing here ever logs a secret value;
 * `missing()` reports setting names only.
 *
 * Arta answers through the Gemini API (Google AI Studio), rotating round-robin across up to five
 * configured keys (`GEMINI_API_KEY_1` … `GEMINI_API_KEY_5` or `GEMINI_KEYS_FILE`), matching
 * `relay/keypool.py`. When every key is in cooldown, mentions wait in the site's queue.
 */
export type Config = {
  wpBase: string;             // https://artaquest.com
  replyToken: string;         // = AQ_ARTA_REPLY_TOKEN on WordPress
  githubToken: string;        // fine-grained PAT, Issues read/write on githubRepo only
  githubRepo: string;         // owner/name
  bugsPerUserPerDay: number;
  bugsPerDay: number;
  dryRun: boolean;            // compose, but write nothing anywhere

  geminiKeys: string[];       // rotated round-robin by GeminiKeyPool (never logged)
  geminiModel: string;        // free-tier Gemini model (default: gemini-3.5-flash-lite)
  geminiImageModel: string;   // optional override for the picture follow-up turn
  geminiApiBase: string;      // https://generativelanguage.googleapis.com (overridable in tests)
  keypoolStateFile: string;   // shared keypool cursor & cooldown state (no raw keys stored)
  keyCooldownSec: number;     // base cooldown after 429 / RESOURCE_EXHAUSTED
  keyMaxCooldownSec: number;  // max exponential backoff cooldown
  keyJitterSec: number;       // random jitter added to cooldown

  stateDir: string;           // pacer state, heartbeat, keypool state
  attachMax: number;          // files IN per mention
  attachBytes: number;
  outFilesMax: number;        // files OUT per reply (generated images)
  outFileBytes: number;

  minGapSec: number;          // at least this long between two prompts
  perHour: number;            // prompts per rolling hour
  perDay: number;             // prompts per rolling 24 h
  answerTimeoutSec: number;   // one API request may take this long before aborting
  pollSec: number;            // poll interval while there is work
  idlePollSec: number;        // poll interval while the queue is empty
  busyPauseSec: number;       // fallback pause when rate-limited without a cooldown hint
  downPauseSec: number;       // pause after configuration/auth failure before retrying
};

const int = (v: string | undefined, d: number, min = 0) => {
  const n = Number.parseInt(String(v ?? ""), 10);
  return Number.isFinite(n) && n >= min ? n : d;
};

export function loadConfig(env: NodeJS.ProcessEnv = process.env): Config {
  const home = env.HOME || homedir();
  const stateDir = env.ARTA_STATE_DIR || join(home, ".local/state/arta-brain");
  const geminiModel = (env.GEMINI_MODEL || env.ARTA_GEMINI_MODEL || "gemini-3.5-flash-lite").trim() || "gemini-3.5-flash-lite";
  return {
    wpBase: (env.WP_BASE_URL || "https://artaquest.com").replace(/\/+$/, ""),
    replyToken: env.ARTA_REPLY_TOKEN || "",
    githubToken: env.GITHUB_ISSUES_TOKEN || "",
    githubRepo: env.GITHUB_REPO || "ArtaQuest/artasite",
    bugsPerUserPerDay: int(env.BUGS_PER_USER_PER_DAY, 3),
    bugsPerDay: int(env.BUGS_PER_DAY, 40),
    dryRun: env.ARTA_DRY_RUN === "1",

    geminiKeys: loadGeminiKeys(env),
    geminiModel,
    geminiImageModel: (env.GEMINI_IMAGE_MODEL || env.ARTA_GEMINI_IMAGE_MODEL || "").trim(),
    geminiApiBase: (env.GEMINI_API_BASE || "https://generativelanguage.googleapis.com").replace(/\/+$/, ""),
    keypoolStateFile: (env.GEMINI_KEYPOOL_STATE_FILE || join(stateDir, "keypool-state.json")).trim(),
    keyCooldownSec: int(env.GEMINI_KEY_COOLDOWN_SEC, 30, 1),
    keyMaxCooldownSec: int(env.GEMINI_KEY_MAX_COOLDOWN_SEC, 300, 1),
    keyJitterSec: int(env.GEMINI_KEY_JITTER_SEC, 5, 0),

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
  if (c.geminiKeys.length === 0) out.push("GEMINI_API_KEY_1..5");
  if (!c.githubToken) out.push("GITHUB_ISSUES_TOKEN");
  return out;
}
