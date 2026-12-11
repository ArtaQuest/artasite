#!/usr/bin/env bash
# Health check & self-healing probe for artacast-relay.
# - Safe under set -euo pipefail even when env keys are missing.
# - Verifies configured Gemini Live & post-production model IDs against the Google AI Studio API
#   using x-goog-api-key header (never in URLs or logs).
# - Writes /run/artacast/health.json and restarts artacast-stream.service if stalled.
set -euo pipefail

MODE="${1:-normal}"
HEALTH_FILE="${ARTACAST_HEALTH_FILE:-/run/artacast/health.json}"
STATUS_FILE="${ARTACAST_STREAM_STATUS_FILE:-/run/artacast/stream-status.json}"
AUDIO_SOCK="${ARTACAST_AUDIO_SOCK:-/run/artacast/audio.sock}"
ENV_DIR="/etc/artacast"
NOW="$(date +%s)"

errors=()
warnings=()

check_env_file() {
  local f="$1"
  if [[ ! -f "$f" ]]; then
    errors+=("missing_env:$(basename "$f")")
    return
  fi
  local perm
  perm="$(stat -c '%a' "$f")"
  if [[ "$perm" != "600" ]]; then
    chmod 600 "$f" || errors+=("bad_perm:$(basename "$f"):$perm")
    warnings+=("fixed_perm:$(basename "$f"):$perm->600")
  fi
}

check_env_file "${ENV_DIR}/ai-keys.env"
check_env_file "${ENV_DIR}/youtube.env"
check_env_file "${ENV_DIR}/runtime.env"

# Verify 5 AI Studio keys & model IDs (never print key values or pass keys in URLs)
ai_key_count=0
first_ai_key=""
live_model=""
post_model=""

if [[ -f "${ENV_DIR}/ai-keys.env" ]]; then
  for i in 1 2 3 4 5; do
    val="$(grep -E "^GEMINI_API_KEY_${i}=" "${ENV_DIR}/ai-keys.env" | head -n1 | cut -d= -f2- | tr -d '[:space:]' || true)"
    if [[ -n "$val" && "$val" != "REPLACE_ME" ]]; then
      ai_key_count=$((ai_key_count + 1))
      [[ -z "$first_ai_key" ]] && first_ai_key="$val"
    fi
  done
  lm="$(grep -E '^ARTACAST_LIVE_MODEL=' "${ENV_DIR}/ai-keys.env" | head -n1 | cut -d= -f2- | tr -d '[:space:]' || true)"
  pm="$(grep -E '^GEMINI_POSTPROD_MODEL=' "${ENV_DIR}/ai-keys.env" | head -n1 | cut -d= -f2- | tr -d '[:space:]' || true)"
  [[ -n "$lm" ]] && live_model="$lm"
  [[ -n "$pm" ]] && post_model="$pm"
fi
# The live model is pinned in runtime.env (gemini-4-live). ai-keys.env must not duplicate it.
if [[ -z "$live_model" && -f "${ENV_DIR}/runtime.env" ]]; then
  lm="$(grep -E '^ARTACAST_LIVE_MODEL=' "${ENV_DIR}/runtime.env" | head -n1 | cut -d= -f2- | tr -d '[:space:]' || true)"
  [[ -n "$lm" ]] && live_model="$lm"
fi
if [[ -z "$live_model" && -f "${REPO_DIR:-/opt/artacast/repo}/tools/artacast-live-show/live_model.py" ]]; then
  live_model="$(python3 -c 'import sys; sys.path.insert(0, sys.argv[1]); from live_model import live_model; print(live_model())' "${REPO_DIR:-/opt/artacast/repo}/tools/artacast-live-show" || true)"
fi
if [[ -z "$post_model" ]]; then
  post_model="gemini-4-hydrogen"
fi

if (( ai_key_count < 1 )); then
  errors+=("no_ai_studio_keys")
elif (( ai_key_count < 5 )); then
  warnings+=("ai_studio_keys_count:${ai_key_count}/5")
fi

yt_key_ok=0
if [[ -f "${ENV_DIR}/youtube.env" ]]; then
  yval="$(grep -E '^YT_STREAM_KEY=' "${ENV_DIR}/youtube.env" | head -n1 | cut -d= -f2- | tr -d '[:space:]' || true)"
  if [[ -n "$yval" && "$yval" != "REPLACE_ME" ]]; then
    yt_key_ok=1
  fi
fi
(( yt_key_ok == 1 )) || errors+=("missing_yt_stream_key")

# Check systemd units
stream_active="$(systemctl is-active artacast-stream.service 2>/dev/null || true)"
timer_active="$(systemctl is-active artacast-scheduler.timer 2>/dev/null || true)"
[[ "$stream_active" == "active" ]] || errors+=("stream_unit:${stream_active}")
[[ "$timer_active" == "active" ]] || errors+=("scheduler_timer:${timer_active}")
[[ -S "$AUDIO_SOCK" ]] || errors+=("missing_audio_sock")

# Check FFmpeg stream heartbeat freshness (ok=true and age <= 25s).
# --post-deploy polls for up to 20s so the first RTMPS handshake is not a false stall.
read_stream_heartbeat() {
  stream_ok="false"
  stream_age=9999
  if [[ ! -f "$STATUS_FILE" ]]; then
    return 1
  fi
  local status_ts now_s
  read -r stream_ok status_ts < <(python3 -c '
import json, sys
try:
    d = json.load(open(sys.argv[1]))
    print("true" if d.get("ok") else "false", int(d.get("ts", 0)))
except Exception:
    print("false", 0)
' "$STATUS_FILE")
  now_s="$(date +%s)"
  stream_age=$((now_s - status_ts))
  [[ "$stream_ok" == "true" && "$stream_age" -le 25 ]]
}

if [[ "$MODE" == "--post-deploy" ]]; then
  MAX_WAIT_S=20
else
  MAX_WAIT_S=0
fi
deadline=$(( $(date +%s) + MAX_WAIT_S ))
while true; do
  if read_stream_heartbeat; then
    break
  fi
  if [[ "$(date +%s)" -ge "$deadline" ]]; then
    break
  fi
  sleep 2
done
if [[ "$stream_ok" != "true" || "$stream_age" -gt 25 ]]; then
  errors+=("stream_stalled:ok=${stream_ok}:age=${stream_age}s")
  if [[ "$MODE" != "--post-deploy" && "$yt_key_ok" == "1" ]]; then
    systemctl restart artacast-stream.service || true
    warnings+=("restarted_stream_service")
  fi
fi

# External network & live model ID verification (key passed via x-goog-api-key header only)
models_verified="false"
if ! timeout 5 bash -c 'exec 3<>/dev/tcp/generativelanguage.googleapis.com/443' 2>/dev/null; then
  errors+=("net_gemini_unreachable")
elif [[ -n "$first_ai_key" ]]; then
  # Key travels on curl's stdin config, not in curl's argv. printf is a shell builtin.
  live_meta="$(printf 'header = "x-goog-api-key: %s"\n' "${first_ai_key}" | curl -sS --max-time 8 --config - "https://generativelanguage.googleapis.com/v1beta/models/${live_model}" 2>/dev/null || true)"
  post_meta="$(printf 'header = "x-goog-api-key: %s"\n' "${first_ai_key}" | curl -sS --max-time 8 --config - "https://generativelanguage.googleapis.com/v1beta/models/${post_model}" 2>/dev/null || true)"
  if echo "$live_meta" | grep -q '"bidiGenerateContent"' && echo "$post_meta" | grep -q '"generateContent"'; then
    models_verified="true"
  else
    errors+=("invalid_gemini_model:${live_model}|${post_model}")
  fi
fi

if ! timeout 5 bash -c 'exec 3<>/dev/tcp/a.rtmp.youtube.com/443' 2>/dev/null; then
  errors+=("net_youtube_rtmps_unreachable")
fi

# Disk & memory headroom
disk_pct="$(df --output=pcent /var/lib/artacast / | tail -n1 | tr -dc '0-9' || echo 0)"
if (( disk_pct >= 85 )); then
  errors+=("disk_high:${disk_pct}%")
elif (( disk_pct >= 75 )); then
  warnings+=("disk_warn:${disk_pct}%")
fi
mem_avail_mb="$(awk '/MemAvailable:/ {printf "%d", $2/1024}' /proc/meminfo 2>/dev/null || echo 0)"
if (( mem_avail_mb < 512 )); then
  warnings+=("mem_low:${mem_avail_mb}MB")
fi

ok_json="true"
(( ${#errors[@]} == 0 )) || ok_json="false"

mkdir -p "$(dirname "$HEALTH_FILE")"
tmp_health="${HEALTH_FILE}.tmp.$$"
python3 - "$tmp_health" "$ok_json" "$NOW" "$stream_active" "$timer_active" "$stream_age" "$ai_key_count" "$models_verified" "$live_model" "$post_model" "$disk_pct" "$mem_avail_mb" "${errors[*]:-}" "${warnings[*]:-}" <<'PY'
import json, sys
out, ok, ts, st, tm, age, keys, mver, lmod, pmod, disk, mem, errs, warns = sys.argv[1:]
doc = {
    "ok": ok == "true",
    "ts": int(ts),
    "stream_service": st,
    "scheduler_timer": tm,
    "stream_heartbeat_age_s": int(age),
    "ai_studio_keys_loaded": int(keys),
    "models_verified": mver == "true",
    "live_model": lmod,
    "postprod_model": pmod,
    "disk_used_pct": int(disk),
    "mem_avail_mb": int(mem),
    "errors": [e for e in errs.split() if e],
    "warnings": [w for w in warns.split() if w],
}
with open(out, "w", encoding="utf-8") as f:
    json.dump(doc, f, indent=1)
    f.write("\n")
PY
mv -f "$tmp_health" "$HEALTH_FILE"
chmod 644 "$HEALTH_FILE"

if [[ "$ok_json" != "true" ]]; then
  echo "[healthcheck] UNHEALTHY: ${errors[*]}" >&2
  exit 1
fi
echo "[healthcheck] OK (keys=${ai_key_count}/5, models=${live_model}+${post_model}, stream_age=${stream_age}s, disk=${disk_pct}%, mem=${mem_avail_mb}MB)"

