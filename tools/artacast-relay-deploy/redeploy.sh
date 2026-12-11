#!/usr/bin/env bash
# One-command redeploy from GitHub main with timer-race protection, zero-secret-clobber, and automatic rollback.
# Usage: sudo artacast-redeploy [--branch main] [--force]
set -euo pipefail

if [[ "$(id -u)" -ne 0 ]]; then
  echo "Run as root (sudo artacast-redeploy)." >&2
  exit 1
fi

BRANCH="main"
FORCE=0
while [[ $# -gt 0 ]]; do
  case "$1" in
    --branch) BRANCH="$2"; shift 2 ;;
    --force) FORCE=1; shift ;;
    *) echo "Unknown flag: $1" >&2; exit 2 ;;
  esac
done

REPO_DIR="/opt/artacast/repo"
VENV_DIR="/opt/artacast/venv"
BIN_DIR="/opt/artacast/bin"
LOCK_FILE="/run/artacast/redeploy.lock"
SHOW_LOCK="/run/artacast/show.lock"

mkdir -p /run/artacast
exec 9>"$LOCK_FILE"
if ! flock -n 9; then
  echo "[redeploy] another redeploy is already running" >&2
  exit 1
fi

PREV_SHA="$(git -C "$REPO_DIR" rev-parse HEAD)"
echo "[redeploy] current HEAD=${PREV_SHA}; fetching origin/${BRANCH}..."
git -C "$REPO_DIR" fetch --prune origin "$BRANCH"
NEW_SHA="$(git -C "$REPO_DIR" rev-parse "origin/${BRANCH}")"

if [[ "$PREV_SHA" == "$NEW_SHA" && "$FORCE" -eq 0 ]]; then
  echo "[redeploy] already at ${NEW_SHA}; pass --force to resync and restart"
  exit 0
fi

# Stop scheduler timer BEFORE draining show.lock so no new episode can fire mid-deploy
systemctl stop artacast-scheduler.timer || true
trap 'systemctl start artacast-scheduler.timer || true' EXIT

if [[ "$FORCE" -eq 0 && -f "$SHOW_LOCK" ]]; then
  echo "[redeploy] waiting for active episode to finish..."
  if ! flock -w 960 "$SHOW_LOCK" true; then
    echo "[redeploy] episode still active after 16m; aborting (use --force to interrupt)" >&2
    exit 1
  fi
fi

sync_artifacts() {
  local deploy_dir="${REPO_DIR}/tools/artacast-relay-deploy"
  install -m 0755 -o root -g root "${deploy_dir}/bin/artacast-stream-runner.py" "${BIN_DIR}/artacast-stream-runner.py"
  install -m 0755 -o root -g root "${deploy_dir}/bin/artacast-show-runner.py" "${BIN_DIR}/artacast-show-runner.py"
  install -m 0755 -o root -g root "${deploy_dir}/bin/artacast-postprod-runner.py" "${BIN_DIR}/artacast-postprod-runner.py"
  install -m 0755 -o root -g root "${deploy_dir}/bin/healthcheck.sh" "${BIN_DIR}/healthcheck.sh"
  install -m 0755 -o root -g root "${deploy_dir}/redeploy.sh" /usr/local/bin/artacast-redeploy
  install -m 0644 -o root -g root "${deploy_dir}/etc/50-artacast.rules" /etc/polkit-1/rules.d/50-artacast.rules
  install -m 0644 -o root -g root "${deploy_dir}/etc/logrotate-artacast" /etc/logrotate.d/artacast
  install -m 0644 -o root -g root "${deploy_dir}/etc/journald-artacast.conf" /etc/systemd/journald.conf.d/artacast.conf

  for unit in \
    artacast-stream.service \
    artacast-show.service \
    artacast-audience.service \
    artacast-postprod@.service \
    artacast-scheduler.service \
    artacast-scheduler.timer \
    artacast-healthcheck.service \
    artacast-healthcheck.timer; do
    install -m 0644 -o root -g root "${deploy_dir}/systemd/${unit}" "/etc/systemd/system/${unit}"
  done

  if [[ ! -f /etc/artacast/audience.env && -f "${deploy_dir}/etc/audience.env.example" ]]; then
    install -m 0600 -o root -g root "${deploy_dir}/etc/audience.env.example" /etc/artacast/audience.env
  fi

  for f in /etc/artacast/*.env; do
    [[ -f "$f" ]] && chown root:root "$f" && chmod 0600 "$f"
  done

  "${VENV_DIR}/bin/pip" install --quiet numpy matplotlib scipy aiohttp
  if [[ -f "${REPO_DIR}/tools/artacast-live-show/requirements.txt" ]]; then
    "${VENV_DIR}/bin/pip" install --quiet -r "${REPO_DIR}/tools/artacast-live-show/requirements.txt"
  fi
  if [[ -f "${REPO_DIR}/tools/artacast-live-show/package.json" ]]; then
    npm --prefix "${REPO_DIR}/tools/artacast-live-show" ci --omit=dev --silent || npm --prefix "${REPO_DIR}/tools/artacast-live-show" install --omit=dev --silent
  fi
  chown -R artacast:artacast "$REPO_DIR" "$VENV_DIR"
  systemctl daemon-reload
  systemctl restart polkit || true
}

rollback() {
  echo "[redeploy] ROLLING BACK to ${PREV_SHA}..." >&2
  git -C "$REPO_DIR" reset --hard "$PREV_SHA"
  sync_artifacts
  systemctl restart artacast-stream.service artacast-healthcheck.timer
  exit 1
}

git -C "$REPO_DIR" checkout "$BRANCH"
git -C "$REPO_DIR" reset --hard "$NEW_SHA"
sync_artifacts

# The health check requires the scheduler timer to be active. Start it before
# the check, or a healthy deploy looks failed and rolls back.
systemctl enable artacast-scheduler.timer
systemctl start artacast-scheduler.timer
systemctl restart artacast-stream.service artacast-healthcheck.timer
# Give the RTMPS handshake and the first FFmpeg progress frame a head start.
# healthcheck --post-deploy polls stream-status.json for up to 20s.
sleep 5
if ! "${BIN_DIR}/healthcheck.sh" --post-deploy; then
  rollback
fi

echo "[redeploy] SUCCESS: deployed ${NEW_SHA} (previous ${PREV_SHA})"
