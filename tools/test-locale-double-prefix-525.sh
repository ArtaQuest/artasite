#!/usr/bin/env bash
# Regression test for #525: ensure no React Router <Link to={localePath(...)}> or nav(localePath(...))
# double-prefixes non-English routes under BrowserRouter basename.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
bash "$ROOT/tools/test-locale-router-paths.sh"
