#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

# 1. Static guard: no React Router <Link to={localePath(...)}> or nav/navigate(localePath(...)).
matches=$(grep -rnE '<Link[^>]*\bto=\{\s*localePath\(|\b(nav|navigate)\(\s*localePath\(' artaquest-web/src || true)
if [ -n "$matches" ]; then
  echo "FAIL: found localePath() passed to React Router Link/nav/navigate:"
  echo "$matches"
  exit 1
fi

# 2. Functional test of routerPath() stripping active locale prefix (including hyphenated locales)
#    and preserving external URLs.
node --input-type=module -e '
import assert from "node:assert/strict";
import { routerPath } from "./artaquest-web/src/lib/locale-routing.ts";

globalThis.window = { location: { origin: "https://artaquest.com" }, AQ_I18N: { current: "fa" } };
assert.strictEqual(routerPath("/fa/u/artafather/"), "/u/artafather/");
assert.strictEqual(routerPath("/fa/"), "/");
assert.strictEqual(routerPath("/fa"), "/");
assert.strictEqual(routerPath("/fa?box=meetings"), "/?box=meetings");
assert.strictEqual(routerPath("/u/artafather/"), "/u/artafather/");
assert.strictEqual(routerPath("/lab/"), "/lab/");
assert.strictEqual(routerPath("https://artaquest.com/fa/meet/123"), "/meet/123");
assert.strictEqual(routerPath("https://example.com/fa/foo"), "https://example.com/fa/foo");

globalThis.window = { location: { origin: "https://artaquest.com" }, AQ_I18N: { current: "zh-tw" } };
assert.strictEqual(routerPath("/zh-tw/about"), "/about");
assert.strictEqual(routerPath("/zh-tw/"), "/");
assert.strictEqual(routerPath("/zh-tw"), "/");
assert.strictEqual(routerPath("/zh-tw?box=meetings"), "/?box=meetings");
assert.strictEqual(routerPath("https://artaquest.com/zh-tw/meet/123"), "/meet/123");

globalThis.window = { location: { origin: "https://artaquest.com" }, AQ_I18N: { current: "mni-mtei" } };
assert.strictEqual(routerPath("/mni-mtei/about"), "/about");
assert.strictEqual(routerPath("/mni-mtei/"), "/");
assert.strictEqual(routerPath("/mni-mtei"), "/");

globalThis.window = { location: { origin: "https://artaquest.com" }, AQ_I18N: { current: "en" } };
assert.strictEqual(routerPath("/lab/"), "/lab/");
assert.strictEqual(routerPath("/ceo/"), "/ceo/");
console.log("PASS: routerPath regression checks");
'
