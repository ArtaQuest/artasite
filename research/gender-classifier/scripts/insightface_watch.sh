#!/usr/bin/env bash
set -u
LOG=/workspace/gender_fb/clean/insightface_watch.log
echo "watch start $(date -Is)" >> "$LOG"
while true; do
  if pgrep -f "crawl_fb.py photos" >/dev/null 2>&1 || pgrep -f "photo_loop.sh" >/dev/null 2>&1; then
    /workspace/cp_work/clean/venv_det/bin/python -u /workspace/gender_fb/scripts/run_insightface.py --workers 2 --chunk-size 64 >> "$LOG" 2>&1
    sleep 60
  else
    /workspace/cp_work/clean/venv_det/bin/python -u /workspace/gender_fb/scripts/run_insightface.py --workers 3 --chunk-size 64 >> "$LOG" 2>&1
    echo "watch final $(date -Is)" >> "$LOG"
    break
  fi
done
