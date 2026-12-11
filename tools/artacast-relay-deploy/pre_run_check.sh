#!/usr/bin/env bash
set -euo pipefail

# Single-command pre-run readiness gate for the Azure artacast-relay VM.
# Verifies deploy env + keys + systemd units, required host binaries, free disk space
# on RECORDING_DIR, and artacast-stream.service liveness before run_e2e_automated.sh.
# Never prints secret values or performs live network calls.

# Bash only. dirname is not on PATH when the missing-binary test strips PATH
# to a stub directory, and a failed cd here would exit before FAIL [binaries].
_script_dir="${BASH_SOURCE[0]}"
_script_dir="${_script_dir%/*}"
if [[ "$_script_dir" == "${BASH_SOURCE[0]}" || -z "$_script_dir" ]]; then
  _script_dir="."
fi
SCRIPT_DIR="$(cd "$_script_dir" && pwd)"

RUNTIME_ENV_FILE="${RUNTIME_ENV_FILE:-${RELAY_ENV_FILE:-/etc/artacast/runtime.env}}"
YOUTUBE_ENV_FILE="${YOUTUBE_ENV_FILE:-/etc/artacast/youtube.env}"
E2E_ENV_FILE="${E2E_ENV_FILE:-/etc/artacast/e2e.env}"
GEMINI_KEYS_FILE="${GEMINI_KEYS_FILE:-${AI_ENV_FILE:-/etc/artacast/ai-keys.env}}"
SYSTEMD_DIR="${SYSTEMD_DIR:-$SCRIPT_DIR/systemd}"
VALIDATOR_SCRIPT="${PRE_RUN_VALIDATOR_SCRIPT:-$SCRIPT_DIR/validate_deploy_env.py}"

RECORDING_DIR="${RECORDING_DIR:-/var/lib/artacast/recordings}"
MIN_FREE_MB="${MIN_FREE_MB:-2048}"
SKIP_PERM_CHECK="${PRE_RUN_SKIP_PERM_CHECK:-0}"
SKIP_SYSTEMCTL="${PRE_RUN_SKIP_SYSTEMCTL:-0}"

# 1. Verify required host binaries on PATH
REQUIRED_BINS=(ffmpeg ffprobe curl python3)
for bin in "${REQUIRED_BINS[@]}"; do
  if ! command -v "$bin" >/dev/null 2>&1; then
    echo "FAIL [binaries]: required binary not found on PATH: ${bin}" >&2
    exit 1
  fi
done

# 2. Run validate_deploy_env.py against relay env, GEMINI_KEYS_FILE, and systemd dir
if [[ ! -f "$VALIDATOR_SCRIPT" ]]; then
  echo "FAIL [deploy_env]: validator script missing: ${VALIDATOR_SCRIPT}" >&2
  exit 1
fi

VALIDATOR_ARGS=(
  --env-file "$RUNTIME_ENV_FILE"
  --keys-file "$GEMINI_KEYS_FILE"
  --systemd-dir "$SYSTEMD_DIR"
)
if [[ -n "${YOUTUBE_ENV_FILE}" && "${YOUTUBE_ENV_FILE}" != "${RUNTIME_ENV_FILE}" ]]; then
  if [[ -f "${YOUTUBE_ENV_FILE}" || "${YOUTUBE_ENV_FILE}" != "/etc/artacast/youtube.env" ]]; then
    VALIDATOR_ARGS+=(--extra-env-file "$YOUTUBE_ENV_FILE")
  elif [[ -f "/etc/artacast/youtube.env" ]]; then
    VALIDATOR_ARGS+=(--extra-env-file "/etc/artacast/youtube.env")
  fi
fi
if [[ -n "${E2E_ENV_FILE}" && -f "${E2E_ENV_FILE}" && "${E2E_ENV_FILE}" != "${RUNTIME_ENV_FILE}" ]]; then
  VALIDATOR_ARGS+=(--extra-env-file "$E2E_ENV_FILE")
fi
if [[ "$SKIP_PERM_CHECK" == "1" ]]; then
  VALIDATOR_ARGS+=(--skip-perm-check)
fi

VAL_RC=0
VAL_OUT="$(python3 "$VALIDATOR_SCRIPT" "${VALIDATOR_ARGS[@]}" 2>&1)" || VAL_RC=$?
if [[ "$VAL_RC" -ne 0 ]]; then
  echo "FAIL [deploy_env]: validate_deploy_env.py failed (exit ${VAL_RC}):" >&2
  printf '%s\n' "$VAL_OUT" | sed 's/^/  /' >&2
  exit 1
fi

# 3. Verify free disk space on RECORDING_DIR (walk up to nearest existing parent if needed)
if ! [[ "$MIN_FREE_MB" =~ ^[0-9]+$ ]]; then
  echo "FAIL [disk_space]: MIN_FREE_MB must be a non-negative integer (got '${MIN_FREE_MB}')" >&2
  exit 1
fi

CHECK_PATH="$RECORDING_DIR"
while [[ ! -e "$CHECK_PATH" && "$CHECK_PATH" != "/" ]]; do
  _trimmed="${CHECK_PATH%/}"
  _parent="${_trimmed%/*}"
  if [[ -z "$_parent" || "$_parent" == "$_trimmed" ]]; then
    CHECK_PATH="/"
  else
    CHECK_PATH="$_parent"
  fi
done

if [[ ! -e "$CHECK_PATH" ]]; then
  echo "FAIL [disk_space]: unable to resolve existing mount path for RECORDING_DIR=${RECORDING_DIR}" >&2
  exit 1
fi

AVAIL_MB="$(python3 -c '
import os, sys
st = os.statvfs(sys.argv[1])
print((st.f_bavail * st.f_frsize) // (1024 * 1024))
' "$CHECK_PATH")"

if [[ "$AVAIL_MB" -lt "$MIN_FREE_MB" ]]; then
  echo "FAIL [disk_space]: insufficient free disk space on ${RECORDING_DIR} (mount=${CHECK_PATH}): ${AVAIL_MB} MB available < ${MIN_FREE_MB} MB required" >&2
  exit 1
fi

# 4. Verify artacast-stream.service is active (unless skipped for offline CI)
if [[ "$SKIP_SYSTEMCTL" != "1" ]]; then
  if ! command -v systemctl >/dev/null 2>&1; then
    echo "FAIL [systemd_service]: systemctl not found on PATH (set PRE_RUN_SKIP_SYSTEMCTL=1 to skip)" >&2
    exit 1
  fi
  if ! systemctl is-active --quiet artacast-stream.service; then
    echo "FAIL [systemd_service]: artacast-stream.service is not active" >&2
    exit 1
  fi
fi

echo "PASS [pre_run_check]: env/units valid, binaries ok, disk=${AVAIL_MB}MB>=${MIN_FREE_MB}MB, service=$( [[ "$SKIP_SYSTEMCTL" == "1" ]] && echo skipped || echo active )"
exit 0
