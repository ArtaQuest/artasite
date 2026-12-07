// The YouTube encoding for ArtaCast Live — one place, so the test can read exactly what ships.
// YouTube Live's recommendation for 1080p30 H.264 is ~10 Mbit/s; the composite is 1920×1080 drawn
// from 30 fps cameras, so 60 fps or 1440p would only repeat or upscale pixels that do not exist.
//
// WHERE THE PICTURE IS MADE. The overlays (wordmark, lower-thirds, the topic/question card and its
// one-time accent glow) are drawn by the HOST'S BROWSER on the episode canvas, together with the
// cameras (artaquest-web src/lib/episode-frame.ts). The relay never composites: it gets one finished
// 1920×1080 picture and does exactly three things to it — normalise its colour to BT.709 limited
// range (below), hold 30 fps constant, and encode H.264 for YouTube. No scaling, no overlay pass.
export const VIDEO_KBPS = Number(process.env.VIDEO_KBPS || 10000);
export const AUDIO_KBPS = Number(process.env.AUDIO_KBPS || 320);
export const FPS = Number(process.env.FPS || 30);
// x264 preset: as slow (= as good per bit) as the CPU can sustain in real time. "faster" holds
// 1080p30 on 4 dedicated vCPUs with headroom; "medium" wants ~6–8. Watch for "speed=" < 1.0x.
export const PRESET = /^(ultrafast|superfast|veryfast|faster|fast|medium|slow)$/.test(process.env.X264_PRESET || "") ? process.env.X264_PRESET : "faster";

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

export function ffmpegArgs(target, env = process.env, colour = {}) {
  const kbps = Number(env.VIDEO_KBPS || VIDEO_KBPS);
  const gop = FPS * 2; // a keyframe every 2 s, as YouTube asks
  return [
    "-hide_banner", "-loglevel", "warning",
    "-fflags", "+genpts", "-thread_queue_size", "1024",
    "-i", "pipe:0",
    "-map", "0:v:0", "-map", "0:a:0?",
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
    // AAC-LC, 48 kHz stereo (the browser mix is 48 kHz already — no resampling), high bitrate.
    // aresample async: a gap or overlap in the browser's audio timestamps (a tab that stalled, an
    // AudioContext that hiccupped) is filled or trimmed so the sound stays on the picture.
    "-af", "aresample=async=1:first_pts=0",
    "-c:a", "aac", "-b:a", `${AUDIO_KBPS}k`, "-ar", "48000", "-ac", "2",
    "-f", "flv", "-flvflags", "no_duration_filesize", target,
  ];
}
