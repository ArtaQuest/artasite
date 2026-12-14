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
   **At least 60 minutes ahead** (`Booking::SHOW_MIN_LEAD_S`, in `Booking::bounds` for the `artacast`
   rule only): the relay VM starts 35 min before the episode and a cold VM's first encode can take
   ~2× longer, so the floor leaves ≥ 25 min of slack. It applies even if the host lowers the rule's
   `notice_h` (default 24 h; a longer notice still wins). `book/slots` and the show-page picker do
   not offer starts inside it (the picker also drops a start that slides inside while the page is
   open), and a refusal says so. Ordinary ArtaMeet rules keep the 5-minute floor.
   Moving a booked episode keeps the same floor: the host's edit (`Meetings::update`), a guest's
   proposal (`Meetings::retime`) and accepting one (`Meetings::retime_respond`) all refuse a new
   start inside it, for any meeting linked to a live ArtaCast request (couples-era rows included); after a move, an episode inside T-35 + 5 wakes the relay at once, as a
   short-notice booking does.
   (`CastLive::on_scheduled`: `liveBroadcasts.insert` + `liveStreams.insert` + `liveBroadcasts.bind`).
   If YouTube fails, the booking still stands; the reason is stored (`yt_state`, `yt_note`), shown
   to the guest and host, and the five-minute tick retries (up to 5 times, then Go live retries).
4. **The interview** — the ArtaMeet room (ArtaChat and rooms are not encrypted — see "ArtaChat is plain text" in ARCHITECTURE.md). The host's browser composes the picture (guest + host
   side by side, names, department · honour, topic; `lib/episode-frame.ts` academic mode) and can
   record it locally as before (EpisodeRecorder → Kaggle finishing).
5. **Go live** — one button under the recorder (`components/cast/LivePanel.tsx`), with a per-episode
   visibility selector (**Public** / **Unlisted** / **Private**). Pressing **Go live** automatically
   uploads the 1280×720 Orbit v2 thumbnail to YouTube (`thumbnails/set`), hands back a sealed relay
   ticket (`CastLive::start`), and streams the canvas + mixed voices in 250 ms chunks to the Azure
   relay (`tools/artacast-live-relay`), which runs realtime broadcast audio mastering (`highpass`,
   `afftdn` denoiser, vocal EQ, compressor, −1 dBTP `alimiter`), optional streaming ASR + WPM, and
   pushes 1080p30 10 Mbit/s CBR H.264 + 320 kbit/s AAC over RTMPS to YouTube. Every call also displays
   a realtime **150 WPM car speedometer** (`WpmSpeedometer.tsx`) and live speaker-attributed
   auto-transcript (`TranscriptPanel.tsx`) over a zero-DB P2P WebRTC `RTCDataChannel`; **End live**
   completes the broadcast, stops & saves the paired 12 Mbit/s local master recording, persists
   `wpm_avg` + `transcript` (+ WebVTT), and attaches WebVTT captions to the YouTube recording. Closing
   the meeting (`Meetings::end`) or going 30 minutes past the booked end with 0 active relay streams
   also auto-completes the broadcast so `CastRelay` deallocates the Azure VM on schedule.
6. **The audience room** — `/artacast/live/<key>/` (pages/ArtaCastLive.tsx → `CastQA`), linked
   from the YouTube description and the show page. Anyone reads; members chat, ask (≤280 chars,
   ≤3 open each, no duplicates) and upvote (one vote per member per question — the primary key of
   `aq_cast_votes`). Questions are ranked by votes, ties to the earlier one. The host sees the
   ranking live in the meeting room and can **Ask now** (on air: highlighted for the audience and
   drawn on the stream), mark **Answered**, or **Hide** (chat lines too). The room accepts writing
   from confirmation until a day after the episode.
7. **YouTube final master upload** — when the local 12 Mbit/s master is sent to Kaggle
   (`Cast::finish` → `data/artacast-finish.py`), WordPress mints a single-video YouTube Resumable Upload
   Session URI (`CastLive::init_resumable_upload`, carrying no OAuth credentials). After `MossFormer2`
   speech enhancement and two-pass `−14 LUFS / −1 dBTP` loudness mastering, Kaggle uploads the finished
   master directly to YouTube (`videos.insert`), and WordPress (`CastLive::finalize_uploaded_video`,
   driven every 5 minutes by the Azure Logic App ticker as well as WP-Cron) attaches the 1280×720
   Orbit v2 thumbnail and WebVTT captions (`yt_final`). An on-demand resumable chunk pump
   (`POST artacast/final/youtube` / **Upload final to YouTube** on `/artacast/`) covers retries or
   earlier finished episodes.

## The look (Orbit v2 + the orbit mark)

`src/lib/cast-brand.ts` is the one place for ArtaCast's palette, type, wordmark and orbit mark; the
frame, the thumbnail and the channel art (`artaquest-web/public/artacast/brand/`, regenerated by
`node scripts/artacast-brand/gen.mjs`) all draw with it. **ArtaCast carries no mascot figure** — a
deliberate departure from artalife ARTA.md, by Arta's decision on 2026-12-07. Its mark is the
abstract orbit mark: a Yin #42A6FF ring with a gap, a solid Yang #FFA642 core, and the Rare #A642FF
four-point star in the gap.

- **Avatar / cover** — the orbit mark alone: the ring's ink is 536/800 (67%), the Yang core and the
  star unchanged, on a radial fill (#161619 centre → #0D0D0F edge). The mark is **optically centred**:
  the ink's mass sat 13.6 px left of and 12.5 px below the centre (the star pulls the ring's gap
  open), so the whole mark moves +14 px right, −10 px up (ink centroid now within 3 px of the centre).
  No outer ring and no corner glows; the circle crop clears all ink by ≥ 70 px (ink reaches 329 of
  the 400 px radius). Heavy enough to read at 36 px.
- **Banner** — one lockup centred in the 1546×423 safe area: a 260 px mark, a 40 px gap, the
  "ArtaCast" wordmark (Montserrat 800, 152 px, −0.02 em, natural a–C kerning) over "Bilkent Honor &
  High Honor" (Inter SemiBold 48, #E6E6EC, 20 px under the wordmark's baseline, tracked so its right
  edge is flush with the wordmark's; the "… Podcast" line is tried first and used only if it can sit
  flush) — about 11.6 px on a 375 px phone. **No URL** (YouTube's own link row sits under the
  banner). Three 2 px white arcs at 22% with a 12 px Yang and a 12 px Yin node (28 px soft glow)
  sit **entirely inside the 1546×423 mobile area** (tips at x = 560–640 and 1920–2000; nothing
  touches its edge) and fade out before the lockup; very faint 1 px #26262C arcs continue only in
  the desktop wings (x < 500, x > 2060), clear of the bottom-right link corner. The `-safe-area`
  check marks YouTube's real crops: desktop y = 508 / 932 across the width, tablet x = 352 / 2208,
  mobile + all 507…2053.
- **Frame (live + recording, 1920×1080@30)** — cosmos background; a 96 px header: the orbit mark, the
  "ArtaCast" wordmark, **"Bilkent Honor & High Honor"** (the pool the guests come from, built from
  the guest's university; ArtaCast is not an official Bilkent show and the docs make no such claim,
  so the header never reads "Bilkent University" alone; #B8B8C2, 26 px) and `artaquest.com/artacast`
  (#B8B8C2, 24 px) top right; two 904×580 windows at y = 112 on 44 px margins with a 24 px gutter (a
  16:9 camera is cover-cropped about 12% off its sides — faces are central). Each lower-third is ONE
  frosted rounded pill that hugs its content (the picture behind it blurred 12 px, near-black 74%, a
  1 px 12% white hairline, 24 px right padding, ≈ 88 px tall, 16 px inside its window) with an
  **inset rounded** 4 px bar (12 px from the left, 16 px from the top and bottom, so the corner
  radius never pinches it) — Yang for the guest, Yin for the host — the name (Montserrat Bold 32)
  over the role (Inter Medium 24, #D4D4D8); the guest's honour is a tinted purple pill (18 px text;
  18% fill, 1 px #A642FF border, white text). One fixed 200 px card (space-2, 1 px space-3 border, y
  716–916 — 44 px above the bottom 120 px where YouTube's player controls sit), its eyebrow + copy
  centred vertically. **Topic:** a Yang dot, the 24 px label and the headline at 52 px; there is no
  episode number and no tag. **Question:** a 28 px Yin chat-bubble icon and "AUDIENCE QUESTION ·
  Asked by <name>" (#B8B8C2) on the left, then the question in Montserrat Bold 46 (line-height
  1.22), wrapped to two lines within 1580 px. The asker shows **only when the Q&A row carries a
  real display name** (`CastQuestion.name`; the server's placeholder "Member" hides it — nothing is
  invented; the Q&A stores no handle). The card's 4 px accent bar — an inset rounded pill like the
  lower-thirds', Yang for the topic, Yin for a question — widens by 6 px once when the segment
  changes (up 0.4 s, down 1.2 s, never looping; none under reduced motion); there is no glow
  behind the text. Plates slide and fade in (eased, ≤ 12 px per frame, opacity ≤ 4/s so nothing
  flashes faster than 2 Hz). `scripts/check-artacast-frame.mjs` (in `npm run build`) enforces those
  limits, that no figure is drawn, the layout, the asker rule and the encode/loudness numbers below.
- **Thumbnail (1280×720)** — five to seven words, built for 168×94. A graded **colour** portrait (the
  real guest photo, supplied per episode: contrast +15%, a warm Yang key light, a cool Yin
  backlight and a faint warm rim so the subject lifts off the dark panel) to x = 610, feathered into
  the cosmos from x = 440 (a 170 px mask; no hard divider). In the text column from x = 610, with
  ≥ 80 px to the right edge: the honour as a filled badge (#3B1A5E, 2.5 px #A642FF stroke, ✦,
  white Montserrat 800 34 px — purple stays the rare accent, the headline owns Yang); the topic as a
  2–3 line Montserrat 800 headline (as large as the column allows, up to 120 px, −0.02 em, 1.04
  line height) with the hook — the last clause — in Yang ("4 finals. / 1 week. / **Zero
  burnout.**"). **No corner icon, no byline and no URL**: at 168×94 they were noise, and the guest
  is named where YouTube shows a name — **the video title, which is already "ArtaCast · <guest
  name> — <topic>"** (`CastLive::title_for`). Upload workflow: use the thumbnail the browser makes
  at Stop as it is; do not add the guest's name to it. Nothing in the bottom-right (x > 1040,
  y > 600), where YouTube draws the duration. The template is the same drawing.
- **Finishing** — loudness as before (−14 LUFS, −1 dBTP, LRA 11), then the true peak is re-measured
  on the *encoded* file (AAC/Opus overshoot) and, if over −1 dBTP, the gain is trimmed and the audio
  re-muxed once; the video is copied, never re-encoded. The report carries `lufs_final` / `tp_final`.

## Tables (Schema 1.91.3)

- `aq_cast_requests` — columns `format`, `g_university`, `g_department`, `g_honor`, `g_level`,
  `g_topic`, `live_key`, `yt_broadcast`, `yt_stream`, `yt_state`, `yt_note`, `yt_start`, `yt_tries`,
  `yt_at`, `yt_privacy`, `yt_final`, `yt_final_state`, `yt_final_note`, `live_at`, `live_end`,
  `onair_q`, `wpm_avg`, `transcript`, `transcript_vtt`. Rows with `format = ''` are the earlier
  couples format and keep working; `transcript` and `transcript_vtt` are masked at `/data/`.
- `aq_meet_records` — carries `wpm_avg` and `transcript` (masked at `/data/`) for standalone
  ArtaMeet call recordings as well.
- `aq_cast_chat`, `aq_cast_questions`, `aq_cast_votes` — the audience room. All four ArtaCast tables
  are private at `/data/` (`Extra::PRIVATE_TABLES`).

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
  2-second GOP, no scene-cut keyframes, 2 B-frames, preset **`veryfast`** in production
  (`X264_PRESET=veryfast` in `relay.env` on the VM; the code default in `encode.mjs` is `faster`,
  and `medium` is for a host with 6–8 vCPUs — `faster` overshoots the 60 % CPU headroom on this
  4-vCPU VM); **AAC-LC 320 kbit/s, 48 kHz stereo**; FLV over RTMPS.
- Broadcast: `latencyPreference: normal` — YouTube's full-quality mode (low/ultra-low cap quality
  and drop DVR features); the ~15–20 s viewer delay does not hurt Q&A because questions come through
  the audience room, which the host reads live. DVR on, record from start, embeddable.
- Stream: `cdn.resolution`/`frameRate` `variable`, RTMP ingestion — YouTube adapts to what arrives.
- The local episode recording: 12 Mbit/s video, 256 kbit/s audio.

**What the host needs**: a laptop with hardware H.264 (any Mac since 2015, most Windows laptops),
Chrome or Edge, and **≥ 20 Mbit/s upload** (≈6 Mbit/s for the call + 8 for the stream + margin) —
wired or strong Wi-Fi. The relay needs **4 dedicated vCPUs per concurrent stream**.

### The live picture, end to end (post-processing)

```
host's browser (EpisodeRecorder, 30 Hz)                      relay VM (tools/artacast-live-relay)
 cameras ─┐                                                    WebSocket ─▶ ffmpeg
 overlays ┼▶ ONE 1920×1080 canvas ─▶ MediaRecorder ─500 ms─▶   decode ─▶ colour → BT.709 limited (once)
 (cosmos, │   (episode-frame.ts)     H.264|VP8 + Opus          ─▶ 30 fps CFR ─▶ x264 10 Mbit/s CBR
 wordmark,│                          8 Mbit/s WebM             ─▶ AAC 320k (gaps filled) ─▶ FLV/RTMPS ─▶ YouTube
 card…)  ─┘
 voices ──▶ 48 kHz AudioContext mix ─┘
```

- **Every overlay is drawn in the browser**, on the same canvas as the cameras: the wordmark and
  orbit mark, the lower-thirds, the topic/question card with its accent bar, and the one-time glow
  when the segment changes (`CuePulse`: one rise and fall per new topic/question, never looping —
  measured in a 150 s harness run: exactly one 1.5 s glow per switch). A topic/question switch
  reaches the picture through the host's question poll (every 3 s) → `onOnAir` → the next frame.
  The design on air is therefore whatever `episode-frame.ts` draws; **the relay holds no art and
  never composites, overlays or scales** (the relay test asserts this).
- The static background (`cosmos`: two full-frame radial gradients) is painted once per size and
  copied each frame — identical pixels; on a software-rendered canvas a frame went from ~10.6 ms to
  ~4.2 ms of the host's CPU (headless Chrome, 1080p).
- **Colour.** Chrome's canvas capture is BT.709, but its range depends on the host's machine: a
  GPU-composited canvas comes out *limited* (16–235), a software-rendered one *full* (0–255, sRGB
  transfer). The relay reads the range from the WebM header (the first chunk) and converts to
  BT.709 limited range once, tagging frames and the H.264 VUI as BT.709. Before 2026-12-07 a
  software-rendered host's VP8 stream went out full-range-labelled-limited — `#161619` arrived as
  rgb(7,7,9) and `#0D0D0F` as black — and H.264 carried an sRGB transfer tag. Now every brand colour
  is within ≤ 3 levels on air for all four Chrome paths (GPU/software × H.264/VP8), checked by
  `npm test` in the relay (pixel patches of the `cast-brand.ts` palette through the whole relay) and
  by the pre-show self-test (the stream must arrive tagged BT.709 limited).
- **A/V sync.** The relay keeps the browser's timestamps; measured with a flash+beep every second,
  it moves audio against video by < 1 frame (+14 ms H.264, +19 ms VP8). `aresample=async=1` fills
  gaps in the browser's audio timestamps, so a stall no longer pulls the sound ahead of the picture
  (a 0.5 s gap: before, audio 480 ms early afterwards; now unchanged).
- **Latency.** Chunk-leaves-browser → frame-reaches-YouTube's-ingest p50 ≈ 1.45 s on the VM, of
  which up to 0.5 s is the 500 ms MediaRecorder chunking and the rest x264's lookahead, B-frames
  and frame threads (kept: quality over latency; YouTube's normal-latency mode adds 15–20 s anyway).
  The 1:1 interview call does not go through the relay.

Measure it again after changing `encode.mjs`, the preset or the VM size: replay a real browser
recording through the relay with `node bench.mjs <recording.webm> 150` (see the file's header) —
speed, dropped frames, the encoder's CPU, latency and the stream's colour tags, as one JSON line.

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
| still failing | **one** automatic VM restart (a restart Azure refuses twice counts as the one), then the same again; still failing → **email** to arash@artaquest.org and the host of each episode in the current window (once per boot: "told" is recorded only after a mail really went out — a failed send is retried up to 3 times, 2 min apart; a relay that recovers and fails again in the same boot is not mailed twice); checks continue every 5 min and the badge turns green if it recovers |
| `/healthz` silent while the VM runs, nothing booked | might be live (a busy encoder can miss the 8 s timeout) → **not** deallocated; after an hour of silence it is treated as dead and deallocated |
| passed | quick `/healthz` every 10 min until Go live |
| booked end **+ 30 min**, nothing live | `deallocate`. **Never while live**: the relay's own `/healthz` stream count and any episode marked starting/live in the DB both block it |
| episodes < 30 min apart (windows) | one window: the VM stays on between them |
| 03:00 Istanbul | nightly safety pass: anything running with nothing booked in the next 2 h is deallocated |
| VM found running that nothing scheduled (portal, `az vm start`) | kept for 1 hour, then deallocated |

The host sees **Relay ready ✓ / Relay not ready ✗ (why) / Relay starting / Relay off** above Go live
in the meeting room. wp-admin → AQ Security → ArtaCast Live shows the VM state, the last decision,
the coming windows, every check and the event log, with **Start relay now** (up for 2 h, checked as
usual), **Run checks now**, **Stop relay** (refused while live, or while the relay is too silent to say; it reads the VM's real state first; inside a window it stays off for the
rest of it) and **Evaluate schedule**. **Run checks now** is refused while live too (the self-test would steal the encoder's CPU). Every button runs under the same lock as the tick, and says "try again in a moment" when it is held (a lock older than 3 minutes is a crashed run). The host's badge also says **Relay status unknown** when Azure has not confirmed the VM for 15 minutes, and "checking again" while a failed quick check is being repeated.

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
# 1. Run from the repo root, make sure no episode is live, then start the VM:
cd /Users/arash/artasite
git archive main tools/artacast-live-relay | gzip -9 | base64 | tr -d '\n' > /tmp/r.b64
test -s /tmp/r.b64
az vm start -g rg-artacast-relay -n artacast-relay

# 2. Extract first, verify server.mjs exists before rotating relay -> relay.prev, then rebuild:
az vm run-command invoke -g rg-artacast-relay -n artacast-relay --command-id RunShellScript --scripts \
  "set -e && cd /opt/artacast-relay && rm -rf tools && echo '$(cat /tmp/r.b64)' | base64 -d | tar -xz && test -f tools/artacast-live-relay/server.mjs && if [ -d relay ]; then rm -rf relay.prev && mv relay relay.prev; fi && mv tools/artacast-live-relay relay && chown -R relay:relay relay && rm -rf tools && docker compose up -d --build"
rm -f /tmp/r.b64

# 3. Confirm healthz reports postproc + asr + audio, optionally run the 4-vCPU DF3 gate, then ALWAYS deallocate so compute is not billed:
curl -s https://artacast-live.spaincentral.cloudapp.azure.com/healthz
# Optional before enabling CAST_AUDIO_ENHANCER_ENABLED=1 (see docs/ARTACAST-AUDIO.md section 13):
# az vm run-command invoke -g rg-artacast-relay -n artacast-relay --command-id RunShellScript --scripts \
#   "cd /opt/artacast-relay && docker compose exec -T relay node bench-audio.mjs --sweep 1,2,3 --seconds 30 --backend df3 --with-x264"
az vm deallocate -g rg-artacast-relay -n artacast-relay
```
