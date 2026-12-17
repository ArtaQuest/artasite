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
KEYPAT='(sk-ant-[A-Za-z0-9_-]{20,})|(ghp_[A-Za-z0-9]{30,})|(gho_[A-Za-z0-9]{30,})|(github_pat_[A-Za-z0-9_]{30,})|(AKIA[0-9A-Z]{16})|(ASIA[0-9A-Z]{16})|(sk_live_[A-Za-z0-9]{20,})|(rk_live_[A-Za-z0-9]{20,})|(hf_[A-Za-z0-9]{30,})|(xox[baprs]-[A-Za-z0-9-]{10,})|(AIza[0-9A-Za-z_-]{35})|(ya29\.[0-9A-Za-z_-]{20,})|(SG\.[A-Za-z0-9_-]{20,})|(eyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.)|(-----BEGIN [A-Z ]*PRIVATE KEY)'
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
  grep -oE "$pat" "$src/Rest.php" | grep -oE "'[A-Z][A-Za-z0-9_]+::[a-z0-9_]+'$""
  grep -oE "$pat" "$src/Rest.php" | grep -oE "'[A-Z][A-Za-z0-9_]+::[a-z0-9_]+'$""
