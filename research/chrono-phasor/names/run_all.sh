#!/usr/bin/env bash
# Rebuild the name study. Uses /workspace/cp_work/clean/clean_people.csv (keep_final) automatically if it exists.
set -euo pipefail
cd "$(dirname "$0")"
PY=../venv/bin/python
TAG=${1:-preliminary}
$PY build_table.py
$PY filter_names.py "${@:2}"
$PY analyze_names.py --tag "$TAG"
