#!/usr/bin/env bash
set -euo pipefail

# Wrapper that loads protected 0600 env files and runs tools/cast_gate_check.py
# without exposing any secrets on command lines.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_ARGS=()
for f in /etc/artacast/e2e.env /etc/artacast/ai-keys.env /etc/artacast/youtube.env /etc/artacast/runtime.env; do
  if [[ -f "$f" ]]; then
    ENV_ARGS+=(--env-file "$f")
  fi
done

exec python3 "$SCRIPT_DIR/cast_gate_check.py" "${ENV_ARGS[@]}" "$@"
