import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { LivePaceMeter } from "./artacast-pace-meter.ts";

// node --test artacast-pace-meter.test.ts   (same runner as the artaquest-web "test" script)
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
});
