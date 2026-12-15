# ArtaSite MCP server

A [Model Context Protocol](https://modelcontextprotocol.io) server inside the aquest plugin, so the five
Neons (Gemini, see [NEON-TEAM.md](NEON-TEAM.md)) can work on this repository, the site and the ArtaCast
relay directly, 24/7, with no bot box in the loop. Code: `wp-content/plugins/aquest/src/Mcp.php`.
Tests: `wp-content/plugins/aquest/tools/test-mcp.php` (run by `tools/preflight.sh`).

## Endpoint

| | |
|---|---|
| URL (header auth) | `https://artaquest.com/wp-json/aq/v1/mcp` with `Authorization: Bearer <token>` or `X-AQ-MCP: <token>` |
| URL (token in the path) | `https://artaquest.com/wp-json/aq/v1/mcp/<token>` — for clients that take only a URL |
| Transport | Streamable HTTP, **stateless**, JSON responses (no SSE). `POST` only; `GET` answers 405. |
| Protocol versions | `2025-06-18` (default), `2025-03-26`, `2024-11-05` |
| Methods | `initialize`, `ping`, `tools/list`, `tools/call`, empty `resources/list` / `prompts/list`; notifications → 202 |

**Gemini** (gemini.google.com → Developer Mode → *Connect to an MCP server*) asks for an `https://`
**MCP Server URL** and, under *Additional settings → Show more*, only for **OAuth** client credentials.
It has no field for a header, so each Neon uses the **path form**: its own URL with its own token,
and leaves the OAuth fields empty.

## Auth

- One token per Neon, A–E. The token says which Neon is calling; every call is audited as
  `mcp neon=<letter> <tool> ok|error` in the Watchdog log — never arguments, never a secret.
- The site stores **only SHA-256 hashes**, in the vault secret `MCP_NEON_TOKEN_HASHES`
  (`A:<hex>,B:<hex>,C:<hex>,D:<hex>,E:<hex>`). Unset = every call answers 401.
- Mint on the bot box with `tools/mcp-tokens.sh`: tokens go to `/home/box/.secrets/artasite-mcp.env`
  (`ARTASITE_MCP_TOKEN_A` … `_E`, mode 600); the script prints only the hashes line to paste into
  wp-admin → AQ Security. `--rotate` mints all five again (each Neon then reconnects).
- HTTPS only, `Cache-Control: no-store`, 600 calls/hour per IP, 20 failed logins/hour per IP.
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
| `gh_*` | `GITHUB_MCP_TOKEN` — fine-grained, ArtaQuest/artasite only (contents, pull requests, actions: write; checks, metadata: read) |
| `relay_*` | the existing `CAST_RELAY_AZ_*` service principal (role "ArtaCast Relay Power": read, start, restart, deallocate) |
| `mail_*` | `MAIL_TITAN_PASSWORD`, over IMAP (`imap.titan.email:993`) — needs PHP's imap extension on the host |

Tool output is scrubbed of those values before it leaves.

## Tools

| Tool | What it does |
|---|---|
| `neon_whoami` | Which Neon you are, the team and the protocol rules |
| `site_version` | Live plugin/theme version vs `AQ_VERSION` on main (`deployed: true` when equal) |
| `site_health` | Health self-check: counts and every non-passing check |
| `gh_get_file` / `gh_tree` / `gh_search` / `gh_branches` / `gh_compare` | Read the repository |
| `gh_create_branch` / `gh_commit_files` | Branch from main; commit many files in one commit |
| `gh_list_prs` / `gh_get_pr` / `gh_pr_files` | Pull requests, their body, head SHA and checks |
| `gh_create_pr` / `gh_update_pr` / `gh_comment` | Open (draft), edit, mark ready, close, comment |
| `gh_ci` / `gh_ci_log` / `gh_rerun` / `gh_update_branch` | CI status, job logs, re-run, sync with main |
| `gh_merge_pr` | The merge procedure below |
| `relay_status` / `relay_guard` | VM power, `/healthz`, live flag, episode windows, may-power-down verdict |
| `relay_start` / `relay_checks` / `relay_stop` | Start (2 h hold), run checks, deallocate (guarded) |
| `mail_list` / `mail_read` / `mail_codes` | Titan mailboxes A (arash@) and B (support@): latest mail, a message, verification codes |

## Rules enforced in code

- **Branch and path hygiene.** Branch names must be plain names (no leading/trailing `/`, `//`, `..`,
  `.lock`, spaces, control characters or `~^:?*[\\`, no `@{`, no `refs/`/`heads/` prefix); every spelling of
  main/master (`/main`, `foo/../main`, `refs/heads/main`, `MAIN`) is refused for commits, new branches and
  PR heads. Repo paths and refs reject `.`/`..` segments, `//`, a leading `/`, NUL/control characters
  and `.git/`, so a tool argument can never climb out of its GitHub API path.
- **Protocol errors vs tool errors.** An unknown tool or a missing argument is JSON-RPC `-32602`; a request
  that is not a JSON-RPC 2.0 object is `-32600`; a guard refusing a known tool is a result with `isError`.
- **No writes to main.** `gh_commit_files` refuses `main`; commits are refused with a `Co-authored-by:`
  or "generated with" line, a credential-looking file (`.env`, `.pem`) or content that looks like a key
  or matches a vault secret.
- **Merge** (`gh_merge_pr`): open, not draft, base main, head equal to the `expected_head_sha` the
  critic reviewed, every check run completed green (this includes the PROTOCOL.md check), then a
  **squash** with GitHub's `sha` guard (= `--match-head-commit`), subject `<title> (#N)` and a body
  with no `Key: value` line (git would read it as a trailer — the #167 lesson). It then re-reads the
  merge commit to confirm there are no trailers. Deploy is only confirmed by `site_version`.
- **Relay**: `relay_stop` refuses while the database says starting/live, while `/healthz` reports a
  stream or is silent on a running VM, and inside any episode window (start − 35 min … end + 30 min);
  `CastRelay::stop_now` then re-checks under the scheduler lock. The audio enhancer is not touched here
  and stays OFF.

## Not in the MCP (yet)

- **Deploying the relay image.** The service principal deliberately cannot run commands on the VM, so
  "Updating the relay" (docs/ARTACAST.md) still needs `az vm run-command` from a logged-in machine.
- **Titan mail** works only where PHP has the imap extension; otherwise `mail_*` say so.
- **Gemini calls.** The Neons are the clients; the server does not call Gemini.
