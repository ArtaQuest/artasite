#!/usr/bin/env bash
set -euo pipefail

# Automated E2E runner (v5, hardened for 15-min unlisted Artacast runs):
# - Distinct fail-fast exit codes:
#     2 = missing required env vars
#     3 = CastLive 4-route preflight failure
#     4 = YouTube broadcast provisioning failure
#     5 = post-run E2E harness or media_checks.py verification failure
# - Uses canonical /wp-json/aq/v1/artacast/... routes. A manual YouTube stream id or key is refused.
# - Traps EXIT INT TERM to cleanly terminate spawned subprocesses, flush/preserve run artifacts
#   (telemetry JSONL, keypool status JSON, relay/ffmpeg logs, recording path), and restore scheduler
# - Wires tools/rehearsal/media_checks.py into post-run verification
# - Never logs or places secrets in URLs or process argv (uses curl --config - via stdin)

readonly EXIT_MISSING_ENV=2
readonly EXIT_PREFLIGHT_FAIL=3
readonly EXIT_PROVISION_FAIL=4
readonly EXIT_POST_CHECKS_FAIL=5

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"

ENV_FILES=(
  "${E2E_ENV_FILE:-/etc/artacast/e2e.env}"
  "${AI_ENV_FILE:-/etc/artacast/ai-keys.env}"
  "${YT_ENV_FILE:-/etc/artacast/youtube.env}"
  "${RUNTIME_ENV_FILE:-/etc/artacast/runtime.env}"
)

# The env files are sourced WITHOUT set -a: their values stay shell variables, and each child
# process gets only the names on its own allowlist (run_scoped), so the WordPress cookies and the
# relay secret never reach the harness, and the AI/YouTube keys never reach provisioning.
for f in "${ENV_FILES[@]}"; do
  if [[ -f "$f" ]]; then
    # shellcheck disable=SC1090
    source "$f"
  fi
done

BASE_ENV="PATH HOME LANG LC_ALL TMPDIR TZ PYTHONPATH"
PROVISION_ENV="$BASE_ENV ARTAQUEST_BASE AQ_GUEST_COOKIE AQ_GUEST_NONCE AQ_HOST_COOKIE AQ_HOST_NONCE CAST_LIVE_RELAY_SECRET ARTACAST_RTMPS_URL_FILE ARTACAST_EPISODE_FILE E2E_START_LEAD_MIN E2E_MAX_WAIT_S"
FINALIZE_ENV="$BASE_ENV ARTAQUEST_BASE AQ_GUEST_COOKIE AQ_GUEST_NONCE AQ_HOST_COOKIE AQ_HOST_NONCE ARTACAST_EPISODE_FILE"
HARNESS_ENV="$BASE_ENV ARTAQUEST_BASE ARTAQUEST_API_TOKEN ARTACAST_HOST_HANDLE ARTACAST_LIVE_MODEL ARTACAST_REQUEST_ID ARTACAST_KEYPOOL_STATUS ARTACAST_TELEMETRY_JSONL E2E_REPORT_DIR E2E_MAX_ARCHIVED_REPORTS EVENT_BUS_HOST EVENT_BUS_PORT RECORDING_DIR ROOM_ID SUPERVISOR_CMD YOUTUBE_ACCESS_TOKEN YOUTUBE_BROADCAST_ID YOUTUBE_LIVE_CHAT_ID YOUTUBE_LIVE_CLIENT_ID YOUTUBE_LIVE_CLIENT_SECRET YOUTUBE_LIVE_REFRESH_TOKEN GEMINI_API_KEY GEMINI_API_KEYS GEMINI_LIVE_MODEL"
CHECKS_ENV="$BASE_ENV E2E_REPORT_DIR RECORDING_DIR"

# run_scoped "<allowed names>" cmd...: exec cmd with exactly those variables exported (values
# never pass through argv). Everything else exported in this shell is dropped for that child.
run_scoped() {
  # Must already be in a subshell: "$(run_scoped ...)", "run_scoped ... &" or "( run_scoped ... )".
  # It execs, so a background job's $! is the command itself and the EXIT trap can kill it.
  local allow=" $1 "
  shift
  local n
  for n in $allow; do
    if [[ -n "${!n+x}" ]]; then export "$n"; fi
  done
  for n in $(compgen -e); do
    [[ "$allow" == *" $n "* ]] || unset "$n" 2>/dev/null || export -n "$n" 2>/dev/null || true
  done
  exec "$@"
}

SHOW_TIMEOUT="${E2E_SHOW_TIMEOUT:-1020}"
EXTRA_ARGS=()

while [[ $# -gt 0 ]]; do
  case "$1" in
    --loop|--loop=*)
      echo "ERROR: --loop is not supported: every attempt books a real episode, so a run is one attempt." >&2
      exit "$EXIT_MISSING_ENV" ;;
    --max-attempts)
      if [[ $# -lt 2 || "$2" != "1" ]]; then
        echo "ERROR: --max-attempts must be 1 (one booked episode per run)." >&2
        exit "$EXIT_MISSING_ENV"
      fi
      shift 2 ;;
    --max-attempts=*)
      if [[ "${1#*=}" != "1" ]]; then
        echo "ERROR: --max-attempts must be 1 (one booked episode per run)." >&2
        exit "$EXIT_MISSING_ENV"
      fi
      shift ;;
    --show-timeout)
      [[ $# -lt 2 ]] && { echo "ERROR: --show-timeout requires a value." >&2; exit "$EXIT_MISSING_ENV"; }
      SHOW_TIMEOUT="$2"; shift 2 ;;
    *) EXTRA_ARGS+=("$1"); shift ;;
  esac
done

# Canonical model & paths (overridable for offline/mock testing)
export ARTACAST_LIVE_MODEL="${ARTACAST_LIVE_MODEL:-${GEMINI_LIVE_MODEL:-gemini-4-live}}"
export ARTAQUEST_BASE="${ARTAQUEST_BASE:-https://artaquest.com/wp-json/aq/v1}"
ARTAQUEST_BASE="${ARTAQUEST_BASE%/}"

export E2E_REPORT_DIR="${E2E_REPORT_DIR:-/var/lib/artacast/e2e-reports}"
export RECORDING_DIR="${RECORDING_DIR:-/var/lib/artacast/recordings}"
ARTACAST_LOG_DIR="${ARTACAST_LOG_DIR:-/var/log/artacast}"
KEYPOOL_STATUS_FILE="${ARTACAST_KEYPOOL_STATUS:-/run/artacast/keypool_status.json}"
TELEMETRY_JSONL_FILE="${ARTACAST_TELEMETRY_JSONL:-}"
SKIP_SYSTEMCTL="${E2E_SKIP_SYSTEMCTL:-0}"

PROVISION_SCRIPT="${E2E_PROVISION_SCRIPT:-$SCRIPT_DIR/provision_broadcast.py}"
FINALIZE_SCRIPT="${E2E_FINALIZE_SCRIPT:-$SCRIPT_DIR/finalize_episode.py}"
HARNESS_SCRIPT="${E2E_HARNESS_SCRIPT:-$SCRIPT_DIR/e2e_harness.py}"
MEDIA_CHECKS_SCRIPT="${E2E_MEDIA_CHECKS_SCRIPT:-$REPO_ROOT/tools/rehearsal/media_checks.py}"
SUMMARIZE_SCRIPT="${E2E_SUMMARIZE_SCRIPT:-$SCRIPT_DIR/summarize_10_checks.py}"
AUX_SPAWN_CMD="${E2E_AUX_SPAWN_CMD:-}"

# Fail fast if legacy manual stream env vars are set or required WP/relay auth vars are missing
if [[ -n "${YOUTUBE_STREAM_ID:-}" || -n "${YOUTUBE_STREAM_KEY:-}" || -n "${YT_STREAM_KEY:-}" ]]; then
  echo "ERROR: YOUTUBE_STREAM_ID, YOUTUBE_STREAM_KEY and YT_STREAM_KEY must not be set; WordPress provisions streams automatically." >&2
  exit "$EXIT_MISSING_ENV"
fi
for req_var in AQ_GUEST_COOKIE AQ_GUEST_NONCE AQ_HOST_COOKIE AQ_HOST_NONCE CAST_LIVE_RELAY_SECRET; do
  if [[ -z "${!req_var:-}" ]]; then
    echo "ERROR: ${req_var} must be set in /etc/artacast/e2e.env" >&2
    exit "$EXIT_MISSING_ENV"
  fi
done

mkdir -p "$E2E_REPORT_DIR"

# The minted RTMPS ingest URL (it contains the stream key) is written by provision_broadcast.py
# to this 0600 file only, never to stdout, another process's environment, or argv.
export ARTACAST_RTMPS_URL_FILE="${ARTACAST_RTMPS_URL_FILE:-/run/artacast/rtmps-url}"
mkdir -p "$(dirname "$ARTACAST_RTMPS_URL_FILE")"

# provision_broadcast.py records the booked episode here as soon as it exists, so the finalizer
# can end the broadcast and withdraw the booking on every exit path, even a failed provision.
export ARTACAST_EPISODE_FILE="${ARTACAST_EPISODE_FILE:-$E2E_REPORT_DIR/episode-state.json}"
rm -f "$ARTACAST_EPISODE_FILE"

SPAWNED_PIDS=()
CURRENT_RUN_DIR=""
PROVISION_OUT=""
ARTIFACTS_FLUSHED=0
SCHEDULER_WAS_ACTIVE=0
CLEANUP_DONE=0
HARNESS_COMPLETED=0
HARNESS_RC=1
RUN_PASSED=0

# Prints "<http code> <route-missing flag>" for one GET. The body goes to a temp file, never to
# stdout/stderr. An unknown room key is an application 404 ({"error":"not_found"}) and proves the
# route exists; only WordPress's rest_no_route (or any other 404) means the route is missing.
curl_probe() {
  local method="$1"
  local url="$2"
  local body code
  body="$(mktemp)"
  if [[ -n "${ARTAQUEST_API_TOKEN:-}" ]]; then
    code="$(printf 'header = "Authorization: Bearer %s"\n' "$ARTAQUEST_API_TOKEN" \
      | curl -sS -o "$body" -w '%{http_code}' -X "$method" --max-time 15 --config - "$url" 2>/dev/null)" || code="000"
  else
    code="$(curl -sS -o "$body" -w '%{http_code}' -X "$method" --max-time 15 "$url" 2>/dev/null)" || code="000"
  fi
  [[ -z "$code" ]] && code="000"
  local missing=0
  if [[ "$code" == "000" ]]; then
    missing=1
  elif [[ "$code" == "404" ]]; then
    if grep -q '"rest_no_route"' "$body" 2>/dev/null || ! grep -q '"error"[[:space:]]*:[[:space:]]*"not_found"' "$body" 2>/dev/null; then
      missing=1
    fi
  fi
  rm -f "$body"
  printf '%s %s\n' "$code" "$missing"
}

# Before booking: every route must exist. The probe key is not a real room yet, so the audience
# routes answer an application 404 — that is a pass; a missing route is not.
preflight_cast_routes() {
  local room="$1"
  local routes=(
    "GET|${ARTAQUEST_BASE}/artacast/page"
    "GET|${ARTAQUEST_BASE}/artacast/live/room?key=${room}"
    "GET|${ARTAQUEST_BASE}/artacast/live/feed?key=${room}"
  )
  local entry method url probe code missing
  for entry in "${routes[@]}"; do
    method="${entry%%|*}"
    url="${entry#*|}"
    probe="$(curl_probe "$method" "$url")"
    code="${probe%% *}"
    missing="${probe##* }"
    if [[ "$missing" == "1" ]]; then
      echo "ERROR: CastLive preflight failed (${method} ${url%%\?*} -> HTTP ${code})" >&2
      exit "$EXIT_PREFLIGHT_FAIL"
    fi
  done
}

# After booking: the episode's real audience room must answer 200.
verify_room_live() {
  local room="$1"
  local probe code
  for path in "artacast/live/room" "artacast/live/feed"; do
    probe="$(curl_probe GET "${ARTAQUEST_BASE}/${path}?key=${room}")"
    code="${probe%% *}"
    if [[ "$code" != "200" ]]; then
      echo "ERROR: the booked episode's audience room is not reachable (GET /${path} -> HTTP ${code})" >&2
      exit "$EXIT_PROVISION_FAIL"
    fi
  done
}

terminate_spawned_processes() {
  local pid
  if [[ "${#SPAWNED_PIDS[@]}" -eq 0 ]]; then
    return 0
  fi
  for pid in "${SPAWNED_PIDS[@]}"; do
    if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then
      kill -TERM "$pid" 2>/dev/null || true
    fi
  done
  local waited=0
  while [[ "$waited" -lt 20 ]]; do
    local any_alive=0
    for pid in "${SPAWNED_PIDS[@]}"; do
      if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then
        any_alive=1
        break
      fi
    done
    [[ "$any_alive" -eq 0 ]] && break
    sleep 0.1
    waited=$((waited + 1))
  done
  for pid in "${SPAWNED_PIDS[@]}"; do
    if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then
      kill -KILL "$pid" 2>/dev/null || true
    fi
    if [[ -n "$pid" ]]; then
      wait "$pid" 2>/dev/null || true
    fi
  done
  SPAWNED_PIDS=()
}

preserve_run_artifacts() {
  local run_dir="$1"
  [[ -z "$run_dir" ]] && return 0
  mkdir -p "$run_dir"

  # 1. E2E report
  if [[ -f "$E2E_REPORT_DIR/e2e-report.json" ]]; then
    cp "$E2E_REPORT_DIR/e2e-report.json" "$run_dir/" 2>/dev/null || true
  fi

  # 2. Relay & ffmpeg logs
  local lf
  for lf in show.log stream.log postprod.log relay.log ffmpeg.log; do
    if [[ -f "$ARTACAST_LOG_DIR/$lf" ]]; then
      cp "$ARTACAST_LOG_DIR/$lf" "$run_dir/" 2>/dev/null || true
    fi
  done

  # 3. Keypool status JSON
  if [[ -f "$KEYPOOL_STATUS_FILE" ]]; then
    cp "$KEYPOOL_STATUS_FILE" "$run_dir/keypool_status.json" 2>/dev/null || true
  fi

  # 4. Telemetry / transcript JSONL
  if [[ -n "$TELEMETRY_JSONL_FILE" && -f "$TELEMETRY_JSONL_FILE" ]]; then
    cp "$TELEMETRY_JSONL_FILE" "$run_dir/transcript.jsonl" 2>/dev/null || true
  elif [[ -d "$RECORDING_DIR" ]]; then
    local latest_jsonl
    latest_jsonl="$(ls -t "$RECORDING_DIR"/*.jsonl 2>/dev/null | head -n1 || true)"
    if [[ -n "$latest_jsonl" && -f "$latest_jsonl" ]]; then
      cp "$latest_jsonl" "$run_dir/transcript.jsonl" 2>/dev/null || true
    fi
  fi

  # 5. Latest recording path + captions VTT (for media_checks.py)
  if [[ -d "$RECORDING_DIR" ]]; then
    local latest_rec latest_vtt
    latest_rec="$(find "$RECORDING_DIR" -maxdepth 1 -type f \( -name '*.mp4' -o -name '*.mkv' -o -name '*.webm' -o -name '*.m4a' -o -name '*.wav' \) -printf '%T@ %p\n' 2>/dev/null | sort -nr | head -n1 | cut -d' ' -f2- || true)"
    if [[ -z "$latest_rec" ]]; then
      # macOS/BSD find fallback without -printf
      latest_rec="$(ls -t "$RECORDING_DIR"/*.mp4 "$RECORDING_DIR"/*.mkv "$RECORDING_DIR"/*.webm "$RECORDING_DIR"/*.m4a "$RECORDING_DIR"/*.wav 2>/dev/null | head -n1 || true)"
    fi
    if [[ -n "$latest_rec" && -f "$latest_rec" ]]; then
      printf '%s\n' "$latest_rec" > "$run_dir/recording-path.txt"
      ln -sf "$latest_rec" "$run_dir/$(basename "$latest_rec")" 2>/dev/null || cp "$latest_rec" "$run_dir/" 2>/dev/null || true
    fi
    latest_vtt="$(ls -t "$RECORDING_DIR"/*.vtt 2>/dev/null | head -n1 || true)"
    if [[ -n "$latest_vtt" && -f "$latest_vtt" ]]; then
      cp "$latest_vtt" "$run_dir/" 2>/dev/null || true
    fi
  fi

  # 6. Stream URL & CastLive Q&A snapshot
  if [[ -n "${YOUTUBE_BROADCAST_ID:-}" ]]; then
    printf 'https://youtu.be/%s\n' "$YOUTUBE_BROADCAST_ID" > "$run_dir/stream-url.txt"
  fi
  if [[ -n "${ROOM_ID:-}" ]]; then
    if [[ -n "${ARTAQUEST_API_TOKEN:-}" ]]; then
      printf 'header = "Authorization: Bearer %s"\n' "$ARTAQUEST_API_TOKEN" \
        | curl -sS --max-time 15 --config - "${ARTAQUEST_BASE}/artacast/live/feed?key=${ROOM_ID}" \
        > "$run_dir/castlive-questions.json" 2>/dev/null || true
    else
      curl -sS --max-time 15 "${ARTAQUEST_BASE}/artacast/live/feed?key=${ROOM_ID}" \
        > "$run_dir/castlive-questions.json" 2>/dev/null || true
    fi
  fi

  ARTIFACTS_FLUSHED=1
}

FINALIZED=0
finalize_episode() {
  [[ "$FINALIZED" -eq 1 ]] && return 0
  FINALIZED=1
  if [[ -s "$ARTACAST_EPISODE_FILE" && -f "$FINALIZE_SCRIPT" ]]; then
    local fin
    fin="$(run_scoped "$FINALIZE_ENV" python3 "$FINALIZE_SCRIPT" 2>/dev/null || true)"
    echo "FINALIZE: ${fin}" >&2
    if [[ -n "$CURRENT_RUN_DIR" ]]; then
      mkdir -p "$CURRENT_RUN_DIR"
      printf '%s\n' "$fin" > "$CURRENT_RUN_DIR/finalize.json" 2>/dev/null || true
    fi
  fi
}

cleanup() {
  local exit_code=$?
  if [[ "$CLEANUP_DONE" -eq 1 ]]; then
    return
  fi
  CLEANUP_DONE=1

  # On Bash 3.2 (macOS /bin/bash), a `set -u` unbound-variable abort enters the
  # EXIT trap with $? == 0. Never turn an early abort into a false-green exit 0.
  if [[ "$exit_code" -eq 0 && ( "$HARNESS_COMPLETED" -ne 1 || "$HARNESS_RC" -ne 0 || "$RUN_PASSED" -ne 1 ) ]]; then
    exit_code=1
  fi

  terminate_spawned_processes

  if [[ -n "$CURRENT_RUN_DIR" && "$ARTIFACTS_FLUSHED" -eq 0 ]]; then
    preserve_run_artifacts "$CURRENT_RUN_DIR"
  fi

  rm -f "${ARTACAST_RTMPS_URL_FILE:-}" "${PROVISION_OUT:-}" 2>/dev/null || true

  finalize_episode

  if [[ "$SKIP_SYSTEMCTL" != "1" && "$SCHEDULER_WAS_ACTIVE" -eq 1 ]]; then
    systemctl start artacast-scheduler.timer || true
  fi

  exit "$exit_code"
}

on_signal() {
  local sig="$1"
  echo "INFO: Received ${sig}; terminating subprocesses and preserving artifacts..." >&2
  terminate_spawned_processes
  if [[ -n "$CURRENT_RUN_DIR" && "$ARTIFACTS_FLUSHED" -eq 0 ]]; then
    preserve_run_artifacts "$CURRENT_RUN_DIR"
  fi
  exit 143
}

trap cleanup EXIT
trap 'on_signal INT' INT
trap 'on_signal TERM' TERM

if [[ "$SKIP_SYSTEMCTL" != "1" ]]; then
  if systemctl is-active --quiet artacast-scheduler.timer 2>/dev/null; then
    SCHEDULER_WAS_ACTIVE=1
    systemctl stop artacast-scheduler.timer
  fi
  systemctl is-active --quiet artacast-stream.service
fi

ATTEMPT=0

while true; do
  ATTEMPT=$((ATTEMPT + 1))
  export ROOM_ID="artacast-e2e-$(date -u +%Y%m%dT%H%M%SZ)-a${ATTEMPT}"
  CURRENT_RUN_DIR="${E2E_REPORT_DIR}/run-$(date -u +%Y%m%dT%H%M%SZ)-a${ATTEMPT}"
  ARTIFACTS_FLUSHED=0

  # 1. Preflight the ArtaCast page, audience room, and live feed
  preflight_cast_routes "$ROOM_ID"

  # 2. Mint & bind fresh unlisted YouTube broadcast (in background so INT/TERM traps fire immediately)
  MINTED_JSON=""
  PROVISION_OUT="$(mktemp)"
  PROVISION_RC=0
  run_scoped "$PROVISION_ENV" python3 "$PROVISION_SCRIPT" > "$PROVISION_OUT" &
  PROVISION_PID=$!
  SPAWNED_PIDS+=("$PROVISION_PID")
  wait "$PROVISION_PID" || PROVISION_RC=$?
  SPAWNED_PIDS=()
  if [[ "$PROVISION_RC" -ne 0 ]]; then
    rm -f "$PROVISION_OUT"
    PROVISION_OUT=""
    echo "ERROR: Broadcast provisioning failed" >&2
    exit "$EXIT_PROVISION_FAIL"
  fi
  MINTED_JSON="$(cat "$PROVISION_OUT")"
  rm -f "$PROVISION_OUT"
  PROVISION_OUT=""

  ARTACAST_REQUEST_ID="$(python3 -c 'import json,sys; d=json.loads(sys.stdin.read()); print(d.get("request_id",""))' <<< "$MINTED_JSON" 2>/dev/null || true)"
  YOUTUBE_BROADCAST_ID="$(python3 -c 'import json,sys; d=json.loads(sys.stdin.read()); print(d.get("broadcast_id","").strip())' <<< "$MINTED_JSON" 2>/dev/null || true)"
  ARTACAST_ROOM_KEY="$(python3 -c 'import json,sys; d=json.loads(sys.stdin.read()); print(d.get("room_key","").strip())' <<< "$MINTED_JSON" 2>/dev/null || true)"
  if [[ -z "$ARTACAST_REQUEST_ID" || -z "$YOUTUBE_BROADCAST_ID" || -z "$ARTACAST_ROOM_KEY" ]]; then
    echo "ERROR: Broadcast provisioning returned incomplete JSON" >&2
    exit "$EXIT_PROVISION_FAIL"
  fi
  # From here on the harness and the Q&A snapshot use the episode's real audience room.
  export ROOM_ID="$ARTACAST_ROOM_KEY"
  verify_room_live "$ROOM_ID"
  # The sealed relay ticket stays inside provisioning; nothing downstream needs it.
  export ARTACAST_REQUEST_ID YOUTUBE_BROADCAST_ID

  mkdir -p "$CURRENT_RUN_DIR"

  # Optional auxiliary audience/relay subprocess hook (tracked for trap cleanup)
  if [[ -n "$AUX_SPAWN_CMD" ]]; then
    run_scoped "$HARNESS_ENV" bash -c "$AUX_SPAWN_CMD" &
    SPAWNED_PIDS+=("$!")
  fi

  # 3. Run E2E harness in background so INT/TERM traps fire immediately
  HARNESS_COMPLETED=0
  HARNESS_RC=0
  run_scoped "$HARNESS_ENV" python3 "$HARNESS_SCRIPT" \
    --max-attempts 1 \
    --show-timeout "$SHOW_TIMEOUT" \
    ${EXTRA_ARGS[@]+"${EXTRA_ARGS[@]}"} &
  HARNESS_PID=$!
  SPAWNED_PIDS+=("$HARNESS_PID")
  wait "$HARNESS_PID" || HARNESS_RC=$?
  HARNESS_COMPLETED=1

  # Stop any remaining auxiliary subprocesses and flush artifacts before post-run checks
  terminate_spawned_processes
  preserve_run_artifacts "$CURRENT_RUN_DIR"

  # 4. Run offline media & browser verification gate (Checks 2, 8, 9 incl. tail-silence, 10)
  MEDIA_RC=0
  if [[ -f "$MEDIA_CHECKS_SCRIPT" ]]; then
    ( run_scoped "$CHECKS_ENV" python3 "$MEDIA_CHECKS_SCRIPT" \
      "$CURRENT_RUN_DIR" \
      --repo-dir "$REPO_ROOT" ) \
      > "$CURRENT_RUN_DIR/media-checks.json" || MEDIA_RC=$?
  else
    echo "ERROR: Missing post-run media checks script: $MEDIA_CHECKS_SCRIPT" >&2
    MEDIA_RC=1
  fi

  # 5. Aggregate all 10 checks into 10-check-summary.json (always runs, even on non-zero HARNESS_RC/MEDIA_RC)
  SUMMARY_RC=0
  if [[ -f "$SUMMARIZE_SCRIPT" ]]; then
    ( run_scoped "$CHECKS_ENV" python3 "$SUMMARIZE_SCRIPT" "$CURRENT_RUN_DIR" ) || SUMMARY_RC=$?
  else
    echo "ERROR: Missing 10-check summary script: $SUMMARIZE_SCRIPT" >&2
    SUMMARY_RC=1
  fi

  if [[ "$HARNESS_RC" -eq 0 && "$MEDIA_RC" -eq 0 && "$SUMMARY_RC" -eq 0 ]]; then
    RUN_PASSED=1
    exit 0
  fi

  exit "$EXIT_POST_CHECKS_FAIL"
done
