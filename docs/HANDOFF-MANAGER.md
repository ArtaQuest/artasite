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

State below was checked live on 2026-12-17 (Europe/Istanbul):

- origin/main HEAD: `9cdf537`
- main plugin version: `1.25.115`
- live: `{"plugin":"1.25.115","theme":"1.8.248"}`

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
- Spread Actor and Critic roles fairly. As of 2026-12-17 every active issue has its roles
  tracked on the board (see section 9).

## 2. Neon accounts

| Neon | Google account | Browser slot |
|---|---|---|
| A | arash@artaquest.org | confirm the email in the account switcher; slot numbers change after re-sign-in |
| B | support@artaquest.org | confirm the email in the account switcher; slot numbers change after re-sign-in |
| C | arash.ashra@gmail.com | confirm the email in the account switcher; slot numbers change after re-sign-in |
| D | arash.asn94@gmail.com | confirm the email in the account switcher; slot numbers change after re-sign-in |
| E | artafather@gmail.com | confirm the email in the account switcher; slot numbers change after re-sign-in |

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

`main` is at `1.25.115`. Reserved versions for open plugin/web PRs and branches:

| Version | PR / branch |
|---|---|
| 1.25.116 | [#246](https://github.com/ArtaQuest/artasite/pull/246) (issue [#234](https://github.com/ArtaQuest/artasite/issues/234), `web-castlive-cleanup-234`) |
| 1.25.119 | [#269](https://github.com/ArtaQuest/artasite/pull/269) (issue [#243](https://github.com/ArtaQuest/artasite/issues/243), `mcp-relay-ops-243`, Azure Run Command MCP tools) |
| 1.25.121 | [#273](https://github.com/ArtaQuest/artasite/pull/273) (issue [#271](https://github.com/ArtaQuest/artasite/issues/271), `svg-use-chain-271`, `Svg::uses_bounded()` fix) |

Note: [#218](https://github.com/ArtaQuest/artasite/pull/218) (issue
[#196](https://github.com/ArtaQuest/artasite/issues/196)) currently carries `1.25.114`
(below `main` `1.25.115`) and will need the next free version when synced;
[#275](https://github.com/ArtaQuest/artasite/issues/275) (live founder byline) will also
take the next free version when its PR opens. Later plugin/web PRs take the next free version
(`1.25.117`, `1.25.118`, `1.25.120`, or `1.25.122+`; re-check `main` and open PRs before
bumping). Bump `Version:` and `AQ_VERSION` together in `wp-content/plugins/aquest/aquest.php`.
Docs-only and test-only PRs do not bump the version.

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

## 9. Current board (2026-12-17, Europe/Istanbul)

### Open issues and active assignments

| Issue | Title | Actor | Critic | Status |
|---|---|---|---|---|
| [#195](https://github.com/ArtaQuest/artasite/issues/195) | ArtaCast YouTube channel art redesign | C | D | PR [#206](https://github.com/ArtaQuest/artasite/pull/206) open (draft, `verify` green, REQUEST CHANGES 8/10; local PNG render, `main` sync & Arash visual approval pending) |
| [#196](https://github.com/ArtaQuest/artasite/issues/196) | Guest life path chart (degrees of freedom over years) | A (fixes D/E) | B | PR [#218](https://github.com/ArtaQuest/artasite/pull/218) open (draft, plugin `1.25.114` — needs next free version on `main` sync, `verify` & `actor-critic` green, Critic B APPROVE 9/10; awaiting Arash plot sign-off) |
| [#197](https://github.com/ArtaQuest/artasite/issues/197) | Redo the About page with the new photo | A | B | Hero layout merged in PR [#205](https://github.com/ArtaQuest/artasite/pull/205); issue open pending Arash's photo asset |
| [#234](https://github.com/ArtaQuest/artasite/issues/234) | web/cast-live: release live audio mix on End live, keep `stop(quiet)` silent, fix & wire FIFO test | B | D (orig A) | PR [#246](https://github.com/ArtaQuest/artasite/pull/246) open (draft, plugin `1.25.116`, `verify` green, REQUEST CHANGES 9.5/10) |
| [#240](https://github.com/ArtaQuest/artasite/issues/240) | docs: HANDOFF-MANAGER follow-ups after #233 and #237 (board, backlog, mailbox note) | B (fix round C) | E | PR [#259](https://github.com/ArtaQuest/artasite/pull/259) open (draft, docs only; fix round synced to `main` `9cdf537` / `1.25.115`, awaiting Critic E re-review) |
| [#243](https://github.com/ArtaQuest/artasite/issues/243) | mcp: relay logs, allowlisted exec and deploy through Azure Run Command | A | C | PR [#269](https://github.com/ArtaQuest/artasite/pull/269) open (draft, planned plugin `1.25.119`, `verify` green, REQUEST CHANGES 4/10) |
| [#261](https://github.com/ArtaQuest/artasite/issues/261) | tests: unit-test `Cities::fold` against gazetteer's folded search column | B | E | PR [#263](https://github.com/ArtaQuest/artasite/pull/263) open (draft, `verify` green; awaiting Critic E review) |
| [#262](https://github.com/ArtaQuest/artasite/issues/262) | docs: name MCP relay tools as no-CLI path in `HANDOFF-ARTACAST` section 3 | B | E | PR [#267](https://github.com/ArtaQuest/artasite/pull/267) open (draft, docs only, `verify` green; awaiting Critic E review) |
| [#264](https://github.com/ArtaQuest/artasite/issues/264) | tests: unit-test DOI short links (`/d/p`, `/d/a`, `/d/n` builders and redirect) | A | D | Queued (branch `tests-doi-264` created; no PR yet) |
| [#265](https://github.com/ArtaQuest/artasite/issues/265) | tests: `Health::check_brand()` follow-ups from #253 review (missing `--yang`, exact drift strings) | C | D | PR [#274](https://github.com/ArtaQuest/artasite/pull/274) open (draft, `verify` green; awaiting Critic D review) |
| [#266](https://github.com/ArtaQuest/artasite/issues/266) | relay tests: wait for `ready` message instead of fixed 15 ms sleep in `startCase()` | C | E | PR [#270](https://github.com/ArtaQuest/artasite/pull/270) open (draft, `verify` green; awaiting Critic E review) |
| [#271](https://github.com/ArtaQuest/artasite/issues/271) | svg: refuse `<use>` targeting a `<use>` (chained or self reuse) in `Svg::uses_bounded()` | A | D | PR [#273](https://github.com/ArtaQuest/artasite/pull/273) open (draft, plugin `1.25.121`, `verify` failing; fix in progress) |
| [#272](https://github.com/ArtaQuest/artasite/issues/272) | tests: unit-test `Usage` pricing helpers (`tier`, `azure_usd`, `usd_to_coins`, `meter`) | D | A | Queued (branch `tests-usage-272` created; no PR yet) |
| [#275](https://github.com/ArtaQuest/artasite/issues/275) | about: founder byline pulls avatar, name and link live from the `artaceo` account | E | D | Queued (no PR yet) |
| [#276](https://github.com/ArtaQuest/artasite/issues/276) | tests: unit-test `Season` calendar (new-moon resets at 10:00 New York, full moon, labels) | C | E | Queued (branch `tests-season-276` created; no PR yet) |

Recently merged assignments: [#190](https://github.com/ArtaQuest/artasite/issues/190) /
[#201](https://github.com/ArtaQuest/artasite/pull/201) (Neon C),
[#224](https://github.com/ArtaQuest/artasite/issues/224) /
[#229](https://github.com/ArtaQuest/artasite/pull/229) (Neon B),
[#219](https://github.com/ArtaQuest/artasite/issues/219) /
[#221](https://github.com/ArtaQuest/artasite/pull/221) (Neon A),
[#202](https://github.com/ArtaQuest/artasite/issues/202) /
[#216](https://github.com/ArtaQuest/artasite/pull/216) (Neon A),
[#235](https://github.com/ArtaQuest/artasite/issues/235) /
[#237](https://github.com/ArtaQuest/artasite/pull/237) (Neon C),
[#232](https://github.com/ArtaQuest/artasite/issues/232) /
[#233](https://github.com/ArtaQuest/artasite/pull/233) (Neon C, draft by A),
[#220](https://github.com/ArtaQuest/artasite/issues/220) /
[#230](https://github.com/ArtaQuest/artasite/pull/230) (Neon B),
[#241](https://github.com/ArtaQuest/artasite/issues/241) /
[#245](https://github.com/ArtaQuest/artasite/pull/245) (Neon C),
[#239](https://github.com/ArtaQuest/artasite/issues/239) /
[#244](https://github.com/ArtaQuest/artasite/pull/244) (Neon D),
[#236](https://github.com/ArtaQuest/artasite/issues/236) /
[#247](https://github.com/ArtaQuest/artasite/pull/247) (Neon D),
[#248](https://github.com/ArtaQuest/artasite/issues/248) /
[#252](https://github.com/ArtaQuest/artasite/pull/252) (Neon D),
[#249](https://github.com/ArtaQuest/artasite/issues/249) /
[#251](https://github.com/ArtaQuest/artasite/pull/251) (Neon D),
[#238](https://github.com/ArtaQuest/artasite/issues/238) /
[#250](https://github.com/ArtaQuest/artasite/pull/250) (Neon E),
[#242](https://github.com/ArtaQuest/artasite/issues/242) /
[#253](https://github.com/ArtaQuest/artasite/pull/253) (Neon E),
[#254](https://github.com/ArtaQuest/artasite/issues/254) /
[#257](https://github.com/ArtaQuest/artasite/pull/257) (Neon E),
[#231](https://github.com/ArtaQuest/artasite/issues/231) /
[#258](https://github.com/ArtaQuest/artasite/pull/258) (Neon A),
[#255](https://github.com/ArtaQuest/artasite/issues/255) /
[#256](https://github.com/ArtaQuest/artasite/pull/256) (Neon C), and
[#260](https://github.com/ArtaQuest/artasite/issues/260) /
[#268](https://github.com/ArtaQuest/artasite/pull/268) (Neon E).

The `neon:<letter>` label on an issue names its Actor (or the Critic, for Critic issues).

### Open pull requests

| PR | Title | Actor / Critic | State | Head SHA |
|---|---|---|---|---|
| [#178](https://github.com/ArtaQuest/artasite/pull/178) | web: ArtaCast pace meter recalibrated to TEDx (30 s needle, interims, one clock) | E / A | draft, `verify` green, critic APPROVE 9/10; conflicts with `main` (`aquest.php`); merge needs Arash's own OK | `3515b848` |
| [#206](https://github.com/ArtaQuest/artasite/pull/206) | artacast: broad channel banner wording + real host portrait (#195) | C / D | draft, `verify` green, `actor-critic` red (REQUEST CHANGES 8/10; local PNG render, `main` sync & Arash sign-off pending) | `6401e40c` |
| [#218](https://github.com/ArtaQuest/artasite/pull/218) | Guest life path chart (degrees of freedom over years) (#196) | A (fixes D/E) / B | draft, `verify` & `actor-critic` green, Critic B APPROVE 9/10, plugin `1.25.114` (needs next free version on `main` sync); awaiting Arash plot sign-off | `844a9181` |
| [#246](https://github.com/ArtaQuest/artasite/pull/246) | web/cast-live: release live audio mix on End live, keep `stop(quiet)` silent, fix & wire FIFO test (#234) | B / D (orig A) | draft, `verify` green, plugin `1.25.116`, REQUEST CHANGES 9.5/10 | `4b5a107a` |
| [#259](https://github.com/ArtaQuest/artasite/pull/259) | docs: refresh HANDOFF-MANAGER board, backlog, and mailbox note (#240) | B (fix round C) / E | draft, docs only, synced to `main` (`9cdf537` / `1.25.115`); fix round awaiting Critic E re-review | (this PR) |
| [#263](https://github.com/ArtaQuest/artasite/pull/263) | tests: unit-test `Cities::fold` against `data/cities.tsv` and wire into preflight (#261) | B / E | draft, `verify` green; awaiting Critic E review | `a9e37c8e` |
| [#267](https://github.com/ArtaQuest/artasite/pull/267) | docs: name MCP relay tools as no-CLI path in `HANDOFF-ARTACAST` section 3 (#262) | B / E | draft, docs only, `verify` green; awaiting Critic E review | `ada649b4` |
| [#269](https://github.com/ArtaQuest/artasite/pull/269) | mcp: relay logs, allowlisted exec, deploy and rollback via Azure Run Command (#243) | A / C | draft, `verify` green, planned plugin `1.25.119`, REQUEST CHANGES 4/10 | `ee86a5cf` |
| [#270](https://github.com/ArtaQuest/artasite/pull/270) | relay tests: wait for `ready` message instead of fixed 15 ms sleep in `startCase()` (#266) | C / E | draft, `verify` green; awaiting Critic E review | `8585508b` |
| [#273](https://github.com/ArtaQuest/artasite/pull/273) | svg: refuse direct and self-referencing `<use>` chains in `Svg::uses_bounded()` (#271) | A / D | draft, `verify` failing, plugin `1.25.121`; fix in progress | `9b699080` |
| [#274](https://github.com/ArtaQuest/artasite/pull/274) | tests: cover missing `--yang` and exact drift strings in `test-health.php` (#265) | C / D | draft, `verify` green; awaiting Critic D review | `8281bf49` |

### Gemini chat links

Active Gemini chat URLs are tracked in the manager's local state file rather than committed
here.

## 10. Pending items and next steps

1. [#178](https://github.com/ArtaQuest/artasite/pull/178) (ART-5, pace meter): merge needs
   Arash's own OK, not given yet. It also conflicts with `main` in
   `wp-content/plugins/aquest/aquest.php` and still carries `1.25.83`; rebase onto `main`
   and take the next free version if approved.
2. ART-8 livestream E2E: the channel owner (Arash) must click Request at
   https://studio.youtube.com/channel/UC07sb0Qs3heHGDgg5fgEk0Q/livestreaming. Neon managers
   cannot request it ("Only channel owner can gain access"). After that, re-run
   /workspace/livestream-e2e/step1.py and /workspace/livestream-e2e/step2.py, go live for
   about 3 minutes, stop, and deallocate the relay VM.
3. [#195](https://github.com/ArtaQuest/artasite/issues/195) /
   [#206](https://github.com/ArtaQuest/artasite/pull/206) channel art: broad wording, no
   Bilkent, school or city names; use a real photo of Arash. The style reference is on branch
   `neon-assets` at `docs/neon-assets/channel-art-reference.png`. Banner PNGs need local
   regeneration (`node scripts/artacast-brand/gen.mjs`) and Arash's visual approval before
   merging or uploading to YouTube.
4. [#196](https://github.com/ArtaQuest/artasite/issues/196) /
   [#218](https://github.com/ArtaQuest/artasite/pull/218) life path:
   - ask only for the years of lows; highs are optional input;
   - the points alternate low and high; where two consecutive points have the same type,
     insert the opposite at the midpoint year, also at the ends (birth, today);
   - each high's value is strictly higher than the previous high, so the trend goes upward;
     an entered high sets only the year; lows have a constant value;
   - Arash's example: born 1994-02-15, lows 2002, 2014, 2026;
   - send Arash his plot (`docs/life-path/arash-example.svg` / `render_example.py` ->
     `arash-example.png`) before merge.
5. Later backlog: S8 speakers message, section 9 live checks, #178 NITs.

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
