#!/usr/bin/env bash
set -euo pipefail

# Automated E2E runner (v4, reconciled with PR #142):
# - Pauses artacast-scheduler.timer and restores it on exit via trap
# - Uses canonical /wp-json/aquest/v1/cast/... routes and preflights all 4 routes (fail-fast on 404/000)
# - Mints a FRESH unlisted YouTube broadcast on EVERY retry attempt (requires YOUTUBE_STREAM_ID)
# - Exports canonical ARTACAST_LIVE_MODEL (from live_model.py default gemini-4-live)
# - Never puts secrets on command lines or in URLs (uses curl --config - via stdin)

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILES=(
  "${E2E_ENV_FILE:-/etc/artacast/e2e.env}"
  "${AI_ENV_FILE:-/etc/artacast/ai-keys.env}"
  "${YT_ENV_FILE:-/etc/artacast/youtube.env}"
  "${RUNTIME_ENV_FILE:-/etc/artacast/runtime.env}"
)

for f in "${ENV_FILES[@]}"; do
  if [[ -f "$f" ]]; then
    set -a
    # shellcheck disable=SC1090
    source "$f"
    set +a
  fi
done

LOOP=0
MAX_ATTEMPTS=1
RETRY_DELAY="${E2E_RETRY_DELAY:-60}"
SHOW_TIMEOUT="${E2E_SHOW_TIMEOUT:-1020}"
EXTRA_ARGS=()

while [[ $# -gt 0 ]]; do
  case "$1" in
    --loop) LOOP=1; shift ;;
    --max-attempts) MAX_ATTEMPTS="$2"; shift 2 ;;
    --retry-delay) RETRY_DELAY="$2"; shift 2 ;;
    --show-timeout) SHOW_TIMEOUT="$2"; shift 2 ;;
    *) EXTRA_ARGS+=("$1"); shift ;;
  esac
done

# Canonical model env var (matches tools/artacast-live-show/live_model.py)
export ARTACAST_LIVE_MODEL="${ARTACAST_LIVE_MODEL:-${GEMINI_LIVE_MODEL:-gemini-4-live}}"
export ARTAQUEST_BASE="${ARTAQUEST_BASE:-https://artaquest.com/wp-json/aquest/v1}"
ARTAQUEST_BASE="${ARTAQUEST_BASE%/}"

if [[ -z "${YOUTUBE_STREAM_ID:-}" ]]; then
  echo "ERROR: YOUTUBE_STREAM_ID must be set in /etc/artacast/youtube.env or e2e.env" >&2
  exit 2
fi

curl_http_code() {
  local method="$1"
  local url="$2"
  if [[ -n "${ARTAQUEST_API_TOKEN:-}" ]]; then
    printf 'header = "Authorization: Bearer %s"\n' "$ARTAQUEST_API_TOKEN" \
      | curl -sS -o /dev/null -w '%{http_code}' -X "$method" --max-time 15 --config - "$url" || echo "000"
  else
    curl -sS -o /dev/null -w '%{http_code}' -X "$method" --max-time 15 "$url" || echo "000"
  fi
}

preflight_cast_routes() {
  local room="$1"
  local routes=(
    "GET|${ARTAQUEST_BASE}/cast/rooms/${room}"
    "GET|${ARTAQUEST_BASE}/cast/rooms/${room}/questions?sort=votes_desc"
    "OPTIONS|${ARTAQUEST_BASE}/cast/rooms/${room}/chat"
    "OPTIONS|${ARTAQUEST_BASE}/cast/rooms/${room}/questions/preflight-check/vote"
  )
  local entry method url code
  for entry in "${routes[@]}"; do
    method="${entry%%|*}"
    url="${entry#*|}"
    code="$(curl_http_code "$method" "$url")"
    if [[ "$code" == "404" || "$code" == "000" ]]; then
      echo "ERROR: CastLive preflight failed (${method} ${url} -> HTTP ${code})" >&2
      exit 3
    fi
  done
}

SCHEDULER_WAS_ACTIVE=0
if systemctl is-active --quiet artacast-scheduler.timer 2>/dev/null; then
  SCHEDULER_WAS_ACTIVE=1
  systemctl stop artacast-scheduler.timer
fi

cleanup() {
  if [[ "$SCHEDULER_WAS_ACTIVE" -eq 1 ]]; then
    systemctl start artacast-scheduler.timer || true
  fi
}
trap cleanup EXIT

systemctl is-active --quiet artacast-stream.service

ATTEMPT=0
LAST_RC=1

while true; do
  ATTEMPT=$((ATTEMPT + 1))
  export ROOM_ID="artacast-e2e-$(date -u +%Y%m%dT%H%M%SZ)-a${ATTEMPT}"

  preflight_cast_routes "$ROOM_ID"

  MINTED_JSON="$(python3 "$SCRIPT_DIR/provision_broadcast.py")"
  export YOUTUBE_BROADCAST_ID="$(jq -r '.broadcast_id' <<< "$MINTED_JSON")"
  export YOUTUBE_LIVE_CHAT_ID="$(jq -r '.live_chat_id' <<< "$MINTED_JSON")"

  LAST_RC=0
  python3 "$SCRIPT_DIR/e2e_harness.py" \
    --max-attempts 1 \
    --show-timeout "$SHOW_TIMEOUT" \
    "${EXTRA_ARGS[@]}" || LAST_RC=$?

  RUN_DIR="/var/lib/artacast/e2e-reports/run-$(date -u +%Y%m%dT%H%M%SZ)-a${ATTEMPT}"
  mkdir -p "$RUN_DIR"
  cp /var/lib/artacast/e2e-reports/e2e-report.json "$RUN_DIR/" 2>/dev/null || true
  cp /var/log/artacast/{show,stream,postprod}.log "$RUN_DIR/" 2>/dev/null || true
  printf 'https://youtu.be/%s\n' "$YOUTUBE_BROADCAST_ID" > "$RUN_DIR/stream-url.txt"

  if [[ -n "${ARTAQUEST_API_TOKEN:-}" ]]; then
    printf 'header = "Authorization: Bearer %s"\n' "$ARTAQUEST_API_TOKEN" \
      | curl -sS --config - "${ARTAQUEST_BASE}/cast/rooms/${ROOM_ID}/questions?sort=votes_desc" \
      > "$RUN_DIR/castlive-questions.json" || true
  else
    curl -sS "${ARTAQUEST_BASE}/cast/rooms/${ROOM_ID}/questions?sort=votes_desc" \
      > "$RUN_DIR/castlive-questions.json" || true
  fi

  if [[ "$LAST_RC" -eq 0 ]]; then
    exit 0
  fi
  if [[ "$LOOP" -eq 0 ]] || { [[ "$MAX_ATTEMPTS" -gt 0 ]] && [[ "$ATTEMPT" -ge "$MAX_ATTEMPTS" ]]; }; then
    exit "$LAST_RC"
  fi
  sleep "$RETRY_DELAY"
done
