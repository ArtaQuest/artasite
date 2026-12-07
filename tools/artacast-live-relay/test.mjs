// node test.mjs — the ticket format against the WordPress side, the target allow-list, and (when
// ffmpeg is installed) one end-to-end run: WebM chunks over the WebSocket → the relay → ffmpeg →
// a local RTMP listener standing in for YouTube.
import { spawn, spawnSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import path from "node:path";
import WebSocket from "ws";
import { openTicket, sealTicket, targetAllowed } from "./ticket.mjs";
import { ffmpegArgs } from "./encode.mjs";

let fails = 0;
const ok = (c, label) => { console.log(`${c ? "PASS" : "FAIL"}  ${label}`); if (!c) fails++; };
const here = path.dirname(fileURLToPath(import.meta.url));
const SECRET = "test-secret-".repeat(4);

// ── the ticket ─────────────────────────────────────────────────────────────────────────────
const payload = { u: "rtmps://a.rtmps.youtube.com/live2/abcd-efgh", r: 7, e: 2000000000 };
const t = sealTicket(payload, SECRET);
ok(JSON.stringify(openTicket(t, SECRET)) === JSON.stringify(payload), "a sealed ticket opens");
ok(openTicket(t, SECRET + "x") === null, "the wrong secret is refused");
ok(openTicket(t.slice(0, -2) + (t.endsWith("A") ? "B" : "A") + t.slice(-1), SECRET) === null, "a tampered ticket is refused");
ok(openTicket("junk", SECRET) === null, "junk is refused");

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
ok(targetAllowed("rtmp://a.rtmp.youtube.com/live2/x", ["youtube.com"]), "YouTube RTMP is allowed");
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

// ── end to end, when ffmpeg exists ─────────────────────────────────────────────────────────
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

async function e2e() {
  const PORT = 18790, RTMP = 19350;
  // 1. a WebM like MediaRecorder writes: VP8 + Opus, 3 seconds.
  const webm = spawnSync("ffmpeg", ["-hide_banner", "-loglevel", "error", "-f", "lavfi", "-i", "testsrc2=size=1920x1080:rate=30", "-f", "lavfi", "-i", "sine=frequency=440:sample_rate=48000",
    "-t", "4", "-c:v", "libvpx", "-deadline", "realtime", "-cpu-used", "8", "-b:v", "8M", "-c:a", "libopus", "-ac", "2", "-b:a", "256k", "-f", "webm", "pipe:1"], { maxBuffer: 64 * 1024 * 1024 });
  ok(webm.status === 0 && webm.stdout.length > 10000, "test WebM generated");
  // 2. a local RTMP listener standing in for YouTube: counts the frames it receives.
  const sink = spawn("ffmpeg", ["-hide_banner", "-loglevel", "info", "-listen", "1", "-timeout", "20", "-i", `rtmp://127.0.0.1:${RTMP}/live2/secret-key`, "-f", "null", "-"], { stdio: ["ignore", "ignore", "pipe"] });
  let sinkLog = "";
  sink.stderr.on("data", (d) => { sinkLog += String(d); });
  // 3. the relay, allowed to forward to 127.0.0.1 for the test.
  const relay = spawn(process.execPath, [path.join(here, "server.mjs")], {
    env: { ...process.env, PORT: String(PORT), CAST_LIVE_RELAY_SECRET: SECRET, ALLOWED_TARGET_HOSTS: "127.0.0.1" }, stdio: ["ignore", "pipe", "pipe"],
  });
  let relayLog = "";
  relay.stdout.on("data", (d) => { relayLog += String(d); });
  relay.stderr.on("data", (d) => { relayLog += String(d); });
  await new Promise((r) => setTimeout(r, 1200));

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
  const foreign = await send(sealTicket({ u: "rtmps://evil.example/live2/k", r: 2, e: 2000000000 }, SECRET));
  ok(foreign.some((m) => m.t === "error" && /does not forward/.test(m.message)), "a foreign ingest is refused");
  const expired = await send(sealTicket({ u: `rtmp://127.0.0.1:${RTMP}/live2/secret-key`, r: 3, e: 1000 }, SECRET));
  ok(expired.some((m) => m.t === "error" && /expired/.test(m.message)), "an expired ticket is refused");
  const good = await send(sealTicket({ u: `rtmp://127.0.0.1:${RTMP}/live2/secret-key`, r: 1, e: Math.floor(Date.now() / 1000) + 600 }, SECRET));
  ok(good.some((m) => m.t === "ready"), "a valid ticket is accepted");
  await new Promise((r) => { const t = setTimeout(r, 12000); sink.on("exit", () => { clearTimeout(t); r(); }); });
  const frames = Number((sinkLog.match(/frame=\s*(\d+)/g) || []).pop()?.replace(/\D/g, "") || 0);
  ok(frames >= 30, `the stand-in for YouTube received the stream (${frames} frames, H.264 over RTMP)`);
  ok(/Video: h264 \(High\)/.test(sinkLog) && /1920x1080/.test(sinkLog) && /30 fps/.test(sinkLog), "re-encoded to H.264 High, 1920×1080, 30 fps");
  ok(/Audio: aac.*48000 Hz, stereo/.test(sinkLog), "audio arrives as AAC 48 kHz stereo");
  const sp = (relayLog.match(/speed=\s*([\d.]+)x/g) || []).pop();
  if (sp) console.log(`INFO  relay encoder speed on this machine: ${sp}`);
  ok(!/secret-key/.test(relayLog), "the stream key never appears in the relay's log");
  relay.kill("SIGTERM"); try { sink.kill("SIGKILL"); } catch { /* gone */ }
}
