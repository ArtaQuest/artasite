# ArtaCast — the academic interview podcast

Since December 2026 ArtaCast interviews successful people in academia, starting with Bilkent
University's **Honor** (GPA 3.00–3.49) and **High Honor** (GPA 3.50+) students. Every interview
streams live on [youtube.com/@artafather](https://www.youtube.com/@artafather), and the audience
asks the questions.

## The path

1. **Apply** — `/artacast/` (pages/ArtaCast.tsx → `Cast::save`, `Cast::photo`). A signed-in member
   gives a photo, full name, university (default Bilkent University), department, honour standing,
   optional year/degree, a topic and a short bio. Autosaved. Operators can close applications
   with the option `aq_artacast_public = '0'`.
2. **Confirm** — the host (or an operator) reads the application in the inbox on the same page and
   confirms or declines (`Cast::confirm`). Declining cancels any booked meeting
   (`Meetings::cancel_for`) and removes the YouTube event.
3. **Book** — the guest picks a free slot from the host's `artacast` booking rule
   (`Cast::schedule` → `Booking::take`). That creates an ordinary ArtaMeet (`aq_meets`, two seats),
   gives the episode its audience-room key (the `artacast` rule is not listed on the host's public
   /book page, and `book/take` refuses it unless the show itself books — no one skips the application), and **creates the YouTube live event**
   (`CastLive::on_scheduled`: `liveBroadcasts.insert` + `liveStreams.insert` + `liveBroadcasts.bind`).
   If YouTube fails, the booking still stands; the reason is stored (`yt_state`, `yt_note`), shown
   to the guest and host, and the five-minute tick retries (up to 5 times, then Go live retries).
4. **The interview** — the E2EE meeting room. The host's browser composes the picture (guest + host
   side by side, names, department · honour, topic; `lib/episode-frame.ts` academic mode) and can
   record it locally as before (EpisodeRecorder → Kaggle finishing).
5. **Go live** — one button under the recorder (components/cast/LivePanel.tsx). The server hands
   back a sealed relay ticket (`CastLive::start`); the browser streams the same canvas + mixed
   voices to the relay (tools/artacast-live-relay) which pushes RTMPS to YouTube. The server moves
   the broadcast to **live** once YouTube reports the stream active (`CastLive::state` poll).
   **End live** completes it; YouTube keeps the recording. A broadcast left live is completed
   three hours after the booked end.
6. **The audience room** — `/artacast/live/<key>/` (pages/ArtaCastLive.tsx → `CastQA`), linked
   from the YouTube description and the show page. Anyone reads; members chat, ask (≤280 chars,
   ≤3 open each, no duplicates) and upvote (one vote per member per question — the primary key of
   `aq_cast_votes`). Questions are ranked by votes, ties to the earlier one. The host sees the
   ranking live in the meeting room and can **Ask now** (on air: highlighted for the audience and
   drawn on the stream), mark **Answered**, or **Hide** (chat lines too). The room accepts writing
   from confirmation until a day after the episode.

## Tables (Schema 1.91.0)

- `aq_cast_requests` — new columns `format`, `g_university`, `g_department`, `g_honor`, `g_level`,
  `g_topic`, `live_key`, `yt_broadcast`, `yt_stream`, `yt_state`, `yt_note`, `yt_start`, `yt_tries`,
  `yt_at`, `live_at`, `live_end`, `onair_q`. Rows with `format = ''` are the earlier couples format
  and keep working.
- `aq_cast_chat`, `aq_cast_questions`, `aq_cast_votes` — the audience room. All four are private
  at `/data/` (`Extra::PRIVATE_TABLES`).

## Secrets (vault — wp-admin → AQ Security)

| Name | What |
|---|---|
| `YOUTUBE_LIVE_CLIENT_ID` | Google OAuth client (Web) with YouTube Data API v3 |
| `YOUTUBE_LIVE_CLIENT_SECRET` | its secret |
| `YOUTUBE_LIVE_REFRESH_TOKEN` | written by **Connect YouTube**; never typed |
| `CAST_LIVE_RELAY_URL` | `wss://…/ingest` where the relay runs |
| `CAST_LIVE_RELAY_SECRET` | 32+ chars, same value on the relay |
| `CAST_RELAY_AZ_TENANT` · `CAST_RELAY_AZ_CLIENT_ID` · `CAST_RELAY_AZ_CLIENT_SECRET` · `CAST_RELAY_AZ_SUBSCRIPTION` | the relay VM's power schedule (below): service principal `artacast-relay-scheduler`, custom role "ArtaCast Relay Power" on `rg-artacast-relay` only |
| `CAST_RELAY_AZ_RG` · `CAST_RELAY_AZ_VM` | optional; default `rg-artacast-relay` / `artacast-relay` |

Nothing is hardcoded; access tokens live only in memory for one request.

## Setting it up

1. **Google Cloud** — console.cloud.google.com → a project → *APIs & Services* → enable
   **YouTube Data API v3**. *OAuth consent screen*: External, app name ArtaQuest, add the scope
   `https://www.googleapis.com/auth/youtube`, and **publish** it (in *Testing* the refresh token
   expires after 7 days). *Credentials* → *Create OAuth client ID* → **Web application**; authorised
   redirect URI: exactly the one shown on wp-admin → AQ Security → ArtaCast Live
   (`https://artaquest.com/wp-admin/admin-post.php?action=aq_cast_yt_oauth`).
2. **Vault** — put the client ID and secret in `YOUTUBE_LIVE_CLIENT_ID` /
   `YOUTUBE_LIVE_CLIENT_SECRET`.
3. **Enable live streaming on the channel** — signed in as @artafather, open YouTube Studio →
   *Create* → *Go live* once and complete the phone verification. The first time can take up to
   24 hours to activate.
4. **Connect YouTube** — wp-admin → AQ Security → ArtaCast Live → *Connect YouTube*, choose the
   @artafather channel (brand account) on Google's screen. The page then shows the channel.
5. **Relay** — deploy tools/artacast-live-relay (README there) behind TLS, set the same
   `CAST_LIVE_RELAY_SECRET` on both sides and `CAST_LIVE_RELAY_URL` in the vault. Without it, an
   operator can still go live from OBS with the server/key the panel shows to operators.
6. **Host** — the primary host is the member named by the option `aq_artacast_host`; they open the
   show page once to open their interview hours (an `artacast` booking rule, editable at /book).
   Volunteer hosts are by invitation (`aq_artacast_volunteers = '1'` reopens volunteering).

## Quota

Each booking costs about 150 YouTube API units (insert broadcast 50, insert stream 50, bind 50);
going live and ending ~50–100; the default daily quota is 10,000.

## Quality and latency — the settings, and why

**The interview call (ArtaMeet, studio profile — `lib/webrtc.ts` `setStudio`, on only in an ArtaCast room)**

- Direct peer-to-peer first; ICE ranks host/server-reflexive pairs above any relay, and among relay
  addresses TURN/UDP is tried before TURN/TCP and TURNS/443. One bundled transport (`max-bundle`,
  `rtcp-mux`).
- Camera 1920×1080@30 where the camera has it (`ideal`, so a 720p webcam still opens). Video budget
  and SDP rail 6 Mbit/s (one peer gets all of it), 30 fps, `degradationPreference:
  maintain-framerate`, no simulcast (one encoding). The guest's window on the stream is drawn from
  the received copy, so this is what the audience sees.
- Codec order: H.264 (hardware on almost every laptop — the least CPU and latency on a machine that
  also composes and records), then VP9, then VP8.
- Opus: 128 kbit/s, full-band 48 kHz, in-band FEC on, DTX off (silence suppression pumps in a
  recording), 10 ms frames allowed. Mono: echo-cancelled speech from one microphone is mono, and
  Chrome downmixes an echo-cancelled capture anyway. Echo cancellation, noise suppression and
  automatic gain stay on — the guest is usually on laptop speakers.
- Jitter buffer: left to WebRTC's adaptive minimum. Forcing it lower buys a few ms and costs
  audible glitches on Wi-Fi.
- The link judge (getStats every 2 s) compares the estimate against 1.2 Mbit/s rather than the 6 Mbit/s
  ceiling, so a healthy 3 Mbit/s uplink keeps its picture while the encoder ramps.

**The live stream**

- Composite: 1920×1080 canvas at 30 fps (the cameras are 30 fps; 60 fps or 1440p would only repeat
  or upscale pixels that do not exist). Voices mixed in a 48 kHz AudioContext — Opus, the mix and
  AAC are all 48 kHz, nothing is resampled.
- Browser → relay: MediaRecorder H.264 (VP8 fallback) at 8 Mbit/s + Opus 256 kbit/s.
- Relay → YouTube: x264 High@4.2, 1080p30 CFR, **10 Mbit/s CBR** (`nal-hrd=cbr`, 20 Mbit buffer),
  2-second GOP, no scene-cut keyframes, 2 B-frames, preset `faster` (`X264_PRESET=medium` on 6–8
  vCPUs); **AAC-LC 320 kbit/s, 48 kHz stereo**; FLV over RTMPS.
- Broadcast: `latencyPreference: normal` — YouTube's full-quality mode (low/ultra-low cap quality
  and drop DVR features); the ~15–20 s viewer delay does not hurt Q&A because questions come through
  the audience room, which the host reads live. DVR on, record from start, embeddable.
- Stream: `cdn.resolution`/`frameRate` `variable`, RTMP ingestion — YouTube adapts to what arrives.
- The local episode recording: 12 Mbit/s video, 256 kbit/s audio.

**What the host needs**: a laptop with hardware H.264 (any Mac since 2015, most Windows laptops),
Chrome or Edge, and **≥ 20 Mbit/s upload** (≈6 Mbit/s for the call + 8 for the stream + margin) —
wired or strong Wi-Fi. The relay needs **4 dedicated vCPUs per concurrent stream**.

## Where the relay runs (production)

| | |
|---|---|
| Host | Azure VM `artacast-relay`, resource group `rg-artacast-relay`, **Spain Central** (subscription "Azure for Students") |
| Size | `Standard_D4s_v4` — 4 vCPU (2 cores, Xeon Platinum 8272CL), 16 GB, Ubuntu 24.04 LTS, 30 GB Standard SSD |
| Address | static IP with DNS label: **`artacast-live.spaincentral.cloudapp.azure.com`** (no WordPress.com DNS change) |
| Vault | `CAST_LIVE_RELAY_URL` = `wss://artacast-live.spaincentral.cloudapp.azure.com/ingest` |
| On the VM | `/opt/artacast-relay`: Docker Compose — the relay (this repo's `tools/artacast-live-relay`) + Caddy (Let's Encrypt TLS), both `restart: always`; `relay.env` (mode 600) holds the secret, `X264_PRESET=veryfast`, `MAX_STREAMS=1` |
| Firewall | NSG `artacast-relay-nsg`: 80/443 from anywhere; 22 from one admin IP only. Management goes through `az vm run-command`, no SSH needed |

Why these: the student subscription allows only germanywestcentral, francecentral, swedencentral,
switzerlandnorth and spaincentral, with 6 regional vCPUs; of the non-burstable 4-vCPU sizes, only
the D/E v4 family in Spain Central is offered to it (no F-series, no v5). Burstable B-series would
run out of CPU credits in a long encode.

Measured on this VM (1080p30 camera-like test video, the production encode settings):

| Input from the browser | `veryfast` | `faster` | `medium` |
|---|---|---|---|
| H.264 (what Chrome/Edge send first) | 0.53× real time | 0.74× | — |
| VP8 (fallback) | 0.81× | 1.12× ✗ | 1.74× ✗ |

So the relay runs **`veryfast`**: it keeps up whichever codec the browser picks. The output is
still 10 Mbit/s CBR 1080p30 — at that bitrate a talking-heads picture loses little to the faster
preset. A 20-second end-to-end run on the VM (H.264 in, paced in real time) delivered 600/600
frames to a stand-in RTMP server at 1.0×, with the stream key absent from the log.

### Cost (Azure retail prices API, Spain Central, USD)

| Item | Price | Billed |
|---|---|---|
| VM `Standard_D4s_v4` (Linux) | **$0.214 / hour** | only while running — **≈ $156 / month if left on** |
| Standard static public IP | $0.005 / hour (≈ $3.65 / month) | always, even when the VM is deallocated |
| OS disk, Standard SSD E4 (32 GB) | $2.40 / month | always |
| Outbound data (to YouTube) | first 100 GB / month free, then $0.087 / GB | ≈ 4.6 GB per streamed hour |

One episode (VM on ~2 h 35 min: 35 min before, a 90-minute interview, 30 min after) ≈ **$0.56**.
Deallocated between episodes it costs ≈ **$6 / month**. Left running, it would use up a $100
student credit in about 19 days — which is why the schedule below deallocates it by itself.

### The automatic schedule (plugin 1.25.51, `AQ\CastRelay`)

| When | What |
|---|---|
| booked start **− 35 min** | `start` (Azure REST, service principal). Already running = nothing. Times come from the meeting row, so a moved episode moves its start and a cancelled one never starts the VM. |
| VM up + 1 min (≈ T-33) | **checks**: `/healthz` 200 with `streams 0, max 1` · TLS verifies, > 7 days left · a wss handshake with a ticket sealed by our secret answered "does not forward" (only the same secret can open it) · the relay's **self-test**: 8 s of synthetic 1080p30 (H.264 + Opus, as Chrome sends) through the production encode to an RTMP listener on the VM; pass = ≥ 97 % of frames and finished within ~4 s of real time |
| failures in the first 5 min after boot | "still starting" — checked again every minute (a cold VM's first encode runs ~2× slower) |
| still failing | **one** automatic VM restart, then the same again; still failing → **email** to the episode's host and arash@artaquest.org (once); checks continue every 5 min and the badge turns green if it recovers |
| passed | quick `/healthz` every 10 min until Go live |
| booked end **+ 30 min**, nothing live | `deallocate`. **Never while live**: the relay's own `/healthz` stream count and any episode marked starting/live in the DB both block it |
| episodes < 30 min apart (windows) | one window: the VM stays on between them |
| 03:00 Istanbul | nightly safety pass: anything running with nothing booked in the next 2 h is deallocated |
| VM found running that nothing scheduled (portal, `az vm start`) | kept for 1 hour, then deallocated |

The host sees **Relay ready ✓ / Relay not ready ✗ (why) / Relay starting / Relay off** above Go live
in the meeting room. wp-admin → AQ Security → ArtaCast Live shows the VM state, the last decision,
the coming windows, every check and the event log, with **Start relay now** (up for 2 h, checked as
usual), **Run checks now**, **Stop relay** (refused while live; inside a window it stays off for the
rest of it) and **Evaluate schedule**.

**Who ticks it.** WP-Cron every minute — but on WordPress.com WP-Cron only runs when a request
arrives (visitors, and the Business plan's 5-minute uptime monitor), so it cannot be the only
clock. The reliable one is an **Azure Logic App** (`artacast-relay-ticker`, same resource group)
that POSTs `https://artaquest.com/wp-json/aq/v1/artacast/relay/tick` every 5 minutes: Azure runs it
on time regardless of site traffic, it lives in the same subscription as the VM (if that is down,
so is the relay), and it costs ≈ $0.33/month. The route is public deliberately — it takes no
input, only does what the schedule already says, and ticks under 45 s apart are dropped; a lock
keeps WP-Cron and the Logic App from running one at the same time. (GitHub Actions' `schedule` was
the other candidate: free for this public repo, but its runs are routinely delayed 10–30 minutes
and sometimes dropped, and a 35-minute lead cannot absorb that.)

**The service principal** can do exactly four things to VMs in `rg-artacast-relay`: read, start,
restart, deallocate (custom role "ArtaCast Relay Power"). It cannot create, delete, resize, run
commands on, or touch the network or disks. Its client secret expires 2028-12-07 — rotate it
before then (`az ad app credential reset --id <client id> --years 2`) and update the vault.

### Start and stop by hand

```bash
# ~5 minutes before the interview (Docker brings the relay and Caddy back by itself):
az vm start -g rg-artacast-relay -n artacast-relay
curl -s https://artacast-live.spaincentral.cloudapp.azure.com/healthz   # {"ok":true,...}

# after the episode (deallocate — "stop" alone keeps billing the VM):
az vm deallocate -g rg-artacast-relay -n artacast-relay

# state:
az vm get-instance-view -g rg-artacast-relay -n artacast-relay --query "instanceView.statuses[1].displayStatus" -o tsv
```

There is deliberately no fixed-time auto-shutdown (Azure's own would end a live interview
mid-sentence); the schedule above never stops a live stream. If the relay is off when the host
presses **Go live**, the room says the relay did not answer; press **Start relay now** on the admin
page (or `az vm start`), wait for the green badge and press Go live again.

### Updating the relay

```bash
git archive main tools/artacast-live-relay | gzip | base64 -w0 > /tmp/r.b64   # then, on the VM:
az vm run-command invoke -g rg-artacast-relay -n artacast-relay --command-id RunShellScript --scripts \
  "cd /opt/artacast-relay && echo '$(cat /tmp/r.b64)' | base64 -d | tar -xz && rm -rf relay && mv tools/artacast-live-relay relay && rm -rf tools && docker compose up -d --build"
```
