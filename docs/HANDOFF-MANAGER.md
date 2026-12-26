# Handoff: manager of the Neon team (ArtaQuest/artasite)

Written 2026-12-16, 17:05, refreshed 2026-12-18, 14:58, 2026-12-22, 11:10, and again
2026-12-22, 16:40 (Europe/Istanbul) by ArtaSite (outgoing manager, retired on Arash's request)
for whoever takes over as manager of the Neon team on ArtaQuest/artasite (artaquest.com).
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

State below was checked live on 2026-12-22 16:40 (Europe/Istanbul) while finalizing the handoff:

- `origin/main` HEAD: `a4de0436517acbe6ce1ea6166aa497614c1bb4e9` (PR #316, #288 symmetric logo generator; deploy run `51057555528` succeeded 2026-12-22 15:32 Europe/Istanbul)
- `main` plugin version: `1.25.135`, theme `1.8.250`
- live: `{"plugin":"1.25.135","theme":"1.8.250"}` (verified with `?cb=$(date +%s)`)
- next free versions: plugin `1.25.138` (`#311` uses `1.25.136`, `#335` assigned `1.25.137`), theme `1.8.254` (`#335` assigned `1.8.252`, `#324` uses `1.8.253`)
- The plain `/wp-json/aq/v1/version` URL is CDN-cached, so always add a cache-buster: `?cb=$(date +%s)`.

Re-check before acting:

    git fetch origin && git log --oneline -1 origin/main
    gh issue list -R ArtaQuest/artasite --state open --label neon-task --json number,title,labels
    gh pr list -R ArtaQuest/artasite --state open
    curl -s "https://artaquest.com/wp-json/aq/v1/version?cb=$(date +%s)"

## 1. The manager role

The manager is only a relay between Arash and the Neons.

- The Neons (Gemini accounts) do the building, investigating, reviewing and testing. The
  manager writes no product code.
- The manager assigns work evenly through GitHub issues labelled `neon-task` plus `neon:A` ..
  `neon:E`.
- Every issue has an Actor and a different Neon as Critic. The issue body starts with the line

      **Assignment:** Actor Neon X, Critic Neon Y.

- When the Actor's PR opens, the Critic gets a separate Critic review (different Neon).
- Neons pull their next issue through the ArtaSite MCP (`task_next`, `task_claim`,
  `task_report`), or from the "run your next task" prompt in `docs/neon-prompts/next.md`.
- Neons coordinate directly through the Neon mailbox (`neon_whoami`, `neon_inbox`, `neon_send`,
  `neon_reply`) over ArtaSite MCP (live since plugin `1.25.113`,
  [#216](https://github.com/ArtaQuest/artasite/pull/216)); every Neon calls `neon_whoami` +
  `neon_inbox` at the start of each job.
- Keep all five Neons busy (2 jobs per Neon, 10 total). Send short ASCII prompts, wake on
  events instead of polling, and stay quiet when nothing is new (docs/NEON-TEAM.md section 6).
  Check results with one-line `gh` queries.
- The `neon:<letter>` label should name the current Actor; when it does not, the Neon's
  `task_report` is refused.

## 2. Neon accounts

Verified in the browser switcher on 2026-12-22 afternoon (Europe/Istanbul):

| Slot | Account | Role | Notes |
|---|---|---|---|
| `/u/0` (`authuser=0`) | `arash.ashrafnejad@gmail.com` | **PROTECTED** | **Arash's personal account. Never touch.** |
| `/u/1` (`authuser=1`) | `arash@artaquest.org` | Neon A | |
| `/u/2` (`authuser=2`) | `support@artaquest.org` | Neon B | Ignore Chrome's stale saved password |
| `/u/3` (`authuser=3`) | `arash.asn94@gmail.com` | Neon D | |
| `/u/4` (`authuser=4`) | `artafather@gmail.com` | Neon E | |
| `/u/5` (`authuser=5`) | `arash.ashra@gmail.com` | Neon C | Do not click "Try another way" at sign-in |

Browser slot numbers follow sign-in order and change whenever an account signs out and back
in, so always confirm the email in the account switcher rather than relying on slot numbers.

## 3. Using a Neon's Gemini chat

- Use **Chat mode**, model **"Deeper analysis - Neon"** (button shows `"Neon"`; switch off
  `"Everyday help / Helium"`), and attach the **@ArtaSite MCP** chip to each message.
- Call `neon_whoami` and `neon_inbox` at the start of each job and coordinate via `neon_send` /
  `neon_reply`.
- MCP endpoint: `https://artaquest.com/wp-json/aq/v1/mcp/<token>` (HTTP). Do not use stdio or
  the Cloudflare tunnel.
- Use a NEW chat for each critic round. The Actor and the Critic must be different Neons, and
  the same Critic re-verifies fix rounds.
- Keep prompt files ASCII.
- Open one Gemini tab at a time per browser dispatch; run only one browser session on the
  desktop at a time.

## 4. Credentials

- Get the Neon logins only through `tools/neon-creds.sh`, which writes
  `/home/box/.secrets/neon-google.env` (mode 600) with `NEON_A_EMAIL` / `NEON_A_PASSWORD` ..
  `NEON_E_EMAIL` / `NEON_E_PASSWORD`. Needs `gh` logged in as `artafather` or `ArtaCEO`.
- Never ask Arash for credentials unless `neon-creds.sh` fails.
- Never print, echo, log or commit secrets. Pass a password only into the browser sign-in
  field via clipboard (`/workspace/artasite-mgr/clip.sh <LETTER>`, then `clip.sh clear`).
- Other box-local secret files (paths only): `/home/box/.secrets/artasite-mcp.env`,
  `/home/box/.secrets/relay-ops-sp.json`.

## 5. PROTOCOL Actor/Critic flow

- Every assignment has an Actor and a different Critic. The Critic lists MUST, SHOULD and NIT
  findings, a verdict and a score out of 10, and submits through `review_submit`.
- Fix rounds go back to the same Actor and are re-verified by the same Critic in a new chat.
- The PR body must contain, under `## Actor-Critic Protocol`:
  - **Manager:** ArtaSite
  - **Actor:** Neon X (Gemini)
  - **Critic:** Neon Y (Gemini), different from the Actor
  - **Critic verdict / score:** SHIP, Approve or FIX-THEN-SHIP, with the score
  - **All MUSTs fixed:** yes
  - Gemini chat links for every Actor and Critic round
- CI's `actor-critic` check (`tools/pr-protocol-check.py`) enforces these fields. It stays red
  until the Critic approves and all MUSTs are fixed.
- If Gemini fell back to another model (for example "Hydrogen"), note it in the PR body.
- Deadlock: if Actor and Critic still disagree after 2 fix rounds, escalate to `artafather`.

## 6. Merge procedure

Recent merges on `main` are squash merges:

    gh pr ready <N> -R ArtaQuest/artasite            # if the PR is still a draft
    gh pr merge <N> -R ArtaQuest/artasite --squash \
      --subject "<PR title> (#<N>)" \
      --body "<short summary: what changed, Actor, Critic, verdict; no trailer>"

Write Actor and Critic **inline** in a sentence inside the body. Do not put `Actor: ...` or
`Critic: ...` on their own trailing lines: git parses those lines as trailers, and
`git log -1 --format='%(trailers)'` is then not empty (this happened on `abf6005`, PR #327).

Before merging: Critic APPROVE, all MUSTs fixed, `actor-critic` and `verify` green, preflight
green, no secrets, version correct.

After merging:

1. `git fetch origin && git log -1 --format='%(trailers)' origin/main` (must be empty)
2. Poll `curl -s "https://artaquest.com/wp-json/aq/v1/version?cb=$(date +%s)"` until the new
   version is live. A green check is not a deploy.
3. Close the Actor/Critic issues and assign freed Neons their next tasks.

Only one merge at a time.

### Plugin and theme version reservations

`main` is at plugin `1.25.135`, theme `1.8.250`.
Next free versions: plugin `1.25.138`, theme `1.8.254`.

| PR / issue | Version | State |
|---|---|---|
| [#325](https://github.com/ArtaQuest/artasite/pull/325) (#321) | plugin `1.25.124` | merged (`5e94b0f`) |
| [#327](https://github.com/ArtaQuest/artasite/pull/327) (#317) | plugin `1.25.127` | merged (`abf6005`) |
| [#331](https://github.com/ArtaQuest/artasite/pull/331) (#319) | plugin `1.25.128` | merged (`1b97c99`) |
| [#330](https://github.com/ArtaQuest/artasite/pull/330) (#320) | plugin `1.25.132` | merged (`3110c16`) |
| [#329](https://github.com/ArtaQuest/artasite/pull/329) (#322) | plugin `1.25.133` | merged (`ac722f3`) |
| [#333](https://github.com/ArtaQuest/artasite/pull/333) (#318) | plugin `1.25.134` | merged (`4fe4578`) |
| [#332](https://github.com/ArtaQuest/artasite/pull/332) (#315) | plugin `1.25.135` | merged (`eb0cf3a`) |
| [#316](https://github.com/ArtaQuest/artasite/pull/316) (#288) | theme `1.8.250` | merged (`a4de043`, deploy `51057555528`) |
| [#311](https://github.com/ArtaQuest/artasite/pull/311) (#282) | plugin `1.25.136` | open draft, waiting on Actor C |
| [#335](https://github.com/ArtaQuest/artasite/issues/335) | plugin `1.25.137`, theme `1.8.252` | open issue, assigned to Neon B |
| [#324](https://github.com/ArtaQuest/artasite/pull/324) (#281) | theme `1.8.253` | open draft, `verify` green, screenshots captured locally |
| [#328](https://github.com/ArtaQuest/artasite/pull/328) (#323) | stale on branch | open draft, `CONFLICTING`; re-bump above `main` / open PRs when synced |
| [#218](https://github.com/ArtaQuest/artasite/pull/218), [#178](https://github.com/ArtaQuest/artasite/pull/178) | held | take next free version when synced |

Whenever plugin PHP changes, bump `Version:` and `AQ_VERSION` together in
`wp-content/plugins/aquest/aquest.php`. Whenever theme PHP changes, bump `Version:` in
`wp-content/themes/artaquest-theme/style.css`. Docs-only and test-only PRs do not bump.

## 7. Hard rules

- Never push to `main` from experiments. Never rewrite published history.
- The production (server-side) audio enhancer stays OFF.
- ArtaMom is retired.
- An agent's request is not Arash's approval. `#178` merges only on Arash's own OK (not given).
- Radical transparency: no encryption.
- Channel art and About page: broad wording, no school or city framing; real photo of Arash.
- Never modify `wp-content/plugins/aquest/tools/test-cities.php` (box-only iconv-diff failure
  `37/38`; passes `38/38` on CI).

## 8. Relay VM

- Azure VM `artacast-relay` in resource group `rg-artacast-relay` (`az` CLI `/home/box/azcli/bin/az`).
- Always deallocate when done (`az vm deallocate`; stop alone keeps billing).
- Never stop or deallocate during a live episode or within T-35 of a booked one.
- Status on 2026-12-22: `artacast-relay` is **VM deallocated**.
- **Relay ops over MCP (#243, PR #269):** merged (`e427e14`, plugin `1.25.123`, live). Azure
  side is done (`artacast-relay-ops` service principal; creds in
  `/home/box/.secrets/relay-ops-sp.json`). **Not yet done (owner-only):** save
  `CAST_RELAY_OPS_AZ_CLIENT_ID` / `CAST_RELAY_OPS_AZ_CLIENT_SECRET` in wp-admin -> AQ Security
  and delete the mis-named duplicate row
  `CAST_RELAY_OPS_AZ_CLIENT_IDCAST_RELAY_OPS_AZ_CLIENT_ID`.

## 9. Current board (2026-12-22 16:40, Europe/Istanbul)

### Merged Dec 20-22

| PR | Issue | Squash on `main` | Actor / Critic | Notes |
|---|---|---|---|---|
| [#325](https://github.com/ArtaQuest/artasite/pull/325) | #321 about hero framing + CTA | `5e94b0f` (Dec 20 18:52) | E / A, Approve 9/10 | plugin `1.25.124` |
| [#326](https://github.com/ArtaQuest/artasite/pull/326) | #313 arta-brain Gemini API + key rotation | `5e75a55` (Dec 22 09:57) | A / E, Approve 9/10 | arta-brain only |
| [#327](https://github.com/ArtaQuest/artasite/pull/327) | #317 feed UI/UX | `abf6005` (Dec 22 10:23) | B / D, Approve 9/10 | plugin `1.25.127`; has `Actor:`/`Critic:` trailers |
| [#331](https://github.com/ArtaQuest/artasite/pull/331) | #319 birthday numerology default avatar | `1b97c99` (Dec 22 10:32) | B / E, Approve 9/10 | plugin `1.25.128` |
| [#330](https://github.com/ArtaQuest/artasite/pull/330) | #320 admin Neon dev dashboard | `3110c16` (Dec 22 11:04) | B / D, Approve 9/10 | plugin `1.25.132` |
| [#329](https://github.com/ArtaQuest/artasite/pull/329) | #322 default YOU CAN profile cover | `ac722f3` (Dec 22 14:33) | B / C, Approve 9/10 | plugin `1.25.133` |
| [#333](https://github.com/ArtaQuest/artasite/pull/333) | #318 `@arta` canonical handle | `4fe4578` (Dec 22 14:44) | B / D, Approve 9/10 | plugin `1.25.134`; optional SHOULD: dead `ARTA_HANDLE = "artabot"` export in `api.ts` |
| [#332](https://github.com/ArtaQuest/artasite/pull/332) | #315 mcp `gh_create_issue` tool | `eb0cf3a` (Dec 22 15:03) | E / A, Approve 9/10 | plugin `1.25.135` |
| [#316](https://github.com/ArtaQuest/artasite/pull/316) | #288 symmetric logo generator | `a4de043` (Dec 22 15:28) | B / D, Approve 9/10 | theme `1.8.250`, deploy `51057555528` (15:32); optional SHOULDs below |

Optional follow-up SHOULDs left from afternoon merges:
- From `#333`: remove dead `ARTA_HANDLE = "artabot"` export in `api.ts`.
- From `#316`: extend `test_inline_spa_marks_match_symmetric_spec` in `test_brand_kit.py` to cover
  `functions.php`, `template-aq-app.php`, `ui.tsx`, `episode-frame.ts`; Arta Coin icons
  (`CoinDisc.tsx`, `CoinMark` in `currency.ts`) still use `M43.33`.

### Open pull requests (7 open: 4 non-held + 3 held)

| PR | Issue | Actor / Critic | Branch @ head | CI | Latest review | Next step |
|---|---|---|---|---|---|---|
| [#324](https://github.com/ArtaQuest/artasite/pull/324) | #281 | D / C | `call-mobile-ui-281` @ `22d35c7` (theme `1.8.253`) | `verify` **PASS** (run `51068891801`), `actor-critic` fail; MERGEABLE | C REQUEST CHANGES 9/10 (15:52, `issuecomment-7951608958`) — both code fixes passed; only MUST is visual screenshots or owner waiver | **Closest to merge.** 56 local screenshots are done (see note below). Decide on the minor filmstrip thumbnail label overlap nit (`360x640`/`390x844`), post verification comment/contact sheet, send Critic C final sign-off prompt, then merge |
| [#311](https://github.com/ArtaQuest/artasite/pull/311) | #282 | C / D | `call-mobile-media-282` @ `23510e4` (plugin `1.25.136`) | `verify` pass, `actor-critic` fail; MERGEABLE | D REQUEST CHANGES 6/10 (Dec 20) | Waiting on Actor C fix round (`webrtc.ts` ABR false shedding + track swap encoder settings + PR body refresh), then Critic D re-review |
| [#328](https://github.com/ArtaQuest/artasite/pull/328) | #323 | A / E | `neon-a/lyric-video-323` @ `0b23ed5` | `verify` pass, `actor-critic` fail; **CONFLICTING** | E REQUEST CHANGES 7/10 (Dec 22 10:39, `issuecomment-7941746613`) | Waiting on Actor A fix round + conflict sync + version bump, then Critic E re-review |
| [#334](https://github.com/ArtaQuest/artasite/pull/334) | docs | manager | `docs/handoff-manager-1222` (this PR) | docs-only | none | Handoff PR (refresh/close as incoming manager prefers) |
| [#178](https://github.com/ArtaQuest/artasite/pull/178) | pace meter | E / A | `site-pace-tedx` @ `3515b84` | `DIRTY` | A APPROVE 9/10 | **held: only on Arash's own OK** |
| [#206](https://github.com/ArtaQuest/artasite/pull/206) | #195 | C / E | `site-channel-art-195` @ `6401e40` | `MERGEABLE` | D REQUEST CHANGES 8/10 | **held for Arash** (photo + upload agreement) |
| [#218](https://github.com/ArtaQuest/artasite/pull/218) | #196 | A / B | `site-life-path-196` @ `844a918` | `DIRTY` | B APPROVE 9/10 | **held for Arash** (plot approval) |

### PR #324 local acceptance screenshots (captured 2026-12-22 16:38, NOT committed)

- Harness: `/workspace/artasite-mgr/pr324-harness/` (Vite on port 5325 = `before` at `origin/main` `a4de043` in `/workspace/artasite-mgr/wt-before-a4de043`; port 5324 = `after` at `22d35c7` in `/workspace/artasite-mgr/wt-324`). `22d35c7` differs from `7469368` only by `style.css` `Version: 1.8.253`.
- Artifacts: `/workspace/artasite-mgr/pr324-shots/` — 56 PNGs, `contact-sheet.png` (8 cols x 7 rows), and `results.json`.
- Matrix: 7 viewports (`360x640`, `640x360`, `390x844`, `844x390`, `768x1024`, `1024x768`, `1280x800`) x 4 views (`prejoin`, `roomcall`, `roomcall-more`, `roomthread`) x 2 sides (`before`, `after`).
- Overflow check: **56/56 pass `scrollWidth <= innerWidth`** (`fails: 0`; `scrollWidth === innerWidth === viewport width` on every shot; `remoteTilesWithVideo: 2` on all RoomCall/RoomCall-more/RoomThread shots; 0 page errors except favicon 404).
- Visual notes & gaps spotted during inspection:
  1. On `360x640` and `390x844` `after` shots, the secondary remote filmstrip thumbnail (`Sara Ahmadi`) is small enough that the signal badge, `...` menu button, and `Sara Ahm...` label overlap/crowd each other. Decide with Arash whether to fix on `#324` before merge or defer as a follow-up.
  2. Mocked rooms API + canvas `captureStream` + 2 mocked remote peers answering real WebRTC offers (not a signed-in live room).
  3. `RoomThread` shows the active call header (`Study room - 3 members - 3 in the call`) and call panel rather than the message list because the mocked user is `in_call`.
  4. On landscape/desktop widths the More menu renders as a popover instead of a bottom sheet (intended component behavior).
- Note: Posting the verification comment on PR #324 was held by Auto-review during handoff (not posted yet); Arash has the contact sheet in chat and the incoming manager can post/attach as needed.
- PR #324 SHOULD from Critic C: sync `aquest.php` bump at deploy if needed.

### Open `neon-task` issues (6 open: 4 non-held + 2 held)

| Issue | Title | Actor | Critic | Label | State / Next step |
|---|---|---|---|---|---|
| [#335](https://github.com/ArtaQuest/artasite/issues/335) | [P2] feed: admin ability (@artaceo) to hide posts from main feed | B | E | `neon:B` | 0 comments, no PR yet; assigned plugin `1.25.137`, theme `1.8.252`. Check Neon B chat below |
| [#323](https://github.com/ArtaQuest/artasite/issues/323) | [P2] studio: integrate Lyric Video Producer + public API | A | E | `neon:A` | PR [#328](https://github.com/ArtaQuest/artasite/pull/328); fix round in Neon A chat |
| [#282](https://github.com/ArtaQuest/artasite/issues/282) | [P2] call backend/media mobile | C | D | `neon:C` | PR [#311](https://github.com/ArtaQuest/artasite/pull/311); fix round in Neon C chat |
| [#281](https://github.com/ArtaQuest/artasite/issues/281) | [P2] call UI/UX mobile-first | D | C | `neon:D` | PR [#324](https://github.com/ArtaQuest/artasite/pull/324); screenshots done locally, awaiting Critic C sign-off / filmstrip nit call |
| [#196](https://github.com/ArtaQuest/artasite/issues/196) | Actor: guest life path chart | A | B | `neon:A` | **Held for Arash.** PR [#218](https://github.com/ArtaQuest/artasite/pull/218) |
| [#195](https://github.com/ArtaQuest/artasite/issues/195) | Actor: ArtaCast YouTube channel art redesign | C | E | `neon:C` | **Held for Arash.** PR [#206](https://github.com/ArtaQuest/artasite/pull/206) |

### Active Gemini chat links (afternoon Dec 22)

Check these before opening new chats so work is not duplicated (verify account email in switcher):

| Neon | Slot | Chat | Job |
|---|---|---|---|
| A | `/u/1` | https://gemini.google.com/u/1/app/8091ea72e0a4f9ef | PR #328 fix round (`A1-fix-328.txt`) |
| B | `/u/2` | https://gemini.google.com/u/2/app/e0db4212e77432c3 | Issue #335 (`B1-issue-335.txt`, plugin `1.25.137` / theme `1.8.252`) |
| C | `/u/5` | https://gemini.google.com/u/5/app/5d1076e0246de6f7 | Critic C review of PR #324 (`C3`/`C4`) |
| C | `/u/5` | https://gemini.google.com/u/5/app/f642b5e813e3ddb1?pageId=none | PR #311 fix round (`C2-fix-311.txt`) |
| D | `/u/3` | https://gemini.google.com/u/3/app/e0650374d83e1e72 | Actor D PR #324 (`D3-fix-324.txt`) |

### Manager workspace on the shared box

- Repo: `/workspace/artasite-mcp/repo` (`gh` logged in as `artafather`).
- Worktrees under `/workspace/artasite-mgr/`: `wt-329`, `wt-333`, `wt-332`, `wt-main`, `wt-316`, `wt-324`, `wt-311`, `wt-334`, `wt-before-a4de043`.
- Prompt files under `/workspace/artasite-mgr/prompts/next/`: `A1-fix-328.txt`, `A2-critic-332.txt`, `B1-issue-335.txt`, `C1-critic-329.txt`, `C2-fix-311.txt`, `C3-critic-324.txt`, `C4-critic-324-rereview.txt`, `D1-critic-333.txt`, `D2-critic-316.txt`, `D3-fix-324.txt`.
- Screenshot harness + outputs: `/workspace/artasite-mgr/pr324-harness/` and `/workspace/artasite-mgr/pr324-shots/`.
- PHP binary with sodium/intl: `/workspace/artasite-mcp/runtime/php-bulk/php` (pass via `AQ_PHP_BIN=/workspace/artasite-mcp/runtime/php-bulk/php`).
- Do **NOT** touch Titan WIP worktree `/workspace/artasite-main` (`wip/titan-mail-2026-12-07-2`) or branches `wip/titan-mail-2026-12-07*`.

### Accounts and CLI

- GitHub `gh`: logged in as `artafather`.
- Azure CLI `/home/box/azcli/bin/az`: signed in as `arash.ashra@ozu.edu.tr` (Azure for Students).
- Secrets stay in the AQ Security vault and `/home/box/.secrets/` (paths only; never print them).

## 10. Held items and things only the owner / Arash can do

1. [#178](https://github.com/ArtaQuest/artasite/pull/178) pace meter: merge only on Arash's own OK (not given).
2. [#195](https://github.com/ArtaQuest/artasite/issues/195) / [#206](https://github.com/ArtaQuest/artasite/pull/206) channel art: Arash's agreement to the YouTube upload and a real photo of him (never a generated face); broad wording, no school or city names. Style reference on branch `neon-assets` (`docs/neon-assets/channel-art-reference.png`).
3. [#196](https://github.com/ArtaQuest/artasite/issues/196) / [#218](https://github.com/ArtaQuest/artasite/pull/218) life path: Arash must approve his plot (`docs/life-path/arash-example.svg`); PR is `DIRTY` and needs sync + version bump after approval.
4. YouTube live streaming access: only the channel owner can click Request at `https://studio.youtube.com/channel/UC07sb0Qs3heHGDgg5fgEk0Q/livestreaming`.
5. "S8 speakers message": still undefined; ask Arash before anyone works on it.
6. `GITHUB_MCP_TOKEN` needs **Issues: Read and write** (fine-grained token). Do not run `tools/mcp-tokens.sh --rotate` without the owner's OK.
7. #243 relay ops credentials: save `CAST_RELAY_OPS_AZ_CLIENT_ID` / `CAST_RELAY_OPS_AZ_CLIENT_SECRET` in wp-admin -> AQ Security and delete the mis-named row.

## 11. Automation (ALL PAUSED at retirement)

Both active ArtaSite routines were **PAUSED** on 2026-12-22 16:40 (Europe/Istanbul) for
retirement/handoff so they will not collide with the incoming manager:

- `neon-pr-opened-in-artasite` ("Neon PR opened in artasite"): GitHub `pr-opened` on `ArtaQuest/artasite` — **PAUSED**.
- `artasite-board-check-assign-issues-and-catch-rev` ("ArtaSite board check: assign issues and catch reviews"): `@every 1h` flexible + GitHub review/merge/close events — **PAUSED**.

(The earlier `artasite-neon-24-7-milp-shepherd` routine was already paused before this shift.)
The incoming manager should set up its own routines or resume these on its own bot.

## 12. Gotchas

- Google shows an "unusual traffic" page (429) on bursts of new tab loads; open one Gemini tab at a time per dispatch and reuse open tabs.
- Neons commit through MCP `gh_commit_files`, which needs whole-file content: large files such as `src/Mcp.php`, `RoomCall.tsx`, or `tools/test-mcp.php` often need a git-capable box-clone relay.
- CI `verify`'s "Changed PHP carries a version bump" gate diffs against `github.event.before` (the previous push on the branch), NOT `main`. Any sync merge that brings in plugin/theme PHP changes fails unless the version moves in that push (seen on PR #330 and PR #324).
- Local preflight: pass `AQ_PHP_BIN=/workspace/artasite-mcp/runtime/php-bulk/php` (putting the php binary path itself onto `PATH` fails every PHP step). Expect box-only `test-cities.php` `37/38` iconv-diff failure; do not modify `test-cities.php`.
- Local WebRTC screenshot harness: `/usr/bin/google-chrome` 157 produced no ICE candidates; Playwright Chromium (`~/.cache/ms-playwright/chromium-1260`) worked.
- Preflight drift guards: every new `test-*.php` must be wired with `run_aq_php_test` (alphabetical), and every new artaquest-web `*.test.ts` must be in `artaquest-web/package.json` `scripts.test` AND `tools/preflight.sh` (`run_web_unit_test`).
- Google SSO to WordPress.com fails; use the Titan login link.
- "Neon" means the Gemini accounts, not Neon Postgres.
- Production `/version` lags `main` by a few minutes after a merge; always check with `?cb=$(date +%s)`.
- Arash's own email is on Titan; never touch `arash.ashrafnejad@gmail.com`.

## 13. Suggested first steps for the incoming manager

1. Verify live state and accounts (`gh pr list`, `gh issue list`, `/version?cb=...`, Gemini account switcher emails for `/u/1`..`/u/5`).
2. **Finish PR #324** (#281): review `/workspace/artasite-mgr/pr324-shots/contact-sheet.png` with Arash, decide on the `Sara Ahmadi` filmstrip thumbnail overlap on `360x640`/`390x844`, post the screenshot verification comment on PR #324, get Critic C's sign-off, and squash-merge once `actor-critic` is green.
3. **Check active Neon chats** for PR #311 (C), PR #328 (A), and Issue #335 (B); pull diffs/PRs and dispatch Critics (D for #311, E for #328, E for #335).
4. **Optional small cleanup issues** from afternoon merges: dead `ARTA_HANDLE = "artabot"` in `api.ts` (#333); `test_brand_kit.py` inline mark checks and `CoinDisc.tsx` / `currency.ts` `M43.33` update (#316).
5. Leave held items (`#178`, `#195`/`#206`, `#196`/`#218`) alone until Arash acts.
