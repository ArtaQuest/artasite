# Handoff: manager of the Neon team (ArtaQuest/artasite)

Written 2026-12-16, 17:05, refreshed 2026-12-18, 14:58 and again 2026-12-22, 11:10 (Europe/Istanbul) by ArtaSite, the outgoing manager, for whoever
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

State below was checked live on 2026-12-22 11:10 (Europe/Istanbul) while finalizing the handoff:

- origin/main HEAD before this docs refresh: `3110c16` (PR #330, #320 admin dev dashboard)
- main plugin version: `1.25.132`, theme `1.8.249`
- live: `{"plugin":"1.25.132","theme":"1.8.249"}`
- next free versions: plugin `1.25.133`, theme `1.8.250`
- The plain `/wp-json/aq/v1/version` URL is CDN-cached (on Dec 22 it still showed `1.25.124` after
  `1.25.127` was live), so always add a cache-buster: `?cb=$(date +%s)`.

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
  neon:E.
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
- Keep all five Neons busy. Send short prompts, use "Always allow" where Gemini offers it,
  wake on events instead of polling, and stay quiet when nothing is new (docs/NEON-TEAM.md
  section 6). Check results with one-line gh queries, not screenshots or long logs.
- Spread Actor and Critic roles fairly. Every active issue has its roles tracked on the board
  (see section 9). The `neon:<letter>` label should name the current Actor; when it does not,
  the Neon's `task_report` is refused (see the label notes in section 9).

## 2. Neon accounts

| Neon | Google account | Last known browser slot |
|---|---|---|
| A | arash@artaquest.org | `/u/1` |
| B | support@artaquest.org | `/u/0` (Chrome has a stale saved password; ignore it) |
| C | arash.ashra@gmail.com | `/u/4` (do not click "Try another way" at sign-in) |
| D | arash.asn94@gmail.com | `/u/2` |
| E | artafather@gmail.com | `/u/3` |

Each Neon runs **2 jobs at a time (10 in total)**, one Gemini chat per job.

Browser slot numbers follow sign-in order and change whenever an account signs out and back
in, so confirm the email in the account switcher rather than relying on slot numbers
([docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md) section 7.1). Never touch
`arash.ashrafnejad@gmail.com` (Arash's own account).

Neon C can need a 2-Step phone approval at sign-in (see section 7.1).

## 3. Using a Neon's Gemini chat

- Use **Chat mode**, model **"Deeper analysis - Neon"**, and attach the **@ArtaSite MCP**
  chip to each message (type `@` in the prompt box and pick the "ArtaSite MCP" chip).
- Call `neon_inbox` at the start of each job and coordinate with other Neons via `neon_send`
  / `neon_reply` (the Neon mailbox is live since plugin `1.25.113`,
  [#216](https://github.com/ArtaQuest/artasite/pull/216)).
- MCP endpoint: `https://artaquest.com/wp-json/aq/v1/mcp/<token>` (HTTP). Do not use stdio or
  the Cloudflare tunnel.
- Use a NEW chat for each critic round. The Actor and the Critic must be different Neons,
  and the same Critic re-verifies fix rounds.
- Keep prompt files ASCII.
- Only one browser session drives the desktop at a time.

## 4. Credentials

- Get the Neon logins only through tools/neon-creds.sh, which reads them from the AQ
  Security vault. It writes /home/box/.secrets/neon-google.env (mode 600) with the variables
  NEON_A_EMAIL / NEON_A_PASSWORD ... NEON_E_EMAIL / NEON_E_PASSWORD. It needs gh logged in as
  artafather or ArtaCEO.
- Never ask Arash for credentials unless neon-creds.sh fails (recovery order in
  docs/HANDOFF-ARTACAST.md section 7.1).
- Never print, echo, log or commit secrets. Pass a password only into the browser sign-in
  field. This document names files and variables only.
- Pass a password only by clipboard: `/workspace/artasite-mgr/clip.sh <LETTER>` (box-local
  script on the manager machine; copies the Neon's password without printing it), paste with
  Ctrl+V in the Google sign-in field, then run `clip.sh clear`.
- Usually A and E can be re-signed by the manager; B, C and D often need Arash's phone approval.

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

Write Actor and Critic inline in a sentence inside the body. Do not put `Actor: ...` or
`Critic: ...` on their own lines at the end of the body: git parses those lines as trailers, and
`git log -1 --format='%(trailers)'` is then not empty (this happened on `abf6005`, PR #327).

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

`main` is at `1.25.132` (theme `1.8.249`). Next free plugin version: `1.25.133` (theme `1.8.250`).

| PR / issue | Version | Note |
|---|---|---|
| [#325](https://github.com/ArtaQuest/artasite/pull/325) (#321) | plugin `1.25.124` | merged (`5e94b0f`) |
| [#327](https://github.com/ArtaQuest/artasite/pull/327) (#317) | plugin `1.25.127` | merged (`abf6005`) |
| [#331](https://github.com/ArtaQuest/artasite/pull/331) (#319) | plugin `1.25.128` | merged (`1b97c99`) |
| [#330](https://github.com/ArtaQuest/artasite/pull/330) (#320) | plugin `1.25.132` | merged (`3110c16`); `1.25.129`-`1.25.131` were skipped because open branches already carried them |
| [#328](https://github.com/ArtaQuest/artasite/pull/328) (#323) | branch has `1.25.129` | stale (below `main`); re-bump above `main` when syncing |
| [#333](https://github.com/ArtaQuest/artasite/pull/333) (#318) | branch has `1.25.129` | stale (below `main`); re-bump above `main` when syncing |
| [#329](https://github.com/ArtaQuest/artasite/pull/329) (#322) | branch has `1.25.131` | stale (below `main`); re-bump above `main` when syncing |
| [#332](https://github.com/ArtaQuest/artasite/pull/332) (#315) | branch has `1.25.126` | stale; re-bump above `main` when syncing |
| [#311](https://github.com/ArtaQuest/artasite/pull/311) (#282) | branch has `1.25.124` | stale; re-bump above `main` when syncing |
| [#324](https://github.com/ArtaQuest/artasite/pull/324) (#281), [#316](https://github.com/ArtaQuest/artasite/pull/316) (#288) | branch has `1.25.123`; theme `1.8.250` if theme files change | coordinate the theme bump between the two |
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
- Status on 2026-12-22 11:10 (Europe/Istanbul): `artacast-relay` is **VM deallocated**.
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

## 9. Current board (2026-12-22 11:10, Europe/Istanbul)

### Merged during this manager shift (Dec 20-22)

| PR | Issue | Squash on `main` | Actor / Critic | Notes |
|---|---|---|---|---|
| [#325](https://github.com/ArtaQuest/artasite/pull/325) | #321 about hero framing + CTA | `5e94b0f` (Dec 20 18:52) | E / A, Approve 9/10 | plugin `1.25.124`; no trailers |
| [#326](https://github.com/ArtaQuest/artasite/pull/326) | #313 arta-brain Gemini API + key rotation | `5e75a55` (Dec 22 09:57) | A / E, Approve 9/10 | arta-brain only, no plugin/web change; no trailers |
| [#327](https://github.com/ArtaQuest/artasite/pull/327) | #317 feed UI/UX | `abf6005` (Dec 22 10:23) | B / D, Approve 9/10 | plugin `1.25.127`; **`abf6005` has `Actor:`/`Critic:` lines that git parses as trailers** (no `Co-authored-by`); left as is because fixing needs a history rewrite |
| [#331](https://github.com/ArtaQuest/artasite/pull/331) | #319 birthday numerology default avatar | `1b97c99` (Dec 22 10:32) | B / E, Approve 9/10 | plugin `1.25.128`; no trailers |
| [#330](https://github.com/ArtaQuest/artasite/pull/330) | #320 admin Neon dev dashboard | `3110c16` (Dec 22 11:04) | B / D, Approve 9/10 | plugin `1.25.132`, live; no trailers; see note below |

PR #330 note: Critic D approved `e3be613`, which conflicted with `main`. The manager merged
`origin/main` into `neon-b/neon-dev-dashboard-320` (merge commit `3a6f2b7`, kept `1.25.130` and both
`submit-guard` and `neon-activity-utils` test entries). That sync brought `main`'s `Verify.php`
change into the branch without moving the version, so CI `verify` failed its "Changed PHP carries a
version bump" gate, which compares against the previous push. A follow-up commit `2aed0a7` moved
`Version:` and `AQ_VERSION` to `1.25.132`; `verify` and `actor-critic` then went green and the PR
was squash-merged. Expect the same gate on any sync merge that touches plugin PHP.

### Open issues

The `neon:<letter>` label on an issue should name its Actor. 9 open `neon-task` issues: 7 non-held
and 2 held.

| Issue | Title | Actor | Critic | Label | State | Next step |
|---|---|---|---|---|---|---|
| [#315](https://github.com/ArtaQuest/artasite/issues/315) | [P1] mcp: add gh_create_issue tool | E | A | neon:E | PR [#332](https://github.com/ArtaQuest/artasite/pull/332) | mechanical `Mcp.php` hook apply (box clone), then Critic A review |
| [#318](https://github.com/ArtaQuest/artasite/issues/318) | [P2] @arta canonical handle | B (issue body still says C) | D | neon:B (fixed Dec 22 10:37) | PR [#333](https://github.com/ArtaQuest/artasite/pull/333) | Critic D review in a new chat |
| [#322](https://github.com/ArtaQuest/artasite/issues/322) | [P2] YOU CAN default profile cover | B | C | neon:B | PR [#329](https://github.com/ArtaQuest/artasite/pull/329) | Critic C re-review |
| [#323](https://github.com/ArtaQuest/artasite/issues/323) | [P2] lyric video producer + public API | A (moved from D by the MILP) | E | **neon:D, should be neon:A** | PR [#328](https://github.com/ArtaQuest/artasite/pull/328) | fix round by A; relabel to neon:A so A's `task_report` is not refused |
| [#281](https://github.com/ArtaQuest/artasite/issues/281) | call UI/UX mobile-first | D | C | neon:D | PR [#324](https://github.com/ArtaQuest/artasite/pull/324) | mechanical box-clone relay |
| [#282](https://github.com/ArtaQuest/artasite/issues/282) | call backend/media mobile | C | D | neon:C | PR [#311](https://github.com/ArtaQuest/artasite/pull/311) | Actor C fix round |
| [#288](https://github.com/ArtaQuest/artasite/issues/288) | symmetric logo | B | E (issue) / D (PR reviews) | neon:B | PR [#316](https://github.com/ArtaQuest/artasite/pull/316) | mechanical box-clone relay |
| [#195](https://github.com/ArtaQuest/artasite/issues/195) | ArtaCast YouTube channel art redesign | C | E | neon:C | **Held for Arash.** PR [#206](https://github.com/ArtaQuest/artasite/pull/206) | real host photo + Arash's agreement before any YouTube upload; do not merge/close without him |
| [#196](https://github.com/ArtaQuest/artasite/issues/196) | Guest life path chart | A | B | neon:A | **Held for Arash.** PR [#218](https://github.com/ArtaQuest/artasite/pull/218) | Arash's plot approval, then sync and take the next free plugin version |

### Open pull requests

No open non-held PR is approved and mergeable right now. 10 open PRs: 7 non-held and 3 held.

| PR | Issue | Actor / Critic | Branch @ head | CI | Latest Neon review | Next step |
|---|---|---|---|---|---|---|
| [#329](https://github.com/ArtaQuest/artasite/pull/329) | #322 | B / C | `neon-b/default-profile-cover-322` @ `30eb2fc` | `verify` green | C REQUEST CHANGES 8/10 (Dec 22 10:08); B then bumped to `1.25.131` and reset `failedCoverSrc` in `30eb2fc` | sync with `main` (conflicts in `aquest.php`, `artaquest-web/package.json`, `tools/preflight.sh`; re-bump above `1.25.132`), then Critic C re-review in a new chat |
| [#333](https://github.com/ArtaQuest/artasite/pull/333) | #318 | B / D | `neon-b/arta-handle-318` @ `c16e167` | `verify` green, `actor-critic` red (pending) | not reviewed yet; the D review chat fell back to another model with 0 tool calls | sync with `main` (conflict only in `aquest.php` version lines), Critic D review in a new chat (reuse `/workspace/artasite-mgr/prompts/w3/D1-333.txt`) |
| [#328](https://github.com/ArtaQuest/artasite/pull/328) | #323 | A / E | `neon-a/lyric-video-323` @ `0b23ed5` | `verify` green, `actor-critic` red | E REQUEST CHANGES 7/10 (Dec 22 10:39): rate limit on public `render-spec`, lyric/title/artist size caps, early size check on data URIs in `stt()`, export/cleanup bugs in `LyricVideoStudio.tsx` (MediaRecorder fallback, audio in recording, blob URL revoke, play() rejection), URL scheme check and ffmpeg argument escaping in `tools/lyric_video_client.py` | fix round by Actor A, sync with `main` (conflicts in `package.json`, `App.tsx`, `preflight.sh`, `aquest.php`), then Critic E re-review |
| [#332](https://github.com/ArtaQuest/artasite/pull/332) | #315 (P1) | E / A | `mcp-create-issue-315` @ `aed9bd5` | `verify` red (`test-mcp-create-issue.php` fails: `Mcp.php` hook not applied) | none yet | **mechanical box-clone step:** apply Neon E's minimal 2-hunk `Mcp.php` diff from the PR body, sync with `main` (conflict in `aquest.php`), bump above `1.25.132`, run preflight; then Critic A review. E1 chat may still be generating |
| [#311](https://github.com/ArtaQuest/artasite/pull/311) | #282 | C / D | `call-mobile-media-282` @ `78e426a` | `verify` red (aquest PHP test drift guard), `actor-critic` red | D REQUEST CHANGES 6/10 (Dec 20) | Actor C fix round (C1 chat), sync with `main`, wire any new `test-*.php` into `tools/preflight.sh`, re-bump version; then Critic D re-review |
| [#324](https://github.com/ArtaQuest/artasite/pull/324) | #281 | D / C | `call-mobile-ui-281` @ `cf3b03b` | `verify` green, `actor-critic` red; MERGEABLE | C REQUEST CHANGES 6.5/10 (Dec 20) | **mechanical box-clone step:** apply the Actor's unified diff wiring helpers into `RoomCall.tsx` (2,169 lines), theme bump to `1.8.250`, SPA build, screenshots at 3 sizes; then Critic C re-review |
| [#316](https://github.com/ArtaQuest/artasite/pull/316) | #288 | B / D | `brand-logo-symmetric-288` @ `a9d1794` | `verify` green, `actor-critic` red; MERGEABLE | D REQUEST CHANGES 7/10 (Dec 20) | **mechanical box-clone step:** regenerate binary PNGs with `python3 wp-content/themes/artaquest-theme/tools/brand-kit.py` (needs Pillow + fontTools), finish inline SVG sync, theme `1.8.250`, acceptance screenshots; then Critic D re-review |
| [#178](https://github.com/ArtaQuest/artasite/pull/178) | pace meter (TEDx) | E / A | `site-pace-tedx` @ `3515b84` | `verify` green | A APPROVE 9/10 | **held: only on Arash's own OK** |
| [#206](https://github.com/ArtaQuest/artasite/pull/206) | #195 | C / E | `site-channel-art-195` @ `6401e40` | `verify` green | D REQUEST CHANGES 8/10 | **held for Arash** (photo + upload agreement) |
| [#218](https://github.com/ArtaQuest/artasite/pull/218) | #196 | A / B | `site-life-path-196` @ `844a918` | `verify` green, `actor-critic` green | B APPROVE 9/10 | **held for Arash** (plot approval) |

Suggested order for the incoming manager: #329 (closest to approval), #333 (first review), #328
(fix round), #332 (mechanical `Mcp.php` apply, P1), then #324/#316 (mechanical), then #311.

**Re-check PR heads before acting.** Four Gemini chats were still running when the shepherd paused
on Dec 22 and may still push: B1 #330 fix `/u/0/app/82a7e95647ed80fd` (PR #330 is merged now, so any
later push there is stale), B2 #329 fix `/u/0/app/0b4e2e2b979095c3`, C1 #311
`/u/2/app/d41b4b55e21a47cc`, E1 #315 `/u/4/app/b66fef93bb2691ec`.

### Gemini chat links

Last known Gemini chats per slot (from `/workspace/artasite-mgr/shepherd-state.md`, Wave 3/4 on
Dec 22). Inspect these before starting new chats so work is not duplicated.

| Slot | Neon | Chat | Last known job / state |
|---|---|---|---|
| A1 | A | https://gemini.google.com/u/1/app/856b0ba375052dfa | PR #328 fix round; pushed `0b23ed5` |
| A2 | A | https://gemini.google.com/u/1/app/81baf8c41a890c0f | #323 lyric video Actor (older); free |
| B1 | B | https://gemini.google.com/u/0/app/82a7e95647ed80fd | PR #330 fix; still showed generating at pause (PR now merged) |
| B2 | B | https://gemini.google.com/u/0/app/0b4e2e2b979095c3 | PR #329 fix; pushed `30eb2fc`, still generating at pause |
| B2 (older) | B | https://gemini.google.com/u/0/app/7a095fd1ed5e3236 | #318 Actor; PR #333 |
| C1 | C | https://gemini.google.com/u/2/app/d41b4b55e21a47cc | PR #311 fix; head `78e426a`, still generating at pause |
| C2 | C | https://gemini.google.com/u/2/app/fa47b239003266e9 | Critic C review of PR #329 (REQUEST CHANGES 8/10); done |
| D1 | D | https://gemini.google.com/u/3/app/f0dd6481601595a2 | PR #333 review; failed (model fallback, 0 tool calls) |
| D1 (older) | D | https://gemini.google.com/u/3/app/6c6dd2fea664e61c | PR #333 review attempt; said MCP tools not attached |
| D2 | D | https://gemini.google.com/u/3/app/fc28e2a9055123b8 | Critic D re-review of PR #330 (APPROVE 9/10); done |
| E1 | E | https://gemini.google.com/u/4/app/b66fef93bb2691ec | #315 Actor; opened PR #332, still generating at pause |
| E2 | E | https://gemini.google.com/u/4/app/5cd42aa826fec892 | Critic E review of PR #328 (REQUEST CHANGES 7/10); done |

Browser slots on Dec 22: `/u/0` = B, `/u/1` = A, `/u/2` = C, `/u/3` = D, `/u/4` = E (confirm in the
account switcher).

### Manager workspace on the shared box

`/workspace/artasite-mgr/` (box-local, not in the repo):

- `shepherd-state.md`: full run log, board snapshots, merge logs, chat URLs (latest entries at the end)
- `milp_schedule.py`, `milp_wave3.py`, `milp_wave4.py`: MILP schedulers (scipy / HiGHS) for assigning slots
- `milp_result.json`: last MILP result
- `make_prompts.py`: builds Neon prompts
- `prompts/`, `prompts/w3/`, `prompts/w4/`: prompt files per slot, plus `prompts/launcher.html`
- `src/`: copies of handoff and prompt templates taken on Dec 20

Local clone: `/workspace/artasite` (on `main`). Do not touch the Titan WIP worktree
`/workspace/artasite-main` (`wip/titan-mail-2026-12-07-2`) or branches `wip/titan-mail-2026-12-07*`.

### Accounts and CLI

- GitHub `gh`: logged in as `artafather`.
- Azure CLI `/home/box/azcli/bin/az`: signed in as `arash.ashra@ozu.edu.tr` (Azure for Students).
- All 5 Neon Chrome profiles `/u/0` .. `/u/4` were signed in on Dec 22.
- Secrets stay in the AQ Security vault and `/home/box/.secrets/` (paths only; never print them).

## 10. Held items and things only the owner / Arash can do

1. [#178](https://github.com/ArtaQuest/artasite/pull/178) pace meter: merge only on Arash's own OK (not given).
2. [#195](https://github.com/ArtaQuest/artasite/issues/195) / [#206](https://github.com/ArtaQuest/artasite/pull/206) channel art: Arash's agreement to the YouTube upload and a real photo of him (never a generated face); broad wording, no school or city names. Style reference on branch `neon-assets` (`docs/neon-assets/channel-art-reference.png`).
3. [#196](https://github.com/ArtaQuest/artasite/issues/196) / [#218](https://github.com/ArtaQuest/artasite/pull/218) life path: Arash must approve his plot (`docs/life-path/arash-example.svg`); the PR is CONFLICTING and needs a sync and a new version after approval. Rules: ask only for the years of lows; points alternate low/high (insert the opposite at the midpoint, also at birth and today); each high strictly above the previous; Arash's example: born 1994-02-15, lows 2002, 2014, 2026.
4. YouTube live streaming access: only the channel owner can click Request at https://studio.youtube.com/channel/UC07sb0Qs3heHGDgg5fgEk0Q/livestreaming. Then re-run the livestream E2E (go live ~3 min, stop, deallocate the relay VM).
5. "S8 speakers message": still undefined — ask Arash what it should say before anyone works on it.
6. `GITHUB_MCP_TOKEN` needs **Issues: Read and write** (fine-grained token); Neon `task_report` and issue comments return 403 until it is widened. Do not run `tools/mcp-tokens.sh --rotate` without the owner's OK.
7. #243 relay ops credentials: see section 8 — the owner must save `CAST_RELAY_OPS_AZ_CLIENT_ID` / `CAST_RELAY_OPS_AZ_CLIENT_SECRET` in wp-admin → AQ Security and delete the mis-named row.

## 11. Automation

- Routine **"ArtaSite Neon 24/7 MILP shepherd"** (`artasite-neon-24-7-milp-shepherd`, ArtaSite's bot)
  kept the Neon slots busy, launched Critic reviews and logged each run in
  `/workspace/artasite-mgr/shepherd-state.md`. It is **PAUSED** as of 2026-12-22 for this handoff, so
  it will not collide with the incoming manager. The next manager should either take it over or set
  up an equivalent one.
- The earlier routine "ArtaSite Neon 24/7 monitor" and older routines "Neon PR opened in artasite"
  and "ArtaSite board check" may still exist; check whether they are enabled after the handover so
  they do not double-assign.

## 12. Gotchas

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
- Google SSO to WordPress.com fails; use the Titan login link.
- "Neon" means the Gemini accounts, not Neon Postgres.
- Production `/version` lags `main` by a few minutes after a merge; check with a cache-buster
  (`https://artaquest.com/wp-json/aq/v1/version?t=$(date +%s)`).
- Arash's own email is on Titan; never touch `arash.ashrafnejad@gmail.com`.
- The changed-PHP version gate on a branch push compares against the previous push on that branch
  (`github.event.before`), not against `main`. A sync merge from `main` that brings plugin PHP
  changes fails it unless the version moves in that push (seen on PR #330, fixed by bumping to
  `1.25.132`).
- Gemini was reachable from the box network while the owner's computer was offline; idle runs on
  Dec 21 came from not opening Gemini, not from an outage. Open at most one or two new Gemini tabs
  per run to avoid the Google 429 page.
