// The YouTube encoding for ArtaCast Live — one place, so the test can read exactly what ships.
// YouTube Live's recommendation for 1080p30 H.264 is ~10 Mbit/s; the composite is 1920×1080 drawn
// from 30 fps cameras, so 60 fps or 1440p would only repeat or upscale pixels that do not exist.
export const VIDEO_KBPS = Number(process.env.VIDEO_KBPS || 10000);
export const AUDIO_KBPS = Number(process.env.AUDIO_KBPS || 320);
export const FPS = Number(process.env.FPS || 30);
// x264 preset: as slow (= as good per bit) as the CPU can sustain in real time. "faster" holds
// 1080p30 on 4 dedicated vCPUs with headroom; "medium" wants ~6–8. Watch for "speed=" < 1.0x.
export const PRESET = /^(ultrafast|superfast|veryfast|faster|fast|medium|slow)$/.test(process.env.X264_PRESET || "") ? process.env.X264_PRESET : "faster";

export function ffmpegArgs(target, env = process.env) {
  const kbps = Number(env.VIDEO_KBPS || VIDEO_KBPS);
  const gop = FPS * 2; // a keyframe every 2 s, as YouTube asks
  return [
    "-hide_banner", "-loglevel", "warning",
    "-fflags", "+genpts", "-thread_queue_size", "1024",
    "-i", "pipe:0",
    "-map", "0:v:0", "-map", "0:a:0?",
    // Constant frame rate out of a variable-timestamp MediaRecorder input.
    "-fps_mode", "cfr", "-r", String(FPS),
    // Quality over latency: no zerolatency tune (it disables lookahead and B-frames); YouTube's
    // "normal" latency mode already buffers far more than the 0.5 s this adds.
    "-c:v", "libx264", "-preset", PRESET, "-profile:v", "high", "-level:v", "4.2", "-bf", "2",
    "-pix_fmt", "yuv420p", "-g", String(gop), "-keyint_min", String(gop), "-sc_threshold", "0",
    // CBR, which is what YouTube's ingest wants: steady bitrate, 2 s of buffer.
    "-b:v", `${kbps}k`, "-minrate", `${kbps}k`, "-maxrate", `${kbps}k`, "-bufsize", `${kbps * 2}k`, "-x264-params", "nal-hrd=cbr:force-cfr=1",
    // AAC-LC, 48 kHz stereo (the browser mix is 48 kHz already — no resampling), high bitrate.
    "-c:a", "aac", "-b:a", `${AUDIO_KBPS}k`, "-ar", "48000", "-ac", "2",
    "-f", "flv", "-flvflags", "no_duration_filesize", target,
  ];
}
