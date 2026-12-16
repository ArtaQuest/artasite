<!-- Actor: Neon B. Task: https://gemini.google.com/u/0/app/0410f02dc2e905cd -->
<!-- Critic review fixes applied (PR #163). -->

# ArtaCast §9.1: go-live end-to-end test (unlisted broadcast)

> Actor: Neon B · Task: https://gemini.google.com/u/0/app/0410f02dc2e905cd
> Status: Merged (#163). Written against main 7bc22b5 (plugin 1.25.72); not yet run live (see `docs/HANDOFF-ARTACAST.md` §9).

## Runbook

**Scope & scheduling constraint (lead time vs. Go-live window):**

* Booking requires at least **60 minutes** of lead time (`#149`).
* `AQ\CastRelay` starts `artacast-relay` automatically at **T-35** (`CastRelay::LEAD_S = 2100 s`) via the 5-minute Azure Logic App ticker (`artacast-relay-ticker` → `POST /wp-json/aq/v1/artacast/relay/tick`) and runs pre-show checks from ≈ **T-33**.
* **Go live** (`POST artacast/live/start`) opens only at **T-30** (`CastLive::EARLY_S = 1800 s`; earlier attempts return HTTP `409` `too_early`) and remains open until `end_ts + 3 h` (`CastLive::LATE_S`).
* **Schedule plan:** Book the earliest available slot at least 60 minutes out (e.g. T-60 to T-75). Let the T-35 schedule boot the VM (or trigger **Start relay now** in `wp-admin → AQ Security → ArtaCast Live` at ≈ T-40), confirm **Relay ready ✓** before T-30, and press **Go live** at T-30.
* **Operating rules:** Run one browser worker at a time (shared box browser across Neon accounts), but keep the **host** WordPress session signed in inside its own dedicated browser profile/context for the entire run. Run all **guest** and **second-member** steps in a separate incognito window or separate browser profile — never log out of the host session in the host cookie jar, because logging out invalidates the session token behind `AQ_HOST_COOKIE`/`AQ_HOST_NONCE` (causing HTTP `401`/`403` in `s91_check.py`) and drops the host mid-broadcast. Host needs ≥ 20 Mbit/s upload and Chrome/Edge with hardware H.264. Never change the channel-wide privacy default (`unlisted`). Never print `relay.env`, `AQ_HOST_COOKIE`, `AQ_HOST_NONCE`, `CAST_LIVE_RELAY_SECRET`, relay tickets, stream keys, or RTMPS URLs. Use `/home/box/.azcli/bin/az` and `az vm run-command invoke` (SSH times out).

---

1. **Preflight: verify live version, channel privacy default, and no conflicting bookings**
   * **Who acts:** VM operator + Browser operator (host/admin in the dedicated **host** browser profile).
   * **Action:**
     1. VM operator confirms Azure CLI auth (`/home/box/.azcli/bin/az account show`) and checks `artacast-relay` power state:
        ```bash
        /home/box/.azcli/bin/az vm get-instance-view -g rg-artacast-relay -n artacast-relay \
          --query "instanceView.statuses[?starts_with(code, 'PowerState/')].code" -o tsv
        ```
     2. Browser operator opens `https://artaquest.com/wp-json/aq/v1/version` and `wp-admin → AQ Security → ArtaCast Live`. Verify YouTube is connected, default visibility is **Unlisted** (do not change it), and no real episode is live or within T-35.
   * **Expected state:** `/version` reports `plugin 1.25.72` (or newer on `main`), YouTube connected, channel privacy = `unlisted`, no active real episode, VM is `PowerState/deallocated` (or if already running, confirm no real episode is active).
   * **PASS/FAIL:** PASS if YouTube is connected, default privacy is `unlisted`, and the window is clear of real bookings. FAIL (abort) if a real episode is live or within T-35, or if YouTube is disconnected.

2. **Step 1 (§9.1.1) — Guest submits ArtaCast application**
   * **Who acts:** Browser operator (signed in as test **guest** member, not the host, in a separate incognito window or guest browser profile).
   * **Action:** Open `https://artaquest.com/artacast/`, fill in all required fields (portrait photo ≥ 64×64, name, university/department, honour status, topic, short bio), and submit (`POST artacast/save` + `POST artacast/photo`).
   * **Expected state:** Application saves cleanly (`aq_cast_requests` row created with `id = <request_id>`, `confirmed_at = 0`, `meet_id = 0`, `yt_state = ''`). UI shows application submitted and awaiting host confirmation.
   * **PASS/FAIL:** PASS if `POST artacast/save` and `POST artacast/photo` return HTTP `200` and the application displays with portrait. FAIL if validation/upload errors occur or guest is the same user as host (`own_show`).

3. **Step 2 (§9.1.2) — Host confirms the application**
   * **Who acts:** Browser operator (in the dedicated **host** browser profile/context; keep this host session signed in for the rest of the run).
   * **Action:** Open `https://artaquest.com/artacast/`, open the host inbox (`GET artacast/inbox`), locate `<request_id>`, and click **Confirm** (`POST artacast/confirm` with `ok=1`). Ensure host calendar has an open `artacast` booking rule (`POST artacast/host-open` if needed) with a free slot ≥ 60 minutes from now.
   * **Expected state:** `aq_cast_requests.confirmed_at > 0`; inbox shows the request as confirmed.
   * **PASS/FAIL:** PASS if `POST artacast/confirm` returns HTTP `200` and booking unlocks for the guest. FAIL if confirm errors or no `artacast` slot exists ≥ 60 min ahead.

4. **Step 3 (§9.1.3) — Guest books a slot (≥ 60 min lead) and operators verify UNLISTED broadcast creation**
   * **Who acts:** Browser operator (**guest** in the separate incognito/guest profile, **host** kept signed in inside its dedicated profile, and **YouTube Studio**); VM operator runs read-only checker.
   * **Action:**
     1. In the separate incognito window / guest profile (without logging out the host session), guest opens `/artacast/`, selects the earliest offered slot ≥ 60 minutes ahead, and books (`POST artacast/schedule`). Record `<request_id>`, meeting URL (`/meet/<meet_id>`), and booked `start_ts`.
     2. VM operator exports host session credentials from the active host session that stays signed in throughout the run (`AQ_HOST_COOKIE`, `AQ_HOST_NONCE` from the secure vault/env — never echoed or passed on CLI) and runs:
        ```bash
        python3 tools/artacast-e2e/s91_check.py live-state \
          --request-id <request_id> --expect-state ready
        ```
     3. Browser operator (signed into the channel's YouTube Studio) opens `https://studio.youtube.com/video/<broadcast_id>/edit` (from the checker's `broadcast_id` output) and confirms **Visibility = Unlisted** before proceeding.
   * **Expected state:**
     * `aq_cast_requests`: `yt_state = 'ready'`, `yt_broadcast = '<broadcast_id>'` (non-empty), `yt_stream` non-empty, `live_key = '<room_key>'` (non-empty), `yt_privacy` = `''` or `'unlisted'` (effective `live.privacy = 'unlisted'`), `yt_note` empty or ready note (no quota/auth error).
     * `GET artacast/live/state?id=<request_id>`: `ok: true`, `connected: true`, `relay_ready: true`, `live.state: "ready"`, `live.privacy: "unlisted"`, `live.video_id: "<broadcast_id>"`, `live.key: "<room_key>"`.
     * YouTube Studio shows the scheduled broadcast with Visibility = **Unlisted**.
   * **PASS/FAIL:** PASS if `s91_check.py live-state` exits `0` AND YouTube Studio shows **Unlisted**. FAIL if `privacy != "unlisted"` (immediately delete in YouTube Studio and abort), or if `yt_state` stays in error/off (inspect `yt_note` for quota/connection failure).

5. **Step 4 (§9.1.4) — Relay VM boots at T-35 and reaches `Relay ready ✓`**
   * **Who acts:** VM operator + Browser operator (**host** in `/meet/<meet_id>` inside the dedicated host profile).
   * **Action:**
     1. Wait until **T-35** so `artacast-relay-ticker` starts `artacast-relay` automatically (or, if testing the manual button, click **Start relay now** in `wp-admin → AQ Security → ArtaCast Live` at ≈ T-40; note that this sets a 2-hour `CastRelay::HOLD_S` hold that must be cleared via **Stop relay** in Step 7).
     2. Watch the host's meeting room badge (`LivePanel`) transition from `Relay off — it starts by itself 35 minutes before the booked time` → `Relay starting — checks run before the show` → green **`Relay ready ✓ — checked …`**.
     3. VM operator verifies `/healthz` and runs:
        ```bash
        curl -fsS https://artacast-live.spaincentral.cloudapp.azure.com/healthz
        python3 tools/artacast-e2e/s91_check.py live-state \
          --request-id <request_id> --expect-state ready --require-relay-ready --check-window
        ```
        *(Note: `--check-window` passes once the clock reaches T-30; before T-30 it reports `seconds_until_open`.)*
     4. If the badge shows `Relay not ready ✗`, inspect via `az vm run-command invoke -g rg-artacast-relay -n artacast-relay --command-id RunShellScript --scripts "docker ps && docker compose -f /opt/artacast-relay/docker-compose.yml logs --tail=50"` (never print `relay.env`).
   * **Expected state:**
     * `az vm get-instance-view` returns `PowerState/running`.
     * `/healthz` returns HTTP `200` JSON with `streams: 0`, `max: 1`.
     * `relay_check.state == "ready"` and badge label starts with `Relay ready ✓ — checked `.
     * At T-30, `window_status == "open"`.
   * **PASS/FAIL:** PASS if `s91_check.py live-state --require-relay-ready --check-window` exits `0` and `/healthz` reports `streams: 0, max: 1`. FAIL if badge is `failed` (`Relay not ready ✗`) or `unknown` after T-30.

6. **Step 5 (§9.1.5) — Host presses `Go live`; verify stream active, broadcast live, UNLISTED on YouTube, frame/thumbnail & brand colours**
   * **Who acts:** Browser operator (**host** in `/meet/<meet_id>`, plus YouTube watch page / Studio) + VM operator.
   * **Action:**
     1. At or after **T-30**, in `/meet/<meet_id>` confirm the `LivePanel` visibility dropdown (`YouTube broadcast visibility`) is set to **Unlisted** (do not change to Public).
     2. Press **Go live** (`POST artacast/live/start`). Wait while `LivePanel` polls `GET artacast/live/state` every 2 s (`starting` → `live`).
     3. VM operator checks live state and relay `/healthz`:
        ```bash
        python3 tools/artacast-e2e/s91_check.py live-state \
          --request-id <request_id> --expect-state live
        curl -fsS https://artacast-live.spaincentral.cloudapp.azure.com/healthz
        ```
     4. Browser operator opens `https://www.youtube.com/watch?v=<broadcast_id>` (the `watch_url`) and checks:
        * Video is playing live with audio.
        * **Unlisted** indicator is shown on the watch page / Studio, and the stream does **not** appear on the public channel page.
        * On-air frame/layout and custom 1280×720 thumbnail look right and picture colours match the ArtaQuest brand (BT.709 limited — no washed-out or shifted colours).
   * **Expected state:**
     * `aq_cast_requests`: `yt_state` transitions `'starting'` (`yt_note = 'Waiting for the picture to reach YouTube…'`) → `'live'` (`yt_note = 'Live on YouTube.'`, `live_at > 0`).
     * `LivePanel` pill changes from `YouTube` to red **`Live`** and shows **End live**.
     * `/healthz` reports `streams: 1`, `max: 1`.
     * `live.privacy == "unlisted"` in API and **Unlisted** on YouTube.
   * **PASS/FAIL:** PASS if `s91_check.py live-state --expect-state live` exits `0`, `/healthz` shows `streams: 1`, YouTube confirms live + **Unlisted** (absent from public channel), and frame/thumbnail/brand colours match. FAIL if `yt_state` times out back to `ready` after 5 min, stream is public (abort & end immediately), or colours/framing are visibly broken.

7. **Step 6 (§9.1.6) — Audience Q&A: ask, upvote, `Ask now` on stream, mark Answered**
   * **Who acts:** Browser operator (**second signed-in member** in a separate incognito window or browser profile at `/artacast/live/<room_key>/`, while **host** remains signed in and live in `/meet/<meet_id>` inside the dedicated host profile).
   * **Action:**
     1. In a separate incognito window or browser profile (never signing into a second account inside the active host cookie jar while the host is live-streaming), sign in as a second member, open `https://artaquest.com/artacast/live/<room_key>/`, submit a test question (`POST artacast/live/ask`), and upvote it (`POST artacast/live/vote`).
     2. Verify the question appears in `GET https://artaquest.com/wp-json/aq/v1/artacast/live/feed?key=<room_key>`.
     3. In the dedicated host profile at `/meet/<meet_id>`, click **Ask now** (`POST artacast/live/moderate` with `action: "onair"`).
     4. Watch `https://www.youtube.com/watch?v=<broadcast_id>` (accounting for HLS/YouTube latency, ≈ 10–30 s) and confirm the question overlay is drawn on the live video stream.
     5. As **host**, mark the question **Answered** (`POST artacast/live/moderate` with `action: "answered"`).
   * **Expected state:** Question is persisted in `artacast/live/feed` with incremented vote count; **Ask now** renders the question card cleanly on the encoded YouTube stream; marking **Answered** updates its state in the host panel and clears the on-air overlay on stream.
   * **PASS/FAIL:** PASS if ask, upvote, on-stream draw, and Answered transition all succeed. FAIL if feed does not update, moderation returns non-200, or the overlay never renders on the YouTube stream.

8. **Step 7 (§9.1.7) — `End live` and full cleanup (withdraw episode, clear hold, deallocate VM, delete test broadcast)**
   * **Who acts:** Browser operator (**host/admin**, **guest**, **YouTube Studio**) + VM operator.
   * **Action:**
     1. **End live (Browser operator — host):** In `/meet/<meet_id>`, press **End live** (`POST artacast/live/stop`).
     2. **Verify broadcast completed (VM operator):**
        ```bash
        python3 tools/artacast-e2e/s91_check.py live-state \
          --request-id <request_id> --expect-state complete
        python3 tools/artacast-e2e/s91_check.py cleanup-checklist \
          --request-id <request_id> --broadcast-id <broadcast_id> --room-key <room_key>
        ```
     3. **Withdraw test episode & cancel booked meeting BEFORE deallocating (Browser operator — guest + host):**
        * As test **guest** (in the separate incognito/guest profile), open `/artacast/` and click **Withdraw** (`POST artacast/withdraw`), which cancels the application (`status = 'cancelled'`) and deletes uploaded portraits.
        * If the booked meeting is still open, cancel it as **host** at `/meet/<meet_id>`.
        * *Why before deallocating:* `CastRelay::episodes()` keeps the relay VM scheduled while `aq_cast_requests.status = 'scheduled'` and `aq_meets.status IN ('scheduled', 'live')` through `end_ts + CastRelay::TAIL_S` (30 min); deallocating first risks `artacast-relay-ticker` booting the VM back up on the next 5-minute tick.
     4. **Check other bookings before stopping/deallocating (Browser operator — host/admin):**
        * Open `wp-admin → AQ Security → ArtaCast Live` as **host/admin** and check for any other active or upcoming booked episodes; pass their timestamps to the VM operator for `--next-start-ts` (or `--next-window <start_ts>:<end_ts>`).
        * Note whether **Start relay now** (`CastRelay::HOLD_S = 7200 s`) was clicked in Step 4, **but do not click Stop relay yet**: run Step 7.5 (`vm-guard --check-healthz`) first, because **Stop relay** (`CastRelay::stop_now()`) immediately deallocates the VM and `/healthz` will no longer answer once deallocation starts.
     5. **Guard check before stopping/deallocating VM (VM operator):** After Step 7.3 withdraws the episode (`status = 'cancelled'`), `CastLive::controlled()` answers `GET artacast/live/state?id=<request_id>` with `404 not_found`, so `vm-guard --request-id <request_id>` fails closed. Because Step 7.2 already verified `yt_state == 'complete'` and Step 7.3 withdrew the episode, run `vm-guard` with `--no-episode-state` (or pass `--state-file <live_state.json>` with the raw `GET artacast/live/state?id=<request_id>` JSON saved before Step 7.3) while keeping `--check-healthz` and any upcoming booking timestamps reported above:
        ```bash
        python3 tools/artacast-e2e/s91_check.py vm-guard \
          --no-episode-state --check-healthz [--next-start-ts <ts> ...]
        ```
        Proceed to stop/deallocate **only** if `safe_to_deallocate` is `true` (exit `0`). Never stop or deallocate while live or within T-35 of another booking.
     6. **Deallocate relay VM (clearing any manual hold) & verify it holds past the next ticker run (Browser operator — host/admin + VM operator — Rule §3):**
        * **If Start relay now (`CastRelay::HOLD_S = 7200 s`) was clicked in Step 4:** click **Stop relay** in `wp-admin → AQ Security → ArtaCast Live`. After confirming no stream is live (via DB and `/healthz`), `CastRelay::stop_now()` calls `power_op('deallocate')` to deallocate the VM, clears `hold_until` (plus `grace_until`/`needed_at`), and sets `suppress_until` to the end of the current episode window if inside one. (Out-of-band `az vm deallocate` alone does not clear `hold_until`, so `artacast-relay-ticker` would re-boot the VM.)
        * **Otherwise (no manual hold):** deallocate the VM directly from the box:
        ```bash
        /home/box/.azcli/bin/az vm deallocate -g rg-artacast-relay -n artacast-relay
        ```
        * **Verify deallocation holds:**
        ```bash
        /home/box/.azcli/bin/az vm get-instance-view -g rg-artacast-relay -n artacast-relay \
          --query "instanceView.statuses[?starts_with(code, 'PowerState/')].code" -o tsv
        ```
        Wait past the next 5-minute `artacast-relay-ticker` run (≥ 5 min) and re-run `az vm get-instance-view` to confirm `PowerState/deallocated` holds.
     7. **Delete test YouTube broadcast (Browser operator — YouTube Studio):** Open `https://studio.youtube.com/video/<broadcast_id>/edit` (or YouTube Studio → Content → Live), choose **Delete forever**, and confirm deletion.
   * **Expected state:**
     * `aq_cast_requests`: `yt_state = 'complete'`, `yt_note = 'The live stream has ended; YouTube keeps the recording.'`, `live_end > 0`, and after withdraw `status = 'cancelled'`.
     * Booked test meeting is cancelled and any manual `Start relay now` hold is cleared (via **Stop relay**, which also deallocates the VM).
     * `/healthz` returns `streams: 0` before deallocate; `az vm get-instance-view` returns **`PowerState/deallocated`** (never `PowerState/stopped`) and stays `PowerState/deallocated` after the next 5-minute ticker run.
     * Test broadcast is deleted in YouTube Studio.
   * **PASS/FAIL:** PASS if `yt_state == 'complete'`, test episode is withdrawn/cancelled before deallocate, `vm-guard` passed, VM stays `PowerState/deallocated` past the next 5-minute ticker run, and YouTube broadcast is deleted. FAIL if VM remains running, re-boots on the next ticker run, or is stopped-not-deallocated, or if the test broadcast remains on YouTube.
