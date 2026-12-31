#!/usr/bin/env bash
set -euo pipefail
LOG=/workspace/gender_fb/crawl/crawl.log
echo "=== CRAWL START $(date -Is) ===" | tee -a "$LOG"
python3 -u /workspace/gender_fb/scripts/crawl_fb.py discover --max-names 2500 --rate 2.5 2>&1 | tee -a "$LOG"
echo "=== DISCOVER DONE $(date -Is) ===" | tee -a "$LOG"
python3 -u /workspace/gender_fb/scripts/crawl_fb.py profiles --max-profiles 16000 --rate 2.5 2>&1 | tee -a "$LOG"
echo "=== PROFILES DONE $(date -Is) ===" | tee -a "$LOG"
python3 -u /workspace/gender_fb/scripts/crawl_fb.py photos --max-per-person 2 --rate 6.0 --only-labeled 2>&1 | tee -a "$LOG"
echo "=== ALL CRAWL DONE $(date -Is) ===" | tee -a "$LOG"
