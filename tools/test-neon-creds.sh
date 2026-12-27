#!/usr/bin/env bash
# Hermetic test of tools/neon-creds.sh: fake gh and curl on PATH, made-up values, a temp output file.
# No network, no real secrets. Prints PASS/FAIL per check and exits non-zero on any failure.
#
#   tools/test-neon-creds.sh
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
S="$HERE/neon-creds.sh"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
mkdir -p "$T/bin"
cat > "$T/bin/gh" <<'GH'
#!/bin/bash
[ "$1 $2" = "auth status" ] && exit 0
if [ "$1 $2" = "auth token" ]; then
  [ "${GH_TOKFAIL:-}" = 1 ] && { echo "not logged in" >&2; exit 1; }
  [ "${GH_TOKEMPTY:-}" = 1 ] && exit 0
  echo gho_faketoken_for_test
fi
GH
cat > "$T/bin/curl" <<'CU'
#!/bin/bash
cat > "$T_HDR"
touch "$T_CALLED"
printf '%s' "$FAKE_BODY"
printf '\n%s' "${FAKE_CODE:-200}"
CU
chmod +x "$T/bin/"*
export PATH="$T/bin:$PATH" T_HDR="$T/hdr" T_CALLED="$T/called"
export NEON_ENV_FILE="$T/sec/neon-google.env"
F="$NEON_ENV_FILE"

fails=0
pass() { echo "PASS  $1"; }
fail() { echo "FAIL  $1"; fails=$((fails + 1)); }
check() { if eval "$2"; then pass "$1"; else fail "$1"; fi; }
run() { out="$("$S" 2>&1)"; rc=$?; }
file_mode() { stat -c %a "$1" 2>/dev/null || stat -f %Lp "$1"; }

Q="'"
full='{"neons":{"A":{"email":"a@x","password":"pa"},"B":{"email":"b@x","password":"pb"},"C":{"email":"c@x","password":"c'$Q'q\nline2"},"D":{"email":"d@x","password":"pd"},"E":{"email":"e@x","password":"pe"},"F":{"email":"f@x","password":"pf"}}}'

# 1) full reply writes all six, mode 600, nothing secret printed, token only via stdin header
rm -rf "$T/sec"; FAKE_BODY="$full" run
check "full reply -> exit 0" "[ $rc -eq 0 ]"
check "full reply -> file mode 600" "[ \"\$(file_mode \"$F\")\" = 600 ]"
check "full reply -> six password lines" "[ \"\$(grep -c '^NEON_[A-F]_PASSWORD=' \"$F\")\" = 6 ]"
check "output never shows a password" "! printf '%s' \"\$out\" | grep -qE 'p[abdef]\\b|line2'"
check "token sent in the header" "grep -q 'Authorization: Bearer gho_faketoken_for_test' \"$T/hdr\""
( . "$F"; [ "$NEON_C_PASSWORD" = "$(printf "c'q\nline2")" ] && [ "$NEON_F_PASSWORD" = "pf" ] ) && pass "password with quote + newline and Neon F round-trip when sourced" || fail "password with quote + newline and Neon F round-trip when sourced"
grep -q 'NEON_C_NOTE=' "$F" && pass "NEON_C_NOTE written" || fail "NEON_C_NOTE written"
echo "# /u/0 = A" >> "$F"

# 2) partial reply keeps the letters the old file had (merge), including a multi-line quoted value
FAKE_BODY='{"neons":{"A":{"email":"a@x","password":"NEW-A"}}}' run
check "partial reply -> exit 0" "[ $rc -eq 0 ]"
( . "$F"
  [ "$NEON_A_PASSWORD" = "NEW-A" ] && [ "$NEON_B_PASSWORD" = pb ] && [ "$NEON_D_PASSWORD" = pd ] && [ "$NEON_E_PASSWORD" = pe ] && [ "$NEON_F_PASSWORD" = pf ] &&
  [ "$NEON_C_PASSWORD" = "$(printf "c'q\nline2")" ] ) && pass "partial reply keeps old B-F, vault wins for A" || fail "partial reply keeps old B-F, vault wins for A"
check "partial reply says which were kept" "printf '%s' \"\$out\" | grep -q 'Neon B  (kept'"
check "partial reply warns kept may be stale" "printf '%s' \"\$out\" | grep -q 'Neon B  (kept.*may be stale'"
check "mapping block kept" "tail -1 \"$F\" | grep -q '/u/0 = A'"
check "merge keeps mode 600" "[ \"\$(file_mode \"$F\")\" = 600 ]"
# 2b) hand-written env file: export prefix, double-quoted values with spaces, and unparseable line
cp -p "$F" "$T/saved.env"
cat << 'ENV' > "$F"
export NEON_B_EMAIL=b@x
export NEON_B_PASSWORD="b pass with spaces"
NEON_D_EMAIL="d@x"
NEON_D_PASSWORD="d \"quoted\" pass"
NEON_E_EMAIL=e@x
NEON_E_PASSWORD=plain_e
NEON_F_EMAIL=f@x
NEON_F_PASSWORD=plain_f
ENV
chmod 600 "$F"
FAKE_BODY='{"neons":{"A":{"email":"a@x","password":"VAULT-A"}}}' run
check "hand-written export + double-quoted -> exit 0" "[ $rc -eq 0 ]"
( . "$F"
  [ "$NEON_A_PASSWORD" = "VAULT-A" ] &&
  [ "$NEON_B_EMAIL" = "b@x" ] && [ "$NEON_B_PASSWORD" = "b pass with spaces" ] &&
  [ "$NEON_D_EMAIL" = "d@x" ] && [ "$NEON_D_PASSWORD" = 'd "quoted" pass' ] &&
  [ "$NEON_E_EMAIL" = "e@x" ] && [ "$NEON_E_PASSWORD" = "plain_e" ] &&
  [ "$NEON_F_EMAIL" = "f@x" ] && [ "$NEON_F_PASSWORD" = "plain_f" ] ) && pass "hand-written export, double-quoted, unquoted kept (incl. F)" || fail "hand-written export, double-quoted, unquoted kept (incl. F)"
cat << 'ENV' > "$F"
NEON_F_EMAIL=f@x
NEON_F_PASSWORD=unquoted with secretspace
ENV
chmod 600 "$F"
FAKE_BODY='{"neons":{"A":{"email":"a@x","password":"VAULT-A"}}}' run
check "unparseable hand-written F -> non-zero" "[ $rc -ne 0 ]"
check "unparseable F names letter, not value" "printf '%s' \"\$out\" | grep -q 'NEON_F_' && ! printf '%s' \"\$out\" | grep -q 'secretspace'"
check "unparseable F leaves original file intact" "grep -q 'secretspace' \"$F\""
cat << 'ENV' > "$F"
NEON_B_EMAIL=b@x
NEON_B_PASSWORD="old"
NEON_B_PASSWORD=bad override_secret
ENV
chmod 600 "$F"
FAKE_BODY='{"neons":{"A":{"email":"a@x","password":"VAULT-A"}}}' run
check "later unparseable override -> non-zero" "[ $rc -ne 0 ]"
check "later unparseable override names letter, not value" "printf '%s' \"\$out\" | grep -q 'NEON_B_' && ! printf '%s' \"\$out\" | grep -q 'override_secret'"
check "later unparseable override leaves original file intact" "grep -q 'override_secret' \"$F\""
cat << 'ENV' > "$F"
NEON_B_PASSWORD="lone_secret"
ENV
chmod 600 "$F"
FAKE_BODY='{"neons":{"A":{"email":"a@x","password":"VAULT-A"}}}' run
check "lone NEON_B_PASSWORD -> non-zero" "[ $rc -ne 0 ]"
check "lone NEON_B_PASSWORD names letter, not value" "printf '%s' \"\$out\" | grep -q 'NEON_B_' && ! printf '%s' \"\$out\" | grep -q 'lone_secret'"
check "lone NEON_B_PASSWORD leaves original file intact" "grep -q 'lone_secret' \"$F\""
mv -f "$T/saved.env" "$F"


# 3) malformed replies: clean error, exit 7, file untouched
cp "$F" "$T/before"
for bad in '{"neons":[]}' '{"neons":"x"}' '{"neons":{"A":"x"}}' '{"neons":{"A":{"email":"a@x"}}}' '{"neons":{"F":{"email":"f@x"}}}' 'not json'; do
  FAKE_BODY="$bad" run
  check "bad reply $bad -> exit 7" "[ $rc -eq 7 ]"
  check "bad reply $bad -> no traceback" "! printf '%s' \"\$out\" | grep -q Traceback"
  check "bad reply $bad -> file unchanged" "cmp -s \"$T/before\" \"$F\""
done

# 4) gh auth token failing or empty: clear message, exit 2, curl never called
for v in GH_TOKFAIL GH_TOKEMPTY; do
  rm -f "$T/called"
  FAKE_BODY="$full" env "$v=1" "$S" > "$T/o" 2>&1; rc=$?
  check "$v -> exit 2" "[ $rc -eq 2 ]"
  check "$v -> clear message" "grep -q 'could not get a GitHub token' \"$T/o\""
  check "$v -> curl not called" "[ ! -f \"$T/called\" ]"
done

# 5) status messages
FAKE_CODE=429 FAKE_BODY='{}' run
check "429 -> exit 6, mentions per-IP or overall" "[ $rc -eq 6 ] && printf '%s' \"\$out\" | grep -q 'overall'"
FAKE_CODE=503 FAKE_BODY='{}' run
check "503 -> exit 8, retry message" "[ $rc -eq 8 ] && printf '%s' \"\$out\" | grep -q 'Retry'"
FAKE_CODE=404 FAKE_BODY='{}' run
check "404 -> exit 5, file unchanged" "[ $rc -eq 5 ] && cmp -s \"$T/before\" \"$F\""

# 6) fresh machine with a partial reply: writes what it got, notes the rest
rm -rf "$T/sec"; FAKE_BODY='{"neons":{"A":{"email":"a@x","password":"pa"}}}' run
check "fresh + partial -> exit 0, only A" "[ $rc -eq 0 ] && [ \"\$(grep -c '^NEON_[A-F]_PASSWORD=' \"$F\")\" = 1 ]"

[ $fails -eq 0 ] && echo "neon-creds.sh: all checks passed" || echo "neon-creds.sh: $fails check(s) FAILED"
exit $(( fails ? 1 : 0 ))
