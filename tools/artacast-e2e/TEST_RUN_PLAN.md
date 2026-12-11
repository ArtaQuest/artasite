# Artacast 15-Minute Unlisted Live E2E Test-Run Plan (v4, PR #142)

## 1. Automated Execution (Zero Manual Steps)

Run as root on `artacast-relay` (Ubuntu 24.04) with `/etc/artacast/{e2e,ai-keys,youtube,runtime}.env` at mode `0600` (`root:root`). `YOUTUBE_STREAM_ID` (bound to `artacast-stream.service`'s `YT_STREAM_KEY`) **must** be set; `provision_broadcast.py` fails fast if it is missing. Never use `sudo -E` and never pass tokens on command lines or in URLs.

```bash
# Single diagnostic pass:
sudo bash /opt/artacast/repo/tools/artacast-e2e/run_e2e_automated.sh --max-attempts 1

# Unattended retry loop (mints a fresh unlisted broadcast on EVERY attempt):
sudo bash /opt/artacast/repo/tools/artacast-e2e/run_e2e_automated.sh --loop --max-attempts 3
```

`run_e2e_automated.sh` automatically:

1. Pauses `artacast-scheduler.timer` and restores it via `trap ... EXIT`.
2. Exports canonical `ARTACAST_LIVE_MODEL` (default `gemini-4-live` via `tools/artacast-live-show/live_model.py`) and `ARTAQUEST_BASE=https://artaquest.com/wp-json/aquest/v1`.
3. Preflights all four canonical CastLive REST routes for the attempt's `ROOM_ID` and **fails fast** (exit `3`) if any returns HTTP `404` or `000`:
   * `GET /wp-json/aquest/v1/cast/rooms/{room_id}`
   * `GET /wp-json/aquest/v1/cast/rooms/{room_id}/questions?sort=votes_desc`
   * `OPTIONS /wp-json/aquest/v1/cast/rooms/{room_id}/chat`
   * `OPTIONS /wp-json/aquest/v1/cast/rooms/{room_id}/questions/{question_id}/vote`
4. On **each** attempt, mints and binds a fresh **unlisted** YouTube broadcast to `YOUTUBE_STREAM_ID` (`provision_broadcast.py`) with a fresh `ROOM_ID`.
5. Confirms `artacast-stream.service` is active (between shows the relay stays in standby with RTMPS open; silence in standby is expected).
6. Runs `e2e_harness.py --max-attempts 1` and archives logs, report, stream URL, and the CastLive Q&A snapshot from `${ARTAQUEST_BASE}/cast/rooms/${ROOM_ID}/questions?sort=votes_desc` (passing Bearer auth to `curl` strictly via stdin `--config -`).

## 2. Show Timeline (900 Seconds Exact — Aligned with Audience Agents)

| Beat | Window | Duration | Notes |
| --- | --- | --- | --- |
| 1. Intro | `00:00–01:00` (`0–60 s`) | 60 s | Emre (`@emrekarahan`) welcomes listeners and introduces Selin (`@quester`). |
| 2. Background | `01:00–03:30` (`60–210 s`) | 150 s | Birth date & place, family, path to Bilkent. |
| 3. Studies | `03:30–07:30` (`210–450 s`) | 240 s | IAED courses enjoyed most & least, Honor standing. |
| 4. Plans | `07:30–11:15` (`450–675 s`) | 225 s | Post-graduation plans; audience agents emit `qa_ready` handoff at `665 s` (`11:05`). |
| 5. Audience Q&A | `11:15–14:00` (`675–840 s`) | 165 s | 2m 45s (inside `[150, 180]` s). Host reads live top-voted CastLive question (sanitised). |
| 6. Outro | `14:00–15:00` (`840–900 s`) | 60 s | Sign-off by `14:55`; at `14:58` fade episode PCM to standby slate (RTMPS stays open). |

## 3. Pass/Fail Thresholds (All 10 Checks)

1. **`1_stream_live`:** Fresh unlisted broadcast observed in `lifeCycleStatus == "live"` and `privacyStatus == "unlisted"` *during* the run.
2. **`2_real_audio_both_voices`:** Both host and guest ≥ 40 words from Live API transcription and recording loudness > −45.0 LUFS.
3. **`3_show_order_followed`:** All 6 beats in strictly ascending order; Q&A duration ∈ `[150.0, 180.0]` s.
4. **`4_live_comments_3_agents`:** ≥ 3 distinct `authorDetails.channelId` commenters in YouTube Live Chat.
5. **`5_caner_top_voted`:** Top CastLive question from `/wp-json/aquest/v1/cast/rooms/{room_id}/questions?sort=votes_desc` is Caner's with `votes_count >= 2` and strictly `> #2` (earned organically by question quality; Duru & Mert vote by independent judgment).
6. **`6_host_guest_autoswitch`:** ≥ 1 `speaker_switch` (`host → guest`) with **real measured** inter-turn silence ∈ `[2.0, 3.2]` s and real mixer crossfade ∈ `[600, 800]` ms (`record_turn_switch()`).
7. **`7_pace_mean_std_in_range`:** Fresh (`mtime >= run_start`) pace report or live telemetry has `mean_wpm` ∈ `[120.0, 176.0]` and `std_wpm` ∈ `[29.0, 39.0]`.
8. **`8_captions`:** Fresh `-captions.vtt` starting with `WEBVTT` and ≥ 10 cues (or ≥ 20 live transcript events).
9. **`9_recording_saved`:** Fresh file in `RECORDING_DIR` > 100 KB, valid audio stream via `ffprobe`, duration ≥ 840.0 s.
10. **`10_signup_signin_browser`:** Headless Chromium completes fresh `+e2e<ts>` sign-up + OTP + Display Name/DOB step, reload persistence, sign-out, and sign-in.

## 4. Post-Run Ship Gate

```bash
sudo bash /opt/artacast/repo/tools/run_cast_gate.sh \
  --json-out /var/lib/artacast/e2e-reports/ship-gate-summary.json
```
