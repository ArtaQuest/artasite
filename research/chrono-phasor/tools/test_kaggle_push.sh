#!/usr/bin/env bash
# test_kaggle_push.sh - verify temporary KAGGLE_CONFIG_DIR cleanup and exit codes.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$SCRIPT_DIR/kaggle_push.sh"

TMP="$(mktemp -d)"
trap 'rm -rf -- "$TMP"' EXIT

KEYS_DIR="$TMP/keys"
mkdir -p "$KEYS_DIR"
printf '{"username":"testuser","key":"not-a-real-key"}\n' > "$KEYS_DIR/kaggle.arash0ash.json"
chmod 600 "$KEYS_DIR/kaggle.arash0ash.json"

FAKE_KAGGLE="$TMP/fake_kaggle"
cat > "$FAKE_KAGGLE" <<'EOF'
#!/usr/bin/env bash
set -euo pipefail

file_mode() {
  if stat -c '%a' "$1" >/dev/null 2>&1; then
    stat -c '%a' "$1"
  else
    stat -f '%Lp' "$1"
  fi
}

printf '%s\n' "${KAGGLE_CONFIG_DIR:-}" > "$RECORD_FILE"
if [ -n "${PERM_FILE:-}" ] && [ -n "${KAGGLE_CONFIG_DIR:-}" ]; then
  dir_mode="$(file_mode "$KAGGLE_CONFIG_DIR")"
  key_mode="$(file_mode "$KAGGLE_CONFIG_DIR/kaggle.json")"
  printf '%s %s\n' "$dir_mode" "$key_mode" > "$PERM_FILE"
fi

case "${FAKE_MODE:-ok}" in
  ok) exit 0 ;;
  fail42) exit 42 ;;
  term) kill -TERM "$PPID"; exit 0 ;;
  int) kill -INT "$PPID"; exit 0 ;;
  *) exit 99 ;;
esac
EOF
chmod +x "$FAKE_KAGGLE"

fail() { echo "FAIL: $1" >&2; exit 1; }

run_case() {
  local name="$1" mode="$2" expected_rc="$3"
  shift 3
  local scratch="$TMP/scratch_$name"
  local rec="$TMP/rec_$name"
  local perms="$TMP/perms_$name"
  mkdir -p "$scratch"

  local rc=0
  TMPDIR="$scratch" KAGGLE_BIN="$FAKE_KAGGLE" KAGGLE_KEYS_DIR="$KEYS_DIR" \
    RECORD_FILE="$rec" PERM_FILE="$perms" FAKE_MODE="$mode" \
    bash "$SCRIPT" "$@" >/dev/null 2>&1 || rc=$?

  if [ "$rc" -ne "$expected_rc" ]; then
    fail "$name: expected exit code $expected_rc, got $rc"
  fi

  if [ -f "$rec" ]; then
    local cfg
    cfg="$(cat "$rec")"
    [ -n "$cfg" ] || fail "$name: KAGGLE_CONFIG_DIR was empty"
    [ ! -e "$cfg" ] || fail "$name: KAGGLE_CONFIG_DIR still exists ($cfg)"
  fi

  if [ -n "$(ls -A "$scratch")" ]; then
    fail "$name: leftover temp entries in $scratch"
  fi

  if [ "$name" = "normal_exit" ]; then
    local got_perms
    got_perms="$(cat "$perms")"
    [ "$got_perms" = "700 600" ] || fail "$name: expected modes '700 600', got '$got_perms'"
  fi

  echo "PASS: $name (rc=$rc)"
}

# 1. Normal exit (0) cleans up KAGGLE_CONFIG_DIR and creates 700 dir / 600 key.
run_case normal_exit ok 0 status arash0ash owner/slug

# 2. Subcommand error preserves exact non-zero exit code (42) and cleans up.
run_case error_exit fail42 42 status arash0ash owner/slug

# 3. Script validation error after mktemp (missing kernel-metadata.json -> 2) cleans up.
EMPTY_KERNEL="$TMP/empty_kernel"
mkdir -p "$EMPTY_KERNEL"
run_case missing_metadata ok 2 push arash0ash "$EMPTY_KERNEL"

# 4. SIGTERM cleans up KAGGLE_CONFIG_DIR and preserves signal exit code (143).
run_case sigterm term 143 status arash0ash owner/slug

# 5. SIGINT cleans up KAGGLE_CONFIG_DIR and preserves signal exit code (130).
run_case sigint int 130 status arash0ash owner/slug

echo "All kaggle_push.sh trap cleanup tests passed."
