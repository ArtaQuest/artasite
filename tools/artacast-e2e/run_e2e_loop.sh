#!/usr/bin/env bash
set -euo pipefail

ENV_FILE="${E2E_ENV_FILE:-/etc/artacast/e2e.env}"
if [[ -f "$ENV_FILE" ]]; then
  set -a
  # shellcheck disable=SC1090
  source "$ENV_FILE"
  set +a
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
exec python3 "$SCRIPT_DIR/e2e_harness.py" --loop --retry-delay "${E2E_RETRY_DELAY:-60}" "$@"

