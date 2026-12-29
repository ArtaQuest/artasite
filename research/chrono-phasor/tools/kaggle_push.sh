#!/usr/bin/env bash
# kaggle_push.sh - manager-side helper for the chrono-phasor lane.
#
# Push a Kaggle kernel directory under one of the three Kaggle accounts, or check
# that an account authenticates. Each call uses a private temporary
# KAGGLE_CONFIG_DIR that holds only the chosen account's key as kaggle.json, so
# accounts never share credentials and the default ~/.kaggle config is untouched.
#
# Usage:
#   kaggle_push.sh check <account>              # auth check + weekly GPU/TPU quota
#   kaggle_push.sh push  <account> <kernel_dir> # kaggle kernels push -p <kernel_dir>
#   kaggle_push.sh status <account> <owner/kernel-slug>
#   kaggle_push.sh output <account> <owner/kernel-slug> <dest_dir>
#
# <account> is one of: arash0ash, ashranet, artafather
# Keys are read from ${KAGGLE_KEYS_DIR:-/home/box/.kaggle}/kaggle.<account>.json
# and are never printed.
#
# Environment:
#   KAGGLE_BIN       kaggle executable (default: kaggle on PATH, else /workspace/.kbvenv/bin/kaggle)
#   KAGGLE_KEYS_DIR  directory holding kaggle.<account>.json

set -euo pipefail

KEYS_DIR="${KAGGLE_KEYS_DIR:-/home/box/.kaggle}"
if [ -n "${KAGGLE_BIN:-}" ]; then
  KAGGLE="$KAGGLE_BIN"
elif command -v kaggle >/dev/null 2>&1; then
  KAGGLE="$(command -v kaggle)"
elif [ -x /workspace/.kbvenv/bin/kaggle ]; then
  KAGGLE=/workspace/.kbvenv/bin/kaggle
else
  echo "kaggle CLI not found; set KAGGLE_BIN" >&2
  exit 2
fi

usage() { sed -n '2,20p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

[ $# -ge 2 ] || usage
CMD="$1"; ACCOUNT="$2"; shift 2

case "$ACCOUNT" in
  arash0ash|ashranet|artafather) ;;
  *) echo "unknown account: $ACCOUNT (expected arash0ash, ashranet or artafather)" >&2; exit 2 ;;
esac

KEY="$KEYS_DIR/kaggle.$ACCOUNT.json"
if [ ! -f "$KEY" ]; then
  echo "key file for $ACCOUNT not found in $KEYS_DIR" >&2
  exit 2
fi

CFG=""
cleanup() {
  local rc=$?
  if [ -n "${CFG:-}" ] && [ -d "$CFG" ]; then
    rm -rf -- "$CFG" || true
  fi
  CFG=""
  return "$rc"
}
on_signal() {
  local sig="$1"
  cleanup
  trap - "$sig" EXIT
  kill -s "$sig" "$$"
}
trap cleanup EXIT
trap 'on_signal INT' INT
trap 'on_signal TERM' TERM

CFG="$(mktemp -d)"
chmod 700 "$CFG"
install -m 600 -- "$KEY" "$CFG/kaggle.json"
export KAGGLE_CONFIG_DIR="$CFG"

case "$CMD" in
  check)
    if "$KAGGLE" kernels list --mine -p 1 >/dev/null 2>&1; then
      echo "$ACCOUNT: auth success"
    else
      echo "$ACCOUNT: auth FAIL"
      exit 1
    fi
    "$KAGGLE" quota 2>/dev/null || echo "$ACCOUNT: quota unavailable"
    ;;
  push)
    [ $# -eq 1 ] || usage
    DIR="$1"
    [ -f "$DIR/kernel-metadata.json" ] || { echo "$DIR/kernel-metadata.json missing" >&2; exit 2; }
    if grep -rIlE '(hf_[A-Za-z0-9]{30,})|("key"[[:space:]]*:[[:space:]]*"[0-9a-f]{32}")' "$DIR" >/dev/null 2>&1; then
      echo "refusing to push: $DIR appears to contain a token or Kaggle key" >&2
      exit 3
    fi
    echo "pushing $DIR as $ACCOUNT"
    "$KAGGLE" kernels push -p "$DIR"
    ;;
  status)
    [ $# -eq 1 ] || usage
    "$KAGGLE" kernels status "$1"
    ;;
  output)
    [ $# -eq 2 ] || usage
    mkdir -p "$2"
    "$KAGGLE" kernels output "$1" -p "$2"
    ;;
  *)
    usage
    ;;
esac
