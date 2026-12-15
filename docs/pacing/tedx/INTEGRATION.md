# Plugging the pace meter into ArtaCast

Repo state read: `ArtaQuest/artasite` @ `2f88f2d` (main, 2026-12-15). Nothing in that repo was changed.

## What ArtaCast's speech pipeline is (verified in code)

| Source | Where | What it delivers |
|---|---|---|
| **Browser Web Speech API** (`SpeechRecognition`, `continuous`, `interimResults`, `lang = navigator.language`) on each participant's mic | [live-transcript.ts L350-L352](https://github.com/ArtaQuest/artasite/blob/2f88f2d379cc4ad8d5d9473f384b595158dacfa9/artaquest-web/src/lib/live-transcript.ts#L350-L352), result handler L360-L400 | Phrase-level `isFinal` results and interim hypotheses. **No timestamps at all** - `startMs`/`endMs` are invented from `Date.now()` (`utterStartedMs = first result - 1200 ms`, `endMs = time the final arrives`) ([L365](https://github.com/ArtaQuest/artasite/blob/2f88f2d379cc4ad8d5d9473f384b595158dacfa9/artaquest-web/src/lib/live-transcript.ts#L365)). Interims are revised by the browser. Peers' captions travel over the WebRTC data channel as `CaptionPacket`. |
| **Relay faster-whisper** (Azure VM, `asr_worker.py`, model `base`, int8, CPU; language auto-detected unless `ASR_LANG`) on the mixed 16 kHz live audio | [asr_worker.py L21-L24, L90-L94](https://github.com/ArtaQuest/artasite/blob/2f88f2d379cc4ad8d5d9473f384b595158dacfa9/tools/artacast-live-relay/asr_worker.py#L21-L24), [server.mjs L342-L376](https://github.com/ArtaQuest/artasite/blob/2f88f2d379cc4ad8d5d9473f384b595158dacfa9/tools/artacast-live-relay/server.mjs#L342-L376), client side [live-transcript.ts L301-L320](https://github.com/ArtaQuest/artasite/blob/2f88f2d379cc4ad8d5d9473f384b595158dacfa9/artaquest-web/src/lib/live-transcript.ts#L301-L320) | JSON lines `{text, final, start_s, end_s}` per **utterance** (energy-VAD: 500 ms silence ends one, 14 s of voiced audio force-ends one, interim re-transcription every 1.2 s). `without_timestamps=True` so **no per-word times**; `start_s/end_s` are 0.1 s stream-frame clocks and `end_s` already includes the 0.5 s silence that ended the utterance. Interim = full re-decode of the utterance so far (earlier words may change). Not diarised (host meter only). |
| **Gemini** (post show only) | [artacast-finish.py L472, L1544](https://github.com/ArtaQuest/artasite/blob/2f88f2d379cc4ad8d5d9473f384b595158dacfa9/tools/artacast-live-relay/artacast-finish.py#L472) | Diarised **word-timestamp** transcript in seconds - used for the post-production pace report, not live. |

There is **no Azure Speech SDK** anywhere: "Azure" is the VM that hosts the relay. Nothing is measured in 100 ns ticks; times are ms (browser) or seconds (relay).

Existing pace code: `WpmSpeedometer.tsx` (0-300 WPM gauge, zones 120/180), `live-transcript.ts` ticker L480-L540 (**60 s window** with an EMA needle), `wpm-stats.ts` + `features/golive/neonCStats.ts` (10 s clock-aligned bins, 6-bin rolling SD, EMA tau 60 s; tokens are stamped at the moment the page **first sees the line**, `speechAdapter.ts`), server mirror `tools/artacast-live-relay/wpm.mjs` (60 s window, words stamped at `Date.now()` on arrival), constants `wpm-constants.json` (mean 150, green 117-183, std 18, green 12-24).
Client language: TypeScript/React (`artaquest-web`, Vite, tests run with `node --test` on `.ts`).

## Where the meter goes

1. Copy `artacast-pace-meter.ts` to `artaquest-web/src/lib/pace-meter.ts` and `artacast-pace-meter.test.ts` next to it; add the test to the `npm test` list in `package.json`. (Server side, `tools/artacast-live-relay` can get the `.mjs` the same way `neonCStats.mjs` is generated - `node:module stripTypeScriptTypes`.)
2. In `useLiveTranscript` ([live-transcript.ts L181](https://github.com/ArtaQuest/artasite/blob/2f88f2d379cc4ad8d5d9473f384b595158dacfa9/artaquest-web/src/lib/live-transcript.ts#L181)) keep one `LivePaceMeter({ displayDelayS: 2 })` per uid in a ref.
3. **What feeds the meter** - the existing `ingestCaption(uid, speaker, pkt)` already sees *both* sources (browser results and relay transcripts), final and interim:
   * `pkt.final`  -> `meter.pushPhrase(countSpokenWords(text), pkt.startMs / 1000, pkt.endMs / 1000)`
   * `!pkt.final` -> `meter.setInterim(countSpokenWords(text), pkt.startMs / 1000, pkt.endMs / 1000)`
   Interims are essential: with finals only a 14 s utterance is invisible until it ends (RMSE of the 30 s speed 26 WPM vs 6 WPM, see `../latency_sim.json`).
4. **One clock.** Relay `start_s/end_s` are seconds on the relay stream clock, browser `startMs/endMs` are ms since `callStartedAt`. Convert relay times to the call clock once (offset = call-clock arrival of the first relay final minus its `end_s` minus ~1 s) before feeding them; do not mix the two clocks in one meter. The meter itself only needs all times on one clock.
5. In the existing 500 ms ticker call `meter.tick(Math.floor(relNowMs / 1000))` once per second per uid; render `feltSpeedWpm` on the needle (drop the 60 s window + 0.45/0.28 EMA for this path) and `feltAccelWpmPerS` as the trend arrow; `null` means warm-up.
6. Do **not** stamp words at page-arrival time (`speechAdapter.ts`, `wpm.mjs ingest`) for anything shorter than ~60 s: in the delivery simulation this gives RMSE 71 WPM on the 10 s speed and corr 0.19 on the acceleration (`../latency_sim.json`, "words stamped at ARRIVAL").

## Recommended live display

| Item | Setting | Why (numbers from this folder) |
|---|---|---|
| Needle | **30 s trailing speed** (`feltSpeedWpm`), refreshed every **1 s**, no extra EMA (CSS transition ~0.4 s is enough) | The raw 10 s speed carries +-30 WPM of pure counting noise (SD of a steady speaker); real pace variation is ~20 WPM. 30 s: noise 17 WPM, lag 15 s. 60 s (today) lags 30 s. |
| Display delay | `displayDelayS = 2` | Simulated with ASSUMED relay latencies (final +1.0 s after the utterance end, interim every 1.2 s + 0.6 s decode): with 2 s the 30 s speed is unbiased (+0.3 WPM, RMSE 6.4 WPM, corr 0.986) vs -6 WPM at 0 s and -1.2 at 1 s. **Assumed latencies - calibrate** by playing a known-rate clip into a rehearsal and moving the delay until bias is ~0. |
| Warm-up | no needle for the first **30 s** of audio, no acceleration for **40 s** | windows need to be full; show "warming up". |
| Target | **150 WPM**, green **120-180** (65% of all 30 s readings in TEDx talks fall inside 117-183, 61% inside 120-180); TEDx talk-average IQR 134-171 | `artacast/targets.json` |
| Acceleration | **arrow on `feltAccelWpmPerS`**: calm if |a| < 1.0 WPM/s (10 WPM per 10 s), amber 1.0-2.5, **alert > 2.5 WPM/s (25 WPM per 10 s) held >= 3 s** | pooled TEDx readings: median 0.93, p75 1.63, p90 2.46 WPM/s; only 9.6% of normal readings exceed 2.5. |
| Do not show | raw 10 s speed / raw 10 s acceleration as a number | 91% of the raw acceleration variance is counting noise (`../noise_scale.json`). |
| Steadiness (existing 6-bin SD meter) | re-centre its green band: TEDx median 27, IQR 24-32 (per-talk mean 21-37, p10-p90); today's 12-24 holds only 37% of TEDx readings | The 18 +-6 target matches the *real* variation (~20 WPM) but the bin SD also contains the ~30 WPM counting noise. |

## Verification in this folder
`python3 compare_ts_py.py` replays 7 scripts (real talks: per-word oracle, relay feed with interims + 2 s delay, Web Speech feed + 3 s delay, manual cues) through `live_meter.py` and `artacast-pace-meter.ts` (node 24) and requires identical JSON - result: all 18,980 readings bit-identical. `node --test artacast-pace-meter.test.ts` (6 tests) and `tsc --strict --erasableSyntaxOnly` pass.
