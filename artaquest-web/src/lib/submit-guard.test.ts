import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { createSubmitGuard } from "./submit-guard.ts";

describe("createSubmitGuard", () => {
  it("blocks duplicate submissions while one is in flight", async () => {
    const guard = createSubmitGuard();
    let calls = 0;
    let finish!: (value: string) => void;
    const inflight = new Promise<string>((resolve) => {
      finish = resolve;
    });

    const first = guard.run(() => {
      calls += 1;
      return inflight;
    });
    const second = guard.run(() => {
      calls += 1;
      return Promise.resolve("duplicate");
    });

    assert.equal(guard.isInFlight(), true);
    assert.equal(calls, 1);
    assert.equal(await second, null);

    finish("posted");
    assert.equal(await first, "posted");
    assert.equal(guard.isInFlight(), false);
  });

  it("releases the lock after a rejected submission so retries succeed", async () => {
    const guard = createSubmitGuard();
    await assert.rejects(
      () => guard.run(() => Promise.reject(new Error("network down"))),
      /network down/,
    );
    assert.equal(guard.isInFlight(), false);

    const retry = await guard.run(() => Promise.resolve("ok"));
    assert.equal(retry, "ok");
    assert.equal(guard.isInFlight(), false);
  });

  it("supports synchronous tryAcquire and release", () => {
    const guard = createSubmitGuard();
    assert.equal(guard.isInFlight(), false);
    assert.equal(guard.tryAcquire(), true);
    assert.equal(guard.isInFlight(), true);
    assert.equal(guard.tryAcquire(), false);
    guard.release();
    assert.equal(guard.isInFlight(), false);
    assert.equal(guard.tryAcquire(), true);
  });
});
