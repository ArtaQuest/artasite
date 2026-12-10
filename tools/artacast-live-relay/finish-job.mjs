// tools/artacast-live-relay/finish-job.mjs
// CPU-only post-production job runner for the ArtaCast relay VM.
// Persists consumed single-use run tickets via atomic JSON write (temp + fsync + rename)
// so replay protection survives relay process/container restarts.

import { spawn } from "node:child_process";
import crypto from "node:crypto";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { openTicket } from "./ticket.mjs";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const FINISH_ROOT = process.env.FINISH_DIR || "/var/lib/artacast-relay/finish";
const STATE_FILE = process.env.FINISH_STATE_FILE || path.join(FINISH_ROOT, "consumed-runs.json");
const FINISH_CONFIG = process.env.ARTACAST_FINISH_CONFIG || path.join(HERE, "finish-config.json");
const SCRIPT_PATH = path.join(HERE, "artacast-finish.py");
const PYTHON = process.env.PYTHON || "python3";
const MAX_TICKET_TTL_S = 3660;
const EXPIRY_GRACE_S = 60;

const jobs = new Map(); // slug -> { state, code, started, done, outDir, logTail, proc }
const consumedRuns = loadConsumedRuns(STATE_FILE); // run_id -> exp_unix_s

function nowSec() {
  return Math.floor(Date.now() / 1000);
}

function pruneExpired(map, now = nowSec()) {
  for (const [runId, exp] of map.entries()) {
    if (!Number.isFinite(exp) || exp <= now - EXPIRY_GRACE_S) {
      map.delete(runId);
    }
  }
}

export function loadConsumedRuns(stateFile = STATE_FILE) {
  const map = new Map();
  if (!fs.existsSync(stateFile)) return map;
  try {
    const raw = fs.readFileSync(stateFile, "utf8");
    const parsed = JSON.parse(raw);
    const entries = parsed && typeof parsed.runs === "object" && parsed.runs !== null ? Object.entries(parsed.runs) : [];
    const now = nowSec();
    for (const [runId, exp] of entries) {
      const expNum = Number(exp);
      if (runId && Number.isFinite(expNum) && expNum > now - EXPIRY_GRACE_S) {
        map.set(String(runId), expNum);
      }
    }
  } catch (err) {
    // Preserve corrupt state for forensics without crashing startup.
    try {
      fs.renameSync(stateFile, `${stateFile}.corrupt.${Date.now()}`);
    } catch {}
    console.error("[finish-job] failed to load consumed-runs state:", err?.message || err);
  }
  return map;
}

export function persistConsumedRunsAtomic(map = consumedRuns, stateFile = STATE_FILE) {
  pruneExpired(map);
  const dir = path.dirname(stateFile);
  fs.mkdirSync(dir, { recursive: true });
  const payload = JSON.stringify({ version: 1, updated: nowSec(), runs: Object.fromEntries(map.entries()) }, null, 1) + "\n";
  const tmpPath = `${stateFile}.tmp.${process.pid}.${crypto.randomBytes(6).toString("hex")}`;
  let fd = null;
  try {
    fd = fs.openSync(tmpPath, "wx", 0o600);
    fs.writeSync(fd, payload, 0, "utf8");
    fs.fsyncSync(fd);
    fs.closeSync(fd);
    fd = null;
    fs.renameSync(tmpPath, stateFile);
    // Best-effort directory fsync so the rename is durable across power loss.
    try {
      const dfd = fs.openSync(dir, "r");
      try {
        fs.fsyncSync(dfd);
      } finally {
        fs.closeSync(dfd);
      }
    } catch {}
  } catch (err) {
    if (fd !== null) {
      try { fs.closeSync(fd); } catch {}
    }
    try { fs.unlinkSync(tmpPath); } catch {}
    throw err;
  }
}

export function consumeRunOnce(runId, expSec, map = consumedRuns, stateFile = STATE_FILE) {
  const key = String(runId || "").trim();
  const exp = Number(expSec);
  const now = nowSec();
  if (!key || !Number.isFinite(exp) || exp <= now || exp > now + MAX_TICKET_TTL_S) {
    return { ok: false, reason: "invalid_ticket_window" };
  }
  pruneExpired(map, now);
  if (map.has(key)) {
    return { ok: false, reason: "ticket_replayed" };
  }
  map.set(key, exp);
  try {
    persistConsumedRunsAtomic(map, stateFile);
    return { ok: true };
  } catch (err) {
    // Fail closed if persistence fails so replay protection is never silently downgraded.
    map.delete(key);
    console.error("[finish-job] atomic state persist failed:", err?.message || err);
    return { ok: false, reason: "state_persist_failed" };
  }
}

export function hasActiveFinish() {
  for (const j of jobs.values()) {
    if (j.state === "running") return true;
  }
  return false;
}

/** Stop in-flight finish children when the relay itself is shutting down. */
export function stopFinishJobs() {
  for (const j of jobs.values()) {
    if (!j.proc) continue;
    try { j.proc.kill("SIGTERM"); } catch { /* gone */ }
  }
}

function authTicket(req, secret) {
  const hdr = String(req.headers.authorization || "");
  const tok = hdr.startsWith("Bearer ") ? hdr.slice(7).trim() : new URL(req.url, "http://x").searchParams.get("t") || "";
  const p = openTicket(tok, secret);
  if (!p || !Number.isFinite(Number(p.e)) || nowSec() > Number(p.e)) return null;
  return p;
}

function listOutputFiles(slug, outDir) {
  if (!fs.existsSync(outDir)) return [];
  return fs
    .readdirSync(outDir)
    .filter((n) => !n.startsWith("_") && fs.statSync(path.join(outDir, n)).isFile())
    .sort()
    .map((name) => ({
      name,
      bytes: fs.statSync(path.join(outDir, name)).size,
      path: `/finish/${slug}/file/${encodeURIComponent(name)}`,
    }));
}

export async function handleFinishRequest(req, res, { secret, activeStreams }) {
  const url = new URL(req.url, "http://x");
  const p = authTicket(req, secret);
  if (!p) {
    res.writeHead(401, { "Content-Type": "application/json" });
    res.end(JSON.stringify({ ok: false, error: "bad_ticket" }));
    return;
  }

  // POST /finish — start a CPU-only audio-first finish job
  if (req.method === "POST" && url.pathname === "/finish") {
    if (p.op !== "finish_start") {
      res.writeHead(403, { "Content-Type": "application/json" });
      res.end(JSON.stringify({ ok: false, error: "wrong_op" }));
      return;
    }
    if (activeStreams() > 0 || hasActiveFinish()) {
      res.writeHead(409, { "Content-Type": "application/json" });
      res.end(JSON.stringify({ ok: false, error: "busy", message: "Relay is busy streaming or finishing another episode." }));
      return;
    }

    const chunks = [];
    for await (const c of req) chunks.push(c);
    let body = {};
    try {
      body = JSON.parse(Buffer.concat(chunks).toString("utf8") || "{}");
    } catch {
      res.writeHead(400, { "Content-Type": "application/json" });
      res.end(JSON.stringify({ ok: false, error: "bad_json" }));
      return;
    }

    const slug = String(body.slug || "").replace(/[^A-Za-z0-9_-]/g, "");
    if (!slug || !body.raw_url || (p.s && String(p.s) !== slug)) {
      res.writeHead(400, { "Content-Type": "application/json" });
      res.end(JSON.stringify({ ok: false, error: "bad_request" }));
      return;
    }

    const claim = consumeRunOnce(p.run, p.e);
    if (!claim.ok) {
      const status = claim.reason === "state_persist_failed" ? 500 : 403;
      res.writeHead(status, { "Content-Type": "application/json" });
      res.end(JSON.stringify({ ok: false, error: claim.reason }));
      return;
    }

    const outDir = path.join(FINISH_ROOT, slug);
    fs.rmSync(outDir, { recursive: true, force: true });
    fs.mkdirSync(outDir, { recursive: true });
    const ctxPath = path.join(outDir, "_context.json");
    fs.writeFileSync(ctxPath, JSON.stringify(body.context || {}, null, 1), { mode: 0o600 });

    const args = [
      SCRIPT_PATH,
      "--raw", String(body.raw_url),
      "--out-dir", outDir,
      "--out-base", String(body.out_base || slug),
      "--config", FINISH_CONFIG,
      "--context", ctxPath,
    ];
    if (body.thumb_url) args.push("--thumb-url", String(body.thumb_url));
    if (body.yt_upload_url) args.push("--yt-upload-url", String(body.yt_upload_url));
    if (body.yt_upload_mime) args.push("--yt-upload-mime", String(body.yt_upload_mime));
    if (body.no_trim) args.push("--no-trim");
    if (body.no_clips) args.push("--no-clips");
    if (body.audio_only_clips) args.push("--audio-only-clips");

    const job = { state: "running", code: null, started: Date.now(), done: 0, outDir, logTail: "", proc: null };
    const proc = spawn(PYTHON, args, { env: process.env, stdio: ["ignore", "pipe", "pipe"] });
    job.proc = proc;
    const onData = (b) => {
      job.logTail = (job.logTail + b.toString("utf8")).slice(-32768);
    };
    proc.stdout.on("data", onData);
    proc.stderr.on("data", onData);
    proc.on("close", (code) => {
      job.code = code;
      job.done = Date.now();
      job.state = code === 0 ? "complete" : "error";
      job.proc = null;
      fs.rmSync(ctxPath, { force: true });
      try {
        fs.writeFileSync(path.join(outDir, "_log.txt"), job.logTail, { mode: 0o600 });
      } catch {}
    });
    jobs.set(slug, job);

    res.writeHead(202, { "Content-Type": "application/json" });
    res.end(JSON.stringify({ ok: true, slug, state: "running" }));
    return;
  }

  // GET /finish/:slug — poll status, files & log (survives relay restart for completed outputs)
  const mStatus = url.pathname.match(/^\/finish\/([A-Za-z0-9_-]+)$/);
  if (req.method === "GET" && mStatus) {
    const slug = mStatus[1];
    if (p.s && String(p.s) !== slug) {
      res.writeHead(403, { "Content-Type": "application/json" });
      res.end(JSON.stringify({ ok: false, error: "slug_mismatch" }));
      return;
    }
    const job = jobs.get(slug);
    if (job) {
      res.writeHead(200, { "Content-Type": "application/json" });
      res.end(JSON.stringify({
        ok: true,
        state: job.state,
        code: job.code,
        files: listOutputFiles(slug, job.outDir),
        log: job.logTail,
      }));
      return;
    }
    const diskDir = path.join(FINISH_ROOT, slug);
    const files = listOutputFiles(slug, diskDir);
    if (files.some((f) => f.name.endsWith("-report.json"))) {
      let log = "";
      try {
        log = fs.readFileSync(path.join(diskDir, "_log.txt"), "utf8");
      } catch {}
      res.writeHead(200, { "Content-Type": "application/json" });
      res.end(JSON.stringify({ ok: true, state: "complete", code: 0, files, log }));
      return;
    }
    res.writeHead(404, { "Content-Type": "application/json" });
    res.end(JSON.stringify({ ok: false, error: "not_found" }));
    return;
  }

  // GET /finish/:slug/file/:name — byte-range streaming download
  const mFile = url.pathname.match(/^\/finish\/([A-Za-z0-9_-]+)\/file\/([^/]+)$/);
  if (req.method === "GET" && mFile) {
    const slug = mFile[1];
    if (p.s && String(p.s) !== slug) {
      res.writeHead(403);
      res.end();
      return;
    }
    const name = path.basename(decodeURIComponent(mFile[2]));
    const fpath = path.join(FINISH_ROOT, slug, name);
    if (name.startsWith("_") || !fs.existsSync(fpath)) {
      res.writeHead(404);
      res.end();
      return;
    }
    const total = fs.statSync(fpath).size;
    const rng = req.headers.range;
    if (rng && /^bytes=\d+-\d*$/.test(rng)) {
      const [sStr, eStr] = rng.replace("bytes=", "").split("-");
      const start = Math.min(total - 1, Number(sStr));
      const end = eStr ? Math.min(total - 1, Number(eStr)) : total - 1;
      res.writeHead(206, {
        "Content-Range": `bytes ${start}-${end}/${total}`,
        "Accept-Ranges": "bytes",
        "Content-Length": String(end - start + 1),
      });
      fs.createReadStream(fpath, { start, end }).pipe(res);
      return;
    }
    res.writeHead(200, { "Content-Length": String(total), "Accept-Ranges": "bytes" });
    fs.createReadStream(fpath).pipe(res);
    return;
  }

  res.writeHead(404);
  res.end();
}
