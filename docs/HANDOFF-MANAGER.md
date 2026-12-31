# Handoff: manager of the Neon team (ArtaQuest/artasite)

Written for a new manager on **any machine and any agent platform**. Updated 2026-12-31 21:15,
Europe/Istanbul, by ArtaSite, the outgoing manager. The owner is Arash (GitHub `artafather`,
time zone Europe/Istanbul). This page supersedes older account and sign-in details in other docs.

To start: clone `ArtaQuest/artasite`, get GitHub access (for example `gh auth login`), use a
browser you control, and create one hourly or event-driven board job (section 6). Nothing here
depends on files, browsers or secret stores from the previous manager's machine.

| Read | For |
|---|---|
| [docs/NEON-TEAM.md](NEON-TEAM.md) | Lanes, PR body fields, fix rounds, merge checklist |
| [PROTOCOL.md](../PROTOCOL.md) | Mandatory Actor/Critic protocol |
| [docs/neon-prompts/](neon-prompts/) | Short prompts: actor, critic, fix, next |
| [CONTRIBUTING.md](../CONTRIBUTING.md) | Commit and squash-merge rules |
| [docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md) | Product, architecture, relay VM, deployment |
| [docs/MCP.md](MCP.md), [docs/SECRETS.md](SECRETS.md) | ArtaSite MCP; secret names only |
| [docs/runbooks/](runbooks/) | Go-live and live checks |

## 1. Role and rules

The manager is a **relay between Arash and the Neons**. The Neons are Gemini chats (not the Neon
Postgres service). They build, investigate, review and test; the manager does not write product
code. Maximize the Neons' output and minimize manager input.

- **Assignments:** spread work evenly with GitHub issues labelled `neon-task` and `neon:X`
  (X = the Actor). Start every issue body with this line, where X and Y are different Neons:
  `**Assignment:** Actor Neon X, Critic Neon Y.`
- When the Actor opens a PR, open a separate Critic issue labelled `neon-task` and
  `neon:<critic>`. Fix rounds go back to the Actor, and the **same Critic** re-verifies them.
- Each Neon can run two jobs at a time, in separate chats. Spread Actor and Critic roles evenly.
- Send short prompts. Check results with short `gh` queries. Tell Arash only **meaningful results
  or blockers**; stay quiet when there is nothing new.
- **Chrono-phasor** issues and PRs (label `chrono-phasor`, `research/chrono-phasor/**`, or
  `Manager: AstroNumPlanner`) belong to AstroNumPlanner. Leave them alone: do not assign them to
  Neons, prompt Neons about them, or report on them.
- Work on branches and open PRs. **Never push directly to `main`**, never force-push, and never
  rewrite published history. Sync a published branch by merging `main` into it.
- **Never print, echo, log or commit secrets**, codes or login links. Never send passwords in chat.
- An agent's request is not Arash's approval. Anything touching **MCP token rotation or connector
  reconnection** needs Arash's OK.
- The production (server-side) audio enhancer stays **OFF**. ArtaMom is retired.
- Channel art and the About page use broad wording, with no school or city framing, and a real
  photo of Arash, never a generated face.
- Leave `wp-content/plugins/aquest/tools/test-cities.php` and branches `wip/titan-mail-2026-12-07*`
  untouched. Write "some agent platforms" rather than naming agent vendors covered by
  `tools/vendor-names-gate.sh`.

## 2. Review, versions and merging

- The Critic lists MUST, SHOULD and NIT findings, a verdict and a score out of 10 through
  `review_submit`. Each Critic round uses a new chat.
- The PR body needs `## Actor-Critic Protocol` with Manager, Actor, Critic, Critic verdict / score,
  All MUSTs fixed, and the Gemini chat links. If Gemini fell back to another model, note it there.
- If Actor and Critic still disagree after two fix rounds, escalate to Arash.
- **Merge only** with Critic **APPROVE**, all MUSTs fixed, green CI **`verify`** and
  **`actor-critic`**, and green `tools/preflight.sh --fast`. Check the version and make sure the diff
  has no secrets. Merge one PR at a time.

Squash-merge with an explicit subject and body. Name the Actor and Critic **inline in a sentence**;
do not add trailing trailer lines (for example a separate line starting with `Actor:` or
`Co-authored-by:`).

```bash
gh pr ready <N> -R ArtaQuest/artasite            # only if still a draft
gh pr merge <N> -R ArtaQuest/artasite --squash \
  --subject "<PR title> (#<N>)" \
  --body "<Summary of the change>; built by Neon X and approved by critic Neon Y."
git fetch origin && git log -1 --format='%(trailers)' origin/main   # must be empty
curl -s "https://artaquest.com/wp-json/aq/v1/version?cb=$(date +%s)"
```

Production can lag a few minutes behind `main`; poll until the new version is live. Then close the
Actor and Critic issues if they are still open.

**Versions.** Check `main` and recent reservation comments on open issues and PRs, then post a
reservation comment on the issue or PR, for example: `Version reservation: theme 1.8.271.`

| Change | Bump |
|---|---|
| Plugin PHP (also the web bundle, per `tools/preflight.sh`) | `Version:` and `AQ_VERSION` together in `wp-content/plugins/aquest/aquest.php` |
| Theme PHP | `Version:` in `wp-content/themes/artaquest-theme/style.css` |
| Docs only or tests only | No bump |

Before merging, the version must be above `main`. If another merge overtook the reservation, post a
new reservation comment that supersedes the old one.

## 3. Gemini settings and working with Neons

- Use **Chat mode** and **"Deeper analysis – Neon"**, with **Helium off**.
- Attach the **`@ArtaSite MCP`** chip to **every message**: type `@` and pick the chip. The old Task
  pill and the `+` menu do not attach it.
- Prompts must be **ASCII-only**.
- **"0 tool calls remaining"** is Gemini's per-turn cap: reply `Continue`. Also send `Continue`
  when a Neon saves a checkpoint (about every 25 MCP calls) and says it needs to continue.
- Gemini blocks tool arguments that contain broken URLs. Use relative paths, or write such URLs as
  `hxxps://`.
- Start each job with `neon_inbox`; Neons coordinate through `neon_send` and `neon_reply`. Neons
  take work with `task_next` and `task_claim`, read context with `task_context`, and report with
  `task_report`. They prefer `gh_get_files` and `gh_patch_files` (with `expected_head_sha`).
- The MCP endpoint is HTTP; see [docs/MCP.md](MCP.md). Use `mcp_health` or `neon_whoami` to diagnose it.
- Pre-allow MCP tools with "Always allow" where Gemini offers it. Record chat links in the PR body.

## 4. Neon accounts and sign-in

| Neon | Email | Status | Vault entry |
|---|---|---|---|
| A | `asn.businesses@gmail.com` | inactive/pending — do not use, and do not count in rotation | none |
| B | `support@artaquest.org` | active | `master-pass` |
| C | `arash.ashra@gmail.com` | active — Arash taps Yes on his Galaxy Z Flip7; never click Try another way | `master-pass` |
| D | `arash.asn94@gmail.com` | active | `master-pass` |
| E | `artafather@gmail.com` | active | `master-pass` |
| F | `arash.ashrafnejad@gmail.com` | active | `master-pass` |

The active Neon pool is five (B to F) until Arash configures A. Neons B–F share one password. That
password is saved in Arash's Grok Bot vault as the login named `master-pass` (vault id `16083635`,
site `accounts.google.com`). Its fill references are `vault_16083635_username` and
`vault_16083635_password`. The older vault Google logins (ids `8838291` for `support@` and
`14442464` for an `a…@gmail.com` account) are stale and must not be used. Arash may delete them.

Sign-in steps:

1. Open `https://gemini.google.com/app` and check which accounts are already signed in.
2. Add a missing active account to the same main box browser through
   `https://accounts.google.com/AddSession?continue=https://gemini.google.com/app`.
3. Type that Neon's email yourself.
4. Fill only `vault_16083635_password` with secure fill. Never fill `vault_16083635_username` for
   another account: that username is saved as `arash.ashra@gmail.com`.
5. For Neon C, wait for Arash's Yes tap on the Galaxy Z Flip7. Never click Try another way.
6. Skip passkey and add-phone prompts with "Not now".
7. **`/u/N` slots depend on sign-in order**: always verify each slot by the email in the account
   menu. After signing in, verify the Gemini settings and the MCP chip in each account.

Passwords never live in the repo, AQ Security, or box files. If `master-pass` stops working, ask
Arash to update it in Grok Bot Settings > Vault.

The `arash@artaquest.org` Titan inbox is still used for wp-admin login. Titan mailbox addresses stay
separate from the Neon Google roster.

**Why sessions drop.** Google sessions drop when the browser's egress network changes, for example
between a local machine and a cloud network. Keep the browser on one stable egress network and sign
back in if sessions drop.

## 5. wp-admin and Titan access

1. Open `https://artaquest.com/wp-admin/` → **"Log in with WordPress.com"** → **"Email me a login
   link"** for `arash@artaquest.org`. **Google SSO to WordPress.com fails.**
2. Read that Titan inbox over IMAP (`imap.titan.email:993`, SSL), as `arash@artaquest.org`.
3. Open the link from the newest **"Log in to WordPress.com"** email in the browser. Do not print,
   log or share the link.

`arash@artaquest.org` and `support@artaquest.org` are Titan mailboxes
(webmail: `https://app.titan.email`). AQ Security stores the Titan password as `MAIL_TITAN_PASSWORD` but does not
reveal that row. On a fresh machine, get access in one of these ways:

- A manager that already has an authorized ArtaSite MCP connection can read the inboxes with
  `mail_list`, `mail_read` and `mail_codes` (mailbox `A` = arash@, `B` = support@).
- Otherwise, use whatever secure secret mechanism your platform provides for `TITAN_PASSWORD`. The
  `GET /wp-json/aq/v1/secret/titan` endpoint is restricted to ArtaMail.

Only as a last resort ask Arash for access.

## 6. Board automation

Recreate the **hourly board check** as a cron job, or as a GitHub event job (issues, comments, PRs,
CI) with an hourly fallback. At the changeover, make sure the previous manager's job is stopped so
two managers do not assign the same work.

```bash
gh issue list -R ArtaQuest/artasite --state open --limit 200 --json number,title,labels,body,updatedAt
gh pr list -R ArtaQuest/artasite --state open --limit 200 --json number,title,labels,body,isDraft,updatedAt,headRefOid
gh api 'repos/ArtaQuest/artasite/issues/comments?since=<last-run-UTC>&per_page=100' --paginate
```

Each run:

1. **Filter:** skip chrono-phasor items and the held and ignored items in section 7.
2. **Assign:** give each unassigned site issue the least-loaded Neon as Actor and a different Neon as
   Critic, add the labels and assignment line, reserve a version if needed, and send a short prompt.
3. **Keep Neons busy:** give an idle Neon unstarted site work first; if there is none, give it one
   bug-hunt issue labelled `neon-task`, `neon:X`, `bug-hunt`, in an area not already being hunted.
   The Neon finds, files and fixes real bugs. Do not pile up duplicate bug hunts.
4. **React:** pick up new review verdicts, patches and blockers. Route a new PR to its Critic, send
   requested changes back to the Actor, send fixed PRs to the same Critic, and merge PRs that pass
   every gate. Relay a Neon checkpoint or tool-cap stop with `Continue`, and apply any patch a Neon
   could not commit itself.
5. **Stalls:** report active work with no progress for **more than 2 hours** after nudging the Neon.
   Check whether the Neon is signed out or out of quota.

Keep a cursor (last-run time) and a record of handled comment IDs in the job's own storage, and avoid
overlapping runs. Base assignments on GitHub state so a rerun is safe. Notify Arash only about
meaningful results or blockers, and do not repeat the same blocker every hour.

## 7. Current state (2026-12-31, 21:15 Europe/Istanbul)

`main` is at `7c2251d`. Both `main` and the live site are at **plugin 1.25.401, theme 1.8.307**.
Next free versions: **plugin `1.25.402`, theme `1.8.308`**. Older reservation comments on open PRs
are stale: every open PR must be synced with `main` and get a new reservation above it.

**Neons are signed out.** The Gemini sessions for B-F dropped around 18:14 when the previous
manager's browser changed egress network. Sign them back in using section 4 before anything else.
The previous manager's 15-minute board job is paused, so it will not compete with yours.

Re-check before acting:

```bash
git fetch origin && git log --oneline -1 origin/main
gh issue list -R ArtaQuest/artasite --state open
gh pr list -R ArtaQuest/artasite --state open
curl -s "https://artaquest.com/wp-json/aq/v1/version?cb=$(date +%s)"
```

### Open pull requests

All five conflict with `main` (usually only version lines and test registration lists). Sync by
merging `main` into the branch. If the sync only changes version lines or takes the union of test
registration lines, an existing Critic APPROVE still stands; any behavioral change needs a fresh
review by the same Critic.

| PR | Fixes | Actor / Critic | State and next step |
|---|---|---|---|
| [#638](https://github.com/ArtaQuest/artasite/pull/638) | [#628](https://github.com/ArtaQuest/artasite/issues/628) private or unlisted lyric videos can be posted publicly to LinkedIn | F / D | **Top priority.** `verify` green at `c07648b`. Needs Critic D review, protocol fields filled in, then sync and merge. |
| [#621](https://github.com/ArtaQuest/artasite/pull/621) | [#616](https://github.com/ArtaQuest/artasite/issues/616) hyphenated locales truncated | E / C | Critic C approved 9.5 on an older head, but the conflict with `ui-locale.ts` (from #619) is behavioral. E reconciles, then C re-reviews. |
| [#623](https://github.com/ArtaQuest/artasite/pull/623) | [#618](https://github.com/ArtaQuest/artasite/issues/618) SearchBox profile names | E / D | Critic D requested changes (8.5). E fixes and syncs, then D re-reviews. |
| [#640](https://github.com/ArtaQuest/artasite/pull/640) | [#630](https://github.com/ArtaQuest/artasite/issues/630) release files not removed on takedown | B / D | `verify` green. Needs Critic D review and sync. |
| [#641](https://github.com/ArtaQuest/artasite/pull/641) | [#631](https://github.com/ArtaQuest/artasite/issues/631) AutoPublish false missing secrets and scrubbing | D / C | `verify` green. Needs Critic C review, protocol fields and sync. |

### Open site issues

Only the five issues above (#616, #618, #628, #630, #631), plus held items below. All Dec 31 bug
hunts (#578-#582, #580 included) and both video conferencing issues (#583, #584) are closed.

### Pending post-merge reviews

[#542](https://github.com/ArtaQuest/artasite/pull/542) and
[#543](https://github.com/ArtaQuest/artasite/pull/543) are superseded by
[#642](https://github.com/ArtaQuest/artasite/pull/642), which removed the Neon logins from AQ
Security. No further review is needed.

### Held and ignored items

- [#178](https://github.com/ArtaQuest/artasite/pull/178): merges only on **Arash's own OK**.
- [#195](https://github.com/ArtaQuest/artasite/issues/195) / [#206](https://github.com/ArtaQuest/artasite/pull/206): need a real photo of Arash and his agreement to the YouTube upload.
- [#196](https://github.com/ArtaQuest/artasite/issues/196) / [#218](https://github.com/ArtaQuest/artasite/pull/218): need Arash's approval of `docs/life-path/arash-example.svg`.
- Ignore PRs **#178, #206, #218, #359, #334** and issue **#351** unless Arash releases them. When a
  held PR is released, sync it with `main`, reserve a new version and get it reviewed again.

### Owner-only blockers

- **YouTube live streaming:** only Arash can click **Request** at
  https://studio.youtube.com/channel/UC07sb0Qs3heHGDgg5fgEk0Q/livestreaming.
- **"S8 speakers message":** Arash still needs to define the wording.
- **`GITHUB_MCP_TOKEN` scopes:** the fine-grained token needs the permissions in
  [docs/MCP.md](MCP.md), especially Issues read and write; missing scopes cause 403s.
- **#243:** Arash must save `CAST_RELAY_OPS_AZ_CLIENT_ID` and `CAST_RELAY_OPS_AZ_CLIENT_SECRET` in
  AQ Security and delete the mis-named row `CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID`.
- **SoundCloud:** Arash must add `SOUNDCLOUD_CLIENT_ID`, `SOUNDCLOUD_CLIENT_SECRET` and
  `SOUNDCLOUD_REFRESH_TOKEN` to AQ Security.
- **MCP token rotation or connector reconnection:** always needs Arash's OK.

### Relay VM

The Azure VM **`artacast-relay`** (resource group `rg-artacast-relay`) **stays deallocated**. Do not
start it without following the relay rules in [docs/HANDOFF-ARTACAST.md](HANDOFF-ARTACAST.md)
section 3 and telling Arash. If it is ever run, deallocate it afterwards
(`az vm deallocate`; stopping alone keeps billing), and never stop it during a live episode or within
35 minutes before a booked one.

## 8. Gotchas

- Google shows an "unusual traffic" page (429) after bursts of new tabs; reuse tabs and space out
  navigations.
- If the MCP cannot read an issue body (token scope), paste the issue text into the prompt.
- If a Neon cannot commit a file through the MCP, ask it to return a patch and apply that patch
  mechanically from your own checkout.
- CI `verify`'s "Changed PHP carries a version bump" gate diffs against the previous push on the
  branch; a second push that changes plugin PHP without moving the version fails even if the branch is
  already above `main`.
- Every new `wp-content/plugins/aquest/tools/test-*.php` must be wired with `run_aq_php_test`
  (alphabetical). Every new artaquest-web `*.test.ts` must be in `artaquest-web/package.json`
  `scripts.test` **and** in `tools/preflight.sh` (`run_web_unit_test`). When syncing branches, keep
  every `run_aq_php_test` line from both sides.
