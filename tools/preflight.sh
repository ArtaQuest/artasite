#!/usr/bin/env bash
#
# preflight — every gate that stands between a change and production, in ONE place.
#
#   tools/preflight.sh                 # gate the commits this branch adds to artasite/main
#   tools/preflight.sh <base>          # ...against a different base
#   tools/preflight.sh --fast          # skip the build (inner loop; `ship` still runs it)
#
# WHY THIS FILE EXISTS. These checks used to live only inside .github/workflows, which meant the
# only way to run them was to push and wait — so the loop was "push, wait two minutes, read a log,
# fix, push again", and every gate had to be re-implemented by hand by anyone verifying locally.
# Worse, a gate written twice drifts: this repository has already shipped a lint step whose file
# filter matched nothing, and a typecheck that checked nothing, both of which reported success.
#
# So the workflows now CALL this script. There is one definition of "is this shippable", it runs the
# same way on a laptop and on a runner, and a gate that is wrong is wrong in one place.
#
# Exit 0 = every gate passed. Non-zero = do not push.

set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

FAST=0
BASE=""
for a in "$@"; do
  case "$a" in
    --fast) FAST=1 ;;
    *) BASE="$a" ;;
  esac
done

# Default base: what production is built from. Falls back sensibly in a shallow CI checkout or a
# fresh repository with no history to diff against.
if [ -z "$BASE" ]; then
  if git rev-parse -q --verify artasite/main >/dev/null 2>&1; then BASE="artasite/main"
  elif git rev-parse -q --verify HEAD~1     >/dev/null 2>&1; then BASE="HEAD~1"
  else BASE=""; fi
fi

# A BASE WE CANNOT RESOLVE MUST NOT LOOK LIKE A PASS. `git rev-parse <40-char sha>` SUCCEEDS for a
# sha this clone does not have — it echoes the string back instead of resolving it — so a caller
# cannot pre-validate with that alone, and every force-push hands us exactly such a sha, because
# github.event.before is then an orphan the runner never fetched.
#
# Unchecked, the damage is worse than a crash. `git diff` would yield nothing, so the changed-file
# gates would quietly examine an empty list; and the version gate reads the OLD version out of
# `git show $BASE:file`, which would come back empty, compare unequal to the current one, and report
# "version moved" for a push that never moved it. A gate that cannot read its signal has to abstain
# out loud, not answer yes.
if [ -n "$BASE" ] && ! git rev-parse -q --verify "${BASE}^{commit}" >/dev/null 2>&1; then
  printf "  ! base '%s' is not in this clone — the changed-file gates cannot run and are SKIPPED, not passed\n" "$BASE"
  BASE=""
fi

# GitHub reads ::error:: annotations; a terminal reads colour. Same script, both audiences.
if [ -n "${GITHUB_ACTIONS:-}" ]; then
  B=""; R=""; G=""; D=""; OFF=""
  fail() { echo "::error::$1"; }
else
  B=$'\033[1m'; R=$'\033[31m'; G=$'\033[32m'; D=$'\033[2m'; OFF=$'\033[0m'
  fail() { printf "%s  ✗ %s%s\n" "$R" "$1" "$OFF"; }
fi
ok()   { printf "%s  ✓ %s%s\n" "$G" "$1" "$OFF"; }
step() { printf "\n%s▶ %s%s\n" "$B" "$1" "$OFF"; }
skip() { printf "%s  ↷ %s%s\n" "$D" "$1" "$OFF"; }

BAD=0
mark() { BAD=1; }

# What this branch changes, for the gates that only apply to touched files.
#
# ON A LAPTOP THAT MUST INCLUDE UNCOMMITTED WORK. The whole point of running this before pushing is
# to hear about a problem while it is still cheap, and you run it before committing at least as often
# as after. Taking only the commit range meant the changed-file gates quietly examined nothing and
# reported clean — which is worse than not running them, because it looks like an answer. Caught by
# using it: two hashed PHP files edited, "no hashed PHP changed", and a missing version bump that CI
# would have refused an hour later.
#
# In CI there is nothing uncommitted, and `git status` on a runner is noise, so the range alone is
# the honest input there.
CHANGED=""
if [ -n "$BASE" ]; then CHANGED="$(git diff --name-only "$BASE"...HEAD 2>/dev/null || true)"; fi
if [ -z "${GITHUB_ACTIONS:-}" ]; then
  CHANGED="$(printf '%s\n%s\n' "$CHANGED" "$(git status --porcelain 2>/dev/null | sed 's/^...//' | sed 's/.* -> //')" | sort -u | sed '/^$/d')"
fi
changed_match() { [ -n "$CHANGED" ] && echo "$CHANGED" | grep -qE "$1"; }

# ── 1. Nothing key-shaped, and no machine attribution ──────────────────────────────────────────
# Both answer "is this fit to be public", and both cost a second. artasite is a PUBLIC repository.
step "Hygiene — secrets and attribution"
# YouTube's InnerTube Android key is a constant shipped in every copy of the app: not ours, not
# rotatable, allowed BY EXACT VALUE rather than by weakening the pattern.
ALLOW='AIza''SyA8eiZmM1FaDVjRy-df2KTyQ_vz_yYM39w'
KEYPAT='(sk-ant-[A-Za-z0-9_-]{20,})|(ghp_[A-Za-z0-9]{30,})|(gho_[A-Za-z0-9]{30,})|(github_pat_[A-Za-z0-9_]{30,})|(AKIA[0-9A-Z]{16})|(ASIA[0-9A-Z]{16})|(sk_live_[A-Za-z0-9]{20,})|(rk_live_[A-Za-z0-9]{20,})|(hf_[A-Za-z0-9]{30,})|(xox[baprs]-[A-Za-z0-9-]{10,})|(AIza[0-9A-Za-z_-]{35})|(ya29\.[0-9A-Za-z_-]{20,})|(SG\.[0-9A-Za-z_-]{20,})|(eyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.)|(-----BEGIN [A-Z ]*PRIVATE KEY)'
hits=$(grep -rIlE "$KEYPAT" --exclude-dir=.git --exclude-dir=node_modules . 2>/dev/null || true)
n=0
# read -r, not `for`: a filename with a space became two nonexistent paths, both greps failed, and
# the step printed clean. Reproduced with a planted key in "my key.php".
while IFS= read -r f; do
  [ -n "$f" ] || continue
  if grep -oIE "$KEYPAT" "$f" 2>/dev/null | grep -qv "$ALLOW"; then fail "$f holds a key-shaped value"; n=1; fi
done <<< "$hits"
[ $n -eq 0 ] && ok "no key-shaped values" || mark
# Ask GIT'S trailer parser, not a grep: only a trailer creates a GitHub contributor, and a grep also
# rejects an honest commit that merely writes ABOUT this rule.
if [ -n "$BASE" ]; then
  t=$(git log --format='%(trailers:key=Co-authored-by,valueonly)' "$BASE"..HEAD 2>/dev/null | tr -d '[:space:]')
  if [ -n "$t" ]; then fail "a commit in this range carries machine attribution as a git trailer"; mark
  else ok "no machine attribution"; fi
fi

# ── 2. Every route resolves ────────────────────────────────────────────────────────────────────
# Rest::ROUTES names handlers as STRINGS, so a missing class or method is invisible to php -l, tsc
# and the bundler — and answers 500 on whatever route names it. This once shipped two dead endpoints.
step "Route handlers resolve"
pat="^[[:space:]]*\[[[:space:]]*'(GET|POST|PUT|PATCH|DELETE)'[[:space:]]*,[[:space:]]*'[^']*'[[:space:]]*,[[:space:]]*'([A-Z][A-Za-z0-9_]+::[a-z0-9_]+)'"
src=wp-content/plugins/aquest/src
rows=$(grep -cE "$pat" "$src/Rest.php" 2>/dev/null || echo 0)
if [ "$rows" -lt 100 ]; then
  # The pattern reads the ROW'S STRUCTURE. A previous version used a negated class that could not
  # cross a ']', silently skipping every route carrying a regex param — 279 of 398 rows checked,
  # reported success on the 30% it never read. A low count means the pattern broke, not the routes.
  fail "only $rows route rows matched — the pattern is broken, not the routes"; mark
else
  miss=0
  grep -oE "$pat" "$src/Rest.php" | grep -oE "'[A-Z][A-Za-z0-9_]+::[a-z0-9_]+'"$ | tr -d "'" | sort -u > /tmp/aq-handlers.$$
  while IFS= read -r h; do
    c="${h%%::*}"; m="${h##*::}"
    if [ ! -f "$src/$c.php" ]; then fail "Rest::ROUTES names $h but $src/$c.php does not exist"; miss=1; continue; fi
    grep -qE "function[[:space:]]+$m[[:space:]]*\(" "$src/$c.php" || { fail "Rest::ROUTES names $h but $c.php defines no $m()"; miss=1; }
  done < /tmp/aq-handlers.$$
  [ $miss -eq 0 ] && ok "$rows rows, $(wc -l < /tmp/aq-handlers.$$ | tr -d ' ') handlers resolve" || mark
  rm -f /tmp/aq-handlers.$$
fi

# ── 3. Changed PHP carries a version bump ──────────────────────────────────────────────────────
# Integrity.php hashes plugin+theme PHP hourly on prod and alerts when the hash moved but the
# version did not — its signal for "edited in place on the server". A deploy that ships changed PHP
# under an unchanged version raises a CRITICAL that is a lie. /version is also the ONLY way to
# confirm a deploy landed. This used to be automatic inside `studio push`, which no longer exists.
step "Changed PHP carries a version bump"
if [ -z "$BASE" ]; then skip "no base to diff against"
else
  vcheck() { # label  file-regex  version-file  version-grep
    changed_match "$2" || return 0
    was=$(git show "$BASE:$3" 2>/dev/null | grep -iE "$4" | head -1 || true)
    now=$(grep -iE "$4" "$3" 2>/dev/null | head -1 || true)
    if [ "$was" = "$now" ]; then
      fail "$1 PHP changed but its version did not move — prod will read this as a tamper, and /version cannot confirm the deploy"; mark
    else ok "$1 version moved"; fi
  }
  # Separately, because they ship separately and Integrity checks theme PHP against style.css.
  vcheck "plugin" '^wp-content/plugins/aquest/([^/]+\.php|src/[^/]+\.php)$' \
         wp-content/plugins/aquest/aquest.php "define\( *.AQ_VERSION"
  vcheck "theme"  '^wp-content/themes/artaquest-theme/([^/]+\.php|includes/[^/]+\.php)$' \
         wp-content/themes/artaquest-theme/style.css '^ \* Version:'
  changed_match '^wp-content/(plugins|themes)/' || skip "no hashed PHP changed"
fi

# ── 4. Vendored satellite content is present ───────────────────────────────────────────────────
# Parts of this site are researched in their own repositories and vendored in (artagrants,
# artalife). A vendored file that goes missing is INVISIBLE: import_grants() returns silently,
# nothing 500s, nothing fails to build, and production serves an empty programme. It did, for weeks.
# Presence and usability only — never freshness, which would go red whenever an unrelated repo moved.
step "Vendored satellite content"
g=wp-content/plugins/aquest/data/outreach-grants.json
if [ ! -s "$g" ]; then fail "$g is missing or empty — run: node tools/grants-sync.mjs"; mark
elif n=$(node -e "const fs=require('fs');const d=JSON.parse(fs.readFileSync(process.argv[1],'utf8'));const r=Array.isArray(d)?d:(d.grants||[]);if(!r.length)throw new Error('x');console.log(r.length)" "$g" 2>/dev/null); then
  ok "grant catalogue: $n funders"
else fail "$g does not parse, or holds no grants — run: node tools/grants-sync.mjs"; mark; fi
for f in artaquest-web/src/generated/arta/rig/arta.ts artaquest-web/src/generated/arta/render/Arta.tsx; do
  if [ ! -s "$f" ]; then fail "$f is missing — run: node tools/arta-sync.mjs"; mark
  elif ! grep -q 'GENERATED' "$f"; then
    # The banner names the upstream commit. Losing it means the copy was hand-edited here, which the
    # next sync silently overwrites — and forks the mascot in the meantime.
    fail "$f lost its GENERATED banner — edit it upstream in artalife, not here"; mark
  fi
done
grep -q GENERATED artaquest-web/src/generated/arta/render/Arta.tsx 2>/dev/null && ok "Arta vendored from artalife"

# ── 4b. Every API path is rooted ────────────────────────────────────────────────────────────────
# api.ts builds a request as `${BASE}${path}` with BASE = "/wp-json/aq/v1" and NO trailing slash, so a
# path that forgets its leading slash silently concatenates: "wallet/transfer" became
# "/wp-json/aq/v1wallet/transfer". That 404s as rest_no_route, and it fails ONLY in the browser —
# a curl against the real route answers 401 and looks like proof the endpoint is fine, which is
# exactly the false reassurance that let it ship. tsc cannot see it; it is a correct string.
step "API paths are rooted"
if [ -f artaquest-web/src/lib/api.ts ]; then
  node -e '
    const fs = require("fs");
    const src = fs.readFileSync("artaquest-web/src/lib/api.ts", "utf8");
    const bad = [];
    // The first string literal handed to a request helper, whether inline or on the next line.
    const re = /\b(?:post|get|del|postForm)\s*(?:<[\s\S]*?>)?\s*\(\s*(?:\/\/[^\n]*\n|\s)*("([^"\\]|\\.)*"|`([^`\\]|\\.)*`)/g;
    let m;
    while ((m = re.exec(src))) {
      const lit = m[1];
      const body = lit.slice(1, -1);
      if (body.startsWith("${BASE}")) continue;   // explicit template form, already rooted below
      if (!body.startsWith("/")) bad.push(lit);
    }
    // And the template form must not glue a letter straight onto BASE.
    for (const t of src.match(/\$\{BASE\}[A-Za-z]/g) || []) bad.push(t);
    if (bad.length) {
      for (const b of bad) console.log("::error::api.ts request path is not rooted: " + b + "  (BASE has no trailing slash — start it with /)");
      process.exit(1);
    }
  ' && ok "every api.ts path starts at the root" || { fail "an api.ts request path would concatenate onto BASE"; mark; }
else
  skip "no api.ts"
fi

# ── 5. PHP syntax ──────────────────────────────────────────────────────────────────────────────
# The plugin and theme never reach a runtime in CI, so syntax is all that can be asserted.
step "PHP syntax"
PHP="${AQ_PHP_BIN:-php}"
if ! command -v "$PHP" >/dev/null 2>&1; then
  studio_php=$(ls -1 /Applications/Studio.app/Contents/Resources/php-bin/*/php 2>/dev/null | sort -V | tail -n1 || true)
  if [ -n "$studio_php" ] && [ -x "$studio_php" ]; then PHP="$studio_php"; fi
fi
if ! command -v "$PHP" >/dev/null 2>&1; then fail "no php binary (set AQ_PHP_BIN)"; mark
else
  n=0; c=0
  while IFS= read -r f; do
    c=$((c+1)); "$PHP" -l "$f" >/dev/null 2>&1 || { fail "PHP syntax error: $f"; n=1; }
  done < <(git ls-files 'wp-content/plugins/aquest/**/*.php' 'wp-content/themes/artaquest-theme/**/*.php')
  [ $n -eq 0 ] && ok "$c files parse" || mark
fi

# ── 5b. Every aq_*() / AQ method call resolves ─────────────────────────────────────────────────
# php -l parses a file; it cannot see a call to something that does not exist. That is a RUNTIME
# fatal, and it took the public profile down twice on 2026-08-11 — once on a deleted method whose
# last caller survived a comment-filtered grep, once on a helper whose defining edit was discarded
# by a script that aborted after printing "added". Both files parsed perfectly.
step "Every aq_*() and AQ method call resolves"
if [ -f tools/undefined-calls.php ]; then
  if out=$("$PHP" tools/undefined-calls.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "undefined call(s) — a page load would fatal"; mark; fi
else skip "tools/undefined-calls.php missing"; fi

# ── 5c. What the public database may and may not publish ───────────────────────────────────────
# The whole DB is published on purpose, so Extra::redact_row is the one place deciding what a
# stranger may read about a member — and widening that decision looks exactly like ordinary work.
# On 2026-08-14 a live sweep found every member's email address downloadable in bulk (against the
# operator's own 2026-05-22 "emails should be private"), their exact date of birth, a cached IP, and
# an email embedded in a WP.com blob no name-shape rule could match. This asserts BOTH directions:
# what must be masked, and what must STAY public — the password hashes (inert), the Watchdog decoy
# traps (masking one disarms a live trap silently), and every self-declared profile fact. A privacy
# fix that quietly unpublishes the product is also a bug. Proven to fail in both directions.
step "Public DB publishes only what it may"
if [ -f tools/redaction-gate.php ]; then
  if out=$("$PHP" tools/redaction-gate.php 2>&1); then ok "$(printf '%s' "$out" | tail -1 | sed 's/^[^0-9✓]*//')"
  else printf '%s\n' "$out" | grep -E '^(FAIL|redaction-gate)' | sed 's/^/    /'; fail "redaction changed — a member datum is published, or the product was unpublished"; mark; fi
else skip "tools/redaction-gate.php missing"; fi

# ── 5d. The founder's note still matches its fa/ar ────────────────────────────────────────────
# AboutI18n keys Persian and Arabic on md5 of the ENGLISH source, so editing one character of a
# paragraph in About.tsx orphans its translation — silently, in English, with nothing failing. The
# page would fall back to machine output in exactly the two languages the note was written for.
step "Founder's note still matches its fa/ar"
if [ -f tools/about-i18n-gate.php ]; then
  if out=$("$PHP" tools/about-i18n-gate.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "the note drifted from its translations"; mark; fi
else skip "tools/about-i18n-gate.php missing"; fi

# @arta: mention detection, idempotency, rate limits, webhook signatures and the reply path, run
# against the real Arta + Data classes over SQLite. Exit 2 = the runner lacks pdo_sqlite/mbstring:
# reported as a skip, never as a pass.
step "@arta — mentions, idempotency, the pull queue"
if [ -f wp-content/plugins/aquest/tools/test-arta.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-arta.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL' | sed 's/^/    /'; fail "test-arta.php failed"; mark; fi
else skip "test-arta.php missing"; fi

# ArtaCast Live: the YouTube broadcast lifecycle (against a scripted YouTube), the relay ticket,
# and the audience room's one-vote-per-member, ranking and moderation — real CastLive/CastQA/Data
# over SQLite. Exit 2 = the runner lacks pdo_sqlite/mbstring/openssl: a skip, never a pass.
step "ArtaCast Live — YouTube broadcast, relay ticket, audience Q&A"
if [ -f wp-content/plugins/aquest/tools/test-cast-live.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-live.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL' | sed 's/^/    /'; fail "test-cast-live.php failed"; mark; fi
else skip "test-cast-live.php missing"; fi

step "ArtaCast Live — CSP connect-src relay origin"
if [ -f wp-content/plugins/aquest/tools/test-csp-relay.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-csp-relay.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL' | sed 's/^/    /'; fail "test-csp-relay.php failed"; mark; fi
else skip "test-csp-relay.php missing"; fi

# Schema 1.91.1: the couples-era 'artacast' booking-rule title/blurb become the academic ones —
# exact matches only, a host's own wording untouched, idempotent. Real Cast.php over SQLite.
step "ArtaCast — booking-rule copy migration"
if [ -f wp-content/plugins/aquest/tools/test-cast-migrate.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-migrate.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL' | sed 's/^/    /'; fail "test-cast-migrate.php failed"; mark; fi
else skip "test-cast-migrate.php missing"; fi

# The ArtaCast booking guard: the host's 'artacast' hours are hidden from visitors' /book and
# refused by book/take unless the show books — while the show itself still reads them.
step "ArtaCast — interview hours booked only through the show"
if [ -f wp-content/plugins/aquest/tools/test-booking-show.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-booking-show.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-booking-show.php failed"; mark; fi
else skip "test-booking-show.php missing"; fi

# The ArtaCast 60-minute booking floor: notice_h 0 still refuses < 60 min in artacast/schedule,
# take() and book/slots; a longer notice still wins; ordinary ArtaMeet keeps 5 min. Real Cast/Booking.
step "ArtaCast — 60-minute booking floor"
if [ -f wp-content/plugins/aquest/tools/test-cast-lead.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-lead.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-cast-lead.php failed"; mark; fi
else skip "test-cast-lead.php missing"; fi

# Moves of a booked ArtaCast episode (host edit, guest proposal, accepted proposal) keep the same
# 60-minute floor. Real Meetings/Cast/Booking over SQLite.
step "ArtaCast — moves keep the 60-minute floor"
if [ -f wp-content/plugins/aquest/tools/test-cast-move.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-move.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-cast-move.php failed"; mark; fi
else skip "test-cast-move.php missing"; fi

# ArtaCast confirm gating (incomplete + legacy 409) and silent archive of legacy rows.
step "ArtaCast — confirm gating and silent archive"
if [ -f wp-content/plugins/aquest/tools/test-cast-confirm.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-confirm.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-cast-confirm.php failed"; mark; fi
else skip "test-cast-confirm.php missing"; fi

# The relay VM's schedule (1.25.51): on at T-35, checked, one restart, one alert, off at end+30, never
# while live — every timing edge, against a scripted Azure and relay. Real CastRelay/CastLive.
step "ArtaCast relay VM — schedule, checks, restart, alert, stop"
if [ -f wp-content/plugins/aquest/tools/test-cast-relay.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-relay.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-cast-relay.php failed"; mark; fi
else skip "test-cast-relay.php missing"; fi

# The relay alert and admin surface, with the REAL Mailer, Cast and CastRelay: the 'cast_relay_alert' letter
# (rendering, escaping, delivery, reserved domains), who receives it, a failing pre-show run end to end, and
# the wp-admin buttons / badge states.
step "ArtaCast relay — alert letter, recipients, admin buttons"
if [ -f wp-content/plugins/aquest/tools/test-cast-relay-alert.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-relay-alert.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-cast-relay-alert.php failed"; mark; fi
else skip "test-cast-relay-alert.php missing"; fi

# Sign-up handle cleaning and the birthday meta fallback (aq_birthday / _aq_birthday).
step "Sign-up handle and birthday"
if [ -f wp-content/plugins/aquest/tools/test-identity-handle.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-identity-handle.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL' | sed 's/^/    /'; fail "test-identity-handle.php failed"; mark; fi
else skip "test-identity-handle.php missing"; fi

# ArtaChat is plain text: send/read round-trip, legacy encrypted rows never shipped, the gates kept.
step "ArtaChat — plain text, legacy rows, protections"
if [ -f wp-content/plugins/aquest/tools/test-chat-plain.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-chat-plain.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-chat-plain.php failed"; mark; fi
else skip "test-chat-plain.php missing"; fi

# Standalone aquest PHP tests wired under #223: fail if any test fails (with output) or is missing.
# Exit 2 = runner lacks an optional PHP extension (e.g. pdo_sqlite): reported as a skip, not a pass.
run_aq_php_test() { # label  filename
  local label="$1" file="$2" path="wp-content/plugins/aquest/tools/$2" msg
  step "$label"
  if [ -f "$path" ]; then
    out=$("$PHP" "$path" 2>&1); rc=$?
    if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
    elif [ $rc -eq 2 ]; then
      msg="$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
      skip "${msg:-$file skipped (exit 2)}"
    else printf '%s\n' "$out" | sed 's/^/    /'; fail "$file failed"; mark; fi
  else fail "$file missing"; mark; fi
}
run_aq_php_test "AboutI18n — pairs, About.tsx drift, seed upsert"     test-about-i18n.php
run_aq_php_test "Alumni — follow reset and restore"                   test-alumni-follow-reset.php
run_aq_php_test "Alumni — generic platforms and follower counts"      test-alumni-generic-followers.php
run_aq_php_test "Alumni — per-platform follows and refollow"          test-alumni-pf-follows.php
run_aq_php_test "Alumni — refollow detection"                         test-alumni-refollow.php
run_aq_php_test "ArashAcceptance — rate, Wilson interval, wiring"     test-arash-acceptance.php
run_aq_php_test "ArtaRoute — /arta/ page self-heal, 200, SEO, no guess-redirect" test-arta-route.php
run_aq_php_test "AutoPublishAdapters — ArtaQuest targets, adapters, author tags & collab" test-autopublish-adapters.php
run_aq_php_test "AutoPublishE2E — outbox, kill switch, mocked publish, owner scope, revenue" test-autopublish-e2e.php
run_aq_php_test "AutoPublishOutbox — AI flag, studio publish hooks, idempotency" test-autopublish-outbox.php
run_aq_php_test "AutoPublishQueue — idempotent worker, leases, backoff, kill switch" test-autopublish-queue.php
run_aq_php_test "Calendar — agenda, sorting, cal URLs, VEVENT, gcal"  test-calendar.php
run_aq_php_test "ArtaCast — primary host resolution"                  test-cast-host.php
run_aq_php_test "Chat — gc_blobs preserves room attachments (#586)"   test-chat-gc-blobs.php
run_aq_php_test "Cities — fold accents, punctuation, gazetteer"       test-cities.php
run_aq_php_test "Credits — buckets, cents_for, donor name, bands"     test-credits.php
run_aq_php_test "Cron — overlap lock, error isolation, job stats"     test-cron.php
run_aq_php_test "DistroKid — music auto-publish queue, worker API, 2FA pause" test-distrokid-worker.php
run_aq_php_test "Doi — short links and resolver redirects"            test-doi.php
run_aq_php_test "ExternalRevenue — tier splits, FX, idempotency, REST auth" test-external-revenue.php
run_aq_php_test "FacePrint — storage, similar search, opt-out, stale, dupes" test-face-print.php
run_aq_php_test "Fearometer — verdict normaliser, threshold, seam"    test-fearometer.php
run_aq_php_test "Founder — live /about/ byline payload and cache"     test-founder.php
run_aq_php_test "HappyScore — storage, profile API, leaderboard, stale, purge" test-happy-score.php
run_aq_php_test "Houses — field queue, Studio list, drain"            test-houses.php
run_aq_php_test "I18n — language helpers, /xx/ router, DNT masking"   test-i18n.php
run_aq_php_test "InstagramAuth — private, no-store on OAuth 302 redirects" test-instagram-auth-cache-control.php
run_aq_php_test "KaggleId — handle normalization and plausibility"    test-kaggle-id.php
run_aq_php_test "Listen & Search — /listen/{id}/ soft route and aq_brand_svg" test-listen-search.php
run_aq_php_test "LyricVideo — public generation API, STT pool, admin publish" test-lyric-video.php
run_aq_php_test "McpCreateIssue — gh_create_issue schema, validation" test-mcp-create-issue.php
run_aq_php_test "McpRevamp — context, patch, checkpoint, health, errors" test-mcp-revamp.php
run_aq_php_test "Mirror — notebook path, Colab/Kaggle links, probe"   test-mirror.php
run_aq_php_test "NeonA — AQ Security resolution, retired rejection, Titan split (#576)" test-neon-a-account.php
run_aq_php_test "NeonActivity — telemetry, bucketing, idle, admin"    test-neon-activity.php
run_aq_php_test "FeedHide — admin hide/unhide, auth, feed filtering"  test-notebook-hide.php
run_aq_php_test "Notify — bell, ref idempotence, mail cap, read"      test-notify.php
run_aq_php_test "Offline — media_stream googlevideo.com host check"   test-offline-media-stream.php
run_aq_php_test "Passkey — CBOR bounds, depth, item-count, register"  test-passkey-cbor.php
run_aq_php_test "ProfileAd — member ad button, founder default, auth" test-profile-ad.php
run_aq_php_test "ProfileNames — LTR/RTL names, founder seed, auth"    test-profile-names.php
run_aq_php_test "ProfileSync — name split, plan/sync, preview/apply"  test-profile-sync.php
run_aq_php_test "ReleaseCopy — per-platform copy, UTF-8/X/bsky threads, metadata" test-release-copy.php
run_aq_php_test "ReleaseIngest — release ingest, outbox media paths, distribute" test-release-ingest.php
run_aq_php_test "RestCacheControl — private, no-store on non-public GET routes" test-rest-cache-control.php
run_aq_php_test "RoomWpm — constants, golden vectors, auth, dedup"    test-room-wpm.php
run_aq_php_test "RoomsAdmin — admin read-only view and member-only writes" test-rooms-admin.php
run_aq_php_test "RoomsMobileCall — TURN 443, stale cleanup, compact poll" test-rooms-mobile-call.php
run_aq_php_test "Search — envelope, throttle, domains, limits, cards" test-search.php
run_aq_php_test "Season — new-moon resets, DST, full moon, labels"    test-season.php
run_aq_php_test "Seasons — birthday, cycle, shape, sigil, of_user"    test-seasons.php
run_aq_php_test "Titan secret route — auth, rate limit, HTTPS, audit" test-secret-titan.php
run_aq_php_test "Secrets — resolution order, aliases, empty, source"  test-secrets.php
run_aq_php_test "SeedProfiles — unclaimed, IG claim, DOB, KVKK purge" test-seed-profiles.php
run_aq_php_test "SessionRevokeDevgen — revoke rotates _aq_device_gen, admin cap" test-session-revoke-devgen.php
run_aq_php_test "ShareCard — clean, wrap, PNG render"                 test-sharecard.php
run_aq_php_test "Social links — ArtaQuest org vs ArtaCEO founder schema & footer" test-social-links.php
run_aq_php_test "SoundCloud OAuth — token refresh, rotation lock, scrubbing" test-soundcloud-oauth.php
run_aq_php_test "Stripe — webhook multi-v1 signature verification"    test-stripe-webhook.php
run_aq_php_test "Svg — allow-list sanitiser, fixed point, is_clean"   test-svg.php
run_aq_php_test "TaskSync — libsodium envelope and allow-list"        test-task-sync.php
run_aq_php_test "Theme cache-control — private/HMAC routes & 404s"    test-theme-cache-control.php
run_aq_php_test "Theme comments nav — wp_kses_post anchor links"      test-theme-comments-nav.php
run_aq_php_test "ThemeI18nRouter — aq_current_locale, sanctioned, RTL logo, content hrefs" test-theme-i18n-router.php
run_aq_php_test "Theme post templates — author fallback and option guards" test-theme-post-templates.php
run_aq_php_test "NewsDetectionSEO — /news/<slug>/ crawler HTML, NewsArticle JSON-LD, aqnews sitemap (#604)" test-news-detection-seo.php
run_aq_php_test "Scholar citation meta — article kind and Kaggle author (#520)" test-scholar-citation-meta.php
run_aq_php_test "Topics — taxonomy helpers and typology-meta sync"    test-topics.php
run_aq_php_test "Trends — demand score, import upsert, get endpoint"  test-trends.php
run_aq_php_test "Usage — tier, azure_usd, usd_to_coins, meter"        test-usage.php
run_aq_php_test "VaultUx — AQ Security vault UX helpers and views"    test-vault-ux.php
run_aq_php_test "Verify — identity, birthday fallback, and blue check" test-verify.php
run_aq_php_test "Verify edge — advisory telemetry, server authority"  test-verify-edge.php
run_aq_php_test "Wishlist & legacy links — single-hop /articles/ and live /works/ CTAs" test-wishlist-and-legacy-links.php

# The ArtaCast live relay: its ticket opens what CastLive.php seals, the target allow-list holds,
# and (where ffmpeg exists) WebM over the WebSocket comes out as H.264+AAC over RTMP with the
# stream key never logged. Its dependencies (ws and @napi-rs/canvas) are installed on first run.
step "ArtaCast live relay — ticket, allow-list, end to end"
RELAY=tools/artacast-live-relay
if [ -f "$RELAY/test.mjs" ] && command -v node >/dev/null 2>&1; then
  if { [ -d "$RELAY/node_modules/ws" ] && [ -d "$RELAY/node_modules/@napi-rs/canvas" ]; } || (cd "$RELAY" && npm ci --no-audit --no-fund --silent >/dev/null 2>&1); then
    out=$(cd "$RELAY" && node test.mjs 2>&1); rc=$?
    if [ $rc -eq 0 ]; then ok "relay: $(printf '%s' "$out" | tail -1)"
    else printf '%s\n' "$out" | grep -E '^FAIL|✗' | sed 's/^/    /'; fail "relay test failed"; mark; fi
  else skip "relay: npm ci failed (offline?)"; fi
else skip "relay test or node missing"; fi
if [ -f tools/distrokid-worker/worker.test.mjs ] && command -v node >/dev/null 2>&1; then
  dk=$(node --test tools/distrokid-worker/worker.test.mjs 2>&1); dkrc=$?
  if [ $dkrc -eq 0 ]; then ok "distrokid worker: $(printf '%s' "$dk" | tail -1)"
  else printf '%s\n' "$dk" | grep -E 'not ok|fail' | sed 's/^/    /'; fail "distrokid worker tests failed"; mark; fi
fi
if [ -f artaquest-web/src/features/golive/neonCStats.test.ts ] && command -v node >/dev/null 2>&1; then
  pace=$(node --test artaquest-web/src/features/golive/neonCStats.test.ts 2>&1); prc=$?
  if [ $prc -eq 0 ]; then ok "pace meters: $(printf '%s' "$pace" | tail -1)"
  else printf '%s\n' "$pace" | grep -E 'not ok|fail' | sed 's/^/    /'; fail "pace meter tests failed"; mark; fi
fi
if [ -f artaquest-web/src/pages/ArtaCast.hostView.test.ts ] && command -v node >/dev/null 2>&1; then
  hv=$(node --test artaquest-web/src/pages/ArtaCast.hostView.test.ts 2>&1); hrc=$?
  if [ $hrc -eq 0 ]; then ok "artacast host view: $(printf '%s' "$hv" | tail -1)"
  else printf '%s\n' "$hv" | grep -E 'not ok|fail' | sed 's/^/    /'; fail "artacast host view tests failed"; mark; fi
fi
if [ -f artaquest-web/src/pages/about-hero.test.ts ] && command -v node >/dev/null 2>&1; then
  ah=$(node --test artaquest-web/src/pages/about-hero.test.ts 2>&1); ahrc=$?
  if [ $ahrc -eq 0 ]; then ok "about hero: $(printf '%s' "$ah" | tail -1)"
  else printf '%s\n' "$ah" | grep -E 'not ok|fail' | sed 's/^/    /'; fail "about hero tests failed"; mark; fi
fi
if [ -f artaquest-web/src/lib/edge-audio.test.ts ] && command -v node >/dev/null 2>&1; then
  ea=$(node --test artaquest-web/src/lib/edge-audio.test.ts 2>&1); earc=$?
  if [ $earc -eq 0 ]; then ok "edge audio: $(printf '%s' "$ea" | tail -1)"
  else printf '%s\n' "$ea" | grep -E 'not ok|fail' | sed 's/^/    /'; fail "edge audio tests failed"; mark; fi
fi
if [ -f artaquest-web/src/lib/rnnoise-worklet.test.ts ] && command -v node >/dev/null 2>&1; then
  rw=$(node --test artaquest-web/src/lib/rnnoise-worklet.test.ts 2>&1); rwrc=$?
  if [ $rwrc -eq 0 ]; then ok "rnnoise worklet: $(printf '%s' "$rw" | tail -1)"
  else printf '%s\n' "$rw" | grep -E 'not ok|fail' | sed 's/^/    /'; fail "rnnoise worklet tests failed"; mark; fi
fi
if [ -f artaquest-web/src/lib/raw-audio-sender.test.ts ] && command -v node >/dev/null 2>&1; then
  ra=$(node --test artaquest-web/src/lib/raw-audio-sender.test.ts 2>&1); rarc=$?
  if [ $rarc -eq 0 ]; then ok "raw audio sender: $(printf '%s' "$ra" | tail -1)"
  else printf '%s\n' "$ra" | grep -E 'not ok|fail' | sed 's/^/    /'; fail "raw audio sender tests failed"; mark; fi
fi
if [ -f artaquest-web/src/lib/raw-audio-leg.test.ts ] && command -v node >/dev/null 2>&1; then
  rl=$(node --test artaquest-web/src/lib/raw-audio-leg.test.ts 2>&1); rlrc=$?
  if [ $rlrc -eq 0 ]; then ok "raw audio leg: $(printf '%s' "$rl" | tail -1)"
  else printf '%s\n' "$rl" | grep -E 'not ok|fail' | sed 's/^/    /'; fail "raw audio leg tests failed"; mark; fi
fi
# Standalone artaquest-web unit tests wired under #235: fail if any test fails or is missing.
run_web_unit_test() { # label  rel-path-under-artaquest-web
  local label="$1" rel="$2" path="artaquest-web/$2" out rc matched
  if ! command -v node >/dev/null 2>&1; then
    fail "node missing — cannot run $rel"; mark; return
  fi
  if [ ! -f "$path" ]; then
    fail "$rel missing"; mark; return
  fi
  out=$(node --test "$path" 2>&1); rc=$?
  if [ $rc -eq 0 ]; then
    ok "$label ($rel): $(printf '%s' "$out" | tail -1)"
  else
    matched=$(printf '%s\n' "$out" | grep -E 'not ok|fail' || true)
    if [ -n "$matched" ]; then printf '%s\n' "$matched" | sed 's/^/    /'
    else printf '%s\n' "$out" | tail -30 | sed 's/^/    /'; fi
    fail "$label ($rel) tests failed"; mark
  fi
}
run_web_unit_test "wpm stats"      src/lib/wpm-stats.test.ts
run_web_unit_test "frame clock"    src/lib/frame-clock.test.ts
run_web_unit_test "device select"  src/lib/device-select.test.ts
run_web_unit_test "call toolbar"   src/components/chat/call-toolbar.test.ts
run_web_unit_test "room thread state" src/components/chat/room-thread-state.test.ts
run_web_unit_test "webrtc opus"    src/lib/webrtc.opus.test.ts
run_web_unit_test "webrtc agc"     src/lib/webrtc.agc.test.ts
run_web_unit_test "webrtc latency" src/lib/webrtc.latency.test.ts
run_web_unit_test "webrtc abr"     src/lib/webrtc.abr.test.ts
run_web_unit_test "webrtc quality" src/lib/webrtc.quality.test.ts
run_web_unit_test "cast live"      src/lib/cast-live.test.ts
run_web_unit_test "about founder"  src/pages/about-founder.test.ts
run_web_unit_test "submit guard"   src/lib/submit-guard.test.ts
run_web_unit_test "neon activity"  src/lib/neon-activity-utils.test.ts
run_web_unit_test "profile cover"  src/pages/profile-cover.test.ts
run_web_unit_test "lyric video"    src/features/lyric-video/lyric-video.test.ts
run_web_unit_test "profile ad"     src/pages/profile-ad.test.ts
run_web_unit_test "profile names"  src/lib/profile-names.test.ts
run_web_unit_test "feed hide"      src/lib/feed-hide.test.ts
run_web_unit_test "happy score"    src/lib/happy-score.test.ts
run_web_unit_test "face embed"     src/lib/face-embed.test.ts
run_web_unit_test "distrokid status" src/lib/distrokid-status.test.ts
run_web_unit_test "autopublish"    src/lib/autopublish.test.ts
run_web_unit_test "release"        src/lib/release.test.ts
run_web_unit_test "face autocrop"  src/lib/face-autocrop.test.ts
run_web_unit_test "brand links"    src/lib/brand-links.test.ts
run_web_unit_test "profile claim"  src/pages/profile-claim.test.ts
run_web_unit_test "happy ring"     src/components/happy-ring.test.ts
run_web_unit_test "id verify edge" src/lib/id-verify-edge.test.ts
run_web_unit_test "topbar layout"  src/components/topbar-layout.test.ts
run_web_unit_test "player layout"  src/components/player-layout.test.ts
run_web_unit_test "lyric video layout" src/pages/lyric-video-layout.test.ts
run_web_unit_test "responsive card grids" src/pages/responsive-card-grids.test.ts
run_web_unit_test "api helpers"    src/lib/api-helpers.test.ts
run_web_unit_test "messages layout" src/pages/messages-layout.test.ts
run_web_unit_test "nonce refresh"  src/lib/nonce.test.ts
run_web_unit_test "my library actions" src/pages/my-library-actions.test.ts
run_web_unit_test "chat unread"    src/lib/chat-unread.test.ts
run_web_unit_test "appshell a11y"  src/components/appshell-a11y.test.ts
run_web_unit_test "search sheet a11y" src/components/search-sheet-a11y.test.ts
run_web_unit_test "player dialog"  src/components/player-dialog.test.ts
run_web_unit_test "contrast a11y"  src/components/contrast-a11y.test.ts
if [ -f tools/web-tests-preflight-gate.mjs ] && command -v node >/dev/null 2>&1; then
  wt=$(node tools/web-tests-preflight-gate.mjs --self-test 2>&1); wtrc=$?
  if [ $wtrc -eq 0 ]; then ok "$(printf '%s' "$wt" | tail -1)"
  else printf '%s\n' "$wt" | sed 's/^/    /'; fail "web test drift guard self-test failed"; mark; fi
  wt=$(node tools/web-tests-preflight-gate.mjs 2>&1); wtrc=$?
  if [ $wtrc -eq 0 ]; then ok "$(printf '%s' "$wt" | tail -1)"
  else printf '%s\n' "$wt" | sed 's/^/    /'; fail "artaquest-web test drift guard failed"; mark; fi
else fail "tools/web-tests-preflight-gate.mjs or node missing"; mark; fi
if [ -f wp-content/plugins/aquest/tools/test-cast-audio-ticket.php ] && command -v "$PHP" >/dev/null 2>&1; then
  at=$("$PHP" wp-content/plugins/aquest/tools/test-cast-audio-ticket.php 2>&1); atrc=$?
  if [ $atrc -eq 0 ]; then ok "cast audio ticket: $(printf '%s' "$at" | tail -1)"
  else printf '%s\n' "$at" | sed 's/^/    /'; fail "cast audio ticket tests failed"; mark; fi
fi
if [ -f tools/artacast-live-relay/test_audio_enhancer_worker.py ] && command -v python3 >/dev/null 2>&1; then
  aw=$(cd tools/artacast-live-relay && python3 -m unittest test_audio_enhancer_worker.py 2>&1); awrc=$?
  if [ $awrc -eq 0 ]; then ok "relay audio enhancer worker: $(printf '%s' "$aw" | tail -1)"
  else printf '%s\n' "$aw" | sed 's/^/    /'; fail "relay audio enhancer worker tests failed"; mark; fi
fi
if [ -f tools/artacast-live-relay/audio-ingest.test.mjs ] && command -v node >/dev/null 2>&1; then
  ai=$(cd tools/artacast-live-relay && node audio-ingest.test.mjs 2>&1); airc=$?
  if [ $airc -eq 0 ]; then ok "relay audio ingest: $(printf '%s' "$ai" | tail -1)"
  else printf '%s\n' "$ai" | sed 's/^/    /'; fail "relay audio ingest tests failed"; mark; fi
fi

# Fractional WPM is a REST number (integer rejects 148.3 with 400). The ship
# gate must fail closed when it has no freshness epoch, and the live cue
# builder must keep viewer text inside the injection boundary.
step "ArtaCast telemetry schema and ship gate"
if [ -f wp-content/plugins/aquest/tools/test-cast-telemetry-schema.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-telemetry-schema.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "telemetry schema test failed"; mark; fi
else fail "test-cast-telemetry-schema.php missing"; mark; fi
if [ -f tools/test_cast_ship_gate.py ]; then
  out=$(python3 tools/test_cast_ship_gate.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "ship-gate test failed"; mark; fi
else fail "test_cast_ship_gate.py missing"; mark; fi
if [ -f tools/test_lyric_video_client.py ]; then
  out=$(python3 -m unittest tools/test_lyric_video_client.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "lyric video notebook client tests ok"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "test_lyric_video_client.py failed"; mark; fi
else fail "test_lyric_video_client.py missing"; mark; fi
if [ -f tools/artacast-e2e/test_run_e2e_harness.py ]; then
  out=$(python3 tools/artacast-e2e/test_run_e2e_harness.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "e2e harness test failed"; mark; fi
else fail "test_run_e2e_harness.py missing"; mark; fi
if [ -f tools/artacast-e2e/test_summarize_10_checks.py ]; then
  out=$(python3 tools/artacast-e2e/test_summarize_10_checks.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "10-check summary test failed"; mark; fi
else fail "test_summarize_10_checks.py missing"; mark; fi
if [ -f tools/artacast-e2e/test_s91_check.py ]; then
  out=$(python3 tools/artacast-e2e/test_s91_check.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "s91_check: $(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "s91_check test failed"; mark; fi
else fail "test_s91_check.py missing"; mark; fi
if [ -f tools/artacast-e2e/test_s91_check_guards.py ]; then
  out=$(python3 tools/artacast-e2e/test_s91_check_guards.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "s91_check guards: $(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "s91_check guards test failed"; mark; fi
else fail "test_s91_check_guards.py missing"; mark; fi
if [ -f tools/artacast-live-show/test_live_show_15min_sim.py ]; then
  out=$(python3 -m unittest tools/artacast-live-show/test_live_show_15min_sim.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "artacast live-show 15min simulation tests ok"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "live-show 15min simulation test failed"; mark; fi
else fail "test_live_show_15min_sim.py missing"; mark; fi
if [ -f tools/artacast-relay-deploy/test_validate_deploy_env.py ]; then
  out=$(python3 -m unittest tools/artacast-relay-deploy/test_validate_deploy_env.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "relay deploy dry-run validator tests ok"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "relay deploy dry-run validator test failed"; mark; fi
else fail "test_validate_deploy_env.py missing"; mark; fi
if [ -f tools/artacast-relay-deploy/test_pre_run_check.py ]; then
  out=$(python3 -m unittest tools/artacast-relay-deploy/test_pre_run_check.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "relay pre-run readiness check tests ok"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "relay pre-run readiness check test failed"; mark; fi
else fail "test_pre_run_check.py missing"; mark; fi
if [ -f tools/artacast-relay-deploy/test_stream_url_file.py ]; then
  out=$(python3 -m unittest tools/artacast-relay-deploy/test_stream_url_file.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "relay RTMPS url mode tests ok"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "relay RTMPS url mode test failed"; mark; fi
else fail "test_stream_url_file.py missing"; mark; fi

# The 5-key pool, the audience sidecar, and the offline rehearsal harness (including
# the recording check that fails when audio goes silent and stays silent until the
# end). pytest and aiohttp are the harness's only extra dependencies. A laptop that
# already has them is used as-is; otherwise they go in a throwaway venv so CI and a
# checkout without them run the same suite, and the system Python stays untouched.
step "Artacast key pool, audience sidecar, rehearsal, and media checks"
PY=python3
if ! "$PY" -c "import pytest, aiohttp" >/dev/null 2>&1; then
  VENV="${TMPDIR:-/tmp}/aq-artacast-test-venv"
  if [ -x "$VENV/bin/python" ] && "$VENV/bin/python" -c "import pytest, aiohttp" >/dev/null 2>&1; then
    PY="$VENV/bin/python"
  elif "$PY" -m venv "$VENV" >/dev/null 2>&1 \
    && "$VENV/bin/pip" install --quiet --disable-pip-version-check pytest aiohttp >/dev/null 2>&1 \
    && "$VENV/bin/python" -c "import pytest, aiohttp" >/dev/null 2>&1; then
    PY="$VENV/bin/python"
  elif "$PY" -m pip install --quiet --disable-pip-version-check --break-system-packages pytest aiohttp >/dev/null 2>&1 \
    && python3 -c "import pytest, aiohttp" >/dev/null 2>&1; then
    PY=python3
  else
    fail "could not install pytest and aiohttp for the artacast rehearsal tests"
    mark
    PY=""
  fi
fi
if [ -n "$PY" ]; then
  out=$("$PY" -m pytest -q --tb=short --rootdir=. \
    relay/test_keypool.py \
    tools/rehearsal/test_rehearsal.py \
    tools/rehearsal/test_media_checks.py \
    tools/artacast-live-show/test_visual_v5.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "rehearsal: $(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | tail -50 | sed 's/^/    /'; fail "artacast rehearsal pytest failed"; mark; fi
  out=$("$PY" tools/artacast-live-show/test_live_cues.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "live cues: $(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | tail -40 | sed 's/^/    /'; fail "test_live_cues.py failed"; mark; fi
  out=$("$PY" tools/artacast-live-show/test_audience_agents.py 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "audience agents: $(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | tail -40 | sed 's/^/    /'; fail "test_audience_agents.py failed"; mark; fi
fi

# Secret names were simplified (Vault::ALIASES): old names must keep resolving, the vault migration
# must move ciphertext without touching a value, and the audit log must never see one.
step "Secret names — aliases, migration, rotation tiers"
if [ -f wp-content/plugins/aquest/tools/test-vault-names.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-vault-names.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL' | sed 's/^/    /'; fail "test-vault-names.php failed"; mark; fi
else skip "test-vault-names.php missing"; fi
# The Neon Google logins route (Vault::rest_neon): GitHub-token auth, allowlist, write access, rate
# limits, 404-when-unset, and that no token or password reaches the audit log. GitHub is scripted.
step "Neon logins route — auth, allowlist, limits, no leaks"
if [ -f wp-content/plugins/aquest/tools/test-secret-neon.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-secret-neon.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-secret-neon.php failed"; mark; fi
else skip "test-secret-neon.php missing"; fi

# The ArtaSite MCP server (Mcp.php): per-Neon token auth (hashes only), JSON-RPC, the commit and merge
# guards, the relay T-35 guard and the audit log — against stubbed WordPress and a scripted GitHub.
step "MCP server — auth, JSON-RPC, merge and relay guards"
if [ -f wp-content/plugins/aquest/tools/test-mcp.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-mcp.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-mcp.php failed"; mark; fi
else skip "test-mcp.php missing"; fi

# The Health pulse helpers (Health.php): summarise(), c(), hex_of(), check_brand() colour
# normalisation, ago() and kb() edge cases — standalone with stubbed WP helpers.
step "Health pulse helpers — summarise, brand colours, ago, kb"
if [ -f wp-content/plugins/aquest/tools/test-health.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-health.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-health.php failed"; mark; fi
else fail "test-health.php missing"; mark; fi

step "ArtaCast REST — error status passthrough and /cast/state Cache-Control"
if [ -f wp-content/plugins/aquest/tools/test-cast-rest.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-cast-rest.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-cast-rest.php failed"; mark; fi
else fail "test-cast-rest.php missing"; mark; fi

step "Happy leaderboard route — page self-heal, HTTP 200, SEO meta (#516)"
if [ -f wp-content/plugins/aquest/tools/test-happy-route.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-happy-route.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-happy-route.php failed"; mark; fi
else fail "test-happy-route.php missing"; mark; fi

step "Auth REST — aq_handle uniqueness and agent-handle protection (#511)"
if [ -f wp-content/plugins/aquest/tools/test-auth-rest-handle.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-auth-rest-handle.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-auth-rest-handle.php failed"; mark; fi
else fail "test-auth-rest-handle.php missing"; mark; fi

step "AQ_Auth_REST security guards — SeedProfiles, rate limits, lockout, reserved handles (#514)"
if [ -f wp-content/plugins/aquest/tools/test-auth-rest-guards.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-auth-rest-guards.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-auth-rest-guards.php failed"; mark; fi
else fail "test-auth-rest-guards.php missing"; mark; fi

step "ArtaChat purge_member — backticked blob SQL and attachment unlink (#587)"
if [ -f wp-content/plugins/aquest/tools/test-chat-purge-blob.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-chat-purge-blob.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-chat-purge-blob.php failed"; mark; fi
else fail "test-chat-purge-blob.php missing"; mark; fi

step "Video conferencing backend — Rooms/Meetings query reduction, ICE backoff, beacon cleanup (#584)"
if [ -f wp-content/plugins/aquest/tools/test-vc-backend-584.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-vc-backend-584.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-vc-backend-584.php failed"; mark; fi
else fail "test-vc-backend-584.php missing"; mark; fi
step "ArtaChat list_chats — purge expired disappearing messages before unread and last_at (#588)"
if [ -f wp-content/plugins/aquest/tools/test-chat-list-expired.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-chat-list-expired.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-chat-list-expired.php failed"; mark; fi
else fail "test-chat-list-expired.php missing"; mark; fi

if [ -f wp-content/plugins/aquest/tools/test-seo-og-image.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-seo-og-image.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-seo-og-image.php failed"; mark; fi
else fail "test-seo-og-image.php missing"; mark; fi

step "SEO sitemap & route metadata — /news/ exclusion + 301, /topics/ & /finances/ meta (#603)"
if [ -f wp-content/plugins/aquest/tools/test-seo-sitemap-603.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/test-seo-sitemap-603.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-seo-sitemap-603.php failed"; mark; fi
else fail "test-seo-sitemap-603.php missing"; mark; fi

step "AutoPublishStatus & Queue — TikTok/SoundCloud refresh-triad missing_secrets & error scrubbing (#631)"
if [ -f wp-content/plugins/aquest/tools/test-autopublish-refresh-secrets.php ]; then
  out=$("$PHP" wp-content/plugins/aquest/tools/test-autopublish-refresh-secrets.php 2>&1); rc=$?
  if [ $rc -eq 0 ]; then ok "$(printf '%s' "$out" | tail -1)"
  elif [ $rc -eq 2 ]; then skip "$(printf '%s' "$out" | grep -E '^SKIP' | head -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-autopublish-refresh-secrets.php failed"; mark; fi
else fail "test-autopublish-refresh-secrets.php missing"; mark; fi

# WP-only aquest PHP test harnesses (require a live WordPress runtime via `studio wp eval`,
# not runnable standalone in preflight). Checked by tools/php-tests-preflight-gate.mjs.
# shellcheck disable=SC2034
AQ_WP_ONLY_PHP_TESTS=(
  test-model.php         # requires live WP (ABSPATH/$wpdb/wp_create_user); built on course model purged 2026-07-13
  test-sync-lessons.php  # requires live WP (ABSPATH/$wpdb/delete_option) for ID-preserving lesson sync harness
)

# Guard against unwired wp-content/plugins/aquest/tools/test-*.php harnesses (#241):
# every test-*.php on disk must be either executed in this script or listed in AQ_WP_ONLY_PHP_TESTS.
step "Aquest PHP test drift guard"
if [ -f tools/php-tests-preflight-gate.mjs ] && command -v node >/dev/null 2>&1; then
  pt=$(node tools/php-tests-preflight-gate.mjs --self-test 2>&1); ptrc=$?
  if [ $ptrc -eq 0 ]; then ok "$(printf '%s' "$pt" | tail -1)"
  else printf '%s\n' "$pt" | sed 's/^/    /'; fail "php test drift guard self-test failed"; mark; fi
  pt=$(node tools/php-tests-preflight-gate.mjs 2>&1); ptrc=$?
  if [ $ptrc -eq 0 ]; then ok "$(printf '%s' "$pt" | tail -1)"
  else printf '%s\n' "$pt" | sed 's/^/    /'; fail "aquest PHP test drift guard failed"; mark; fi
else fail "tools/php-tests-preflight-gate.mjs or node missing"; mark; fi

if [ -f tools/test-locale-router-paths.sh ]; then
  if out=$(bash tools/test-locale-router-paths.sh 2>&1); then ok "$out"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "test-locale-router-paths.sh failed"; mark; fi
else fail "tools/test-locale-router-paths.sh missing"; mark; fi

step "Classic theme skip-link and single <main id=\"main\"> landmark (#599)"
if [ -f tools/test-classic-theme-main-landmark.php ]; then
  if out=$("$PHP" tools/test-classic-theme-main-landmark.php 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL|Fatal' | sed 's/^/    /'; fail "test-classic-theme-main-landmark.php failed"; mark; fi
else fail "tools/test-classic-theme-main-landmark.php missing"; mark; fi
# tools/neon-creds.sh against a fake gh and curl: partial-reply merge, token failure, bad replies,
# status messages. Temp files and made-up values only.
step "Neon credentials script — merge, token failure, bad replies"
if [ -f tools/test-neon-creds.sh ]; then
  if out=$(bash tools/test-neon-creds.sh 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL' | sed 's/^/    /'; fail "test-neon-creds.sh failed"; mark; fi
else skip "test-neon-creds.sh missing"; fi
# tools/mcp-tokens.sh: A-F minting, --only F byte-identical preservation of A-E, --hashes, --rotate.
step "MCP tokens script — A-F minting and --only preservation"
if [ -f tools/test-mcp-tokens.sh ]; then
  if out=$(bash tools/test-mcp-tokens.sh 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | grep -E '^FAIL' | sed 's/^/    /'; fail "test-mcp-tokens.sh failed"; mark; fi
else fail "test-mcp-tokens.sh missing"; mark; fi
step "docs/SECRETS.md matches the secret registry"
if [ -f wp-content/plugins/aquest/tools/secrets-doc.php ]; then
  if out=$("$PHP" wp-content/plugins/aquest/tools/secrets-doc.php --check 2>&1); then ok "$out"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "regenerate docs/SECRETS.md"; mark; fi
else skip "secrets-doc.php missing"; fi

# The platform names no AI vendor or model outside a short, reasoned allow-list.
step "No AI vendor names outside the allow-list"
if [ -x tools/vendor-names-gate.sh ]; then
  if out=$(bash tools/vendor-names-gate.sh 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/  /'; fail "vendor names found — rename them, or add a reasoned entry to tools/vendor-names-allow.txt"; mark; fi
else skip "tools/vendor-names-gate.sh missing"; fi

# The pull-request body is not in this clone, so the real gate lives in
# .github/workflows/pr-protocol.yml and runs this same script on the body.
# What CAN rot here is the parser. The self-test is a blank template, a
# self-review, SHIP / Approve / FIX-THEN-SHIP with yes, Reject, pending, any
# MUSTs value other than yes, the bold and plain label forms, and the
# Dependabot exemption — if any of those flips, the workflow would wave
# through the thing it exists to stop.
step "Actor-critic PR fields"
if [ -f tools/pr-protocol-check.py ]; then
  if out=$(python3 tools/pr-protocol-check.py --self-test 2>&1); then ok "$(printf '%s' "$out" | tail -1)"
  else printf '%s\n' "$out" | sed 's/^/    /'; fail "actor-critic field check broke"; mark; fi
else fail "tools/pr-protocol-check.py missing"; mark; fi

# ── 6. Typecheck, lint, build ──────────────────────────────────────────────────────────────────
step "Typecheck, lint, build"
if [ ! -d artaquest-web/node_modules ]; then
  # Keep npm's own words. Discarding them cost a deploy: `npm ci` failed on the runner, every step
  # after it failed too for want of node_modules, and the log said only "npm ci failed" — so nothing
  # distinguished a broken lockfile from a registry hiccup, and the same lockfile installed cleanly
  # on the laptop seconds later. The output is printed ONLY on failure, so a green run stays quiet.
  # onnxruntime-node's postinstall tries to download a Linux CUDA tarball (nvcc missing
  # → assumes CUDA 12) that 404s on GitHub runners and blocked the 1.25.32 artifact.
  # CPU ONNX is enough for this build. See ONNXRUNTIME_NODE_INSTALL_CUDA=skip.
  if ! npm_out=$( cd artaquest-web && ONNXRUNTIME_NODE_INSTALL_CUDA=skip npm ci --no-audit --fund=false 2>&1 ); then
    printf '%s\n' "$npm_out" | tail -30 | sed 's/^/    /'
    fail "npm ci failed"; mark
  fi
fi
# -p tsconfig.app.json IS REQUIRED. A bare `tsc --noEmit` resolves the solution-style root config,
# which references projects and checks NOTHING — it exits 0 on a tree full of errors.
( cd artaquest-web && ./node_modules/.bin/tsc --noEmit -p tsconfig.app.json ) && ok "tsc clean" || { fail "tsc failed"; mark; }
# Only what this push CHANGED. A full run reports ~35 pre-existing errors, and a gate that can never
# go green means nothing ever deploys.
if [ -n "$BASE" ]; then
  files=$(echo "$CHANGED" | grep -E '^artaquest-web/src/.*\.tsx?$' | sed 's|^artaquest-web/||' || true)
  # A file deleted in this range is not there to lint; passing it makes eslint exit non-zero on a
  # correct change.
  live=""; for f in $files; do [ -f "artaquest-web/$f" ] && live="$live $f"; done
  if [ -n "${live// /}" ]; then
    # shellcheck disable=SC2086
    ( cd artaquest-web && ./node_modules/.bin/eslint --no-warn-ignored $live ) && ok "eslint clean ($(echo $live | wc -w | tr -d ' ') changed)" || { fail "eslint failed"; mark; }
  else skip "no TS/TSX changed"; fi
fi
if [ "$FAST" = "1" ]; then skip "build skipped (--fast)"
else
  ( cd artaquest-web && npm run build >/dev/null 2>&1 ) && ok "bundle built" || { fail "vite build failed"; mark; }
  # A zero exit from the bundler is not proof the output is usable, and the deploy REPLACES the live
  # bundle, so a hollow build would take the site down.
  app=wp-content/themes/artaquest-theme/app
  files=$(find "$app" -type f 2>/dev/null | wc -l | tr -d ' ')
  entry=$(ls "$app"/assets/index-*.js 2>/dev/null | wc -l | tr -d ' ')
  if [ -f "$app/index.html" ] && [ "$entry" -ge 1 ] && [ "$files" -ge 50 ]; then ok "$files files, $entry entry chunk"
  else fail "build output looks hollow ($files files, $entry entry)"; mark; fi
fi

echo
if [ $BAD -eq 0 ]; then printf "%s✓ preflight green — safe to push%s\n" "$G" "$OFF"
else printf "%s✗ preflight failed — do not push%s\n" "$R" "$OFF"; fi
exit $BAD
