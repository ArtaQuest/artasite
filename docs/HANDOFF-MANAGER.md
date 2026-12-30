# Handoff: manager of the Neon team (ArtaQuest/artasite)

Written for a new manager on **any machine and any agent platform**. Updated 2026-12-30,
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

| Neon | Google account | Note |
|---|---|---|
| F | `arash.ashrafnejad@gmail.com` | |
| A | `arash.ash@neuromatch.io` | Replacement for `arash@artaquest.org`, which was **retired as a Neon on 2026-12-30**. Do not use the old account as a Neon. |
| B | `support.artaquest@gmail.com` | Alternate sign-in address: `support@artaquest.org`. Both are **one account**; do not add it twice. |
| D | `arash.asn94@gmail.com` | |
| E | `artafather@gmail.com` | |
| C | `arash.ashra@gmail.com` | May need a 2-Step tap: ask Arash to approve on his phone and wait up to 3 minutes. |

First open `https://gemini.google.com/app` and check which accounts are already signed in. Add
missing ones to the same browser through
`https://accounts.google.com/AddSession?continue=https://gemini.google.com/app`. The table order is
only a convention. **`/u/N` slots depend on sign-in order**: always verify each slot by the email in
the account menu. Skip passkey and add-phone prompts with "Not now". After signing in, verify the
Gemini settings and the MCP chip in each account.

**Neon A migration.** The new account takes over Neon A's issues (#498, #511, #514, #521, #527).
As of `main` f345505, `Vault::NEON_EMAILS` and `Mcp::EMAILS` still name the old account for A.
Complete the migration with a reviewed Neon change that updates these mappings, and make sure Neon
A's AQ Security row holds the new email and password. `Mcp::imap()` also uses `Mcp::EMAILS` to pick
the Titan mailboxes, so keep those Titan addresses separate and unchanged. Connecting the MCP on the
new account needs Arash's OK. The `arash@artaquest.org` Titan inbox is still used for wp-admin login.

### Sign-in methods, in order of preference

**(a) Emailed code, no password.** Arash is setting `support@artaquest.org` as the recovery email on
every Neon account. On Google's password page choose **"Try another way"**, then the option to get a
verification code by email. The first "Try another way" may fire a phone prompt; ignore unrelated
phone prompts and continue to the email option.

- Read the newest code from the `support@artaquest.org` Titan inbox over IMAP:
  `imap.titan.email`, port **993**, SSL. Log in with the full mailbox address and the Titan password,
  which lives in AQ Security as **`MAIL_TITAN_PASSWORD`** (old name `TITAN_PASSWORD`). See
  [section 5](#5-wp-admin-and-titan-access) for how to get that password.
- Use only a code that arrived after you requested it, and enter it directly into Google.
- Until Arash finishes setting the recovery email, some accounts may not offer this code or may offer
  another address. Do not use a different recovery address; fall back to (b) or (c).
- **Some agent platforms refuse to paste passwords into Google. Use (a) there.**

**(b) AQ Security Copy/Reveal.** Open wp-admin → **AQ Security**
(`https://artaquest.com/wp-admin/admin.php?page=aq-security`) → Neon logins. Each
`NEON_GOOGLE_U*_PASSWORD` row shows its email and Neon letter; match by email, because U-numbers are
unrelated to browser slots. **Copy** puts the password on the clipboard; **Reveal** shows it for up
to 30 seconds. This is admin-only, rate-limited to 30 reads per hour per user, and audit-logged
([#542](https://github.com/ArtaQuest/artasite/pull/542), plugin 1.25.257;
[#543](https://github.com/ArtaQuest/artasite/pull/543), plugin 1.25.258). Other secrets remain
write-only on this page.

**(c) `tools/neon-creds.sh`**, for a manager whose `gh` is logged in as `artafather` or `ArtaCEO`
(with write access to the repo). It fetches the logins from AQ Security and prints only emails and
status. Set an output path outside the repository:

```bash
NEON_ENV_FILE="$HOME/.config/artasite/neon-google.env" tools/neon-creds.sh
```

The file is mode 600 and contains `NEON_A_EMAIL` / `NEON_A_PASSWORD` … `NEON_F_*`. Always set
`NEON_ENV_FILE`; the script's built-in default is specific to the previous machine. Pass values
straight to the sign-in field without printing them, and delete the file when done. If a letter is
missing from the response, the script keeps any old value and marks it as possibly stale. The
endpoint is audited and limited to 5 requests/hour/IP and 20/hour overall: 404 means the vault
entries are missing, 403 means the GitHub login is not allowed, and 429 means wait.

AQ Security is the master copy. When a Neon login changes, update it there.

**Why sessions drop.** Google sessions drop when the browser's egress network changes, for example
between a local machine and a cloud network. Keep the browser on one stable egress network and sign
back in if sessions drop.

## 5. wp-admin and Titan access

1. Open `https://artaquest.com/wp-admin/` → **"Log in with WordPress.com"** → **"Email me a login
   link"** for `arash@artaquest.org`. **Google SSO to WordPress.com fails.**
2. Read that Titan inbox over IMAP (`imap.titan.email:993`, SSL), as `arash@artaquest.org`.
3. Open the link from the newest **"Log in to WordPress.com"** email in the browser. Do not print,
   log or share the link.

Both `arash@artaquest.org` and `support@artaquest.org` are Titan mailboxes and use the same password
(webmail: `https://app.titan.email`). AQ Security stores it as `MAIL_TITAN_PASSWORD` but does not
reveal that row. On a fresh machine, get access in one of these ways:

- As of 2026-12-30, **Neon B's stored Google password is the same as the Titan password**. A manager
  with `gh` can fetch Neon B's password with `tools/neon-creds.sh` and use it for IMAP without
  printing it. This stops working if either password is changed independently.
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

## 7. Current state (2026-12-30, 16:12 Europe/Istanbul)

`main` was at `f345505`. Both `main` and the live site were at **plugin 1.25.260, theme 1.8.269**.

| Version | Value |
|---|---|
| Reserved | Theme `1.8.270` for #535. No open plugin reservation found. |
| **Next free** | **Plugin `1.25.261`, theme `1.8.271`** |

Re-check before acting:

```bash
git fetch origin && git log --oneline -1 origin/main
gh issue list -R ArtaQuest/artasite --state open
gh pr list -R ArtaQuest/artasite --state open
curl -s "https://artaquest.com/wp-json/aq/v1/version?cb=$(date +%s)"
```

### Open pull requests

| PR | What | Actor / Critic | State and next step |
|---|---|---|---|
| [#535](https://github.com/ArtaQuest/artasite/pull/535) | Fix #518: public cache headers on private/HMAC routes and genuine 404s | B / A | Draft. Critic **REQUEST CHANGES** (6/10); `verify` and `actor-critic` failing because `test-theme-cache-control.php` echoes before setting response codes. B fixes, then the Critic re-reviews. Reserved theme **`1.8.270`**. |
| [#541](https://github.com/ArtaQuest/artasite/pull/541) | Sign-in docs | ArtaSite / pending | Superseded by the PR that introduces this handoff; close #541 once that PR merges. |
| [#178](https://github.com/ArtaQuest/artasite/pull/178) | ArtaCast pace meter | E / A | Held |
| [#206](https://github.com/ArtaQuest/artasite/pull/206) | Channel banner for #195 | C / D | Held |
| [#218](https://github.com/ArtaQuest/artasite/pull/218) | Life path chart for #196 | A / B | Held |
| [#334](https://github.com/ArtaQuest/artasite/pull/334) | Old Dec 22 manager handoff | ArtaSite / none | Ignore |
| [#359](https://github.com/ArtaQuest/artasite/pull/359) | Restore /research as Hugging Face-backed pages | other agent / pending | Ignore |

#535 was reviewed by the previous Neon A account. If its Critic moves to a different Neon, record that
change on the PR first.

### Open site issues

| Issue | Summary | Actor / Critic |
|---|---|---|
| [#195](https://github.com/ArtaQuest/artasite/issues/195) | ArtaCast channel art redesign (**held**) | C / E |
| [#196](https://github.com/ArtaQuest/artasite/issues/196) | Guest life path chart (**held**; labelled `neon:A`, PR #218 has A / B) | E / C |
| [#479](https://github.com/ArtaQuest/artasite/issues/479) | Bug hunt: live site pages and 404/500s | C / A |
| [#488](https://github.com/ArtaQuest/artasite/issues/488) | Bug hunt: plugin PHP | F / D |
| [#494](https://github.com/ArtaQuest/artasite/issues/494) | Bug hunt: artaquest-web | D / B |
| [#497](https://github.com/ArtaQuest/artasite/issues/497) | Bug hunt: theme | B / A |
| [#498](https://github.com/ArtaQuest/artasite/issues/498) | Bug hunt: security and auth | A / F |
| [#506](https://github.com/ArtaQuest/artasite/issues/506) | Bug hunt: mobile/responsive layout | E / D |
| [#509](https://github.com/ArtaQuest/artasite/issues/509) | Stripe webhook checks only the first v1 signature | B / C |
| [#511](https://github.com/ArtaQuest/artasite/issues/511) | `complete_profile()` does not enforce unique `aq_handle` | A / B |
| [#513](https://github.com/ArtaQuest/artasite/issues/513) | Revoked sessions do not rotate device generation | F / E |
| [#514](https://github.com/ArtaQuest/artasite/issues/514) | Auth send-code/verify-code bypass checks and rate limits | A / B |
| [#516](https://github.com/ArtaQuest/artasite/issues/516) | [P1] `/happy/` returns 404 on direct load | C / D |
| [#517](https://github.com/ArtaQuest/artasite/issues/517) | `/arta/` returns 404 or a wrong redirect | E / F |
| [#518](https://github.com/ArtaQuest/artasite/issues/518) | Public cache headers on private routes and 404s (PR #535) | B / A |
| [#519](https://github.com/ArtaQuest/artasite/issues/519) | Dead `AQ_I18N_Router` checks break locale handling | D / C |
| [#520](https://github.com/ArtaQuest/artasite/issues/520) | Google Scholar `citation_*` meta never emitted | F / E |
| [#521](https://github.com/ArtaQuest/artasite/issues/521) | Comment pagination links broken by `esc_url()` | A / B |
| [#522](https://github.com/ArtaQuest/artasite/issues/522) | Undefined `$author_name`; unguarded option access in post template | C / D |
| [#524](https://github.com/ArtaQuest/artasite/issues/524) | `/wishlist/` redirect chain; links to retired `/courses/` | B / A |
| [#525](https://github.com/ArtaQuest/artasite/issues/525) | Localized links double-prefix non-English routes | D / C |
| [#527](https://github.com/ArtaQuest/artasite/issues/527) | Stale `AQ_WP_NONCE` after nonce rotation | A / B |
| [#528](https://github.com/ArtaQuest/artasite/issues/528) | `Passkey::cbor()` lacks bounds checks | C / D |
| [#531](https://github.com/ArtaQuest/artasite/issues/531) | Mini-player covers mobile BottomTabs | B / A |
| [#532](https://github.com/ArtaQuest/artasite/issues/532) | ArtaChat mobile pane layout broken | D / C |
| [#533](https://github.com/ArtaQuest/artasite/issues/533) | Lyric Video Studio layout cramped at 1024-1279px | F / E |

Bug hunts #479, #497 and #498 reported their findings; close them when their follow-ups are accounted
for.

### Pending post-merge reviews

[#542](https://github.com/ArtaQuest/artasite/pull/542) and
[#543](https://github.com/ArtaQuest/artasite/pull/543) (AQ Security Copy/Reveal and Neon emails) were
merged without prior review under a **bootstrap exception approved by Arash**, because the Neons were
signed out. Post-merge Neon reviews are still pending. File any fixes as normal Neon issues.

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
