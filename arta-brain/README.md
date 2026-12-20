# arta-brain — what answers `@arta`

Arta is a real ArtaQuest member (`@arta`, display name **Arta**). Members tag `@arta` in a feed post,
a reply or a comment, and Arta answers in that thread. Start with `bug:` and Arta files a GitHub issue
in `ArtaQuest/artasite` (labels `bug`, `from-arta`) and links it in the reply.

This directory is the brain: a small headless Node daemon that calls the **Gemini API (Google AI Studio)**
directly over HTTPS, rotating across the shared five-key pool (`GEMINI_API_KEY_1` … `GEMINI_API_KEY_5`)
with the same round-robin and 429/`RESOURCE_EXHAUSTED` cooldown rules as `relay/keypool.py`. It does not
open a browser or depend on Playwright. It is never deployed by the site's CI — `main.yml` ships
`wp-content/` only.

## Rotating Gemini API key pool

- Requests go directly to `https://generativelanguage.googleapis.com/v1beta/models/<model>:generateContent`
  with the key in the `x-goog-api-key` header (never in URLs, logs, or state files).
- `GeminiKeyPool` (`src/keypool.ts`) ports the exact rotation rules of `relay/keypool.py`:
  - round-robin across the configured keys (`GEMINI_API_KEY_1` … `GEMINI_API_KEY_5` or a mode-0600 `GEMINI_KEYS_FILE`);
  - shared state file (`GEMINI_KEYPOOL_STATE_FILE`, default `$ARTA_STATE_DIR/keypool-state.json`) with
    `O_EXCL` file locking and atomic writes so concurrent `arta-brain` callers do not all hit the same key
    (keep this path separate from `relay/keypool.py`'s `flock`-locked state file);
  - HTTP `429` or `RESOURCE_EXHAUSTED` puts that key into exponential-backoff cooldown (default 30 s base,
    300 s max, 5 s jitter) and immediately retries the same request on the next healthy key;
  - when every key is in cooldown, `GeminiEngine` raises `EngineBusy`, leaving the mention queued on the
    site with no placeholder reply until a key recovers;
  - when no keys are configured (or every key fails auth), `GeminiEngine` raises `EngineDown`.
- Default model: `gemini-3.5-flash-lite` (configurable via `GEMINI_MODEL`, consistent with
  `tools/artacast-live-relay/.env.example`). Member-facing replies never name any underlying model or vendor.

## How a mention travels

```
member posts "@arta …"  ──►  WordPress: aq_mentions row (queued)       [src/Arta.php]
                                   ▲  │
              POST arta/pending ───┘  │   (every 10 s while busy, 30 s idle — also the heartbeat)
              POST arta/mentions/{id}/claim        exclusive, atomic
   brain ── Gemini API (rotating key pool, fresh conversation per mention, one at a time, paced)
              POST arta/reply {mention_id, body, kind, issue_url?}   exactly once per mention
              GitHub: issue (dedup by fingerprint + title, per-member and global daily caps)
```

All calls to the site are `POST` with `X-Arta-Token` (= `BOT_ARTA_TOKEN`), so no edge cache can hold
them. The brain only ever sees public data (the post, its thread, public handles and names).

## Pace

`Pacer` (`src/pacer.ts`): one prompt at a time, at least `ARTA_MIN_GAP_SEC` (45) apart, at most
`ARTA_PER_HOUR` (30) and `ARTA_PER_DAY` (300) in rolling windows, persisted across restarts. When every
key is in cooldown (`EngineBusy`), the daemon pauses until the soonest key exits cooldown; configuration
or auth errors (`EngineDown`) pause for `ARTA_DOWN_PAUSE_SEC` and log `ENGINE DOWN`.

## Install on Linux (systemd)

```bash
git clone https://github.com/ArtaQuest/artasite.git && cd artasite/arta-brain
./deploy/install.sh install     # Node 22, deps, build + test, ~/.config/arta-brain/env (mode 600), systemd unit
./deploy/install.sh check       # settings (names only), site + token, key pool — sends no prompt
./deploy/install.sh start       # ARTA_DRY_RUN=1 first: answers are logged, nothing is posted
./deploy/install.sh logs
```

Settings live in `~/.config/arta-brain/env` (mode 600; template `deploy/env.example`). Secrets are never
logged; `check` prints names and key SHA-256 prefixes only.

| Setting | What |
|---|---|
| `ARTA_REPLY_TOKEN` | = the site's `BOT_ARTA_TOKEN` (≥ 32 chars) |
| `GITHUB_ISSUES_TOKEN` | fine-grained PAT, `ArtaQuest/artasite` only, Issues: read & write |
| `GEMINI_API_KEY_1` … `GEMINI_API_KEY_5` | Google AI Studio keys rotated round-robin (or set `GEMINI_KEYS_FILE`) |
| `GEMINI_MODEL` | Gemini model name (default `gemini-3.5-flash-lite`) |
| `GEMINI_IMAGE_MODEL` | optional model override for the follow-up image turn |
| `GEMINI_KEYPOOL_STATE_FILE` | shared cursor/cooldown state JSON (never stores raw keys; keep separate from `relay/keypool.py`) |
| `ARTA_MIN_GAP_SEC`, `ARTA_PER_HOUR`, `ARTA_PER_DAY` | pace caps |
| `BUGS_PER_USER_PER_DAY`, `BUGS_PER_DAY` | GitHub issue caps (3 / 40) |
| `ARTA_DRY_RUN` | `1` = log answers, post nothing |

## Run on macOS (launchd)

```bash
# on a build machine, from this directory:
npm ci && npm test && npm run build
tar czf arta-brain-mac.tgz dist/src package.json package-lock.json deploy
# on the Mac:
mkdir -p ~/ArtaBrain/app && tar xzf arta-brain-mac.tgz -C ~/ArtaBrain/app
cd ~/ArtaBrain/app && npm ci --omit=dev
ln -sf ~/ArtaBrain/app/deploy/macos/arta-brain.sh ~/ArtaBrain/arta-brain
# ~/ArtaBrain/env (mode 600): copy deploy/env.example and set tokens + GEMINI_API_KEY_1..5
~/ArtaBrain/arta-brain install-agent   # writes the LaunchAgent (disabled until start)
~/ArtaBrain/arta-brain check           # verifies settings, site reachability, and key pool
~/ArtaBrain/arta-brain start           # launchd, KeepAlive; logs in ~/ArtaBrain/logs
```

## Files in and out

- **In.** `arta/pending` and `claim` list the public files on the mentioning post and on the posts above
  it (at most 4 files, 20 MB each: PNG, JPEG, GIF, WebP, PDF, text, Markdown, CSV, JSON). The brain
  downloads them (HTTPS only, size enforced while streaming) to a private temp dir, sends them as inline
  attachments (`inlineData`) in the Gemini request, and deletes the temp copies immediately afterward.
- **Out.** Generated images returned as `inlineData` (including from the second `followUp` turn when a
  picture is requested) are attached as multipart `files[]` on `arta/reply` (within `ARTA_OUT_FILES_MAX`
  and `ARTA_OUT_FILE_MB`).

## Dry run

`ARTA_DRY_RUN=1` composes each answer and logs it, writes nothing to the site, and leaves the mention
queued for the live run. Mentions already answered in dry run are remembered in `state/dry-run.json`, so
a restart does not prompt the API again; switching to `ARTA_DRY_RUN=0` answers them for real, once.

## Develop

```bash
npm ci && npm test        # unit tests: fake site, fake Gemini HTTP endpoint, fake GitHub
```
