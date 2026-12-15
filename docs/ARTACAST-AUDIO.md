# ArtaCast Audio Architecture: Dual-Model, Dual-Channel Voice Pipeline

Status: Phase 1, Phase 2a (edge denoiser default-on, raw-leg client), Phase 2b (server DF3 and Channel 2 mix), and Phase 2c (#171) merged; the 4-vCPU VM benchmark gate ran on 2026-12-15 and failed overall (at most 1 enhanced leg), so server enhancer and raw-audio flags stay default OFF (edge denoiser is on by default)
Baseline: `ArtaQuest/artasite` `main @ c59025d` (#172)
Last updated: 2026-12-15

## 1. Requirement & Goals

Deliver state-of-the-art voice quality (echo cancellation, noise suppression, speech clarity, and broadcast loudness) across both live peer conversations and YouTube broadcasts/recordings by separating latency-critical and quality-critical audio paths:

1. **Edge model (browser)** — minimizes mouth-to-ear latency and feeds **Channel 1 (1-to-1 P2P)**.
2. **Server model (relay VM)** — maximizes studio voice quality and is fed by **Channel 2 (participant-to-server raw leg)** during booked live ArtaCast episodes, feeding the YouTube broadcast mix, recordings, and diarized ASR.

Hard constraints:
- **Zero regressions & graceful degradation**: ordinary ArtaMeet calls never touch or wake the relay VM; if the edge model fails or overruns CPU, fall back to browser native `noiseSuppression`; if the server leg or model is slow/down, YouTube continues seamlessly on today's host-mixed WebM audio.
- **VM & quota**: `artacast-relay` is a single `Standard_D4s_v4` (4 vCPU, 16 GB RAM, no GPU) in `spaincentral` (Azure for Students: 6 regional vCPUs max, no GPU quota), deallocated between episodes (starts ~35 min before, stops 30 min after). NSG allows only TCP 80/443 (+22 admin).
- **CSP & browser security**: `script-src` has **no `blob:`** (AudioWorklets must load from same-origin URLs), `'wasm-unsafe-eval'` is allowed, and no COOP/COEP headers are set (Google OAuth popup compatibility -> no `SharedArrayBuffer` -> single-threaded WASM only).
- **Feature flags**: every server and raw-audio path is gated and defaults to **OFF**; the browser edge denoiser is the exception (default `rnnoise` since #169, falling back to native noise suppression on error or CPU overrun).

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
   - `edgeEnhancer = false` (edge mode `off`, or after a fallback): `echoCancellation: true`, `noiseSuppression: true`, `autoGainControl: !studio`, `channelCount: { ideal: 1 }`, `sampleRate: { ideal: 48000 }`, `latency: { ideal: 0.01 }`.
   - `edgeEnhancer = true` (default path: `rnnoise`, or `dfn3` / `auto`): `noiseSuppression: false` (prevents stacked suppressors / musical noise), `echoCancellation: true`, `autoGainControl: !studio`.
   - Note on `setStudioAudio()` (F7): AGC-off in studio episodes is enforced at capture via `micConstraints(studioOn)`. `setStudioAudio()` remains exported for backwards compatibility and unit tests, and is not relied upon for initial capture.
2. **Graph topology**:
   - `MediaStreamAudioSourceNode(sourceTrack)` fans out to:
     - **Tap R (Raw Leg)**: `GainNode` (muted when `micOn === false`) -> `MediaStreamAudioDestinationNode` (consumed only if `WssRawAudioSender` is active for a booked live episode).
     - **Edge Path**: `AudioWorkletNode("arta-rnnoise-processor")` -> `MediaStreamAudioDestinationNode` -> `processedTrack` (handed to `Call.attach` / `Call.replaceAudio` via `replaceTrack`, zero SDP renegotiation).
3. **Mute & device switch invariants**:
   - `RoomCall.setMic(on)` toggles `enabled` on **both** `sourceTrack` and `processedTrack` (and zeros Tap R gain), guaranteeing mute silences both P2P and server legs simultaneously.
   - `RoomCall.switchDevice("mic", deviceId)` tears down the previous `EdgeAudioPipeline`, opens the new device, rebuilds the graph, and calls `replaceAudio(newTrack)` on all peers.

## 4. Edge Model Decision & Budgets

| Attribute | RNNoise WASM (Default) | DeepFilterNet3 WASM (Opt-in `dfn3` tier) | Native Browser APM (Fallback) |
| :--- | :--- | :--- | :--- |
| Algorithmic latency | 10 ms frame + 2.67 ms quantum (~13 ms) `[cited: Element Call / xiph]` | 20 ms window, 10 ms hop, 2-frame lookahead (~40 ms) `[cited: arxiv 2305.08227]` | ~10–15 ms `[assumed]` |
| Total P2P budget impact | Fits inside 150 ms target (`~133 ms`) `[assumed]` | Near/over 150 ms (`~160 ms`) `[assumed]` | Baseline (`120 ms`) `[measured/budgeted]` |
| Asset size | ~110–153 KB `.wasm` + ~4 KB worklet JS `[cited]` | ~16 MB model + runtime `[cited]` | 0 KB |
| CSP compatibility | Same-origin `/wp-content/themes/artaquest-theme/app/audio/rnnoise-worklet.js` + `/wp-content/themes/artaquest-theme/app/audio/rnnoise.wasm` (`EDGE_WORKLET_URL`, `EDGE_WASM_URL`), single-thread | Requires custom non-`blob:` worklet build | Built-in |
| Fallback trigger | > 6.0 ms/frame sustained over 3 s -> native NS | Gated behind device bench | Always available |

## 5. Server Model Decision, Two-Tier Design & CPU Budget

- **Model & Runtime (pinned)**: `DeepFilterNet3` (MIT/Apache-2.0, 48 kHz full-band) via `deepfilternet==0.5.6` with CPU-only `torch==2.2.2+cpu` + `torchaudio==2.2.2+cpu` in supervised Python worker `tools/artacast-live-relay/audio_enhancer_worker.py`.
  - **Why CPU-only PyTorch + `deepfilternet==0.5.6` over raw `onnxruntime`**: `deepfilternet` ships the compiled Rust `libdf` STFT/ERB/deep-filtering synthesis kernel paired with the reference DF3 model (~2.1M params, ~9 MB weights). Re-implementing DF3's complex ERB filterbank and order-5 deep filtering in Python/NumPy for raw `onnxruntime` adds CPU overhead and numerical drift risk. CPU-only PyTorch wheels avoid CUDA (~2.5 GB saved); estimated Docker image delta is **~680–750 MB** (not yet built/measured on the VM).
  - **No runtime downloads**: `Dockerfile` bakes `DeepFilterNet3` into `/app/models/DeepFilterNet3` at image build time and writes `/app/models/DeepFilterNet3/model.sha256`. At startup, `audio_enhancer_worker.py` verifies `model.sha256` (and optional `DF3_MODEL_SHA256`) before loading, with `OMP_NUM_THREADS=1` / `torch.set_num_threads(1)` to avoid fighting x264.
  - **Fallback chain**: `df3` -> `rnnoise` (if `librnnoise` is installed) -> `stub` (passthrough). Missing model, checksum mismatch, runtime exception, or 3 consecutive telemetry windows above `CAST_AUDIO_RTF_LIMIT` trigger automatic fallback without crashing the relay.
  - **Adaptive load guard**: `audio_enhancer_worker.py` reports rolling 50-frame aggregate wall-clock RTF (`sum_dt / (sum_audio_sec / speakers)`, alongside `rtf_per_speaker`). When aggregate RTF exceeds `CAST_AUDIO_RTF_GATE` (default `0.65`), `audio-ingest.mjs` degrades one speaker at a time — lowest priority first (guest legs before the host) — to raw pass-through (`mode: "pass-through"` in `/healthz`), never silencing a speaker and never dropping a leg. When aggregate RTF stays at or below `CAST_AUDIO_RTF_RECOVER` (default `0.75 * gate`) for `CAST_AUDIO_LOAD_GUARD_RECOVERY_HOLD_MS` (default `5000` ms), enhancement restores highest-priority first with hysteresis so it does not flap.
- **LIVE tier**: Per-speaker isolated DF3 state (`OrderedDict` capped at `CAST_AUDIO_MAX_SPEAKERS=3`), fed via `audio-ingest.mjs` + `audio-mixer.mjs`. Channel 2 stays on host WebM fallback unless `expectedSpeakers` is known (from WordPress `expected_speaker_uids` / `expected_speakers`, `hello`, or `{"t":"speakers"}` — with no static env fallback and fail-safe `null` on invalid array entries) and every expected speaker has a fresh raw leg.
- **Latency budget (Channel 2 -> `pipe:4`)**:
  - Client Opus packetization: 20 ms
  - WSS transport + ffmpeg OggOpus/WebM-Opus decode: ~15–25 ms
  - Per-speaker jitter buffer (`SpeakerJitterBuffer`): 60 ms target (200 ms cap)
  - Server DF3 lookahead + compute: ~40–60 ms
  - Leveler/bus mixer + `pipe:4` write: 20 ms
  - **Total Channel 2 path**: ~155–185 ms, leaving ample positive headroom beneath the ~500 ms MediaRecorder video chunking + x264 lookahead (~1.45 s total video pipeline latency) for the A/V sync delay line.
- **POST tier**: Raw per-speaker captures re-processed offline in `artacast-finish.py` with full DF3 + two-pass `loudnorm` (-14 LUFS / -1 dBTP), replacing `afftdn=nf=-25`, then deleted immediately.
- **CPU budget on `Standard_D4s_v4`**:
  - Existing H.264 `veryfast` + ASR = 45–53% of 4 vCPUs (p95 51–55%), ceiling 60% `[measured: docs/ARTACAST.md]`.
  - DF3 notebook RTF = 0.19 `[cited: arxiv 2305.08227]`; measured real-weights DF3 RTF on an idle 8-vCPU host (#171) = `0.384` (1 speaker), `0.625` aggregate (2 speakers), and `0.847` aggregate / p95 `0.8758` `NO-GO` (3 speakers) against the `0.65` RTF gate (streaming-vs-offline correlation `0.9997`). On `Standard_D4s_v4` alongside x264 + ASR, expect at most 1 enhanced leg live (confirmed by the 2026-12-15 VM benchmark below, which excluded ASR) `[measured on idle 8-vCPU host]`.
  - **Measured on `artacast-relay` (`Standard_D4s_v4`, 4 vCPU), 2026-12-15**: `node bench-audio.mjs --sweep 1,2,3 --seconds 30 --backend df3 --with-x264` (with and without `--realtime`), benchmarking commit `1dc4f7d` plus `git` added to the Dockerfile `apt-get install` line (bench-only image; #171 / `820688e` was **not** included). Building from `main` failed because `init_df` invokes `git` (`FileNotFoundError`), fixed by installing `git` (SITE-S7). **Overall gate: FAIL (`NO-GO`)** — supports **at most 1 enhanced leg** on the 4-vCPU VM; `CAST_AUDIO_ENHANCER_ENABLED` stays default `0` and `CAST_AUDIO_ENHANCER_BACKEND` stays default `stub`. Best-case caveat: excludes `faster-whisper-asr`, `neon-c-overlay`, `opus-decoders`, and `host-webm-tap` (`excludedProductionLoads`).
    - **1 speaker (`GO`)**: realtime p95 RTF `0.4293` and `0.4391` (second run p50 `0.4169`); non-realtime p95 RTF `0.3968`; VM CPU p95 `49.0–54.7%` (`50.8%`, `49.0%`, `54.7%`).
    - **2 speakers (`NO-GO`)**: realtime p95 RTF `0.8238` and `0.8342` (second run p50 `0.7911`); non-realtime p95 RTF `0.7838` (aggregate `0.8067`); VM CPU p95 `53.3–54.5%` (`53.3%`, `54.5%`, `54%`).
    - **3 speakers (`NO-GO`)**: overruns and falls back to `stub` (`rtf-overrun:1.06` and `1.13` realtime; `1.20` non-realtime); post-fallback reported p95 RTF is ~0 (`0.0002` / `0.0001`) because `stub` is passthrough, not a DF3 figure.
  - **Go/No-Go**: DF3 stays the server-tier quality model and `CAST_AUDIO_ENHANCER_ENABLED` stays default `0`. Run `node bench-audio.mjs --sweep 1,2,3 --seconds 30 --backend df3 --with-x264 --realtime` (or `--video-recording <recording.webm>`) on `artacast-relay`. The real VM benchmark gate (combined VM CPU p95 <= 60% and aggregate RTF p95 <= 0.65) decides the supported speaker count — the 2026-12-15 run failed overall and supports at most 1 enhanced leg; otherwise rely on adaptive per-speaker pass-through, keep `CAST_AUDIO_ENHANCER_ENABLED=0`, or use POST-only / a 2-vCPU companion VM within the 6-vCPU student quota.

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
- **CSP (F2)**: Done in #167. `wp-content/themes/artaquest-theme/functions.php` derives the relay origin from the vault key `CAST_LIVE_RELAY_URL` (`aq_csp_relay_origin()`) and adds it to `connect-src`; regression test `wp-content/plugins/aquest/tools/test-csp-relay.php`.
- **Privacy & Retention**: Transmitted only during booked live episodes; live buffers ephemeral in RAM (<2 s); optional post-show disk files deleted immediately after finish (hard 24 h backstop sweep); pre-join consent notice must disclose server-side raw audio enhancement.

## 10. Failure Modes & Automatic Fallbacks

| Failure Mode | Detection | Automatic Fallback |
| :--- | :--- | :--- |
| Worklet / WASM load error | Promise rejection | Bypass worklet, `applyConstraints({ noiseSuppression: true })` |
| Edge CPU overrun | > 6.0 ms/frame for 3 s | Bypass worklet, re-enable native NS |
| Channel 2 WSS stall / drop | `bufferedAmount > 512 KB` or close | Drop raw frames (never block P2P); relay uses host WebM |
| Unknown / missing / invalid `expectedSpeakers` | `expectedSpeakers === null` or missing/stale leg | Stay on host WebM fallback (fail-safe; never silence a guest) |
| Server DF3 aggregate RTF > 0.65 gate | Rolling 50-frame aggregate RTF telemetry | Adaptive load guard degrades lowest-priority leg (guests before host) to raw pass-through; recovers with hysteresis |
| Server DF3 crash or aggregate RTF > 0.85 | Watchdog / exit | Relay uses host WebM `0:a:0` with `audioFilter()` |
| Low A/V sync confidence | Peak < 0.35 | Stay on host WebM audio |

## 11. Feature Flags & Defaults

- Browser: `arta.edgeAudioMode` (`"rnnoise"`, also accepts `"auto"`, `"dfn3"`, `"off"`), `arta.rawLegMode` (`"aec"`), `arta.rawAudioEnabled` (absent, i.e. off, by default; opt-in with `"1"`).
- WordPress: `CAST_RAW_AUDIO_ENABLED` (`0`).
- Relay: `CAST_AUDIO_ENHANCER_ENABLED` (`0`, default-off), `CAST_AUDIO_ENHANCER_BACKEND` (`"stub"`), `CAST_AUDIO_MAX_SPEAKERS` (`3`), `CAST_AUDIO_RTF_GATE` (`0.65`), `CAST_AUDIO_RTF_RECOVER` (`0.75 * gate`), `CAST_AUDIO_LOAD_GUARD_COOLDOWN_MS` (`2000`), `CAST_AUDIO_LOAD_GUARD_RECOVERY_HOLD_MS` (`5000`), `CAST_AUDIO_RTF_LIMIT` (`0.85`).

## 12. Rollout, Metrics & Test Plan

1. Land CSP `connect-src` fix (merged, #167) and verify live `/ingest` WS.
2. Ship Phase 1 (edge RNNoise, now **default ON** with persisted in-call Noise filter toggle: On / Auto / Off, #169) + vendor `rnnoise.wasm`; validate <= 150 ms latency and <= 6 ms/frame.
3. Deploy Phase 2 to `artacast-relay`; run `bench-audio.mjs` + `bench.mjs` (GO: VM CPU p95 <= 60%, RTF p95 <= 0.65).
4. Phase 2b merged (#170); verify clap/tone A/V skew <= 45 ms and fallback <= 2.5 s (still open, needs a live run).

## 13. Ops Runbook

1. Start VM: `az vm start -g rg-artacast-relay -n artacast-relay`
2. Deploy tarball (`tools/artacast-live-relay/`) and `docker compose up -d --build`.
3. Verify DF3 runtime & manifest: `docker compose exec -T relay python3 audio_enhancer_worker.py --check --backend df3`
4. Run 4-vCPU benchmark gate (1..3 speakers alongside x264 `veryfast` at realtime pacing):
   `docker compose exec -T relay node bench-audio.mjs --sweep 1,2,3 --seconds 30 --backend df3 --with-x264 --realtime`
   (Only enable `CAST_AUDIO_ENHANCER_ENABLED=1` and `CAST_AUDIO_ENHANCER_BACKEND=df3` if exit code is 0: aggregate p95 RTF <= 0.65 and VM CPU p95 <= 60%.)
5. Health check: `curl -fsS https://artacast-live.spaincentral.cloudapp.azure.com/healthz | jq '.audio'` (exposes per-speaker `mode` and per-broadcast `webmTapFailed`)
6. Rollback: set `CAST_AUDIO_ENHANCER_ENABLED=0` in `/opt/artacast-relay/relay.env` and `docker compose up -d relay`.
7. Deallocate: `az vm deallocate -g rg-artacast-relay -n artacast-relay`
