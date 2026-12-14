import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

import {
  parseAdminHtml,
  parseHostState,
  evaluateSnapshot,
  formatMarkdownReport,
  redactSecrets,
} from './relay-report.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const CLI = path.join(__dirname, 'relay-report.mjs');

function makeAdminHtml({
  badgeColor = '#067647',
  badgeLabel = 'Relay ready ✓ — checked just now',
  power = 'running',
  seen = 'Mon 14 Dec 16:40',
  azureErr = '',
  plan = 'wait — healthy (Mon 14 Dec 16:40)',
  windowsHtml = 'none booked',
  hold = '',
  suppress = '',
  checks = [
    ['✅', 'Health (/healthz 200, streams 0, max 1)', 'HTTP 200 · streams 0 · max 1'],
    ['✅', 'TLS certificate', 'verified · valid until 2027-03-01 (77 days)'],
    ['✅', 'Secret (wss handshake with a signed ticket)', 'the relay opened our ticket and refused its test ingest, as it should'],
    ['✅', 'Encode self-test (1080p30 → local RTMP)', '240/240 frames · encoded 8s of video in 4.1s · BT.709 limited'],
  ],
  checksMeta = 'Mon 14 Dec 16:40, pass',
  events = ['Mon 14 Dec 16:40 — Checks (by hand): pass — all 4 passed'],
  nonce = 'fake-nonce-should-never-appear-9999',
} = {}) {
  const errSpan = azureErr ? ` <span style="color:#b42318">${azureErr}</span>` : '';
  const holdRow = hold ? `<tr><td>Started by hand</td><td>${hold}</td></tr>` : '';
  const supRow = suppress ? `<tr><td>Stopped by hand</td><td>${suppress}</td></tr>` : '';
  const checksHtml = checks.length
    ? `<p><strong>Checks</strong> (${checksMeta})</p><table class="widefat striped"><tbody>` +
      checks.map(([ic, n, d]) => `<tr><td>${ic} ${n}</td><td>${d}</td></tr>`).join('') +
      `</tbody></table>`
    : '';
  const eventsHtml = events.length
    ? `<details><summary>Recent events</summary><ul style="margin-left:1em">` +
      events.map((e) => `<li>${e}</li>`).join('') +
      `</ul></details>`
    : '';

  return `<h3 id="relay">Relay VM schedule (Azure)</h3>
<p style="font-size:14px"><strong style="color:${badgeColor}">${badgeLabel}</strong></p>
<table class="widefat striped" style="max-width:880px"><tbody>
<tr><td>VM</td><td><code>rg-artacast-relay / artacast-relay</code> — <strong>${power}</strong> (seen ${seen})${errSpan}</td></tr>
<tr><td>Last decision</td><td>${plan}</td></tr>
<tr><td>On windows (next 48 h)</td><td>${windowsHtml}</td></tr>
${holdRow}${supRow}
</tbody></table>
${checksHtml}
<form method="post" action="https://artaquest.com/wp-admin/admin-post.php"><input type="hidden" name="action" value="aq_cast_relay"><input type="hidden" name="_wpnonce" value="${nonce}">
<button class="button button-primary" name="do" value="start">Start relay now</button>
<button class="button" name="do" value="test">Run checks now</button>
<button class="button" name="do" value="stop" onclick="return confirm('Deallocate the relay VM now?')">Stop relay</button>
<button class="button" name="do" value="tick">Evaluate schedule</button></form>
${eventsHtml}`;
}

test('parseAdminHtml parses ready state, checks, buttons, and events', () => {
  const parsed = parseAdminHtml(makeAdminHtml({ hold: 'kept up until Mon 14 Dec 18:40' }));
  assert.equal(parsed.managed, true);
  assert.equal(parsed.badge.state, 'ready');
  assert.equal(parsed.badge.color, '#067647');
  assert.equal(parsed.vm.target, 'rg-artacast-relay / artacast-relay');
  assert.equal(parsed.vm.power, 'running');
  assert.equal(parsed.windows.length, 0);
  assert.equal(parsed.holdUntil, 'kept up until Mon 14 Dec 18:40');
  assert.equal(parsed.checks.length, 4);
  assert.equal(parsed.checks.every((c) => c.ok), true);
  assert.deepEqual(parsed.missingButtons, []);
  assert.equal(parsed.events.length, 1);
});

test('parseAdminHtml recognizes failed, checking, off, unknown, and unmanaged states', () => {
  const failed = parseAdminHtml(makeAdminHtml({
    badgeColor: '#b42318',
    badgeLabel: 'Relay not ready ✗ — Health (/healthz 200, streams 0, max 1): HTTP 502',
    checks: [['❌', 'Health (/healthz 200, streams 0, max 1)', 'HTTP 502']],
    checksMeta: 'Mon 14 Dec 16:45, fail',
  }));
  assert.equal(failed.badge.state, 'failed');
  assert.equal(failed.checks[0].ok, false);

  const starting = parseAdminHtml(makeAdminHtml({
    badgeColor: '#b54708',
    badgeLabel: 'Relay starting — checks run before the show',
    power: 'starting',
    checks: [],
  }));
  assert.equal(starting.badge.state, 'checking');

  const off = parseAdminHtml(makeAdminHtml({
    badgeColor: '#475467',
    badgeLabel: 'Relay off — it starts by itself 35 minutes before the booked time',
    power: 'deallocated',
    checks: [],
  }));
  assert.equal(off.badge.state, 'off');

  const unknown = parseAdminHtml(makeAdminHtml({
    badgeColor: '#b54708',
    badgeLabel: 'Relay status unknown — Azure has not confirmed the VM since 20 min ago; the schedule keeps trying',
    power: 'unknown',
    azureErr: 'HTTP 503',
    checks: [],
  }));
  assert.equal(unknown.badge.state, 'unknown');
  assert.equal(unknown.vm.azureErr, 'HTTP 503');

  const unmanaged = parseAdminHtml(
    '<h3 id="relay">Relay VM schedule (Azure)</h3><p>Off — set <code>CAST_RELAY_AZ_TENANT</code> in the Vault.</p>'
  );
  assert.equal(unmanaged.managed, false);
  assert.equal(unmanaged.badge.state, 'unmanaged');
});

test('evaluateSnapshot checks preflight window safety, badge parity, and unlisted privacy', () => {
  const adminOff = parseAdminHtml(makeAdminHtml({
    badgeColor: '#475467',
    badgeLabel: 'Relay off — it starts by itself 35 minutes before the booked time',
    power: 'deallocated',
    windowsHtml: 'none booked',
    checks: [],
  }));
  const hostOff = parseHostState({
    ok: true,
    request_id: 42,
    connected: true,
    relay_ready: true,
    relay_check: { state: 'off', label: 'Relay off — it starts by itself 35 minutes before the booked time', at: 1700000000 },
    live: { privacy: 'unlisted', yt_state: 'ready', yt_note: 'broadcast created' },
  });
  const okEval = evaluateSnapshot({ admin: adminOff, host: hostOff, expectState: 'off' });
  assert.equal(okEval.pass, true);
  assert.equal(okEval.findings.find((f) => f.check === 'preflight_safe_window').status, 'PASS');
  assert.equal(okEval.findings.find((f) => f.check === 'admin_vs_host_badge_match').status, 'PASS');
  assert.equal(okEval.findings.find((f) => f.check === 'broadcast_privacy_not_public').status, 'PASS');

  // Public broadcast must FAIL
  const hostPublic = parseHostState({
    ok: true,
    request_id: 42,
    relay_check: { state: 'off', label: 'Relay off', at: 0 },
    live: { privacy: 'public' },
  });
  const pubEval = evaluateSnapshot({ admin: adminOff, host: hostPublic });
  assert.equal(pubEval.pass, false);
  assert.equal(pubEval.findings.find((f) => f.check === 'broadcast_privacy_not_public').status, 'FAIL');

  // Badge mismatch must FAIL
  const hostReady = parseHostState({
    ok: true,
    request_id: 42,
    relay_check: { state: 'ready', label: 'Relay ready ✓ — checked just now', at: 0 },
    live: { privacy: 'unlisted' },
  });
  const mismatchEval = evaluateSnapshot({ admin: adminOff, host: hostReady });
  assert.equal(mismatchEval.pass, false);
  assert.equal(mismatchEval.findings.find((f) => f.check === 'admin_vs_host_badge_match').status, 'FAIL');
});

test('redactSecrets strips nonces, RTMPS URLs, tickets, and env secrets from reports', () => {
  const nonceVal = 'super-secret-wpnonce-12345';
  const html = makeAdminHtml({
    nonce: nonceVal,
    events: [
      'Mon 14 Dec 16:40 — probe rtmps://a.rtmp.youtube.com/live2/abcd-efgh-1234 ticket=tok999',
    ],
  });
  const admin = parseAdminHtml(html);
  const evaluation = evaluateSnapshot({ admin });
  const md = formatMarkdownReport({ timestamp: '2026-12-14T13:45:00.000Z', step: 'Step 5', admin, evaluation });

  assert.equal(md.includes(nonceVal), false);
  assert.equal(md.includes('abcd-efgh-1234'), false);
  assert.equal(md.includes('tok999'), false);
  assert.equal(md.includes('[REDACTED_RTMP_URL]'), true);
  assert.equal(redactSecrets('CAST_LIVE_RELAY_SECRET=abc123'), 'CAST_LIVE_RELAY_SECRET=[REDACTED]');
});

test('CLI runs read-only to stdout, honors --expect-state exit code, and writes --out when requested', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'artacast-relay-report-'));
  const htmlPath = path.join(dir, 'admin.html');
  const hostPath = path.join(dir, 'host.json');
  const outPath = path.join(dir, 'report.md');
  fs.writeFileSync(htmlPath, makeAdminHtml(), 'utf8');
  fs.writeFileSync(
    hostPath,
    JSON.stringify({
      ok: true,
      request_id: 99,
      connected: true,
      relay_ready: true,
      relay_check: { state: 'ready', label: 'Relay ready ✓ — checked just now', at: 1700000000 },
      live: { privacy: 'unlisted', yt_state: 'ready' },
    }),
    'utf8'
  );

  // Read-only stdout mode (pass)
  const stdout = execFileSync(
    process.execPath,
    [CLI, '--admin-html', htmlPath, '--host-json', hostPath, '--expect-state', 'ready', '--step', '§9.3 Ready'],
    { encoding: 'utf8' }
  );
  assert.match(stdout, /Overall:\*\* PASS/);
  assert.match(stdout, /Relay ready ✓/);
  assert.equal(fs.existsSync(outPath), false);

  // --out mode
  execFileSync(
    process.execPath,
    [CLI, '--admin-html', htmlPath, '--host-json', hostPath, '--expect-state', 'ready', '--out', outPath],
    { encoding: 'utf8' }
  );
  assert.equal(fs.existsSync(outPath), true);
  assert.match(fs.readFileSync(outPath, 'utf8'), /# ArtaCast Relay Live-Check Snapshot/);

  // Expected state mismatch -> exit 1
  assert.throws(
    () => execFileSync(process.execPath, [CLI, '--admin-html', htmlPath, '--expect-state', 'failed'], { stdio: 'pipe' }),
    (err) => err.status === 1
  );

  fs.rmSync(dir, { recursive: true, force: true });
});
