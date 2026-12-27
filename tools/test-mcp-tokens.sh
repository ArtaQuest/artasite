#!/usr/bin/env bash
# Hermetic test of tools/mcp-tokens.sh: temp env file, dummy tokens, no real secrets.
# Verifies A–F minting, --only F preserving A–E lines byte-for-byte, idempotency, --hashes,
# --rotate, partial/missing-file stderr warning, mode 600, and that plaintext tokens are never printed.
#
#   tools/test-mcp-tokens.sh
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
S="$HERE/mcp-tokens.sh"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
export MCP_ENV_FILE="$T/sec/artasite-mcp.env"
F="$MCP_ENV_FILE"

fails=0
pass() { echo "PASS  $1"; }
fail() { echo "FAIL  $1"; fails=$((fails + 1)); }
check() { if eval "$2"; then pass "$1"; else fail "$1"; fi; }
file_mode() { stat -c %a "$1" 2>/dev/null || stat -f %Lp "$1"; }

# 1) Pre-populated A–E file: --only F appends F and leaves A–E lines byte-identical
mkdir -p "$T/sec"
cat > "$F" <<'ENV'
# Custom header comment kept verbatim
ARTASITE_MCP_TOKEN_A=dummy_token_A_0000000000000000000000000001
ARTASITE_MCP_TOKEN_B=dummy_token_B_0000000000000000000000000002
ARTASITE_MCP_TOKEN_C=dummy_token_C_0000000000000000000000000003
ARTASITE_MCP_TOKEN_D=dummy_token_D_0000000000000000000000000004
ARTASITE_MCP_TOKEN_E=dummy_token_E_0000000000000000000000000005
ENV
chmod 600 "$F"
cp "$F" "$T/before"

out="$("$S" --only F 2>"$T/err")"; rc=$?
check "--only F exits 0" "[ $rc -eq 0 ]"
check "--only F keeps mode 600" "[ \"\$(file_mode \"$F\")\" = 600 ]"
head -n 6 "$F" > "$T/head6"
check "--only F leaves header and A–E lines byte-identical" "cmp -s \"$T/before\" \"$T/head6\""
check "--only F adds ARTASITE_MCP_TOKEN_F" "grep -qE '^ARTASITE_MCP_TOKEN_F=[A-Za-z0-9_-]{32,128}$' \"$F\""
check "--only F prints hashes for A..F" "printf '%s' \"\$out\" | grep -qE '^MCP_NEON_TOKEN_HASHES=A:[0-9a-f]{64},B:[0-9a-f]{64},C:[0-9a-f]{64},D:[0-9a-f]{64},E:[0-9a-f]{64},F:[0-9a-f]{64}$'"
check "--only F with all letters emits no partial warning" "! grep -q 'WARNING:' \"$T/err\""
check "--only F never prints plaintext tokens" "! printf '%s\n%s' \"\$out\" \"\$(cat \"$T/err\")\" | grep -q 'dummy_token_'"

# 2) Re-running --only F is idempotent (entire file byte-identical, including F)
cp "$F" "$T/after_f"
out2="$("$S" --only f 2>"$T/err2")"; rc2=$?
check "second --only f exits 0" "[ $rc2 -eq 0 ]"
check "second --only f leaves entire file byte-identical" "cmp -s \"$T/after_f\" \"$F\""
check "second --only f prints identical hashes line" "[ \"\$out\" = \"\$out2\" ]"

# 3) Invalid --only letter exits 2 and leaves file untouched
out_bad="$("$S" --only G 2>&1)"; rc_bad=$?
check "--only G exits 2" "[ $rc_bad -eq 2 ]"
check "--only G leaves file untouched" "cmp -s \"$T/after_f\" \"$F\""

# 4) --hashes prints all six hashes matching --only F output
out_h="$("$S" --hashes 2>"$T/err_h")"; rc_h=$?
check "--hashes exits 0 and matches" "[ $rc_h -eq 0 ] && [ \"\$out_h\" = \"\$out\" ]"

# 5) --only F on a missing/empty file emits explicit stderr WARNING about partial hashes
rm -rf "$T/sec"
out_miss="$("$S" --only F 2>"$T/err_miss")"; rc_miss=$?
check "--only F on missing file exits 0" "[ $rc_miss -eq 0 ]"
check "--only F on missing file prints only F hash" "printf '%s' \"\$out_miss\" | grep -qE '^MCP_NEON_TOKEN_HASHES=F:[0-9a-f]{64}$'"
check "--only F on missing file emits explicit stderr WARNING" "grep -q 'WARNING:.*missing or empty.*PARTIAL' \"$T/err_miss\""

# 5b) --only F on a partially populated file (A–C only) emits stderr WARNING naming missing letters D,E
rm -rf "$T/sec"
mkdir -p "$T/sec"
cat > "$F" <<'ENV'
ARTASITE_MCP_TOKEN_A=dummy_token_A_0000000000000000000000000001
ARTASITE_MCP_TOKEN_B=dummy_token_B_0000000000000000000000000002
ARTASITE_MCP_TOKEN_C=dummy_token_C_0000000000000000000000000003
ENV
chmod 600 "$F"
out_part="$("$S" --only F 2>"$T/err_part")"; rc_part=$?
check "--only F on partial A–C file exits 0" "[ $rc_part -eq 0 ]"
check "--only F on partial A–C file prints A,B,C,F hashes" "printf '%s' \"\$out_part\" | grep -qE '^MCP_NEON_TOKEN_HASHES=A:[0-9a-f]{64},B:[0-9a-f]{64},C:[0-9a-f]{64},F:[0-9a-f]{64}$'"
check "--only F on partial A–C file warns about missing letters D,E" "grep -q 'WARNING:.*missing letters D,E.*PARTIAL' \"$T/err_part\""

# 6) Plain run on fresh file mints A–F; --rotate replaces all six
rm -rf "$T/sec"
out_new="$("$S" 2>"$T/err_new")"; rc_new=$?
check "plain run on fresh file exits 0" "[ $rc_new -eq 0 ]"
check "plain run writes six token lines A–F" "[ \"\$(grep -cE '^ARTASITE_MCP_TOKEN_[A-F]=[A-Za-z0-9_-]{32,128}$' \"$F\")\" = 6 ]"
cp "$F" "$T/fresh"
out_rot="$("$S" --rotate 2>"$T/err_rot")"; rc_rot=$?
check "--rotate exits 0 and changes hashes" "[ $rc_rot -eq 0 ] && [ \"\$out_rot\" != \"\$out_new\" ]"
check "--rotate changes token file" "! cmp -s \"$T/fresh\" \"$F\""

[ $fails -eq 0 ] && echo "mcp-tokens.sh: all checks passed" || echo "mcp-tokens.sh: $fails check(s) FAILED"
exit $(( fails ? 1 : 0 ))
