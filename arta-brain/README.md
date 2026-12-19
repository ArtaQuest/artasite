# arta-brain — what answers `@arta`

Arta is a real ArtaQuest member (`@arta`, display name **Arta**). Members talk to it in public by
tagging `@arta` in a feed post, a reply or a comment, and Arta answers in that thread (or in a
member's private 1:1 ArtaChat). Start a public mention with `bug:` and Arta files a GitHub issue in
`ArtaQuest/artasite` (labels `bug`, `from-arta`) and links it in the reply.

This directory is the brain: one small Node daemon (Linux via `deploy/install.sh` or macOS via
`deploy/macos/arta-brain.sh`). It is never deployed by the site's CI — `main.yml` ships `wp-content/`
only.

## Gemini API with rotating keys

- Answers come from the **Gemini API** (Google AI Studio) over HTTPS, rotating across up to five
  configured keys (`GEMINI_API_KEY_1` … `GEMINI_API_KEY_5`, or `GEMINI_KEYS_FILE`) using the same
  round-robin and cooldown rules as `relay/keypool.py` (`GeminiKeyPool`).
- Keys are sent only in the `x-goog-api-key` request header — never in URLs, logs, or commits. Logs
  report only the key slot number and its 12-character SHA-256 fingerprint.
- If a key returns HTTP `429` or `RESOURCE_EXHAUSTED`, it enters exponential cooldown (default 30 s
  base, 300 s max, plus jitter) and the same request fails over immediately to the next healthy key.
- When every key is in cooldown (`EngineBusy`), or keys are missing (`EngineDown`), mentions **wait**
  in the site's queue (`aq_mentions`, up to 48 h) and are answered later. Arta never posts a
  placeholder reply: each mention has one reply slot, kept for the real answer.
- Member-facing replies still follow `prompt.ts` and never name the underlying model or provider.

## How a mention travels

```
member posts "@arta …"  ──►  WordPress: aq_mentions row (queued)       [src/Arta.php]
                                   ▲  │
              POST arta/pending ───┘  │   (every 10 s while busy, 30 s idle — also the heartbeat)
              POST arta/mentions/{id}/claim        exclusive, atomic
   brain ── Gemini API (one fresh conversation per mention, rotating GEMINI_API_KEY_1..5, paced)
              POST arta/reply {mention_id, body, kind, issue_url?}   exactly once per mention
              GitHub: issue (dedup by fingerprint + title, per-member and global daily caps)
```

All calls to the site are `POST` with `X-Arta-Token` (= `BOT_ARTA_TOKEN`), so no edge cache can hold
them. The brain only ever sees public data (or the private DM thread for 1:1 chats).

## Pace and shared key-pool state

- `Pacer` (`src/pacer.ts`): one prompt at a time, at least `ARTA_MIN_GAP_SEC` (45) apart, at most
  `ARTA_PER_HOUR` (30) and `ARTA_PER_DAY` (300) in rolling windows, persisted across restarts.
- `GeminiKeyPool` (`src/keypool.ts`): persists the round-robin cursor and per-key cooldowns to
  `GEMINI_KEYPOOL_STATE_FILE` (default `$ARTA_STATE_DIR/keypool.json`, mode `0600`) with file
  locking so concurrent callers share state without piling onto a single key.

## Install on Linux (operator, once)

```bash
ssh arta@<vm-ip>
git clone https://github.com/ArtaQuest/artasite.git && cd artasite/arta-brain
./deploy/install.sh install     # Node 22, deps, ~/.config/arta-brain/env (asks for secrets), systemd unit
./deploy/install.sh check       # settings (names only), site + token, Gemini key pool & model
./deploy/install.sh start       # ARTA_DRY_RUN=1 first: answers are logged, nothing is posted
./deploy/install.sh logs
```

Settings live in `~/.config/arta-brain/env` (mode 600; template `deploy/env.example`). Secrets are
never logged; `check` prints names only.

| Setting | What |
|---|---|
| `ARTA_REPLY_TOKEN` | = the site's `BOT_ARTA_TOKEN` (≥ 32 chars) |
| `GITHUB_ISSUES_TOKEN` | fine-grained PAT, `ArtaQuest/artasite` only, Issues: read & write |
| `GEMINI_API_KEY_1` … `GEMINI_API_KEY_5` | Google AI Studio keys rotated round-robin (or `GEMINI_KEYS_FILE`) |
| `GEMINI_MODEL` | Gemini model ID (default `gemini-3.5-flash-lite`) |
| `GEMINI_IMAGE_MODEL` | Optional model ID for follow-up image turns (defaults to `GEMINI_MODEL`) |
| `GEMINI_COOLDOWN_SEC`, `GEMINI_MAX_COOLDOWN_SEC` | Base / max cooldown on `429` / `RESOURCE_EXHAUSTED` (30 / 300 s) |
| `ARTA_MIN_GAP_SEC`, `ARTA_PER_HOUR`, `ARTA_PER_DAY` | pace caps |
| `BUGS_PER_USER_PER_DAY`, `BUGS_PER_DAY` | GitHub issue caps (3 / 40) |
| `ARTA_DRY_RUN` | `1` = log answers, post nothing |

## Run on macOS

```bash
# on a build machine, from this directory:
npm ci && npm test && npm run build
tar czf arta-brain-mac.tgz dist/src package.json package-lock.json deploy
# on the Mac:
mkdir -p ~/ArtaBrain/app && tar xzf arta-brain-mac.tgz -C ~/ArtaBrain/app
cd ~/ArtaBrain/app && npm ci --omit=dev
ln -sf ~/ArtaBrain/app/deploy/macos/arta-brain.sh ~/ArtaBrain/arta-brain
# ~/ArtaBrain/env (mode 600): deploy/env.example with tokens and GEMINI_API_KEY_1..5
~/ArtaBrain/arta-brain install-agent   # writes the LaunchAgent, NOT loaded (disabled until start)
~/ArtaBrain/arta-brain check           # verifies settings, site reachability, and Gemini model
~/ArtaBrain/arta-brain start           # launchd, KeepAlive; logs in ~/ArtaBrain/logs
```

## Files in and out

- **In.** `arta/pending` and `claim` list public files on the mentioning post and parent posts. At
  most 4 files, 20 MB each (PNG, JPEG, GIF, WebP, PDF, text, Markdown, CSV, JSON). The brain
  downloads them (HTTPS only, size enforced while streaming) to a private temp dir, sends them as
  inline attachments (`inlineData`) in the Gemini request, and deletes the temp copies immediately
  after the prompt.
- **Out.** Reply text is trimmed cleanly to the post limit (no text attachments). Generated images
  returned from the `followUp` turn (or primary response) as `inlineData` are validated by magic
  bytes, capped by `ARTA_OUT_FILES_MAX` / `ARTA_OUT_FILE_MB`, and uploaded via multipart `files[]`.

## Dry run

`ARTA_DRY_RUN=1` composes each answer and logs it, writes nothing to the site, and leaves the
mention queued for the live run. Mentions already answered in dry run are remembered in
`state/dry-run.json`, so a restart does not re-prompt for the same mention; switching to
`ARTA_DRY_RUN=0` answers them for real, once.

## Develop

```bash
npm ci && npm test        # unit tests: fake site, fake Gemini API endpoint, fake GitHub
```
