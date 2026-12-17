#!/usr/bin/env node
// Guard against drift between artaquest-web/src/**/*.test.{ts,tsx,mjs},
// artaquest-web/package.json scripts.test, and tools/preflight.sh.
// Fails if:
//  1. Any *.test.{ts,tsx,mjs} listed in scripts.test is not executed by tools/preflight.sh
//     (except entries explicitly listed in ALLOWED_UNWIRED).
//  2. Any *.test.{ts,tsx,mjs} file on disk under artaquest-web/src (excluding node_modules)
//     is in neither scripts.test nor tools/preflight.sh (except ALLOWED_UNWIRED).

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT = path.resolve(__dirname, '..');

const TEST_FILE_BASENAME_RE = /\.test\.(?:tsx|ts|mjs)$/;

// Allowed unwired or unlisted test files while tracked in an active fix issue.
export const ALLOWED_UNWIRED = new Set();

export function extractPackageTestFiles(pkgJsonText) {
  const pkg = JSON.parse(pkgJsonText);
  const testScript = pkg?.scripts?.test;
  if (typeof testScript !== 'string' || !testScript.trim()) {
    throw new Error('artaquest-web/package.json has no scripts.test');
  }
  const matches = testScript.match(/(?:\.\/)?[^\s'"]+\.test\.(?:tsx|ts|mjs)\b/g) || [];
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
    for (const m of code.matchAll(/(?:artaquest-web\/)?([^\s'"`)]+\.test\.(?:tsx|ts|mjs))\b/g)) {
      wired.add(m[1].replace(/^\.\//, ''));
    }
  }
  return wired;
}

export function findDiskTestFiles(srcDir, prefix = 'src') {
  const found = [];
  function walk(dir, relPrefix) {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      if (entry.name === 'node_modules') continue;
      const fullPath = path.join(dir, entry.name);
      const relPath = path.posix.join(relPrefix, entry.name);
      if (entry.isDirectory()) {
        walk(fullPath, relPath);
      } else if (entry.isFile() && TEST_FILE_BASENAME_RE.test(entry.name)) {
        found.push(relPath);
      }
    }
  }
  walk(srcDir, prefix);
  found.sort();
  return found;
}

export function checkWebTestsPreflight(
  pkgJsonText,
  preflightText,
  allowed = ALLOWED_UNWIRED,
  diskTests = null,
) {
  const pkgTests = extractPackageTestFiles(pkgJsonText);
  if (pkgTests.length === 0) {
    return {
      ok: false,
      pkgTests,
      wired: new Set(),
      missing: [],
      unlisted: [],
      allowedSkipped: [],
      error: 'no *.test.{ts,tsx,mjs} files found in artaquest-web/package.json scripts.test',
    };
  }
  const pkgSet = new Set(pkgTests);
  const wired = extractPreflightTestFiles(preflightText);
  const missing = [];
  const unlisted = [];
  const allowedSkippedSet = new Set();

  for (const t of pkgTests) {
    if (wired.has(t)) continue;
    if (allowed.has(t)) allowedSkippedSet.add(t);
    else missing.push(t);
  }

  if (Array.isArray(diskTests)) {
    for (const rawFile of diskTests) {
      const f = rawFile.replace(/^\.\//, '');
      if (pkgSet.has(f) || wired.has(f)) continue;
      if (allowed.has(f)) allowedSkippedSet.add(f);
      else unlisted.push(f);
    }
  }

  const allowedSkipped = [...allowedSkippedSet];
  return {
    ok: missing.length === 0 && unlisted.length === 0,
    pkgTests,
    wired,
    missing,
    unlisted,
    allowedSkipped,
    error: null,
  };
}

function runSelfTest() {
  const makePkg = (tests) => JSON.stringify({ scripts: { test: `node --test ${tests.join(' ')}` } });

  // 1. Direct node --test and run_web_unit_test both count as wired (ts, tsx, mjs).
  const r1 = checkWebTestsPreflight(
    makePkg(['src/a.test.ts', 'src/b.test.tsx', 'src/c.test.mjs']),
    [
      'out=$(node --test artaquest-web/src/a.test.ts 2>&1)',
      'run_web_unit_test "b" src/b.test.tsx',
      'run_web_unit_test "c" src/c.test.mjs',
    ].join('\n'),
    ALLOWED_UNWIRED,
    ['src/a.test.ts', 'src/b.test.tsx', 'src/c.test.mjs'],
  );
  assert.equal(r1.ok, true);
  assert.deepEqual(r1.missing, []);
  assert.deepEqual(r1.unlisted, []);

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

  // 6. On-disk test file listed in neither scripts.test nor preflight fails with that file's name.
  const r6 = checkWebTestsPreflight(
    makePkg(['src/a.test.ts']),
    'run_web_unit_test "a" src/a.test.ts\n',
    customAllowed,
    ['src/a.test.ts', 'src/lib/unlisted.test.ts', 'src/lib/allowed-example.test.ts'],
  );
  assert.equal(r6.ok, false);
  assert.deepEqual(r6.unlisted, ['src/lib/unlisted.test.ts']);
  assert.deepEqual(r6.allowedSkipped, ['src/lib/allowed-example.test.ts']);

  // 7. findDiskTestFiles walks nested dirs for *.test.{ts,tsx,mjs} and skips node_modules.
  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'web-tests-gate-'));
  try {
    fs.mkdirSync(path.join(tmpDir, 'lib'), { recursive: true });
    fs.mkdirSync(path.join(tmpDir, 'node_modules', 'pkg'), { recursive: true });
    fs.writeFileSync(path.join(tmpDir, 'a.test.ts'), '');
    fs.writeFileSync(path.join(tmpDir, 'lib', 'b.test.tsx'), '');
    fs.writeFileSync(path.join(tmpDir, 'lib', 'c.test.mjs'), '');
    fs.writeFileSync(path.join(tmpDir, 'lib', 'helper.ts'), '');
    fs.writeFileSync(path.join(tmpDir, 'node_modules', 'pkg', 'ignored.test.ts'), '');

    const disk = findDiskTestFiles(tmpDir);
    assert.deepEqual(disk, ['src/a.test.ts', 'src/lib/b.test.tsx', 'src/lib/c.test.mjs']);

    const r7 = checkWebTestsPreflight(
      makePkg(['src/a.test.ts']),
      'run_web_unit_test "a" src/a.test.ts\n',
      new Set(),
      disk,
    );
    assert.equal(r7.ok, false);
    assert.deepEqual(r7.unlisted, ['src/lib/b.test.tsx', 'src/lib/c.test.mjs']);
  } finally {
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }

  // 8. Importing the module does not execute main().
  const modUrl = pathToFileURL(__filename).href;
  const importOut = execFileSync(
    process.execPath,
    ['--input-type=module', '-e', `import * as m from ${JSON.stringify(modUrl)}; if (typeof m.findDiskTestFiles !== 'function') process.exit(2);`],
    { encoding: 'utf8' },
  );
  assert.equal(importOut.trim(), '');

  console.log('web-tests-preflight-gate self-test: 9/9 passed');
}

function main() {
  if (process.argv.includes('--self-test')) {
    runSelfTest();
    return;
  }
  const pkgPath = path.join(ROOT, 'artaquest-web', 'package.json');
  const preflightPath = path.join(ROOT, 'tools', 'preflight.sh');
  const srcDir = path.join(ROOT, 'artaquest-web', 'src');
  const pkgText = fs.readFileSync(pkgPath, 'utf8');
  const preflightText = fs.readFileSync(preflightPath, 'utf8');
  const diskTests = findDiskTestFiles(srcDir);
  const res = checkWebTestsPreflight(pkgText, preflightText, ALLOWED_UNWIRED, diskTests);

  if (res.error) {
    console.error(`FAIL ${res.error}`);
    process.exit(1);
  }
  if (!res.ok) {
    if (res.missing.length > 0) {
      console.error(
        `FAIL unwired artaquest-web test(s) in package.json scripts.test: ${res.missing.join(', ')}`,
      );
      console.error('Wire each file into tools/preflight.sh (via run_web_unit_test) so CI runs it.');
    }
    if (res.unlisted.length > 0) {
      console.error(
        `FAIL unlisted artaquest-web test file(s) on disk (in neither package.json scripts.test nor tools/preflight.sh): ${res.unlisted.join(', ')}`,
      );
      console.error(
        'Add each file to artaquest-web/package.json scripts.test and wire it into tools/preflight.sh (via run_web_unit_test).',
      );
    }
    process.exit(1);
  }
  const wiredCount = res.pkgTests.length - res.allowedSkipped.length;
  const suffix = res.allowedSkipped.length
    ? ` (${res.allowedSkipped.length} allowed: ${res.allowedSkipped.join(', ')})`
    : '';
  console.log(
    `web test drift guard: ${wiredCount}/${res.pkgTests.length} package.json tests wired in preflight, ${diskTests.length} on-disk test files checked${suffix}`,
  );
}

if (path.resolve(process.argv[1] || '') === fileURLToPath(import.meta.url)) {
  main();
}
