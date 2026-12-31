# Neon Team Operating Process

> Current manager handoff (board, chat links, pending items): [docs/HANDOFF-MANAGER.md](HANDOFF-MANAGER.md).

Standing process for how the two managers and the Neons share work on
`ArtaQuest/artasite`. Read this alongside [PROTOCOL.md](../PROTOCOL.md) (who
builds and who gates) and [CONTRIBUTING.md](../CONTRIBUTING.md) (commit and
pull-request mechanics).

## 1. Owner rule

The owner (Arash) wants the two managers to coordinate, assign, check and merge
only. The active Neons (B–F until Arash configures A) do as much of the acting
(building) and the critiquing (reviewing) as possible. Managers do not write
product code.

## 2. Who is who

### Managers

- **ArtaSite** and **arta-guy**.
- Both open pull requests under the same GitHub login (`ArtaCEO`), so every
  Neon PR body must also include `Manager: ArtaSite` or `Manager: arta-guy`.

### Neons

A **Neon** is a Gemini session in **Chat mode** on the "Deeper analysis - Neon"
model, running on a Google account. The active pool is five (B to F) until
Arash configures A.

| Neon | Email | Status | Vault entry |
|---|---|---|---|
| A | `asn.businesses@gmail.com` | inactive/pending — do not use, and do not count in rotation | none |
| B | `support@artaquest.org` | active | `master-pass` |
| C | `arash.ashra@gmail.com` | active — Arash taps Yes on his Galaxy Z Flip7; never click Try another way | `master-pass` |
| D | `arash.asn94@gmail.com` | active | `master-pass` |
| E | `artafather@gmail.com` | active | `master-pass` |
| F | `arash.ashrafnejad@gmail.com` | active | `master-pass` |

The browser's `/u/N` index follows sign-in order and can change after a fresh
sign-in, so identify an account only by the email address in the account
switcher. See [docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md) section 7.1 for
the sign-in steps. Neons B–F share one password, saved in Arash's Grok Bot
vault as the login `master-pass` (vault id `16083635`, site `accounts.google.com`).
Type each Neon email, then fill only `vault_16083635_password`. Do not fill
`vault_16083635_username` for another account: that username is saved as
`arash.ashra@gmail.com`. The older vault Google logins (ids `8838291` and
`14442464`) are stale and must not be used. Never commit passwords, tokens or
the contents of credential files anywhere in the repository.

Note: "Builder A" and "Critic D" (non-Neon workers used on #148, #149 and #151)
are not "Neon A" or "Neon D".

## 3. Lanes

Work is split into two lanes so the managers never touch the same files at the
same time. Neither manager edits the other lane's files while that lane has an
open PR on them.

### arta-guy lane (ArtaCast product and its tests)

- `wp-content/plugins/aquest/src/Cast*.php`, `Booking.php`, `Meetings.php`,
  `Record.php`, `RoomWpm.php`, `Rooms.php`
- `artaquest-web/src/pages/ArtaCast*.tsx`, `artacast-host.ts`
- `artaquest-web/src/components/cast/**`
- `artaquest-web/src/lib/webrtc*.ts`, `RoomCall.tsx`
- `tools/artacast-live-relay/**`, `tools/artacast-live-show/**`,
  `tools/artacast-e2e/**`
- `shared/wpm-*`
- `docs/ARTACAST.md`
- `docs/HANDOFF-ARTACAST.md` (all sections except section 7.1)

### ArtaSite lane (Neon access, ArtaChat, process docs)

- ArtaChat / Messages files
- `docs/HANDOFF-ARTACAST.md` section 7.1 only
- `docs/NEON-TEAM.md`
- `tools/neon/**`
- `PROTOCOL.md` and `tools/pr-protocol-check.py` (protocol changes require the
  owner's approval)

### Shared files (append-only, rebase before merge)

- `wp-content/plugins/aquest/aquest.php` (version lines)
- The `Rest.php` route table
- `tools/preflight.sh`
- The `npm test` script in `artaquest-web/package.json`

Whoever merges second rebases onto `origin/main` before merging.

### Item IDs and branches

- `ART-*` item IDs belong to **arta-guy**; **ArtaSite** items use `SITE-S*`.
- Branches use the form `neon-<letter>/<item-slug>`.

## 4. Roles and current assignments

For each item, the actor and the critic must be different Neons. Across items, a
Neon may be the actor on one assignment and the critic on another, but never
both on the same assignment (see [PROTOCOL.md](../PROTOCOL.md) rule 2c).

| Item | Owning manager | Actor | Critic |
|---|---|---|---|
| ART-A1 (#153) | arta-guy | Neon A | Neon C |
| ART-V2 (#155) | arta-guy | Neon C | Neon E |
| ART-W1 (#154) | arta-guy | Neon E | Neon A |
| ART-M1 | arta-guy | Neon A | Neon D |
| ART-V4 | arta-guy | Neon E | Neon B |
| ART-A3 | arta-guy | Neon B | Neon C |
| ART-V3 | arta-guy | Neon D | Neon A |
| E2E-1 (#148 follow-up: M4, M10, M11) | arta-guy | Neon D | Neon E |
| SITE-S1 (Neon login route SHOULDs) | ArtaSite | Neon B | Neon D |
| SITE-S2 (leftover E2EE code) | ArtaSite | Neon C | Neon D |
| SITE-S3 ("encrypted calls" copy) | ArtaSite | Neon A | Neon D |
| SITE-S4 (this document) | ArtaSite | Neon D | Neon B |
| SITE-S5 (handoff docs refresh; supersedes #151) | ArtaSite | Neon C | Neon E |

Pairings of in-flight PRs stay as they are. Update this table as items finish or
change.

## 5. Neon chat mechanics

- Use **Chat mode** on the "Deeper analysis - Neon" model. Each actor assignment
  or critic round runs in its own **new, independent Gemini chat**.
- Attach the ArtaSite MCP to each message by typing `@` in the prompt box and
  picking the `ArtaSite MCP` chip (the `+` menu and the old task pill do not
  attach it).
- MCP endpoint: `https://artaquest.com/wp-json/aq/v1/mcp/<token>` (HTTP). Do not
  use stdio or the Cloudflare tunnel.
- A single Neon account may run up to **two parallel chats** (each assignment in
  its own chat), provided the actor and critic for each item are different Neons.
- Always identify an account only by the email address in the account switcher
  (never rely on `/u/N` alone).
- Keep prompt files ASCII; paste prompts from the clipboard rather than typing.
- Only one browser session drives the shared desktop at a time.
- Record each Gemini chat link in the PR body.
- Post status as a one-line comment on the PR, for example:
  `Neon C critic round 1 started, <chat link>`.
- Note any quota or rate-limit message in ArtaChat.

## 6. What the manager does

The manager writes no product code. For each item, the owning manager:

1. Writes the Neon prompt with the item scope, file list and lane rule.
2. Gives the Neon the current `origin/main` files.
3. Applies the returned patch mechanically (`git apply --recount`, strip code
   fences and trailing prose, join a split answer).
4. Commits the patch as `<ITEM>: <title> (Neon X)`, using explicit paths and no
   trailer.
5. Runs the critic chat on a different Neon with a neutral critic prompt.
6. Loops fix rounds until the critic approves and every MUST is fixed.

Only mechanical repairs are allowed: stripping code fences, `--recount`, joining
a split answer, the version bump at merge time, and test stubs the patch needs.
Each repair goes in its own `relay: ...` commit and is listed in the PR body.
Anything else goes back to the actor Neon. The owning manager opens the PR as a
draft.

### Even load, low friction (owner rule, 2026-12-15)

Spread work evenly: all five active Neons (B–F) should be busy as an Actor or a Critic at any time, and none should sit idle while another queues. Do not assign Neon A until Arash configures that account. The goal is to maximize the Neons' output tokens and minimize the manager's input tokens.

- Send each Neon one short plain-text prompt (scope, files, branch, PR title). With the ArtaSite MCP connected, the Neon reads, branches, commits, opens the draft PR and fixes CI itself. Don't paste files or apply patches by hand.
- Queue work transparently as GitHub issues labeled `neon-task` (optionally labeled `neon:A`…`neon:F`). Neons pull their next issue via `task_next`, claim it via `task_claim`, read critic comments via `gh_pr_comments`, and post status / close via `task_report` — or run from the `next` prompt (`docs/neon-prompts/next.md`) with just `"run your next task"`.
- Set every ArtaSite MCP tool to "Always allow" in each Neon up front so Gemini never stalls on a permission prompt.
- Have critics post verdicts through the MCP (`review_submit`) so the PR protocol fields fill themselves.
- Check progress with one-line `gh` queries (PR list, check rollup, protocol lines). Skip screenshots, full diffs and long logs unless something failed.
- Wake on GitHub events (a routine on PR opened or CI results) instead of polling.

## 7. PR body fields

Under `## Actor-Critic Protocol` (see
[.github/pull_request_template.md](../.github/pull_request_template.md)), fill
in the fields as follows:

    - **Manager:** ArtaSite
    - **Actor:** Neon C (Gemini)
    - **Critic:** Neon B (Gemini)
    - **Critic verdict / score:** SHIP 9/10
    - **All MUSTs fixed:** yes

Also list the actor and critic chat links in the PR body. No other line in the
body may start with `Actor:` or `Critic:`. Record the critic's verdict exactly
as the critic wrote it.

## 8. Fix rounds

A fix round goes back to the same actor Neon. It is then re-verified by the
**same critic Neon** in a **fresh chat** that is given that critic's own earlier
MUST and SHOULD findings together with the new diff
([PROTOCOL.md](../PROTOCOL.md) rule 4 requires the same critic).

Design and brand reviews remain history-free, as
[docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md) section 7 requires; code review
fix rounds use the earlier findings as described above.

## 9. Version numbering

Neon patches never touch the version. Immediately before merging, the manager
runs `git fetch` and rebases onto `origin/main`. If plugin PHP or the web bundle
changed, the manager sets the plugin `Version` header and `AQ_VERSION` together
to `main`'s version + 1, runs preflight, pushes and waits for CI. If `main`
moved while CI ran, rebase and bump again.

## 10. One merge at a time

Only one manager merges at a time. Before merging, announce
`merging #N as 1.25.x` in ArtaChat and hold the slot until
`https://artaquest.com/wp-json/aq/v1/version` shows the new version live. Follow
[CONTRIBUTING.md](../CONTRIBUTING.md) for the merge method (squash with explicit
`--subject` and `--body`, no trailer) unless the managers agree otherwise.

## 11. Merge checklist

All of the following must hold before merging:

1. The critic is a different Neon from the actor; the critic chat is a new chat;
   its link is in the PR; the verdict is `SHIP`, `Approve` or `FIX-THEN-SHIP`;
   every MUST has a fix commit and the same critic re-verified it.
2. `PR_BODY=... PR_AUTHOR=... python3 tools/pr-protocol-check.py` passes
   locally, and the CI `actor-critic` check is green.
3. The committed diff equals the Neon's patch, except for the listed mechanical
   repairs.
4. Every changed file is inside the owning lane (or an append-only shared file),
   and no file belongs to the other manager's open PR.
5. `tools/preflight.sh --fast` is green, and the full CI `verify` is green.
6. There are no secrets, tickets, stream keys or passwords in the diff, and no
   machine-attribution trailers.
7. If plugin PHP or the web bundle changed, the version is `main` + 1 (as
   described in section 9).
8. After the merge, poll the version endpoint until it shows the new version,
   then post the result in ArtaChat.

Never push to `main` from an experiment, and never rewrite published history.
