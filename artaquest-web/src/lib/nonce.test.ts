import { describe, it, beforeEach, afterEach } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { fetchWithNonceRetry, refreshNonce, restNonce } from "./nonce.ts";

type MockGlobal = typeof globalThis & {
  window?: { AQ_WP_NONCE?: string };
};

const g = globalThis as MockGlobal;
const origFetch = globalThis.fetch;
const origWindow = g.window;

function jsonRes(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function headerValue(init: RequestInit | undefined, key: string): string | undefined {
  const h = init?.headers;
  if (!h) return undefined;
  if (h instanceof Headers) return h.get(key) ?? undefined;
  if (Array.isArray(h)) {
    const found = h.find(([k]) => k.toLowerCase() === key.toLowerCase());
    return found?.[1];
  }
  const rec = h as Record<string, string>;
  return rec[key] ?? rec[key.toLowerCase()];
}

describe("nonce refresh and retry (#527)", () => {
  beforeEach(() => {
    g.window = { AQ_WP_NONCE: "0000000000" };
  });

  afterEach(() => {
    globalThis.fetch = origFetch;
    if (origWindow === undefined) {
      delete g.window;
    } else {
      g.window = origWindow;
    }
  });

  it("reads window.AQ_WP_NONCE dynamically instead of capturing once at module load", () => {
    assert.equal(restNonce(), "0000000000");
    g.window!.AQ_WP_NONCE = "1122334455";
    assert.equal(restNonce(), "1122334455");
    g.window!.AQ_WP_NONCE = "";
    assert.equal(restNonce(), "");
  });

  it("refreshNonce syncs window.AQ_WP_NONCE and deduplicates concurrent refreshes", async () => {
    let refreshHits = 0;
    globalThis.fetch = (async (input: RequestInfo | URL) => {
      assert.equal(String(input), "/wp-admin/admin-ajax.php?action=rest-nonce");
      refreshHits++;
      await new Promise((resolve) => setTimeout(resolve, 10));
      return new Response("abcdef1234\n", { status: 200 });
    }) as typeof fetch;

    const [a, b, c] = await Promise.all([refreshNonce(), refreshNonce(), refreshNonce()]);
    assert.equal(refreshHits, 1);
    assert.equal(a, "abcdef1234");
    assert.equal(b, "abcdef1234");
    assert.equal(c, "abcdef1234");
    assert.equal(g.window!.AQ_WP_NONCE, "abcdef1234");
    assert.equal(restNonce(), "abcdef1234");
  });

  it("refreshNonce rejects invalid or non-OK responses without clobbering window.AQ_WP_NONCE", async () => {
    globalThis.fetch = (async () => new Response("not-a-nonce", { status: 200 })) as typeof fetch;
    assert.equal(await refreshNonce(), "");
    assert.equal(g.window!.AQ_WP_NONCE, "0000000000");

    globalThis.fetch = (async () => new Response("abcdef1234", { status: 500 })) as typeof fetch;
    assert.equal(await refreshNonce(), "");
    assert.equal(g.window!.AQ_WP_NONCE, "0000000000");
  });

  it("fetchWithNonceRetry refreshes once on 403 rest_cookie_invalid_nonce and succeeds", async () => {
    const sentNonces: (string | undefined)[] = [];
    let refreshHits = 0;

    globalThis.fetch = (async (input: RequestInfo | URL) => {
      if (String(input).includes("action=rest-nonce")) {
        refreshHits++;
        return new Response("a1b2c3d4e5", { status: 200 });
      }
      throw new Error(`Unexpected global fetch: ${String(input)}`);
    }) as typeof fetch;

    const customFetch = async (_url: string, init?: RequestInit): Promise<Response> => {
      const n = headerValue(init, "X-WP-Nonce");
      sentNonces.push(n);
      if (n === "0000000000") {
        return jsonRes({ code: "rest_cookie_invalid_nonce", message: "Cookie check failed" }, 403);
      }
      return jsonRes({ ok: true, nonce: n }, 200);
    };

    const res = await fetchWithNonceRetry(
      "/wp-json/aq/v1/dashboard",
      { method: "GET" },
      { Accept: "application/json" },
      customFetch,
    );
    assert.equal(res.status, 200);
    assert.deepEqual(await res.json(), { ok: true, nonce: "a1b2c3d4e5" });
    assert.deepEqual(sentNonces, ["0000000000", "a1b2c3d4e5"]);
    assert.equal(refreshHits, 1);
    assert.equal(g.window!.AQ_WP_NONCE, "a1b2c3d4e5");
  });

  it("does not retry non-nonce 403 and preserves readable response body", async () => {
    let refreshHits = 0;
    let apiHits = 0;

    globalThis.fetch = (async () => {
      refreshHits++;
      return new Response("a1b2c3d4e5", { status: 200 });
    }) as typeof fetch;

    const customFetch = async (): Promise<Response> => {
      apiHits++;
      return jsonRes({ error: "forbidden", message: "Not allowed" }, 403);
    };

    const res = await fetchWithNonceRetry("/wp-json/aq/v1/profile-update", { method: "POST" }, {}, customFetch);
    assert.equal(res.status, 403);
    assert.deepEqual(await res.json(), { error: "forbidden", message: "Not allowed" });
    assert.equal(apiHits, 1);
    assert.equal(refreshHits, 0);
  });

  it("retries at most once even if the refreshed nonce still receives 403 rest_cookie_invalid_nonce", async () => {
    let refreshHits = 0;
    let apiHits = 0;

    globalThis.fetch = (async () => {
      refreshHits++;
      return new Response("fedcba9876", { status: 200 });
    }) as typeof fetch;

    const customFetch = async (): Promise<Response> => {
      apiHits++;
      return jsonRes({ code: "rest_cookie_invalid_nonce", message: "Cookie check failed" }, 403);
    };

    const res = await fetchWithNonceRetry("/wp-json/aq/v1/profile/happy", { method: "POST" }, {}, customFetch);
    assert.equal(res.status, 403);
    assert.equal(apiHits, 2);
    assert.equal(refreshHits, 1);
  });

  it("omits X-WP-Nonce and skips refresh when restNonce is empty", async () => {
    g.window!.AQ_WP_NONCE = "";
    let refreshHits = 0;
    let sawNonceHeader: string | undefined = "sentinel";

    globalThis.fetch = (async () => {
      refreshHits++;
      return new Response("fedcba9876", { status: 200 });
    }) as typeof fetch;

    const customFetch = async (_url: string, init?: RequestInit): Promise<Response> => {
      sawNonceHeader = headerValue(init, "X-WP-Nonce");
      return jsonRes({ code: "rest_cookie_invalid_nonce" }, 403);
    };

    const res = await fetchWithNonceRetry("/wp-json/aq/v1/me", {}, {}, customFetch);
    assert.equal(res.status, 403);
    assert.equal(sawNonceHeader, undefined);
    assert.equal(refreshHits, 0);
  });
});

describe("client modules avoid stale module-load nonces (#527)", () => {
  const read = (rel: string) => readFileSync(new URL(rel, import.meta.url), "utf8");

  it("none of wp.ts, verify.ts, happy-api.ts, happy-score.ts, face-embed.ts read AQ_WP_NONCE directly", () => {
    for (const rel of [
      "./wp.ts",
      "./verify.ts",
      "./happy-api.ts",
      "./happy-score.ts",
      "./face-embed.ts",
      "./i18n.ts",
    ]) {
      const src = read(rel);
      assert.equal(src.includes("AQ_WP_NONCE"), false, `${rel} must not read AQ_WP_NONCE directly`);
      assert.equal(src.includes("fetchWithNonceRetry"), true, `${rel} must route through fetchWithNonceRetry`);
    }
  });

  it("api.ts and features/lyric-video/api.ts route through fetchWithNonceRetry", () => {
    const apiSrc = read("./api.ts");
    assert.equal(apiSrc.includes("fetchWithNonceRetry"), true);
    assert.equal(apiSrc.includes("AQ_WP_NONCE"), false);

    const lvSrc = read("../features/lyric-video/api.ts");
    assert.equal(lvSrc.includes("fetchWithNonceRetry"), true);
  });

  it("wp.ts authPost and verify.ts profileVerification omit X-WP-Nonce on public routes", () => {
    const wpSrc = read("./wp.ts");
    const authPostMatch = wpSrc.match(/async function authPost[\s\S]*?\n\}/);
    assert.ok(authPostMatch, "authPost not found in wp.ts");
    assert.equal(authPostMatch[0].includes("X-WP-Nonce"), false, "authPost must not send X-WP-Nonce");
    assert.equal(authPostMatch[0].includes("NONCE"), false, "authPost must not reference NONCE");

    const verifySrc = read("./verify.ts");
    const profVerMatch = verifySrc.match(/export async function profileVerification[\s\S]*?\n\}/);
    assert.ok(profVerMatch, "profileVerification not found in verify.ts");
    assert.equal(profVerMatch[0].includes("X-WP-Nonce"), false, "profileVerification must not send X-WP-Nonce");
    assert.equal(profVerMatch[0].includes("NONCE"), false, "profileVerification must not reference NONCE");
  });
});
