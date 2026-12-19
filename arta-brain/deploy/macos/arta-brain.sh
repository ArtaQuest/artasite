#!/bin/bash
# Arta brain on macOS — no browser, no VNC, no git checkout. Everything lives in ~/ArtaBrain:
#
#   ~/ArtaBrain/app/             the built daemon (dist/ + package.json + lock; `npm ci --omit=dev`)
#   ~/ArtaBrain/env              settings, mode 600 (template: app/deploy/env.example)
#   ~/ArtaBrain/state/           pace counters, keypool state, heartbeat
#   ~/ArtaBrain/logs/            launchd stdout/stderr
#
#   arta-brain.sh check          settings (names only), site + token, Gemini key pool & model; sends no prompt
#   arta-brain.sh install-agent  write ~/Library/LaunchAgents/com.artaquest.arta-brain.plist (NOT loaded; disabled);
#                                the agent runs under `caffeinate -i -s`, so the Mac stays awake while Arta runs
#   arta-brain.sh start|stop     enable + load the agent (KeepAlive) | unload + disable it
#   arta-brain.sh restart|status|logs
#   arta-brain.sh run            what launchd runs (foreground daemon)
set -euo pipefail

ROOT="${ARTA_HOME:-$HOME/ArtaBrain}"
APP="$ROOT/app"
ENV_FILE="$ROOT/env"
LABEL="com.artaquest.arta-brain"
PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"
DOMAIN="gui/$(id -u)"
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin"

load_env() {
  [ -f "$ENV_FILE" ] || { echo "✗ $ENV_FILE is missing"; exit 1; }
  chmod 600 "$ENV_FILE"
  set -a; . "$ENV_FILE"; set +a
  export ARTA_STATE_DIR="${ARTA_STATE_DIR:-$ROOT/state}"
}

loaded() { launchctl print "$DOMAIN/$LABEL" >/dev/null 2>&1; }

case "${1:-}" in
  run)
    load_env
    mkdir -p "$ARTA_STATE_DIR" "$ROOT/logs"
    exec node "$APP/dist/src/main.js" run
    ;;
  check)
    load_env
    exec node "$APP/dist/src/main.js" check
    ;;
  install-agent)
    mkdir -p "$HOME/Library/LaunchAgents" "$ROOT/logs"
    cat > "$PLIST" <<PLISTEOF
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>$LABEL</string>
  <key>ProgramArguments</key>
  <array>
    <string>/usr/bin/caffeinate</string>
    <string>-i</string>
    <string>-s</string>
    <string>/bin/bash</string>
    <string>$APP/deploy/macos/arta-brain.sh</string>
    <string>run</string>
  </array>
  <key>RunAtLoad</key><true/>
  <key>KeepAlive</key><true/>
  <key>ThrottleInterval</key><integer>30</integer>
  <key>LimitLoadToSessionType</key><string>Aqua</string>
  <key>ProcessType</key><string>Interactive</string>
  <key>WorkingDirectory</key><string>$ROOT</string>
  <key>StandardOutPath</key><string>$ROOT/logs/arta-brain.log</string>
  <key>StandardErrorPath</key><string>$ROOT/logs/arta-brain.err.log</string>
</dict>
</plist>
PLISTEOF
    plutil -lint "$PLIST"
    launchctl disable "$DOMAIN/$LABEL"
    echo "✓ wrote $PLIST (not loaded, disabled until: $0 start)"
    ;;
  start)
    [ -f "$PLIST" ] || { echo "✗ no $PLIST — run: $0 install-agent"; exit 1; }
    launchctl enable "$DOMAIN/$LABEL"
    loaded || launchctl bootstrap "$DOMAIN" "$PLIST"
    echo "✓ started — logs: $0 logs"
    ;;
  stop)
    launchctl disable "$DOMAIN/$LABEL"
    launchctl bootout "$DOMAIN/$LABEL" 2>/dev/null && echo "✓ stopped" || echo "(not running)"
    ;;
  restart)   launchctl kickstart -k "$DOMAIN/$LABEL" ;;
  status)    if loaded; then launchctl print "$DOMAIN/$LABEL" | grep -E "state =|pid =|last exit code" || true; else echo "not loaded"; fi ;;
  logs)      exec tail -n 60 -f "$ROOT/logs/arta-brain.log" "$ROOT/logs/arta-brain.err.log" ;;
  *)         awk 'NR > 1 && /^set -euo/ { exit } NR > 1' "$0"; exit 2 ;;
esac
