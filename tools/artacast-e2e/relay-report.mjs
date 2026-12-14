#!/usr/bin/env node
/**
 * Read-only live-check reporter for ArtaCast Relay (§9.2 alert path & §9.3 host badge / admin UI).
 *
 * Parses operator-saved wp-admin HTML (AQ Security -> ArtaCast Live, #relay section),
 * optional CastLive host_state JSON, and optional /healthz JSON into a timestamped report.
 *
 * Safety:
 * - Read-only by default (prints to stdout; only writes a file when --out is given).
 * - Never accepts or prints cookies, nonces, relay tickets, stream keys, or RTMPS URLs.
 * - Flags any non-unlisted broadcast privacy or active/upcoming booking window before destructive tests.
 */

import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const EXPECTED_BUTTONS = [
  { value: 'start', label: 'Start relay now' },
  { value: 'test', label: 'Run checks now' },
  { value: 'stop', label: 'Stop relay' },
  { value: 'tick', label: 'Evaluate schedule' },
];

const ENTITIES = {
  amp: '&',
  lt: '<',
  gt: '>',
  quot: '"',
  apos: "'",
  '#039': "'",
  '#39': "'",
  nbsp: ' ',
};

export function decodeHtml(str) {
  return String(str ?? '')
    .replace(/&([a-zA-Z]+|#\d+|#x[0-9a-fA-F]+);/g, (m, code) => {
      if (Object.prototype.hasOwnProperty.call(ENTITIES, code)) return ENTITIES[code];
      if (code.startsWith('#x') || code.startsWith('#X')) {
        const cp = parseInt(code.slice(2), 16);
        return Number.isInteger(cp) && cp >= 0 && cp <= 0x10ffff ? String.fromCodePoint(cp) : m;
      }
      if (code.startsWith('#')) {
        const cp = parseInt(code.slice(1), 10);
        return Number.isInteger(cp) && cp >= 0 && cp <= 0x10ffff ? String.fromCodePoint(cp) : m;
      }
      return m;
    });
}

export function stripTags(html) {
  return decodeHtml(String(html ?? '').replace(/<[^>]+>/g, ' '))
    .replace(/\s+/g, ' ')
    .trim();
}

/** Redact any accidental secrets, nonces, tickets, or RTMPS URLs from operator-captured text. */
export function redactSecrets(text) {
  return String(text ?? '')
    .replace(/rtmps?:\/\/[^\s"'<>]+/gi, '[REDACTED_RTMP_URL]')
    .replace(/(["']?\b(?:cookie|authorization)\b["']?\s*[:=]\s*["']?)([^\r\n"'<>]+)/gi, '$1[REDACTED]')
    .replace(/(["']?\b(?:_wpnonce|nonce|ticket|secret)\b["']?\s*[:=]\s*["']?)([^\s"'&<>,;}]+)/gi, '$1[REDACTED]')
    .replace(/(["']?\bCAST_(?:LIVE_RELAY|RELAY_AZ)_[A-Z0-9_]+\b["']?\s*[:=]\s*["']?)([^\s"'&<>,;}]+)/g, '$1[REDACTED]');
}

export function inferBadgeState(label, color) {
  const l = String(label ?? '');
  if (!l) return 'unmanaged';
  if (l.startsWith('Relay ready ✓')) return 'ready';
  if (l.startsWith('Relay not ready ✗')) return 'failed';
  if (l.startsWith('Relay starting') || l.startsWith('Relay checking again')) return 'checking';
  if (l.startsWith('Relay status unknown')) return 'unknown';
  if (l.startsWith('Relay off')) return 'off';
  const c = String(color ?? '').toLowerCase();
  if (c === '#067647') return 'ready';
  if (c === '#b42318') return 'failed';
  if (c === '#b54708') return 'checking';
  if (c === '#475467') return 'off';
  return 'unknown';
}

/**
 * Parse the #relay section emitted by AQ\CastRelay::render_admin().
 */
export function parseAdminHtml(html) {
  const raw = String(html ?? '');
  const anchorIdx = raw.indexOf('id="relay"');
  const section = anchorIdx >= 0 ? raw.slice(anchorIdx) : raw;

  if (/Off\s*[—-]\s*set\s*<code>CAST_RELAY_AZ_TENANT<\/code>/i.test(section)) {
    return {
      managed: false,
      badge: { state: 'unmanaged', label: '', color: '' },
      vm: { target: '', power: 'unmanaged', seen: '', azureErr: '' },
      lastDecision: '',
      windows: [],
      holdUntil: '',
      suppressUntil: '',
      checksMeta: '',
      checks: [],
      buttons: [],
      missingButtons: EXPECTED_BUTTONS.map((b) => b.value),
      events: [],
    };
  }

  // Badge paragraph: <p style="font-size:14px"><strong style="color:#...">LABEL</strong></p>
  const badgeMatch = section.match(/<strong[^>]*style=["'][^"']*color:\s*([^;"']+)[^"']*["'][^>]*>([\s\S]*?)<\/strong>/i);
  const badgeColor = badgeMatch ? redactSecrets(badgeMatch[1].trim()) : '';
  const badgeLabel = badgeMatch ? redactSecrets(stripTags(badgeMatch[2])) : '';
  const badgeState = inferBadgeState(badgeLabel, badgeColor);

  // Key-value rows from the status table
  const kv = new Map();
  const rowRe = /<tr>\s*<td>([\s\S]*?)<\/td>\s*<td>([\s\S]*?)<\/td>\s*<\/tr>/gi;
  let m;
  const checks = [];
  while ((m = rowRe.exec(section)) !== null) {
    const col1Html = m[1];
    const col2Html = m[2];
    const col1 = stripTags(col1Html);
    if (col1.startsWith('✅') || col1.startsWith('❌')) {
      checks.push({
        ok: col1.startsWith('✅'),
        name: redactSecrets(col1.replace(/^[✅❌]\s*/, '').trim()),
        detail: redactSecrets(stripTags(col2Html)),
      });
    } else if (!kv.has(col1)) {
      kv.set(col1, col2Html);
    }
  }

  // VM row: <code>rg / vm</code> — <strong>power</strong> (seen ...) [optional azure_err span]
  const vmHtml = kv.get('VM') ?? '';
  const targetMatch = vmHtml.match(/<code>([\s\S]*?)<\/code>/i);
  const powerMatch = vmHtml.match(/<strong>([\s\S]*?)<\/strong>/i);
  const seenMatch = vmHtml.match(/\(seen\s+([^)]+)\)/i);
  const errMatch = vmHtml.match(/<span[^>]*color:\s*#b42318[^>]*>([\s\S]*?)<\/span>/i);

  const windowsHtml = kv.get('On windows (next 48 h)') ?? '';
  const windowsText = stripTags(windowsHtml);
  const windows = !windowsText || /^none booked$/i.test(windowsText)
    ? []
    : windowsHtml
        .split(/<br\s*\/?>/i)
        .map((w) => redactSecrets(stripTags(w)))
        .filter(Boolean);

  const checksMetaMatch = section.match(/<p><strong>Checks<\/strong>\s*\(([^)]+)\)<\/p>/i);

  // Admin buttons (ignore hidden _wpnonce completely)
  const buttons = [];
  const btnRe = /<button[^>]*name=["']do["'][^>]*value=["']([^"']+)["'][^>]*>([\s\S]*?)<\/button>/gi;
  while ((m = btnRe.exec(section)) !== null) {
    buttons.push({ value: redactSecrets(m[1].trim()), label: redactSecrets(stripTags(m[2])) });
  }
  const missingButtons = EXPECTED_BUTTONS
    .filter((exp) => !buttons.some((b) => b.value === exp.value && b.label === exp.label))
    .map((exp) => exp.value);

  // Recent events list
  const events = [];
  const detailsMatch = section.match(/<details>\s*<summary>Recent events<\/summary>\s*<ul[^>]*>([\s\S]*?)<\/ul>\s*<\/details>/i);
  if (detailsMatch) {
    const liRe = /<li>([\s\S]*?)<\/li>/gi;
    while ((m = liRe.exec(detailsMatch[1])) !== null) {
      events.push(redactSecrets(stripTags(m[1])));
    }
  }

  return {
    managed: true,
    badge: { state: badgeState, label: badgeLabel, color: badgeColor },
    vm: {
      target: targetMatch ? redactSecrets(stripTags(targetMatch[1])) : '',
      power: powerMatch ? redactSecrets(stripTags(powerMatch[1])) : 'unknown',
      seen: seenMatch ? redactSecrets(stripTags(seenMatch[1])) : '',
      azureErr: errMatch ? redactSecrets(stripTags(errMatch[1])) : '',
    },
    lastDecision: redactSecrets(stripTags(kv.get('Last decision') ?? '')),
    windows,
    holdUntil: redactSecrets(stripTags(kv.get('Started by hand') ?? '')),
    suppressUntil: redactSecrets(stripTags(kv.get('Stopped by hand') ?? '')),
    checksMeta: checksMetaMatch ? redactSecrets(stripTags(checksMetaMatch[1])) : '',
    checks,
    buttons,
    missingButtons,
    events,
  };
}

/**
 * Parse CastLive::host_state JSON response (redacting any sensitive fields).
 */
export function parseHostState(rawJson) {
  const data = typeof rawJson === 'string' ? JSON.parse(rawJson) : rawJson;
  const rc = data?.relay_check ?? null;
  const live = data?.live ?? {};
  return {
    ok: Boolean(data?.ok),
    requestId: Number.isInteger(data?.request_id) ? data.request_id : null,
    connected: Boolean(data?.connected),
    relayReady: Boolean(data?.relay_ready),
    relayCheck: rc
      ? {
          state: redactSecrets(String(rc.state ?? 'unknown')),
          label: redactSecrets(String(rc.label ?? '')),
          at: Number(rc.at ?? 0),
        }
      : null,
    privacy: redactSecrets(String(live.privacy ?? '')),
    liveState: redactSecrets(String(live.state ?? live.yt_state ?? '')),
    ytNote: redactSecrets(String(live.yt_note ?? '')),
  };
}

/**
 * Parse and whitelist Relay /healthz JSON response to { ok, streams, max }, redacting any string values.
 */
export function parseHealthz(rawJson) {
  const data = typeof rawJson === 'string' ? JSON.parse(rawJson) : rawJson;
  const sanitizeVal = (v) => {
    if (typeof v === 'boolean' || typeof v === 'number') return v;
    if (typeof v === 'string') return redactSecrets(v);
    return null;
  };
  return {
    ok: sanitizeVal(data?.ok),
    streams: sanitizeVal(data?.streams),
    max: sanitizeVal(data?.max),
  };
}

/**
 * Evaluate cross-checks and safety invariants against the parsed state.
 */
export function evaluateSnapshot({ admin = null, host = null, healthz = null, expectState = '', preflight = false }) {
  const findings = [];
  let pass = true;

  if (admin) {
    const safeForTest = admin.managed && admin.vm.power === 'deallocated' && admin.windows.length === 0;
    const preflightStatus = safeForTest ? 'PASS' : preflight ? 'FAIL' : 'WARN';
    findings.push({
      check: 'preflight_safe_window',
      status: preflightStatus,
      detail: safeForTest
        ? 'VM is deallocated and no episodes are booked in the next 48 h.'
        : `power=${redactSecrets(admin.vm.power)}, booked_windows=${admin.windows.length} (verify no real episode is within T-35 before manual VM actions).`,
    });
    if (preflightStatus === 'FAIL') pass = false;

    const buttonsOk = admin.missingButtons.length === 0;
    findings.push({
      check: 'admin_buttons_present',
      status: buttonsOk ? 'PASS' : 'FAIL',
      detail: buttonsOk
        ? 'All 4 admin buttons present (Start relay now, Run checks now, Stop relay, Evaluate schedule).'
        : `Missing buttons: ${admin.missingButtons.join(', ')}.`,
    });
    if (!buttonsOk) pass = false;
  }

  if (host) {
    const privacy = host.privacy.toLowerCase();
    const isUnlisted = privacy === 'unlisted';
    const isPublic = privacy === 'public';
    findings.push({
      check: 'broadcast_privacy_not_public',
      status: isUnlisted ? 'PASS' : 'FAIL',
      detail: isUnlisted
        ? 'Broadcast privacy is "unlisted".'
        : isPublic
          ? 'Broadcast privacy is PUBLIC — forbidden for tests; switch to unlisted immediately.'
          : `Broadcast privacy is "${redactSecrets(host.privacy) || 'unset'}" — must be "unlisted" for tests.`,
    });
    if (!isUnlisted) pass = false;
  }

  if (admin && host) {
    if (!host.relayCheck) {
      findings.push({
        check: 'admin_vs_host_badge_match',
        status: 'FAIL',
        detail: 'Missing host relay_check payload — cannot verify badge parity with admin.',
      });
      pass = false;
    } else {
      const statesMatch = admin.badge.state === host.relayCheck.state;
      findings.push({
        check: 'admin_vs_host_badge_match',
        status: statesMatch ? 'PASS' : 'FAIL',
        detail: statesMatch
          ? `Admin badge and meeting-room relay_check agree on state "${admin.badge.state}".`
          : `Mismatch: admin="${admin.badge.state}" vs host="${host.relayCheck.state}".`,
      });
      if (!statesMatch) pass = false;
    }
  }

  if (healthz) {
    const hz = parseHealthz(healthz);
    const hzOk = hz.ok === true && Number(hz.streams) === 0 && Number(hz.max) === 1;
    findings.push({
      check: 'healthz_idle_ready',
      status: hzOk ? 'PASS' : 'WARN',
      detail: `ok=${redactSecrets(String(hz.ok))} streams=${redactSecrets(String(hz.streams))} max=${redactSecrets(String(hz.max))}`,
    });
  }

  if (expectState) {
    const actual = admin?.badge?.state ?? host?.relayCheck?.state ?? 'missing';
    const matched = actual === expectState;
    findings.push({
      check: 'expected_badge_state',
      status: matched ? 'PASS' : 'FAIL',
      detail: matched
        ? `Observed badge state "${actual}" matches expected "${expectState}".`
        : `Expected badge state "${expectState}", observed "${actual}".`,
    });
    if (!matched) pass = false;
  }

  return { pass, findings };
}

export function formatMarkdownReport({ timestamp, step = '', admin = null, host = null, healthz = null, evaluation }) {
  const lines = [];
  lines.push(`# ArtaCast Relay Live-Check Snapshot`);
  lines.push('');
  lines.push(`- **Timestamp (UTC):** ${timestamp}`);
  if (step) lines.push(`- **Runbook step:** ${redactSecrets(step)}`);
  lines.push(`- **Overall:** ${evaluation.pass ? 'PASS' : 'FAIL'}`);
  lines.push('');

  if (admin) {
    lines.push('## Admin Page (`aq-cast-live#relay`)');
    lines.push(`- **Managed:** ${admin.managed ? 'yes' : 'no'}`);
    lines.push(`- **Badge:** \`${redactSecrets(admin.badge.state)}\` (${redactSecrets(admin.badge.color) || 'n/a'}) — ${redactSecrets(admin.badge.label) || '(empty)'}`);
    lines.push(`- **VM:** \`${redactSecrets(admin.vm.target) || 'n/a'}\` · power=\`${redactSecrets(admin.vm.power)}\` · seen=${redactSecrets(admin.vm.seen) || '—'}${admin.vm.azureErr ? ` · error=${redactSecrets(admin.vm.azureErr)}` : ''}`);
    lines.push(`- **Last decision:** ${redactSecrets(admin.lastDecision) || '—'}`);
    lines.push(`- **On windows (next 48 h):** ${admin.windows.length ? admin.windows.map((w) => redactSecrets(w)).join('; ') : 'none booked'}`);
    if (admin.holdUntil) lines.push(`- **Started by hand:** ${redactSecrets(admin.holdUntil)}`);
    if (admin.suppressUntil) lines.push(`- **Stopped by hand:** ${redactSecrets(admin.suppressUntil)}`);
    if (admin.checks.length) {
      lines.push(`- **Checks** (${redactSecrets(admin.checksMeta) || 'latest'}):`);
      for (const c of admin.checks) {
        lines.push(`  - ${c.ok ? 'PASS' : 'FAIL'} ${redactSecrets(c.name)}: ${redactSecrets(c.detail)}`);
      }
    }
    if (admin.events.length) {
      lines.push(`- **Recent events (${admin.events.length}):**`);
      for (const ev of admin.events) {
        lines.push(`  - ${redactSecrets(ev)}`);
      }
    }
    lines.push('');
  }

  if (host) {
    lines.push('## Meeting Room Host State (`CastLive::host_state`)');
    lines.push(`- **Request ID:** ${host.requestId ?? '—'}`);
    lines.push(`- **Connected / Relay ready:** ${host.connected} / ${host.relayReady}`);
    lines.push(`- **Privacy:** \`${redactSecrets(host.privacy) || 'unset'}\``);
    if (host.liveState) lines.push(`- **Live / yt_state:** \`${redactSecrets(host.liveState)}\``);
    if (host.ytNote) lines.push(`- **yt_note:** ${redactSecrets(host.ytNote)}`);
    if (host.relayCheck) {
      lines.push(`- **Badge (` + '`relay_check`' + `):** \`${redactSecrets(host.relayCheck.state)}\` — ${redactSecrets(host.relayCheck.label)}`);
    }
    lines.push('');
  }

  if (healthz) {
    const hz = parseHealthz(healthz);
    lines.push('## Relay `/healthz`');
    lines.push(`- **ok:** ${redactSecrets(String(hz.ok))} · **streams:** ${redactSecrets(String(hz.streams))} · **max:** ${redactSecrets(String(hz.max))}`);
    lines.push('');
  }

  lines.push('## Verification Checks');
  for (const f of evaluation.findings) {
    lines.push(`- **[${f.status}]** \`${f.check}\`: ${redactSecrets(f.detail)}`);
  }
  lines.push('');

  return lines.join('\n');
}

function parseArgs(argv) {
  const opts = { adminHtml: '', hostJson: '', healthzJson: '', expectState: '', step: '', out: '', json: false, preflight: false };
  const nextVal = (flag, i) => {
    if (i + 1 >= argv.length) throw new Error(`Missing value for ${flag}`);
    return argv[i + 1];
  };
  for (let i = 0; i < argv.length; i++) {
    const a = argv[i];
    if (a === '--admin-html') opts.adminHtml = nextVal(a, i++);
    else if (a === '--host-json') opts.hostJson = nextVal(a, i++);
    else if (a === '--healthz-json') opts.healthzJson = nextVal(a, i++);
    else if (a === '--expect-state') opts.expectState = nextVal(a, i++);
    else if (a === '--step') opts.step = nextVal(a, i++);
    else if (a === '--out') opts.out = nextVal(a, i++);
    else if (a === '--preflight') opts.preflight = true;
    else if (a === '--json') opts.json = true;
    else if (a === '-h' || a === '--help') opts.help = true;
    else throw new Error(`Unknown argument: ${a}`);
  }
  return opts;
}

function readInput(filePath) {
  if (!filePath) return '';
  if (filePath === '-') return fs.readFileSync(0, 'utf8');
  return fs.readFileSync(filePath, 'utf8');
}

export function runCli(argv = process.argv.slice(2)) {
  const opts = parseArgs(argv);
  if (opts.help || (!opts.adminHtml && !opts.hostJson && !opts.healthzJson)) {
    const usage = [
      'Usage: node tools/artacast-e2e/relay-report.mjs [options]',
      '  --admin-html <file|->    Saved wp-admin AQ Security -> ArtaCast Live HTML',
      '  --host-json <file|->     Saved CastLive host_state JSON response',
      '  --healthz-json <file|->  Saved /healthz JSON response',
      '  --expect-state <state>   Assert badge state (ready|failed|checking|off|unknown|unmanaged)',
      '  --preflight              Fail if VM is not deallocated or any episode is booked',
      '  --step <label>           Runbook step label for the report header',
      '  --out <file>             Write report to file (read-only stdout if omitted)',
      '  --json                   Output structured JSON instead of Markdown',
    ].join('\n');
    return { code: opts.help ? 0 : 2, output: usage + '\n' };
  }

  const timestamp = new Date().toISOString();
  const admin = opts.adminHtml ? parseAdminHtml(readInput(opts.adminHtml)) : null;
  const host = opts.hostJson ? parseHostState(readInput(opts.hostJson)) : null;
  const healthz = opts.healthzJson ? parseHealthz(readInput(opts.healthzJson)) : null;
  const evaluation = evaluateSnapshot({ admin, host, healthz, expectState: opts.expectState, preflight: opts.preflight });

  const output = opts.json
    ? JSON.stringify({ timestamp, step: redactSecrets(opts.step), admin, host, healthz, evaluation }, null, 2) + '\n'
    : formatMarkdownReport({ timestamp, step: opts.step, admin, host, healthz, evaluation });

  if (opts.out) {
    fs.mkdirSync(path.dirname(path.resolve(opts.out)), { recursive: true });
    fs.writeFileSync(opts.out, output, 'utf8');
  }
  return { code: evaluation.pass ? 0 : 1, output };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const res = runCli();
    if (!process.argv.includes('--out')) process.stdout.write(res.output);
    process.exitCode = res.code;
  } catch (err) {
    process.stderr.write(`Error: ${err.message}\n`);
    process.exitCode = 2;
  }
}
