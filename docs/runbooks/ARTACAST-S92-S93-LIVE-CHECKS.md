<!-- Actor: Neon A. Task: https://gemini.google.com/u/1/app/7778c21fb4410612 -->

# ArtaCast §9.2 and §9.3: alert email path and host badge/admin buttons live checks

> Actor: Neon A · Task: https://gemini.google.com/u/1/app/7778c21fb4410612
> Based on main 7bc22b5 (plugin 1.25.72 or newer).

## Runbook

**Scope:** Live verification of Handoff §9.2 (`CastRelay::alert` → `Mailer::send('cast_relay_alert', …)`) and §9.3 (meeting-room host badge UI + `wp-admin → AQ Security → ArtaCast Live` buttons).

**Safety boundary (read before starting):**

* **Browser-only vs. VM-operator split:** Step 2 (`Send me a test`) and Steps 3–6 (§9.3 buttons and `off` / `checking` / `ready` badges), followed by Step 11 (`Stop relay`) and Step 12 (cleanup), can be executed by a browser operator alone. **Inducing a real failing pre-show check (§9.2, Steps 7–10) cannot be done safely by a browser operator alone** because modifying `CAST_LIVE_RELAY_SECRET` in the WordPress Vault mutates shared site configuration and risks exposing secrets. If no VM operator with Azure CLI access is available, **after Step 6 skip Steps 7–10, run Step 11 (`Stop relay`) to deallocate the VM, then run Step 12 (cleanup)** — rely on Step 2 (`Send me a test`) for live mail delivery plus `wp-content/plugins/aquest/tools/test-cast-relay-alert.php` for the full failure→restart→alert state machine.
* **Capture hygiene:** Saved `wp-admin` HTML (`admin-*.html`) contains live `_wpnonce`, REST, and heartbeat nonces. Save all `admin-*.html` and `host-*.json` captures **only** in a private temporary directory outside the git working tree (`CAP_DIR=$(mktemp -d) && chmod 700 "$CAP_DIR"`), never inside the repository, and delete `"$CAP_DIR"` in Step 12.
* **Hard rules:** Never print `relay.env`, `CAST_LIVE_RELAY_SECRET`, `CAST_RELAY_AZ_*`, cookies, nonces, relay tickets, stream keys, or RTMPS URLs. Never make any test broadcast **public** (always **unlisted**; never change channel-wide privacy defaults). Never stop or deallocate the relay VM while any episode is live or within T-35 of a real booked episode. Use `az vm run-command invoke` (SSH times out).

---

1. **Preflight safety check — Browser operator & VM operator**
* **Action (Browser):**
1. Create a private temporary capture directory outside the repository:
`CAP_DIR=$(mktemp -d) && chmod 700 "$CAP_DIR"`
2. Check `https://artaquest.com/wp-json/aq/v1/version`.
3. Open `wp-admin → AQ Security → ArtaCast Live` (`/wp-admin/admin.php?page=aq-cast-live#relay`).
4. Save the page HTML to `"$CAP_DIR/admin-preflight.html"` and run the read-only reporter with `--preflight`:
`node tools/artacast-e2e/relay-report.mjs --admin-html "$CAP_DIR/admin-preflight.html" --step "Step 1 Preflight" --expect-state off --preflight`


* **Action (VM operator):**
Run `/home/box/azcli/bin/az account show` and `/home/box/azcli/bin/az vm get-instance-view -g rg-artacast-relay -n artacast-relay --query "instanceView.statuses[?starts_with(code,'PowerState/')].displayStatus" -o tsv`.
* **Expected state:**
* Version API returns plugin `1.25.72` or newer.
* Admin page shows VM `rg-artacast-relay / artacast-relay — deallocated`, `On windows (next 48 h): none booked` (or no real episode within the next 2+ hours), badge `#475467` `Relay off — it starts by itself 35 minutes before the booked time`, and all 4 buttons (`Start relay now`, `Run checks now`, `Stop relay`, `Evaluate schedule`).
* Azure CLI returns `VM deallocated`.
* Reporter exits `0` with `[PASS] preflight_safe_window` and `[PASS] admin_buttons_present`.


* **PASS/FAIL:** **PASS** only if VM is `deallocated`, nobody is live, no real episode is booked within T-35 (recommended ≥ 2 h clear), and `--preflight` exits `0`. **FAIL / ABORT** if any real booking is upcoming or VM is live.


2. **§9.2 Part A (Safe live mail check): wp-admin "Send me a test" — Browser operator**
* **Action:** Open `wp-admin → AQ Security → Emails`, locate template `cast_relay_alert` (*ArtaCast — the live relay is not ready before an episode*), and click **Send me a test** (sends to the signed-in operator's real mailbox; do not use an `example.org` address because `Mailer` suppresses reserved domains).
* **Expected state:**
* Real email arrives in the operator's mailbox from `ArtaQuest <support@artaquest.org>`.
* Subject is `⚠️ [ArtaCast] The ArtaCast live relay is not ready`.
* Body renders the sample failure text (`Encode self-test (1080p30 → local RTMP): 201/240 frames · the encode fell behind real time`), includes the CTA button **Open ArtaCast Live** pointing to `https://artaquest.com/wp-admin/admin.php?page=aq-cast-live#relay`, ends with `— ArtaCast relay scheduler on https://artaquest.com`, has zero unfilled `{{...}}` placeholders, and contains no secrets.


* **PASS/FAIL:** **PASS** if delivered, properly formatted in the mail client, and CTA link resolves to `#relay`. **FAIL** if bounced, missing `From: ArtaQuest <support@artaquest.org>`, broken HTML/CTA, or unfilled placeholders.


3. **Create an UNLISTED test episode outside any real window — Browser operator**
* **Action:**
1. Using a test member account, submit an ArtaCast application at `/artacast/` (clearly titled e.g. `INTERNAL TEST — DO NOT PUBLISH`).
2. As the test host (using a real non-`example.org` mailbox, e.g. a dedicated test host or `arash@artaquest.org`), confirm the request in the `/artacast/` inbox (`Cast::confirm`).
3. As the guest, book a slot:
* **Full VM-operator path (running Steps 7–10):** book **T+65–70 min** from now — the earliest practical slot above the 60-minute minimum lead (`Booking::SHOW_MIN_LEAD_S = 3600`), while still outside `CastRelay::LEAD_S = 2100` (35 min) during Steps 3–6 so the VM stays `off` initially and enters the active window naturally in Step 7.
* **Browser-only path (skipping Steps 7–10):** book **~2 hours from now** so the episode stays outside T-35 through Step 11.
Confirm the broadcast privacy is **unlisted** (never public; do not touch the channel default).
4. Open the meeting room `/meet/<meet_id>` as the host and capture the network response of `castLiveState(requestId)` (`CastLive::host_state`) in DevTools to `"$CAP_DIR/host-off.json"` (save JSON body only, without copying cookies/auth headers), and save `aq-cast-live#relay` HTML to `"$CAP_DIR/admin-off.html"`.


* **Expected state:**
* Episode DB row has `yt_state` indicating broadcast/stream ready (e.g. `ready` / created) and `yt_note` with no error; YouTube Studio confirms the created broadcast privacy is **Unlisted**.
* `CastLive::host_state` JSON returns `ok: true`, `connected: true`, `relay_ready: true`, `live.privacy: "unlisted"`, and `relay_check: { state: "off", label: "Relay off — it starts by itself 35 minutes before the booked time" }`.
* Meeting room `LivePanel` displays the neutral pill (`bg-line/60 text-ink-2`) with that exact `Relay off` label.


* **PASS/FAIL:** **PASS** if broadcast is **unlisted**, `yt_state`/`yt_note` are healthy, and `node tools/artacast-e2e/relay-report.mjs --admin-html "$CAP_DIR/admin-off.html" --host-json "$CAP_DIR/host-off.json" --step "Step 3 Off" --expect-state off` exits `0`. **FAIL / ABORT** if `privacy` is `public` (immediately set to unlisted or withdraw the test request).


4. **§9.3 Admin button guards while VM is deallocated (`Run checks now`, `Evaluate schedule`) — Browser operator**
* **Action:**
1. On `wp-admin → AQ Security → ArtaCast Live#relay`, click **Run checks now** (`do=test`).
2. Wait ≥ 45 s (`CastRelay::MIN_GAP_S = 45`), then click **Evaluate schedule** (`do=tick`).


* **Expected state:**
* **Run checks now** redirects to `#relay` with `aq_msg`: `The VM is deallocated — start it first.` (no checks run, VM stays `deallocated`).
* **Evaluate schedule** redirects to `#relay` with `aq_msg`: `Schedule evaluated: none.` (or `wait.`), and `Last decision` updates with the current Istanbul timestamp.


* **PASS/FAIL:** **PASS** if both messages match and VM remains `deallocated`. **FAIL** if either errors or starts the VM prematurely.


5. **§9.3 `Start relay now` and `checking` ("Relay starting") badge — Browser operator**
* **Action:**
1. Click **Start relay now** (`do=start`) on `aq-cast-live#relay`.
2. Within 15 seconds, inspect both the admin page and the host meeting room `/meet/<meet_id>` (which polls `castLiveState` every 10 s) and save captures to `"$CAP_DIR/admin-starting.html"` and `"$CAP_DIR/host-starting.json"`.
3. Run `node tools/artacast-e2e/relay-report.mjs --admin-html "$CAP_DIR/admin-starting.html" --host-json "$CAP_DIR/host-starting.json" --step "Step 5 Starting" --expect-state checking`.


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
3. Wait up to 15 s for the meeting room `/meet/<meet_id>` to poll, then save captures to `"$CAP_DIR/admin-ready.html"` and `"$CAP_DIR/host-ready.json"` and run:
`node tools/artacast-e2e/relay-report.mjs --admin-html "$CAP_DIR/admin-ready.html" --host-json "$CAP_DIR/host-ready.json" --step "Step 6 Ready" --expect-state ready`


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


7. **§9.2 Part B — Enter the active pre-show window — Browser operator**
* *(If no VM operator is present, skip Steps 7–10 and go straight to Step 11 (`Stop relay`), then Step 12 (cleanup).)*
* **Action:** Do **not** try to reschedule the episode inside 60 minutes (`Booking::SHOW_MIN_LEAD_S = 3600` enforces a 60-minute minimum lead on both bookings and moves). Instead, wait until `now` reaches **T-35 min** (`CastRelay::LEAD_S = 2100` s before the T+65–70 min slot booked in Step 3) so the episode enters `[start - 35 min, end + 30 min]` naturally. Reload `aq-cast-live#relay`.
* **Expected state:**
* `On windows (next 48 h)` displays the test episode's window spanning `now`.
* Episode remains **unlisted** (`yt_state` healthy).


* **PASS/FAIL:** **PASS** if the active window includes `now` and no real episodes appear in `On windows (next 48 h)`. **FAIL** if window is missing.


8. **§9.2 Part B — Induce a clean, reversible relay failure without touching secrets — VM operator**
* **Exact failure induced:** Disable auto-restart on **only** the `relay` container and stop it, leaving Caddy running. Why: `docker-compose.yml` sets `restart: always`, so a plain `docker stop` would come back up on `CastRelay`'s automatic VM restart and never reach the alert branch; updating only the container restart policy avoids touching `relay.env` or any WordPress Vault secret, and keeping Caddy up makes `/healthz` return `HTTP 502` immediately.
* **Rollback / abort rule:** Once `docker update --restart=no` has run, **never deallocate the VM until Step 10 has restored `restart=always` and verified `status=running`** — otherwise the next real episode will boot with `relay` stopped. If you abort during Step 8 or Step 9, jump straight to Step 10 before Step 11/12.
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
* `curl -sS -o /dev/null -w '%{http_code}\n' https://artacast-live.spaincentral.cloudapp.azure.com/healthz` returns `502`.
* `relay.env` is never read or printed.


* **PASS/FAIL:** **PASS** if `/healthz` returns `502` and `relay` is stopped. **FAIL** if `/healthz` still returns `200` or if a boot systemd unit would conflict.


9. **§9.2 Part B & §9.3 — Observe `checking` (warming) → 1 automatic restart → `failed` (red badge) → 1 alert email — Browser operator**
* **State-machine note (`CastRelay::plan`):** `hold_until` from Step 5 keeps `$need = ($span && !$quiet) || $hold` true, so the 1-restart → 1-alert branch still applies. However, after Step 6's `pass`, `plan()` returns `none` (`ready`) until `RECHECK_S = 600 s` (10 min) have elapsed (when `recheck` marks `stale`, and the next tick runs `test`). To avoid waiting 10 min for `RECHECK_S`, click **Run checks now** (`do=test`) once right after Step 8 to record the failing check immediately.
* **Action:**
1. Trigger the first failing check after Step 8 by clicking **Run checks now** (`do=test`) once (or wait ≥ 10 min for `RECHECK_S = 600 s` to run `recheck` → `stale` → `test`). Because the VM booted in Step 5 (`≥ 300 s` / `SETTLE_S` ago), this check records `test.state = 'fail'`.
2. Let the 5-minute Azure Logic App ticker run (or click **Evaluate schedule** spaced `≥ 45 s` apart, `CastRelay::MIN_GAP_S = 45`) through the remaining sequence:
* Next tick after `fail`: `CastRelay` triggers **one** automatic VM `restart` (`restarts = 1`, `boot_at` resets).
* After the VM boots again: after `WARM_S = 60 s` and while `< 300 s` (`SETTLE_S`), a failing check records `test.state = 'warming'` (re-tested every `60 s`) and displays the `checking` badge (`Relay checking again — the last check did not pass yet`, `#b54708`).
* Once `≥ 300 s` (`SETTLE_S`) after the restart boot, let one more tick run `test` (`fail`) and the following tick run `alert`.


3. Save captures to `"$CAP_DIR/admin-failed.html"` and `"$CAP_DIR/host-failed.json"` and run:
`node tools/artacast-e2e/relay-report.mjs --admin-html "$CAP_DIR/admin-failed.html" --host-json "$CAP_DIR/host-failed.json" --step "Step 9 Failed" --expect-state failed`
4. Check both `arash@artaquest.org` and the test episode host's mailbox.
5. Wait through one more 5-minute tick to verify no second restart and no second alert email are sent.


* **Expected state:**
* `Recent events` shows: failing check → **exactly one** `Restarting the VM — ...` → failing check after restart → `Relay NOT ready after a restart — emailed <recipients>.`
* Admin badge (`#b42318`) and meeting room red pill (`bg-red-600/10 text-red-700`) both show `Relay not ready ✗ — ...` including the `HTTP 502` health failure (plus any other failing checks reported by `run_checks()`).
* `CastLive::host_state` returns `relay_check.state: "failed"`.
* **Exactly one** email arrives at `arash@artaquest.org` and the test host (one total if they are the same address, case-insensitive de-dup), from `ArtaQuest <support@artaquest.org>`, subject `⚠️ [ArtaCast] The ArtaCast live relay is not ready`, containing `#<request_id>`, Istanbul start time, `/meet/<meet_id>`, the `HTTP 502` failure summary, CTA link to `aq-cast-live#relay`, and zero secrets.
* Subsequent 5-minute tick re-tests (`RETEST_S = 300`) without a second restart or second email.


* **PASS/FAIL:** **PASS** if reporter exits `0`, red badge renders in both admin and meeting room, restart count is `1`, and email count is `1` per unique recipient. **FAIL** if 0 or >1 emails are sent, >1 restart occurs, or any secret appears in the email/log.


10. **Revert the induced failure and verify recovery to `ready` — VM operator & Browser operator**
* **Action (VM operator):** First verify the VM is `VM running` (if it was deallocated, start it before restoring compose so `restart=always` is persisted before any later deallocation), then recreate the `relay` service:
```bash
STATE=$(/home/box/azcli/bin/az vm get-instance-view -g rg-artacast-relay -n artacast-relay \
  --query "instanceView.statuses[?starts_with(code,'PowerState/')].displayStatus" -o tsv)
echo "VM power state: $STATE"
if [ "$STATE" != "VM running" ]; then
  /home/box/azcli/bin/az vm start -g rg-artacast-relay -n artacast-relay
fi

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


Then verify `curl -fsS https://artacast-live.spaincentral.cloudapp.azure.com/healthz`.
* **Action (Browser operator):** On `aq-cast-live#relay`, click **Run checks now** (`do=test`) (or wait for the next 5-minute retest tick), then confirm the meeting room badge recovers to green.
* **Expected state:**
* `docker inspect` shows `restart=always status=running`.
* `/healthz` returns `{"ok":true,"streams":0,"max":1}`.
* Admin page shows `All checks passed.` with all 4 `✅` rows, and both admin and meeting-room badges return to green `Relay ready ✓`.


* **PASS/FAIL:** **PASS** if `restart=always status=running` is verified, `/healthz` is `200`, and both badges return to `ready`. **FAIL** if any check still fails (do not proceed to Step 11/12 deallocation until resolved).


11. **§9.3 `Stop relay` button and `off` badge — Browser operator**
* **Action:** Confirm `/healthz` reports `streams: 0` (and on the full VM-operator path, confirm Step 10 verified `restart=always status=running`). Click **Stop relay** (`do=stop`) on `aq-cast-live#relay` and accept the browser confirmation (`Deallocate the relay VM now?`). Wait for deallocation to finish (~60–90 s), wait ≥ 45 s (`MIN_GAP_S`), click **Evaluate schedule** (`do=tick`), and check the meeting room `/meet/<meet_id>`.
* **Expected state:**
* Admin redirect `aq_msg`: `Deallocating the relay VM.`
* Admin table shows `VM: ... — deallocated`, and `CastLive::host_state` returns `relay_check.state: "off"`.
* **Inside an active episode window (full VM-operator path, after Steps 7–10):**


  * `Recent events` logs `Stopped by hand (deallocating) — it stays off for the rest of this episode window.`
  * Admin table shows `Stopped by hand: stays off until <window end>`.
  * Admin badge (`#475467`) and meeting room pill both show `Relay off — stopped by hand for this episode window`.
* **Outside an active episode window (browser-only path, skipping Steps 7–10):**
  * `Recent events` logs `Stopped by hand (deallocating).` (`suppress_until = 0`; no `Stopped by hand:` row).
  * Admin badge (`#475467`) and meeting room pill both show `Relay off — it starts by itself 35 minutes before the booked time`.
* **PASS/FAIL:** **PASS** if VM deallocates, stays off on `Evaluate schedule`, and both badges match the expected `off` label for the path taken. **FAIL** if VM restarts inside the suppressed window or fails to deallocate.


12. **Cleanup (mandatory) — VM operator & Browser operator**
* **Action (VM operator):** Confirm the VM is deallocated; deallocate immediately if not (only after Step 10 verified `restart=always` if Step 8 was run, and never while a real episode is live or within T-35):
```bash
/home/box/azcli/bin/az vm get-instance-view -g rg-artacast-relay -n artacast-relay \
  --query "instanceView.statuses[?starts_with(code,'PowerState/')].displayStatus" -o tsv
# If not "VM deallocated" and no real episode is live/within T-35:
/home/box/azcli/bin/az vm deallocate -g rg-artacast-relay -n artacast-relay

```


* **Action (Browser operator):**
1. As the **test guest**, open `/artacast/` and withdraw the test request (calls `POST /wp-json/aq/v1/artacast/withdraw`, `Cast::withdraw`). This sets `aq_cast_requests.status = 'cancelled'`, cancels the booked `aq_meets` meeting when permitted, and calls `CastLive::on_cancelled()` to delete the unlisted YouTube broadcast and stream automatically.
2. If `Cast::withdraw` reports that only the host can cancel the booked meeting, sign in as the **test host**, open `/meet/<meet_id>`, and cancel the meeting there so it no longer appears in `aq_meets` or `On windows (next 48 h)`.
3. Open YouTube Studio and verify the **unlisted** test broadcast created in Step 3 is gone (delete it by hand only if `CastLive::on_cancelled()` could not delete it).
4. On `aq-cast-live#relay`, click **Evaluate schedule** (`do=tick`), save the final HTML to `"$CAP_DIR/admin-cleanup.html"`, and run:
`node tools/artacast-e2e/relay-report.mjs --admin-html "$CAP_DIR/admin-cleanup.html" --step "Step 12 Cleanup" --expect-state off --preflight`
5. Delete all saved captures (`admin-*.html`, `host-*.json`, and any unredacted files) containing live nonces:
`rm -rf "$CAP_DIR"`


* **Expected state:**
* Azure CLI reports `VM deallocated`.
* `On windows (next 48 h)` shows `none booked` (or only real future bookings).
* Test request is withdrawn (`cancelled`), test meeting is cancelled, and the unlisted YouTube broadcast is gone.
* Final `--preflight` reporter run exits `0` with `[PASS] preflight_safe_window`.
* `"$CAP_DIR"` is completely removed (`test ! -e "$CAP_DIR"`).


* **PASS/FAIL:** **PASS** only when VM is `VM deallocated`, test episode and unlisted YouTube broadcast are removed, `--preflight` exits `0`, and `"$CAP_DIR"` is deleted. **FAIL** if the VM is still `VM running` or `VM stopped` (billing!), or if any saved `admin-*.html` / `host-*.json` captures remain on disk.
