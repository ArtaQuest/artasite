#!/usr/bin/env node
import { mkdirSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { loadConfig, missing } from "./config";
import { Daemon } from "./daemon";
import { GeminiEngine } from "./gemini";
import { GitHub } from "./github";
import { Pacer } from "./pacer";
import { WpClient } from "./wp";

/**
 *   node dist/src/main.js run     the daemon (systemd / launchd runs this)
 *   node dist/src/main.js check   settings (names only), site reachability, Gemini key pool & model; sends no prompt
 */
const cfg = loadConfig();
const log = (s: string) => console.log(`${new Date().toISOString()} ${s}`);
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function run() {
  const gaps = missing(cfg);
  if (gaps.length) log(`warning — missing settings: ${gaps.join(", ")} (mentions will wait until they are set)`);
  mkdirSync(cfg.stateDir, { recursive: true });
  const engine = new GeminiEngine(cfg, log);
  const pacer = new Pacer({ minGapSec: cfg.minGapSec, perHour: cfg.perHour, perDay: cfg.perDay }, join(cfg.stateDir, "pacer.json"));
  const daemon = new Daemon(
    { cfg, wp: new WpClient(cfg), engine, gh: cfg.githubToken ? new GitHub(cfg.githubToken, cfg.githubRepo) : null, log },
    pacer,
    Date.now,
    join(cfg.stateDir, "dry-run.json"),
  );
  let stop = false;
  // Say which signal stopped us: launchd/systemd restart the daemon after any exit (KeepAlive), so an
  // unexplained "stopped … up" pair in the log is otherwise impossible to attribute.
  const quit = (sig: string) => () => { if (!stop) log(`stopping on ${sig} (parent pid ${process.ppid})`); stop = true; };
  process.on("SIGTERM", quit("SIGTERM"));
  process.on("SIGINT", quit("SIGINT"));
  process.on("SIGHUP", quit("SIGHUP"));
  log(
    `Arta brain up — ${cfg.wpBase}; Gemini model=${cfg.geminiModel}, keys=${cfg.geminiKeys.length}; ` +
    `pace ≥${cfg.minGapSec}s apart, ≤${cfg.perHour}/h, ≤${cfg.perDay}/day${cfg.dryRun ? " (DRY RUN)" : ""}`,
  );
  while (!stop) {
    const ms = await daemon.tick().catch((e) => { log(`tick error: ${(e as Error).message}`); return 30_000; });
    writeFileSync(join(cfg.stateDir, "beat"), String(Math.floor(Date.now() / 1000)));
    for (let t = 0; t < ms && !stop; t += 1000) await sleep(Math.min(1000, ms - t));
  }
  await engine.close();
  log("Arta brain stopped");
}

async function check() {
  const gaps = missing(cfg);
  console.log(gaps.length ? `✗ missing settings: ${gaps.join(", ")}` : "✓ settings present");
  const pacer = new Pacer({ minGapSec: cfg.minGapSec, perHour: cfg.perHour, perDay: cfg.perDay }, join(cfg.stateDir, "pacer.json"));
  const u = pacer.usage(Date.now());
  console.log(`  pace: ${u.lastHour}/${cfg.perHour} this hour, ${u.lastDay}/${cfg.perDay} today${pacer.pausedUntil > Date.now() ? `; paused until ${new Date(pacer.pausedUntil).toISOString()} (${pacer.reason})` : ""}`);
  try {
    const r = await new WpClient(cfg).pending(1, 0);
    console.log(`✓ site reachable with the token; ${r.items.length ? "work is waiting" : "queue empty"}`);
  } catch (e) { console.log(`✗ site: ${(e as Error).message}`); }
  const engine = new GeminiEngine(cfg, (s) => console.log(`  ${s}`));
  const c = await engine.check();
  console.log(c.ok ? `✓ Gemini API: ${c.reason}` : `✗ Gemini API: ${c.reason}`);
  await engine.close();
  process.exitCode = gaps.length || !c.ok ? 1 : 0;
}

const mode = process.argv[2] || "run";
const modes: Record<string, () => Promise<void>> = { run, check };
if (!modes[mode]) { console.log("usage: main.js run|check"); process.exit(2); }
modes[mode]().catch((e) => { console.error(e); process.exit(1); });
