// ArtaCast Live relay — see README.md.
//
// The host's browser opens a WebSocket here, sends {"t":"hello","ticket":…,"mime":…}, waits for
// {"t":"ready"}, then streams WebM chunks (MediaRecorder output). Each connection gets one ffmpeg
// that re-encodes to H.264/AAC (constant keyframe interval, as YouTube requires) and pushes FLV
// over RTMPS to the ingest address sealed inside the ticket. The stream key is never logged.
import http from "node:http";
import { spawn } from "node:child_process";
import { WebSocketServer } from "ws";
import { openTicket, targetAllowed } from "./ticket.mjs";

const PORT = Number(process.env.PORT || 8790);
const SECRET = process.env.CAST_LIVE_RELAY_SECRET || "";
const FFMPEG = process.env.FFMPEG || "ffmpeg";
const MAX_STREAMS = Number(process.env.MAX_STREAMS || 3);
const ORIGINS = (process.env.ALLOWED_ORIGINS || "https://artaquest.com,https://www.artaquest.com").split(",").map((s) => s.trim()).filter(Boolean);
const TARGETS = (process.env.ALLOWED_TARGET_HOSTS || "youtube.com").split(",").map((s) => s.trim().toLowerCase()).filter(Boolean);
const VIDEO_KBPS = Number(process.env.VIDEO_KBPS || 4500);
const MAX_CHUNK = 8 * 1024 * 1024;

if (SECRET.length < 32) {
  console.error("CAST_LIVE_RELAY_SECRET must be set (32+ characters, the same value as in the WordPress vault).");
  process.exit(1);
}

const log = (...a) => console.log(new Date().toISOString(), ...a);
/** Never print a stream key: rtmps://host/app/<key> → rtmps://host/app/••• */
const redact = (url) => String(url).replace(/(rtmps?:\/\/[^/]+\/[^/]+\/).+$/i, "$1•••");

/** request id → the live session, so a reconnect for the same episode replaces the old one. */
const sessions = new Map();

export function ffmpegArgs(target) {
  const kbps = VIDEO_KBPS;
  return [
    "-hide_banner", "-loglevel", "warning",
    "-fflags", "+genpts", "-thread_queue_size", "1024",
    "-i", "pipe:0",
    "-map", "0:v:0", "-map", "0:a:0?",
    "-c:v", "libx264", "-preset", "veryfast", "-tune", "zerolatency", "-profile:v", "high",
    "-pix_fmt", "yuv420p", "-r", "30", "-g", "60", "-keyint_min", "60", "-sc_threshold", "0",
    "-b:v", `${kbps}k`, "-maxrate", `${kbps}k`, "-bufsize", `${kbps * 2}k`,
    "-c:a", "aac", "-b:a", "160k", "-ar", "48000", "-ac", "2",
    "-f", "flv", "-flvflags", "no_duration_filesize", target,
  ];
}

const server = http.createServer((req, res) => {
  if (req.url === "/healthz") {
    res.writeHead(200, { "content-type": "application/json", "cache-control": "no-store" });
    res.end(JSON.stringify({ ok: true, streams: sessions.size, max: MAX_STREAMS }));
    return;
  }
  res.writeHead(404); res.end();
});

const wss = new WebSocketServer({
  server, path: "/ingest", maxPayload: MAX_CHUNK,
  verifyClient: ({ origin }) => !origin || ORIGINS.includes(origin) || ORIGINS.includes("*"),
});

wss.on("connection", (ws, req) => {
  const ip = req.headers["x-forwarded-for"] || req.socket.remoteAddress;
  let ff = null;
  let rid = 0;
  let bytes = 0, lastBytes = 0, lastAt = Date.now();
  let statsTimer = null;
  const say = (o) => { try { ws.send(JSON.stringify(o)); } catch { /* closed */ } };
  const bail = (message) => { say({ t: "error", message }); try { ws.close(1011, message.slice(0, 120)); } catch { /* closed */ } };
  const hello = setTimeout(() => bail("No ticket within 10 seconds."), 10000);

  const end = () => {
    clearTimeout(hello);
    if (statsTimer) clearInterval(statsTimer);
    if (ff) { try { ff.stdin.end(); } catch { /* gone */ } const p = ff; setTimeout(() => { try { p.kill("SIGINT"); } catch { /* gone */ } }, 4000); ff = null; }
    if (rid && sessions.get(rid)?.ws === ws) sessions.delete(rid);
  };

  ws.on("message", (data, isBinary) => {
    if (!isBinary) {
      if (ff) return; // one hello per connection
      let m;
      try { m = JSON.parse(String(data)); } catch { bail("Bad hello."); return; }
      if (m?.t !== "hello") { bail("Bad hello."); return; }
      const tk = openTicket(m.ticket, SECRET);
      if (!tk || typeof tk.u !== "string") { bail("This ticket is not valid — press Go live again."); return; }
      if (!(Number(tk.e) > Date.now() / 1000)) { bail("This ticket has expired — press Go live again."); return; }
      if (!targetAllowed(tk.u, TARGETS)) { bail("This ticket names an ingest the relay does not forward to."); return; }
      rid = Number(tk.r) || 0;
      const prev = sessions.get(rid);
      if (prev) { log(`request ${rid}: replaced by a new connection`); try { prev.ws.close(1000, "replaced"); } catch { /* gone */ } }
      if (!prev && sessions.size >= MAX_STREAMS) { bail("The relay is at capacity — try again in a minute."); return; }
      clearTimeout(hello);
      log(`request ${rid}: start from ${ip} → ${redact(tk.u)} (${String(m.mime || "").slice(0, 40)})`);
      ff = spawn(FFMPEG, ffmpegArgs(tk.u), { stdio: ["pipe", "ignore", "pipe"] });
      sessions.set(rid, { ws, ff, at: Date.now() });
      ff.stderr.on("data", (d) => { const s = String(d).trim(); if (s) log(`request ${rid}: ffmpeg: ${redact(s).slice(0, 300)}`); });
      ff.stdin.on("error", () => { /* ffmpeg went away; its exit says why */ });
      ff.on("exit", (code, sig) => {
        log(`request ${rid}: ffmpeg exited (${code ?? sig})`);
        if (ws.readyState === ws.OPEN) bail(code === 0 ? "The stream ended." : "The relay lost the connection to YouTube.");
      });
      statsTimer = setInterval(() => {
        const now = Date.now();
        say({ t: "stats", kbps: ((bytes - lastBytes) * 8) / Math.max(1, now - lastAt), s: Math.round((now - (sessions.get(rid)?.at || now)) / 1000) });
        lastBytes = bytes; lastAt = now;
      }, 5000);
      say({ t: "ready" });
      return;
    }
    if (!ff) { bail("Send the ticket first."); return; }
    bytes += data.length;
    if (!ff.stdin.write(data)) {
      // ffmpeg is behind; let the socket's own buffering absorb a moment of it.
      ws.pause?.();
      ff.stdin.once("drain", () => ws.resume?.());
    }
  });
  ws.on("close", () => { if (rid) log(`request ${rid}: closed`); end(); });
  ws.on("error", () => end());
});

server.listen(PORT, () => log(`ArtaCast live relay on :${PORT} (origins: ${ORIGINS.join(", ")}; targets: ${TARGETS.join(", ")})`));

for (const sig of ["SIGINT", "SIGTERM"]) {
  process.on(sig, () => {
    log(`${sig}: closing ${sessions.size} stream(s)`);
    for (const { ws } of sessions.values()) { try { ws.close(1001, "relay restarting"); } catch { /* gone */ } }
    setTimeout(() => process.exit(0), 1500);
  });
}
