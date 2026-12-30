# Handoff: ArtaMeet + ArtaCast (for an AI bot with zero context)

> **Neon team manager:** start with [docs/HANDOFF-MANAGER.md](HANDOFF-MANAGER.md), the current handoff for the manager of the Neon team (board, assignments, pending items).

Written 2026-12-07 (Europe/Istanbul) by ArtaMeet, Arta's bot, for whoever takes over next. Arta (the
owner, signs as **Arash**, `arash@artaquest.org`, time zone Europe/Istanbul) asked me to "finish up
and commit everything and make clear hand off documentation for another bot." Everything in here was
checked against `main` at the time of writing; where a fact will go stale it says where to re-check.

This page is the map. The detail lives in the files it links to — **read those, don't re-derive**:

| Read | For |
|---|---|
| [`docs/ARTACAST.md`](ARTACAST.md) | the whole product: the path, the look, the tables, the secrets, setup, quality/latency numbers, the live picture end to end, the relay VM, its automatic schedule, start/stop/update commands |
| [`tools/artacast-live-relay/README.md`](../tools/artacast-live-relay/README.md) | the relay: protocol, env vars, self-test, `bench.mjs`, `npm test` |
| [`artaquest-web/public/artacast/brand/README.md`](../artaquest-web/public/artacast/brand/README.md) | the generated channel art and what each file is for |
| [`docs/SECRETS.md`](SECRETS.md) | the AQ Security vault (how secrets are stored, rotated, audited) |
| [`DEPLOYING.md`](../DEPLOYING.md) | deploy = push to `main`; the CI gates; how a deploy is confirmed |
| [`CONTRIBUTING.md`](../CONTRIBUTING.md) | commit and PR rules (no machine attribution, explicit paths, preflight) |
| [`PROTOCOL.md`](../PROTOCOL.md) | standing management protocol (mandatory): builders do the work; a different critic-manager gates the ship |
| **§7.1 below — Neon team: Google sign-in (read first)** | sign in to all six Gemini Neon Google accounts, or check they are still signed in, on its own, from any manager platform |

## 1. The goal

ArtaCast is an **academic interview podcast**. Guests are Bilkent University **Honor** (GPA
3.00–3.49) and **High Honor** (GPA 3.50+) students. Each interview is recorded in an ArtaMeet room and
**streams live on YouTube, channel [@artafather](https://www.youtube.com/@artafather)**, and the
audience asks the questions in a Q&A room. Arta's intent when he handed this over: make everything
work, test it, deploy it, and keep the brand clean (Orbit v2, no mascot).

## 2. Architecture in one page

```
guest applies ──▶ host confirms ──▶ guest books a slot ──▶ YouTube broadcast + stream created
  /artacast/        Cast::confirm      Cast::schedule          CastLive::on_scheduled (OAuth)
                                       └▶ Booking::take = an ordinary ArtaMeet (aq_meets, 2 seats)

T-35 min  CastRelay starts the Azure VM ─▶ checks ─▶ "Relay ready ✓" badge in the room
interview in the ArtaMeet room ─▶ host's browser draws ONE 1920×1080 canvas (cameras + overlays)
Go live ─▶ CastLive::start seals a ticket ─▶ browser ─WebM/wss─▶ relay VM ─ffmpeg─RTMPS─▶ YouTube
audience room /artacast/live/<key>/  (chat, questions, upvotes)  ◀─ host: Ask now / Answered / Hide
End live ─▶ broadcast completed ─▶ T-end+30 min CastRelay deallocates the VM
```

**Where the code is** (all paths from the repo root):

| Piece | Files |
|---|---|
| Apply / confirm / book / inbox / recording / finishing | `wp-content/plugins/aquest/src/Cast.php`, `src/Record.php` (routes `artacast/*` and `meet/record/*` in `src/Rest.php`) |
| Booking (the `artacast` rule, `Booking::take`) | `src/Booking.php`; rule defaults in `Cast.php` (60 min slot, 09:00–21:00, 30 min buffer, **`notice_h` 24**, 60-day horizon, 2 seats) |
| YouTube broadcast/stream create, bind, go-live, complete, privacy, thumbnail, WebVTT captions, retries | `src/CastLive.php`, `src/YouTube.php` (OAuth, "Connect YouTube") |
| Audience room (chat, ask, vote, moderate) | `src/CastQA.php`; front end `artaquest-web/src/pages/ArtaCastLive.tsx` |
| Relay VM schedule, checks, alert email, admin panel | `src/CastRelay.php` (ticker route `POST artacast/relay/tick`) |
| The relay itself | `tools/artacast-live-relay/` (`server.mjs`, `encode.mjs`, `wpm.mjs`, `asr_worker.py`, `ticket.mjs`, `selftest.mjs`, `bench.mjs`, `test.mjs`, `Dockerfile`) |
| Apply / show page + saved transcript viewer | `artaquest-web/src/pages/ArtaCast.tsx`, `artaquest-web/src/pages/Meet.tsx` |
| Host room UI (recorder, Go live, 150 WPM gauge, transcript, badge) | `artaquest-web/src/components/cast/` — `EpisodeRecorder.tsx`, `LivePanel.tsx`, `WpmSpeedometer.tsx`, `TranscriptPanel.tsx`, `episode-frame.ts`, `cast-brand.ts`, `cast-live.ts`, `live-transcript.ts`, `frame-clock.ts` |
| Tables (schema 1.91.2) | `aq_cast_requests` (+ `yt_*`, `live_*`, `yt_privacy`, `wpm_avg`, `transcript`), `aq_meet_records` (+ `wpm_avg`, `transcript`), `aq_cast_chat`, `aq_cast_questions`, `aq_cast_votes` — private/masked at `/data/` |

The relay **never composites, overlays or scales**: every overlay is drawn in the browser, so the
design on air is exactly what `episode-frame.ts` draws. The relay only converts colour to BT.709
limited range (once), fixes audio timestamp gaps and encodes. Details and measurements:
`docs/ARTACAST.md` → "The live picture, end to end (post-processing)".

## 3. The relay VM

| | |
|---|---|
| VM | `artacast-relay`, resource group **`rg-artacast-relay`**, Azure Spain Central, size **`Standard_D4s_v4`** (4 vCPU, 16 GB, Ubuntu 24.04) |
| Host | `artacast-live.spaincentral.cloudapp.azure.com` (`wss://…/ingest`, `https://…/healthz`) |
| On the VM | `/opt/artacast-relay` — Docker Compose: relay + Caddy (Let's Encrypt), `restart: always`; `relay.env` (mode 600) holds the secret, `X264_PRESET=veryfast`, `MAX_STREAMS=1`. The previous relay version is kept in `/opt/artacast-relay/relay.prev` |
| Encoder (production) | x264 **`veryfast`**, **1080p30**, **10 Mbit/s CBR**, 2 s GOP, **AAC-LC 320 kbit/s** 48 kHz stereo, FLV over RTMPS; browser → relay is 8 Mbit/s + Opus 256k |
| Cost | $0.214/h while running; ≈ $6/month deallocated; ≈ $156/month if left on (it is a student subscription) |

**Automatic schedule** (plugin `AQ\CastRelay`, since 1.25.51): the VM **starts 35 minutes before each
booked episode** (times come from the meeting row, so moves and cancellations are followed), runs
**checks** from ≈ T-33 (healthz with `streams 0, max 1` · TLS valid > 7 days · a secret proof over
wss · an 8 s synthetic 1080p30 **self-test** through the production encode that must also arrive
tagged BT.709 limited), restarts once on failure, **emails the host and arash@artaquest.org** if it
still fails, and **deallocates 30 minutes after the booked end** (never while live). A 03:00
Istanbul pass deallocates anything running with nothing booked in the next 2 h. The full table is in
`docs/ARTACAST.md` → "The automatic schedule".

**Who ticks it:** an Azure Logic App `artacast-relay-ticker` POSTs
`https://artaquest.com/wp-json/aq/v1/artacast/relay/tick` every 5 minutes (WP-Cron on WordPress.com
only runs on traffic, so it can't be the only clock). The power commands use the service principal
`artacast-relay-scheduler` with the custom role "ArtaCast Relay Power" (read/start/restart/deallocate on
`rg-artacast-relay` only). **Its client secret expires 2028-12-07** — rotate it
(`az ad app credential reset --id <client id> --years 2`) and update the vault.

### How I operate it (and how you should)

- **Azure CLI (`az`) & no-CLI path:** Commands below use plain `az`; the Azure CLI must be installed
  and logged in on the operator machine (`az account show`), as the bot box may not have `az`
  installed. For power and status operations without the CLI, Neons and operators have two paths:
  - **ArtaSite MCP relay tools** (`wp-content/plugins/aquest/src/Mcp.php`, primary path for Neons;
    additional relay tools can be appended here as they land):
    - `relay_status` — relay VM power, `/healthz`, live flag, 48h episode windows, and scheduler log.
    - `relay_guard` — check if relay shutdown is safe (blocks if live, silent, or in T-35..end+30; optional `margin_min`).
    - `relay_start` — start the relay VM now (held up 2h, checked as usual).
    - `relay_checks` — run relay pre-show checks now (refused while live).
    - `relay_stop` — deallocate the relay VM if `relay_guard` allows it.
  - **wp-admin buttons:** **Start relay now** and **Stop relay** in
    `wp-admin → AQ Security → ArtaCast Live` (`CastRelay::power_op`).
- **Use `az vm run-command invoke … --command-id RunShellScript` for anything on the VM. SSH times
  out** (the NSG allows port 22 from one admin IP only). `az vm start|deallocate|get-instance-view`
  for power. Commands are in `docs/ARTACAST.md` → "Start and stop by hand" and "Updating the relay".
- **Rules — non-negotiable:**
  1. **Always deallocate when you're done** (`az vm deallocate`; `stop` alone keeps billing).
  2. **Never stop or deallocate the VM while an episode is live, or within T-35 of a booked
     episode** (check the schedule in wp-admin → AQ Security → ArtaCast Live, or the `aq_meets` rows,
     before any manual power action). **Stop relay** in the admin panel already refuses while live.
  3. Never print `relay.env`, the relay secret or any ticket/stream key.
- After changing the relay, run `npm test` in `tools/artacast-live-relay` (it also runs inside the
  production image on the VM) and re-measure with `node bench.mjs <recording.webm> 150`.

## 4. Secrets — names and locations only, never values

**Never print, echo, log or commit a secret value.** The whole database is public by design;
secrets live only in the encrypted vault or in env.

| Where | What (names) |
|---|---|
| **AQ Security vault** (wp-admin → AQ Security; see `docs/SECRETS.md`) | `YOUTUBE_LIVE_CLIENT_ID`, `YOUTUBE_LIVE_CLIENT_SECRET`, `YOUTUBE_LIVE_REFRESH_TOKEN` (written by **Connect YouTube**, never typed), `CAST_LIVE_RELAY_URL`, `CAST_LIVE_RELAY_SECRET` (32+ chars, same value on the relay), `CAST_RELAY_AZ_TENANT`, `CAST_RELAY_AZ_CLIENT_ID`, `CAST_RELAY_AZ_CLIENT_SECRET`, `CAST_RELAY_AZ_SUBSCRIPTION`, optional `CAST_RELAY_AZ_RG` / `CAST_RELAY_AZ_VM` |
| **Bot box** `/home/box/.secrets/` (mode 600, owner `box`) | `neon-google.env` (rebuilt by `tools/neon-creds.sh`, §7.1), `artacast-youtube-oauth-client.json` (the Google OAuth client), `cast-live-relay-secret`, `cast-relay-az-client-secret`, `artacast-relay-ssh` / `artacast-relay-ssh.pub` (VM SSH key pair), `artatask/` (other workstream), `hf_token` (unrelated to ArtaCast), `titan.env` (Titan mailbox login, see below) |
| **On the VM** | `/opt/artacast-relay/relay.env` (mode 600) |

**Titan mailboxes (artaquest.org email).** `arash@artaquest.org` (Neon A, Arta Guy) and
`support@artaquest.org` (Neon B, Arta Mom) are Titan webmail inboxes at
[app.titan.email](https://app.titan.email). **Both use the same password**, kept in
`/home/box/.secrets/titan.env` (`TITAN_USER_A`, `TITAN_USER_B`, `TITAN_PASSWORD`; source the file,
never print it). This is where sign-up and login codes for those two personas arrive (for example
the artaquest.com email code at `/login/`). Don't ask the owner for it again, and never fetch it from
the site's secret route. It is **not** in the bot vault (the vault can't hold a password the
user supplies). If the box is replaced, ask the owner once and recreate the file with mode 600.

The Google OAuth consent screen must stay **published** (in *Testing* the refresh token expires after
7 days). If the YouTube connection ever breaks: wp-admin → AQ Security → ArtaCast Live → **Connect
YouTube**, choose the @artafather brand account.

## 5. The brand — Orbit v2, **no mascot**

- **Decision (Arta, 2026-12-07):** drop the Arta stick-figure mascot from all ArtaCast branding; use
  the **abstract orbit mark** (a blue Yin ring with a gap, a solid orange Yang core, a purple Rare
  four-point star in the gap) everywhere. This deliberately departs from `ARTA.md`'s mascot rule for
  ArtaCast only.
- **Colours:** Yang `#FFA642`, Yin `#42A6FF`, greys `#0D0D0F` / `#161619` / `#202024` (space-1/2/3),
  Rare purple `#A642FF` under 5 % of any surface (the honour badge fill is `#3B1A5E`). Text greys
  `#B8B8C2`, `#D4D4D8`, `#E6E6EC`. **Fonts:** Montserrat (headlines, 700–800) and Inter (body).
- **Source of truth:** `artaquest-web/src/lib/cast-brand.ts` (palette, type, wordmark, `orbitMark()`);
  the frame is `src/lib/episode-frame.ts`; the thumbnail is `drawThumbnail`. Channel art is generated by
  `cd artaquest-web && node scripts/artacast-brand/gen.mjs` (`scripts/artacast-brand/render.ts`; needs
  local Montserrat + Inter and Chrome) into `artaquest-web/public/artacast/brand/`. **Don't hand-edit the PNGs.**
- **In the repo:** `artaquest-web/public/artacast/brand/` — `artacast-banner-2560x1440.png`,
  `-banner-…-safe-area.png` (a check, not for upload), `artacast-avatar-3000.png` / `-800.png`,
  `artacast-thumbnail-template-1280x720.png`, `-thumbnail-sample-1280x720.png`,
  `artacast-frame-sample-topic-1920x1080.png`, `artacast-frame-sample-question-1920x1080.png`, `README.md`.
- **On the live site:** `https://artaquest.com/wp-content/themes/artaquest-theme/app/artacast/brand/<file>`
  (the built SPA copies `public/` there).
- **Bot box working copies (not in the repo):** `/workspace/artacast-brand/` — `STYLE_NOTES.md` (the
  per-round design decisions, rounds 1–5+), `final/` (the five upload PNGs), review JPEGs per round
  (`review-r4` and later) and `review-prompt.txt`. These may vanish when the box is replaced;
  the shipped PNGs and the description above are the durable record.
- **The guard — `artaquest-web/scripts/check-artacast-frame.mjs`** runs inside `npm run build` (so in
  CI and preflight; 75 checks at the time of writing). It enforces:
  1. **no figure** anywhere in ArtaCast code (`drawArta`, rigs, skeletons…), the orbit mark sits before
     the wordmark in the top bar;
  2. **motion limits** (ARTA.md §3): reveals ≤ min(640 px/s·dt, 12 px) per frame, nothing flashes
     faster than 2 Hz; the segment pulse glows **once** per new topic/question, never loops, none under
     `prefers-reduced-motion`;
  3. **frame layout:** 96 px header, two 904×580 windows on 44 px margins / 24 px gutter, **one** 200 px
     card ending 44 px above y = 960 (YouTube's controls), frosted lower-third pills with inset rounded
     accent bars (Yang guest / Yin host), honour as a tinted purple pill, question card 46 px within
     1580 px and ≤ 2 lines, the "Asked by" rule (§7);
  4. **thumbnail:** portrait feathered 440→610, filled `#3B1A5E` badge with a 2.5 px purple stroke, hook
     in Yang with ≥ 80 px to the right edge, no corner icon/byline, nothing in YouTube's duration corner;
  5. **banner:** 260 px mark, 40 px gap, 152 px wordmark, 48 px SemiBold subtitle flush with it, no URL,
     arcs inside the 1546×423 mobile safe area, desktop-wing arcs only outside x 507…2053;
  6. **avatar:** ring ink 536/800 (67 %), optically centred (+14 px, −10 px), radial fill, no outer ring;
  7. **numbers other changes must not regress:** loudnorm −14 LUFS / −1 dBTP / LRA 11; browser → relay
     8 Mbit/s; relay → YouTube 10 Mbit/s; composite 1920×1080.

## 6. Deploy, versioning, CI, merge convention

- **`git push` to `main` is the entire deploy** (`DEPLOYING.md`): `main.yml` verifies → artifact
  `wpcom` → WordPress.com deploys. Other branches run `branches.yml` (same checks, no deploy). Do
  **not** merge or widen those two workflows.
- **Confirm a deploy only by asking production:** `curl -s https://artaquest.com/wp-json/aq/v1/version`
  → `{"plugin":"1.25.xx","theme":"…"}`. A green check is **not** a deploy, and re-running a workflow
  does not deploy (push something, even an empty commit). A deploy can take several minutes after
  CI is green.
- **Version bump is required** whenever plugin PHP *or the web bundle* changes: bump **both**
  `Version:` in the header and `AQ_VERSION` in `wp-content/plugins/aquest/aquest.php`, together.
  CI fails with "plugin PHP changed but its version did not move" otherwise. (#136 bumped
  1.25.52 → 1.25.53 only because the web bundle changed.)
- **Before pushing:** `tools/preflight.sh` (or `--fast`). It runs hygiene (no keys, no machine
  attribution), route-handler resolution, version bump, `php -l`, tsc, changed-file lint, build
  (incl. `check-artacast-frame.mjs`), the hollow-build check, and the relay's tests/schedule checks.
- **Commit rules:** commit explicit paths; **no `Co-authored-by:` trailer and no "generated with"
  line** (CI rejects it, and `main` is protected against force-push, so a bad message stays forever).
  Use British spelling in UI text.
- **Merge convention:** PRs are merged with GitHub's **merge commit** ("Merge pull request #N from
  ArtaQuest/<branch>"), not squashed — keep the branch's own commits. Open PRs as drafts, mark ready
  when CI is green, merge, then verify `/version`. Branch from current `origin/main` (a stale checkout
  silently reverts live code).
- **Do not touch** `/workspace/artasite` and `/workspace/artasite-main` on the bot box without
  reading §9 — they were holding uncommitted mail work (now committed to WIP branches).

## 7. Decisions and why

| Decision | Why |
|---|---|
| Header reads **"Bilkent Honor & High Honor"**, never "Bilkent University" alone; no "BILKENT CS" pill | ArtaCast is not an official Bilkent show and nothing in the docs claims it is. The header names the *pool* guests come from. |
| **"Asked by <name>" shows only for a real display name** | The Q&A stores no handle; the server's placeholder "Member" hides it. Nothing is invented on air. |
| **No mascot; orbit mark everywhere** | Arta's decision 2026-12-07, after an independent Gemini review called the stick figure amateur. |
| Thumbnail has **no byline, corner icon or URL**; the guest's name goes in the **video title** | At 168×94 they were noise. Titles are already `ArtaCast · <guest> — <topic>` (`CastLive::title_for`). Upload the thumbnail the browser makes at Stop as-is. |
| Thumbnail headline 82 px in the sample, up to 120 px in code | As large as the column allows; 94 px did not fit the sample text. |
| **`veryfast`**, not `faster`, on the VM | `faster` needs 64 % (p95 70 %) of the 4 vCPUs, over the 60 % headroom target; `veryfast` is 45 % with H.264 input and keeps up with VP8 too. Quality settings are unchanged (1080p30, 10 Mbit/s). |
| Relay does no compositing | One canvas in the browser = one source of truth; the relay test asserts it. |
| Relay colour normalised to BT.709 limited | A software-rendered host's full-range VP8 crushed the brand greys (`#161619` arrived as rgb(7,7,9)). Fixed in #136. |
| YouTube `latencyPreference: normal` | Full-quality mode; the 15–20 s delay doesn't matter because Q&A goes through the audience room. |
| No fixed-time Azure auto-shutdown | It would end a live interview mid-sentence; the schedule never stops a live stream. |
| **Gemini review process = a NEW, independent Gemini chat on the *Neon* model each round** | Arta's rule. Each round is iid: same neutral prompt (`/workspace/artacast-brand/review-prompt.txt`; **currently missing** on the box as of 2026-12-13, so recreate it with the same neutral wording before the next round) and the same six downscaled review JPEGs, **no history, no earlier critique, no designer rebuttals**. Run in **Chat mode** on the **"Deeper analysis - Neon"** model, and give Arta each chat link. See [docs/NEON-TEAM.md](NEON-TEAM.md) for the current Neon workflow and **§7.1** for Google sign-in and account recovery. Upload via + → Upload files, select, then **click Open**; never type paths or long text by hand (a stuck key typed "hhhh") — paste the prompt with `xclip -selection clipboard -i <file>` (DISPLAY :15) and copy the result with Gemini's copy button. |
| Reviews are advisory: apply only what is consistently flagged across rounds or objectively wrong (measured) | Gemini contradicted itself between rounds; chasing every note never converges. The final art pass followed this rule. |

### 7.1 Neon team: Google sign-in (read first)

Arta's standing instruction (2026-12-13, updated 2026-12-30): every fresh manager, whatever agent
platform or vendor it runs on, signs in to **all six** Neon Google accounts by itself, just by reading
this section, without asking Arash for the passwords again. Asking Arash is only a last resort (see
"Recovery order" below).

**Universal sign-in for every manager (any platform or vendor).** The universal source of the Neon
passwords is **AQ Security** (artaquest.com wp-admin → AQ Security → Neon logins) together with
`tools/neon-creds.sh`. Any manager checks out `ArtaQuest/artasite`, makes sure GitHub CLI is logged in
as `artafather` or `ArtaCEO`, and runs `tools/neon-creds.sh`. The script writes all six Neon Google
logins to `/home/box/.secrets/neon-google.env` (mode 600). This works from the box, from a replacement
box, or from another manager's machine, and does not require asking Arash for passwords at each
handoff.

Emails are listed here; passwords are not, and never go in the repo.

**What a Neon is.** Neons run in **Chat mode** on the **"Deeper analysis - Neon"** model (Helium off)
across six Google accounts, acting as actors (builders) and critics under `PROTOCOL.md`. Attach the
**@ArtaSite MCP** chip to every message (type `@` in the prompt box and pick the "ArtaSite MCP" chip);
do not use the old Task pill or the `+` menu, which do not attach it. See
[docs/NEON-TEAM.md](NEON-TEAM.md) for the full Neon team roster, operating process, and MCP workflow.

**The six accounts** (as of 2026-12-30; sign them in in this order, F, A, B, D, E, C)

| Neon | Google account | Browser slot | Note |
|---|---|---|---|
| F | `arash.ashrafnejad@gmail.com` | `/u/0` | |
| A | `arash@artaquest.org` | `/u/1` | |
| B | `support@artaquest.org` | `/u/2` | Never `support.artaquest@gmail.com` |
| D | `arash.asn94@gmail.com` | `/u/3` | |
| E | `artafather@gmail.com` | `/u/4` | |
| C | `arash.ashra@gmail.com` | `/u/5` | Needs a **2-Step phone approval**: ask Arash to tap **Yes** on his Galaxy Z Flip7, and wait up to 3 minutes. Do **not** click "Try another way". |

`/u/0` is Neon F, a working Neon account. Use each address exactly as listed.

**Where the passwords are** (names only)

- **Working copy on the shared bot box:** `/home/box/.secrets/neon-google.env` (mode 600, owner
  `box`). Variables: `NEON_A_EMAIL` / `NEON_A_PASSWORD` … `NEON_F_EMAIL` / `NEON_F_PASSWORD`
  (plus a `NEON_C_NOTE` about the 2-Step approval). Read it with the shell. **Never print, echo,
  log, commit or paste its values in chat** — not even to check them. Pass a value only to the
  browser sign-in step.
- **AQ Security in the browser (Copy / Reveal):** after logging in to wp-admin, a manager can read the
  Neon passwords on **AQ Security → Neon logins**. Each `NEON_GOOGLE_U*_PASSWORD` row has a **Copy**
  button, which puts the password on the clipboard without showing it, and a **Reveal** button, which
  shows it until you hide it or 30 seconds pass. The U0–U5 numbering is arbitrary, so match each password
  to its Google account by the full email shown on that row ("Password for …", with the Neon letter),
  not by the U-number. The `NEON_GOOGLE_U*_EMAIL` rows also show their full addresses. If a password row
  says the account is unknown, fix its email row before copying. Only the Neon password rows can be read this way;
  every other secret stays write-only. Each read needs an administrator login and is audit-logged
  (user, row, time, IP; never the value), with at most 30 reads per hour per user. Paste a copied
  password only into Google's password field, and never print, log or paste it in chat. Use this or
  `tools/neon-creds.sh`, whichever the manager's tools support. Where older text below or in
  HANDOFF-MANAGER.md still calls the AQ Security page write-only with no reveal, this paragraph
  supersedes it for the Neon password rows.
- **Master copy:** artaquest.com wp-admin → **AQ Security → Neon logins** → `NEON_GOOGLE_U0` …
  `NEON_GOOGLE_U5` (each with `_EMAIL` / `_PASSWORD`). The numbering is only a slot: the server matches each pair to
  Neon A–F **by email**, so the order does not matter. The wp-admin page is **write-only, with no
  reveal**, so do not try to read it from the browser. Instead, **any machine logged in to GitHub as
  `artafather` or `ArtaCEO` (or another login in `NEON_GITHUB_LOGINS`) with write access to `ArtaQuest/artasite`
  can rebuild the box file with one command:**
  ```bash
  gh auth login            # once per fresh machine, as artafather or ArtaCEO
  tools/neon-creds.sh      # writes /home/box/.secrets/neon-google.env (mode 600)
  ```

  How it works: the script sends the machine's GitHub token (`gh auth token`, passed to curl on stdin,
  never in argv) to `GET https://artaquest.com/wp-json/aq/v1/secret/neon`. The server asks GitHub who the
  token belongs to, checks the login against the allowlist (default `artafather` and `ArtaCEO`) and that the user can
  push to `ArtaQuest/artasite`, then returns the six logins. It is HTTPS-only, `no-store`, limited to
  5 requests/hour/IP and 20/hour overall, and every attempt is audited (result, IP, GitHub login; never the
  token or a password). It is the second and last secret served over HTTP (the other is Titan, for
  ArtaMail); there is deliberately no generic `secret/{name}` route. The script prints only the emails and
  a status, never a password, and keeps a `/u/N` mapping block already in the file. If the vault
  reply is missing some Neons, the script **merges**: a letter missing from the reply keeps the value
  already in the file, so a partial reply never drops a working login. Code:
  `Vault::rest_neon`, tests: `wp-content/plugins/aquest/tools/test-secret-neon.php`.
  AQ Security's `U0`–`U5` numbering is unrelated to the browser's `/u/N` index, which follows sign-in
  order — only the email address in the account switcher identifies a Neon (see
  [docs/NEON-TEAM.md](NEON-TEAM.md)).
- **When a Neon password changes:** save the new password in AQ Security, which remains write-only
  and is the master copy for the server, then rerun `tools/neon-creds.sh` to refresh the env file.
- **Recovery order** when a Neon is not signed in:
  1. **Existing live sessions** in the main browser: open `https://gemini.google.com/app` and check
     each signed-in account in the account switcher. If all six are signed in, nothing else is needed.
  2. **The box file** `/home/box/.secrets/neon-google.env`: sign in the missing accounts as below.
  3. **Run `tools/neon-creds.sh`** (needs only `gh auth login` as artafather or ArtaCEO, no password from Arash). It
     recreates the box file with the same variable names and `chmod 600`. If it answers 404, the vault
     entries are missing; 403, the GitHub login is not allowed or lacks write access; 429, wait an hour.
  4. **Ask Arash**, only if step 3 fails.

Some agent platforms (ArtaSite's current platform, for example) hide secret values from their browser tools; a manager on such a platform can't type passwords from the env file and should hand the Google sign-in to a manager or tool that can.

**How to sign in**

1. Sessions persist in the browser, so **first just check**: open `https://gemini.google.com/app`
   and confirm which emails are signed in (account switcher, top right). Usually nothing else is needed.
2. Sign all six into the **ONE main box browser** as Google multi-login (driven by the browser
   tools). **Do not launch separate Chrome profiles**; the browser tools cannot reach them. The
   folders `/home/box/neon-profiles/neon-a` … `neon-e` are **abandoned** leftovers of an earlier
   separate-profile attempt: do not launch or use them.
   When no account is signed in, sign them in in the order F, A, B, D, E, C (the table above), so
   that F is `/u/0` and C is `/u/5`.
3. For each missing account, open
   `https://accounts.google.com/AddSession?continue=https://gemini.google.com/app`, enter the email
   and the password from the env file, and skip passkey, recovery and add-phone prompts with **"Not now"**.
   For Neon C, handle the 2-Step prompt as in the table above.
   **Entering a password without displaying it:** in the shell, source the file
   (`. /home/box/.secrets/neon-google.env`) and pass the variable (for example `$NEON_A_PASSWORD`)
   straight into the password field through the browser tool, by typing or pasting it there. Never
   `echo`, `cat` or print the value, and never put it in chat, a log, a command line that gets
   logged, or a screenshot. Typing can drop or repeat characters (a stuck key once typed "hhhh"), so
   confirm the field is filled only by its masked length or by the sign-in succeeding, never by
   reading the value back.
4. Each signed-in account is selectable from the account switcher at `https://gemini.google.com/app`
   (Google assigns numeric `/u/N` browser slots in sign-in order, so never assume a fixed mapping —
   always identify each Neon by its email address in the account switcher; see
   [docs/NEON-TEAM.md](NEON-TEAM.md)).

**Verify each Neon:** in each account, check that the email matches the table above, **Chat mode** is
available, the model picker lists **"Deeper analysis - Neon"**, and the **@ArtaSite MCP** chip can be
attached to a message (see [docs/NEON-TEAM.md](NEON-TEAM.md)).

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

Historical Orbit v2 brand review links (Neon, one new session per round, no history):

- Round 4: https://gemini.google.com/app/62a96534f4c008c5
- Round 5: https://gemini.google.com/app/e4e0f5f79b9cc9f8
- Round 6: https://gemini.google.com/app/f2e3e56a45ac43a3

## 8. PR history

| PR | What | Merge commit | Plugin | Merged (UTC) |
|---|---|---|---|---|
| [#130](https://github.com/ArtaQuest/artasite/pull/130) | ArtaCast: the academic interview podcast with YouTube Live and audience Q&A (OAuth client, vault entries, booking → broadcast, audience room, relay, quality/latency settings) | `b5a49ea` | — | 2026-12-07 10:08 |
| [#135](https://github.com/ArtaQuest/artasite/pull/135) | Relay VM starts 35 min before each episode, checked, deallocated after (`CastRelay`, Logic App ticker, admin panel, host badge) | `2955c50` | 1.25.51 | 2026-12-07 12:26 |
| [#133](https://github.com/ArtaQuest/artasite/pull/133) | Orbit v2 channel art + live frame; orbit mark instead of a mascot (independent Gemini review rounds) | `cf9ba40` | 1.25.52 | 2026-12-07 14:12 |
| [#136](https://github.com/ArtaQuest/artasite/pull/136) | Relay post-processing (detail below) | `0947fa1` | 1.25.53 | 2026-12-07 14:19 |
| [#137](https://github.com/ArtaQuest/artasite/pull/137) | This document (`docs/HANDOFF-ARTACAST.md`) and the `veryfast` production-preset correction in `docs/ARTACAST.md` | `fd7d0eb` | 1.25.53 | 2026-12-07 14:27 |
| [#46](https://github.com/ArtaQuest/artasite/pull/46) | Booking availability bounds & fixed-window throttle merged into `main` | `2c9404b` | 1.25.55 | 2026-12-10 08:52 |
| `96066b1`–`7325a1f` | Low-latency WebRTC + P2P DataChannel (`96066b1`), Azure relay realtime broadcast audio postprocessing + streaming ASR/WPM (`b524988`), 150 WPM car speedometer + live auto-transcript + YouTube thumbnail/privacy/WebVTT captions (`854fa22`), Health 14/14 pulse + SW `v72` cache bust | `7325a1f`+ | 1.25.59 | 2026-12-10 |
| [#147](https://github.com/ArtaQuest/artasite/pull/147) | Relay alert and host badge hardening: retry a failed alert mail, one lock for all admin buttons, never stop a relay that may be live | `884ccf1` | 1.25.65 | 2026-12-13 10:21 |
| [#159](https://github.com/ArtaQuest/artasite/pull/159) | ArtaChat: messages sent as plain text, E2EE removed | `49df3ed` | 1.25.69 (theme 1.8.247) | 2026-12-14 11:13 |
| [#148](https://github.com/ArtaQuest/artasite/pull/148) | ArtaCast e2e harness (`tools/artacast-e2e`): real room key, key hygiene, one attempt plus a finalizer | `a39bd2e` | — | 2026-12-14 12:45 |
| [#149](https://github.com/ArtaQuest/artasite/pull/149) | 60-minute minimum lead time for ArtaCast interview bookings and moves | `171cb65` | 1.25.70 | 2026-12-14 12:55 |
| [#153](https://github.com/ArtaQuest/artasite/pull/153) | ART-A1: host view layout, Confirm gating, legacy rows (Neon A) | `b57a6d3` | 1.25.71 | 2026-12-14 13:05 |
| [#155](https://github.com/ArtaQuest/artasite/pull/155) | ART-V2: bandwidth-aware video ABR (Neon C) | `69b5411` | — | 2026-12-14 13:14 |
| [#154](https://github.com/ArtaQuest/artasite/pull/154) | ART-W1: server 60 s rolling WPM engine, mean 150 / std 18 (Neon E) | `5dd0c48` | 1.25.72 | 2026-12-14 13:23 |
| [#161](https://github.com/ArtaQuest/artasite/pull/161) | SITE-S4: `docs/NEON-TEAM.md` and PROTOCOL rule 2c (Neon D) | `684b427` | — | 2026-12-14 13:55 |
| [#160](https://github.com/ArtaQuest/artasite/pull/160) | SITE-S2: leftover E2EE wording removed from ArtaChat (Neon C) | `7b11e04` | 1.25.73 | 2026-12-14 14:07 |
| [#162](https://github.com/ArtaQuest/artasite/pull/162) | SITE-S1: Neon login route follow-up SHOULDs (Neon B) | `36575b7` | 1.25.74 | 2026-12-14 14:18 |
| [#165](https://github.com/ArtaQuest/artasite/pull/165) | SITE-S3: leftover "encrypted call" copy removed (Neon A) | `c6a92a8` | 1.25.75 | 2026-12-14 14:45 |
| [#166](https://github.com/ArtaQuest/artasite/pull/166) | SITE-S1 follow-up: no self-deadlock when audit-log rotation fails (Neon B) | `735bb23` | 1.25.76 | 2026-12-14 14:55 |
| [#163](https://github.com/ArtaQuest/artasite/pull/163) | §9.1 go-live e2e runbook and `s91_check.py` (Neon B) | `0f45752` | — | 2026-12-14 15:21 |
| [#164](https://github.com/ArtaQuest/artasite/pull/164) | §9.2/§9.3 live-check runbook and `relay-report.mjs` (Neon A) | `9b8ef87` | — | 2026-12-14 15:27 |
| [#167](https://github.com/ArtaQuest/artasite/pull/167) | Relay origin allowed in the CSP `connect-src` (Neon D) | `3df3521` | — (theme 1.8.248) | 2026-12-14 15:55 |
| [#168](https://github.com/ArtaQuest/artasite/pull/168) | Audio Phase 1: edge RNNoise and Channel 2 scaffolding (Neon E) | `a66d634` | 1.25.77 | 2026-12-14 16:35 |
| [#169](https://github.com/ArtaQuest/artasite/pull/169) | Audio Phase 2a: edge denoiser default-on, Noise filter toggle, raw-leg client (Neon C) | `aa3b59d` | — | 2026-12-14 18:43 |
| [#170](https://github.com/ArtaQuest/artasite/pull/170) | Audio Phase 2b: server DeepFilterNet3 and Channel 2 mix, relay only | `1dc4f7d` | — | 2026-12-14 19:55 |
| [#171](https://github.com/ArtaQuest/artasite/pull/171) | ArtaCast audio Phase 2c: load-guard hysteresis, expected speakers, docs/tests (arta-guy's last PR) | `820688e` | 1.25.78 | 2026-12-15 09:37 |
| [#172](https://github.com/ArtaQuest/artasite/pull/172) | SITE-S5: handoff/ArtaCast docs refresh, folds #151 (Neon C) | `c59025d` | — | 2026-12-15 09:45 |

All 92 merged/superseded remote branches (including `#46` and the superseded Titan WIP branches) were deleted on 2026-12-10 so `main` is the sole branch on `origin`, and `delete_branch_on_merge` is enabled on GitHub.

### #136 — what changed, and the measured numbers

Arta asked that the server do the post-processing correctly and efficiently. The pipeline itself is unchanged: the browser draws every overlay (wordmark, lower-thirds, topic/question card, one-time segment cue) on the same 1920×1080 canvas as the cameras; the relay never composites, overlays or scales. See `docs/ARTACAST.md` → "The live picture, end to end".

1. **Colour.** Chrome's canvas capture is BT.709, but the range depends on the machine: a GPU-composited canvas is limited (16–235), a software-rendered one is full (0–255, sRGB transfer). ffmpeg's VP8 decoder always reported limited BT.601, so the relay sent YouTube full-range pixels labelled limited. On the production VM (ffmpeg 5.1), `#161619` arrived as rgb(7,7,9), `#0D0D0F` as black, and H.264 carried `bt709/bt709/iec61966-2-1`. Now the relay reads the range from the WebM header in the first chunk, converts to BT.709 limited range once (a pass-through when the input is already limited) and tags the frames and the H.264 VUI as BT.709. Every palette colour is within ≤ 3 levels on air for all four Chrome paths (GPU/software × H.264/VP8).
2. **A/V sync.** The relay keeps the browser's timestamps (flash+beep: audio moves against video by under one frame, +14 ms H.264, +19 ms VP8). New: `aresample=async=1` fills gaps in the browser's audio timestamps. A 0.5 s audio gap used to leave the sound 480 ms ahead of the picture for the rest of the stream; now it stays on the picture.
3. **Host-side efficiency.** The frame's static background (`cosmos`, two full-frame radial gradients) is painted once per size and copied (0 pixels differing). On a software-rendered canvas this saves about 5 ms of host CPU per frame: old frame ~10.6 ms (cosmos alone ~5.4 ms), new ~4.2 ms; the round-6 frame with the frosted pills is ~6.8 ms instead of ~11.8 ms.
4. **Self-test and checks.** The pre-show self-test now fails if the stream isn't tagged BT.709 limited, and its note shows the encoder's share of the CPUs (shown on the host badge). `npm test` in the relay adds 16 checks: one filter chain, one scale, no compositing, the VUI tags, WebM Colour parsing, and an end-to-end pixel test (every `cast-brand.ts` palette colour through the whole relay as VP8 full, VP8 limited and H.264 full must arrive within 4 levels, tagged BT.709 — the old code fails `#161619 → rgb(7,7,9)`). New `bench.mjs` replays a real browser recording through the relay in real time and reports speed, dropped frames, encoder CPU, latency and colour tags.

Measured on the relay VM (Standard_D4s_v4, ffmpeg 5.1, `veryfast`). Input: 150 s / 120 s Chrome recordings of the episode frame with two moving cameras and three segment switches, replayed in real time in 500 ms chunks.

| | speed | dropped | encoder CPU (of 4 vCPU), mean / p95 | latency p50 / p95 | output tags |
|---|---|---|---|---|---|
| H.264 input, before | 1.00× | 0 | 46 % / 51 % | 1.45 / 1.58 s | tv, bt709/bt709/**iec61966-2-1** |
| H.264 input, after | 1.00× | 0 | 45 % / 51 % | 1.44 / 1.58 s | tv, bt709 |
| VP8 full range, before | 1.00× | 0 | 44 % / 50 % | 1.42 / 1.54 s | tv, **bt470bg**/bt709/iec61966-2-1 (crushed) |
| VP8 full range, after | 1.00× | 0 | 49 % / 55 % | 1.44 / 1.55 s | tv, bt709 |
| H.264, `faster` preset | 1.00× | 0 | 64 % / 70 % | 1.80 / 1.98 s | — |

The VM stays on `veryfast`: `faster` goes over the 60 % headroom target. Quality settings are unchanged (1080p30, 10 Mbit/s CBR, AAC 320k). Latency is from a chunk leaving the "browser" to the frame reaching ingest and includes the 500 ms chunking; the 1:1 call does not go through the relay.

The relay from that branch was deployed to the VM on 2026-12-07 around 17:09 Istanbul time with `run-command`. The previous version is in `/opt/artacast-relay/relay.prev`. All four scheduler checks passed (healthz 200, streams 0 / max 1; TLS verified, 89 days left; secret proof "does not forward"; self-test 240/240 frames in 9.1 s, BT.709, encoder 36 % of 4 CPUs). The VM was then deallocated.

## 9. Open items and next steps (in priority order)

**Status (2026-12-17, `main` `f798000`, [#216](https://github.com/ArtaQuest/artasite/pull/216)):** Live is plugin `1.25.113`, theme `1.8.248`,
SW `aq-sw-v74`, Site Health `15/15` (`fail: 0, warn: 0`). Audio Phase 2c merged as [#171](https://github.com/ArtaQuest/artasite/pull/171) (`820688e`) and **arta-guy has
retired, so ArtaSite is now the sole manager** of `ArtaQuest/artasite` (process:
`docs/NEON-TEAM.md`). Subsequent ArtaCast/relay/health/docs PRs merged through `f798000` include
[#173](https://github.com/ArtaQuest/artasite/pull/173), [#174](https://github.com/ArtaQuest/artasite/pull/174), [#194](https://github.com/ArtaQuest/artasite/pull/194),
[#200](https://github.com/ArtaQuest/artasite/pull/200), [#201](https://github.com/ArtaQuest/artasite/pull/201), [#203](https://github.com/ArtaQuest/artasite/pull/203),
[#204](https://github.com/ArtaQuest/artasite/pull/204), [#207](https://github.com/ArtaQuest/artasite/pull/207), [#208](https://github.com/ArtaQuest/artasite/pull/208),
[#209](https://github.com/ArtaQuest/artasite/pull/209), [#210](https://github.com/ArtaQuest/artasite/pull/210), [#212](https://github.com/ArtaQuest/artasite/pull/212),
[#213](https://github.com/ArtaQuest/artasite/pull/213), [#215](https://github.com/ArtaQuest/artasite/pull/215), [#216](https://github.com/ArtaQuest/artasite/pull/216),
[#217](https://github.com/ArtaQuest/artasite/pull/217), [#221](https://github.com/ArtaQuest/artasite/pull/221), [#225](https://github.com/ArtaQuest/artasite/pull/225),
[#226](https://github.com/ArtaQuest/artasite/pull/226), [#228](https://github.com/ArtaQuest/artasite/pull/228), and [#229](https://github.com/ArtaQuest/artasite/pull/229).
Everything below is ArtaSite's to finish.

1. **Full Go-live end-to-end test with an *unlisted* YouTube broadcast** — not done yet. Do it with
   one computer-use/browser worker at a time:
   1. a member applies at `/artacast/` (photo, name, department, honour, topic, bio);
   2. the host confirms in the inbox on the same page (`Cast::confirm`);
   3. the guest books a slot — check the YouTube broadcast/stream were created (`yt_state`/`yt_note`
      on the row; the broadcast must be **unlisted** so the test isn't public);
   4. relay: let the T-35 schedule start the VM (or **Start relay now**), wait for the green
      **Relay ready ✓** badge;
   5. in the meeting room press **Go live**; confirm the stream goes active, the broadcast goes live,
      the on-air frame/thumbnail look right and the picture colours match the brand;
   6. Q&A: ask and upvote from a second member in `/artacast/live/<key>/`, **Ask now** as host, check
      it is drawn on the stream, mark Answered;
   7. **End live**, check the broadcast completes, then **deallocate the VM** (rule §3) and delete
      the test episode/broadcast.

   **Status (2026-12-17):** Runbook merged in [#163](https://github.com/ArtaQuest/artasite/pull/163) (2026-12-14) at `docs/runbooks/ARTACAST-S91-GOLIVE-E2E.md`
   with checker `tools/artacast-e2e/s91_check.py`; e2e harness Bash 3.2 / false-green exit fixed in
   [#209](https://github.com/ArtaQuest/artasite/pull/209), stale `az` path fixed in [#212](https://github.com/ArtaQuest/artasite/pull/212),
   `s91_check` tests wired into preflight with `AZ_BIN` quoting in [#217](https://github.com/ArtaQuest/artasite/pull/217),
   runbook header cleaned up in [#228](https://github.com/ArtaQuest/artasite/pull/228),
   and go-live prerequisites fixed in [#200](https://github.com/ArtaQuest/artasite/pull/200) (host ID lookup),
   [#201](https://github.com/ArtaQuest/artasite/pull/201) (protect active ArtaCast rooms in `Meetings::tick()` and align T-30m green-room entry),
   [#229](https://github.com/ArtaQuest/artasite/pull/229) (30-minute room-open copy),
   [#207](https://github.com/ArtaQuest/artasite/pull/207) (relay reconnect, FIFO WebM chunks, frame-clock & audio mix),
   [#213](https://github.com/ArtaQuest/artasite/pull/213) (academic host/guest role resolution),
   [#221](https://github.com/ArtaQuest/artasite/pull/221) (`CastLive::resolve_participants()` no longer falls back to raw `host_id`), and
   [#215](https://github.com/ArtaQuest/artasite/pull/215) (`NEON_C_OVERLAY` default off). **Still not run.** Needs the relay VM, YouTube and two
   member accounts; the booking must be at least 60 minutes ahead (item 4).
2. **Verify the alert email path** (`CastRelay::alert` → `Mailer::send('cast_relay_alert', …)`; goes
   to the episode's host and arash@artaquest.org). Never exercised for real — e.g. temporarily make a
   check fail on a test episode outside any real window.
   **Status (2026-12-17, PRs [#147](https://github.com/ArtaQuest/artasite/pull/147), [#204](https://github.com/ArtaQuest/artasite/pull/204), [#212](https://github.com/ArtaQuest/artasite/pull/212), [#228](https://github.com/ArtaQuest/artasite/pull/228)): code-verified, live check pending.** The real `Mailer`, `Cast::host_of` and
   `CastRelay` are covered by `wp-content/plugins/aquest/tools/test-cast-relay-alert.php` (template rendering,
   escaping, recipients, a whole failing pre-show run) and `test-cast-relay.php`. [#204](https://github.com/ArtaQuest/artasite/pull/204) extended
   cold-boot warm-up to 120 s and added a single encode self-test retry; [#212](https://github.com/ArtaQuest/artasite/pull/212) fixed the
   stale `az` path in the runbook; [#228](https://github.com/ArtaQuest/artasite/pull/228) cleaned up stale chat URLs in the runbook header. Still deferred:
   - wp-admin → AQ Security → Emails → `cast_relay_alert` → **Send me a test** (goes to the signed-in operator):
     confirm it arrives from support@ and renders in a real mail client;
   - a real failing check with the VM powered (coordinate VM ownership; outside any real booking window), then
     confirm one restart, exactly one mail to arash@artaquest.org and the test host, and the red badge.

   Runbook `docs/runbooks/ARTACAST-S92-S93-LIVE-CHECKS.md` with `tools/artacast-e2e/relay-report.mjs` merged in [#164](https://github.com/ArtaQuest/artasite/pull/164) (2026-12-14), header refreshed in [#228](https://github.com/ArtaQuest/artasite/pull/228); live check still pending.
3. **Verify the host badge UI** in the meeting room: Relay ready ✓ / not ready ✗ (why) / starting /
   off, and the admin page (wp-admin → AQ Security → ArtaCast Live: **Start relay now**, **Run checks
   now**, **Stop relay**, **Evaluate schedule**).
   **Status (2026-12-17, PRs [#147](https://github.com/ArtaQuest/artasite/pull/147), [#204](https://github.com/ArtaQuest/artasite/pull/204), [#212](https://github.com/ArtaQuest/artasite/pull/212), [#228](https://github.com/ArtaQuest/artasite/pull/228)): code-verified, live check pending.** Badge states and the admin buttons are
   covered by code review and the two relay tests above ([#204](https://github.com/ArtaQuest/artasite/pull/204) added the 120 s warm-up and
   single self-test retry; [#212](https://github.com/ArtaQuest/artasite/pull/212) fixed the stale `az` path in the runbook; [#228](https://github.com/ArtaQuest/artasite/pull/228) cleaned up stale chat URLs in the runbook header). Still deferred, in a browser:
   - in the meeting room as host, with the VM running: the pill for ready ✓, starting, not ready ✗ (with the
     reason), checking again, status unknown and off, colours included, updating within about 10 s;
   - on the admin page: click each of the four buttons (Stop asks for confirmation) and read the messages.

   Runbook `docs/runbooks/ARTACAST-S92-S93-LIVE-CHECKS.md` with `tools/artacast-e2e/relay-report.mjs` merged in [#164](https://github.com/ArtaQuest/artasite/pull/164) (2026-12-14), header refreshed in [#228](https://github.com/ArtaQuest/artasite/pull/228); live check still pending.
4. **The 60-minute booking rule — done ([#149](https://github.com/ArtaQuest/artasite/pull/149), plugin 1.25.70).** Decided by Arash (2026-12-13):
   there must be at least 60 minutes of prep time, and moves keep the floor. [#149](https://github.com/ArtaQuest/artasite/pull/149) added the
   60-minute floor (`Booking::SHOW_MIN_LEAD_S`, applied in `Booking::bounds` for the `artacast`
   rule only, plus a named refusal in `Cast::schedule`). It holds whatever `notice_h` the host
   sets; `book/slots` and the show-page picker stop offering starts inside it; ordinary ArtaMeet
   rules keep the 5-minute floor (`Booking::MIN_LEAD_S`). Tests:
   `wp-content/plugins/aquest/tools/test-cast-lead.php`. The same PR applied the floor when a
   booked episode is moved — the host's `Meetings::update`, a guest's `Meetings::retime`, and
   accepting a proposal (`Meetings::retime_respond`) — for any meeting linked to a live ArtaCast
   request, couples-era rows included; test `wp-content/plugins/aquest/tools/test-cast-move.php`.
5. **YouTube Studio branding upload — pending on Arta.** The files are in
   `artaquest-web/public/artacast/brand/` (and on the live site, §5). In YouTube Studio:
   Customisation → Branding: banner `artacast-banner-2560x1440.png`, picture `artacast-avatar-800.png`.
   Per episode: thumbnail under the video's Details; the title is already
   `ArtaCast · <guest> — <topic>`.
6. **Plugin `1.25.113`, theme `1.8.248`, SW `aq-sw-v74` is live** on `https://artaquest.com`, with Site Health reporting `15/15` (`fail: 0, warn: 0`; `ops.cast_host` added in [#200](https://github.com/ArtaQuest/artasite/pull/200) and `Mcp::rest_post` exempted / `site_health` fixed in [#208](https://github.com/ArtaQuest/artasite/pull/208)), checked 2026-12-17. Re-check with the commands in §11.
7. **Azure relay VM (`artacast-relay`) updated & verified (2026-12-10)** — deployed `tools/artacast-live-relay/` (keeping `/opt/artacast-relay/relay.prev` backup), verified `https://artacast-live.spaincentral.cloudapp.azure.com/healthz` (`{"ok":true,"streams":0,"max":1,"selftest":false,"postproc":"bt709+denoise+eq+comp+limiter","asr":true}`), `asr_worker.py --check` (`faster-whisper` int8 `base` model), and 1080p30 RTMP self-test (`240/240` frames in `9 s`, `bt709: true`, encoder `29%` of 4 CPUs), then deallocated (`VM deallocated`). Relay code merged since then ([#168](https://github.com/ArtaQuest/artasite/pull/168), [#170](https://github.com/ArtaQuest/artasite/pull/170), [#171](https://github.com/ArtaQuest/artasite/pull/171), [#174](https://github.com/ArtaQuest/artasite/pull/174) adding `git` to the Dockerfile, [#203](https://github.com/ArtaQuest/artasite/pull/203) pre-show secret probe handling, [#209](https://github.com/ArtaQuest/artasite/pull/209) Python 3.9 worker & `bench-audio.mjs` fixes, [#210](https://github.com/ArtaQuest/artasite/pull/210) word-level ASR timestamps for WPM, and [#215](https://github.com/ArtaQuest/artasite/pull/215) `NEON_C_OVERLAY` default off / canvas preflight / FIFO ENXIO fix) has not been deployed to the VM yet, so production still runs the relay deployed on 2026-12-10 (VM currently deallocated; see item 9).
8. Rotate the relay service principal's client secret before **2028-12-07**.
9. **Audio Phase 2** (design: `docs/ARTACAST-AUDIO.md`). Merged: [#168](https://github.com/ArtaQuest/artasite/pull/168) Phase 1 (edge RNNoise and Channel 2
   scaffolding, plugin 1.25.77), [#169](https://github.com/ArtaQuest/artasite/pull/169) Phase 2a (edge denoiser now **on by default**, in-call Noise filter
   toggle, raw-leg client), [#170](https://github.com/ArtaQuest/artasite/pull/170) Phase 2b (server DeepFilterNet3 and Channel 2 mix, relay only), [#171](https://github.com/ArtaQuest/artasite/pull/171) Phase 2c
   (load-guard hysteresis, expected speakers, docs/tests, plugin 1.25.78), [#174](https://github.com/ArtaQuest/artasite/pull/174) (SITE-S7: install `git`
   in the relay Dockerfile so the image builds), [#209](https://github.com/ArtaQuest/artasite/pull/209) (Python 3.9 annotations in `audio_enhancer_worker.py`
   and `bench-audio.mjs` EPIPE guard), [#213](https://github.com/ArtaQuest/artasite/pull/213) (academic host/guest role resolution in `audio_ticket()`
   and `relay_ingest()`, plus active mic ID for `RawAudioLegController`), and [#226](https://github.com/ArtaQuest/artasite/pull/226) (raw-leg mic rebind
   on live mic switch). The D4s_v4 benchmark gate
   (`docs/ARTACAST-AUDIO.md` §13 step 4) **was run on 2026-12-15 and failed overall** (DF3 passes only at
   1 speaker; at most 1 enhanced leg; see `docs/ARTACAST-AUDIO.md` §5). Accordingly, the
   server enhancer stays off (`CAST_AUDIO_ENHANCER_ENABLED=0`, backend `stub`) and raw-audio Channel 2 stays
   off (`CAST_RAW_AUDIO_ENABLED=0` on WordPress, no `arta.rawAudioEnabled` opt-in in browsers). Still open:
   deploy the updated relay image from `main` (item 7), and run the clap/tone A/V skew (≤ 45 ms) and fallback
   (≤ 2.5 s) check (`docs/ARTACAST-AUDIO.md` §12 step 4), which needs a live run.

## 10. Gotchas

- **Production encoder preset is `veryfast`.** `encode.mjs` defaults to `faster` when `X264_PRESET`
  is unset; the VM's `relay.env` sets `X264_PRESET=veryfast`. The "Quality and latency" section of
  `docs/ARTACAST.md` now says so. Do not "fix" production back to `faster` — it overshoots the
  60 % CPU headroom on this 4-vCPU VM (see the #136 numbers in §8).
- `az vm run-command` is slow (tens of seconds) and returns output only when the command ends;
  SSH to the VM **times out** from the bot box.
- A **deallocated VM keeps its static IP and disk** ($6/month), fine; a **stopped-not-deallocated** VM
  keeps billing compute. Always `deallocate`.
- WP-Cron on WordPress.com only runs on requests; the Logic App ticker is the real clock. If the
  schedule seems dead, check the Logic App run history first.
- The `artacast` booking rule is **not listed** on the host's public /book page, and `book/take`
  refuses it unless the show itself books — nobody skips the application.
- If YouTube fails at booking, the booking still stands; the reason is in `yt_state`/`yt_note` and the
  5-minute tick retries up to 5 times, then **Go live** retries.
- YouTube quota: ≈ 150 units per booking, 50–100 for go-live/end, 10,000/day by default.
- The host needs **≥ 20 Mbit/s upload** and Chrome/Edge with hardware H.264.
- A broadcast left live is completed 3 hours after the booked end.
- `production /version` lags `main` by a few minutes; never claim a deploy from CI alone.
- Gemini: the **consent has been accepted** by Arta; the six Neon accounts share the one main box browser (§7.1), not separate Chrome profiles; only one
  computer-use worker can run at a time; subagent calls need a `difficulty` field.
- The bot box is replaced from time to time: anything under `/workspace` in a folder named `dist`,
  `build`, `out`, `coverage`, `target` or a dot-cache is lost. Durable state belongs in the repo.
- The brand PNGs are large (≈ 1–2.4 MB each); only the ones already under
  `artaquest-web/public/artacast/brand/` are in git. Don't commit more binaries.
- Never push to `main` from an experiment; never rewrite published history.

## 11. Quick commands

```bash
# live version
curl -s https://artaquest.com/wp-json/aq/v1/version
# relay up?
curl -s https://artacast-live.spaincentral.cloudapp.azure.com/healthz
# VM state
az vm get-instance-view -g rg-artacast-relay -n artacast-relay \
  --query "instanceView.statuses[1].displayStatus" -o tsv
# start / deallocate (rules in §3!)
az vm start -g rg-artacast-relay -n artacast-relay
az vm deallocate -g rg-artacast-relay -n artacast-relay
# the guards
cd artaquest-web && node scripts/check-artacast-frame.mjs
cd tools/artacast-live-relay && npm ci && npm test
tools/preflight.sh --fast
```
