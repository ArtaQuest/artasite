# ArtaCast Audio Architecture: Dual-Model, Dual-Channel Voice Pipeline

Status: Proposed (Phase 1 edge + Phase 2 server scaffolding behind default-OFF feature flags)
Baseline: `ArtaQuest/artasite` `main @ 36575b7`
Last updated: 2026-12-14

## 1. Requirement & Goals

Deliver state-of-the-art voice quality (echo cancellation, noise suppression, speech clarity, and broadcast loudness) across both live peer conversations and YouTube broadcasts/recordings by separating latency-critical and quality-critical audio paths:

1. **Edge model (browser)** — minimizes mouth-to-ear latency and feeds **Channel 1 (1-to-1 P2P)**.
2. **Server model (relay VM)** — maximizes studio voice quality and is fed by **Channel 2 (participant-to-server raw leg)** during booked live ArtaCast episodes, feeding the YouTube broadcast mix, recordings, and diarized ASR.

Hard constraints:
- **Zero regressions & graceful degradation**: ordinary ArtaMeet calls never touch or wake the relay VM; if the edge model fails or overruns CPU, fall back to browser native `noiseSuppression`; if the server leg or model is slow/down, YouTube continues seamlessly on today's host-mixed WebM audio.
- **VM & quota**: `artacast-relay` is a single `Standard_D4s_v4` (4 vCPU, 16 GB RAM, no GPU) in `spaincentral` (Azure for Students: 6 regional vCPUs max, no GPU quota), deallocated between episodes (starts ~35 min before, stops 30 min after). NSG allows only TCP 80/443 (+22 admin).
- **CSP & browser security**: `script-src` has **no `blob:`** (AudioWorklets must load from same-origin URLs), `'wasm-unsafe-eval'` is allowed, and no COOP/COEP headers are set (Google OAuth popup compatibility -> no `SharedArrayBuffer` -> single-threaded WASM only).
- **Feature flags**: every new path is gated and defaults to **OFF**.

## 2. Two-Model / Two-Channel Architecture

```text
+---------------------------------------------------------------------------+
| PARTICIPANT BROWSER (Host or Guest)                                       |
|                                                                           |
|  Mic (48 kHz mono, AEC3 ON, NS OFF*, AGC OFF in studio)                   |
|    |                                                                      |
|    v                                                                      |
|  AudioContext (48 kHz, latencyHint: "interactive")                        |
|    +---> [Tap R: Raw Leg (post-AEC, pre-ML)]  <-- mute silences BOTH      |
|    |       | (ONLY during booked live episode when rawAudio flag ON)      |
|    |       v                                                              |
|    |     WssRawAudioSender (WebCodecs Opus 128k / MediaRecorder fallback) |
|    |       |  Channel 2: WSS :443 /audio (per-participant sealed ticket)  |
|    |       +----------------------------------------------------+         |
|    |                                                            |         |
|    +---> [Edge AudioWorklet: RNNoise WASM (10 ms / 480 smp)]    |         |
|            | (auto-fallback -> native NS on error or >6 ms/frm) |         |
|            v                                                    |         |
|          MediaStreamAudioDestinationNode                        |         |
|            |  Channel 1: WebRTC P2P Mesh (Opus 128k, ptime 10)  |         |
|            v                                                    |         |
|          Remote Peers (no renegotiation; replaceTrack on switch)|         |
+-----------------------------------------------------------------|---------+
                                                                  |
    Host Browser also sends Canvas 1080p30 + Host Mix WebM        |
    over Channel 0 (existing WSS :443 /ingest, fallback audio)    |
                       |                                          |
                       v                                          v
+---------------------------------------------------------------------------+
| ARTACAST RELAY VM (Standard_D4s_v4, 4 vCPU, 16 GB, Caddy :443 -> Node)    |
|                                                                           |
|  /ingest (WebM video + fallback audio)   /audio (N raw participant legs)  |
|       |                                        |                          |
|       |                                        v                          |
|       |                                  Opus Decode -> 48 kHz Mono PCM   |
|       |                                        |                          |
|       |                                        +---> Ephemeral Disk ISO   |
|       |                                        |     (Post-show DF3 tier) |
|       |                                        v                          |
|       |                                  audio_enhancer_worker.py         |
|       |                                  (DeepFilterNet3, 48 kHz CPU)     |
|       |                                        |                          |
|       |                                        +---> 16 kHz per-speaker   |
|       |                                        |     -> Diarized ASR/WPM  |
|       |                                        v                          |
|       |                                  Per-Speaker Leveler (-18 LUFS)   |
|       |                                  + A/V Sync Offset + Bus Mixer    |
|       |                                        |                          |
|       +--------------------+-------------------+                          |
|                            v                                              |
|                     ffmpeg (x264 veryfast + AAC-LC 320k stereo)           |
|                     - Primary: 0:v:0 (WebM video) + server-mixed audio    |
|                       (EQ + comp + limiter -1 dBTP; NO afftdn)            |
|                     - Fallback: 0:v:0 + 0:a:0 (existing audioFilter)      |
|                            |                                              |
|                            v                                              |
|                     YouTube RTMPS Ingest                                  |
+---------------------------------------------------------------------------+
```

*When `edgeAudioMode === "off"`, `noiseSuppression: true` remains on and no `AudioContext` or `AudioWorklet` is created.

## 3. Capture Graph & Tap Points

1. **Single capture source**: `openCallMedia()` / `openDevice()` calls `getUserMedia` once with `micConstraints(studioOn, { edgeEnhancer })`:
   - `edgeEnhancer = false` (default): `echoCancellation: true`, `noiseSuppression: true`, `autoGainControl: !studio`, `channelCount: { ideal: 1 }`, `sampleRate: { ideal: 48000 }`, `latency: { ideal: 0.01 }`.
   - `edgeEnhancer = true`: `noiseSuppression: false` (prevents stacked suppressors / musical noise), `echoCancellation: true`, `autoGainControl: !studio`.
   - Note on `setStudioAudio()` (F7): AGC-off in studio episodes is enforced at capture via `micConstraints(studioOn)`. `setStudioAudio()` remains exported for backwards compatibility and unit tests, and is not relied upon for initial capture.
2. **Graph topology**:
   - `MediaStreamAudioSourceNode(sourceTrack)` fans out to:
     - **Tap R (Raw Leg)**: `GainNode` (muted when `micOn === false`) -> `MediaStreamAudioDestinationNode` (consumed only if `WssRawAudioSender` is active for a booked live episode).
     - **Edge Path**: `AudioWorkletNode("arta-rnnoise-processor")` -> `MediaStreamAudioDestinationNode` -> `processedTrack` (handed to `Call.attach` / `Call.replaceAudio` via `replaceTrack`, zero SDP renegotiation).
3. **Mute & device switch invariants**:
   - `RoomCall.setMic(on)` toggles `enabled` on **both** `sourceTrack` and `processedTrack` (and zeros Tap R gain), guaranteeing mute silences both P2P and server legs simultaneously.
   - `RoomCall.switchDevice("mic", deviceId)` tears down the previous `EdgeAudioPipeline`, opens the new device, rebuilds the graph, and calls `replaceAudio(newTrack)` on all peers.

## 4. Edge Model Decision & Budgets

| Attribute | RNNoise WASM (Default when enabled) | DeepFilterNet3 WASM (Opt-in `dfn3` tier) | Native Browser APM (Fallback) |
| :--- | :--- | :--- | :--- |
| Algorithmic latency | 10 ms frame + 2.67 ms quantum (~13 ms) `[cited: Element Call / xiph]` | 20 ms window, 10 ms hop, 2-frame lookahead (~40 ms) `[cited: arxiv 2305.08227]` | ~10–15 ms `[assumed]` |
| Total P2P budget impact | Fits inside 150 ms target (`~133 ms`) `[assumed]` | Near/over 150 ms (`~160 ms`) `[assumed]` | Baseline (`120 ms`) `[measured/budgeted]` |
| Asset size | ~110–153 KB `.wasm` + ~4 KB worklet JS `[cited]` | ~16 MB model + runtime `[cited]` | 0 KB |
| CSP compatibility | Same-origin `/wp-content/lite/static/audio/rnnoise-worklet.js` + `.wasm`, single-thread | Requires custom non-`blob:` worklet build | Built-in |
| Fallback trigger | > 6.0 ms/frame sustained over 3 s -> native NS | Gated behind device bench | Always available |

## 5. Server Model Decision, Two-Tier Design & CPU Budget

- **Model**: DeepFilterNet3 (MIT/Apache-2.0, 48 kHz full-band) in supervised Python worker `tools/artacast-live-relay/audio_enhancer_worker.py`, baked into the relay Docker image.
- **LIVE tier**: Streaming DF3 per speaker (48 kHz mono, 40–100 ms lookahead), capped at `CAST_AUDIO_MAX_SPEAKERS=3`.
- **POST tier (Phase 2b)**: Raw per-speaker captures re-processed offline in `artacast-finish.py` with full DF3 + two-pass `loudnorm` (-14 LUFS / -1 dBTP), replacing `afftdn=nf=-25`, then deleted immediately.
- **CPU budget on `Standard_D4s_v4`**:
  - Existing H.264 `veryfast` + ASR = 45–53% of 4 vCPUs (p95 51–55%), ceiling 60% `[measured: docs/ARTACAST.md]`.
  - DF3 notebook RTF = 0.19 `[cited: arxiv 2305.08227]`; assumed D4s_v4 RTF = 0.25–0.40/speaker `[assumed — MUST measure]`.
  - **Go/No-Go**: Run `node bench-audio.mjs` + `node bench.mjs` on `artacast-relay`. GO if combined CPU p95 <= 60% and enhancer RTF p95 <= 0.65 for 2 speakers; otherwise use POST-only or offload to a 2-vCPU companion VM within the 6-vCPU student quota.

## 6. Raw-Leg Echo (`rawLegMode`) & A/V Alignment

- **Default (`rawLegMode = "aec"`)**: Tap post-AEC3 / pre-ML (`echoCancellation: true, noiseSuppression: false, autoGainControl: false`). Only the browser has the true playout reference and clock domain.
- **Config switch (`rawLegMode = "none"`)**: Second `getUserMedia` with all APM flags false (headphone-only experiments).
- **Phase 3 (design only)**: `rawLegMode = "none"` + client playback reference track in same `AudioContext` + server WebRTC AEC3.
- **Alignment**:
  1. Edge vs Raw: sample-aligned by construction under `"aec"`.
  2. Server mix vs Host WebM video (F6): cross-correlate host raw leg envelope against decoded host WebM audio (first 2–4 s, re-check every 30 s, clamped to +-2000 ms, EMA-smoothed) to set mixer output delay.
  3. Calibration test: clap/tone burst asserting residual A/V skew <= 45 ms.

## 7. Transport Decision (Channel 2)

Selected **WSS + Opus (TCP :443)** behind `RawLegSender` / `RawLegReceiver` interfaces (WebCodecs `AudioEncoder` Opus 128 kbps mono 48 kHz with `MediaRecorder` `audio/webm;codecs=opus` fallback). Reuses Caddy/443 with zero NSG changes and lossless delivery. WHIP (UDP) is deferred behind the same interface; SFU exceeds 4-vCPU VM and NSG constraints.

## 8. Broadcast Mix, Audio Chain & ASR/WPM

- **Format**: 48 kHz mono end-to-end; 48 kHz stereo (dual-mono) at YouTube AAC-LC 320 kbps output.
- **Leveling**: Per-speaker -50 dBFS gate + slow RMS leveler to -18 LUFS (max +12 dB), gentle -3 dB overlap ducking for >2 concurrent speakers.
- **ffmpeg chain**: Server-enhanced mix removes `afftdn=nf=-22` and keeps `aresample`, `highpass=70`, gentle EQ (`220 Hz -1.5 dB`, `3.4 kHz +1.5 dB`), `acompressor`, `alimiter` (-1 dBTP). Fallback mode keeps existing `audioFilter()` unchanged.
- **Missing guest raw leg**: Any missing/unhealthy active leg triggers automatic fallback to host WebM `0:a:0` so no guest is ever silenced on air.
- **ASR/WPM**: Feed enhanced 16 kHz mono PCM per `{uid, role}` to `asr_worker.py` for diarized transcripts and separate host/guest WPM meters.

## 9. Authentication, Privacy & Retention

- **Auth**: `POST artacast/live/audio-ticket` (`user` role) verifies caller is host or booked guest of an active (`starting`/`live`) episode and `CAST_RAW_AUDIO_ENABLED=1`, minting AES-256-GCM sealed `{ r, uid, role, e, kind: "raw-audio" }`. No secrets or tickets logged.
- **CSP (F2)**: Add `wss://artacast-live.spaincentral.cloudapp.azure.com` to `connect-src` in `wp-content/themes/artaquest-theme/functions.php`.
- **Privacy & Retention**: Transmitted only during booked live episodes; live buffers ephemeral in RAM (<2 s); optional post-show disk files deleted immediately after finish (hard 24 h backstop sweep); pre-join consent notice must disclose server-side raw audio enhancement.

## 10. Failure Modes & Automatic Fallbacks

| Failure Mode | Detection | Automatic Fallback |
| :--- | :--- | :--- |
| Worklet / WASM load error | Promise rejection | Bypass worklet, `applyConstraints({ noiseSuppression: true })` |
| Edge CPU overrun | > 6.0 ms/frame for 3 s | Bypass worklet, re-enable native NS |
| Channel 2 WSS stall / drop | `bufferedAmount > 512 KB` or close | Drop raw frames (never block P2P); relay uses host WebM |
| Server DF3 crash or RTF > 0.85 | Watchdog / exit | Relay uses host WebM `0:a:0` with `audioFilter()` |
| Low A/V sync confidence | Peak < 0.35 | Stay on host WebM audio |

## 11. Feature Flags & Defaults

- Browser: `arta.edgeAudioMode` (`"off"`), `arta.rawLegMode` (`"aec"`), `arta.rawAudioEnabled` (`"0"`).
- WordPress: `CAST_RAW_AUDIO_ENABLED` (`0`).
- Relay: `CAST_AUDIO_ENHANCER_ENABLED` (`0`), `CAST_AUDIO_ENHANCER_BACKEND` (`"stub"`), `CAST_AUDIO_MAX_SPEAKERS` (`3`), `CAST_AUDIO_RTF_LIMIT` (`0.85`).

## 12. Rollout, Metrics & Test Plan

1. Land CSP `connect-src` fix and verify live `/ingest` WS.
2. Ship Phase 1 (edge RNNoise, default OFF) + vendor `rnnoise.wasm`; validate <= 150 ms latency and <= 6 ms/frame.
3. Deploy Phase 2 to `artacast-relay`; run `bench-audio.mjs` + `bench.mjs` (GO: VM CPU p95 <= 60%, RTF p95 <= 0.65).
4. Complete Phase 2b (`TODO(phase-2b)` items); verify clap/tone A/V skew <= 45 ms and fallback <= 2.5 s.

## 13. Ops Runbook

1. Start VM: `az vm start -g rg-artacast-relay -n artacast-relay`
2. Deploy tarball (`tools/artacast-live-relay/`) and `docker compose up -d --build`.
3. Bench: `docker compose exec -T relay node bench-audio.mjs --speakers 2 --seconds 30`
4. Health check: `curl -fsS https://artacast-live.spaincentral.cloudapp.azure.com/healthz | jq '.audio'`
5. Rollback: set `CAST_AUDIO_ENHANCER_ENABLED=0` in `/opt/artacast-relay/relay.env` and `docker compose up -d relay`.
6. Deallocate: `az vm deallocate -g rg-artacast-relay -n artacast-relay`
