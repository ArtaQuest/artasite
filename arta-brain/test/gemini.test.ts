import { strict as assert } from "node:assert";
import { createServer, type IncomingMessage, type ServerResponse } from "node:http";
import { chmodSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { EngineBusy, EngineDown } from "../src/engine";
import { solidPng } from "../src/files";
import { GeminiEngine } from "../src/gemini";
import {
  AllKeysExhaustedError,
  GeminiKeyPool,
  keyFingerprint,
  loadGeminiKeys,
  parseKeyLines,
} from "../src/keypool";
import { handleMention } from "../src/worker";
import { WpClient } from "../src/wp";
import { cfg, fakeNet, mention } from "./fakes";

const DUMMY_KEYS = [
  "dummy-key-alpha-1",
  "dummy-key-beta-2",
  "dummy-key-gamma-3",
];

type RecordedReq = {
  method: string;
  url: string;
  apiKey: string;
  body: Record<string, unknown>;
};

type FakeHandler = (
  req: RecordedReq,
  res: ServerResponse,
) => void;

async function withFakeGemini(
  handler: FakeHandler,
  fn: (baseUrl: string, requests: RecordedReq[]) => Promise<void>,
): Promise<void> {
  const requests: RecordedReq[] = [];
  const server = createServer((req: IncomingMessage, res: ServerResponse) => {
    const chunks: Buffer[] = [];
    req.on("data", (c: Buffer) => chunks.push(c));
    req.on("end", () => {
      const raw = Buffer.concat(chunks).toString("utf8");
      let body: Record<string, unknown> = {};
      try { body = raw ? JSON.parse(raw) : {}; } catch { /* ignore */ }
      const rec: RecordedReq = {
        method: req.method || "GET",
        url: req.url || "/",
        apiKey: String(req.headers["x-goog-api-key"] || ""),
        body,
      };
      requests.push(rec);
      handler(rec, res);
    });
  });

  await new Promise<void>((resolve) => server.listen(0, "127.0.0.1", () => resolve()));
  const addr = server.address();
  if (!addr || typeof addr === "string") {
    server.close();
    throw new Error("failed to bind fake Gemini server");
  }
  const baseUrl = `http://127.0.0.1:${addr.port}`;
  try {
    await fn(baseUrl, requests);
  } finally {
    await new Promise<void>((resolve) => server.close(() => resolve()));
  }
}

function sendJson(res: ServerResponse, status: number, payload: unknown, headers: Record<string, string> = {}): void {
  res.writeHead(status, { "Content-Type": "application/json", ...headers });
  res.end(JSON.stringify(payload));
}

function textCandidate(text: string): Record<string, unknown> {
  return { candidates: [{ content: { role: "model", parts: [{ text }] } }] };
}

test("GeminiEngine: round-robin rotation across keys via x-goog-api-key header (never in URL)", async () => {
  await withFakeGemini((req, res) => {
    sendJson(res, 200, textCandidate(`{"kind":"answer","reply":"ok from ${req.apiKey.slice(-1)}"}`));
  }, async (baseUrl, requests) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS, { jitterSec: 0 });
    const engine = new GeminiEngine(
      cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS, keypoolStateFile: "" }),
      () => {},
      { pool },
    );

    for (let i = 0; i < 5; i++) {
      const ans = await engine.ask(`prompt ${i}`, 5000);
      assert.ok(ans.text.includes('"kind":"answer"'));
      assert.equal(ans.mode, "gemini-3.5-flash-lite");
    }

    assert.deepEqual(
      requests.map((r) => r.apiKey),
      [DUMMY_KEYS[0], DUMMY_KEYS[1], DUMMY_KEYS[2], DUMMY_KEYS[0], DUMMY_KEYS[1]],
    );
    for (const r of requests) {
      assert.equal(r.url, "/v1beta/models/gemini-3.5-flash-lite:generateContent");
      for (const k of DUMMY_KEYS) {
        assert.ok(!r.url.includes(k), "key must never appear in request URL");
      }
    }
  });
});

test("GeminiEngine: HTTP 200 answer mentioning 429 and quota succeeds without quarantining any key", async () => {
  await withFakeGemini((_req, res) => {
    sendJson(
      res,
      200,
      textCandidate(
        '{"kind":"answer","reply":"HTTP 429 means Too Many Requests when an API quota or RESOURCE_EXHAUSTED limit is hit."}',
      ),
    );
  }, async (baseUrl, requests) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS, { jitterSec: 0 });
    const engine = new GeminiEngine(
      cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS, keypoolStateFile: "" }),
      () => {},
      { pool },
    );

    const ans = await engine.ask("What does HTTP 429 quota mean?", 5000);
    assert.equal(requests.length, 1, "must succeed on first attempt without failover");
    assert.ok(ans.text.includes("HTTP 429"));
    assert.ok(ans.text.includes("quota"));

    const snap = pool.statusSnapshot();
    assert.equal(snap.healthy_keys, DUMMY_KEYS.length, "no key should be quarantined on a valid HTTP 200 answer");
    for (const slot of snap.keys) {
      assert.equal(slot.healthy, true);
      assert.equal(slot.total_429s, 0);
    }
  });
});

test("GeminiKeyPool: shared state file coordinates cursor across concurrent callers without storing raw keys", () => {
  const dir = mkdtempSync(join(tmpdir(), "arta-keypool-"));
  const stateFile = join(dir, "keypool-state.json");
  try {
    let now = 1_800_000_000_000;
    const p1 = new GeminiKeyPool(DUMMY_KEYS, { stateFile, clock: () => now, jitterSec: 0 });
    const p2 = new GeminiKeyPool(DUMMY_KEYS, { stateFile, clock: () => now, jitterSec: 0 });

    assert.equal(p1.acquireKey().key, DUMMY_KEYS[0]);
    assert.equal(p2.acquireKey().key, DUMMY_KEYS[1]);
    assert.equal(p1.acquireKey().key, DUMMY_KEYS[2]);
    assert.equal(p2.acquireKey().key, DUMMY_KEYS[0]);

    const persisted = readFileSync(stateFile, "utf8");
    for (const k of DUMMY_KEYS) {
      assert.ok(!persisted.includes(k), "persisted state file must never contain raw keys");
      assert.ok(persisted.includes(keyFingerprint(k)), "persisted state file stores sha256 fingerprint");
    }
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test("GeminiEngine: failover on HTTP 429 and on RESOURCE_EXHAUSTED, then cooldown expiry restores key", async () => {
  const dir = mkdtempSync(join(tmpdir(), "arta-cooldown-"));
  const stateFile = join(dir, "keypool-state.json");
  let now = 1_800_000_000_000;
  let callCount = 0;

  try {
    await withFakeGemini((req, res) => {
      callCount += 1;
      // Call 1 (key 1): HTTP 429
      if (callCount === 1) {
        sendJson(res, 429, { error: { code: 429, status: "RESOURCE_EXHAUSTED", message: "quota exceeded" } });
        return;
      }
      // Call 2 (key 2): HTTP 200 with RESOURCE_EXHAUSTED error body
      if (callCount === 2) {
        sendJson(res, 200, { error: { code: 429, status: "RESOURCE_EXHAUSTED", message: "rate limit" } });
        return;
      }
      sendJson(res, 200, textCandidate('{"kind":"answer","reply":"recovered"}'));
    }, async (baseUrl, requests) => {
      const pool = new GeminiKeyPool(DUMMY_KEYS, {
        stateFile,
        baseCooldownSec: 30,
        maxCooldownSec: 300,
        jitterSec: 0,
        clock: () => now,
      });
      const engine = new GeminiEngine(
        cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS, keypoolStateFile: stateFile }),
        () => {},
        { pool, clock: () => now },
      );

      // Single ask() fails over from key 1 (429) -> key 2 (RESOURCE_EXHAUSTED) -> key 3 (200 OK).
      const ans = await engine.ask("hello", 5000);
      assert.equal(ans.text, '{"kind":"answer","reply":"recovered"}');
      assert.deepEqual(
        requests.map((r) => r.apiKey),
        [DUMMY_KEYS[0], DUMMY_KEYS[1], DUMMY_KEYS[2]],
      );

      // While keys 1 & 2 are still cooling down, next ask() uses only healthy key 3.
      now += 10_000;
      await engine.ask("second", 5000);
      assert.equal(requests[3].apiKey, DUMMY_KEYS[2]);

      // Advance clock past the 30s cooldown: key 1 returns to rotation even with disk state sync!
      now += 25_000;
      await engine.ask("third", 5000);
      assert.equal(requests[4].apiKey, DUMMY_KEYS[0]);
    });
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test("GeminiEngine: Retry-After header is clamped to keyMaxCooldownSec", async () => {
  let now = 1_800_000_000_000;
  let calls = 0;

  await withFakeGemini((_req, res) => {
    calls += 1;
    if (calls === 1) {
      sendJson(
        res,
        429,
        { error: { code: 429, status: "RESOURCE_EXHAUSTED", message: "slow down" } },
        { "Retry-After": "99999" },
      );
      return;
    }
    sendJson(res, 200, textCandidate('{"kind":"answer","reply":"ok"}'));
  }, async (baseUrl) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS.slice(0, 2), {
      baseCooldownSec: 30,
      maxCooldownSec: 120,
      jitterSec: 0,
      clock: () => now,
    });
    const engine = new GeminiEngine(
      cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS.slice(0, 2), keyMaxCooldownSec: 120, keypoolStateFile: "" }),
      () => {},
      { pool, clock: () => now },
    );

    await engine.ask("hello", 5000);
    const snap = pool.statusSnapshot();
    assert.equal(snap.keys[0].healthy, false);
    assert.ok(
      snap.keys[0].quarantine_remaining_s <= 120,
      `expected cooldown <= 120s, got ${snap.keys[0].quarantine_remaining_s}s`,
    );
  });
});

test("GeminiEngine: all keys exhausted throws EngineBusy and leaves mention queued with no placeholder reply", async () => {
  let now = 1_800_000_000_000;
  await withFakeGemini((_req, res) => {
    sendJson(res, 429, { error: { code: 429, status: "RESOURCE_EXHAUSTED", message: "limit" } });
  }, async (baseUrl) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS, { baseCooldownSec: 45, jitterSec: 0, clock: () => now });
    const engine = new GeminiEngine(
      cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS, keypoolStateFile: "" }),
      () => {},
      { pool, clock: () => now },
    );

    const net = fakeNet({ mention: mention({ id: 42 }) });
    await assert.rejects(
      handleMention(42, { cfg: cfg(), wp: new WpClient(cfg(), net.f), engine, gh: null, log: () => {} }, 3, 3),
      (err: unknown) => {
        assert.ok(err instanceof EngineBusy, "must throw EngineBusy when all keys are in cooldown");
        assert.ok(err.until >= now + 45_000);
        return true;
      },
    );

    const statusCall = net.calls.find((c) => c.url.endsWith("/status"));
    assert.deepEqual(statusCall?.body, { status: "queued", note: "waiting for Arta" });
    assert.equal(net.calls.filter((c) => c.url.endsWith("/arta/reply")).length, 0, "no placeholder reply");

    // Calling acquireKey directly also raises AllKeysExhaustedError.
    assert.throws(() => pool.acquireKey(), AllKeysExhaustedError);
  });
});

test("GeminiEngine: missing keys or all-401 keys throws EngineDown", async () => {
  const emptyEngine = new GeminiEngine(cfg({ geminiKeys: [], keypoolStateFile: "" }));
  await assert.rejects(() => emptyEngine.ask("hi", 5000), EngineDown);
  const checkEmpty = await emptyEngine.check();
  assert.equal(checkEmpty.ok, false);

  await withFakeGemini((_req, res) => {
    sendJson(res, 401, { error: { code: 401, status: "UNAUTHENTICATED", message: "bad key" } });
  }, async (baseUrl) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS.slice(0, 2), { jitterSec: 0 });
    const engine = new GeminiEngine(
      cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS.slice(0, 2), keypoolStateFile: "" }),
      () => {},
      { pool },
    );
    await assert.rejects(() => engine.ask("hi", 5000), EngineDown);
  });
});

test("GeminiEngine: file input (PNG + text) and image output mapping, ignoring thought parts", async () => {
  const dir = mkdtempSync(join(tmpdir(), "arta-files-"));
  const inPng = solidPng(4, 4, [10, 20, 30]);
  const outPng = solidPng(8, 8, [200, 100, 50]);
  const pngPath = join(dir, "sample.png");
  const txtPath = join(dir, "notes.txt");
  writeFileSync(pngPath, inPng);
  writeFileSync(txtPath, "hello attachment\n", "utf8");

  try {
    await withFakeGemini((_req, res) => {
      sendJson(res, 200, {
        candidates: [{
          content: {
            role: "model",
            parts: [
              { text: "internal reasoning that should be ignored", thought: true },
              { text: '{"kind":"answer","reply":"Saw your chart."}' },
              { inlineData: { mimeType: "image/png", data: outPng.toString("base64") } },
            ],
          },
        }],
      });
    }, async (baseUrl, requests) => {
      const pool = new GeminiKeyPool([DUMMY_KEYS[0]], { jitterSec: 0 });
      const engine = new GeminiEngine(
        cfg({ geminiApiBase: baseUrl, geminiKeys: [DUMMY_KEYS[0]], keypoolStateFile: "" }),
        () => {},
        { pool },
      );

      const ans = await engine.ask("describe these", 5000, [pngPath, txtPath]);
      assert.equal(ans.text, '{"kind":"answer","reply":"Saw your chart."}');
      assert.equal(ans.files.length, 1);
      assert.equal(ans.files[0].name, "generated-1.png");
      assert.equal(ans.files[0].mime, "image/png");
      assert.deepEqual(Buffer.from(ans.files[0].bytes), outPng);

      const contents = requests[0].body.contents as Array<{ role: string; parts: Array<Record<string, unknown>> }>;
      assert.equal(contents.length, 1);
      assert.equal(contents[0].role, "user");
      const parts = contents[0].parts;
      assert.equal(parts.length, 3);
      assert.deepEqual(parts[0], { inlineData: { mimeType: "image/png", data: inPng.toString("base64") } });
      assert.deepEqual(parts[1], { inlineData: { mimeType: "text/plain", data: Buffer.from("hello attachment\n").toString("base64") } });
      assert.deepEqual(parts[2], { text: "describe these" });
    });
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test("GeminiEngine: follow-up turn sends 3-turn conversation and maps generated image output", async () => {
  const genPng = solidPng(16, 16, [0, 128, 255]);
  let turn = 0;

  await withFakeGemini((_req, res) => {
    turn += 1;
    if (turn === 1) {
      sendJson(res, 200, textCandidate('{"kind":"answer","reply":"Here is a sketch.","image":"a blue chalkboard"}'));
      return;
    }
    sendJson(res, 200, {
      candidates: [{
        content: {
          role: "model",
          parts: [
            { inlineData: { mimeType: "image/png", data: genPng.toString("base64") } },
          ],
        },
      }],
    });
  }, async (baseUrl, requests) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS, { jitterSec: 0 });
    const engine = new GeminiEngine(
      cfg({
        geminiApiBase: baseUrl,
        geminiKeys: DUMMY_KEYS,
        geminiModel: "gemini-3.5-flash-lite",
        geminiImageModel: "gemini-image-test",
        keypoolStateFile: "",
      }),
      () => {},
      { pool },
    );

    const ans = await engine.ask("draw a chalkboard", 5000, [], (firstText) => {
      return firstText.includes("chalkboard") ? "Generate an image now: a blue chalkboard" : null;
    });

    assert.equal(requests.length, 2);
    assert.equal(requests[0].url, "/v1beta/models/gemini-3.5-flash-lite:generateContent");
    assert.equal(requests[1].url, "/v1beta/models/gemini-image-test:generateContent");
    assert.equal(requests[0].apiKey, DUMMY_KEYS[0]);
    assert.equal(requests[1].apiKey, DUMMY_KEYS[1], "follow-up rotates to the next key");

    const turn2Contents = requests[1].body.contents as Array<{ role: string; parts: Array<{ text?: string }> }>;
    assert.deepEqual(turn2Contents.map((c) => c.role), ["user", "model", "user"]);
    assert.equal(turn2Contents[2].parts[0].text, "Generate an image now: a blue chalkboard");
    assert.deepEqual(requests[1].body.generationConfig, { responseModalities: ["IMAGE", "TEXT"] });

    assert.equal(ans.text, '{"kind":"answer","reply":"Here is a sketch.","image":"a blue chalkboard"}');
    assert.equal(ans.files.length, 1);
    assert.equal(ans.files[0].mime, "image/png");
    assert.deepEqual(Buffer.from(ans.files[0].bytes), genPng);
  });
});

test("GeminiEngine: follow-up image error gracefully degrades to Turn 1 text answer", async () => {
  const logs: string[] = [];
  let turn = 0;

  await withFakeGemini((req, res) => {
    turn += 1;
    if (turn === 1) {
      sendJson(res, 200, textCandidate('{"kind":"answer","reply":"Text answer works.","image":"diagram"}'));
      return;
    }
    sendJson(res, 400, {
      error: {
        code: 400,
        status: "INVALID_ARGUMENT",
        message: `IMAGE modality unsupported for ${req.apiKey}`,
      },
    });
  }, async (baseUrl) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS, { jitterSec: 0 });
    const engine = new GeminiEngine(
      cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS, keypoolStateFile: "" }),
      (msg) => logs.push(msg),
      { pool },
    );

    const ans = await engine.ask("explain with a diagram", 5000, [], () => "Generate an image now: diagram");
    assert.equal(ans.text, '{"kind":"answer","reply":"Text answer works.","image":"diagram"}');
    assert.equal(ans.files.length, 0);
    assert.ok(logs.some((l) => l.includes("follow-up image generation failed")));
    for (const k of DUMMY_KEYS) {
      assert.ok(!logs.join("\n").includes(k), "warning log must redact raw keys");
    }
  });
});

test("GeminiEngine: API keys never appear in logs, error messages, or check() output", async () => {
  const logs: string[] = [];
  let n = 0;

  await withFakeGemini((req, res) => {
    n += 1;
    if (n === 1) {
      // Echo the raw key in a 429 body to prove redaction works even if upstream echoes it.
      sendJson(res, 429, { error: { code: 429, status: "RESOURCE_EXHAUSTED", message: `bad quota for ${req.apiKey}` } });
      return;
    }
    // Echo the raw key in a 400 error body.
    sendJson(res, 400, { error: { code: 400, status: "INVALID_ARGUMENT", message: `leaked ${req.apiKey}` } });
  }, async (baseUrl) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS, { jitterSec: 0 });
    const engine = new GeminiEngine(
      cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS, keypoolStateFile: "" }),
      (msg) => logs.push(msg),
      { pool },
    );

    let errMsg = "";
    try {
      await engine.ask("test", 5000);
    } catch (e) {
      errMsg = e instanceof Error ? e.message : String(e);
    }
    const chk = await engine.check();
    const combined = [...logs, errMsg, chk.reason].join("\n");

    assert.ok(logs.length > 0, "expected failover log");
    assert.ok(errMsg.includes("[REDACTED]"), "echoed key must be redacted in error messages");
    for (const k of DUMMY_KEYS) {
      assert.ok(!combined.includes(k), `raw key ${k} must never appear in logs, errors, or check()`);
    }
    assert.ok(combined.includes(keyFingerprint(DUMMY_KEYS[0])), "logs/check should include non-reversible fingerprint");
  });
});

test("loadGeminiKeys: enforces 0600 permissions on GEMINI_KEYS_FILE on POSIX", () => {
  if (process.platform === "win32") return;
  const dir = mkdtempSync(join(tmpdir(), "arta-keysfile-"));
  const keysFile = join(dir, "ai-keys.env");
  try {
    writeFileSync(keysFile, "GEMINI_API_KEY_1=dummy-file-key-1\nGEMINI_API_KEY_2=dummy-file-key-2\n", { mode: 0o644 });
    chmodSync(keysFile, 0o644);
    assert.throws(
      () => loadGeminiKeys({ GEMINI_KEYS_FILE: keysFile }),
      /0600/,
      "must reject GEMINI_KEYS_FILE with group/other permissions",
    );

    chmodSync(keysFile, 0o600);
    assert.deepEqual(loadGeminiKeys({ GEMINI_KEYS_FILE: keysFile }), ["dummy-file-key-1", "dummy-file-key-2"]);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test("parseKeyLines: ignores comments, blanks, non-Gemini vars, and REPLACE_ME placeholders", () => {
  const parsed = parseKeyLines([
    "# comment",
    "",
    "OTHER_VAR=ignored",
    'GEMINI_API_KEY_1="dummy-key-1"',
    "GEMINI_API_KEY_2=REPLACE_ME",
    "GEMINI_API_KEY_3='dummy-key-3'",
    "dummy-key-3",
    "dummy-key-4",
  ].join("\n"));
  assert.deepEqual(parsed, ["dummy-key-1", "dummy-key-3", "dummy-key-4"]);
});

test("end-to-end handleMention answers through GeminiEngine without any browser", async () => {
  await withFakeGemini((_req, res) => {
    sendJson(res, 200, textCandidate('{"kind":"answer","reply":"A p-value measures how surprising the data are under the null."}'));
  }, async (baseUrl) => {
    const pool = new GeminiKeyPool(DUMMY_KEYS, { jitterSec: 0 });
    const engine = new GeminiEngine(
      cfg({ geminiApiBase: baseUrl, geminiKeys: DUMMY_KEYS, keypoolStateFile: "" }),
      () => {},
      { pool },
    );
    const net = fakeNet({ mention: mention({ id: 55 }) });
    const outcome = await handleMention(55, { cfg: cfg(), wp: new WpClient(cfg(), net.f), engine, gh: null, log: () => {} });
    assert.equal(outcome, "replied");
    const reply = net.calls.find((c) => c.url.endsWith("/arta/reply"))?.body as { mention_id: number; body: string; kind: string };
    assert.equal(reply.mention_id, 55);
    assert.equal(reply.kind, "answer");
    assert.match(reply.body, /p-value/);
  });
});
