/**
 * Channel 2 receiver (`RawLegReceiver`) for /audio WebSocket connections on artacast-relay.
 * Validates per-participant sealed tickets ({r, uid, role, e, kind:"raw-audio"}), tracks active
 * legs per episode, reports /healthz telemetry, and enforces automatic fallback to host WebM audio.
 *
 * TODO(phase-2b):
 *   1. `audio-ingest.mjs:decodeAndEnhance()` — wire Opus decode -> `audio_enhancer_worker.py` stdin/stdout
 *      and per-speaker -18 LUFS leveler + bus mixer -> ffmpeg `pipe:4`. Closing test: `audio-ingest.test.mjs`
 *      multi-speaker mix + fallback switchover test.
 *   2. `audio-ingest.mjs:estimateAvSyncOffsetMs()` — cross-correlate host raw leg envelope against
 *      decoded host WebM audio to lock A/V sync within +-45 ms. Closing test: clap/tone skew test.
 *   3. `audio-ingest.mjs:fanoutDiarizedAsr()` — send enhanced 16 kHz per-speaker PCM tagged with
 *      `{uid, role}` to `asr_worker.py` for separate host/guest WPM. Closing test: diarized WPM unit test.
 *   4. `artacast-finish.py` — consume ephemeral per-speaker raw captures with offline DF3 + loudnorm
 *      and delete raw files immediately after finish. Closing test: `test-finish-config.py`.
 */

import { openTicket } from "./ticket.mjs";

export function validateRawAudioTicket(ticket, secret, nowSec = Date.now() / 1000) {
  const tk = openTicket(ticket, secret);
  if (!tk) return { ok: false, reason: "invalid-ticket" };
  if (tk.kind !== "raw-audio") return { ok: false, reason: "wrong-ticket-kind" };
  if (!(Number(tk.e) > nowSec)) return { ok: false, reason: "expired-ticket" };
  if (!(Number(tk.r) > 0) || !(Number(tk.uid) > 0)) return { ok: false, reason: "missing-ids" };
  if (tk.role !== "host" && tk.role !== "guest") return { ok: false, reason: "invalid-role" };
  return { ok: true, reqId: Number(tk.r), uid: Number(tk.uid), role: tk.role };
}

export function createAudioIngestManager(opts = {}) {
  const env = opts.env || process.env;
  const secret = opts.secret || "";
  const enabled = String(env.CAST_AUDIO_ENHANCER_ENABLED || "0") === "1";
  const backend = String(env.CAST_AUDIO_ENHANCER_BACKEND || "stub");
  const maxSpeakers = Number(env.CAST_AUDIO_MAX_SPEAKERS || 3);
  const rtfLimit = Number(env.CAST_AUDIO_RTF_LIMIT || 0.85);

  // reqId -> Map<uid, { role, frames, bytes, lastAt }>
  const sessions = new Map();
  let enhancerRtf = 0;
  let queueMs = 0;
  let fallbackActive = !enabled;
  let fallbackReason = enabled ? null : "feature-flag-off";

  function handleConnection(ws) {
    if (!enabled) {
      ws.send(JSON.stringify({ t: "error", message: "Server raw audio is disabled." }));
      ws.close(1008, "disabled");
      return;
    }
    let authed = null;
    ws.on("message", (data, isBinary) => {
      if (!isBinary) {
        if (authed) return;
        let m;
        try { m = JSON.parse(String(data)); } catch { ws.close(1008, "bad-hello"); return; }
        if (m?.t !== "hello" || m?.kind !== "raw-audio") { ws.close(1008, "bad-hello"); return; }
        const v = validateRawAudioTicket(m.ticket, secret);
        if (!v.ok) {
          ws.send(JSON.stringify({ t: "error", message: v.reason }));
          ws.close(1008, v.reason);
          return;
        }
        let legs = sessions.get(v.reqId);
        if (!legs) { legs = new Map(); sessions.set(v.reqId, legs); }
        if (!legs.has(v.uid) && legs.size >= maxSpeakers) {
          ws.send(JSON.stringify({ t: "error", message: "max-speakers-reached" }));
          ws.close(1013, "full");
          return;
        }
        authed = v;
        legs.set(v.uid, { role: v.role, frames: 0, bytes: 0, lastAt: Date.now() });
        ws.send(JSON.stringify({ t: "ready", backend, role: v.role }));
        return;
      }
      if (!authed) { ws.close(1008, "unauthenticated"); return; }
      const leg = sessions.get(authed.reqId)?.get(authed.uid);
      if (leg) {
        leg.frames++;
        leg.bytes += data.length;
        leg.lastAt = Date.now();
      }
    });
    ws.on("close", () => {
      if (!authed) return;
      const legs = sessions.get(authed.reqId);
      legs?.delete(authed.uid);
      if (legs && legs.size === 0) sessions.delete(authed.reqId);
    });
  }

  function updateEnhancerTelemetry({ rtf = 0, qMs = 0 }) {
    enhancerRtf = rtf;
    queueMs = qMs;
    if (!enabled) {
      fallbackActive = true;
      fallbackReason = "feature-flag-off";
    } else if (rtf > rtfLimit) {
      fallbackActive = true;
      fallbackReason = `rtf-overrun:${rtf.toFixed(2)}`;
    } else {
      fallbackActive = false;
      fallbackReason = null;
    }
  }

  function getHealthz() {
    let rawLegs = 0;
    for (const legs of sessions.values()) rawLegs += legs.size;
    return { enabled, backend, rawLegs, enhancerRtf, queueMs, fallbackActive, fallbackReason, avSyncOffsetMs: 0 };
  }

  return { handleConnection, updateEnhancerTelemetry, getHealthz };
}
