#!/usr/bin/env bash
set -u
LOG=/workspace/gender_fb/clean/lc_driver.log
PIDFILE=/workspace/gender_fb/clean/lc_supervisor.pid
if [ -f "$PIDFILE" ]; then
  OLD=$(cat "$PIDFILE" 2>/dev/null || echo 0)
  if [ "$OLD" -gt 0 ] 2>/dev/null && kill -0 "$OLD" 2>/dev/null; then
    exit 0
  fi
fi
echo $$ > "$PIDFILE"
trap "rm -f $PIDFILE" EXIT INT TERM
echo "[lc_supervisor $(date -Is)] START pid=$$" >> "$LOG"
while [ ! -f /workspace/gender_fb/crawl/STOP_CRAWL ]; do
  /workspace/cp_work/venv/bin/python -u /workspace/gender_fb/scripts/learning_curve_driver.py >> "$LOG" 2>&1
  rc=$?
  echo "[lc_supervisor $(date -Is)] driver exited rc=$rc" >> "$LOG"
  if [ "$rc" -eq 0 ]; then
    break
  fi
  sleep 60
done
echo "[lc_supervisor $(date -Is)] DONE" >> "$LOG"
