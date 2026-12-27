#!/usr/bin/env bash
# Rebuild /home/box/.secrets/neon-google.env — the six Neon Google logins — on any machine that is
# logged in to GitHub as a user with write access to ArtaQuest/artasite (gh auth login as artafather or ArtaCEO).
#
#   tools/neon-creds.sh            # fetch from the AQ Security vault, write the file
#
# How: sends this machine's GitHub token (gh auth token) to GET /wp-json/aq/v1/secret/neon on
# artaquest.com, which checks it against the GitHub API (see Vault::rest_neon). The token travels only
# in an HTTPS Authorization header, fed to curl on stdin so it is never in a process listing; the
# passwords are parsed and written straight to the file (umask 077, mode 600) and are NEVER printed.
# Merge: a letter missing from the vault reply keeps the value already in the file (which may be stale
# if that login was removed or rotated in the vault), so a partial reply never drops a working login.
# The vault's value wins for every letter it does return.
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
  echo "neon-creds: gh is not logged in. Run 'gh auth login' as artafather or ArtaCEO first." >&2
  exit 2
fi

# Get the token first: inside a printf argument a failure would be masked and an empty bearer sent.
if ! tok="$(gh auth token 2>/dev/null)" || [ -z "$tok" ]; then
  echo "neon-creds: could not get a GitHub token ('gh auth token' failed or was empty). Run 'gh auth login' as artafather or ArtaCEO." >&2
  exit 2
fi

# Token goes to curl on stdin (-H @-), via the printf builtin: not in argv, not in a file.
resp="$(printf 'Authorization: Bearer %s\n' "$tok" \
  | curl -sS --max-time 30 --proto '=https' -H @- -H 'Accept: application/json' \
      -w $'\n%{http_code}' "$URL")" || { echo "neon-creds: could not reach $URL" >&2; exit 3; }
code="${resp##*$'\n'}"
body="${resp%$'\n'*}"

case "$code" in
  200) ;;
  401) echo "neon-creds: the vault saw no GitHub token (401)." >&2; exit 4 ;;
  403) echo "neon-creds: refused (403). The GitHub login must be on the allowlist (default artafather and ArtaCEO) and have write access to ArtaQuest/artasite." >&2; exit 4 ;;
  404) echo "neon-creds: the Neon logins are not stored in the vault (404). Ask Arash to add NEON_GOOGLE_U0..U5 in wp-admin → AQ Security." >&2; exit 5 ;;
  429) echo "neon-creds: rate limited (429): 5 requests per hour per IP, or 20 per hour overall. Wait up to an hour and retry." >&2; exit 6 ;;
  503) echo "neon-creds: the vault could not reach GitHub to check the token (503). Retry in a few minutes." >&2; exit 8 ;;
  *)   echo "neon-creds: unexpected HTTP $code from the vault." >&2; exit 7 ;;
esac

mkdir -p "$(dirname "$OUT")"
tmp="$(mktemp "$OUT.XXXXXX")"
trap 'rm -f "$tmp"' EXIT

# Parse + write in python; the body arrives on stdin, the passwords never touch argv or stdout.
printf '%s' "$body" | NEON_TMP="$tmp" NEON_OUT="$OUT" python3 -c '
import json, os, re, sys
LETTERS = "ABCDEF"
try:
    neons = json.load(sys.stdin)["neons"]
    if not isinstance(neons, dict):
        raise ValueError("neons is not an object")
    for L, n in neons.items():
        if L in LETTERS and len(L) == 1 and not (isinstance(n, dict) and isinstance(n.get("email"), str) and isinstance(n.get("password"), str) and n["password"]):
            raise ValueError("bad entry")
except Exception:
    print("neon-creds: the vault reply was not the expected JSON.", file=sys.stderr); sys.exit(7)

def q(v):  # single-quote for sh: safe to "source" whatever the password contains
    return "\x27" + str(v).replace("\x27", "\x27\\\x27\x27") + "\x27"

NOTE = "Needs 2-Step phone approval: ask Arash to tap Yes on his Galaxy Z Flip7; do not click Try another way"
MARK = "# ── Browser /u/N mapping"
keep = ""
old = ""
try:  # keep a mapping block a previous manager recorded, and old values for the merge
    old = open(os.environ["NEON_OUT"], encoding="utf-8").read()
    if MARK in old:
        keep = old[old.index(MARK):].rstrip("\n") + "\n"
except OSError:
    pass
if not keep:
    keep = (MARK + " (emails only, never passwords) ──\n"
            "# N follows sign-in order in the one main box browser; confirm each in the account switcher.\n"
            "# 2026-12-13: /u/0 = D, /u/1 = E, /u/2 = C, /u/3 = A, /u/4 = B (plus F)\n"
            "# Fill in below after signing in:\n")

Q = chr(39)
DQ = chr(34)
ESCQ = Q + chr(92) + Q + Q  # how a single quote is written inside a single-quoted shell word

def unq(text):
    """Decode one shell word made of single-quoted, double-quoted, or backslash-escaped pieces; None if malformed."""
    out, i, n, started = [], 0, len(text), False
    while i < n:
        c = text[i]
        if c == Q:
            j = text.find(Q, i + 1)
            if j < 0:
                return None
            out.append(text[i + 1:j]); i = j + 1; started = True
        elif c == DQ:
            i += 1; started = True
            while i < n and text[i] != DQ:
                if text[i] == chr(92) and i + 1 < n and text[i + 1] in (DQ, chr(92), "$", "`", "\n"):
                    if text[i + 1] != "\n":
                        out.append(text[i + 1])
                    i += 2
                else:
                    out.append(text[i]); i += 1
            if i >= n:
                return None
            i += 1
        elif c == chr(92):
            if i + 1 >= n:
                return None
            out.append(text[i + 1]); i += 2; started = True
        elif c in " \t\r":
            return None
        else:
            out.append(c); i += 1; started = True
    return "".join(out) if started else None

def oldpairs():
    """NAME -> raw text of complete NEON_* assignments in the old file (values may span lines)."""
    res, unparsed, lines, i = {}, set(), old.splitlines(keepends=True), 0
    while i < len(lines):
        line = lines[i]
        m = re.match(r"^(?:export[ \t]+)?(NEON_[A-Z0-9_]+)=(.*)$", line, re.S)
        if m:
            name, val = m.group(1), m.group(2)
            j = i
            while unq(val.rstrip("\r\n")) is None and j + 1 < len(lines):
                j += 1; val += lines[j]
            if unq(val.rstrip("\r\n")) is not None:
                res[name] = val.rstrip("\r\n")
                i = j
            else:
                lm = re.match(r"^NEON_([A-F])_(?:EMAIL|PASSWORD)$", name)
                if lm:
                    unparsed.add(lm.group(1))
        i += 1
    for L in unparsed:
        res.pop("NEON_%s_EMAIL" % L, None)
        res.pop("NEON_%s_PASSWORD" % L, None)
    return res, unparsed

OLD, UNPARSED = oldpairs()

def oldval(name):
    return OLD.get(name)

lines = ["# Neon Google logins. Mode 600. NEVER print, echo, log or commit these values.",
         "# Rebuilt by tools/neon-creds.sh from the AQ Security vault. See docs/HANDOFF-ARTACAST.md §7.1.", ""]
got, kept_old = [], []
for L in LETTERS:
    n = neons.get(L)
    if n:
        lines.append("NEON_%s_EMAIL=%s" % (L, q(n["email"])))
        lines.append("NEON_%s_PASSWORD=%s" % (L, q(n["password"])))
        got.append((L, n["email"])); continue
    oe, op = oldval("NEON_%s_EMAIL" % L), oldval("NEON_%s_PASSWORD" % L)
    if oe is not None and op is not None and op not in ("", "''", '""'):
        lines.append("NEON_%s_EMAIL=%s" % (L, oe))   # verbatim: already quoted as it was written
        lines.append("NEON_%s_PASSWORD=%s" % (L, op))
        kept_old.append(L); continue
    if L in UNPARSED:
        print("neon-creds: refusing to overwrite: could not parse existing NEON_%s_* entry (not in the vault reply)." % L, file=sys.stderr)
        sys.exit(9)
    if oldval("NEON_%s_EMAIL" % L) or oldval("NEON_%s_PASSWORD" % L):
        print("neon-creds: refusing to overwrite: incomplete existing NEON_%s_* entry (not in the vault reply)." % L, file=sys.stderr)
        sys.exit(9)
    lines.append("# NEON_%s_* is not in the vault" % L)
lines += ["NEON_C_NOTE=" + q(NOTE), "", keep.rstrip("\n")]
with open(os.environ["NEON_TMP"], "w", encoding="utf-8") as f:
    f.write("\n".join(lines) + "\n")
for L, e in got:
    print("  Neon %s  %s" % (L, e))
for L in kept_old:
    print("  Neon %s  (kept from the existing file; not in the vault reply; may be stale)" % L)
missing = [L for L in LETTERS if L not in dict(got) and L not in kept_old]
if missing:
    print("neon-creds: NOT in the vault: " + ", ".join(missing), file=sys.stderr)
' || exit $?

chmod 600 "$tmp"
mv -f "$tmp" "$OUT"
trap - EXIT
echo "neon-creds: wrote $OUT (mode 600). Passwords not shown."
