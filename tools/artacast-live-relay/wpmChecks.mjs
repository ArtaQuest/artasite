// ART-W1 acceptance tests + shared constants/vector parity checks (imported by test.mjs).
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { Writable } from "node:stream";
import { WpmTracker, WPM_CONSTANTS, meanZone, stdZone, normalizeWordTimestamps } from "./wpm.mjs";
import { fetchIngestUrl, handleAsrEvent, pushWpmSnapshot } from "./server.mjs";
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

  // ── test_wpm_target_std_18 ──
  {
    const tr = new WpmTracker();
    [22, 28, 22, 28, 23, 27].forEach((w, i) => tr.addWords(w, i * 10_000));
    const snap = tr.snapshot(60_000);
    ok(snap.mean === 150 && snap.std !== null && snap.std >= 17.6 && snap.std <= 18.0, `test_wpm_target_std_18 (got mean=${snap.mean}, std=${snap.std})`);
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
      meanZone(117) === "green"
        && meanZone(183) === "green"
        && meanZone(116) !== "green"
        && meanZone(184) !== "green"
        && stdZone(12) === "green"
        && stdZone(24) === "green"
        && stdZone(11) !== "green"
        && stdZone(25) !== "green",
      "test_wpm_zones: inclusive green edges 117/183 and 12/24",
    );
  }

  // ── word-level timestamps: normalization, cross-bin placement, and ASR pass-through ──
  {
    ok(normalizeWordTimestamps(undefined) === null, "normalizeWordTimestamps returns null for absent array");
    const cleaned = normalizeWordTimestamps([
      { word: " Hello ", start_s: 1.2345, end_s: 1.5 },
      { word: "", start_s: 1.6, end_s: 1.7 },
      { word: "inverted", start_s: 2.5, end_s: 2.1 },
      { word: "bad", start_s: Number.NaN, end_s: 3.0 },
    ]);
    ok(
      Array.isArray(cleaned)
        && cleaned.length === 2
        && cleaned[0].word === "Hello" && cleaned[0].start_s === 1.235 && cleaned[0].end_s === 1.5
        && cleaned[1].word === "inverted" && cleaned[1].start_s === 2.5 && cleaned[1].end_s === 2.5,
      "normalizeWordTimestamps trims, clamps, rounds, and drops invalid entries",
    );

    // Utterance spanning a 10 s bin boundary (18 s -> 24 s, arriving at nowMs=24_000):
    // 2 words fall in bin 1 [10s..20s) and 3 words fall in bin 2 [20s..30s).
    const tr = new WpmTracker();
    const words = [
      { word: "alpha", start_s: 18.0, end_s: 18.6 },
      { word: "beta", start_s: 19.0, end_s: 19.4 },
      { word: "gamma", start_s: 20.2, end_s: 20.8 },
      { word: "delta", start_s: 21.0, end_s: 21.6 },
      { word: "epsilon", start_s: 22.0, end_s: 22.8 },
    ];
    const msg = handleAsrEvent(
      { text: "alpha beta gamma delta epsilon", final: true, start_s: 18.0, end_s: 24.0, words },
      tr,
      24_000,
    );
    const snapAt30 = tr.snapshot(30_000);
    ok(
      msg !== null
        && msg.t === "transcript"
        && msg.text === "alpha beta gamma delta epsilon"
        && msg.final === true
        && msg.start_s === 18.0
        && msg.end_s === 24.0
        && Array.isArray(msg.words)
        && msg.words.length === 5
        && JSON.stringify(snapAt30.bins) === JSON.stringify([12, 18]),
      `handleAsrEvent places word-level timestamps across 10s bins (got bins=${JSON.stringify(snapAt30.bins)})`,
    );

    // Backward compatibility: legacy segment-only ASR event (no words field) still works and omits `words`.
    const trLegacy = new WpmTracker();
    const legacyMsg = handleAsrEvent(
      { text: "one two three four", final: true, start_s: 10.0, end_s: 14.0 },
      trLegacy,
      14_000,
    );
    ok(
      legacyMsg !== null
        && legacyMsg.text === "one two three four"
        && !Object.prototype.hasOwnProperty.call(legacyMsg, "words")
        && trLegacy.totalWords === 4,
      "handleAsrEvent preserves backward-compatible behavior when words is omitted",
    );

    // Interim event does not double-count words on finalization.
    const trInterim = new WpmTracker();
    handleAsrEvent(
      { text: "testing one", final: false, start_s: 0.0, end_s: 1.2, words: [{ word: "testing", start_s: 0.1, end_s: 0.5 }, { word: "one", start_s: 0.6, end_s: 1.0 }] },
      trInterim,
      1200,
    );
    const afterFinal = handleAsrEvent(
      { text: "testing one two", final: true, start_s: 0.0, end_s: 2.0, words: [{ word: "testing", start_s: 0.1, end_s: 0.5 }, { word: "one", start_s: 0.6, end_s: 1.0 }, { word: "two", start_s: 1.1, end_s: 1.6 }] },
      trInterim,
      2000,
    );
    ok(
      afterFinal !== null && trInterim.totalWords === 3 && trInterim.interimWords === 0,
      "handleAsrEvent clears interim word count when final word-timed segment arrives",
    );
  }

  // ── Python asr_worker.py unit tests ──
  {
    const py = spawnSync(process.env.PYTHON || "python3", ["-m", "unittest", "test_asr_worker.py"], {
      cwd: HERE,
      encoding: "utf8",
    });
    if (py.error && py.error.code === "ENOENT") {
      console.log("SKIP  asr_worker.py unit tests (python3 not installed)");
    } else {
      ok(py.status === 0, `asr_worker.py unit tests (exit=${py.status})`);
      if (py.status !== 0) {
        console.log((py.stderr || py.stdout || "").slice(-1200));
      }
    }
  }

  // ── test_relay_overlay_150_18 ──
  {
    const tr = new WpmTracker();
    [22, 28, 22, 28, 23, 27].forEach((w, i) => tr.addWords(w, i * 10_000));
    let bytes = 0;
    const sink = new Writable({
      write(chunk, _enc, cb) { bytes += chunk.length; cb(); },
    });
    const stop = startOverlayPump(sink, tr, () => 60_000);
    stop();
    ok(WPM_CONSTANTS.MEAN_TARGET === 150 && WPM_CONSTANTS.STD_TARGET === 18, "test_relay_overlay_150_18: overlay pump wired to WpmTracker 150/18");
    let hasCanvas = true;
    try {
      await import("@napi-rs/canvas");
    } catch {
      hasCanvas = false;
    }
    ok(
      hasCanvas ? bytes > 32 : bytes === 0,
      hasCanvas
        ? `test_relay_overlay_150_18: startOverlayPump wrote PNG frame (${bytes} bytes)`
        : "test_relay_overlay_150_18: startOverlayPump skipped PNG write (canvas not installed)",
    );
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
      snapshot: { mean: 150, std: 17.8, meanZone: "green", stdZone: "green", bins: [150, 150], ts: 60000 },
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
