# ArtaCast live relay

YouTube Live accepts RTMP(S), HLS or DASH. A browser can produce none of those, so the host's
browser sends the composed interview (the same canvas the episode recorder draws, plus every voice
mixed) as **WebM over a WebSocket** to this relay. The relay re-encodes it with ffmpeg (H.264 + AAC,
2-second keyframes, as YouTube requires) and pushes it over **RTMPS** to the broadcast's ingest
address.

```
host's browser ──WebM/wss──▶ relay (this) ──RTMPS──▶ YouTube Live ──▶ youtube.com/@artafather
        ▲                                                         
        └── ticket from POST /aq/v1/artacast/live/start (stream key sealed inside)
```

**The stream key never reaches the browser.** WordPress seals the ingest URL in a *ticket*
(AES-256-GCM, key = sha256(`CAST_LIVE_RELAY_SECRET`), valid 6 hours) and the browser only forwards
it. The relay opens it, checks the expiry, and forwards only to YouTube hosts. Keys are never logged.

## Production

Runs on an Azure VM at `wss://artacast-live.spaincentral.cloudapp.azure.com/ingest` — size, cost,
measured encoder speed and the start/stop commands are in `docs/ARTACAST.md` ("Where the relay runs").

## Self-test

`{"t":"selftest","ticket":…}` on the WebSocket (ticket payload `{s:"selftest",e}`, sealed with the
same secret) runs `selftest.mjs`: 8 seconds of synthetic 1080p30 through the production encode to
an RTMP listener on 127.0.0.1, answered as `{"t":"selftest","ok","frames","expected","encode_s"}`.
WordPress runs it before every episode (`AQ\CastRelay`). Refused while a real stream is on.

## Run

```
npm ci
CAST_LIVE_RELAY_SECRET='<same value as in the WordPress vault>' node server.mjs
```

or with Docker:

```
docker build -t artacast-live-relay .
docker run -d --restart=always -p 127.0.0.1:8790:8790 \
  -e CAST_LIVE_RELAY_SECRET='…' artacast-live-relay
```

Put it behind a TLS proxy (Caddy, nginx, Cloudflare Tunnel…) so the browser reaches it as
`wss://live.artaquest.com/ingest`. That full URL is `CAST_LIVE_RELAY_URL` in the WordPress vault.

Caddy example:

```
live.artaquest.com {
  reverse_proxy 127.0.0.1:8790
}
```

| Variable | Default | Meaning |
|---|---|---|
| `CAST_LIVE_RELAY_SECRET` | — (required, 32+ chars) | Same value as the vault's `CAST_LIVE_RELAY_SECRET`. Generate: `openssl rand -base64 48` |
| `PORT` | `8790` | Listen port (HTTP + WebSocket at `/ingest`, health at `/healthz`) |
| `ALLOWED_ORIGINS` | `https://artaquest.com,https://www.artaquest.com` | Browser origins allowed to connect |
| `ALLOWED_TARGET_HOSTS` | `youtube.com` | Ingest hosts the relay forwards to (subdomains included) |
| `MAX_STREAMS` | `3` | Concurrent live streams |
| `VIDEO_KBPS` | `10000` | Output video bitrate, CBR (YouTube's recommendation for 1080p30 H.264) |
| `AUDIO_KBPS` | `320` | AAC-LC bitrate, 48 kHz stereo |
| `FPS` | `30` | Output frame rate (the cameras and the composite are 30 fps) |
| `X264_PRESET` | `faster` | x264 speed/quality; `veryfast` in production on 4 vCPUs; `medium` if 6–8 dedicated vCPUs |
| `AUDIO_POSTPROC` | `1` | Realtime broadcast audio chain (`highpass` 70 Hz, `afftdn` denoiser, vocal EQ, 2.5:1 compressor, −1 dBTP `alimiter`) |
| `CAST_AUDIO_ENHANCER_ENABLED` | `0` | Enable Channel 2 (`/audio`) per-speaker enhancement + mixing onto ffmpeg `pipe:4` (keep `0` until VM `bench-audio.mjs` gate passes) |
| `CAST_AUDIO_ENHANCER_BACKEND` | `stub` | Server enhancer backend: `df3` (DeepFilterNet3 CPU, baked at build), `rnnoise`, or `stub` (passthrough) |
| `CAST_AUDIO_MAX_SPEAKERS` | `3` | Maximum concurrent Channel 2 speaker legs per episode |
| `CAST_AUDIO_RTF_LIMIT` | `0.85` | Sustained RTF ceiling before automatic fallback to host WebM audio |
| `CAST_AUDIO_ENHANCER_THREADS` | `1` | CPU thread cap for the enhancer worker so it does not starve x264 |
| `DF3_MODEL_DIR` | `/app/models/DeepFilterNet3` | Pre-baked local DeepFilterNet3 directory (verified against `model.sha256`; no runtime downloads) |
| `ASR_ENABLED` | `1` | Stream live 16 kHz PCM into `asr_worker.py` (`faster-whisper`) when installed, returning `{"t":"transcript",…,"wpm",…}` |
| `ASR_MODEL` | `base` | Whisper model size for live relay transcription (`tiny`, `base`, `small`) |
| `NEON_C_OVERLAY` | on | Burns the per-speaker pace strip into the picture. Set `0` to leave the browser canvas untouched |
| `GEMINI_API_KEY` | — | Google AI Studio key for post-show transcription and editorial. Relay env only; never committed |
| `YOUTUBE_CHANNEL_URL` | `https://www.youtube.com/@artafather` | Public channel link written into descriptions when the episode context omits `channel_url` |
| `GEMINI_MODEL` / `GEMINI_ASR_MODEL` / `GEMINI_EDITORIAL_MODEL` | `gemini-3.5-flash-lite` (from `finish-config.json`) | Override the Gemini model. CLI and context JSON win over these |
| `FINISH_DIR` | `/var/lib/artacast-relay/finish` | Where finished episodes and the consumed-run ledger are written |
| `FINISH_STATE_FILE` | `$FINISH_DIR/consumed-runs.json` | Atomic single-use `run` ledger (mode 600). Survives a relay restart |
| `ARTACAST_FINISH_CONFIG` | `finish-config.json` beside the server | Pace, trim, and model defaults |
| `PYTHON` | `python3` | Interpreter for `asr_worker.py` and `artacast-finish.py` |

Sizing: one 1080p30 stream at 10 Mbit/s with preset `faster` needs about 3 CPU cores sustained —
use **4 dedicated vCPUs and 2 GB RAM per concurrent stream** (`MAX_STREAMS` accordingly). The host's
browser uploads the composite at 8 Mbit/s to the relay, on top of the ~6 Mbit/s call to the guest,
so the host needs **≥ 20 Mbit/s upload** (wired or strong Wi-Fi). Output is 1080p30, 10 Mbit/s CBR
H.264 High@4.2, 2 s GOP, B-frames, plus AAC-LC 320 kbit/s 48 kHz stereo.

## What the relay does to the picture

Nothing creative on the default path: every overlay is already in the browser's canvas. ffmpeg
decodes the WebM, normalises colour to **BT.709 limited range** (Chrome sends limited range from a
GPU canvas but full range from a software-rendered one; the range is read from the WebM header in
the first chunk, since a VP8 bitstream cannot say it), holds 30 fps constant, fills gaps in the
audio timestamps (`aresample=async=1`) and encodes. One filter chain, one scale (a pass-through for
a limited-range input), no overlay or resize.

Pace meters are on unless `NEON_C_OVERLAY` is `0`. The relay draws a 1280×148 PNG (host and guest pace
+ steadiness, rolling 30 s) about once a second and ffmpeg centers it on the 1080p frame (`x=320`, `y=932`) from
a per-stream fifo. The pipe honours `write()` backpressure: while ffmpeg is behind, only the newest
frame is kept and written on `drain`. The mixed live transcript feeds the host meter; the guest
meter on this PNG rests on target because the relay transcript is not diarized. The audio-only show
compositor (`tools/artacast-live-show`) feeds per-speaker word timestamps into its own meters.
Set `NEON_C_OVERLAY=0` to leave the browser canvas as the only picture.

## Measure it (on the VM)

```
node bench.mjs <a recording of the host's browser, .webm> 150
```

Replays the recording in real time in 500 ms chunks through this relay to a local RTMP listener
and prints speed, dropped frames, the encoder's CPU share, latency and the stream's colour tags.
On the Standard_D4s_v4 with `X264_PRESET=veryfast` (2026-12-07, a 150 s Chrome recording of the
episode frame with two moving cameras and three segment switches): 1.0× real time, no frames
dropped, encoder 45% of the 4 vCPUs (p95 51%) for H.264 input and 49% (p95 55%) for full-range
VP8, latency p50 1.44 s including the 500 ms chunking. `faster` needed 64% (p95 70%) — over the
60% headroom target, so the VM stays on `veryfast`.

## Post-production

After the show, `POST /finish` (Bearer ticket, op `finish_start`, single-use `run`, expiry ≤ 1 hour) runs `artacast-finish.py` on the CPU. The show is audio-first: the relay's recording is the audio plus the CPU-rendered picture already streamed to YouTube. The job writes a transcript, chapters, title, description (with the AI disclosure), a loudness-normalised master, and audiogram or audio highlights. No GPU.

`finish-job.mjs` records each consumed `run` id with an atomic write (temp file, fsync, rename) so a restart cannot replay a ticket inside its TTL. `GEMINI_API_KEY` and `YOUTUBE_CHANNEL_URL` come from the environment — see `.env.example`. Nothing in this directory is a secret.

```
GEMINI_API_KEY='…' YOUTUBE_CHANNEL_URL='https://www.youtube.com/@artafather' \
  python3 artacast-finish.py --raw /path/to/recording.mp4 --out-dir /tmp/artacast-out --out-base ArtaCast-episode
```

## Test

```
npm test
```

Checks the ticket format against `CastLive.php` (when PHP is installed), the target allow-list, the
encode arguments, and — when ffmpeg is installed — a full run: WebM chunks over the WebSocket →
relay → ffmpeg → a local RTMP listener standing in for YouTube; the self-test; and the brand's
colours pixel for pixel (VP8 full and limited range, H.264 full range → every `cast-brand.ts`
palette colour within 4 levels, tagged BT.709 limited).

## Protocol

1. Browser → `{"t":"hello","ticket":"…","mime":"video/webm;codecs=vp8,opus"}`
2. Relay → `{"t":"ready"}` (or `{"t":"error","message":"…"}` and close)
3. Browser → binary WebM chunks (MediaRecorder, 500 ms timeslice)
4. Relay → `{"t":"stats","kbps":…}` every 5 s
5. Browser closes with 1000 → ffmpeg flushes and exits. A new connection for the same episode
   replaces the old one.

Going live on YouTube itself (ready → live) is done by WordPress once YouTube reports the stream
active; ending it (live → complete) is the host's **End live** button.
