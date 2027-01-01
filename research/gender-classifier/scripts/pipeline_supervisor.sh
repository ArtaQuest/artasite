#!/usr/bin/env bash
# Detached, resumable FamousBirthdays crawl + face-detection supervisor.
# Enforces ~2.4 req/s total polite rate, idempotent resume, 10-min STATUS.md updates, and 403/429 backoff.
set -u

WORK=/workspace/gender_fb
CRAWL="$WORK/crawl"
CLEAN="$WORK/clean"
SCRIPTS="$WORK/scripts"
PIDFILE="$CRAWL/supervisor.pid"
LOG="$CRAWL/supervisor.log"
IF_LOG="$CLEAN/insightface_watch.log"
PY_IF="/workspace/cp_work/clean/venv_det/bin/python"

mkdir -p "$CRAWL" "$CLEAN"

if [ -f "$PIDFILE" ]; then
  OLD_PID=$(cat "$PIDFILE" 2>/dev/null || echo 0)
  if [ "$OLD_PID" -gt 0 ] 2>/dev/null && kill -0 "$OLD_PID" 2>/dev/null; then
    echo "[supervisor] already running (pid $OLD_PID), exiting" >> "$LOG"
    exit 0
  fi
fi
echo $$ > "$PIDFILE"

cleanup() {
  rm -f "$PIDFILE"
  if [ -n "${STATUS_PID:-}" ]; then kill "$STATUS_PID" 2>/dev/null || true; fi
  if [ -n "${IF_PID:-}" ]; then kill "$IF_PID" 2>/dev/null || true; fi
}
trap cleanup EXIT INT TERM

log() {
  echo "[supervisor $(date -Is)] $*" >> "$LOG"
}

log "=== SUPERVISOR START (pid $$) ==="

# 1. Background STATUS.md updater (every 10 minutes, well under 15 min)
(
  while true; do
    python3 "$SCRIPTS/update_status.py" >> "$LOG" 2>&1 || true
    sleep 600
  done
) &
STATUS_PID=$!

# 2. Background InsightFace watcher (CPU-only, idempotent, lock-protected)
(
  while true; do
    "$PY_IF" -u "$SCRIPTS/run_insightface.py" --workers 2 --chunk-size 64 >> "$IF_LOG" 2>&1 || true
    sleep 120
  done
) &
IF_PID=$!

log "started status_ticker=$STATUS_PID insightface_loop=$IF_PID"

other_photo_running() {
  if [ -f "$CRAWL/photos.lock" ]; then
    local p
    p=$(cat "$CRAWL/photos.lock" 2>/dev/null || echo 0)
    if [ "$p" -gt 0 ] 2>/dev/null && kill -0 "$p" 2>/dev/null; then
      return 0
    fi
  fi
  return 1
}

CONSEC_BLOCKS=0

handle_rc() {
  local step="$1"
  local rc="$2"
  if [ "$rc" -eq 0 ]; then
    CONSEC_BLOCKS=0
    return 0
  elif [ "$rc" -eq 2 ]; then
    CONSEC_BLOCKS=$((CONSEC_BLOCKS + 1))
    log "BLOCK detected in $step (rc=2, consec_blocks=$CONSEC_BLOCKS). Backing off 900s."
    python3 "$SCRIPTS/update_status.py" >> "$LOG" 2>&1 || true
    if [ "$CONSEC_BLOCKS" -ge 3 ]; then
      log "FATAL: 3 consecutive block stops. Pausing supervisor permanently."
      exit 2
    fi
    sleep 900
    return 1
  else
    log "step $step exited with rc=$rc; sleeping 30s before retry"
    sleep 30
    return 1
  fi
}

# Stage A: Discover remaining world names (common names first) until yield < 5 new profiles / 100 names
while [ ! -f "$CRAWL/discover_complete.json" ] && [ ! -f "$CRAWL/STOP_CRAWL" ]; do
  RATE="2.4"
  if other_photo_running; then
    RATE="0.8"
    log "existing photo downloader active; throttling discover to rate=$RATE"
  fi
  log "running discover batch (2500 names, rate=$RATE)"
  python3 -u "$SCRIPTS/crawl_fb.py" discover --max-names 0 --batch-limit 2500 --rate "$RATE" --min-yield-window 500 --min-new-profiles-per-100 5.0 >> "$LOG" 2>&1
  rc=$?
  handle_rc "discover" "$rc" || continue
  python3 "$SCRIPTS/update_status.py" >> "$LOG" 2>&1 || true
done
log "Stage A (discover) complete!"

while other_photo_running; do
  log "waiting 60s for pre-existing photo downloader to finish..."
  sleep 60
done

# Stage B + C: Interleave profile scraping (5000/batch) and photo downloading (up to 2/person)
while [ ! -f "$CRAWL/STOP_CRAWL" ]; do
  PROF_REM=$(python3 -c '
import json, os
disc = set()
for l in open("/workspace/gender_fb/crawl/discovered_profiles.jsonl"):
    if l.strip(): disc.add(json.loads(l)["profile_url"])
done = set()
for p in ("/workspace/gender_fb/crawl/profiles.jsonl", "/workspace/gender_fb/crawl/profiles_errors.jsonl"):
    if os.path.exists(p):
        for l in open(p):
            if l.strip(): done.add(json.loads(l)["profile_url"])
print(len(disc - done))
' 2>/dev/null || echo 1)

  if [ "$PROF_REM" -gt 0 ]; then
    log "running profiles batch (5000, remaining=$PROF_REM, rate=2.4)"
    python3 -u "$SCRIPTS/crawl_fb.py" profiles --max-profiles 0 --batch-limit 5000 --rate 2.4 >> "$LOG" 2>&1
    rc=$?
    handle_rc "profiles" "$rc" || continue
    python3 "$SCRIPTS/update_status.py" >> "$LOG" 2>&1 || true
  fi

  log "running photos catch-up (max-per-person=2, batch=8000, rate=2.4)"
  python3 -u "$SCRIPTS/crawl_fb.py" photos --max-per-person 2 --batch-limit 8000 --rate 2.4 --only-labeled >> "$LOG" 2>&1
  rc=$?
  handle_rc "photos_2" "$rc" || continue
  python3 "$SCRIPTS/update_status.py" >> "$LOG" 2>&1 || true

  if [ "$PROF_REM" -eq 0 ]; then
    PHOTO_REM=$(python3 -c '
import json, os
done = set()
mp = "/workspace/gender_fb/crawl/photos_manifest.jsonl"
if os.path.exists(mp):
    for l in open(mp):
        if l.strip(): done.add(json.loads(l)["rel_path"])
rem = 0
for l in open("/workspace/gender_fb/crawl/profiles.jsonl"):
    if not l.strip(): continue
    r = json.loads(l)
    if r["he_count"] + r["she_count"] == 0: continue
    urls = [u for u in r.get("photo_urls","").split("|") if u][:2]
    for i in range(1, len(urls)+1):
        if f"{r[chr(115)+chr(108)+chr(117)+chr(103)]}/{r[chr(115)+chr(108)+chr(117)+chr(103)]}_{i}.jpg" not in done:
            rem += 1
print(rem)
' 2>/dev/null || echo 0)
    if [ "$PHOTO_REM" -eq 0 ]; then
      log "All discovered profiles scraped and up to 2 photos/person downloaded!"
      break
    fi
  fi
done

# Stage C2: Grab 3rd photo per person where available
log "Stage C2: downloading 3rd photo per person where available (rate=2.4)"
while [ ! -f "$CRAWL/STOP_CRAWL" ]; do
  python3 -u "$SCRIPTS/crawl_fb.py" photos --max-per-person 3 --batch-limit 10000 --rate 2.4 --only-labeled >> "$LOG" 2>&1
  rc=$?
  handle_rc "photos_3" "$rc" || continue
  python3 "$SCRIPTS/update_status.py" >> "$LOG" 2>&1 || true
  P3_REM=$(python3 -c '
import json, os
done = set()
for l in open("/workspace/gender_fb/crawl/photos_manifest.jsonl"):
    if l.strip(): done.add(json.loads(l)["rel_path"])
rem = 0
for l in open("/workspace/gender_fb/crawl/profiles.jsonl"):
    if not l.strip(): continue
    r = json.loads(l)
    if r["he_count"] + r["she_count"] == 0: continue
    urls = [u for u in r.get("photo_urls","").split("|") if u][:3]
    for i in range(1, len(urls)+1):
        if f"{r[chr(115)+chr(108)+chr(117)+chr(103)]}/{r[chr(115)+chr(108)+chr(117)+chr(103)]}_{i}.jpg" not in done:
            rem += 1
print(rem)
' 2>/dev/null || echo 0)
  if [ "$P3_REM" -eq 0 ]; then
    break
  fi
done

log "running final InsightFace pass"
"$PY_IF" -u "$SCRIPTS/run_insightface.py" --workers 3 --chunk-size 64 >> "$IF_LOG" 2>&1 || true
python3 "$SCRIPTS/update_status.py" >> "$LOG" 2>&1 || true
log "=== SUPERVISOR COMPLETE ==="
