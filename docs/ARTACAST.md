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
   gives the episode its audience-room key, and **creates the YouTube live event**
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
