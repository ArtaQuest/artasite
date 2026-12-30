# ArtaSite MCP server

A [Model Context Protocol](https://modelcontextprotocol.io) server inside the aquest plugin, so the six
Neons (Gemini, see [NEON-TEAM.md](NEON-TEAM.md)) can work on this repository, the site and the ArtaCast
relay directly, 24/7, with no bot box in the loop. Code: `wp-content/plugins/aquest/src/Mcp.php`
(with `McpCreateIssue.php`). Tests: `wp-content/plugins/aquest/tools/test-mcp.php` and
`wp-content/plugins/aquest/tools/test-mcp-create-issue.php` (run by `tools/preflight.sh`).

## Endpoint

| | |
|---|---|
| URL (header auth) | `https://artaquest.com/wp-json/aq/v1/mcp` with `Authorization: Bearer <token>` or `X-AQ-MCP: <token>` |
| URL (token in the path) | `https://artaquest.com/wp-json/aq/v1/mcp/<token>` — for clients that take only a URL |
| Transport | Streamable HTTP, **stateless**, JSON responses (no SSE). `POST` only; `GET` answers 405. |
| Protocol versions | `2025-06-18` (default), `2025-03-26`, `2024-11-05` |
| Methods | `initialize`, `ping`, `tools/list`, `tools/call`, `prompts/list`, `prompts/get`, empty `resources/list`; notifications → 202 |

**Gemini** (gemini.google.com → Developer Mode → *Connect to an MCP server*) asks for an `https://`
**MCP Server URL** and, under *Additional settings → Show more*, only for **OAuth** client credentials.
It has no field for a header, so each Neon uses the **path form**: its own URL with its own token,
and leaves the OAuth fields empty.

## Auth

- One token per Neon, A–F. The token says which Neon is calling; every call is audited as
  `mcp neon=<letter> <tool> ok|error` in the Watchdog log — never arguments, never a secret.
- The site stores **only SHA-256 hashes**, in the vault secret `MCP_NEON_TOKEN_HASHES`
  (`A:<hex>,B:<hex>,C:<hex>,D:<hex>,E:<hex>,F:<hex>`). Unset = every call answers 401.
- Mint on the bot box with `tools/mcp-tokens.sh`: tokens go to `/home/box/.secrets/artasite-mcp.env`
  (`ARTASITE_MCP_TOKEN_A` … `_F`, mode 600); the script prints only the hashes line to paste into
  wp-admin → AQ Security. Use `--only <LETTER>` (for example `tools/mcp-tokens.sh --only F`) to mint
  or keep one Neon without touching existing tokens. `--rotate` mints all six again (each Neon then reconnects).
- HTTPS only, `Cache-Control: no-store`, 600 calls/hour per Neon (per IP), 20 failed logins/hour per IP.
- A URL with a token in it is a password: never paste it in a PR, an issue, a chat log or a commit.
- **Path tokens appear in access logs.** The token in `/wp-json/aq/v1/mcp/<token>` is part of the request
  URL, so the web server, CDN and any proxy in front of it will record it in their access logs unless
  that layer redacts it. Treat those logs as sensitive and rotate (`tools/mcp-tokens.sh --rotate`) if
  they are ever shared. Clients that can send a header should use `Authorization: Bearer` instead.
- The token is read **only** from the URL path or a header — never from `?token=` or the JSON body.
- HTTPS is decided by WordPress's `is_ssl()` alone; `X-Forwarded-Proto` is not trusted here. Behind a
  proxy, `wp-config.php` must set `$_SERVER['HTTPS']` from a header only the trusted proxy can set.

## Credentials the tools use (vault)

| Tools | Secret |
|---|---|
| `gh_*`, `task_*`, `review_submit`, `prompts/get` | `GITHUB_MCP_TOKEN` — fine-grained, ArtaQuest/artasite only (contents, issues, pull requests, actions: write; checks, metadata: read) |
| `relay_status`, `relay_guard`, `relay_start`, `relay_checks`, `relay_stop` | the existing `CAST_RELAY_AZ_*` service principal (role "ArtaCast Relay Power": read, start, restart, deallocate) |
| `relay_logs`, `relay_exec`, `relay_deploy`, `relay_rollback`, `relay_job` | separate optional `CAST_RELAY_OPS_AZ_CLIENT_ID` / `CAST_RELAY_OPS_AZ_CLIENT_SECRET` (role "ArtaCast Relay Ops": read, instanceView/read, runCommands/read+write+delete on `rg-artacast-relay`), reusing `CAST_RELAY_AZ_TENANT`, `SUBSCRIPTION`, `RG`, `VM` |
| `mail_*` | `MAIL_TITAN_PASSWORD`, over IMAP (`imap.titan.email:993`) — needs PHP's imap extension on the host |

Tool output is scrubbed of those values before it leaves.

## Prompts

`initialize` advertises `capabilities.prompts` (`listChanged: false`). `prompts/list` returns the
four Neon role templates (`actor`, `critic`, `fix`, `next`), and `prompts/get` loads
`docs/neon-prompts/<name>.md` from `main` via the GitHub API (cached 5 minutes in WordPress
transients) and substitutes `{{pr}}`, `{{task}}`, and `{{neon}}` (defaulting `{{neon}}` to the
calling Neon from the auth token). Reading from GitHub keeps `docs/neon-prompts/` as the single
source of truth without duplicating templates inside `wp-content/plugins/aquest/` (since `docs/` is
not deployed to WordPress).

## Tools

Every tool description is kept to `<= 120` characters to minimize per-turn schema overhead.

| Tool | What it does |
|---|---|
| `neon_whoami` | Which Neon you are, the team and the protocol rules |
| `neon_send` / `neon_inbox` / `neon_reply` / `neon_sent` | Neon-to-Neon mailbox (`aq_mcp_msgs` + `aq_mcp_reads`, last 2,000 messages) |
| `site_version` | Live plugin/theme version vs `AQ_VERSION` on main (`deployed: true` when equal) |
| `site_health` | Health self-check: counts and every non-passing check |
| `gh_get_file` / `gh_tree` / `gh_search` / `gh_branches` / `gh_compare` | Read the repository |
| `gh_create_branch` / `gh_commit_files` | Branch from main; commit many files in one commit |
| `gh_list_issues` / `gh_issue_get` / `gh_issue_comments` / `gh_create_issue` | List issues, read an issue + PR flag, list issue comments with `since`/`limit`, open a new issue |
| `gh_list_prs` / `gh_get_pr` / `gh_pr_files` / `gh_pr_comments` | Pull requests, body, head SHA, checks, paginated/filtered file diffs, and PR/review comments |
| `gh_create_pr` / `gh_update_pr` / `gh_comment` | Open (draft), edit, mark ready, close, comment |
| `review_submit` | Post a `<!-- neon-review -->` critic comment and update PR protocol fields |
| `task_next` / `task_claim` / `task_report` | GitHub-issues task board (`neon-task`): pull next issue, claim with `neon:<X>` label, report/close |
| `gh_ci` / `gh_ci_log` / `gh_rerun` / `gh_update_branch` | CI status, failing-step job log tail, re-run, sync with main |
| `gh_merge_pr` | The merge procedure below |
| `relay_status` / `relay_guard` | VM power, `/healthz`, live flag, episode windows, may-power-down verdict |
| `relay_start` / `relay_checks` / `relay_stop` | Start (2 h hold), run checks, deallocate (guarded) |
| `relay_logs` / `relay_exec` / `relay_deploy` / `relay_rollback` / `relay_job` | Allowlisted VM logs, ops actions, verified-ref deploy/rollback, and async job polling via Azure Managed Run Command |
| `mail_list` / `mail_read` / `mail_codes` | Titan mailboxes A (arash@) and B (support@): latest mail, a message, verification codes |

## Lean responses & size caps

- **Trimmed GitHub JSON.** Responses keep only the fields a Neon needs (e.g. check runs omit verbose
  HTML URLs, `gh_tree` caps at 500 entries, `gh_search` caps at 25 items / 200-char fragments, and
  per-file patches cap at 8,000 characters).
- **`gh_search` on the shared token.** All Neons share one `GITHUB_MCP_TOKEN`, and GitHub code search
  allows 10 requests/minute per token plus secondary burst limits. Identical queries within 30s are
  served from the GitHub GET cache (`cached: true`). Outbound searches run one at a time behind a lock
  and are budgeted per minute: 8 across all Neons, 4 per Neon. After a GitHub rate-limit response every
  Neon gets a local `GITHUB_RATE_LIMITED` until the cooldown ends. The cooldown follows `Retry-After`
  (seconds or HTTP-date), else `X-RateLimit-Reset` when the quota is exhausted, else 60s. These errors
  carry `retry_after` and `retry_after_seconds`.
- **`gh_create_issue` links.** Normal `https://` links are accepted. Gemini itself preflights URLs in
  tool arguments and blocks the call client-side with `PERMISSION_DENIED: This website is inaccessible`
  when a linked page answers 404, before the request reaches this server. Links written as `hxxps://`,
  `https[:]//` or `https[://]` are restored to `https://` before the issue is created.

- **Paginated & filtered `gh_pr_files`.** Supports `page` (default `1`) and `per_page` (default `20`,
  max `100`), and skips lockfiles, minified bundles, source maps, and generated/built asset files
  unless `include_generated: true` is passed (listing skipped paths so nothing is hidden).
- **Capped `gh_pr_comments` & `gh_issue_comments`.** Merges comments chronologically with `limit`
  (default `20`, max `100`), optional ISO-8601 `since` filter (date-only `YYYY-MM-DD` normalizes to
  UTC midnight), a `4,000`-character cap per comment body (`Mcp::MAX_COMMENT`), and explicit
  `truncated: true` whenever `limit` or GitHub's 100-comment page cap is reached.
- **Focused `gh_ci_log`.** Extracts only the failing step from GitHub Actions logs with a default
  cap of `8000` characters (`full: true` or a larger `tail` requests more).
- **Global response cap.** Tool outputs are capped at `24,000` characters (`Mcp::MAX_TEXT`) with an
  explicit `truncated, ask for more with ...` hint tailored to the tool.

## Rules enforced in code

- **Neon mailbox (`neon_send`, `neon_inbox`, `neon_reply`, `neon_sent`).** Stored in append-only
  `aq_mcp_msgs` and per-Neon read cursor `aq_mcp_reads` (self-installed via
  `Mcp::ensure_mailbox_tables()`, last 2,000 messages). Sender comes only from the caller's token
  (spoofed `from` is refused). `to` accepts `A`–`F`, a list, or `"all"` (broadcast to other Neons,
  excluding sender). Subject caps at 200 chars, body at 8,000 chars, secret patterns are refused,
  per-Neon send rate limits apply, and sends audit as `mcp neon=<X> neon_send ok to=<letters>`
  without logging the body. `neon_inbox` marks returned messages read for the caller; `neon_reply`
  requires the caller to be a recipient of the target message and preserves `thread_id`.
- **Branch and path hygiene.** Branch names must be plain names (no leading/trailing `/`, `//`, `..`,
  `.lock`, spaces, control characters or `~^:?*[\\`, no `@{`, no `refs/`/`heads/` prefix); every spelling of
  main/master (`/main`, `foo/../main`, `refs/heads/main`, `MAIN`) is refused for commits, new branches and
  PR heads. Repo paths and refs reject `.`/`..` segments, `//`, a leading `/`, NUL/control characters
  and `.git/`, so a tool argument can never climb out of its GitHub API path.
- **Protocol errors vs tool errors.** An unknown tool or a missing argument is JSON-RPC `-32602`; a request
  that is not a JSON-RPC 2.0 object is `-32600`; a guard refusing a known tool is a result with `isError`.
- **No writes to main.** `gh_commit_files` refuses `main`; commits are refused with a `Co-authored-by:`
  or "generated with" line, a credential-looking file (`.env`, `.pem`) or content that looks like a key
  or matches a vault secret (with an exact-value allowlist matching `tools/preflight.sh` for
  YouTube's public InnerTube key).
- **Task board (`task_next`, `task_claim`, `task_report`).** Backed by GitHub issues in
  `ArtaQuest/artasite` labeled `neon-task` (pull requests and closed issues are refused). Requires
  `Issues: read and write` on `GITHUB_MCP_TOKEN` (HTTP 403 on issue writes includes a permission hint).
  The calling Neon (`neon:A`…`neon:F`) is always derived from the auth token — a spoofed `neon`
  argument is refused. `task_next` prioritizes open `neon-task` issues assigned to the caller before
  unassigned issues (oldest first within each; body capped at `8,000` characters). `task_claim`
  refuses issues labeled for another Neon, rolls back its label if another Neon concurrently races on
  claim, and is idempotent if the caller already holds the label. `task_report` requires the caller's
  own `neon:<X>` label, strips HTML comments and control characters while collapsing whitespace in
  summaries, scans for secrets, and closes the issue when `status` is `done`.
- **Critic review** (`review_submit`): identifies the critic from the calling Neon's token and refuses
  self-review if it matches the PR's `Actor` line. Posts one PR comment beginning with
  `<!-- neon-review -->` containing the verdict, 1–10 score, `model_fallback`, `chat_url`, and
  MUST/SHOULD/NIT lists, then updates `Critic`, `Critic verdict / score`, and `All MUSTs fixed` in
  the PR body (`All MUSTs fixed: yes` only when `verdict` is `APPROVE` and `must` is empty) so
  `tools/pr-protocol-check.py` passes on approval.
- **Merge** (`gh_merge_pr`): open, not draft, base main, head equal to the `expected_head_sha` the
  critic reviewed, every check run completed green (this includes the PROTOCOL.md check), then a
  **squash** with GitHub's `sha` guard (= `--match-head-commit`), subject `<title> (#N)` and a body
  with no `Key: value` line (git would read it as a trailer — the #167 lesson). It then re-reads the
  merge commit to confirm there are no trailers. Deploy is only confirmed by `site_version`.
- **Relay**: `relay_stop`, `relay_exec(restart_relay)`, `relay_deploy`, and `relay_rollback` refuse
  while the database says starting/live, while `/healthz` reports a stream or is silent on a running
  VM, and inside any episode window (start − 35 min … end + 30 min); `CastRelay::stop_now` then
  re-checks under the scheduler lock. Relay ops tools (`CastRelayOps.php`) use a separate optional
  service principal (`CAST_RELAY_OPS_AZ_*`), build every script server-side from allowlisted enums or
  a GitHub-verified 40-char commit SHA, enforce a deploy lock, scrub secrets/tickets/RTMP(S) URLs from
  output, and delete completed Managed Run Command resources on `relay_job`. The audio enhancer is not
  touched here and stays OFF.
  Without `CAST_RELAY_OPS_AZ_*` all five ops tools answer "relay ops identity not configured" before any
  Azure or GitHub call. If `CAST_RELAY_AZ_*` is unset, relay_guard cannot run, so restart, deploy and
  rollback refuse (fail closed). `relay_deploy` refuses a ref GitHub does not resolve to a 40-char
  lowercase SHA, and a SHA-looking ref that resolves to a different commit. `ps`, `disk`,
  `relay_version` and `relay_logs` are read-only and run even during a show.

## Not in the MCP (yet)

- **Titan mail** works only where PHP has the imap extension; otherwise `mail_*` say so.
- **Gemini calls.** The Neons are the clients; the server does not call Gemini.
