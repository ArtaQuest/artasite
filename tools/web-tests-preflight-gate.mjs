#!/usr/bin/env node
// Guard against drift between artaquest-web/package.json scripts.test and tools/preflight.sh.
// Fails if any *.test.ts listed in scripts.test is not executed by tools/preflight.sh
// (except entries explicitly listed in ALLOWED_UNWIRED).

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(__dirname, '..');

// Allowed unwired test files while tracked in an active fix issue.
export const ALLOWED_UNWIRED = new Set();

export function extractPackageTestFiles(pkgJsonText) {
  const pkg = JSON.parse(pkgJsonText);
  const testScript = pkg?.scripts?.test;
  if (typeof testScript !== 'string' || !testScript.trim()) {
    throw new Error('artaquest-web/package.json has no scripts.test');
  }
  const matches = testScript.match(/(?:\.\/)?[^\s'"]+\.test\.ts/g) || [];
  return [...new Set(matches.map((m) => m.replace(/^\.\//, '')))];
}

export function extractPreflightTestFiles(preflightText) {
  const wired = new Set();
  for (const rawLine of preflightText.split(/\r?\n/)) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) continue;
    const code = line.replace(/\s+#.*$/, '');
    if (/^run_web_unit_test\s*\(\s*\)/.test(code)) continue;
    if (!/\b(?:node\s+--test|run_web_unit_test)\b/.test(code)) continue;
    for (const m of code.matchAll(/(?:artaquest-web\/)?([^\s'"`)]+\.test\.ts)/g)) {
      wired.add(m[1].replace(/^\.\//, ''));
    }
  }
  return wired;
}

export function checkWebTestsPreflight(pkgJsonText, preflightText, allowed = ALLOWED_UNWIRED) {
  const pkgTests = extractPackageTestFiles(pkgJsonText);
  if (pkgTests.length === 0) {
    return {
      ok: false,
      pkgTests,
      wired: new Set(),
      missing: [],
      allowedSkipped: [],
      error: 'no *.test.ts files found in artaquest-web/package.json scripts.test',
    };
  }
  const wired = extractPreflightTestFiles(preflightText);
  const missing = [];
  const allowedSkipped = [];
  for (const t of pkgTests) {
    if (wired.has(t)) continue;
    if (allowed.has(t)) allowedSkipped.push(t);
    else missing.push(t);
  }
  return { ok: missing.length === 0, pkgTests, wired, missing, allowedSkipped, error: null };
}

function runSelfTest() {
  const makePkg = (tests) => JSON.stringify({ scripts: { test: `node --test ${tests.join(' ')}` } });

  // 1. Direct node --test and run_web_unit_test both count as wired.
  const r1 = checkWebTestsPreflight(
    makePkg(['src/a.test.ts', 'src/b.test.ts']),
    [
      'out=$(node --test artaquest-web/src/a.test.ts 2>&1)',
      'run_web_unit_test "b" src/b.test.ts',
    ].join('\n'),
  );
  assert.equal(r1.ok, true);
  assert.deepEqual(r1.missing, []);

  // 2. Adding a test to package.json without wiring it in preflight fails.
  const r2 = checkWebTestsPreflight(
    makePkg(['src/a.test.ts', 'src/unwired.test.ts']),
    'run_web_unit_test "a" src/a.test.ts\n',
  );
  assert.equal(r2.ok, false);
  assert.deepEqual(r2.missing, ['src/unwired.test.ts']);

  // 3. Commented-out invocations in preflight do not count as wired.
  const r3 = checkWebTestsPreflight(
    makePkg(['src/a.test.ts', 'src/commented.test.ts']),
    [
      'run_web_unit_test "a" src/a.test.ts',
      '# run_web_unit_test "commented" src/commented.test.ts',
      '# node --test artaquest-web/src/commented.test.ts',
    ].join('\n'),
  );
  assert.equal(r3.ok, false);
  assert.deepEqual(r3.missing, ['src/commented.test.ts']);

  // 4. Allowed unwired entry passes while unwired, and also passes once wired.
  const customAllowed = new Set(['src/lib/allowed-example.test.ts']);
  const r4a = checkWebTestsPreflight(
    makePkg(['src/a.test.ts', 'src/lib/allowed-example.test.ts']),
    'run_web_unit_test "a" src/a.test.ts\n',
    customAllowed,
  );
  assert.equal(r4a.ok, true);
  assert.deepEqual(r4a.allowedSkipped, ['src/lib/allowed-example.test.ts']);

  const r4b = checkWebTestsPreflight(
    makePkg(['src/a.test.ts', 'src/lib/allowed-example.test.ts']),
    'run_web_unit_test "a" src/a.test.ts\nrun_web_unit_test "allowed example" src/lib/allowed-example.test.ts\n',
    customAllowed,
  );
  assert.equal(r4b.ok, true);
  assert.deepEqual(r4b.allowedSkipped, []);

  // 5. Empty scripts.test fails loudly rather than silently passing.
  const r5 = checkWebTestsPreflight(
    JSON.stringify({ scripts: { test: 'node --test' } }),
    'run_web_unit_test "a" src/a.test.ts\n',
  );
  assert.equal(r5.ok, false);
  assert.ok(r5.error);

  console.log('web-tests-preflight-gate self-test: 6/6 passed');
}

function main() {
  if (process.argv.includes('--self-test')) {
    runSelfTest();
    return;
  }
  const pkgPath = path.join(ROOT, 'artaquest-web', 'package.json');
  const preflightPath = path.join(ROOT, 'tools', 'preflight.sh');
  const pkgText = fs.readFileSync(pkgPath, 'utf8');
  const preflightText = fs.readFileSync(preflightPath, 'utf8');
  const res = checkWebTestsPreflight(pkgText, preflightText);

  if (res.error) {
    console.error(`FAIL ${res.error}`);
    process.exit(1);
  }
  if (!res.ok) {
    console.error(
      `FAIL unwired artaquest-web test(s) in package.json scripts.test: ${res.missing.join(', ')}`,
    );
    console.error('Wire each file into tools/preflight.sh (via run_web_unit_test) so CI runs it.');
    process.exit(1);
  }
  const wiredCount = res.pkgTests.length - res.allowedSkipped.length;
  const suffix = res.allowedSkipped.length
    ? ` (${res.allowedSkipped.length} allowed: ${res.allowedSkipped.join(', ')})`
    : '';
  console.log(
    `web test drift guard: ${wiredCount}/${res.pkgTests.length} package.json tests wired in preflight${suffix}`,
  );
}

main();
