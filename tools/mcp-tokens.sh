#!/usr/bin/env bash
# Mint the five Neon tokens for the ArtaSite MCP server (wp-content/plugins/aquest/src/Mcp.php, docs/MCP.md).
#
#   tools/mcp-tokens.sh            # mint A–E (keeps any letter already in the file)
#   tools/mcp-tokens.sh --rotate   # mint all five again
#   tools/mcp-tokens.sh --hashes   # print the hashes line for the tokens already in the file
#
# Tokens go ONLY to $MCP_ENV_FILE (default /home/box/.secrets/artasite-mcp.env, umask 077, mode 600) as
# ARTASITE_MCP_TOKEN_A … _E. The script prints just the SHA-256 hashes line to paste into wp-admin →
# AQ Security → MCP_NEON_TOKEN_HASHES — a hash of a 256-bit random token reveals nothing. It never prints
# a token. Each Neon's connector URL is https://artaquest.com/wp-json/aq/v1/mcp/<its token>.
set -euo pipefail
FILE="${MCP_ENV_FILE:-/home/box/.secrets/artasite-mcp.env}"
MODE="${1:-}"
if [ "$#" -gt 1 ] || { [ -n "$MODE" ] && [ "$MODE" != "--rotate" ] && [ "$MODE" != "--hashes" ]; }; then
  echo "usage: tools/mcp-tokens.sh [--rotate|--hashes]" >&2; exit 2
fi
umask 077
if [ "$MODE" = "--hashes" ]; then
  if [ ! -f "$FILE" ]; then
    echo "token file does not exist: $FILE — run without --hashes" >&2; exit 1
  fi
else
  mkdir -p "$(dirname "$FILE")"
  touch "$FILE"; chmod 600 "$FILE"
fi
python3 - "$FILE" "$MODE" <<'PY'
import hashlib, os, re, secrets, sys
path, mode = sys.argv[1], sys.argv[2]
cur = {}
for line in open(path, encoding="utf-8"):
    m = re.match(r"^ARTASITE_MCP_TOKEN_([A-E])=([A-Za-z0-9_-]{32,128})\s*$", line.strip())
    if m:
        cur[m.group(1)] = m.group(2)
if mode != "--hashes":
    for l in "ABCDE":
        if mode == "--rotate" or l not in cur:
            cur[l] = secrets.token_urlsafe(32)
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write("# ArtaSite MCP tokens (tools/mcp-tokens.sh). Never print, paste or commit these.\n")
        for l in "ABCDE":
            f.write(f"ARTASITE_MCP_TOKEN_{l}={cur[l]}\n")
    os.chmod(tmp, 0o600)
    os.replace(tmp, path)
missing = [l for l in "ABCDE" if l not in cur]
if missing:
    sys.exit("missing tokens for " + ",".join(missing) + " — run without --hashes")
print("MCP_NEON_TOKEN_HASHES=" + ",".join(f"{l}:{hashlib.sha256(cur[l].encode()).hexdigest()}" for l in "ABCDE"))
print("tokens: " + path + " (ARTASITE_MCP_TOKEN_A..E, mode 600)", file=sys.stderr)
PY
