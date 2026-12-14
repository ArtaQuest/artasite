#!/usr/bin/env bash
# Rebuild /home/box/.secrets/neon-google.env — the five Neon Google logins — on any machine that is
# logged in to GitHub as a user with write access to ArtaQuest/artasite (gh auth login as artafather).
#
#   tools/neon-creds.sh            # fetch from the AQ Security vault, write the file
#
# How: sends this machine's GitHub token (gh auth token) to GET /wp-json/aq/v1/secret/neon on
# artaquest.com, which checks it against the GitHub API (see Vault::rest_neon). The token travels only
# in an HTTPS Authorization header, fed to curl on stdin so it is never in a process listing; the
# passwords are parsed and written straight to the file (umask 077, mode 600) and are NEVER printed.
# Output is emails and status only.
#
# Env overrides (rarely needed): NEON_CREDS_URL, NEON_ENV_FILE.
# Never print, echo, log or commit the file's values. Docs: docs/HANDOFF-ARTACAST.md §7.1.
set -euo pipefail
umask 077

URL="${NEON_CREDS_URL:-https://artaquest.com/wp-json/aq/v1/secret/neon}"
OUT="${NEON_ENV_FILE:-/home/box/.secrets/neon-google.env}"

for c in gh curl python3; do
  command -v "$c" >/dev/null 2>&1 || { echo "neon-creds: '$c' is not installed" >&2; exit 2; }
done

if ! gh auth status >/dev/null 2>&1; then
  echo "neon-creds: gh is not logged in. Run 'gh auth login' as artafather first." >&2
  exit 2
fi

# Token goes to curl on stdin (-H @-), via the printf builtin: not in argv, not in a file.
resp="$(printf 'Authorization: Bearer %s\n' "$(gh auth token)" \
  | curl -sS --max-time 30 --proto '=https' -H @- -H 'Accept: application/json' \
      -w $'\n%{http_code}' "$URL")" || { echo "neon-creds: could not reach $URL" >&2; exit 3; }
code="${resp##*$'\n'}"
body="${resp%$'\n'*}"

case "$code" in
  200) ;;
  401) echo "neon-creds: the vault saw no GitHub token (401)." >&2; exit 4 ;;
  403) echo "neon-creds: refused (403). The GitHub login must be on the allowlist (default artafather) and have write access to ArtaQuest/artasite." >&2; exit 4 ;;
  404) echo "neon-creds: the Neon logins are not stored in the vault (404). Ask Arash to add NEON_GOOGLE_U0..U4 in wp-admin → AQ Security." >&2; exit 5 ;;
  429) echo "neon-creds: rate limited (429): 5 requests per hour per IP. Wait and retry." >&2; exit 6 ;;
  *)   echo "neon-creds: unexpected HTTP $code from the vault." >&2; exit 7 ;;
esac

mkdir -p "$(dirname "$OUT")"
tmp="$(mktemp "$OUT.XXXXXX")"
trap 'rm -f "$tmp"' EXIT

# Parse + write in python; the body arrives on stdin, the passwords never touch argv or stdout.
printf '%s' "$body" | NEON_TMP="$tmp" NEON_OUT="$OUT" python3 -c '
import json, os, sys
try:
    neons = json.load(sys.stdin)["neons"]
except Exception:
    print("neon-creds: the vault reply was not the expected JSON.", file=sys.stderr); sys.exit(7)

def q(v):  # single-quote for sh: safe to "source" whatever the password contains
    return "\x27" + str(v).replace("\x27", "\x27\\\x27\x27") + "\x27"

NOTE = "Needs 2-Step phone approval: ask Arash to tap Yes on his Galaxy Z Flip7; do not click Try another way"
MARK = "# ── Browser /u/N mapping"
keep = ""
try:  # keep a mapping block a previous manager recorded
    old = open(os.environ["NEON_OUT"], encoding="utf-8").read()
    if MARK in old:
        keep = old[old.index(MARK):].rstrip("\n") + "\n"
except OSError:
    pass
if not keep:
    keep = (MARK + " (emails only, never passwords) ──\n"
            "# N follows sign-in order in the one main box browser; confirm each in the account switcher.\n"
            "# 2026-12-13: /u/0 = D, /u/1 = E, /u/2 = C, /u/3 = A, /u/4 = B\n"
            "# Fill in below after signing in:\n")

lines = ["# Neon Google logins. Mode 600. NEVER print, echo, log or commit these values.",
         "# Rebuilt by tools/neon-creds.sh from the AQ Security vault. See docs/HANDOFF-ARTACAST.md §7.1.", ""]
got = []
for L in "ABCDE":
    n = neons.get(L)
    if not n:
        lines.append("# NEON_%s_* is not in the vault" % L); continue
    lines.append("NEON_%s_EMAIL=%s" % (L, q(n["email"])))
    lines.append("NEON_%s_PASSWORD=%s" % (L, q(n["password"])))
    got.append((L, n["email"]))
lines += ["NEON_C_NOTE=" + q(NOTE), "", keep.rstrip("\n")]
with open(os.environ["NEON_TMP"], "w", encoding="utf-8") as f:
    f.write("\n".join(lines) + "\n")
for L, e in got:
    print("  Neon %s  %s" % (L, e))
missing = [L for L in "ABCDE" if L not in dict(got)]
if missing:
    print("neon-creds: NOT in the vault: " + ", ".join(missing), file=sys.stderr)
' || exit $?

chmod 600 "$tmp"
mv -f "$tmp" "$OUT"
trap - EXIT
echo "neon-creds: wrote $OUT (mode 600). Passwords not shown."
