#!/usr/bin/env bash
# Rebuild the final name study on the cleaned shared dataset. Runs one process at a time.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
PY=/workspace/cp_work/venv/bin/python
export OMP_NUM_THREADS=4 OPENBLAS_NUM_THREADS=4 MKL_NUM_THREADS=4
cd "$HERE"
if [ "$RUN_SOLVER" = "1" ]; then
  "$PY" -u solve_name_convex.py 1,1.5,2,2.5,3 0,0.1,1,10 main
fi
"$PY" -u build_name_targets.py
"$PY" -u run_names_convex.py --train-permutations 100
"$PY" -u name_tables.py
"$PY" -u render_names_report.py
