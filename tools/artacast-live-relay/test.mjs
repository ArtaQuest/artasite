// node test.mjs — the ticket format against the WordPress side, the target allow-list, and (when
// ffmpeg is installed) one end-to-end run: WebM chunks over the WebSocket → the relay → ffmpeg →
// a local RTMP listener standing in for YouTube.
import { spawn, spawnSync } from "node:child_process";
import { EventEmitter } from "node:events";
import { fileURLToPath } from "node:url";
import path from "node:path";
import os from "node:os";
import { existsSync, mkdtempSync, readFileSync, rmSync } from "node:fs";
import net from "node:net";
import http from "node:http";
import WebSocket from "ws";
import { openTicket, sealTicket, targetAllowed } from "./ticket.mjs";
import { attachIngestConnection, fetchIngestUrl, hasValidBearerAuth, redact } from "./server.mjs";
import { audioFilter, ffmpegArgs, videoFilter, webmColour } from "./encode.mjs";
import { TARGET_WPM, WpmTracker, countWords, paceZone } from "./wpm.mjs";
import { runNeonCChecks } from "./neonCChecks.mjs";
import { runWpmChecks } from "./wpmChecks.mjs";

let fails = 0;
const ok = (c, label) => { console.log(`${c ? "PASS" : "FAIL"}  ${label}`); if (!c) fails++; };
const here = path.dirname(fileURLToPath(import.meta.url));
const SECRET = "test-secret-".repeat(4);

// ── the ticket ─────────────────────────────────────────────────────────────────────────────
const payload = { u: "rtmps://a.rtmps.youtube.com/live2/abcd-efgh", r: 7, e: 2000000000 };
const t = sealTicket(payload, SECRET);
ok(JSON.stringify(openTicket(t, SECRET)) === JSON.stringify(payload), "a sealed ticket opens");
ok(openTicket(t, SECRET + "x") === null, "the wrong secret is refused");
ok(openTicket(t.slice(0, -4) + (t.at(-4) === "A" ? "B" : "A") + t.slice(-3), SECRET) === null, "a tampered ticket is refused");
ok(openTicket("junk", SECRET) === null, "junk is refused");

// ── stream keys never reach a log line ───────────────────────────────────────────────────────
{
  const KEY = "abcd-efgh-ijkl-mnop-qrst";
  const multi = "[tls] connecting\nOpening 'rtmps://a.rtmps.youtube.com:443/live2/" + KEY + "' for writing\n" +
    "[flv] rtmp://b.rtmp.youtube.com/live2/" + KEY + "?backup=1 failed\nframe=  10 fps=30";
  const out = redact(multi);
  ok(!out.includes(KEY), "redact hides a key on a middle line of multi-line ffmpeg output");
  ok(out.includes("rtmps://a.rtmps.youtube.com:443/live2/•••") && out.includes("rtmp://b.rtmp.youtube.com/live2/•••"), "redact keeps host/app and masks every URL");
  ok(out.includes("frame=  10 fps=30") && out.includes(" for writing"), "redact leaves the rest of the text alone");
  ok(redact("rtmps://h/app/" + KEY) === "rtmps://h/app/•••", "redact masks a bare URL");
}

// ── relay auth and the WordPress ingest fetch (no port is bound by importing server.mjs) ──
{
  const secret = "a".repeat(40);
  ok(hasValidBearerAuth(undefined, secret) === false, "bearer auth rejects a missing header");
  ok(hasValidBearerAuth("Basic abc", secret) === false, "bearer auth rejects a non-bearer header");
  ok(hasValidBearerAuth(`Bearer ${"b".repeat(40)}`, secret) === false, "bearer auth rejects the wrong secret");
  ok(hasValidBearerAuth(`Bearer ${secret}`, secret) === true, "bearer auth accepts the relay secret");
  let seenMethod = "", seenAuth = "", seenBody = "";
  const mockFetch = async (url, opts) => {
    seenMethod = opts.method;
    seenAuth = opts.headers.Authorization;
    seenBody = opts.body;
    ok(/\/artacast\/live\/ingest$/.test(url), "ingest fetch posts to artacast/live/ingest");
    return {
      ok: true,
      status: 200,
      json: async () => ({
        ok: true,
        request_id: 42,
        broadcast_id: "yt_b1",
        stream_id: "yt_s1",
        rtmps_url: "rtmps://a.rtmps.youtube.com/live2/ephemeral-key",
      }),
    };
  };
  const fetched = await fetchIngestUrl({ requestId: 42, wpApiBase: "https://artaquest.com/wp-json/aq/v1", secret, fetchImpl: mockFetch });
  ok(seenMethod === "POST" && seenAuth === `Bearer ${secret}` && JSON.stringify(JSON.parse(seenBody)) === JSON.stringify({ id: 42 }), "ingest fetch is POST with the bearer secret and the request id");
  ok(fetched.rtmpsUrl === "rtmps://a.rtmps.youtube.com/live2/ephemeral-key", "ingest fetch returns the RTMPS URL");
}

// Sealed by the real PHP code (CastLive::seal), opened here — the two sides agree on the format.
const php = spawnSync("php", ["-r", `
  define('ABSPATH', '/'); function wp_json_encode($v){return json_encode($v, JSON_UNESCAPED_SLASHES);}
  function wp_strip_all_tags($s){return strip_tags($s);} function home_url($p=''){return 'https://artaquest.com'.$p;}
  require '${path.join(here, "../../wp-content/plugins/aquest/src/CastLive.php")}';
  echo AQ\\CastLive::seal(['u'=>'rtmps://a.rtmps.youtube.com/live2/k-1','r'=>9,'e'=>2000000000], '${SECRET}');
`], { encoding: "utf8" });
if (php.status === 0 && php.stdout) {
  const o = openTicket(php.stdout.trim(), SECRET);
  ok(o && o.u === "rtmps://a.rtmps.youtube.com/live2/k-1" && o.r === 9, "a ticket sealed by CastLive.php opens in the relay");
} else {
  console.log("SKIP  PHP cross-check (php not installed)");
}

// ── where the relay forwards ───────────────────────────────────────────────────────────────
ok(targetAllowed("rtmps://a.rtmps.youtube.com/live2/x", ["youtube.com"]), "YouTube RTMPS is allowed");
ok(targetAllowed("rtmp://a.rtmps.youtube.com/live2/x", ["youtube.com"]), "YouTube RTMP is allowed");
ok(!targetAllowed("rtmps://evil.example/live2/x", ["youtube.com"]), "another host is refused");
ok(!targetAllowed("rtmps://youtube.com.evil.example/live2/x", ["youtube.com"]), "a look-alike host is refused");
ok(!targetAllowed("https://a.youtube.com/x", ["youtube.com"]), "a non-RTMP scheme is refused");

// ── what goes to YouTube ───────────────────────────────────────────────────────────────────
{
  const a = ffmpegArgs("rtmps://a.rtmps.youtube.com/live2/k", {}).join(" ");
  ok(/-c:v libx264 .*-profile:v high/.test(a) && / -r 30 /.test(a) && /-fps_mode cfr/.test(a), "video: H.264 High, constant 30 fps");
  ok(/-g 60 -keyint_min 60 -sc_threshold 0/.test(a), "video: a keyframe every 2 s, never in between");
  ok(/-b:v 10000k -minrate 10000k -maxrate 10000k -bufsize 20000k/.test(a) && /nal-hrd=cbr/.test(a), "video: 10 Mbit/s CBR (YouTube's 1080p30 recommendation)");
  ok(!/zerolatency/.test(a) && /-bf 2/.test(a), "video: quality over latency (lookahead and B-frames kept)");
  ok(/-c:a aac -b:a 320k -ar 48000 -ac 2/.test(a), "audio: AAC 320 kbit/s, 48 kHz stereo");
  ok(/-f flv .* rtmps:\/\/a\.rtmps\.youtube\.com\/live2\/k$/.test(a), "FLV to the ticket's target, last");
}

// ── the picture's colour (see encode.mjs videoFilter / webmColour) ─────────────────────────────
{
  const a = ffmpegArgs("rtmps://a.rtmps.youtube.com/live2/k", {}, { range: "pc", matrix: "bt709" });
  const vf = a[a.indexOf("-vf") + 1];
  ok(a.filter((x) => x === "-vf").length === 1 && (vf.match(/scale=/g) || []).length === 1, "video: ONE filter chain, one scale (no double scaling)");
  ok(!/overlay|drawtext|movie=|\d+x\d+/.test(vf), "video: the relay never composites or resizes — the browser's canvas is the picture");
  ok(/scale=in_range=pc:out_range=tv:in_color_matrix=bt709:out_color_matrix=bt709/.test(vf), "video: a full-range picture is scaled to limited range once");
  ok(/setparams=range=tv:colorspace=bt709:color_primaries=bt709:color_trc=bt709/.test(vf), "video: frames tagged BT.709 limited");
  ok(/-color_range tv -colorspace bt709 -color_primaries bt709 -color_trc bt709/.test(a.join(" ")), "video: BT.709 limited range said in the H.264 VUI");
  ok(/scale=in_range=auto:out_range=tv:in_color_matrix=bt709/.test(videoFilter({})), "video: a WebM that says nothing → the decoder's range, Chrome's BT.709 matrix");
  ok(/-af aresample=async=1:first_pts=0,highpass=f=70,afftdn=nf=-22,.*alimiter=limit=0\.891:level=false -c:a aac/.test(a.join(" ")), "audio: gaps filled + realtime denoise, vocal EQ, compressor and −1 dBTP limiter");
  ok(audioFilter({ AUDIO_POSTPROC: "0" }) === "aresample=async=1:first_pts=0", "audio: postprocessing can be toggled off via AUDIO_POSTPROC=0");
  const withAsr = ffmpegArgs("rtmps://a.rtmps.youtube.com/live2/k", {}, {}, { asrPipe: true }).join(" ");
  ok(/pipe:3/.test(withAsr) && /rtmps:\/\/a\.rtmps\.youtube\.com\/live2\/k$/.test(withAsr), "audio: optional 16 kHz mono PCM ASR tee precedes the YouTube FLV output");
  // Matroska Colour (0x55B0) children: MatrixCoefficients 0x55B1, Range 0x55B9 — as Chrome writes them
  const hdr = (range, matrix) => Buffer.from([0x1a, 0x45, 0xdf, 0xa3, 0xe0, 0x55, 0xb0, 0x89, 0x55, 0xb1, 0x81, matrix, 0x55, 0xb9, 0x81, range, 0x55, 0xba, 0x81, 13]);
  ok(JSON.stringify(webmColour(hdr(2, 1))) === JSON.stringify({ range: "pc", matrix: "bt709" }), "WebM colour: full range, BT.709 (Chrome, software canvas)");
  ok(JSON.stringify(webmColour(hdr(1, 1))) === JSON.stringify({ range: "tv", matrix: "bt709" }), "WebM colour: limited range, BT.709 (Chrome, GPU canvas)");
  ok(webmColour(hdr(1, 6)).matrix === "bt601", "WebM colour: a BT.601 matrix is recognised (and converted)");
  ok(JSON.stringify(webmColour(Buffer.from([0x1a, 0x45, 0xdf, 0xa3, 0x55, 0xb9, 0x81, 2]))) === JSON.stringify({ range: "", matrix: "" }), "WebM colour: ids outside a Colour element are ignored");
  ok(JSON.stringify(webmColour(Buffer.alloc(0))) === JSON.stringify({ range: "", matrix: "" }), "WebM colour: nothing said → nothing assumed");
}

// ── realtime WPM tracker (150 WPM target) ───────────────────────────────────────────────────────
{
  ok(TARGET_WPM === 150, "WPM target is 150 words per minute");
  ok(countWords("  Hello,   world!  123  ... ") === 3, "countWords counts real words and numbers");
  const tr = new WpmTracker(60_000);
  const t0 = 1_000_000;
  // 10 words every 4 seconds = 150 WPM steady cruising speed
  let snap = tr.snapshot(t0);
  for (let i = 1; i <= 15; i++) {
    snap = tr.ingest("one two three four five six seven eight nine ten", true, t0 + i * 4000, 4000);
  }
  ok(snap.wpm === 150 && snap.wpm_avg === 150 && snap.zone === "target" && snap.delta === 0, `WPM tracker hits 150 WPM on steady 10w/4s speech (got ${snap.wpm})`);
  ok(paceZone(95) === "slow" && paceZone(150) === "target" && paceZone(205) === "fast", "paceZone classifies slow / target (150) / fast");
}

// ── end to end, when ffmpeg exists ─────────────────────────────────────────────────────────
await runNeonCChecks(ok);
await runWpmChecks(ok);

await wsAuthChecks();
await overlayFallbackChecks();

const have = spawnSync("ffmpeg", ["-version"]).status === 0;
if (!have) {
  console.log("SKIP  end-to-end (ffmpeg not installed)");
  finish();
} else {
  await e2e();
  finish();
}

function finish() {
  console.log(fails ? `\n✗ ${fails} FAILED` : "\n✓ ALL PASS");
  process.exit(fails ? 1 : 0);
}

function startIngestMock(ingest) {
  const hits = [];
  const server = http.createServer((req, res) => {
    const pathOnly = String(req.url || "/").split("?")[0];
    if (req.method !== "POST" || pathOnly !== "/wp-json/aq/v1/artacast/live/ingest") {
      res.writeHead(404); res.end("{}"); return;
    }
    const chunks = [];
    req.on("data", (c) => chunks.push(c));
    req.on("end", () => {
      const auth = req.headers.authorization || "";
      const raw = Buffer.concat(chunks).toString("utf8");
      hits.push({ auth, raw });
      if (auth !== `Bearer ${SECRET}`) {
        res.writeHead(401, { "content-type": "application/json" });
        res.end(JSON.stringify({ error: "unauthorized", message: "bad bearer" }));
        return;
      }
      let body = {};
      try { body = JSON.parse(raw || "{}"); } catch { /* not json */ }
      const id = Number(body.id || 0);
      const url = ingest.get(id);
      if (!url) {
        res.writeHead(404, { "content-type": "application/json" });
        res.end(JSON.stringify({ error: "not_found", message: "no ingest" }));
        return;
      }
      res.writeHead(200, { "content-type": "application/json", "cache-control": "no-store" });
      res.end(JSON.stringify({ ok: true, request_id: id, broadcast_id: "yt_b", stream_id: "yt_s", rtmps_url: url }));
    });
  });
  return new Promise((resolve) => {
    server.listen(0, "127.0.0.1", () => {
      const { port } = server.address();
      resolve({
        port,
        hits,
        base: `http://127.0.0.1:${port}/wp-json/aq/v1`,
        close: () => new Promise((r) => server.close(() => r())),
      });
    });
  });
}

/** Default env runs bare non-compositing ffmpeg; NEON_C_OVERLAY=1 falls back when canvas is unavailable and uses a per-connection FIFO when opted in. */
async function overlayFallbackChecks() {
  const startCase = async ({
    env,
    preflightOverlayCanvas,
    requestId = 77,
    sessions = new Map(),
    deferClose = false,
    readyTimeoutMs = 5000,
    fetchIngestUrl: fetchIngestImpl,
  }) => {
    const ws = new EventEmitter();
    ws.OPEN = 1;
    ws.readyState = 1;
    const closeCalls = [];
    let closedEmitted = false;
    const emitClose = () => {
      if (closedEmitted) return;
      closedEmitted = true;
      ws.readyState = 3;
      ws.emit("close");
    };
    let readyTimer = null;
    let readySettled = false;
    let settleReady;
    let rejectReady;
    const readyPromise = new Promise((resolve, reject) => {
      settleReady = (msg) => {
        if (readySettled) return;
        readySettled = true;
        if (readyTimer) { clearTimeout(readyTimer); readyTimer = null; }
        resolve(msg);
      };
      rejectReady = (err) => {
        if (readySettled) return;
        readySettled = true;
        if (readyTimer) { clearTimeout(readyTimer); readyTimer = null; }
        reject(err);
      };
    });
    ws.send = (raw) => {
      let msg = null;
      try { msg = JSON.parse(String(raw)); } catch { /* ignore non-JSON */ }
      if (msg?.t === "ready") settleReady(msg);
      else if (msg?.t === "error") {
        rejectReady(new Error(`startCase(requestId=${requestId}): relay replied error before ready: ${msg.message || String(raw)}`));
      }
    };
    ws.close = (code, reason) => {
      closeCalls.push({ code, reason });
      ws.readyState = 2;
      if (!deferClose) emitClose();
      rejectReady(new Error(`startCase(requestId=${requestId}): socket closed before ready (code=${code ?? ""}, reason=${reason ?? ""})`));
    };
    let spawnedArgs = null;
    const writtenChunks = [];
    const mockSpawn = (_cmd, args) => {
      spawnedArgs = args.slice();
      const ff = new EventEmitter();
      ff.stdin = new EventEmitter();
      ff.stdin.write = (chunk) => { writtenChunks.push(Buffer.from(chunk)); return true; };
      ff.stdin.end = () => {};
      ff.stderr = new EventEmitter();
      ff.stdio = [ff.stdin, null, ff.stderr];
      ff.kill = () => {};
      return ff;
    };
    const defaultFetchIngestUrl = async () => ({
      rtmpsUrl: "rtmps://a.rtmps.youtube.com/live2/test-key",
      requestId,
      roomId: 0,
      broadcastId: "b",
      streamId: "s",
      expectedSpeakers: null,
    });
    attachIngestConnection(ws, { headers: {}, socket: { remoteAddress: "127.0.0.1" } }, {
      secret: SECRET,
      env,
      preflightOverlayCanvas,
      targets: ["youtube.com"],
      sessions,
      fetchIngestUrl: fetchIngestImpl || defaultFetchIngestUrl,
      spawn: mockSpawn,
    });
    readyTimer = setTimeout(() => {
      emitClose();
      rejectReady(new Error(`startCase(requestId=${requestId}): timed out after ${readyTimeoutMs}ms waiting for {"t":"ready"}`));
    }, readyTimeoutMs);
    readyTimer.unref?.();
    const tk = sealTicket({ r: requestId, e: Math.floor(Date.now() / 1000) + 300 }, SECRET);
    ws.emit("message", Buffer.from(JSON.stringify({ t: "hello", ticket: tk, mime: "video/webm" })), false);
    await readyPromise;
    ws.emit("message", Buffer.from([0x1a, 0x45, 0xdf, 0xa3]), true);
    const args = spawnedArgs || [];
    const imgIdx = args.indexOf("image2pipe");
    const iIdx = imgIdx >= 0 ? args.indexOf("-i", imgIdx) : -1;
    const fifoPath = iIdx >= 0 ? args[iIdx + 1] : "";
    return {
      ws,
      args,
      fifoPath,
      closeCalls,
      writtenChunks,
      sendChunk: (buf) => ws.emit("message", buf, true),
      emitClose,
      close: () => ws.close(),
    };
  };

  let preflightCalls = 0;
  const bare = await startCase({
    env: {},
    preflightOverlayCanvas: () => { preflightCalls++; return { ok: true }; },
  });
  bare.close();
  ok(
    bare.args.length > 0 && !bare.args.includes("image2pipe") && !bare.args.includes("-filter_complex") && preflightCalls === 0,
    "attachIngestConnection: unset NEON_C_OVERLAY spawns bare non-compositing ffmpeg without touching overlay canvas",
  );

  let fallbackPreflightCalls = 0;
  const fallback = await startCase({
    env: { NEON_C_OVERLAY: "1" },
    preflightOverlayCanvas: () => {
      fallbackPreflightCalls++;
      return { ok: false, reason: "simulated missing @napi-rs/canvas" };
    },
  });
  fallback.close();
  ok(
    fallbackPreflightCalls === 1
      && fallback.args.length > 0
      && !fallback.args.includes("image2pipe")
      && !fallback.args.includes("-filter_complex"),
    "attachIngestConnection: NEON_C_OVERLAY=1 with unavailable @napi-rs/canvas falls back cleanly to non-overlay ffmpeg",
  );

  const overlayDir = mkdtempSync(path.join(os.tmpdir(), "aq-overlay-test-"));
  try {
    let optInPreflightCalls = 0;
    const optIn = await startCase({
      env: { NEON_C_OVERLAY: "1", NEON_C_OVERLAY_DIR: overlayDir },
      preflightOverlayCanvas: () => { optInPreflightCalls++; return { ok: true }; },
    });
    const existedBeforeClose = Boolean(optIn.fifoPath) && existsSync(optIn.fifoPath);
    optIn.close();
    const goneAfterClose = Boolean(optIn.fifoPath) && !existsSync(optIn.fifoPath);
    ok(
      optInPreflightCalls === 1
        && optIn.args.includes("image2pipe")
        && optIn.args.includes("-filter_complex")
        && optIn.fifoPath.startsWith(overlayDir)
        && existedBeforeClose
        && goneAfterClose,
      "attachIngestConnection: NEON_C_OVERLAY=1 with available canvas creates FIFO, adds overlay input/filter, and unlinks FIFO on close",
    );

    const conn1 = await startCase({
      env: { NEON_C_OVERLAY: "1", NEON_C_OVERLAY_DIR: overlayDir },
      preflightOverlayCanvas: () => ({ ok: true }),
      requestId: 77,
    });
    const conn2 = await startCase({
      env: { NEON_C_OVERLAY: "1", NEON_C_OVERLAY_DIR: overlayDir },
      preflightOverlayCanvas: () => ({ ok: true }),
      requestId: 77,
    });
    const distinctPaths = Boolean(conn1.fifoPath) && Boolean(conn2.fifoPath) && conn1.fifoPath !== conn2.fifoPath;
    conn1.close();
    const conn1UnlinkedOnlyOwn = !existsSync(conn1.fifoPath) && existsSync(conn2.fifoPath);
    conn2.close();
    const conn2Unlinked = !existsSync(conn2.fifoPath);
    ok(
      distinctPaths && conn1UnlinkedOnlyOwn && conn2Unlinked,
      "attachIngestConnection: two connections with the same rid get distinct FIFO paths and each unlinks only its own",
    );

    // Reconnect-replacement path: sharing the sessions Map replaces the first connection with
    // close(1000, "replaced"), and its delayed close cleanup must not unlink the replacement's
    // overlay FIFO or interrupt the replacement's streaming.
    const sharedSessions = new Map();
    const orig = await startCase({
      env: { NEON_C_OVERLAY: "1", NEON_C_OVERLAY_DIR: overlayDir },
      preflightOverlayCanvas: () => ({ ok: true }),
      requestId: 77,
      sessions: sharedSessions,
      deferClose: true,
    });
    const repl = await startCase({
      env: { NEON_C_OVERLAY: "1", NEON_C_OVERLAY_DIR: overlayDir },
      preflightOverlayCanvas: () => ({ ok: true }),
      requestId: 77,
      sessions: sharedSessions,
    });
    const replacedCloseOk = orig.closeCalls.length === 1
      && orig.closeCalls[0].code === 1000
      && orig.closeCalls[0].reason === "replaced";
    const replDistinctFifo = Boolean(orig.fifoPath)
      && Boolean(repl.fifoPath)
      && orig.fifoPath !== repl.fifoPath
      && existsSync(orig.fifoPath)
      && existsSync(repl.fifoPath);
    // Run the replaced connection's close cleanup AFTER the replacement has created its FIFO.
    orig.emitClose();
    const replFifoSurvived = !existsSync(orig.fifoPath) && existsSync(repl.fifoPath);
    const replOwnsSession = sharedSessions.get(77)?.ws === repl.ws;
    const chunksBefore = repl.writtenChunks.length;
    repl.sendChunk(Buffer.from([0x01, 0x02, 0x03, 0x04]));
    const replKeepsStreaming = repl.ws.readyState === repl.ws.OPEN
      && repl.writtenChunks.length === chunksBefore + 1
      && existsSync(repl.fifoPath);
    repl.close();
    const replCleanedUp = !existsSync(repl.fifoPath) && !sharedSessions.has(77);
    ok(
      replacedCloseOk && replDistinctFifo && replFifoSurvived && replOwnsSession && replKeepsStreaming && replCleanedUp,
      "attachIngestConnection: reconnect replacement closes prior socket (1000 'replaced'), preserves replacement FIFO across prior cleanup, and keeps streaming",
    );
  } finally {
    rmSync(overlayDir, { recursive: true, force: true });
  }

  // Event-driven handshake checks: startCase() waits for {"t":"ready"} even when fetchIngestUrl
  // takes longer than the old 15 ms sleep, and fails clearly when ready never arrives.
  const slow = await startCase({
    env: {},
    preflightOverlayCanvas: () => ({ ok: true }),
    fetchIngestUrl: async () => {
      await new Promise((r) => setTimeout(r, 30));
      return {
        rtmpsUrl: "rtmps://a.rtmps.youtube.com/live2/test-key",
        requestId: 77,
        roomId: 0,
        broadcastId: "b",
        streamId: "s",
        expectedSpeakers: null,
      };
    },
  });
  slow.close();
  ok(
    slow.args.length > 0 && !slow.args.includes("image2pipe"),
    "startCase: waits for {'t':'ready'} even when ingest handshake takes >15 ms",
  );

  let timeoutErr = null;
  try {
    await startCase({
      env: {},
      preflightOverlayCanvas: () => ({ ok: true }),
      readyTimeoutMs: 25,
      fetchIngestUrl: () => new Promise(() => {}),
    });
  } catch (err) {
    timeoutErr = err;
  }
  ok(
    timeoutErr instanceof Error && /timed out after 25ms waiting for \{"t":"ready"\}/.test(timeoutErr.message),
    "startCase: rejects with a clear timeout error if {'t':'ready'} never arrives",
  );
}

/** Bare request ids, expired tickets, and CastRelay::run_checks() secret probes never fetch an ingest URL or spawn ffmpeg. Runs without ffmpeg. */
async function wsAuthChecks() {
  // Direct in-process spy check on attachIngestConnection: proves probe never fetches ingest or spawns ffmpeg.
  {
    let fetchCalls = 0;
    let spawnCalls = 0;
    const runProbe = async (helloPayload, relaySecret = SECRET) => {
      const ws = new EventEmitter();
      ws.OPEN = 1;
      ws.readyState = 1;
      const sent = [];
      ws.send = (raw) => { sent.push(JSON.parse(String(raw))); };
      ws.close = () => { ws.readyState = 3; ws.emit("close"); };
      attachIngestConnection(ws, { headers: {}, socket: { remoteAddress: "127.0.0.1" } }, {
        secret: relaySecret,
        targets: ["youtube.com"],
        sessions: new Map(),
        fetchIngestUrl: async () => { fetchCalls++; throw new Error("unexpected fetchIngestUrl"); },
        spawn: () => { spawnCalls++; throw new Error("unexpected spawn"); },
      });
      ws.emit("message", Buffer.from(JSON.stringify(helloPayload)), false);
      await new Promise((r) => setImmediate(r));
      return sent;
    };
    const nowSec = Math.floor(Date.now() / 1000);
    const probeMsg = { t: "hello", mime: "check", ticket: sealTicket({ u: "rtmps://relay-check.invalid/live2/probe", r: 0, e: nowSec + 300 }, SECRET) };
    const matched = await runProbe(probeMsg, SECRET);
    ok(matched.some((m) => m.t === "error" && /does not forward/i.test(m.message)), "attachIngestConnection: valid CastRelay::run_checks() probe replies 'does not forward'");
    const mismatched = await runProbe(probeMsg, SECRET + "x");
    ok(mismatched.some((m) => m.t === "error" && /not valid/i.test(m.message) && !/does not forward/i.test(m.message)), "attachIngestConnection: wrong-secret probe replies 'not valid'");
    ok(fetchCalls === 0 && spawnCalls === 0, "attachIngestConnection: pre-show probe never calls fetchIngestUrl or spawns ffmpeg");
  }

  const PORT = await freePort();
  const ingest = new Map();
  const wp = await startIngestMock(ingest);
  const relay = spawn(process.execPath, [path.join(here, "server.mjs")], {
    env: { ...process.env, PORT: String(PORT), CAST_LIVE_RELAY_SECRET: SECRET, WP_API_BASE: wp.base, ALLOWED_TARGET_HOSTS: "127.0.0.1" },
    stdio: ["ignore", "pipe", "pipe"],
  });
  let relayLog = "";
  relay.stdout.on("data", (d) => { relayLog += String(d); });
  relay.stderr.on("data", (d) => { relayLog += String(d); });
  const up = await waitHealthy(PORT, 20000);
  ok(up, "the relay answers /healthz for the auth checks");
  if (!up) { console.log(relayLog.slice(-800)); relay.kill("SIGKILL"); await wp.close(); return; }
  const once = (payload, headers) => new Promise((resolve) => {
    const ws = new WebSocket(`ws://127.0.0.1:${PORT}/ingest`, headers ? { headers } : undefined);
    const got = [];
    ws.on("open", () => ws.send(JSON.stringify(payload)));
    ws.on("message", (d) => { try { got.push(JSON.parse(String(d))); } catch { /* ignore */ } });
    ws.on("close", () => resolve(got));
    ws.on("error", () => resolve(got));
  });
  const before = wp.hits.length;
  const bare = await once({ t: "hello", request_id: 42 });
  ok(bare.some((m) => m.t === "error") && wp.hits.length === before, "a bare request id without a ticket or bearer is rejected before any ingest fetch");
  const expired = await once({ t: "hello", ticket: sealTicket({ r: 42, e: Math.floor(Date.now() / 1000) - 60 }, SECRET) });
  ok(expired.some((m) => m.t === "error" && /expired/.test(m.message)) && wp.hits.length === before, "an expired ticket is rejected before fetchIngestUrl is called");

  // CastRelay::run_checks() pre-show secret probe cross-contract checks over real WebSocket.
  const future = Math.floor(Date.now() / 1000) + 300;
  const probeOk = await once({
    t: "hello",
    mime: "check",
    ticket: sealTicket({ u: "rtmps://relay-check.invalid/live2/probe", r: 0, e: future }, SECRET),
  });
  ok(probeOk.some((m) => m.t === "error" && /does not forward/i.test(m.message)) && wp.hits.length === before, "CastRelay probe with matching secret replies 'does not forward' without fetching ingest");
  const probeBad = await once({
    t: "hello",
    mime: "check",
    ticket: sealTicket({ u: "rtmps://relay-check.invalid/live2/probe", r: 0, e: future }, SECRET + "x"),
  });
  ok(probeBad.some((m) => m.t === "error" && /not valid/i.test(m.message) && !/does not forward/i.test(m.message)) && wp.hits.length === before, "CastRelay probe with wrong secret replies 'not valid'");
  const probeExp = await once({
    t: "hello",
    mime: "check",
    ticket: sealTicket({ u: "rtmps://relay-check.invalid/live2/probe", r: 0, e: Math.floor(Date.now() / 1000) - 60 }, SECRET),
  });
  ok(probeExp.some((m) => m.t === "error" && /expired/i.test(m.message) && !/does not forward/i.test(m.message)) && wp.hits.length === before, "CastRelay probe with expired ticket replies 'expired'");
  const zeroAllowed = await once({
    t: "hello",
    mime: "video/webm",
    ticket: sealTicket({ u: "rtmp://127.0.0.1:1935/live2/probe", r: 0, e: future }, SECRET),
  });
  ok(zeroAllowed.some((m) => m.t === "error" && /not valid/i.test(m.message)) && wp.hits.length === before, "a non-check r=0 ticket with an allowed target is still rejected as not valid");

  // PHP CastLive::seal → live server.mjs WebSocket cross-contract probe.
  const phpProbe = spawnSync("php", ["-r", `
    define('ABSPATH', '/'); function wp_json_encode($v){return json_encode($v, JSON_UNESCAPED_SLASHES);}
    function wp_strip_all_tags($s){return strip_tags($s);} function home_url($p=''){return 'https://artaquest.com'.$p;}
    require '${path.join(here, "../../wp-content/plugins/aquest/src/CastLive.php")}';
    $p = ['u'=>'rtmps://relay-check.invalid/live2/probe','r'=>0,'e'=>time()+300];
    echo json_encode([
      'good' => AQ\\CastLive::seal($p, '${SECRET}'),
      'bad'  => AQ\\CastLive::seal($p, '${SECRET}x'),
    ]);
  `], { encoding: "utf8" });
  if (phpProbe.status === 0 && phpProbe.stdout) {
    const sealed = JSON.parse(phpProbe.stdout.trim());
    const wpGood = await once({ t: "hello", mime: "check", ticket: sealed.good });
    ok(wpGood.some((m) => m.t === "error" && /does not forward/i.test(m.message)) && wp.hits.length === before, "PHP CastLive::seal probe with matching secret passes relay secret check");
    const wpBad = await once({ t: "hello", mime: "check", ticket: sealed.bad });
    ok(wpBad.some((m) => m.t === "error" && /not valid/i.test(m.message)) && wp.hits.length === before, "PHP CastLive::seal probe with wrong secret fails with 'not valid'");
  } else {
    console.log("SKIP  PHP CastLive::seal probe cross-check (php not installed)");
  }

  relay.kill("SIGTERM");
  await wp.close();
}

async function e2e() {
  // Free ports from the OS, never fixed ones: another run of this test (another worker, a build)
  // may be on the same machine at the same time.
  const PORT = await freePort(), RTMP = await freePort(), SELFTEST_RTMP = await freePort();
  const ingest = new Map();
  const wp = await startIngestMock(ingest);
  // 1. a WebM like MediaRecorder writes: VP8 + Opus, 3 seconds.
  const webm = spawnSync("ffmpeg", ["-hide_banner", "-loglevel", "error", "-f", "lavfi", "-i", "testsrc2=size=1920x1080:rate=30", "-f", "lavfi", "-i", "sine=frequency=440:sample_rate=48000",
    "-t", "4", "-c:v", "libvpx", "-deadline", "realtime", "-cpu-used", "8", "-b:v", "8M", "-c:a", "libopus", "-ac", "2", "-b:a", "256k", "-f", "webm", "pipe:1"], { maxBuffer: 64 * 1024 * 1024 });
  ok(webm.status === 0 && webm.stdout.length > 10000, "test WebM generated");
  // 2. a local RTMP listener standing in for YouTube: counts the frames it receives.
  const sink = spawn("ffmpeg", ["-hide_banner", "-loglevel", "info", "-listen", "1", "-timeout", "20", "-i", `rtmp://127.0.0.1:${RTMP}/live2/secret-key`, "-f", "null", "-"], { stdio: ["ignore", "ignore", "pipe"] });
  let sinkLog = "";
  sink.stderr.on("data", (d) => { sinkLog += String(d); });
  // 3. the relay, allowed to forward to 127.0.0.1 for the test (default env: NEON_C_OVERLAY unset).
  const relayEnv = { ...process.env, PORT: String(PORT), SELFTEST_RTMP_PORT: String(SELFTEST_RTMP), CAST_LIVE_RELAY_SECRET: SECRET, WP_API_BASE: wp.base, ALLOWED_TARGET_HOSTS: "127.0.0.1" };
  delete relayEnv.NEON_C_OVERLAY;
  const relay = spawn(process.execPath, [path.join(here, "server.mjs")], {
    env: relayEnv, stdio: ["ignore", "pipe", "pipe"],
  });
  let relayLog = "";
  relay.stdout.on("data", (d) => { relayLog += String(d); });
  relay.stderr.on("data", (d) => { relayLog += String(d); });
  // Ready when /healthz answers — retried, not a fixed sleep (a busy machine starts node slowly).
  const up = await waitHealthy(PORT, 20000);
  ok(up, "the relay answers /healthz");
  if (!up) { console.log(relayLog.slice(-800)); relay.kill("SIGKILL"); try { sink.kill("SIGKILL"); } catch { /* gone */ } return; }

  const send = (ticket) => new Promise((resolve) => {
    const ws = new WebSocket(`ws://127.0.0.1:${PORT}/ingest`);
    const got = [];
    ws.on("open", () => ws.send(JSON.stringify({ t: "hello", ticket, mime: "video/webm;codecs=vp8,opus" })));
    ws.on("message", (d) => {
      const m = JSON.parse(String(d)); got.push(m);
      if (m.t === "ready") {
        const buf = webm.stdout; let i = 0;
        const step = () => {
          if (i >= buf.length) { setTimeout(() => ws.close(1000, "end"), 500); return; }
          ws.send(buf.subarray(i, i + 32768)); i += 32768; setTimeout(step, 20);
        };
        step();
      }
    });
    ws.on("close", () => resolve(got));
    ws.on("error", () => resolve(got));
  });

  const bad = await send("not-a-ticket");
  ok(bad.some((m) => m.t === "error"), "a bad ticket is refused with a reason");
  ingest.set(2, "rtmps://evil.example/live2/k");
  const foreign = await send(sealTicket({ r: 2, e: 2000000000 }, SECRET));
  ok(foreign.some((m) => m.t === "error" && /does not forward/.test(m.message)), "a foreign ingest is refused");
  const hitsBefore = wp.hits.length;
  const expired = await send(sealTicket({ r: 3, e: 1000 }, SECRET));
  ok(expired.some((m) => m.t === "error" && /expired/.test(m.message)), "an expired ticket is refused");
  ok(wp.hits.length === hitsBefore, "an expired ticket never asks WordPress for the ingest URL");
  ingest.set(1, `rtmp://127.0.0.1:${RTMP}/live2/secret-key`);
  const good = await send(sealTicket({ r: 1, e: Math.floor(Date.now() / 1000) + 600 }, SECRET));
  ok(good.some((m) => m.t === "ready"), "a valid ticket is accepted");
  await new Promise((r) => { const t = setTimeout(r, 12000); sink.on("exit", () => { clearTimeout(t); r(); }); });
  const frames = Number((sinkLog.match(/frame=\s*(\d+)/g) || []).pop()?.replace(/\D/g, "") || 0);
  ok(frames >= 30, `the stand-in for YouTube received the stream (${frames} frames, H.264 over RTMP)`);
  ok(/Video: h264 \(High\)/.test(sinkLog) && /1920x1080/.test(sinkLog) && /30 fps/.test(sinkLog), "re-encoded to H.264 High, 1920×1080, 30 fps");
  ok(/Audio: aac.*48000 Hz, stereo/.test(sinkLog), "audio arrives as AAC 48 kHz stereo");
  const sp = (relayLog.match(/speed=\s*([\d.]+)x/g) || []).pop();
  if (sp) console.log(`INFO  relay encoder speed on this machine: ${sp}`);
  ok(!/secret-key/.test(relayLog), "the stream key never appears in the relay's log");

  // The pre-episode self-test WordPress runs (AQ\CastRelay): a sealed {s:"selftest"} ticket runs a
  // short synthetic 1080p30 encode on the relay and answers with the frame count.
  const ask = (ticket) => new Promise((resolve) => {
    const ws = new WebSocket(`ws://127.0.0.1:${PORT}/ingest`, { origin: "https://artaquest.com" });
    let got = null;
    ws.on("open", () => ws.send(JSON.stringify({ t: "selftest", ticket })));
    ws.on("message", (d) => { const m = JSON.parse(String(d)); if (m.t !== "stats") got = m; });
    ws.on("close", () => resolve(got));
    ws.on("error", () => resolve(got));
  });
  const stBad = await ask(sealTicket({ s: "selftest", e: Math.floor(Date.now() / 1000) + 60 }, SECRET + "x"));
  ok(stBad?.t === "error" && /not valid/.test(stBad.message), "a self-test with the wrong secret is refused");
  const stOld = await ask(sealTicket({ s: "selftest", e: 1000 }, SECRET));
  ok(stOld?.t === "error" && /expired/.test(stOld.message), "an expired self-test ticket is refused");
  const st = await ask(sealTicket({ s: "selftest", e: Math.floor(Date.now() / 1000) + 60 }, SECRET));
  ok(st?.t === "selftest" && st.expected === 240 && st.frames > 0 && st.h264_1080p, `the self-test ran: ${st?.frames}/${st?.expected} frames, encode ${st?.encode_s}s (${st?.note})`);
  if (st && !st.ok) console.log("INFO  this machine could not hold 1080p30 in real time — the CI runner is not the relay VM");
  ok(st?.bt709 === true, "the self-test checks the stream is tagged BT.709 limited range");

  // The brand's colours through the whole relay, pixel for pixel: a picture of patches in every
  // palette colour (src/lib/cast-brand.ts C), sent the way each kind of host machine sends it, must
  // reach the stand-in for YouTube as BT.709 limited range with every patch within 4 levels.
  for (const [codec, range] of [["libvpx", "pc"], ["libvpx", "tv"], ["libx264", "pc"]]) await colourCase(PORT, codec, range, ingest);
  relay.kill("SIGTERM"); try { sink.kill("SIGKILL"); } catch { /* gone */ }
  await wp.close();
}

/** The palette the frame is drawn in — read from the app's brand module, so a palette change is
 *  tested as shipped; the Orbit v2 values if the web app is not beside this folder. */
function brandPalette() {
  try {
    const src = readFileSync(path.join(here, "../../artaquest-web/src/lib/cast-brand.ts"), "utf8");
    const block = /export const C = \{([\s\S]*?)\} as const/.exec(src)?.[1] || "";
    const hex = [...new Set([...block.matchAll(/"#([0-9A-Fa-f]{6})"/g)].map((m) => m[1].toUpperCase()))];
    if (hex.length >= 6) return hex;
  } catch { /* fall through */ }
  return ["0D0D0F", "161619", "202024", "2A2A31", "F4F4F5", "A6A8B0", "8B8E98", "FFA642", "42A6FF", "A642FF"];
}

async function colourCase(PORT, codec, range, ingest) {
  const pal = ["000000", "FFFFFF", ...brandPalette()];
  const W = 1920, H = 1080, cols = 6, cell = 300, rows = Math.ceil(pal.length / cols);
  const rgb = Buffer.alloc(W * H * 3, 0x0d);
  const centre = (i) => [40 + (i % cols) * (cell + 10) + cell / 2, 40 + Math.floor(i / cols) * (cell + 10) + cell / 2];
  pal.forEach((h, i) => {
    const [cx, cy] = centre(i), v = [0, 2, 4].map((k) => parseInt(h.slice(k, k + 2), 16));
    for (let y = cy - cell / 2; y < cy + cell / 2; y++) for (let x = cx - cell / 2; x < cx + cell / 2; x++) rgb.set(v, (y * W + x) * 3);
  });
  void rows;
  const enc = codec === "libvpx" ? ["-c:v", "libvpx", "-deadline", "realtime", "-cpu-used", "8", "-b:v", "8M"] : ["-c:v", "libx264", "-preset", "ultrafast", "-b:v", "8M"];
  // as Chrome writes it: BT.709 matrix, the range of the machine's canvas path, sRGB transfer when full
  const tags = ["-color_range", range, "-colorspace", "bt709", "-color_primaries", "bt709", "-color_trc", range === "pc" ? "iec61966-2-1" : "bt709"];
  const webm = spawnSync("ffmpeg", ["-hide_banner", "-loglevel", "error", "-f", "rawvideo", "-pix_fmt", "rgb24", "-s", `${W}x${H}`, "-framerate", "30", "-i", "pipe:0",
    "-f", "lavfi", "-i", "sine=frequency=440:sample_rate=48000", "-vf", `loop=89:1:0,scale=out_range=${range}:out_color_matrix=bt709,format=yuv420p`, "-t", "3",
    ...enc, ...tags, "-c:a", "libopus", "-ac", "2", "-f", codec === "libvpx" ? "webm" : "matroska", "pipe:1"], { input: rgb, maxBuffer: 64 * 1024 * 1024 });
  const label = `${codec === "libvpx" ? "VP8" : "H.264"} ${range === "pc" ? "full" : "limited"} range`;
  if (webm.status !== 0) { ok(false, `colour (${label}): test WebM generated — ${String(webm.stderr).slice(0, 200)}`); return; }
  ok(webmColour(webm.stdout.subarray(0, 65536)).range === range, `colour (${label}): the relay reads the range from the WebM header`);
  const RTMP = await freePort();
  const rid = 50 + (RTMP % 1000);
  ingest.set(rid, `rtmp://127.0.0.1:${RTMP}/live2/c`);
  const file = path.join(os.tmpdir(), `relay-colour-${process.pid}-${RTMP}.flv`);
  const sink = spawn("ffmpeg", ["-hide_banner", "-loglevel", "info", "-listen", "1", "-timeout", "20", "-i", `rtmp://127.0.0.1:${RTMP}/live2/c`, "-c", "copy", "-y", file], { stdio: ["ignore", "ignore", "pipe"] });
  let log = ""; sink.stderr.on("data", (d) => { log += String(d); });
  await new Promise((r) => setTimeout(r, 400));
  await new Promise((resolve) => {
    const ws = new WebSocket(`ws://127.0.0.1:${PORT}/ingest`);
    ws.on("open", () => ws.send(JSON.stringify({ t: "hello", ticket: sealTicket({ r: rid, e: Math.floor(Date.now() / 1000) + 600 }, SECRET), mime: "video/webm" })));
    ws.on("message", (d) => {
      if (JSON.parse(String(d)).t !== "ready") return;
      const buf = webm.stdout; let i = 0;
      const step = () => { if (i >= buf.length) { setTimeout(() => ws.close(1000, "end"), 500); return; } ws.send(buf.subarray(i, i + 65536)); i += 65536; setTimeout(step, 15); };
      step();
    });
    ws.on("close", resolve); ws.on("error", resolve);
  });
  await new Promise((r) => { const t = setTimeout(r, 15000); sink.on("exit", () => { clearTimeout(t); r(); }); });
  ok(/Video: h264 \(High\), yuv420p\(tv, bt709[,)]/.test(log), `colour (${label}): YouTube gets H.264 tagged BT.709 limited range`);
  // decode as any player does with that tag: BT.709, limited range
  const dec = spawnSync("ffmpeg", ["-hide_banner", "-loglevel", "error", "-i", file, "-vf", "select=eq(n\\,45),scale=in_color_matrix=bt709:in_range=tv:out_range=pc:flags=accurate_rnd+full_chroma_int,format=rgb24", "-frames:v", "1", "-f", "rawvideo", "pipe:1"], { maxBuffer: 16 * 1024 * 1024 });
  try { rmSync(file, { force: true }); } catch { /* fine */ }
  if (dec.stdout.length !== W * H * 3) { ok(false, `colour (${label}): a frame decoded`); return; }
  let worst = 0, at = "";
  pal.forEach((h, i) => {
    const [cx, cy] = centre(i), want = [0, 2, 4].map((k) => parseInt(h.slice(k, k + 2), 16));
    const sum = [0, 0, 0]; let n = 0;
    for (let y = cy - 60; y < cy + 60; y += 4) for (let x = cx - 60; x < cx + 60; x += 4) { for (let k = 0; k < 3; k++) sum[k] += dec.stdout[(y * W + x) * 3 + k]; n++; }
    const d = Math.max(...sum.map((v, k) => Math.abs(v / n - want[k])));
    if (d > worst) { worst = d; at = `#${h} → rgb(${sum.map((v) => Math.round(v / n)).join(",")})`; }
  });
  ok(worst <= 4, `colour (${label}): every brand colour within 4 levels on air (worst ${worst.toFixed(1)}: ${at})`);
}

function freePort() {
  return new Promise((resolve, reject) => {
    const srv = net.createServer();
    srv.unref();
    srv.on("error", reject);
    srv.listen(0, "127.0.0.1", () => { const { port } = srv.address(); srv.close(() => resolve(port)); });
  });
}

async function waitHealthy(port, ms) {
  const until = Date.now() + ms;
  while (Date.now() < until) {
    const okNow = await new Promise((resolve) => {
      const req = http.get({ host: "127.0.0.1", port, path: "/healthz", timeout: 1000 }, (res) => { res.resume(); resolve(res.statusCode === 200); });
      req.on("error", () => resolve(false));
      req.on("timeout", () => { req.destroy(); resolve(false); });
    });
    if (okNow) return true;
    await new Promise((r) => setTimeout(r, 150));
  }
  return false;
}
