import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  AccelAlertTracker,
  LivePaceMeter,
  PACE_TARGETS,
  RelayClockAligner,
  countSpokenWords,
} from "./pace-meter.ts";

// node --test src/lib/pace-meter.test.ts   (same runner as the artaquest-web "test" script)
describe("LivePaceMeter", () => {
  it("constant 150 WPM reads 150 and has zero acceleration", () => {
    const m = new LivePaceMeter();
    for (let i = 0; i < 3000; i += 1) m.push(0.2 + 0.4 * i);
    for (let now = 1; now <= 300; now += 1) {
      const r = m.tick(now);
      if (now >= 10) assert.equal(r.speedWpm, 150);
      if (now >= 30) assert.equal(r.feltSpeedWpm, 150);
      if (now >= 40) assert.equal(r.feltAccelWpmPerS, 0);
    }
  });

  it("warm-up: speed from 10 s, accel from 20 s, felt speed from 30 s, felt accel from 40 s", () => {
    const m = new LivePaceMeter();
    const first = { speed: 0, accel: 0, felt: 0, feltAccel: 0 };
    for (let now = 1; now <= 60; now += 1) {
      const r = m.tick(now);
      if (!first.speed && r.speedWpm !== null) first.speed = now;
      if (!first.accel && r.accelWpmPerS !== null) first.accel = now;
      if (!first.felt && r.feltSpeedWpm !== null) first.felt = now;
      if (!first.feltAccel && r.feltAccelWpmPerS !== null) first.feltAccel = now;
    }
    assert.deepEqual(first, { speed: 10, accel: 20, felt: 30, feltAccel: 40 });
  });

  it("window is [now-10, now): a word at now-10 counts, a word at now does not", () => {
    const m = new LivePaceMeter();
    m.push(5);
    assert.equal(m.tick(14).speedWpm, 6);
    assert.equal(m.tick(15).speedWpm, 6);
    assert.equal(m.tick(16).speedWpm, 0);
  });

  it("an interim is replaced by the next interim and cleared by its final", () => {
    const m = new LivePaceMeter();
    m.pushPhrase(10, 0, 10);
    m.setInterim(5, 10, 15);
    m.setInterim(3, 10, 15);
    assert.equal(m.tick(15).speedWpm, 48);
    m.pushPhrase(12, 10, 15);
    assert.equal(m.tick(16).speedWpm, 96); // 4 words of the first phrase + 12 of the final, interim gone
  });

  it("ramp: felt acceleration equals the ramp slope", () => {
    const m = new LivePaceMeter();
    for (let j = 0; j < 24000; j += 1) m.pushPhrase((2 + 0.002 * (j + 0.5) * 0.05) * 0.05, j * 0.05, (j + 1) * 0.05);
    let last = m.tick(1);
    for (let now = 2; now <= 600; now += 1) last = m.tick(now);
    assert.ok(Math.abs((last.feltAccelWpmPerS as number) - 0.12) < 1e-9);
  });

  it("displayDelayS reports the window ending at now - delay", () => {
    const m = new LivePaceMeter({ displayDelayS: 3 });
    m.push(8);
    assert.equal(m.tick(20).speedWpm, 6);
    assert.equal(m.tick(21).at, 18);
  });

  it("interims keep a 14 s utterance visible on the 30 s needle instead of reading low", () => {
    const withInterim = new LivePaceMeter({ displayDelayS: 2 });
    const finalsOnly = new LivePaceMeter({ displayDelayS: 2 });

    // Steady 150 WPM (2.5 words/s) for 0..30 s as finalized 5 s phrases
    for (let s = 0; s < 30; s += 5) {
      withInterim.pushPhrase(12.5, s, s + 5);
      finalsOnly.pushPhrase(12.5, s, s + 5);
    }

    // Ongoing 10 s utterance from 30..40 s: not yet final at t=40 s
    withInterim.setInterim(25, 30, 40);

    // At tick 42 (evaluation time at = 40 s, window [10, 40)):
    // withInterim sees all 75 words -> 150 WPM; finalsOnly misses the last 10 s -> 100 WPM
    const rWith = withInterim.tick(42);
    const rWithout = finalsOnly.tick(42);
    assert.equal(rWith.feltSpeedWpm, 150);
    assert.equal(rWithout.feltSpeedWpm, 100);

    // Clearing a stale interim removes its contribution cleanly
    withInterim.clearInterim();
    const rCleared = withInterim.tick(43);
    assert.ok((rCleared.feltSpeedWpm as number) < 100);
  });
});

describe("TEDx fixture replays", () => {
  type FixtureOp = ["push", number] | ["phrase", number, number, number] | ["interim", number, number, number];
  type FixtureScript = {
    name: string;
    delay: number;
    seconds: number;
    pre: FixtureOp[];
    per_second: Record<string, FixtureOp[]>;
  };

  function replayFixture(filename: string, includeInterims: boolean) {
    const url = new URL(`../../../docs/pacing/tedx/fixtures/${filename}`, import.meta.url);
    const script = JSON.parse(readFileSync(url, "utf8")) as FixtureScript;
    const meter = new LivePaceMeter({ displayDelayS: script.delay });
    const apply = (op: FixtureOp) => {
      if (op[0] === "push") meter.push(op[1]);
      else if (op[0] === "phrase") meter.pushPhrase(op[1], op[2], op[3]);
      else if (includeInterims) meter.setInterim(op[1], op[2], op[3]);
    };
    for (const op of script.pre) apply(op);
    const readings = [];
    for (let sec = 1; sec <= script.seconds; sec += 1) {
      for (const op of script.per_second[String(sec)] ?? []) apply(op);
      readings.push(meter.tick(sec));
    }
    return { script, readings };
  }

  for (const filename of ["case1.json", "case2.json"] as const) {
    it(`replays ${filename} with warm-up bounds and higher active pace than finals-only`, () => {
      const withInterims = replayFixture(filename, true);
      const finalsOnly = replayFixture(filename, false);

      assert.equal(withInterims.readings.length, withInterims.script.seconds);

      let sumWith = 0;
      let sumFinals = 0;
      let count = 0;

      for (const r of withInterims.readings) {
        if (r.at < 30) {
          assert.equal(r.feltSpeedWpm, null, `${filename} at=${r.at} should still warm up speed`);
        } else {
          assert.ok(
            r.feltSpeedWpm !== null && Number.isFinite(r.feltSpeedWpm) && r.feltSpeedWpm >= 0,
            `${filename} at=${r.at} should have finite non-negative feltSpeedWpm`,
          );
          sumWith += r.feltSpeedWpm;
          count += 1;
        }
        if (r.at < 40) {
          assert.equal(r.feltAccelWpmPerS, null, `${filename} at=${r.at} should still warm up accel`);
        } else {
          assert.ok(
            r.feltAccelWpmPerS !== null && Number.isFinite(r.feltAccelWpmPerS),
            `${filename} at=${r.at} should have finite feltAccelWpmPerS`,
          );
        }
      }

      for (const r of finalsOnly.readings) {
        if (r.at >= 30 && r.feltSpeedWpm !== null) sumFinals += r.feltSpeedWpm;
      }

      const meanWith = sumWith / count;
      const meanFinals = sumFinals / count;
      assert.ok(meanWith >= 100 && meanWith <= 220, `${filename} mean speed ${meanWith.toFixed(1)} out of TEDx range`);
      assert.ok(
        meanWith > meanFinals,
        `${filename}: interims (${meanWith.toFixed(1)} WPM) should read higher than finals-only (${meanFinals.toFixed(1)} WPM)`,
      );
    });
  }
});

describe("countSpokenWords", () => {
  it("counts whitespace-separated tokens containing at least one letter or digit", () => {
    assert.equal(countSpokenWords(""), 0);
    assert.equal(countSpokenWords("   ... — !?  "), 0);
    assert.equal(countSpokenWords("Hello, world! 2026 — let's go-ahead."), 5);
    assert.equal(countSpokenWords("سلام دنیا 123"), 3);
  });
});

describe("RelayClockAligner", () => {
  it("locks offset on first final and maps relay stream seconds onto call clock", () => {
    const aligner = new RelayClockAligner({ finalLatencyS: 1.0, interimLatencyS: 0.6 });

    // Call has been running for 120 s when the relay starts; first final covers relay [0.0, 4.0]
    // and arrives at call clock 125.0 s -> offset = 125.0 - 4.0 - 1.0 = 120.0 s.
    const first = aligner.align(0.0, 4.0, 125.0, true);
    assert.equal(aligner.isLocked, true);
    assert.equal(aligner.offsetS, 120.0);
    assert.equal(first.startS, 120.0);
    assert.equal(first.endS, 124.0);
    assert.equal(first.startMs, 120_000);
    assert.equal(first.endMs, 124_000);

    // Later relay utterance [4.5, 9.5] keeps exact 5.0 s span on the call clock even if delivery jitters
    const second = aligner.align(4.5, 9.5, 131.4, true);
    assert.equal(second.startS, 124.5);
    assert.equal(second.endS, 129.5);
  });

  it("uses a provisional offset for early interims, then locks on the first final", () => {
    const aligner = new RelayClockAligner({ finalLatencyS: 1.0, interimLatencyS: 0.6 });

    const interim = aligner.align(0.0, 2.0, 62.6, false);
    assert.equal(aligner.isLocked, false);
    assert.ok(Math.abs((aligner.offsetS as number) - 60.0) < 1e-9);
    assert.ok(Math.abs(interim.startS - 60.0) < 1e-9);
    assert.ok(Math.abs(interim.endS - 62.0) < 1e-9);

    const final = aligner.align(0.0, 4.0, 65.2, true);
    assert.equal(aligner.isLocked, true);
    assert.ok(Math.abs((aligner.offsetS as number) - 60.2) < 1e-9);
    assert.ok(Math.abs(final.endS - 64.2) < 1e-9);
  });

  it("re-anchors when the relay stream clock restarts backward", () => {
    const aligner = new RelayClockAligner();
    aligner.align(20.0, 25.0, 126.0, true);
    assert.equal(aligner.offsetS, 100.0);

    // Relay reconnects and restarts at stream second 0..3 arriving at call second 204.0
    const afterReconnect = aligner.align(0.0, 3.0, 204.0, true);
    assert.equal(aligner.offsetS, 200.0);
    assert.equal(afterReconnect.startS, 200.0);
    assert.equal(afterReconnect.endS, 203.0);
  });
});

describe("AccelAlertTracker", () => {
  it("stays calm < 1, amber 1..2.5, and alerts > 2.5 only when held >= 3 s in one direction", () => {
    assert.equal(PACE_TARGETS.accelCalmMax, 1.0);
    assert.equal(PACE_TARGETS.accelAlertMin, 2.5);
    assert.equal(PACE_TARGETS.accelAlertHoldS, 3);

    const tracker = new AccelAlertTracker();
    assert.equal(tracker.update(null).state, "warmup");
    assert.equal(tracker.update(0.9).state, "calm");
    assert.equal(tracker.update(-0.99).state, "calm");
    assert.equal(tracker.update(1.0).state, "amber");
    assert.equal(tracker.update(2.5).state, "amber");

    // Held > 2.5 for 1 s, 2 s -> amber; 3 s -> alert
    assert.deepEqual(tracker.update(2.8), { state: "amber", direction: "up", holdS: 1, feltAccelWpmPerS: 2.8 });
    assert.deepEqual(tracker.update(3.1), { state: "amber", direction: "up", holdS: 2, feltAccelWpmPerS: 3.1 });
    assert.deepEqual(tracker.update(2.6), { state: "alert", direction: "up", holdS: 3, feltAccelWpmPerS: 2.6 });

    // Sign flip resets the hold counter
    assert.deepEqual(tracker.update(-3.0), { state: "amber", direction: "down", holdS: 1, feltAccelWpmPerS: -3.0 });
    assert.deepEqual(tracker.update(-3.2), { state: "amber", direction: "down", holdS: 2, feltAccelWpmPerS: -3.2 });
    assert.deepEqual(tracker.update(-2.9), { state: "alert", direction: "down", holdS: 3, feltAccelWpmPerS: -2.9 });

    // Dropping back to calm resets immediately
    assert.equal(tracker.update(0.2).state, "calm");
    assert.equal(tracker.update(3.0).state, "amber");
  });
});
