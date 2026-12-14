import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

import {
  decodeHtml,
  redactSecrets,
  parseAdminHtml,
  parseHostState,
  parseHealthz,
  evaluateSnapshot,
  runCli,
} from './relay-report.mjs';

const BUTTONS_HTML = `
  <button name="do" value="start">Start relay now</button>
  <button name="do" value="test">Run checks now</button>
  <button name="do" value="stop">Stop relay</button>
  <button name="do" value="tick">Evaluate schedule</button>
`;

function makeAdminHtml({
  power = 'deallocated',
  windowsHtml = 'none booked',
  badgeColor = '#475467',
  badgeLabel = 'Relay off — it starts by itself 35 minutes before the booked time',
  target = 'rg-artacast-relay / artacast-relay',
  seen = '1 min ago',
  checksMeta = 'all 4 passed',
} = {}) {
  return `
    <div id="relay">
      <p style="font-size:14px"><strong style="color:${badgeColor}">${badgeLabel}</strong></p>
      <table>
        <tr><td>VM</td><td><code>${target}</code> — <strong>${power}</strong> (seen ${seen})</td></tr>
        <tr><td>On windows (next 48 h)</td><td>${windowsHtml}</td></tr>
      </table>
      <p><strong>Checks</strong> (${checksMeta})</p>
      ${BUTTONS_HTML}
    </div>
  `;
}

test('MUST 7: redactSecrets redacts JSON nonces/tickets, Bearer tokens, multi-pair cookies, and numbered env vars', () => {
  const input = [
    '{"_wpnonce":"fake-wpnonce-111", "nonce": "fake-nonce-222", "ticket": "fake-ticket-333"}',
    'Authorization: Bearer fake-bearer-token-444',
    '{"authorization": "Bearer fake-json-bearer-555", "ok": true}',
    'Cookie: fake_a=111; fake_b=222; fake_c=333',
    '{"cookie": "fake_sess=aaa; fake_tok=bbb", "ok": true}',
    'CAST_RELAY_AZ_CLIENT_SECRET2=fake-az-secret-666',
    'Secret (wss handshake with a signed ticket): the relay opened our ticket',
  ].join('\n');

  const out = redactSecrets(input);

  for (const leaked of [
    'fake-wpnonce-111',
    'fake-nonce-222',
    'fake-ticket-333',
    'fake-bearer-token-444',
    'fake-json-bearer-555',
    'fake_a=111',
    'fake_b=222',
    'fake_c=333',
    'fake_sess=aaa',
    'fake_tok=bbb',
    'fake-az-secret-666',
  ]) {
    assert.equal(out.includes(leaked), false, `expected ${leaked} to be redacted in:\n${out}`);
  }

  assert.match(out, /"ok": true/);
  assert.match(out, /Secret \(wss handshake with a signed ticket\): the relay opened our ticket/);
});

test('MUST 7: parseHealthz and CLI --healthz-json whitelist {ok,streams,max} and redact strings', () => {
  const raw = JSON.stringify({
    ok: true,
    streams: 0,
    max: 1,
    secret: 'fake-extra-secret',
    rtmp_url: 'rtmps://example.invalid/live/fake-stream-key',
    cookie: 'fake_a=1; fake_b=2',
  });

  const parsed = parseHealthz(raw);
  assert.deepEqual(parsed, { ok: true, streams: 0, max: 1 });

  const withStringLeak = parseHealthz({
    ok: 'Authorization: Bearer fake-tok-777',
    streams: 'nonce=fake-nonce-888',
    max: 1,
    extra: 'fake-extra-999',
  });
  assert.deepEqual(Object.keys(withStringLeak).sort(), ['max', 'ok', 'streams']);
  assert.equal(JSON.stringify(withStringLeak).includes('fake-tok-777'), false);
  assert.equal(JSON.stringify(withStringLeak).includes('fake-nonce-888'), false);
  assert.equal(JSON.stringify(withStringLeak).includes('fake-extra-999'), false);

  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'relay-report-test-'));
  try {
    const hzPath = path.join(tmp, 'healthz.json');
    fs.writeFileSync(hzPath, raw, 'utf8');

    const jsonRes = runCli(['--healthz-json', hzPath, '--json']);
    assert.equal(jsonRes.code, 0);
    assert.equal(jsonRes.output.includes('fake-extra-secret'), false);
    assert.equal(jsonRes.output.includes('fake-stream-key'), false);
    assert.equal(jsonRes.output.includes('fake_b=2'), false);
    const payload = JSON.parse(jsonRes.output);
    assert.deepEqual(payload.healthz, { ok: true, streams: 0, max: 1 });

    const mdRes = runCli(['--healthz-json', hzPath]);
    assert.equal(mdRes.code, 0);
    assert.equal(mdRes.output.includes('fake-extra-secret'), false);
  } finally {
    fs.rmSync(tmp, { recursive: true, force: true });
  }
});

test('MUST 7: parseAdminHtml and parseHostState redact vm, checksMeta, privacy, and liveState fields', () => {
  const admin = parseAdminHtml(makeAdminHtml({
    target: 'rg / vm secret=fake-target-sec',
    power: 'deallocated nonce=fake-power-nonce',
    seen: '1m Cookie: fake_x=1; fake_y=2',
    checksMeta: 'Authorization: Bearer fake-meta-tok',
  }));
  const serializedAdmin = JSON.stringify(admin);
  for (const leaked of ['fake-target-sec', 'fake-power-nonce', 'fake_x=1', 'fake_y=2', 'fake-meta-tok']) {
    assert.equal(serializedAdmin.includes(leaked), false, `leaked ${leaked}`);
  }

  const host = parseHostState({
    ok: true,
    request_id: 42,
    connected: true,
    relay_ready: true,
    relay_check: { state: 'off', label: 'Relay off', at: 1700000000 },
    live: {
      privacy: 'unlisted ticket=fake-priv-tok',
      yt_state: 'ready rtmps://example.invalid/live/fake-key',
    },
  });
  assert.equal(host.privacy.includes('fake-priv-tok'), false);
  assert.equal(host.liveState.includes('fake-key'), false);
});

test('MUST 8: --preflight fails when VM is not deallocated or windows are booked', () => {
  const bookedAdmin = parseAdminHtml(makeAdminHtml({
    power: 'deallocated',
    windowsHtml: '2026-12-14 18:00–19:00 UTC (#99)',
  }));

  const nonPreflight = evaluateSnapshot({ admin: bookedAdmin, expectState: 'off', preflight: false });
  assert.equal(nonPreflight.pass, true);
  assert.equal(nonPreflight.findings.find((f) => f.check === 'preflight_safe_window')?.status, 'WARN');

  const strictPreflight = evaluateSnapshot({ admin: bookedAdmin, expectState: 'off', preflight: true });
  assert.equal(strictPreflight.pass, false);
  assert.equal(strictPreflight.findings.find((f) => f.check === 'preflight_safe_window')?.status, 'FAIL');

  const runningAdmin = parseAdminHtml(makeAdminHtml({ power: 'running' }));
  const runningPreflight = evaluateSnapshot({ admin: runningAdmin, preflight: true });
  assert.equal(runningPreflight.pass, false);
  assert.equal(runningPreflight.findings.find((f) => f.check === 'preflight_safe_window')?.status, 'FAIL');

  const cleanAdmin = parseAdminHtml(makeAdminHtml({ power: 'deallocated', windowsHtml: 'none booked' }));
  const cleanPreflight = evaluateSnapshot({ admin: cleanAdmin, expectState: 'off', preflight: true });
  assert.equal(cleanPreflight.pass, true);
  assert.equal(cleanPreflight.findings.find((f) => f.check === 'preflight_safe_window')?.status, 'PASS');

  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'relay-report-preflight-'));
  try {
    const htmlPath = path.join(tmp, 'booked.html');
    fs.writeFileSync(htmlPath, makeAdminHtml({ windowsHtml: '2026-12-14 18:00–19:00 UTC (#99)' }), 'utf8');
    const cliRes = runCli(['--admin-html', htmlPath, '--expect-state', 'off', '--preflight']);
    assert.equal(cliRes.code, 1);
    assert.match(cliRes.output, /\[FAIL\]\*\* `preflight_safe_window`/);
  } finally {
    fs.rmSync(tmp, { recursive: true, force: true });
  }
});

test('MUST 8: broadcast_privacy_not_public requires unlisted and rejects unset or public', () => {
  const base = { ok: true, request_id: 1, connected: true, relay_ready: true, relay_check: { state: 'off', label: 'Relay off', at: 1 } };

  const unlisted = evaluateSnapshot({ host: parseHostState({ ...base, live: { privacy: 'unlisted' } }) });
  assert.equal(unlisted.pass, true);
  assert.equal(unlisted.findings.find((f) => f.check === 'broadcast_privacy_not_public')?.status, 'PASS');

  const unset = evaluateSnapshot({ host: parseHostState({ ...base, live: {} }) });
  assert.equal(unset.pass, false);
  assert.equal(unset.findings.find((f) => f.check === 'broadcast_privacy_not_public')?.status, 'FAIL');

  const pub = evaluateSnapshot({ host: parseHostState({ ...base, live: { privacy: 'public' } }) });
  assert.equal(pub.pass, false);
  assert.equal(pub.findings.find((f) => f.check === 'broadcast_privacy_not_public')?.status, 'FAIL');
});

test('MUST 8: admin_vs_host_badge_match fails when host.relayCheck is null', () => {
  const admin = parseAdminHtml(makeAdminHtml());
  const host = parseHostState({
    ok: true,
    request_id: 7,
    connected: true,
    relay_ready: true,
    relay_check: null,
    live: { privacy: 'unlisted' },
  });

  const res = evaluateSnapshot({ admin, host, expectState: 'off' });
  assert.equal(res.pass, false);
  assert.equal(res.findings.find((f) => f.check === 'admin_vs_host_badge_match')?.status, 'FAIL');
});

test('SHOULD 2 & 3: decodeHtml guards invalid code points and parseArgs rejects missing flag values', () => {
  assert.equal(decodeHtml('bad &#99999999; and &#x110000; ok &#x2713;'), 'bad &#99999999; and &#x110000; ok ✓');
  assert.throws(() => runCli(['--admin-html']), /Missing value for --admin-html/);
  assert.throws(() => runCli(['--expect-state']), /Missing value for --expect-state/);
});
