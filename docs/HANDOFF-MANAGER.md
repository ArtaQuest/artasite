# Handoff: manager of the Neon team (ArtaQuest/artasite)

Written 2026-12-16, 17:05 and refreshed 2026-12-18, 14:58 (Europe/Istanbul) by ArtaSite, the outgoing manager, for whoever
takes over as manager of the Neon team on ArtaQuest/artasite (artaquest.com).
The owner is Arash (GitHub artafather, time zone Europe/Istanbul).

This page is the manager's map. The detail lives in the files it links to; read those, don't
re-derive:

| Read | For |
|---|---|
| [docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md) | the product, architecture, relay VM rules (section 3), Neon Google sign-in and recovery (section 7.1), deploy and merge convention (section 6), older open items (section 9), quick commands (section 11) |
| [docs/NEON-TEAM.md](NEON-TEAM.md) | the Neon team process: managers, lanes, PR body fields, fix rounds, version numbering, merge checklist |
| [docs/neon-prompts/](neon-prompts/) | the short prompt templates: actor.md, critic.md, fix.md, next.md |
| [PROTOCOL.md](../PROTOCOL.md) | the mandatory Actor/Critic protocol |
| [CONTRIBUTING.md](../CONTRIBUTING.md) | commit rules and the squash-merge note |
| [docs/SECRETS.md](SECRETS.md) | the AQ Security vault: secret names only |
| [docs/runbooks/](runbooks/) | Go-live E2E and live-check runbooks |

State below was checked live on 2026-12-18 14:58 (Europe/Istanbul) while finalizing the handoff:

- origin/main HEAD: `8a31011`
- main plugin version: `1.25.123`, theme `1.8.249`
- live: `{"plugin":"1.25.123","theme":"1.8.249"}`
- next free versions: plugin `1.25.124` (PR #311 takes `1.25.124` if plugin PHP or web bundle changes), theme `1.8.250`

Re-check before acting:

    git fetch origin && git log --oneline -1 origin/main
    gh issue list -R ArtaQuest/artasite --state open --label neon-task --json number,title,labels
    gh pr list -R ArtaQuest/artasite --state open
    curl -s "https://artaquest.com/wp-json/aq/v1/version?cb=$(date +%s)"

## 1. The manager role

The manager is only a relay between Arash and the Neons.

- The Neons (Gemini accounts) do the building, investigating, reviewing and testing. The
  manager writes no product code.
- The manager assigns work evenly through GitHub issues labelled neon-task plus neon:A ..
  neon:F.
- Every issue has an Actor and a different Neon as Critic. The issue body starts with the line

      **Assignment:** Actor Neon X, Critic Neon Y.

- When the Actor's PR opens, the Critic gets a separate Critic issue (labelled neon-task and
  neon:<critic letter>).
- Neons pull their next issue through the ArtaSite MCP (task_next, task_claim, task_report),
  or from the "run your next task" prompt in docs/neon-prompts/next.md.
- Neons coordinate directly through the Neon mailbox (`neon_inbox`, `neon_send`,
  `neon_reply`) over ArtaSite MCP (live since plugin `1.25.113`,
  [#216](https://github.com/ArtaQuest/artasite/pull/216)); every Neon calls `neon_inbox` at
  the start of each job.
- Keep all six Neons busy. Send short prompts, use "Always allow" where Gemini offers it,
  wake on events instead of polling, and stay quiet when nothing is new (docs/NEON-TEAM.md
  section 6). Check results with one-line gh queries, not screenshots or long logs.
- Spread Actor and Critic roles fairly. As of 2026-12-18 every active issue has its roles
  tracked on the board (see section 9).

## 2. Neon accounts

The six Neons, with the browser slots as of 2026-12-30. Sign them in in this order:

| Neon | Google account | Browser slot | Note |
|---|---|---|---|
| F | `arash.ashrafnejad@gmail.com` | `/u/0` | |
| A | `arash@artaquest.org` | `/u/1` | |
| B | `support@artaquest.org` | `/u/2` | Never `support.artaquest@gmail.com` |
| D | `arash.asn94@gmail.com` | `/u/3` | |
| E | `artafather@gmail.com` | `/u/4` | |
| C | `arash.ashra@gmail.com` | `/u/5` | Needs a **2-Step phone approval**: ask Arash to tap **Yes** on his Galaxy Z Flip7, and wait up to 3 minutes. Do **not** click "Try another way". |

Each Neon runs **2 jobs at a time (12 in total)**, one Gemini chat per job.

Browser slot numbers follow sign-in order and change whenever an account signs out and back
in, so confirm the email in the account switcher rather than relying on slot numbers
([docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md) section 7.1). `/u/0` is Neon F
(`arash.ashrafnejad@gmail.com`), a working Neon account like the other five.

Neon C can need a 2-Step phone approval at sign-in (see
[docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md) section 7.1).

## 3. Using a Neon's Gemini chat

- Use **Chat mode**, model **"Deeper analysis - Neon"** (Helium off), and attach the **@ArtaSite MCP**
  chip to every message (type `@` in the prompt box and pick the "ArtaSite MCP" chip). Do not use
  the old Task pill or the `+` menu; they do not attach ArtaSite MCP.
- Call `neon_inbox` at the start of each job and coordinate with other Neons via `neon_send`
  / `neon_reply` (the Neon mailbox is live since plugin `1.25.113`,
  [#216](https://github.com/ArtaQuest/artasite/pull/216)).
- MCP endpoint: `https://artaquest.com/wp-json/aq/v1/mcp/<token>` (HTTP). Do not use stdio or
  the Cloudflare tunnel.
- Use a NEW chat for each critic round. The Actor and the Critic must be different Neons,
  and the same Critic re-verifies fix rounds.
- Keep prompt files ASCII.
- Only one browser session drives the desktop at a time.

### Checkpoint workflow (long tasks)

- Neons start each job with `task_context` (issue + comments + matching open PR) and prefer `gh_get_files` for batched reads and `gh_patch_files` (with `expected_head_sha`) for targeted edits.
- About every **25 MCP tool calls** (when `_advisory` appears in a tool response), the Neon calls `task_checkpoint` to save progress on the GitHub issue and ends its reply with `Continue needed — checkpoint saved.`
- When you see that checkpoint message in a Neon's chat, send `Continue` in the same chat so the Neon resumes cleanly without hitting Gemini's per-turn tool-call ceiling.
- Use `mcp_health` (or `neon_whoami`) to check GitHub token expiry, rate limits, and tool schema hash when diagnosing an MCP issue.

## 4. Credentials

- Any manager, on any platform or vendor, gets all six Neon logins through `tools/neon-creds.sh`,
  which reads them from the AQ Security vault. It writes `/home/box/.secrets/neon-google.env`
  (mode 600) with the variables `NEON_A_EMAIL` / `NEON_A_PASSWORD` ... `NEON_F_EMAIL` /
  `NEON_F_PASSWORD`. It needs gh logged in as artafather or ArtaCEO.
- AQ Security (wp-admin → AQ Security → Neon logins) is the master copy and stays write-only.
  When a Neon password changes, update it in AQ Security and rerun `tools/neon-creds.sh`.
- Never ask Arash for credentials unless this recovery fails (recovery order in
  [docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md) section 7.1).
- Never print, echo, log or commit secrets. Pass a password only into the browser sign-in
  field. This document names files and variables only.
- On the manager machine, `/workspace/artasite-mgr/clip.sh <LETTER>` (box-local script) copies the
  Neon's password without printing it: paste with Ctrl+V in the Google sign-in field, then run
  `clip.sh clear`.
- Some agent platforms (ArtaSite's current platform, for example) hide secret values from their browser tools; a manager on such a platform can't type passwords from the env file and should hand the Google sign-in to a manager or tool that can.
- Neon C can need Arash's 2-Step phone approval.

**Why sessions drop.** On 2026-12-30 every Google session was signed out at once. Most likely,
the box browser's egress switched between Arash's Mac (local egress) and the cloud network when his
Mac went offline, and Google saw the IP address jump. Keep the egress stable: keep the agent desktop app
open on the Mac, or turn the routing through the Mac off.

**WordPress admin login for managers**

1. Open `https://artaquest.com/wp-admin/` and choose **"Log in with WordPress.com"**. Use
   `arash@artaquest.org` and request the emailed login link (Google SSO to WordPress.com fails).
2. That mailbox is on Titan. Read it over IMAP at `imap.titan.email:993` (SSL) as
   `arash@artaquest.org`, using the `TITAN_PASSWORD` environment secret available to Arash's agents'
   Shell.
3. Read the newest WordPress.com mail titled **"Log in to WordPress.com"** and open its link in the
   browser to finish logging in.
4. **Never print, echo, log or commit the login link or the password.**

## 5. PROTOCOL Actor/Critic flow

- Every assignment has an Actor and a different Critic. The Critic lists MUST, SHOULD and
  NIT findings, a verdict and a score out of 10, and submits through review_submit.
- Fix rounds go back to the same Actor and are re-verified by the same Critic in a new chat.
- The PR body must contain, under "## Actor-Critic Protocol":
  - **Manager:** ArtaSite
  - **Actor:** Neon X (Gemini)
  - **Critic:** Neon Y (Gemini), different from the Actor
  - **Critic verdict / score:** SHIP, Approve or FIX-THEN-SHIP, with the score
  - **All MUSTs fixed:** yes
  - the Gemini chat links for every Actor and Critic round
- CI's actor-critic check (tools/pr-protocol-check.py) enforces these fields. It stays red
  until the Critic has approved.
- If Gemini fell back to another model, note it in the PR. If the fallback model was
  "Hydrogen", name Hydrogen in the PR body.
- Deadlock: if Actor and Critic still disagree after 2 fix rounds, escalate to artafather,
  whose decision is final.

## 6. Merge procedure

Recent merges on main are squash merges, as CONTRIBUTING.md describes.
gh pr merge --squash can add a Co-authored-by trailer of its own, which fails the gate, so
pass an explicit subject and body with no trailer:

    gh pr ready <N> -R ArtaQuest/artasite            # if the PR is still a draft
    gh pr merge <N> -R ArtaQuest/artasite --squash \
      --subject "<PR title> (#<N>)" \
      --body "<short summary: what changed, Actor, Critic, verdict; no trailer>"

Before merging, run the merge checklist in docs/NEON-TEAM.md section 11: Critic approved, all
MUSTs fixed, actor-critic and verify green, preflight green, no secrets, version correct.

After merging:

1. git fetch origin && git log -1 --format='%(trailers)' origin/main  (must be empty)
2. If plugin PHP or the web bundle changed, poll
   curl -s "https://artaquest.com/wp-json/aq/v1/version?cb=$(date +%s)" until it shows the
   new version. A green check is not a deploy.
3. Close the Actor and Critic issues if they are still open, and give any freed Neon its
   next task.

Only one merge at a time (docs/NEON-TEAM.md section 10).

### Plugin version reservations

`main` is at `1.25.123` (theme `1.8.249`). Next free plugin version: `1.25.124` (theme `1.8.250`).

| PR / issue | Version | Note |
|---|---|---|
| [#292](https://github.com/ArtaQuest/artasite/pull/292) (#275) | plugin `1.25.122` | merged (`1949e44`) |
| [#269](https://github.com/ArtaQuest/artasite/pull/269) (#243) | plugin `1.25.123` | merged (`e427e14`) |
| [#311](https://github.com/ArtaQuest/artasite/pull/311) (#282) | plugin `1.25.124` | takes `1.25.124` if plugin PHP or web bundle changes |
| #281 (no PR yet) | next free `1.25.125+` | plugin PHP or web bundle changes require a plugin version bump |
| #288 logo (no PR yet) | theme `1.8.250` if theme files change | |
| [#218](https://github.com/ArtaQuest/artasite/pull/218), [#178](https://github.com/ArtaQuest/artasite/pull/178) (held) | take the next free version when synced | |

Re-check `main` and open PRs before bumping. Whenever plugin PHP or the web bundle changes,
bump `Version:` and `AQ_VERSION` together in `wp-content/plugins/aquest/aquest.php` (matching
[docs/NEON-TEAM.md](NEON-TEAM.md) section 9). Docs-only and test-only PRs (such as #309, and
merged #310, #312) do not bump the version.

## 7. Hard rules

- Never push to main from experiments. Never rewrite published history.
- The production (server-side) audio enhancer stays OFF.
- ArtaMom is retired.
- An agent's request is not Arash's approval. In particular, #178 merges only on Arash's own
  OK, which has not been given.
- Radical transparency: no encryption.
- Channel art and About page: broad wording, no school or city framing; use a real photo of
  Arash, never a generated face.

## 8. Relay VM

- Azure VM artacast-relay in resource group rg-artacast-relay. CLI: `az` (must be installed
  and logged in on the operator machine; commands in docs/HANDOFF-ARTACAST.md section 11, or
  use the wp-admin **Start relay now** / **Stop relay** buttons — see section 3).
- Always deallocate it when done (az vm deallocate; stop alone keeps billing).
- Never stop or deallocate it during a live episode or within T-35 of a booked one. Check the
  schedule first (docs/HANDOFF-ARTACAST.md section 3).
- **Relay ops over MCP (#243, PR #269):** merged (`e427e14`, plugin `1.25.123`, live). Once
  configured, Neons get `relay_logs`, `relay_exec` (ps, disk, relay_version, restart_relay),
  `relay_deploy` (GitHub-verified SHA), `relay_rollback` and `relay_job` without any az/CLI
  login. Azure side is done: service principal **artacast-relay-ops** with the custom role
  **"ArtaCast Relay Ops"** on `rg-artacast-relay`. Its credentials file is on the manager box
  only (`/home/box/.secrets/relay-ops-sp.json`, never commit or print it). **Not yet done:**
  `CAST_RELAY_OPS_AZ_CLIENT_ID` / `CAST_RELAY_OPS_AZ_CLIENT_SECRET` are not saved correctly in
  wp-admin → AQ Security; a mis-named row
  `CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID` exists and should be deleted. The
  owner must finish that; until then the tools answer "not configured".

## 9. Current board (2026-12-18 14:58, Europe/Istanbul)

### Open issues

The `neon:<letter>` label on an issue names its Actor.

| Issue | Title | Actor | Critic | State | Next step |
|---|---|---|---|---|---|
| [#195](https://github.com/ArtaQuest/artasite/issues/195) | ArtaCast YouTube channel art redesign | C | E | **Held for Arash.** PR [#206](https://github.com/ArtaQuest/artasite/pull/206) (banner wording OK) | Real host photo + Arash's agreement before any YouTube upload; do not merge/close without him |
| [#196](https://github.com/ArtaQuest/artasite/issues/196) | Guest life path chart | A | B | **Held for Arash.** PR [#218](https://github.com/ArtaQuest/artasite/pull/218), Critic B APPROVE, CONFLICTING with `main` | Arash's plot approval, then sync with `main` and take the next free plugin version |
| [#281](https://github.com/ArtaQuest/artasite/issues/281) | call UI/UX: mobile-first video conferencing (owner request) | D | C | branch `call-mobile-ui-281`, last commit `7712c09` (Dec 17 16:56), no PR; likely stalled | Push Neon D to finish and open the PR; coordinate shared files with #282 / PR #311 |
| [#282](https://github.com/ArtaQuest/artasite/issues/282) | call backend/media: mobile video conferencing (owner request) | C | D | PR [#311](https://github.com/ArtaQuest/artasite/pull/311) open (draft, `call-mobile-media-282`, head `528d4e4`, `verify` green, Critic D REQUEST CHANGES 3/10) | Neon C fix round (takes plugin `1.25.124` if plugin PHP or web bundle changes) → Neon D re-review |
| [#288](https://github.com/ArtaQuest/artasite/issues/288) | brand: redo the logo (owner request) | B | E | no branch, no PR | Symmetric mark; ring left rim purple `#A642FF` → right rim blue `#42A6FF`, smooth gradient; solid orange `#FFA642` A in the centre. Generate with `tools/brand-kit.py`, never hand-edit outputs; theme next free `1.8.250` |

### Open pull requests

| PR | Issue | Actor / Critic | State | Next step |
|---|---|---|---|---|
| [#178](https://github.com/ArtaQuest/artasite/pull/178) | pace meter (TEDx) | E / A | draft, critic APPROVE 9/10, conflicts (`1.25.83`) | **Only on Arash's own OK**; then sync and take the next free version |
| [#206](https://github.com/ArtaQuest/artasite/pull/206) | #195 | C / E | draft, held | Arash (photo + upload agreement) |
| [#218](https://github.com/ArtaQuest/artasite/pull/218) | #196 | A / B | draft, CONFLICTING, held | Arash (plot approval) |
| [#309](https://github.com/ArtaQuest/artasite/pull/309) | handoff docs (this doc) | manager / E | draft, docs-only, Critic E APPROVE 9/10 (refreshed for re-review) | Critic E re-review → merge |
| [#311](https://github.com/ArtaQuest/artasite/pull/311) | #282 (call media) | C / D | draft, `verify` green, Critic D REQUEST CHANGES 3/10 (takes `1.25.124` if plugin PHP or web bundle changes) | Neon C fix round → Neon D re-review |

Merged recently (Dec 17–18), newest first: #312 (#295 Search tests, `8a31011`, tests-only),
#310 (#306 ProfileSync tests, `3d506f2`, tests-only), #269 (#243 relay ops over MCP, `e427e14`,
plugin `1.25.123`), #292 (#275 founder byline, `1949e44`, plugin `1.25.122`), #308 (#307
AboutI18n tests), #305 (#304 Houses tests), #303 (#300), #302 (#299), #301 (#298), #297 (#296),
#294 (#293), #290 (#197 podium About photo, theme 1.8.249), #285 (#264), #291 (#289),
#287 (#286), #284 (#272), #283 (#280), #279 (#278), and earlier #256, #268, #274, #267, #246,
#270, #277, #273 (plugin 1.25.121), #263, #259.

### Gemini chat links

Active Gemini chat URLs (10 slots, A1…E2) are tracked in the manager's box-local state file
(`/workspace/artasite-mgr/shepherd-state.md`, latest section at the end), not committed here.

## 10. Held items and things only the owner / Arash can do

1. [#178](https://github.com/ArtaQuest/artasite/pull/178) pace meter: merge only on Arash's own OK (not given).
2. [#195](https://github.com/ArtaQuest/artasite/issues/195) / [#206](https://github.com/ArtaQuest/artasite/pull/206) channel art: Arash's agreement to the YouTube upload and a real photo of him (never a generated face); broad wording, no school or city names. Style reference on branch `neon-assets` (`docs/neon-assets/channel-art-reference.png`).
3. [#196](https://github.com/ArtaQuest/artasite/issues/196) / [#218](https://github.com/ArtaQuest/artasite/pull/218) life path: Arash must approve his plot (`docs/life-path/arash-example.svg`); the PR is CONFLICTING and needs a sync and a new version after approval. Rules: ask only for the years of lows; points alternate low/high (insert the opposite at the midpoint, also at birth and today); each high strictly above the previous; Arash's example: born 1994-02-15, lows 2002, 2014, 2026.
4. YouTube live streaming access: only the channel owner can click Request at https://studio.youtube.com/channel/UC07sb0Qs3heHGDgg5fgEk0Q/livestreaming. Then re-run the livestream E2E (go live ~3 min, stop, deallocate the relay VM).
5. "S8 speakers message": still undefined — ask Arash what it should say before anyone works on it.
6. `GITHUB_MCP_TOKEN` needs **Issues: Read and write** (fine-grained token); Neon `task_report` and issue comments return 403 until it is widened. Do not run `tools/mcp-tokens.sh --rotate` without the owner's OK.
7. #243 relay ops credentials: see section 8 — the owner must save `CAST_RELAY_OPS_AZ_CLIENT_ID` / `CAST_RELAY_OPS_AZ_CLIENT_SECRET` in wp-admin → AQ Security and delete the mis-named row.

## 11. Automation

- Routine **"ArtaSite Neon 24/7 monitor"** (runs every 15 min, ±7, from the outgoing manager's bot) keeps
  every Neon at 2 active jobs (10 total), pushes chats that stopped producing output, merges PRs that
  have a real Neon APPROVE plus green checks, and logs each run in `/workspace/artasite-mgr/shepherd-state.md`.
  Since the finalize note (Dec 17 21:12) it must not create new filler issues. The next manager should
  either take this routine over or set up an equivalent one.
- Older routines "Neon PR opened in artasite" and "ArtaSite board check" may still exist; check whether
  they are enabled after the handover so they do not double-assign.

## 12. Gotchas

- AQ Security Copy/Reveal: a manager logged in to wp-admin can read the Neon passwords on
  AQ Security (Neon logins). Each NEON_GOOGLE_U*_PASSWORD row has Copy (to the clipboard, not
  shown) and Reveal (shown for up to 30 seconds). Only these rows can be read; reads are
  audit-logged and limited to 30 per hour per user. tools/neon-creds.sh also works.

- Google shows an "unusual traffic" page (429) on bursts of new tab loads; reuse open tabs, solve the
  captcha if offered, and space out navigations.
- Neons commit through MCP `gh_commit_files`, which needs whole-file content: large files such as
  `src/Mcp.php` or `tools/test-mcp.php` are too big, so patches there need a git-capable worker
  (the manager's box clone).
- The MCP cannot always read issue bodies (token scope); paste the issue text into the prompt.
- Gemini stops after its per-turn tool limit; reply "Continue".
- CI `verify`'s "Changed PHP carries a version bump" gate diffs against the previous push on the branch;
  a second push that changes plugin PHP without moving the version fails even if the branch is already
  above `main`.
- Preflight drift guards: every new `wp-content/plugins/aquest/tools/test-*.php` must be wired with
  `run_aq_php_test` (alphabetical), every new artaquest-web `*.test.ts` must be in
  `artaquest-web/package.json` scripts.test **and** in `tools/preflight.sh` (`run_web_unit_test`).
  When syncing branches, keep every `run_aq_php_test` line from both sides.
- Google SSO to WordPress.com fails; use the Titan login link (section 4).
- "Neon" means the Gemini accounts, not Neon Postgres.
- Production `/version` lags `main` by a few minutes after a merge; check with a cache-buster
  (`https://artaquest.com/wp-json/aq/v1/version?t=$(date +%s)`).
- Arash's own email is on Titan; `arash.ashrafnejad@gmail.com` (`/u/0`) is Neon F and should be signed in with the other Neons.
