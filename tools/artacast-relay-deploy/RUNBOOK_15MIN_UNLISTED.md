# Artacast Relay — 15-Minute Unlisted E2E Runbook

Operational runbook for running and triaging a 15-minute unlisted live broadcast end-to-end on the Azure `artacast-relay` VM.

> **Safety & Hygiene:** Never print, log, or paste secret values (API keys, stream keys, OAuth tokens, or `ARTACAST_*` tokens) into tickets, chats, or shell history. Run all commands from the repository root with no ad-hoc external network probes outside the harness.

---

## 1. Execution Sequence on `artacast-relay`

### Step 1: Pre-Run Host Gate (`pre_run_check.sh`)

Run the pre-run readiness gate before starting the automated 15-minute run. It checks required host binaries (`ffmpeg`, `ffprobe`, `curl`, `python3`), validates environment files and systemd units via `validate_deploy_env.py`, verifies free disk space on `RECORDING_DIR`, and confirms `artacast-stream.service` is active.

```bash
cd /opt/artacast
set -a
source /etc/artacast/runtime.env
source /etc/artacast/youtube.env
source /etc/artacast/ai-keys.env
if [[ -f /etc/artacast/e2e.env ]]; then
  source /etc/artacast/e2e.env
fi
set +a

./tools/artacast-relay-deploy/pre_run_check.sh

```

Useful overrides for controlled environments:

* `PRE_RUN_SKIP_PERM_CHECK=1` — forward `--skip-perm-check` to `validate_deploy_env.py`.


* `PRE_RUN_SKIP_SYSTEMCTL=1` — skip `systemctl is-active` check in non-systemd or offline test environments.


* `MIN_FREE_MB=2048` — minimum free megabytes required on `RECORDING_DIR`.



### Step 2: Automated 15-Minute Unlisted Run (`run_e2e_automated.sh`)

Once `pre_run_check.sh` exits `0` (`PASS [pre_run_check]`), execute the automated 15-minute unlisted run:

```bash
./tools/artacast-e2e/run_e2e_automated.sh

```

During execution, the runner provisions the unlisted broadcast, runs the live show/harness, executes `media_checks.py`, and invokes `summarize_10_checks.py` to generate `10-check-summary.json` inside `<run_dir>`.

### Step 3: Post-Run Artifact Inspection

Locate the generated `<run_dir>` (or target a specific run directory) and inspect the three core summary artifacts:

```bash
RUN_DIR="$(ls -1dt /var/lib/artacast/e2e-runs/* 2>/dev/null | head -n 1)"
echo "Inspecting: ${RUN_DIR}"

cat "${RUN_DIR}/10-check-summary.json"
cat "${RUN_DIR}/media-checks.json"
cat "${RUN_DIR}/keypool_status.json"

```

What to verify in each file:

* `10-check-summary.json`: `passed` (`true`/`false`), `passed_count` (`10`/`10` on clean pass), `failed_checks`, and per-check `id`, `name`, `pass`, and redacted `reason` across Checks 1–10.


* `media-checks.json`: audio levels/presence (`2_real_audio_both_voices`), captions (`8_captions`), recording integrity/gaps (`9_recording_saved`), and browser sign-in (`10_signup_signin_browser`).


* `keypool_status.json`: healthy Gemini key count (`healthy_keys`) and per-key health state without raw secret values.



---

## 2. Failure Exit-Code Triage

When `run_e2e_automated.sh` exits non-zero, triage by exit code before retrying:

| Exit Code | Stage | Triage Actions |
| --- | --- | --- |
| `2` | Environment / config validation | Inspect missing or malformed required environment variables (`/etc/artacast/runtime.env`, `/etc/artacast/youtube.env`, `/etc/artacast/ai-keys.env`, and optional `/etc/artacast/e2e.env`). Confirm non-empty values and no placeholder tokens (`REPLACE_ME`, `CHANGEME`, `TODO`, etc.) without printing secret values.

 |
| `3` | Preflight / host gate | Re-run `./tools/artacast-relay-deploy/pre_run_check.sh` directly. Check `FAIL [binaries]`, `FAIL [deploy_env]` (including `0600` mode on secret files and required systemd units: `artacast-show.service`, `artacast-stream.service`, `artacast-scheduler.timer`, `artacast-postprod@.service`, `artacast-healthcheck.timer`; when `artacast-audience.service` is present it must `BindsTo`/`PartOf` `artacast-show.service`), `FAIL [disk_space]` on `RECORDING_DIR`, or `FAIL [systemd_service]` for `artacast-stream.service`.

 |
| `4` | Broadcast provisioning | Inspect provisioning logs and `<run_dir>/stream-url.txt` / harness logs for stream creation or unlisted broadcast setup failures. Confirm OAuth/stream configuration and retry only after clearing transient errors.

 |
| `5` | Post-run checks (`HARNESS_RC`, `MEDIA_RC`, or `SUMMARY_RC`) | Inspect `<run_dir>/10-check-summary.json`, `<run_dir>/media-checks.json`, `<run_dir>/keypool_status.json`, and `<run_dir>/e2e-report.json` to pinpoint which check(s) (`1`–`10`) failed and why.

 |

---

## 3. Rollback & Cleanup Commands

If a run aborts mid-flight, leaves stale processes/units, or needs workspace cleanup after inspection:

```bash
# 1. Stop/restart relay & show units cleanly if wedged during a test run
sudo systemctl restart artacast-stream.service
sudo systemctl status artacast-stream.service --no-pager

# 2. Verify no leftover test runner processes remain
pgrep -af "run_e2e_automated.sh|e2e_harness.py|media_checks.py" || echo "No stray E2E processes"

# 3. Clean temporary test/scratch artifacts only after archiving needed <run_dir> reports
# Example: remove a specific scratch run directory after copying summary JSONs
# rm -rf /var/lib/artacast/e2e-runs/<scratch_run_id>

# 4. Re-confirm host readiness before any subsequent run
./tools/artacast-relay-deploy/pre_run_check.sh

```
