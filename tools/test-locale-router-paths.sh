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

# 2. Functional test of routerPath() stripping active locale prefix and preserving external URLs.
node -e '
const fs = require("fs");
const src = fs.readFileSync("artaquest-web/src/lib/wp.ts", "utf8");
const m = src.match(/export function routerPath\([\s\S]*?\n\}/);
if (!m) {
  console.error("FAIL: routerPath not found in artaquest-web/src/lib/wp.ts");
  process.exit(1);
}
const fnCode = m[0]
  .replace("export function routerPath(href: string): string", "function routerPath(href)")
  .replace("(window as unknown as { AQ_I18N?: { current?: string } })", "window")
  + "\nreturn routerPath;";
const routerPath = new Function(fnCode)();

const assert = require("assert");
global.window = { location: { origin: "https://artaquest.com" }, AQ_I18N: { current: "fa" } };
assert.strictEqual(routerPath("/fa/u/artafather/"), "/u/artafather/");
assert.strictEqual(routerPath("/fa/"), "/");
assert.strictEqual(routerPath("/fa"), "/");
assert.strictEqual(routerPath("/fa?box=meetings"), "/?box=meetings");
assert.strictEqual(routerPath("/u/artafather/"), "/u/artafather/");
assert.strictEqual(routerPath("/lab/"), "/lab/");
assert.strictEqual(routerPath("https://artaquest.com/fa/meet/123"), "/meet/123");
assert.strictEqual(routerPath("https://example.com/fa/foo"), "https://example.com/fa/foo");
global.window = { location: { origin: "https://artaquest.com" }, AQ_I18N: { current: "en" } };
assert.strictEqual(routerPath("/lab/"), "/lab/");
assert.strictEqual(routerPath("/ceo/"), "/ceo/");
console.log("PASS: routerPath regression checks");
'
