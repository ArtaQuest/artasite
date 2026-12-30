import { describe, it } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { buildQueryString, parseApiErrorBody } from "./api-helpers.ts";

describe("buildQueryString (#526)", () => {
  it("returns empty string for undefined, empty object, or all-nullish params", () => {
    assert.equal(buildQueryString(undefined), "");
    assert.equal(buildQueryString({}), "");
    assert.equal(buildQueryString({ cursor: undefined, q: null }), "");
  });

  it("drops undefined/null keys while keeping 0, false, and empty string", () => {
    assert.equal(
      buildQueryString({ q: "math", cursor: undefined, limit: 20, offset: 0, draft: false, tag: "" }),
      "?q=math&limit=20&offset=0&draft=false&tag=",
    );
  });

  it("URL-encodes parameter keys and values", () => {
    assert.equal(
      buildQueryString({ q: "a & b", sort: "trending" }),
      "?q=a+%26+b&sort=trending",
    );
  });
});

describe("parseApiErrorBody (#526)", () => {
  it("prefers backend error over WP core code and preserves message and full data", () => {
    const parsed = parseApiErrorBody({
      error: "birthday_required",
      code: "ignored_fallback",
      message: "Date of birth required.",
      extra: 42,
    });
    assert.equal(parsed.code, "birthday_required");
    assert.equal(parsed.message, "Date of birth required.");
    assert.deepEqual(parsed.data, {
      error: "birthday_required",
      code: "ignored_fallback",
      message: "Date of birth required.",
      extra: 42,
    });
  });

  it("falls back to WP core code when error is absent", () => {
    const parsed = parseApiErrorBody({
      code: "rest_no_route",
      message: "No route was found matching the URL.",
    });
    assert.equal(parsed.code, "rest_no_route");
    assert.equal(parsed.message, "No route was found matching the URL.");
  });

  it("safely handles null, undefined, primitives, arrays, and non-string fields", () => {
    for (const raw of [null, undefined, "oops", 500, ["bad"]]) {
      const parsed = parseApiErrorBody(raw);
      assert.equal(parsed.code, "");
      assert.equal(parsed.message, undefined);
      assert.deepEqual(parsed.data, {});
    }
    const weird = parseApiErrorBody({ error: 123, code: false, message: null });
    assert.equal(weird.code, "");
    assert.equal(weird.message, undefined);
  });
});

describe("api.ts get() source guard (#526)", () => {
  it("routes get() through buildQueryString() and apiError() on !r.ok", () => {
    const src = readFileSync(new URL("./api.ts", import.meta.url), "utf8");
    const match = src.match(/async function get<T>\([\s\S]*?\n\}/);
    assert.ok(match, "expected async function get<T> in api.ts");
    const getBody = match[0];
    assert.match(getBody, /buildQueryString\(params\)/);
    assert.match(getBody, /throw apiError\(path,\s*r\.status,\s*j\)/);
    assert.equal(getBody.includes("new ApiError(path, r.status)"), false);
  });

  it("dispatches BIRTHDAY_REQUIRED_EVENT in apiError() on birthday_required", () => {
    const src = readFileSync(new URL("./api.ts", import.meta.url), "utf8");
    const match = src.match(/function apiError\([\s\S]*?\n\}/);
    assert.ok(match, "expected function apiError in api.ts");
    const body = match[0];
    assert.match(body, /code === "birthday_required"/);
    assert.match(body, /window\.dispatchEvent\(new CustomEvent\(BIRTHDAY_REQUIRED_EVENT\)\)/);
  });
});
