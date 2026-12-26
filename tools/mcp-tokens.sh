#!/usr/bin/env bash
# Mint the six Neon tokens for the ArtaSite MCP server (wp-content/plugins/aquest/src/Mcp.php, docs/MCP.md).
#
#   tools/mcp-tokens.sh              # mint A–F (keeps any letter already in the file)
#   tools/mcp-tokens.sh --only F     # mint or keep ONLY letter F; preserves all other lines byte-for-byte
#   tools/mcp-tokens.sh --rotate     # mint all six again
#   tools/mcp-tokens.sh --hashes     # print the hashes line for the tokens already in the file
#
# WARNING: Running without --only on a missing file mints all six tokens A–F afresh, which would
# invalidate existing working tokens if pasted over MCP_NEON_TOKEN_HASHES. To add a single Neon
# without touching existing A–E tokens, run --only <LETTER> against the existing token file.
#
# Tokens go ONLY to $MCP_ENV_FILE (default /home/box/.secrets/artasite-mcp.env, umask 077, mode 600) as
# ARTASITE_MCP_TOKEN_A … _F. The script prints just the SHA-256 hashes line to paste into wp-admin →
# AQ Security → MCP_NEON_TOKEN_HASHES — a hash of a 256-bit random token reveals nothing. It never prints
# a token. Each Neon's connector URL is https://artaquest.com/wp-json/aq/v1/mcp/<its token>.
set -euo pipefail
FILE="${MCP_ENV_FILE:-/home/box/.secrets/artasite-mcp.env}"
MODE=""
ONLY=""
if [ "$#" -eq 0 ]; then
  MODE=""
elif [ "$#" -eq 1 ] && { [ "$1" = "--rotate" ] || [ "$1" = "--hashes" ]; }; then
  MODE="$1"
elif [ "$#" -eq 2 ] && [ "$1" = "--only" ]; then
  MODE="--only"
  ONLY="$(printf '%s' "$2" | tr '[:lower:]' '[:upper:]')"
  if ! printf '%s' "$ONLY" | grep -qE '^[A-F]$'; then
    echo "usage: tools/mcp-tokens.sh [--rotate|--hashes|--only A..F]" >&2; exit 2
  fi
else
  echo "usage: tools/mcp-tokens.sh [--rotate|--hashes|--only A..F]" >&2; exit 2
fi
umask 077
CREATED_EMPTY=0
if [ "$MODE" = "--hashes" ]; then
  if [ ! -f "$FILE" ]; then
    echo "token file does not exist: $FILE — run without --hashes" >&2; exit 1
  fi
else
  if [ ! -s "$FILE" ]; then
    CREATED_EMPTY=1
  fi
  mkdir -p "$(dirname "$FILE")"
  touch "$FILE"; chmod 600 "$FILE"
fi
python3 - "$FILE" "$MODE" "$ONLY" "$CREATED_EMPTY" <<'PY'
import hashlib, os, re, secrets, sys
path, mode, only, created_empty = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4] == "1"
LETTERS = "ABCDEF"
raw_lines = []
cur = {}
with open(path, encoding="utf-8") as f:
    for line in f:
        raw_lines.append(line)
        m = re.match(r"^ARTASITE_MCP_TOKEN_([A-F])=([A-Za-z0-9_-]{32,128})\s*$", line.strip())
        if m:
            cur[m.group(1)] = m.group(2)

if mode == "--only":
    if only not in cur:
        cur[only] = secrets.token_urlsafe(32)
        out_lines = list(raw_lines)
        if not out_lines:
            out_lines.append("# ArtaSite MCP tokens (tools/mcp-tokens.sh). Never print, paste or commit these.\n")
        elif not out_lines[-1].endswith("\n"):
            out_lines[-1] = out_lines[-1] + "\n"
        out_lines.append(f"ARTASITE_MCP_TOKEN_{only}={cur[only]}\n")
        tmp = path + ".tmp"
        with open(tmp, "w", encoding="utf-8") as f:
            f.writelines(out_lines)
        os.chmod(tmp, 0o600)
        os.replace(tmp, path)
    present = [l for l in LETTERS if l in cur]
    absent = [l for l in LETTERS if l not in cur]
    if created_empty or absent:
        reason = "token file was missing or empty" if created_empty else "token file is missing letters " + ",".join(absent)
        print(
            f"WARNING: {reason} ({path}); printed MCP_NEON_TOKEN_HASHES is PARTIAL ({','.join(present)} only). "
            "Do NOT paste a partial line over MCP_NEON_TOKEN_HASHES if other Neons already have active tokens.",
            file=sys.stderr,
        )
    print("MCP_NEON_TOKEN_HASHES=" + ",".join(f"{l}:{hashlib.sha256(cur[l].encode()).hexdigest()}" for l in present))
    print("tokens: " + path + f" (--only {only}, preserved existing letters, mode 600)", file=sys.stderr)
    sys.exit(0)

if mode != "--hashes":
    for l in LETTERS:
        if mode == "--rotate" or l not in cur:
            cur[l] = secrets.token_urlsafe(32)
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write("# ArtaSite MCP tokens (tools/mcp-tokens.sh). Never print, paste or commit these.\n")
        for l in LETTERS:
            f.write(f"ARTASITE_MCP_TOKEN_{l}={cur[l]}\n")
    os.chmod(tmp, 0o600)
    os.replace(tmp, path)

missing = [l for l in LETTERS if l not in cur]
if missing:
    sys.exit("missing tokens for " + ",".join(missing) + " — run without --hashes (or use --only <LETTER>)")
print("MCP_NEON_TOKEN_HASHES=" + ",".join(f"{l}:{hashlib.sha256(cur[l].encode()).hexdigest()}" for l in LETTERS))
print("tokens: " + path + " (ARTASITE_MCP_TOKEN_A..F, mode 600)", file=sys.stderr)
PY
