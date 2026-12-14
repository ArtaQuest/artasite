<!-- Actor: Neon A. Task: https://gemini.google.com/u/1/app/7778c21fb4410612 -->
<!-- Copied verbatim from the actor output (## Runbook section); not yet critic-reviewed. -->

# ArtaCast §9.2 and §9.3: alert email path and host badge/admin buttons live checks

> Actor: Neon A · Task: https://gemini.google.com/u/1/app/7778c21fb4410612
> Status: DRAFT, pending critic review. Based on main 7bc22b5 (plugin 1.25.72).

## Runbook

**Scope:** Live verification of Handoff §9.2 (`CastRelay::alert` → `Mailer::send('cast_relay_alert', …)`) and §9.3 (meeting-room host badge UI + `wp-admin → AQ Security → ArtaCast Live` buttons).

**Safety boundary (read before starting):**

* **Browser-only vs. VM-operator split:** Step 2 (`Send me a test`) and Steps 3–7 (§9.3 buttons and `off` / `checking` / `ready` badges) can be executed by a browser operator alone. **Inducing a real failing pre-show check (§9.2, Steps 8–10) cannot be done safely by a browser operator alone** because modifying `CAST_LIVE_RELAY_SECRET` in the WordPress Vault mutates shared site configuration and risks exposing secrets. If no VM operator with Azure CLI access is available, **stop after Step 7 and Step 11 (cleanup)** — rely on Step 2 (`Send me a test`) for live mail delivery plus `wp-content/plugins/aquest/tools/test-cast-relay-alert.php` for the full failure→restart→alert state machine.
* **Hard rules:** Never print `relay.env`, `CAST_LIVE_RELAY_SECRET`, `CAST_RELAY_AZ_*`, cookies, nonces, relay tickets, stream keys, or RTMPS URLs. Never make any test broadcast **public** (always **unlisted**; never change channel-wide privacy defaults). Never stop or deallocate the relay VM while any episode is live or within T-35 of a real booked episode. Use `az vm run-command invoke` (SSH times out).

---

1. **Preflight safety check — Browser operator & VM operator**
* **Action (Browser):**
1. Check `[https://artaquest.com/wp-json/aq/v1/version](https://artaquest.com/wp-json/aq/v1/version)`.
2. Open `wp-admin → AQ Security → ArtaCast Live` (`/wp-admin/admin.php?page=aq-cast-live#relay`).
3. Save the page HTML locally and run the read-only reporter:
`node tools/artacast-e2e/relay-report.mjs --admin-html admin-preflight.html --step "Step 1 Preflight" --expect-state off`


* **Action (VM operator):**
Run `/home/box/azcli/bin/az account show` and `/home/box/azcli/bin/az vm get-instance-view -g rg-artacast-relay -n artacast-relay --query "instanceView.statuses[?starts_with(code,'PowerState/')].displayStatus" -o tsv`.
* **Expected state:**
* Version API returns plugin `1.25.72`.
* Admin page shows VM `rg-artacast-relay / artacast-relay — deallocated`, `On windows (next 48 h): none booked` (or no real episode within the next 2+ hours), badge `#475467` `Relay off — it starts by itself 35 minutes before the booked time`, and all 4 buttons (`Start relay now`, `Run checks now`, `Stop relay`, `Evaluate schedule`).
* Azure CLI returns `VM deallocated`.
* Reporter exits `0` with `[PASS] preflight_safe_window` and `[PASS] admin_buttons_present`.


* **PASS/FAIL:** **PASS** only if VM is `deallocated`, nobody is live, and no real episode is booked within T-35 (recommended ≥ 2 h clear). **FAIL / ABORT** if any real booking is upcoming or VM is live.


2. **§9.2 Part A (Safe live mail check): wp-admin "Send me a test" — Browser operator**
* **Action:** Open `wp-admin → AQ Security → Emails`, locate template `cast_relay_alert` (*ArtaCast — the live relay is not ready before an episode*), and click **Send me a test** (sends to the signed-in operator's real mailbox; do not use an `example.org` address because `Mailer` suppresses reserved domains).
* **Expected state:**
* Real email arrives in the operator's mailbox from `ArtaQuest <support@artaquest.org>`.
* Subject is `⚠️ [ArtaCast] The ArtaCast live relay is not ready`.
* Body renders the sample failure text (`Encode self-test (1080p30 → local RTMP): 201/240 frames · the encode fell behind real time`), includes the CTA button **Open ArtaCast Live** pointing to `[https://artaquest.com/wp-admin/admin.php?page=aq-cast-live#relay](https://artaquest.com/wp-admin/admin.php?page=aq-cast-live#relay)`, ends with `— ArtaCast relay scheduler on [https://artaquest.com](https://artaquest.com)`, has zero unfilled `{{...}}` placeholders, and contains no secrets.


* **PASS/FAIL:** **PASS** if delivered, properly formatted in the mail client, and CTA link resolves to `#relay`. **FAIL** if bounced, missing `From: ArtaQuest <support@artaquest.org>`, broken HTML/CTA, or unfilled placeholders.


3. **Create an UNLISTED test episode outside any real window — Browser operator**
* **Action:**
1. Using a test member account, submit an ArtaCast application at `/artacast/` (clearly titled e.g. `INTERNAL TEST — DO NOT PUBLISH`).
2. As the test host (using a real non-`example.org` mailbox, e.g. a dedicated test host or `arash@artaquest.org`), confirm the request in the `/artacast/` inbox (`Cast::confirm`).
3. As the guest, book a slot **2 hours from now** (outside T-35 so the VM stays `off` initially). Confirm the broadcast privacy is **unlisted** (never public; do not touch the channel default).
4. Open the meeting room `/meet/<meet_id>` as the host and capture the network response of `castLiveState(requestId)` (`CastLive::host_state`) in DevTools (save JSON without copying cookies/auth headers).


* **Expected state:**
* Episode DB row has `yt_state` indicating broadcast/stream ready (e.g. `ready` / created) and `yt_note` with no error; YouTube Studio confirms the created broadcast privacy is **Unlisted**.
* `CastLive::host_state` JSON returns `ok: true`, `connected: true`, `relay_ready: true`, `live.privacy: "unlisted"`, and `relay_check: { state: "off", label: "Relay off — it starts by itself 35 minutes before the booked time" }`.
* Meeting room `LivePanel` displays the neutral pill (`bg-line/60 text-ink-2`) with that exact `Relay off` label.


* **PASS/FAIL:** **PASS** if broadcast is **unlisted**, `yt_state`/`yt_note` are healthy, and `relay-report.mjs --admin-html ... --host-json ... --expect-state off` exits `0`. **FAIL / ABORT** if `privacy` is `public` (immediately set to unlisted or delete broadcast).


4. **§9.3 Admin button guards while VM is deallocated (`Run checks now`, `Evaluate schedule`) — Browser operator**
* **Action:**
1. On `wp-admin → AQ Security → ArtaCast Live#relay`, click **Run checks now** (`do=test`).
2. Wait ≥ 45 s (`MIN_GAP_S`), then click **Evaluate schedule** (`do=tick`).


* **Expected state:**
* **Run checks now** redirects to `#relay` with `aq_msg`: `The VM is deallocated — start it first.` (no checks run, VM stays `deallocated`).
* **Evaluate schedule** redirects to `#relay` with `aq_msg`: `Schedule evaluated: none.` (or `wait.`), and `Last decision` updates with the current Istanbul timestamp.


* **PASS/FAIL:** **PASS** if both messages match and VM remains `deallocated`. **FAIL** if either errors or starts the VM prematurely.


5. **§9.3 `Start relay now` and `checking` ("Relay starting") badge — Browser operator**
* **Action:**
1. Click **Start relay now** (`do=start`) on `aq-cast-live#relay`.
2. Within 15 seconds, inspect both the admin page and the host meeting room `/meet/<meet_id>` (which polls `castLiveState` every 10 s).
3. Run `node tools/artacast-e2e/relay-report.mjs --admin-html admin-starting.html --host-json host-starting.json --step "Step 5 Starting" --expect-state checking`.


* **Expected state:**
* Admin redirect `aq_msg`: `Start requested (start).`
* Admin table shows `VM: rg-artacast-relay / artacast-relay — starting`, `Started by hand: kept up until <now + 2 h>`, and `Recent events` includes `Started by hand (kept up for 2 hours).` and `Starting the VM — ...`.
* Admin badge (`#b54708`) and meeting room pill (`bg-line/60 text-ink-2`) both display `Relay starting — checks run before the show`.
* `CastLive::host_state` returns `relay_check.state: "checking"`.


* **PASS/FAIL:** **PASS** if reporter exits `0` with `admin_vs_host_badge_match: PASS` and `expected_badge_state: PASS`. **FAIL** if badge stays `off` or `unknown`.


6. **§9.3 `Run checks now` and green `ready` ("Relay ready ✓") badge — Browser operator**
* **Action:**
1. Wait ~90–120 s for the VM to boot (`WARM_S = 60s`) and reach `running`.
2. Click **Run checks now** (`do=test`) on `aq-cast-live#relay`.
3. Wait up to 15 s for the meeting room `/meet/<meet_id>` to poll, then capture admin HTML + `host_state` JSON and run:
`node tools/artacast-e2e/relay-report.mjs --admin-html admin-ready.html --host-json host-ready.json --step "Step 6 Ready" --expect-state ready`


* **Expected state:**
* Admin redirect `aq_msg`: `All checks passed.`
* Checks table shows all 4 rows with `✅`:
1. `Health (/healthz 200, streams 0, max 1)` → `HTTP 200 · streams 0 · max 1`
2. `TLS certificate` → `verified · valid until <date> (> 7 days)`
3. `Secret (wss handshake with a signed ticket)` → `the relay opened our ticket and refused its test ingest, as it should`
4. `Encode self-test (1080p30 → local RTMP)` → `240/240 frames · encoded 8s of video in <8s · ...`


* `Recent events` logs `Checks (by hand): pass — all 4 passed`.
* Admin badge (`#067647`) and meeting room green pill (`bg-emerald-600/10 text-emerald-700`) both show `Relay ready ✓ — checked just now` (or `N min ago`).
* `CastLive::host_state` returns `relay_check.state: "ready"`.


* **PASS/FAIL:** **PASS** if all 4 checks are `✅`, green pill renders in meeting room, and reporter exits `0`. **FAIL** if any check shows `❌` or badge fails to turn green.


7. **§9.2 Part B — Move test episode into the active pre-show window — Browser operator**
* *(Skip Steps 7–9 and go straight to Step 10 if no VM operator is present.)*
* **Action:** Reschedule the test episode so its start time is **30 minutes from now** (putting `now` inside `[start - 35 min, end + 30 min]`). Reload `aq-cast-live#relay`.
* **Expected state:**
* `On windows (next 48 h)` displays the test episode's window spanning `now`.
* Episode remains **unlisted** (`yt_state` healthy).


* **PASS/FAIL:** **PASS** if the active window includes `now` and no real episodes appear in `On windows (next 48 h)`. **FAIL** if window is missing.


8. **§9.2 Part B — Induce a clean, reversible relay failure without touching secrets — VM operator**
* **Exact failure induced:** Disable auto-restart on **only** the `relay` container and stop it, leaving Caddy running. Why: `docker-compose.yml` sets `restart: always`, so a plain `docker stop` would come back up on `CastRelay`'s automatic VM restart and never reach the alert branch; updating only the container restart policy avoids touching `relay.env` or any WordPress Vault secret, and keeping Caddy up makes `/healthz` return `HTTP 502` immediately.
* **Action (VM operator):** Via Azure CLI (`az vm run-command invoke`, never SSH):
```bash
/home/box/azcli/bin/az vm run-command invoke \
  -g rg-artacast-relay -n artacast-relay \
  --command-id RunShellScript \
  --scripts '
    set -euo pipefail
    systemctl list-unit-files | grep -i artacast || true
    CID=$(docker compose -f /opt/artacast-relay/docker-compose.yml ps -q relay)
    test -n "$CID"
    docker update --restart=no "$CID"
    docker stop "$CID"
    docker ps --format "table {{.Names}}\t{{.Status}}"
  '

```


*(If a systemd unit exists that runs `docker compose up -d` on boot, stop/mask is not needed only if absent; if present, abort this step rather than modifying systemd.)*
* **Expected state:**
* `relay` container is stopped; Caddy remains `Up`.
* `curl -sS -o /dev/null -w '%{http_code}\n' [https://artacast-live.spaincentral.cloudapp.azure.com/healthz](https://artacast-live.spaincentral.cloudapp.azure.com/healthz)` returns `502`.
* `relay.env` is never read or printed.


* **PASS/FAIL:** **PASS** if `/healthz` returns `502` and `relay` is stopped. **FAIL** if `/healthz` still returns `200` or if a boot systemd unit would conflict.


9. **§9.2 Part B & §9.3 — Observe `checking` (warming) → 1 automatic restart → `failed` (red badge) → 1 alert email — Browser operator**
* **Action:**
1. Let the 5-minute Azure Logic App ticker run (or click **Evaluate schedule** spaced ≥ 60 s apart) through the sequence:
* Initial failing check (if `< 300 s` since boot, `test.state` is `warming`; once `≥ 300 s` since boot, `test.state` becomes `fail`).
* Next tick after `fail`: `CastRelay` triggers **one** automatic VM `restart` (`restarts = 1`, `boot_at` resets).
* After the VM boots again: during `< 300 s` (`SETTLE_S`), observe the `checking` badge (`Relay checking again — the last check did not pass yet`, `#b54708`).
* Once `≥ 300 s` after the restart boot, let one more tick run `test` (`fail`) and the following tick run `alert`.


2. Capture admin HTML + meeting room `host_state` JSON and run:
`node tools/artacast-e2e/relay-report.mjs --admin-html admin-failed.html --host-json host-failed.json --step "Step 9 Failed" --expect-state failed`
3. Check both `arash@artaquest.org` and the test episode host's mailbox.
4. Wait through one more 5-minute tick to verify no second restart and no second alert email are sent.


* **Expected state:**
* `Recent events` shows: failing check → **exactly one** `Restarting the VM — ...` → failing check after restart → `Relay NOT ready after a restart — emailed <recipients>.`
* Admin badge (`#b42318`) and meeting room red pill (`bg-red-600/10 text-red-700`) both show `Relay not ready ✗ — Health (/healthz 200, streams 0, max 1): HTTP 502...`.
* `CastLive::host_state` returns `relay_check.state: "failed"`.
* **Exactly one** email arrives at `arash@artaquest.org` and the test host (one total if they are the same address, case-insensitive de-dup), from `ArtaQuest <support@artaquest.org>`, subject `⚠️ [ArtaCast] The ArtaCast live relay is not ready`, containing `#<request_id>`, Istanbul start time, `/meet/<meet_id>`, the `HTTP 502` failure summary, CTA link to `aq-cast-live#relay`, and zero secrets.
* Subsequent 5-minute tick re-tests (`RETEST_S = 300`) without a second restart or second email.


* **PASS/FAIL:** **PASS** if reporter exits `0`, red badge renders in both admin and meeting room, restart count is `1`, and email count is `1` per unique recipient. **FAIL** if 0 or >1 emails are sent, >1 restart occurs, or any secret appears in the email/log.


10. **Revert the induced failure and verify recovery to `ready` — VM operator & Browser operator**
* **Action (VM operator):** Restore the compose service (which also restores `restart: always`):
```bash
/home/box/azcli/bin/az vm run-command invoke \
  -g rg-artacast-relay -n artacast-relay \
  --command-id RunShellScript \
  --scripts '
    set -euo pipefail
    cd /opt/artacast-relay
    docker compose up -d --force-recreate relay
    docker inspect -f "{{.Name}} restart={{.HostConfig.RestartPolicy.Name}} status={{.State.Status}}" $(docker compose ps -q relay)
  '

```


Then verify `curl -fsS [https://artacast-live.spaincentral.cloudapp.azure.com/healthz](https://artacast-live.spaincentral.cloudapp.azure.com/healthz)`.
* **Action (Browser operator):** On `aq-cast-live#relay`, click **Run checks now** (`do=test`) (or wait for the next 5-minute retest tick), then confirm the meeting room badge recovers to green.
* **Expected state:**
* `docker inspect` shows `restart=always status=running`.
* `/healthz` returns `{"ok":true,"streams":0,"max":1}`.
* Admin page shows `All checks passed.` with all 4 `✅` rows, and both admin and meeting-room badges return to green `Relay ready ✓`.


* **PASS/FAIL:** **PASS** if `restart=always` is restored, `/healthz` is `200`, and both badges return to `ready`. **FAIL** if any check still fails (do not proceed until resolved).


11. **§9.3 `Stop relay` button and suppressed `off` badge — Browser operator**
* **Action:** While the test episode window is still active (and `/healthz` reports `streams: 0`), click **Stop relay** (`do=stop`) on `aq-cast-live#relay` and accept the browser confirmation (`Deallocate the relay VM now?`). Wait for deallocation to finish (~60–90 s), then click **Evaluate schedule** (`do=tick`) and check the meeting room `/meet/<meet_id>`.
* **Expected state:**
* Admin redirect `aq_msg`: `Deallocating the relay VM.`
* `Recent events` logs `Stopped by hand (deallocating) — it stays off for the rest of this episode window.`
* Admin table shows `Stopped by hand: stays off until <window end>` and `VM: ... — deallocated`.
* Admin badge (`#475467`) and meeting room pill both show `Relay off — stopped by hand for this episode window`.
* `CastLive::host_state` returns `relay_check.state: "off"`.


* **PASS/FAIL:** **PASS** if VM deallocates, stays off on `Evaluate schedule`, and both badges show the hand-stopped `off` label. **FAIL** if VM restarts inside the suppressed window or fails to deallocate.


12. **Cleanup (mandatory) — VM operator & Browser operator**
* **Action (VM operator):** Confirm the VM is deallocated; deallocate immediately if not:
```bash
/home/box/azcli/bin/az vm get-instance-view -g rg-artacast-relay -n artacast-relay \
  --query "instanceView.statuses[?starts_with(code,'PowerState/')].displayStatus" -o tsv
# If not "VM deallocated" and no real episode is live/within T-35:
/home/box/azcli/bin/az vm deallocate -g rg-artacast-relay -n artacast-relay

```


* **Action (Browser operator):**
1. Delete the test episode / meeting row in WordPress admin so it no longer appears in `aq_meets` or `On windows (next 48 h)`.
2. Open YouTube Studio and delete the **unlisted** test broadcast created in Step 3.
3. On `aq-cast-live#relay`, click **Evaluate schedule** (`do=tick`), save the final HTML, and run:
`node tools/artacast-e2e/relay-report.mjs --admin-html admin-cleanup.html --step "Step 12 Cleanup" --expect-state off`


* **Expected state:**
* Azure CLI reports `VM deallocated`.
* `On windows (next 48 h)` shows `none booked` (or only real future bookings).
* Test episode row and unlisted YouTube broadcast are deleted.
* Final reporter run exits `0` with `[PASS] preflight_safe_window`.


* **PASS/FAIL:** **PASS** only when VM is `VM deallocated`, test episode is deleted, and unlisted test broadcast is deleted. **FAIL** if the VM is still `VM running` or `VM stopped` (billing!).
