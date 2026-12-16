import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { startFrameClock, type FrameClockWorkerLike } from "./frame-clock.ts";

interface MockWorker extends FrameClockWorkerLike {
  posted: unknown[];
  terminated: boolean;
}

function makeMockWorker(): MockWorker {
  return {
    onmessage: null,
    onerror: null,
    posted: [],
    terminated: false,
    postMessage(msg: unknown) {
      this.posted.push(msg);
    },
    terminate() {
      this.terminated = true;
    },
  };
}

function makeFakeTimers() {
  let nextId = 1;
  const timeouts = new Map<number, { fn: () => void; ms: number }>();
  const intervals = new Map<number, { fn: () => void; ms: number }>();
  return {
    timeouts,
    intervals,
    setTimeoutFn: (fn: () => void, ms: number) => {
      const id = nextId++;
      timeouts.set(id, { fn, ms });
      return id;
    },
    clearTimeoutFn: (id: number) => {
      timeouts.delete(id);
    },
    setIntervalFn: (fn: () => void, ms: number) => {
      const id = nextId++;
      intervals.set(id, { fn, ms });
      return id;
    },
    clearIntervalFn: (id: number) => {
      intervals.delete(id);
    },
  };
}

describe("startFrameClock", () => {
  it("revokes the Blob URL only after the first worker tick, not synchronously", () => {
    const worker = makeMockWorker();
    const timers = makeFakeTimers();
    const revoked: string[] = [];
    let ticks = 0;

    const stop = startFrameClock(30, () => { ticks += 1; }, {
      createWorker: () => worker,
      createObjectURL: () => "blob:frame-clock-1",
      revokeObjectURL: (u) => revoked.push(u),
      ...timers,
    });

    // Not revoked synchronously before the worker loads.
    assert.deepEqual(revoked, []);
    assert.equal(timers.timeouts.size, 1);

    // First tick revokes the Blob URL and clears the startup watchdog.
    worker.onmessage?.({ data: 0 });
    assert.equal(ticks, 1);
    assert.deepEqual(revoked, ["blob:frame-clock-1"]);
    assert.equal(timers.timeouts.size, 0);

    // Subsequent ticks do not double-revoke.
    worker.onmessage?.({ data: 0 });
    assert.equal(ticks, 2);
    assert.deepEqual(revoked, ["blob:frame-clock-1"]);

    stop();
    assert.equal(worker.terminated, true);
    assert.deepEqual(worker.posted, ["stop"]);
  });

  it("terminates worker and seamlessly switches to setInterval on worker.onerror", () => {
    const worker = makeMockWorker();
    const timers = makeFakeTimers();
    const revoked: string[] = [];
    let ticks = 0;

    const stop = startFrameClock(30, () => { ticks += 1; }, {
      createWorker: () => worker,
      createObjectURL: () => "blob:frame-clock-2",
      revokeObjectURL: (u) => revoked.push(u),
      ...timers,
    });

    worker.onerror?.(new Event("error"));
    assert.equal(worker.terminated, true);
    assert.deepEqual(revoked, ["blob:frame-clock-2"]);
    assert.equal(timers.timeouts.size, 0);
    assert.equal(timers.intervals.size, 1);

    const [fallback] = Array.from(timers.intervals.values());
    assert.equal(fallback.ms, 33);
    fallback.fn();
    fallback.fn();
    assert.equal(ticks, 2);

    stop();
    assert.equal(timers.intervals.size, 0);
  });

  it("switches to setInterval via startup watchdog when a Blob worker never emits a tick", () => {
    const worker = makeMockWorker();
    const timers = makeFakeTimers();
    const revoked: string[] = [];
    let ticks = 0;

    const stop = startFrameClock(30, () => { ticks += 1; }, {
      createWorker: () => worker,
      createObjectURL: () => "blob:frame-clock-3",
      revokeObjectURL: (u) => revoked.push(u),
      ...timers,
    });

    assert.equal(timers.timeouts.size, 1);
    const [watchdog] = Array.from(timers.timeouts.values());
    assert.equal(watchdog.ms, 500);
    watchdog.fn();

    assert.equal(worker.terminated, true);
    assert.deepEqual(revoked, ["blob:frame-clock-3"]);
    assert.equal(timers.intervals.size, 1);

    const [fallback] = Array.from(timers.intervals.values());
    fallback.fn();
    assert.equal(ticks, 1);

    stop();
    assert.equal(timers.intervals.size, 0);
  });

  it("revokes the Blob URL on stop() even if stopped before the first worker tick", () => {
    const worker = makeMockWorker();
    const timers = makeFakeTimers();
    const revoked: string[] = [];

    const stop = startFrameClock(30, () => undefined, {
      createWorker: () => worker,
      createObjectURL: () => "blob:frame-clock-4",
      revokeObjectURL: (u) => revoked.push(u),
      ...timers,
    });

    stop();
    assert.equal(worker.terminated, true);
    assert.deepEqual(revoked, ["blob:frame-clock-4"]);
    assert.equal(timers.timeouts.size, 0);
    assert.equal(timers.intervals.size, 0);
  });
});
