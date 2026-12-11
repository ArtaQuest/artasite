// Persistence of the single-use finish ticket ledger, and one HTTP replay across a restart.
import { spawn } from "node:child_process";
import { mkdtempSync, readFileSync, writeFileSync, readdirSync, rmSync, mkdirSync, statSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import http from "node:http";
import net from "node:net";
import { sealTicket } from "./ticket.mjs";
import { consumeRunOnce, loadConsumedRuns, persistConsumedRunsAtomic } from "./finish-job.mjs";

const here = path.dirname(fileURLToPath(import.meta.url));
const SECRET = "test-secret-".repeat(4);
let fails = 0;
const ok = (c, label) => { console.log(`${c ? "PASS" : "FAIL"}  ${label}`); if (!c) fails++; };
const now = () => Math.floor(Date.now() / 1000);

const dir = mkdtempSync(path.join(tmpdir(), "artacast-guard-"));
const state = path.join(dir, "consumed-runs.json");

try {
  const exp = now() + 600;
  const map = new Map();
  const first = consumeRunOnce("run-1", exp, map, state);
  ok(first.ok === true, "a fresh run id is consumed");
  const again = consumeRunOnce("run-1", exp, map, state);
  ok(again.ok === false && again.reason === "ticket_replayed", "the same run id is refused in-process");

  const loaded = loadConsumedRuns(state);
  ok(loaded.get("run-1") === exp, "the ledger reloads the same expiry after a restart");
  const replay = consumeRunOnce("run-1", exp + 10, loaded, state);
  ok(replay.ok === false && replay.reason === "ticket_replayed", "a reloaded ledger still refuses the run id");

  const second = consumeRunOnce("run-2", exp, loaded, state);
  ok(second.ok === true && loadConsumedRuns(state).size === 2, "a second run id is stored beside the first");

  const mode = statSync(state).mode & 0o777;
  ok(mode === 0o600, `the ledger is mode 600 (got ${mode.toString(8)})`);
  const parsed = JSON.parse(readFileSync(state, "utf8"));
  ok(parsed.version === 1 && parsed.runs["run-1"] === exp && parsed.runs["run-2"] === exp, "the ledger is one complete JSON object");
  ok(!readdirSync(dir).some((n) => n.includes(".tmp.")), "no temp file is left after the atomic rename");

  const stale = path.join(dir, "stale.json");
  const t = now();
  writeFileSync(stale, JSON.stringify({ version: 1, runs: { old: t - 120, fresh: t + 90 } }));
  const pruned = loadConsumedRuns(stale);
  ok(!pruned.has("old") && pruned.get("fresh") === t + 90, "entries past the TTL grace are dropped on load");

  const corrupt = path.join(dir, "corrupt.json");
  writeFileSync(corrupt, "{not json");
  const empty = loadConsumedRuns(corrupt);
  ok(empty.size === 0 && !statExists(corrupt), "a corrupt ledger is quarantined and startup continues");
  ok(readdirSync(dir).some((n) => n.startsWith("corrupt.json.corrupt.")), "the corrupt bytes are kept beside the ledger");

  const asDir = path.join(dir, "state-dir");
  mkdirSync(asDir);
  const doomed = new Map();
  const failed = consumeRunOnce("run-x", exp, doomed, asDir);
  ok(failed.ok === false && failed.reason === "state_persist_failed", "a failed atomic write is reported");
  ok(!doomed.has("run-x"), "a failed atomic write does not keep the run id (fail closed)");

  const early = consumeRunOnce("run-y", now() - 5, new Map(), path.join(dir, "unused.json"));
  ok(early.ok === false && early.reason === "invalid_ticket_window", "an already-expired ticket is not stored");
  const far = consumeRunOnce("run-z", now() + 7200, new Map(), path.join(dir, "unused.json"));
  ok(far.ok === false && far.reason === "invalid_ticket_window", "a ticket beyond the one-hour window is not stored");

  persistConsumedRunsAtomic(new Map([["kept", exp]]), path.join(dir, "manual.json"));
  ok(loadConsumedRuns(path.join(dir, "manual.json")).get("kept") === exp, "persistConsumedRunsAtomic round-trips");

  await httpReplay();
} finally {
  rmSync(dir, { recursive: true, force: true });
}

console.log(fails ? `\n✗ ${fails} FAILED` : "\n✓ guard persistence PASS");
process.exit(fails ? 1 : 0);

function statExists(p) {
  try { statSync(p); return true; } catch { return false; }
}

function freePort() {
  return new Promise((resolve, reject) => {
    const srv = net.createServer();
    srv.unref();
    srv.on("error", reject);
    srv.listen(0, "127.0.0.1", () => { const { port } = srv.address(); srv.close(() => resolve(port)); });
  });
}

function request(port, method, urlPath, { ticket, body } = {}) {
  return new Promise((resolve, reject) => {
    const req = http.request({
      host: "127.0.0.1", port, path: urlPath, method,
      headers: {
        ...(ticket ? { authorization: `Bearer ${ticket}` } : {}),
        ...(body ? { "content-type": "application/json" } : {}),
      },
    }, (res) => {
      const chunks = [];
      res.on("data", (c) => chunks.push(c));
      res.on("end", () => {
        const text = Buffer.concat(chunks).toString("utf8");
        let json = null;
        try { json = JSON.parse(text); } catch { /* not json */ }
        resolve({ status: res.statusCode, json, text });
      });
    });
    req.on("error", reject);
    if (body) req.write(body);
    req.end();
  });
}

async function waitHealthy(port) {
  const until = Date.now() + 10000;
  while (Date.now() < until) {
    try {
      const res = await request(port, "GET", "/healthz");
      if (res.status === 200) return true;
    } catch { /* not up */ }
    await new Promise((r) => setTimeout(r, 80));
  }
  return false;
}

function startRelay(port, finishDir, stateFile) {
  const child = spawn(process.execPath, [path.join(here, "server.mjs")], {
    env: {
      ...process.env,
      PORT: String(port),
      CAST_LIVE_RELAY_SECRET: SECRET,
      FINISH_DIR: finishDir,
      FINISH_STATE_FILE: stateFile,
      ASR_ENABLED: "0",
    },
    stdio: ["ignore", "pipe", "pipe"],
  });
  let log = "";
  child.stdout.on("data", (d) => { log += String(d); });
  child.stderr.on("data", (d) => { log += String(d); });
  child.log = () => log;
  return child;
}

async function httpReplay() {
  const finishDir = path.join(dir, "http-finish");
  const stateFile = path.join(dir, "http-consumed.json");
  mkdirSync(finishDir, { recursive: true });
  const exp = now() + 600;
  const ticket = sealTicket({ op: "finish_start", run: "run-http", s: "ep1", e: exp }, SECRET);
  const body = JSON.stringify({ slug: "ep1", raw_url: path.join(dir, "missing.wav"), context: { request_id: 1 } });

  const port = await freePort();
  let relay = startRelay(port, finishDir, stateFile);
  const up = await waitHealthy(port);
  ok(up, "finish route: the relay answers /healthz");
  if (!up) { console.log(relay.log().slice(-500)); relay.kill("SIGKILL"); return; }

  const bad = await request(port, "POST", "/finish", { body });
  ok(bad.status === 401 && bad.json?.error === "bad_ticket", "finish route: a missing ticket is 401");

  const started = await request(port, "POST", "/finish", { ticket, body });
  ok(started.status === 202 && started.json?.state === "running", `finish route: a finish_start ticket is accepted (${started.status} ${started.text})`);

  let done = null;
  for (let i = 0; i < 50; i++) {
    const st = await request(port, "GET", "/finish/ep1", { ticket });
    if (st.json && st.json.state && st.json.state !== "running") { done = st.json; break; }
    await new Promise((r) => setTimeout(r, 100));
  }
  ok(done && done.state === "error", `finish route: a missing raw file ends the job (${done?.state})`);

  const replay = await request(port, "POST", "/finish", { ticket, body });
  ok(replay.status === 403 && replay.json?.error === "ticket_replayed", `finish route: replaying the run id is 403 (${replay.status} ${replay.json?.error})`);

  relay.kill("SIGTERM");
  await new Promise((r) => relay.on("exit", r));

  const port2 = await freePort();
  relay = startRelay(port2, finishDir, stateFile);
  const up2 = await waitHealthy(port2);
  ok(up2, "finish route: the relay comes back after a restart");
  if (!up2) { console.log(relay.log().slice(-500)); relay.kill("SIGKILL"); return; }
  const after = await request(port2, "POST", "/finish", { ticket, body });
  ok(after.status === 403 && after.json?.error === "ticket_replayed", `finish route: the consumed run stays consumed across a restart (${after.status} ${after.json?.error})`);
  relay.kill("SIGTERM");
  await new Promise((r) => relay.on("exit", r));
}
