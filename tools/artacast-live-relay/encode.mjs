// The YouTube encoding for ArtaCast Live — one place, so the test can read exactly what ships.
// YouTube Live's recommendation for 1080p30 H.264 is ~10 Mbit/s; the composite is 1920×1080 drawn
// from 30 fps cameras, so 60 fps or 1440p would only repeat or upscale pixels that do not exist.
//
// WHERE THE PICTURE IS MADE. The overlays (wordmark, lower-thirds, the topic/question card and its
// one-time accent glow) are drawn by the HOST'S BROWSER on the episode canvas, together with the
// cameras (artaquest-web src/lib/episode-frame.ts). The default relay never composites: it gets one
// finished 1920×1080 picture and does exactly three things to it — normalise its colour to BT.709
// limited range (below), hold 30 fps constant, and encode H.264 for YouTube. No scaling, no overlay
// pass. NEON_C_OVERLAY=1 is the exception: withNeonCOverlay adds the pace-meter PNG as a second
// input and centers that 1280×148 strip above YouTube's bottom 120 px player-controls safe zone.
// The default args stay bare.
export const VIDEO_KBPS = Number(process.env.VIDEO_KBPS || 10000);
export const AUDIO_KBPS = Number(process.env.AUDIO_KBPS || 320);
export const FPS = Number(process.env.FPS || 30);
// x264 preset: as slow (= as good per bit) as the CPU can sustain in real time. "faster" holds
// 1080p30 on 4 dedicated vCPUs with headroom; "medium" wants ~6–8. Watch for "speed=" < 1.0x.
export const PRESET = /^(ultrafast|superfast|veryfast|faster|fast|medium|slow)$/.test(process.env.X264_PRESET || "") ? process.env.X264_PRESET : "faster";

// Opt-in 1280×148 pace-meter strip placement on 1920×1080: horizontally centered (x=320) and
// sitting at y=800..948, leaving a 12 px margin above YouTube's bottom 120 px controls zone (y=960..1080).
export const OVERLAY_X = 320;
export const OVERLAY_Y = 800;

/**
 * Compute the 0-based ffmpeg input index for a given `-i <source>` argument in `args`.
 * Returns -1 if `source` is not present as an input.
 */
export function findInputIndex(args, source) {
  let idx = 0;
  for (let i = 0; i < args.length - 1; i++) {
    if (args[i] === "-i") {
      if (args[i + 1] === source) return idx;
      idx++;
      i++;
    }
  }
  return -1;
}

/**
 * The picture's colour as the browser's WebM declares it (Matroska Colour element, in the first
 * chunk MediaRecorder sends). Chrome's canvas capture is BT.709 either way, but its RANGE depends on
 * the machine: a GPU-composited canvas comes out limited ("tv", 16–235), a software-rendered one
 * FULL ("pc", 0–255, transfer sRGB). For H.264 the bitstream says so too, but a VP8 bitstream cannot
 * — ffmpeg's VP8 decoder always reports limited BT.601 — so the container is the only source that is
 * right for both codecs. Returns { range: "tv"|"pc"|"", matrix: "bt709"|"bt601"|"" } ("" = not said).
 */
export function webmColour(buf) {
  const b = Buffer.isBuffer(buf) ? buf : Buffer.from(buf || []);
  // the uint child right after an element id: size byte 0x81 (1-byte vint), then the value
  const uint = (id) => {
    const at = b.indexOf(Buffer.from(id));
    return at >= 0 && at + id.length + 1 < b.length && b[at + id.length] === 0x81 ? b[at + id.length + 1] : -1;
  };
  // only trust them inside a Colour master (0x55B0), which itself only exists inside a video track
  if (b.indexOf(Buffer.from([0x55, 0xb0])) < 0) return { range: "", matrix: "" };
  const r = uint([0x55, 0xb9]), m = uint([0x55, 0xb1]);
  return {
    range: r === 1 ? "tv" : r === 2 ? "pc" : "",
    matrix: m === 1 ? "bt709" : m === 5 || m === 6 ? "bt601" : "",
  };
}

/**
 * The one video filter: → yuv420p, BT.709 matrix, limited range, tagged BT.709 throughout. A
 * limited-range BT.709 input passes through untouched; a full-range one is scaled to 16–235 once
 * (≈ 5% of one core at 1080p30). Without it, a software-rendered host sent YouTube full-range
 * pixels labelled limited (VP8) or full-range-with-sRGB tags (H.264): the brand greys #0D0D0F and
 * #161619 crushed to black, or depended on the player honouring a rare flag.
 */
export function videoFilter(colour = {}) {
  const inRange = colour.range || "auto";
  // Chrome's canvas capture is BT.709 in every path measured; a container that says 601 is converted.
  const inMatrix = colour.matrix || "bt709";
  return [
    `scale=in_range=${inRange}:out_range=tv:in_color_matrix=${inMatrix}:out_color_matrix=bt709`,
    "format=yuv420p",
    "setparams=range=tv:colorspace=bt709:color_primaries=bt709:color_trc=bt709",
  ].join(",");
}

/**
 * Realtime broadcast audio mastering chain on the Azure relay (~1.5% of 1 vCPU at 48 kHz):
 *   1. aresample=async=1:first_pts=0 — fills browser timestamp gaps so sound stays locked to picture
 *   2. highpass=f=70                 — strips desk thumps, AC hum and plosive rumble
 *   3. afftdn=nf=-22                 — realtime FFT spectral noise reduction
 *   4. equalizer 220 Hz / 3.4 kHz    — cuts room boxiness and lifts vocal intelligibility
 *   5. acompressor 2.5:1             — smooth speech levelling across host and guest
 *   6. alimiter limit=0.891 (−1 dBTP)— YouTube true-peak ceiling
 */
export function audioFilter(env = process.env) {
  if (String(env.AUDIO_POSTPROC || "1") === "0") return "aresample=async=1:first_pts=0";
  return [
    "aresample=async=1:first_pts=0",
    "highpass=f=70",
    "afftdn=nf=-22",
    "equalizer=f=220:t=q:w=1.2:g=-2",
    "equalizer=f=3400:t=q:w=1.1:g=2",
    "acompressor=threshold=0.1:ratio=2.5:attack=10:release=150:makeup=1.5",
    "alimiter=limit=0.891:level=false",
  ].join(",");
}

/**
 * Broadcast finishing chain when audio has already been denoised by server DeepFilterNet3:
 * omits `afftdn` to prevent double-denoising artifacts while preserving HPF, gentle EQ,
 * levelling compressor, and -1 dBTP true-peak limiter.
 */
export function audioFilterEnhanced(env = process.env) {
  if (String(env.AUDIO_POSTPROC || "1") === "0") return "aresample=async=1:first_pts=0";
  return [
    "aresample=async=1:first_pts=0",
    "highpass=f=70",
    "equalizer=f=220:t=q:w=1.2:g=-1.5",
    "equalizer=f=3400:t=q:w=1.1:g=1.5",
    "acompressor=threshold=0.1:ratio=2.5:attack=10:release=150:makeup=1.5",
    "alimiter=limit=0.891:level=false",
  ].join(",");
}

export function ffmpegArgs(target, env = process.env, colour = {}, opts = {}) {
  const kbps = Number(env.VIDEO_KBPS || VIDEO_KBPS);
  const gop = FPS * 2; // a keyframe every 2 s, as YouTube asks
  const useServerAudio = Boolean(opts.serverAudioPipe);
  const serverIn = useServerAudio
    ? ["-thread_queue_size", "1024", "-f", "s16le", "-ar", "48000", "-ac", "1", "-i", "pipe:4"]
    : [];
  const inputs = [
    "-hide_banner", "-loglevel", "warning",
    "-fflags", "+genpts", "-thread_queue_size", "1024",
    "-i", "pipe:0",
    ...serverIn,
  ];
  const serverAudioIdx = useServerAudio ? findInputIndex(inputs, "pipe:4") : -1;
  const audioMap = useServerAudio && serverAudioIdx >= 0 ? `${serverAudioIdx}:a:0` : "0:a:0?";
  const asrOut = opts.asrPipe ? [
    "-map", "0:a:0?", "-vn",
    "-af", "aresample=async=1:first_pts=0,highpass=f=70",
    "-ac", "1", "-ar", "16000", "-c:a", "pcm_s16le", "-f", "s16le", "pipe:3",
  ] : [];
  return [
    ...inputs,
    ...asrOut,
    "-map", "0:v:0", "-map", audioMap,
    "-vf", videoFilter(colour),
    // Constant frame rate out of a variable-timestamp MediaRecorder input.
    "-fps_mode", "cfr", "-r", String(FPS),
    // Quality over latency: no zerolatency tune (it disables lookahead and B-frames); YouTube's
    // "normal" latency mode already buffers far more than the ~0.6 s this adds.
    "-c:v", "libx264", "-preset", PRESET, "-profile:v", "high", "-level:v", "4.2", "-bf", "2",
    "-pix_fmt", "yuv420p", "-g", String(gop), "-keyint_min", String(gop), "-sc_threshold", "0",
    // The stream's colour, said in the H.264 VUI as well, so YouTube never has to guess.
    "-color_range", "tv", "-colorspace", "bt709", "-color_primaries", "bt709", "-color_trc", "bt709",
    // CBR, which is what YouTube's ingest wants: steady bitrate, 2 s of buffer.
    "-b:v", `${kbps}k`, "-minrate", `${kbps}k`, "-maxrate", `${kbps}k`, "-bufsize", `${kbps * 2}k`, "-x264-params", "nal-hrd=cbr:force-cfr=1",
    // AAC-LC, 48 kHz stereo (the browser mix is 48 kHz already — no resampling), high bitrate,
    // with realtime spectral denoise, vocal EQ, levelling compressor and −1 dBTP peak limiting.
    "-af", useServerAudio ? audioFilterEnhanced(env) : audioFilter(env),
    "-c:a", "aac", "-b:a", `${AUDIO_KBPS}k`, "-ar", "48000", "-ac", "2",
    "-f", "flv", "-flvflags", "no_duration_filesize", target,
  ];
}

/**
 * Opt-in pace-meter PNG on the existing 1920×1080 encode.
 *
 * The reviewed audio-card graph scaled the show to 1280×720 and set shortest=1. This keeps the
 * shipping 1080p colour chain, centers the 1280×148 strip above YouTube's bottom 120 px player
 * controls (x=320, y=800 → y=800..948, safely above y=960), and does not use shortest=1 — a
 * stalled meter pipe must not end the YouTube output. eof_action=repeat holds the last frame
 * ffmpeg has already decoded.
 */
export function withNeonCOverlay(args, pipePath) {
  const out = args.slice();
  const inputAt = out.indexOf("pipe:0");
  if (inputAt < 0) throw new Error("pace overlay expects the WebM input on pipe:0");
  const prevServerIdx = findInputIndex(out, "pipe:4");
  out.splice(inputAt + 1, 0, "-f", "image2pipe", "-vcodec", "png", "-r", "1", "-i", pipePath);
  const overlayIdx = findInputIndex(out, pipePath);
  const nextServerIdx = findInputIndex(out, "pipe:4");
  if (prevServerIdx >= 0 && nextServerIdx >= 0 && nextServerIdx !== prevServerIdx) {
    for (let i = 0; i < out.length - 1; i++) {
      if (out[i] === "-map" && (out[i + 1] === `${prevServerIdx}:a:0` || out[i + 1] === `${prevServerIdx}:a:0?`)) {
        out[i + 1] = out[i + 1].endsWith("?") ? `${nextServerIdx}:a:0?` : `${nextServerIdx}:a:0`;
      }
    }
  }
  const vfAt = out.indexOf("-vf");
  if (vfAt < 0) throw new Error("pace overlay expects a -vf chain");
  const chain = out[vfAt + 1];
  const graph = `[0:v]${chain}[base];[${overlayIdx}:v]format=rgba[hud];[base][hud]overlay=x=${OVERLAY_X}:y=${OVERLAY_Y}:eof_action=repeat[outv]`;
  out.splice(vfAt, 2, "-filter_complex", graph, "-map", "[outv]");
  for (let i = 0; i < out.length - 1; i++) {
    if (out[i] === "-map" && out[i + 1] === "0:v:0") {
      out.splice(i, 2);
      break;
    }
  }
  return out;
}
