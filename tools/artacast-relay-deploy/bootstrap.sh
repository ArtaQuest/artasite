#!/usr/bin/env bash
# Idempotent Ubuntu 24.04 bootstrap for Azure VM artacast-relay (CPU-only, 24/7).
# Usage, on the VM, from a checkout of this repo:
#   sudo bash tools/artacast-relay-deploy/bootstrap.sh [github_repo_url] [branch]
# Then copy the *.env.example files to /etc/artacast/*.env, fill them, chmod 600,
# and start artacast-stream.service and artacast-scheduler.timer.
# Later updates: sudo /usr/local/bin/artacast-redeploy
set -euo pipefail

if [[ "$(id -u)" -ne 0 ]]; then
  echo "Run as root (sudo)." >&2
  exit 1
fi

REPO_URL="${1:-https://github.com/ArtaQuest/artasite.git}"
BRANCH="${2:-main}"
BASE_DIR="/opt/artacast"
REPO_DIR="${BASE_DIR}/repo"
VENV_DIR="${BASE_DIR}/venv"
BIN_DIR="${BASE_DIR}/bin"
ENV_DIR="/etc/artacast"

export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq \
  ca-certificates curl git ffmpeg jq logrotate polkitd \
  python3 python3-venv python3-pip python3-librtmp \
  fonts-dejavu-core nodejs npm

# Harden /proc so unprivileged users cannot inspect /proc/<pid>/cmdline of service processes
mount -o remount,hidepid=2,gid=adm /proc || true
if ! grep -qE '^proc[[:space:]]+/proc[[:space:]]+proc' /etc/fstab; then
  echo 'proc /proc proc defaults,hidepid=2,gid=adm 0 0' >> /etc/fstab
fi

# Dedicated unprivileged service user
if ! id -u artacast >/dev/null 2>&1; then
  useradd --system --home-dir "$BASE_DIR" --shell /usr/sbin/nologin --user-group artacast
fi

# Directories
mkdir -p \
  "$BASE_DIR" "$BIN_DIR" "$ENV_DIR" \
  /var/lib/artacast/state /var/lib/artacast/recordings /var/lib/artacast/postprod \
  /var/log/artacast /run/artacast
chown -R artacast:artacast /var/lib/artacast /var/log/artacast /run/artacast
chmod 750 "$ENV_DIR"
chown root:root "$ENV_DIR"

# Clone or update repo
if [[ ! -d "${REPO_DIR}/.git" ]]; then
  git clone --branch "$BRANCH" --single-branch "$REPO_URL" "$REPO_DIR"
else
  git -C "$REPO_DIR" fetch origin "$BRANCH"
  git -C "$REPO_DIR" checkout "$BRANCH"
  git -C "$REPO_DIR" reset --hard "origin/${BRANCH}"
fi
chown -R artacast:artacast "$REPO_DIR"

# Python virtualenv (CPU-only: numpy, matplotlib, scipy, aiohttp for live-show, rehearsal & pace charts)
if [[ ! -x "${VENV_DIR}/bin/python3" ]]; then
  python3 -m venv --system-site-packages "$VENV_DIR"
fi
"${VENV_DIR}/bin/pip" install --quiet --upgrade pip
"${VENV_DIR}/bin/pip" install --quiet numpy matplotlib scipy aiohttp
if [[ -f "${REPO_DIR}/tools/artacast-live-show/requirements.txt" ]]; then
  "${VENV_DIR}/bin/pip" install --quiet -r "${REPO_DIR}/tools/artacast-live-show/requirements.txt"
fi
if [[ -f "${REPO_DIR}/tools/artacast-live-show/package.json" ]]; then
  npm --prefix "${REPO_DIR}/tools/artacast-live-show" ci --omit=dev --silent || npm --prefix "${REPO_DIR}/tools/artacast-live-show" install --omit=dev --silent
fi
chown -R artacast:artacast "$VENV_DIR"

# Install runner binaries
DEPLOY_DIR="${REPO_DIR}/tools/artacast-relay-deploy"
install -m 0755 -o root -g root "${DEPLOY_DIR}/bin/artacast-stream-runner.py" "${BIN_DIR}/artacast-stream-runner.py"
install -m 0755 -o root -g root "${DEPLOY_DIR}/bin/artacast-show-runner.py" "${BIN_DIR}/artacast-show-runner.py"
install -m 0755 -o root -g root "${DEPLOY_DIR}/bin/artacast-postprod-runner.py" "${BIN_DIR}/artacast-postprod-runner.py"
install -m 0755 -o root -g root "${DEPLOY_DIR}/bin/healthcheck.sh" "${BIN_DIR}/healthcheck.sh"
install -m 0755 -o root -g root "${DEPLOY_DIR}/redeploy.sh" /usr/local/bin/artacast-redeploy

# Seed /etc/artacast/*.env templates without overwriting populated secrets,
# then append any required key that an older file does not yet declare.
ensure_env_key() {
  local file="$1"
  local key="$2"
  local placeholder="$3"
  if ! grep -Eq "^[[:space:]]*(export[[:space:]]+)?${key}=" "${file}"; then
    printf '%s=%s\n' "${key}" "${placeholder}" >> "${file}"
  fi
}

for name in ai-keys.env youtube.env runtime.env audience.env; do
  target="${ENV_DIR}/${name}"
  if [[ ! -f "$target" ]]; then
    install -m 0600 -o root -g root "${DEPLOY_DIR}/etc/${name}.example" "$target"
    echo "[bootstrap] created ${target} (populate secrets before starting stream)"
  fi
  chown root:root "$target"
  chmod 0600 "$target"
done

ensure_env_key "${ENV_DIR}/youtube.env" "YT_STREAM_KEY" "REPLACE_ME"
ensure_env_key "${ENV_DIR}/youtube.env" "YOUTUBE_STREAM_ID" "REPLACE_ME"
# Live model stays gemini-4-live, and only in runtime.env (not ai-keys.env).
ensure_env_key "${ENV_DIR}/runtime.env" "ARTACAST_LIVE_MODEL" "gemini-4-live"
ensure_env_key "${ENV_DIR}/runtime.env" "ARTACAST_RELAY_TOKEN" "REPLACE_ME"
ensure_env_key "${ENV_DIR}/runtime.env" "ARTACAST_TOKEN_CANER" "REPLACE_ME"
ensure_env_key "${ENV_DIR}/runtime.env" "ARTACAST_TOKEN_DURU" "REPLACE_ME"
ensure_env_key "${ENV_DIR}/runtime.env" "ARTACAST_TOKEN_MERT" "REPLACE_ME"

# Polkit rule, logrotate & journald caps
mkdir -p /etc/polkit-1/rules.d /etc/systemd/journald.conf.d
install -m 0644 -o root -g root "${DEPLOY_DIR}/etc/50-artacast.rules" /etc/polkit-1/rules.d/50-artacast.rules
install -m 0644 -o root -g root "${DEPLOY_DIR}/etc/logrotate-artacast" /etc/logrotate.d/artacast
install -m 0644 -o root -g root "${DEPLOY_DIR}/etc/journald-artacast.conf" /etc/systemd/journald.conf.d/artacast.conf
systemctl restart systemd-journald
systemctl restart polkit || true

# Systemd units
for unit in \
  artacast-stream.service \
  artacast-show.service \
  artacast-audience.service \
  artacast-postprod@.service \
  artacast-scheduler.service \
  artacast-scheduler.timer \
  artacast-healthcheck.service \
  artacast-healthcheck.timer; do
  install -m 0644 -o root -g root "${DEPLOY_DIR}/systemd/${unit}" "/etc/systemd/system/${unit}"
done

systemctl daemon-reload
systemctl enable artacast-stream.service artacast-scheduler.timer artacast-healthcheck.timer

if grep -q 'REPLACE_ME' "${ENV_DIR}/youtube.env" "${ENV_DIR}/ai-keys.env" "${ENV_DIR}/audience.env"; then
  echo "[bootstrap] DONE. Populate /etc/artacast/ai-keys.env, /etc/artacast/youtube.env, and /etc/artacast/audience.env (chmod 600), then run:"
  echo "  sudo systemctl start artacast-stream.service artacast-scheduler.timer artacast-healthcheck.timer"
else
  systemctl restart artacast-stream.service artacast-scheduler.timer artacast-healthcheck.timer
  sleep 10
  "${BIN_DIR}/healthcheck.sh" --post-deploy
fi
