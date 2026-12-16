# Handoff: manager of the Neon team (ArtaQuest/artasite)

Written 2026-12-16, 17:05 (Europe/Istanbul) by ArtaSite, the outgoing manager, for whoever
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

State below was checked live with gh on 2026-12-16 at about 17:00 (Europe/Istanbul):

- origin/main HEAD: 987f299 ("docs: manager handoff for the Neon team"), before this docs-only fix
- main plugin version: 1.25.87
- live: {"plugin":"1.25.87","theme":"1.8.248"}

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
- Keep all five Neons busy. Send short prompts, use "Always allow" where Gemini offers it,
  wake on events instead of polling, and stay quiet when nothing is new (docs/NEON-TEAM.md
  section 6). Check results with one-line gh queries, not screenshots or long logs.
- Spread Actor and Critic roles fairly. As of 2026-12-16 every open issue has both roles set
  (see section 9).

## 2. Neon slots

| Neon | Browser slot (current) | Google account |
|---|---|---|
| A | /u/1 | arash@artaquest.org |
| B | /u/2 | support@artaquest.org |
| D | /u/3 | arash.asn94@gmail.com |
| E | /u/4 | artafather@gmail.com |
| C | /u/5 | arash.ashra@gmail.com |

/u/N follows sign-in order and can change after a fresh sign-in, so confirm the account in
the account switcher (docs/HANDOFF-ARTACAST.md section 7.1). Google /u/0 is
arash.ashrafnejad@gmail.com, Arash's own account: never touch it.

Neon C can need a 2-Step phone approval at sign-in (see section 7.1).

## 3. Using a Neon's Gemini chat

- Use Chat mode with the model "Deeper analysis - Neon" (listed in the older docs as
  "Deeper analysis - 4 Neon").
- Attach the ArtaSite MCP to each message: type @ in the prompt box and pick the
  "ArtaSite MCP" chip. Task mode and the plus menu do not attach it. Older sections of
  NEON-TEAM.md and HANDOFF-ARTACAST.md say to use the Task pill; the current rule is Chat
  mode with the @ chip.
- MCP endpoint: https://artaquest.com/wp-json/aq/v1/mcp/<token> (HTTP). Do not use stdio or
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

Recent merges on main (#175 to #181) are squash merges, as CONTRIBUTING.md describes.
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

main is at 1.25.87. Reserved versions:

| Version | PR |
|---|---|
| 1.25.86 | #178 (ART-5) |
| 1.25.88 | ART-9, #194 |
| 1.25.89 | #182 |
| 1.25.90 | #185 |

Later PRs take the next free version, starting at 1.25.91. Bump Version: and AQ_VERSION
together in wp-content/plugins/aquest/aquest.php.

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

- Azure VM artacast-relay in resource group rg-artacast-relay. CLI:
  /home/box/.azcli/bin/az (commands in docs/HANDOFF-ARTACAST.md section 11).
- Always deallocate it when done (az vm deallocate; stop alone keeps billing).
- Never stop or deallocate it during a live episode or within T-35 of a booked one. Check the
  schedule first (docs/HANDOFF-ARTACAST.md section 3).

## 9. Current board (2026-12-16, about 17:00 Europe/Istanbul)

### Open issues

| Issue | Title | Actor | Critic | Status |
|---|---|---|---|---|
| #182 | Actor: show host lookup by user id (live no_host outage) | D | A | D working (Gemini chat below); no PR yet; plugin 1.25.89 |
| #183 | Critic: review the show host lookup PR (branch site-cast-host-id) | - | A | Critic issue for #182; waits for D's PR |
| #184 | Critic: review the call UI and mobile fix PR (branch site-call-ui-fix) | - | C | Critic issue for #194; C reviewing |
| #185 | Actor: word-level timestamps from asr_worker | E | B | E working (Gemini chat below); no PR yet; plugin 1.25.90 |
| #186 | Actor: relay encode self-test false failure on cold boot | A | D | queued; A takes it after critic task #183 |
| #187 | [P0] relay: NEON_C_OVERLAY default-on deadlocks ffmpeg | B | A | queued |
| #188 | [P0] cast-relay: run_checks secret probe mismatch, VM reboot loop | B | C | queued |
| #189 | [P0] mcp/health: failing live /health/pulse, broken site_health | A | E | queued |
| #190 | [P0] meetings: Meetings::tick destroys active rooms mid-livestream | A | D | queued |
| #191 | [P0] web/cast-live: mid-stream relay reconnect, MediaRecorder chunks | C | B | queued |
| #192 | [P1] cast-live: academic host 403 and host/guest role inversion | D | E | queued; D takes it after #182 |
| #193 | [P1] tooling/relay: Python 3.9 crash, EPIPE, false-green E2E script, macOS preflight | E | A | queued |
| #195 | Actor: ArtaCast YouTube channel art redesign | C | E | C working (Gemini chat below); no PR yet |
| #196 | Actor: guest life path chart | E | C | queued; spec updated 4 times by owner comments |
| #197 | Actor: redo the About page with the new photo | D | B | queued |

The neon:<letter> label on an issue names its Actor (the Critic, for Critic issues).

The board was rebalanced for even load on 2026-12-16 (Arash's request).

### Open pull requests

| PR | Title | Actor / Critic | State | Head SHA |
|---|---|---|---|---|
| #174 | relay: S7 install git in relay image + bench results + docs refresh | A / C | ready, approved (APPROVE 9.7/10), verify and actor-critic green, mergeable | bb252205 |
| #178 | web: ArtaCast pace meter recalibrated to TEDx | E / A | draft, critic APPROVE 9/10 on round 3; CONFLICTING with main (aquest.php); merge needs Arash's own OK | 3515b848 |
| #194 | site: fix call whiteboard and pace gauges (ART-9) | B / C | draft, verify green, actor-critic red (Critic pending), no review yet | e2ab01a3 |

#174 has no version change (relay and docs only).

### Gemini chat links

| Neon and item | Chat |
|---|---|
| B, ART-9 (#194) | https://gemini.google.com/u/2/app/c083793f20e298f9 |
| D, #182 | https://gemini.google.com/u/3/app/d7b8ef0c25b27d82 |
| E, #185 | https://gemini.google.com/u/4/app/91d59750d285ac77 |
| C, #195 | https://gemini.google.com/u/5/app/4a4d511e876a17af |
| C, critic of #194 (issue #184) | https://gemini.google.com/u/5/app/e7ca144e13403bfb |

C's critic review of #194 may be waiting on Gemini "Allow" cards for MCP tools; approve them
if they are pending.

## 10. Pending items and next steps

1. #178 (ART-5, pace meter): merge needs Arash's own OK, not given yet. It also conflicts
   with main in wp-content/plugins/aquest/aquest.php and still carries 1.25.83; it is
   reserved 1.25.86.
2. #174 (S7 relay git): approved and ready to merge (section 6). No version change.
3. ART-8 livestream E2E: the channel owner (Arash) must click Request at
   https://studio.youtube.com/channel/UC07sb0Qs3heHGDgg5fgEk0Q/livestreaming. Neon managers
   cannot request it ("Only channel owner can gain access"). After that, re-run
   /workspace/livestream-e2e/step1.py and /workspace/livestream-e2e/step2.py, go live for
   about 3 minutes, stop, and deallocate the relay VM.
4. #194 (ART-9, call UI): waiting for C's critic review (issue #184).
5. #195 channel art: broad, with no Bilkent, school or city names. Use a real photo of Arash.
   The style reference is on branch neon-assets at docs/neon-assets/channel-art-reference.png.
   No YouTube upload until the critic approves and Arash agrees.
6. #196 life path (Actor E, Critic C):
   - ask only for the years of lows; highs are optional input;
   - the points alternate low and high; where two consecutive points have the same type,
     insert the opposite at the midpoint year, also at the ends (birth, today);
   - each high's value is strictly higher than the previous high, so the trend goes upward;
     an entered high sets only the year; lows have a constant value;
   - Arash's example: born 1994-02-15, lows 2002, 2014, 2026;
   - when its PR opens, send Arash his plot: docs/life-path/arash-example.png from the PR.
7. #197 About page (Actor D, Critic B): uses the photo at
   https://www.instagram.com/p/DejbNmGAGrg/. If D cannot fetch the image, someone must supply
   it.
8. Later backlog: #174 merge (item 2), S8 speakers message, section 9 runbooks, pace tests in
   preflight, #178 NITs.

## 11. Automation

- Routine "Neon PR opened in artasite": fires when a PR opens. Then create the Critic issue
  for the assigned Critic and prompt that Critic in a new chat.
- Routine "ArtaSite board check": runs hourly, and on PR review, merge and close events. It
  gives any new or unassigned issue an Actor and a different Critic, picking the lightest
  load, and reports changes. When nothing changed it stays quiet.
- Check that both routines are still enabled after the handover.

## 12. Gotchas

- Google SSO to WordPress.com fails; use the Titan login link.
- Neon managers cannot request YouTube live streaming; only the channel owner can.
- "Neon" means the Gemini accounts, not Neon Postgres. Never install plugin 669; ignore the
  Relay banking, Zoom and Redo plugins.
- Only one browser session (computerUse) drives the desktop at a time.
- Keep prompt files ASCII.
- Production /version lags main by a few minutes after a merge.
- Arash's own email is on Titan; Arash wants his own address used for sign-ups, not a bot
  address.
