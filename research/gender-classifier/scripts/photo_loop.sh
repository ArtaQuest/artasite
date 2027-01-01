#!/usr/bin/env bash
# Download photos for profiles already scraped, and keep catching up until the profile crawl finishes.
set -u
LOG=/workspace/gender_fb/crawl/photos_loop.log
echo "=== PHOTO LOOP START $(date -Is) ===" >> "$LOG"
while true; do
  python3 -u /workspace/gender_fb/scripts/crawl_fb.py photos --max-per-person 2 --rate 1.5 --only-labeled >> "$LOG" 2>&1
  rc=$?
  echo "[loop] photos pass exit=$rc $(date -Is)" >> "$LOG"
  if ! ps -p 409232 >/dev/null 2>&1 && ! pgrep -f "crawl_fb.py profiles" >/dev/null 2>&1; then
    # one final pass after profiles are done
    python3 -u /workspace/gender_fb/scripts/crawl_fb.py photos --max-per-person 2 --rate 2.0 --only-labeled >> "$LOG" 2>&1
    echo "[loop] final pass done $(date -Is)" >> "$LOG"
    break
  fi
  sleep 20
done
echo "=== PHOTO LOOP DONE $(date -Is) ===" >> "$LOG"
