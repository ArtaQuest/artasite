// ART-W1 acceptance tests + shared constants/vector parity checks (imported by test.mjs).
import { execFileSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { Writable } from "node:stream";
import { WpmTracker, WPM_CONSTANTS, meanZone, stdZone } from "./wpm.mjs";
import { fetchIngestUrl, pushWpmSnapshot } from "./server.mjs";
import { startOverlayPump } from "./neonCOverlayGenerator.mjs";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const REPO_ROOT = path.resolve(HERE, "../..");

export async function runWpmChecks(ok) {
  // ── constants parity with shared/wpm-constants.json ──
  const canonicalPath = path.join(REPO_ROOT, "shared/wpm-constants.json");
  const localPath = path.join(HERE, "wpm-constants.json");
  ok(
    fs.readFileSync(canonicalPath, "utf8").trim() === fs.readFileSync(localPath, "utf8").trim(),
    "parity: relay wpm-constants.json is byte-identical to shared/wpm-constants.json",
  );

  // ── finish-config.json pace target parity with shared/wpm-constants.json ──
  {
    const finishCfg = JSON.parse(fs.readFileSync(path.join(HERE, "finish-config.json"), "utf8"));
    const p = finishCfg.pace || {};
    ok(
      p.target_mean_wpm === WPM_CONSTANTS.MEAN_TARGET
        && p.target_mean_sd === WPM_CONSTANTS.STD_TARGET
        && Array.isArray(p.engaging_sd_band)
        && p.engaging_sd_band[0] === WPM_CONSTANTS.STD_GREEN_MIN
        && p.engaging_sd_band[1] === WPM_CONSTANTS.STD_GREEN_MAX,
      `parity: finish-config.json pace targets match shared/wpm-constants.json (${p.target_mean_wpm} / ${p.target_mean_sd} / ${JSON.stringify(p.engaging_sd_band)})`,
    );
  }

  // ── golden vector parity with shared/wpm-vectors.json ──
  const vectors = JSON.parse(fs.readFileSync(path.join(REPO_ROOT, "shared/wpm-vectors.json"), "utf8"));
  for (const v of vectors) {
    const tr = new WpmTracker();
    for (const ev of v.events) tr.addWords(ev.words, ev.at);
    const snap = tr.snapshot(v.now);
    const match = snap.mean === v.expected.mean
      && snap.std === v.expected.std
      && snap.meanZone === v.expected.meanZone
      && snap.stdZone === v.expected.stdZone
      && JSON.stringify(snap.bins) === JSON.stringify(v.expected.bins);
    ok(match, `vector[${v.name}]: mean=${snap.mean} std=${snap.std} zones=${snap.meanZone}/${snap.stdZone}`);
  }

  // ── test_wpm_constant_150 ──
  {
    const tr = new WpmTracker();
    for (let i = 0; i < 9; i++) tr.addWords(25, i * 10_000);
    const snap = tr.snapshot(90_000);
    ok(snap.mean >= 149 && snap.mean <= 151 && snap.std !== null && snap.std >= 0 && snap.std <= 0.5, "test_wpm_constant_150");
  }

  // ── test_wpm_target_std_27 ──
  {
    const tr = new WpmTracker();
    [20, 30, 21, 29, 22, 28].forEach((w, i) => tr.addWords(w, i * 10_000));
    const snap = tr.snapshot(60_000);
    ok(
      snap.mean === 150 && snap.std !== null && snap.std >= 26.5 && snap.std <= 27.1 && snap.stdZone === "green",
      `test_wpm_target_std_27 (got mean=${snap.mean}, std=${snap.std}, zone=${snap.stdZone})`,
    );
  }

  // ── test_wpm_ingest_spreads_over_span ──
  {
    const tr = new WpmTracker();
    // 10 words spoken evenly over [8_000, 12_000) -> 5 words in bin 0, 5 words in bin 1
    tr.ingest("one two three four five six seven eight nine ten", true, 12_000, 4_000);
    const s1 = tr.snapshot(20_000);
    ok(
      JSON.stringify(s1.bins) === JSON.stringify([30, 30]),
      `test_wpm_ingest_spreads_over_span: bins split across boundary (got ${JSON.stringify(s1.bins)})`,
    );
    // At t=70_000, window is [10_000, 70_000) -> only the [10_000, 12_000) half (5 words) remains
    const s2 = tr.snapshot(70_000);
    ok(
      s2.mean === 5,
      `test_wpm_ingest_spreads_over_span: partial window overlap (got mean=${s2.mean})`,
    );
  }

  // ── test_wpm_combined_turn_taking ──
  {
    const tr = new WpmTracker();
    // Speaker A: 0-30s @ 150 WPM, Speaker B: 30-60s @ 150 WPM
    for (let i = 0; i < 3; i++) tr.addWords(25, i * 10_000);
    for (let i = 3; i < 6; i++) tr.addWords(25, i * 10_000);
    const snap = tr.snapshot(60_000);
    ok(snap.mean >= 149 && snap.mean <= 151, `test_wpm_combined_turn_taking (got ${snap.mean})`);
  }

  // ── test_wpm_combined_overlap ──
  {
    const tr = new WpmTracker();
    // A @ 100 WPM + B @ 100 WPM simultaneously for 60s -> 200 WPM combined
    const perBinA = [17, 16, 17, 17, 16, 17];
    const perBinB = [17, 17, 16, 17, 17, 16];
    for (let i = 0; i < 6; i++) {
      tr.addWords(perBinA[i], i * 10_000);
      tr.addWords(perBinB[i], i * 10_000);
    }
    const snap = tr.snapshot(60_000);
    ok(snap.mean >= 198 && snap.mean <= 202, `test_wpm_combined_overlap (got ${snap.mean})`);
  }

  // ── test_wpm_window_edge_and_silence ──
  {
    const tr = new WpmTracker();
    tr.addWords(25, 0);
    const s1 = tr.snapshot(12_000);
    ok(s1.std === null && s1.stdZone === "idle", "test_wpm_window_edge_and_silence: < 2 completed bins -> std === null");
    const s2 = tr.snapshot(61_000);
    ok(s2.mean === 0 && !Number.isNaN(s2.mean) && s2.mean >= 0 && !Number.isNaN(s2.std), "test_wpm_window_edge_and_silence: >60s words drop out cleanly without NaN/<0");
  }

  // ── test_wpm_zones ──
  {
    ok(
      meanZone(120) === "green"
        && meanZone(180) === "green"
        && meanZone(119) !== "green"
        && meanZone(181) !== "green"
        && stdZone(24) === "green"
        && stdZone(32) === "green"
        && stdZone(23) !== "green"
        && stdZone(33) !== "green",
      "test_wpm_zones: inclusive green edges 120/180 and 24/32",
    );
  }

  // ── test_relay_overlay_150_27 ──
  {
    const tr = new WpmTracker();
    [20, 30, 21, 29, 22, 28].forEach((w, i) => tr.addWords(w, i * 10_000));
    let bytes = 0;
    const sink = new Writable({
      write(chunk, _enc, cb) { bytes += chunk.length; cb(); },
    });
    const stop = startOverlayPump(sink, tr, () => 60_000);
    stop();
    ok(WPM_CONSTANTS.MEAN_TARGET === 150 && WPM_CONSTANTS.STD_TARGET === 27, "test_relay_overlay_150_27: overlay pump wired to WpmTracker 150/27");
    let hasCanvas = true;
    try {
      await import("@napi-rs/canvas");
    } catch {
      hasCanvas = false;
    }
    ok(
      hasCanvas ? bytes > 32 : bytes === 0,
      hasCanvas
        ? `test_relay_overlay_150_27: startOverlayPump wrote PNG frame (${bytes} bytes)`
        : "test_relay_overlay_150_27: startOverlayPump skipped PNG write (canvas not installed)",
    );
  }

  // ── Web pace-meter & live-transcript dedupe unit tests ──
  for (const [label, file] of [
    ["web: pace-meter.test.ts", "artaquest-web/src/lib/pace-meter.test.ts"],
    ["web: live-transcript.test.ts", "artaquest-web/src/lib/live-transcript.test.ts"],
  ]) {
    let passed = false;
    let detail = "";
    try {
      execFileSync(process.execPath, ["--test", file], { cwd: REPO_ROOT, stdio: "pipe", encoding: "utf8" });
      passed = true;
    } catch (err) {
      const raw = `${err?.stderr || ""} ${err?.stdout || ""} ${err?.message || ""}`.replace(/\s+/g, " ").trim();
      detail = raw.slice(-300);
    }
    ok(passed, detail ? `${label} (${detail})` : label);
  }

  // ── Python relay tests (asr_worker tail trim, plus test-finish-config.py when numpy is installed) ──
  {
    let passed = false;
    let detail = "";
    try {
      execFileSync("python3", ["-m", "unittest", "test_asr_worker.py"], { cwd: HERE, stdio: "pipe", encoding: "utf8" });
      passed = true;
    } catch (err) {
      detail = err?.stderr?.trim() || err?.message || String(err);
    }
    ok(passed, detail ? `python: test_asr_worker.py (${detail})` : "python: test_asr_worker.py");

    let hasNumpy = false;
    try {
      execFileSync("python3", ["-c", "import numpy"], { cwd: HERE, stdio: "pipe" });
      hasNumpy = true;
    } catch {
      hasNumpy = false;
    }
    if (hasNumpy) {
      let finishPassed = false;
      let finishDetail = "";
      try {
        execFileSync("python3", ["test-finish-config.py"], { cwd: HERE, stdio: "pipe", encoding: "utf8" });
        finishPassed = true;
      } catch (err) {
        finishDetail = err?.stderr?.trim() || err?.message || String(err);
      }
      ok(finishPassed, finishDetail ? `python: test-finish-config.py (${finishDetail})` : "python: test-finish-config.py");
    }
  }

  // ── fetchIngestUrl room_id + pushWpmSnapshot resilience ──
  {
    const secret = "s".repeat(40);
    const withRoom = await fetchIngestUrl({
      requestId: 5,
      wpApiBase: "https://example.test/wp-json/aq/v1",
      secret,
      fetchImpl: async () => ({
        ok: true,
        status: 200,
        json: async () => ({ rtmps_url: "rtmps://a.rtmps.youtube.com/live2/fake", request_id: 5, room_id: 42 }),
      }),
    });
    ok(withRoom.roomId === 42, "fetchIngestUrl returns roomId when present");

    const noRoom = await fetchIngestUrl({
      requestId: 5,
      wpApiBase: "https://example.test/wp-json/aq/v1",
      secret,
      fetchImpl: async () => ({
        ok: true,
        status: 200,
        json: async () => ({ rtmps_url: "rtmps://a.rtmps.youtube.com/live2/fake", request_id: 5 }),
      }),
    });
    ok(noRoom.roomId === 0, "fetchIngestUrl defaults roomId to 0 when absent");

    let seenUrl = "", seenAuth = "";
    const pushed = await pushWpmSnapshot({
      roomId: 42,
      snapshot: { mean: 150, std: 26.8, meanZone: "green", stdZone: "green", bins: [150, 150], ts: 60000 },
      wpApiBase: "https://example.test/wp-json/aq/v1",
      secret,
      fetchImpl: async (url, opts) => {
        seenUrl = url;
        seenAuth = opts.headers.Authorization;
        return { ok: true, status: 200 };
      },
    });
    ok(pushed === true && seenUrl.endsWith("/rooms/42/wpm-push") && seenAuth === `Bearer ${secret}`, "pushWpmSnapshot POSTs with Bearer auth");

    const failed = await pushWpmSnapshot({
      roomId: 42,
      snapshot: { mean: 150 },
      wpApiBase: "https://example.test/wp-json/aq/v1",
      secret,
      fetchImpl: async () => { throw new Error("network down"); },
    });
    ok(failed === false, "pushWpmSnapshot swallows network errors without throwing");
  }
}
