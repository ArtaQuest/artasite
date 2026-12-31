import { describe, it, beforeEach, afterEach } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { Engine, type I18nConfig } from "./i18n.ts";

type EngineInternals = {
  mem: Map<string, string>;
  inflight: Set<string>;
  flushTimer: ReturnType<typeof setTimeout> | undefined;
  passTimer: ReturnType<typeof setTimeout> | undefined;
  schedulePass(pending: Set<string>): void;
};

type MockStorage = {
  getItem(k: string): string | null;
  setItem(k: string, v: string): void;
  removeItem(k: string): void;
};

type MockDocument = {
  title: string;
  body: {
    nodeType: number;
    tagName: string;
    ownerDocument?: MockDocument;
    getAttribute(): string | null;
    querySelectorAll(): unknown[];
  };
  documentElement: {
    getAttribute(): string | null;
    setAttribute(): void;
  };
  createTreeWalker(): { nextNode(): null };
  querySelector(): null;
  querySelectorAll(): unknown[];
};

type MockGlobal = typeof globalThis & {
  window?: { AQ_WP_NONCE?: string; AQ_I18N?: I18nConfig };
  document?: MockDocument;
  localStorage?: MockStorage;
};

const g = globalThis as MockGlobal;
const origFetch = globalThis.fetch;
const origWindow = g.window;
const origDocument = g.document;
const origLocalStorage = g.localStorage;

const engines: EngineInternals[] = [];

function delay(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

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

function makeEngine(current = "fa"): EngineInternals {
  const cfg: I18nConfig = {
    current,
    source: "en",
    dir: current === "fa" || current === "ar" ? "rtl" : "ltr",
    langs: [],
    digits: null,
    boot: {},
  };
  const eng = new Engine(cfg) as unknown as EngineInternals;
  engines.push(eng);
  return eng;
}

describe("i18n Engine schedulePass deferred handling and nonce retry (#617)", () => {
  let storageMap: Map<string, string>;

  beforeEach(() => {
    storageMap = new Map<string, string>();
    const doc: MockDocument = {
      title: "",
      body: {
        nodeType: 1,
        tagName: "BODY",
        getAttribute: () => null,
        querySelectorAll: () => [],
      },
      documentElement: {
        getAttribute: () => null,
        setAttribute: () => {},
      },
      createTreeWalker: () => ({ nextNode: () => null }),
      querySelector: () => null,
      querySelectorAll: () => [],
    };
    doc.body.ownerDocument = doc;

    g.window = { AQ_WP_NONCE: "1111111111" };
    g.document = doc;
    g.localStorage = {
      getItem: (k: string) => storageMap.get(k) ?? null,
      setItem: (k: string, v: string) => {
        storageMap.set(k, v);
      },
      removeItem: (k: string) => {
        storageMap.delete(k);
      },
    };
  });

  afterEach(() => {
    for (const eng of engines.splice(0, engines.length)) {
      if (eng.passTimer) clearTimeout(eng.passTimer);
      if (eng.flushTimer) clearTimeout(eng.flushTimer);
    }
    globalThis.fetch = origFetch;
    if (origWindow === undefined) delete g.window;
    else g.window = origWindow;
    if (origDocument === undefined) delete g.document;
    else g.document = origDocument;
    if (origLocalStorage === undefined) delete g.localStorage;
    else g.localStorage = origLocalStorage;
  });

  it("i18n.ts avoids module-load AQ_WP_NONCE capture and uses fetchWithNonceRetry", () => {
    const src = readFileSync(new URL("./i18n.ts", import.meta.url), "utf8");
    assert.equal(src.includes("AQ_WP_NONCE"), false, "i18n.ts must not read AQ_WP_NONCE directly");
    assert.equal(src.includes("fetchWithNonceRetry"), true, "i18n.ts must route REST calls through fetchWithNonceRetry");
  });

  it("schedulePass does not pin deferred strings as English and retries them via retryDeferred", async () => {
    let translateCalls = 0;

    globalThis.fetch = (async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      const body = init?.body ? (JSON.parse(String(init.body)) as { strings?: string[] }) : {};
      if (url.endsWith("/resolve")) {
        return jsonRes({ hits: {}, missing: body.strings ?? [] });
      }
      if (url.endsWith("/translate")) {
        translateCalls++;
        if (translateCalls === 1) {
          return jsonRes({
            hits: { Save: "ذخیره" },
            deferred: ["Deferred Modal Title"],
          });
        }
        return jsonRes({
          hits: { "Deferred Modal Title": "عنوان معوق" },
          deferred: [],
        });
      }
      if (url.endsWith("/save")) {
        return jsonRes({ ok: true });
      }
      throw new Error(`Unexpected fetch URL: ${url}`);
    }) as typeof fetch;

    const eng = makeEngine("fa");
    eng.schedulePass(new Set(["Save", "Deferred Modal Title", "Declined"]));

    // Wait for the 60ms schedulePass debounce to complete, before the 400ms retryDeferred fires.
    await delay(150);
    assert.equal(eng.mem.get("Save"), "ذخیره");
    assert.equal(eng.mem.get("Declined"), "Declined", "non-deferred declined strings should still pin identity");
    assert.equal(
      eng.mem.has("Deferred Modal Title"),
      false,
      "deferred string must NOT be pinned as English in mem",
    );

    // Wait for retryDeferred (400ms) to finish.
    await delay(450);
    assert.equal(translateCalls, 2);
    assert.equal(eng.mem.get("Deferred Modal Title"), "عنوان معوق");
  });

  it("schedulePass treats transient /translate HTTP 500 as deferred and translates on retry", async () => {
    let translateCalls = 0;

    globalThis.fetch = (async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      const body = init?.body ? (JSON.parse(String(init.body)) as { strings?: string[] }) : {};
      if (url.endsWith("/resolve")) {
        return jsonRes({ hits: {}, missing: body.strings ?? [] });
      }
      if (url.endsWith("/translate")) {
        translateCalls++;
        if (translateCalls === 1) {
          return jsonRes({ error: "transient" }, 500);
        }
        return jsonRes({
          hits: { "Load more": "بارگذاری بیشتر" },
          deferred: [],
        });
      }
      if (url.endsWith("/save")) {
        return jsonRes({ ok: true });
      }
      throw new Error(`Unexpected fetch URL: ${url}`);
    }) as typeof fetch;

    const eng = makeEngine("fa");
    eng.schedulePass(new Set(["Load more"]));

    await delay(150);
    assert.equal(eng.mem.has("Load more"), false, "transiently failed string must NOT be pinned in English");

    await delay(450);
    assert.equal(translateCalls, 2);
    assert.equal(eng.mem.get("Load more"), "بارگذاری بیشتر");
  });

  it("schedulePass recovers from 403 rest_cookie_invalid_nonce via fetchWithNonceRetry", async () => {
    g.window!.AQ_WP_NONCE = "0000000000";
    const sentNonces: (string | undefined)[] = [];
    let refreshHits = 0;

    globalThis.fetch = (async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes("action=rest-nonce")) {
        refreshHits++;
        return new Response("a1b2c3d4e5", { status: 200 });
      }
      if (url.endsWith("/resolve")) {
        const n = headerValue(init, "X-WP-Nonce");
        sentNonces.push(n);
        if (n === "0000000000") {
          return jsonRes({ code: "rest_cookie_invalid_nonce", message: "Cookie check failed" }, 403);
        }
        return jsonRes({ hits: { "Open menu": "باز کردن منو" }, missing: [] });
      }
      if (url.endsWith("/save")) {
        return jsonRes({ ok: true });
      }
      throw new Error(`Unexpected fetch URL: ${url}`);
    }) as typeof fetch;

    const eng = makeEngine("fa");
    eng.schedulePass(new Set(["Open menu"]));

    await delay(150);
    assert.equal(refreshHits, 1);
    assert.deepEqual(sentNonces, ["0000000000", "a1b2c3d4e5"]);
    assert.equal(g.window!.AQ_WP_NONCE, "a1b2c3d4e5");
    assert.equal(eng.mem.get("Open menu"), "باز کردن منو");
  });
});
