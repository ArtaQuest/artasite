#!/usr/bin/env node
// Guard against drift between wp-content/plugins/aquest/tools/test-*.php and tools/preflight.sh.
// Fails if any test-*.php on disk is neither executed by tools/preflight.sh nor explicitly
// listed in AQ_WP_ONLY_PHP_TESTS in tools/preflight.sh.

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(__dirname, '..');
const AQ_TOOLS_DIR = path.join(ROOT, 'wp-content', 'plugins', 'aquest', 'tools');

export function listDiskPhpTests(toolsDir = AQ_TOOLS_DIR) {
  return fs
    .readdirSync(toolsDir, { withFileTypes: true })
    .filter((d) => (d.isFile() || d.isSymbolicLink()) && /^test-.+\.php$/.test(d.name))
    .map((d) => d.name)
    .sort();
}

export function extractWiredPhpTests(preflightText) {
  const wired = new Set();
  for (const rawLine of preflightText.split(/\r?\n/)) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) continue;
    const code = line.replace(/\s+#.*$/, '');
    if (/^run_aq_php_test\s*\(\s*\)/.test(code)) continue;
    if (/\brun_aq_php_test\b/.test(code)) {
      for (const m of code.matchAll(/\b(test-[^\s'")`]+\.php)\b/g)) {
        wired.add(m[1]);
      }
      continue;
    }
    for (const m of code.matchAll(
      /(?:"\$PHP"|\$PHP|\bphp)\s+["']?wp-content\/plugins\/aquest\/tools\/(test-[^\s'")`]+\.php)["']?/g,
    )) {
      wired.add(m[1]);
    }
  }
  return wired;
}

export function extractWpOnlyPhpTests(preflightText) {
  const wpOnly = new Set();
  let inArray = false;
  for (const rawLine of preflightText.split(/\r?\n/)) {
    const trimmed = rawLine.trim();
    if (!inArray) {
      const m = trimmed.match(/^AQ_WP_ONLY_PHP_TESTS=\((.*)$/);
      if (!m) continue;
      inArray = true;
      const code = m[1].replace(/#.*$/, '');
      const closeIdx = code.indexOf(')');
      const segment = closeIdx >= 0 ? code.slice(0, closeIdx) : code;
      for (const tm of segment.matchAll(/\b(test-[^\s'")`]+\.php)\b/g)) {
        wpOnly.add(tm[1]);
      }
      if (closeIdx >= 0) inArray = false;
      continue;
    }
    const code = trimmed.replace(/#.*$/, '');
    const closeIdx = code.indexOf(')');
    const segment = closeIdx >= 0 ? code.slice(0, closeIdx) : code;
    for (const tm of segment.matchAll(/\b(test-[^\s'")`]+\.php)\b/g)) {
      wpOnly.add(tm[1]);
    }
    if (closeIdx >= 0) inArray = false;
  }
  return wpOnly;
}

export function checkPhpTestsPreflight(diskTests, preflightText) {
  if (!Array.isArray(diskTests) || diskTests.length === 0) {
    return {
      ok: false,
      diskTests: diskTests || [],
      wired: new Set(),
      wpOnly: new Set(),
      wiredCount: 0,
      wpOnlyMatched: [],
      missing: [],
      error: 'no test-*.php files found in wp-content/plugins/aquest/tools',
    };
  }
  const wired = extractWiredPhpTests(preflightText);
  const wpOnly = extractWpOnlyPhpTests(preflightText);
  const missing = [];
  const wpOnlyMatched = [];
  let wiredCount = 0;

  for (const t of diskTests) {
    if (wired.has(t)) {
      wiredCount++;
    } else if (wpOnly.has(t)) {
      wpOnlyMatched.push(t);
    } else {
      missing.push(t);
    }
  }
  return {
    ok: missing.length === 0,
    diskTests,
    wired,
    wpOnly,
    wiredCount,
    wpOnlyMatched,
    missing,
    error: null,
  };
}

function runSelfTest() {
  // 1. Direct "$PHP" execution, run_aq_php_test, and AQ_WP_ONLY_PHP_TESTS all count as accounted for.
  const r1 = checkPhpTestsPreflight(
    ['test-a.php', 'test-b.php', 'test-wp.php'],
    [
      'out=$("$PHP" wp-content/plugins/aquest/tools/test-a.php 2>&1); rc=$?',
      'run_aq_php_test "B" test-b.php',
      'AQ_WP_ONLY_PHP_TESTS=(',
      '  test-wp.php  # requires live WP (ABSPATH/$wpdb)',
      ')',
    ].join('\n'),
  );
  assert.equal(r1.ok, true);
  assert.equal(r1.wiredCount, 2);
  assert.deepEqual(r1.wpOnlyMatched, ['test-wp.php']);
  assert.deepEqual(r1.missing, []);

  // 2. Adding an unlisted test-foo.php fails loudly and names it.
  const r2 = checkPhpTestsPreflight(
    ['test-a.php', 'test-foo.php'],
    'run_aq_php_test "A" test-a.php\n',
  );
  assert.equal(r2.ok, false);
  assert.deepEqual(r2.missing, ['test-foo.php']);

  // 3. Commented-out invocations and non-executing mentions do not count as wired.
  const r3 = checkPhpTestsPreflight(
    ['test-a.php', 'test-commented.php', 'test-check-only.php'],
    [
      'run_aq_php_test "A" test-a.php',
      '# run_aq_php_test "Commented" test-commented.php',
      '# out=$("$PHP" wp-content/plugins/aquest/tools/test-commented.php 2>&1)',
      'if [ -f wp-content/plugins/aquest/tools/test-check-only.php ]; then echo hi; fi',
    ].join('\n'),
  );
  assert.equal(r3.ok, false);
  assert.deepEqual(r3.missing, ['test-commented.php', 'test-check-only.php']);

  // 4. Commented-out entries inside AQ_WP_ONLY_PHP_TESTS do not count as excluded.
  const r4 = checkPhpTestsPreflight(
    ['test-a.php', 'test-disabled.php'],
    [
      'run_aq_php_test "A" test-a.php',
      'AQ_WP_ONLY_PHP_TESTS=(',
      '  # test-disabled.php  # commented out',
      ')',
    ].join('\n'),
  );
  assert.equal(r4.ok, false);
  assert.deepEqual(r4.missing, ['test-disabled.php']);

  // 5. Empty disk test list fails loudly rather than silently passing.
  const r5 = checkPhpTestsPreflight([], 'run_aq_php_test "A" test-a.php\n');
  assert.equal(r5.ok, false);
  assert.ok(r5.error);

  console.log('php-tests-preflight-gate self-test: 5/5 passed');
}

function main() {
  if (process.argv.includes('--self-test')) {
    runSelfTest();
    return;
  }
  const preflightPath = path.join(ROOT, 'tools', 'preflight.sh');
  const preflightText = fs.readFileSync(preflightPath, 'utf8');
  const diskTests = listDiskPhpTests(AQ_TOOLS_DIR);
  const res = checkPhpTestsPreflight(diskTests, preflightText);

  if (res.error) {
    console.error(`FAIL ${res.error}`);
    process.exit(1);
  }
  if (!res.ok) {
    console.error(
      `FAIL unwired wp-content/plugins/aquest/tools/test-*.php file(s): ${res.missing.join(', ')}`,
    );
    console.error(
      'Wire each harness into tools/preflight.sh (via run_aq_php_test) or list it in AQ_WP_ONLY_PHP_TESTS with a reason.',
    );
    process.exit(1);
  }
  const suffix = res.wpOnlyMatched.length
    ? ` + ${res.wpOnlyMatched.length} WP-only (${res.wpOnlyMatched.join(', ')})`
    : '';
  console.log(
    `php test drift guard: ${res.wiredCount}/${res.diskTests.length} aquest PHP tests wired in preflight${suffix}`,
  );
}

main();
