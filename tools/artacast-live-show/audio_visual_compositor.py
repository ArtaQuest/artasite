#!/usr/bin/env python3
"""
Artacast Audio-Only CPU Visual Compositor (FFmpeg + Async ZMQ Controller).
- Spawns & supervises CPU-only 720p30 ffmpeg with 48 kHz AAC 160 kbps (-14 LUFS / -1 dBTP)
- Artastyle palette: neutral dark-gray cosmos (#101014), Yang Orange (#FFA642) host,
  Yin Blue (#42A6FF) guest & in-zone pace meter, Rare Purple (#A642FF <=5%) Q&A accent
- Montserrat-Bold & Inter-Medium fonts, 'AI voices' badge, live waveforms, captions, pace meters, Q&A card
- Lazy active-speaker auto-switch: >=2.5s silence + >=400ms speech + >=1.5s hold, 700ms cosine ease-in-out
- Loads speaker card metadata from PERSONAS_PATH
"""
import asyncio
import contextlib
import json
import math
import os
import signal
import statistics
import textwrap
import threading
import time
from pathlib import Path
import zmq
import zmq.asyncio

PERSONAS_PATH = os.environ.get("PERSONAS_PATH", "/etc/artacast/personas.json")
FONT_HEAD = os.environ.get("FONT_HEAD", "/opt/artacast/assets/fonts/Montserrat-Bold.ttf")
FONT_BODY = os.environ.get("FONT_BODY", "/opt/artacast/assets/fonts/Inter-Medium.ttf")
BG_IMAGE = os.environ.get("COSMOS_BG", "/opt/artacast/assets/cosmos_bg.png")
ZMQ_ADDR = "tcp://127.0.0.1:5555"

SILENCE_BEFORE_CUT_SEC = float(os.environ.get("SWITCH_SILENCE_SEC", "2.5"))
MIN_SPEECH_CONFIRM_SEC = 0.40
MIN_HOLD_SEC = 1.50
FADE_DURATION_SEC = 0.70
FADE_FPS = 30

CAPTIONS_FILE = "/tmp/artacast_captions.txt"
PACE_INZONE_FILE = "/tmp/artacast_pace_inzone.txt"
PACE_OUTZONE_FILE = "/tmp/artacast_pace_outzone.txt"
QA_OVERLAY_FILE = "/tmp/artacast_qa_overlay.txt"

SCENE_WEIGHTS = {
    "host":  (1.0, 0.0, 0.0),
    "guest": (0.0, 1.0, 0.0),
    "split": (0.0, 0.0, 1.0),
}


def choose_scene(
    *,
    current: str,
    forced_split: bool,
    now: float,
    last_switch: float,
    transitioning: bool,
    speaking: dict,
    speech_start: dict,
    silent_since: dict,
) -> str | None:
    """Scene to ease toward, or None to hold.

    Auto-switch waits for about 2.5 s of the other speaker's silence, 400 ms of
    confirmed speech, and a 1.5 s hold so a breath does not cut the picture.
    The 700 ms cosine crossfade itself lives in ease_to().
    """
    if transitioning:
        return None
    if forced_split:
        return "split" if current != "split" else None
    if now - last_switch < MIN_HOLD_SEC:
        return None
    h_talk = bool(speaking.get("host"))
    g_talk = bool(speaking.get("guest"))
    if (not h_talk and not g_talk) or (h_talk and g_talk):
        return None
    if g_talk and not h_talk:
        if (
            current != "guest"
            and (now - silent_since["host"]) >= SILENCE_BEFORE_CUT_SEC
            and (now - speech_start["guest"]) >= MIN_SPEECH_CONFIRM_SEC
        ):
            return "guest"
    elif h_talk and not g_talk:
        if (
            current != "host"
            and (now - silent_since["guest"]) >= SILENCE_BEFORE_CUT_SEC
            and (now - speech_start["host"]) >= MIN_SPEECH_CONFIRM_SEC
        ):
            return "host"
    return None


def pace_readout(wpm_window: list[float], wpm: float) -> tuple[str, bool]:
    """STD of the recent WPM window. Engaging is 29–39; Monotone is below 26; Erratic is above 47."""
    std = statistics.pstdev(wpm_window) if len(wpm_window) >= 2 else 0.0
    if std < 26.0:
        zone = "MONOTONE"
    elif std > 47.0:
        zone = "ERRATIC"
    elif 29.0 <= std <= 39.0:
        zone = "ENGAGING"
    else:
        zone = "ACCEPTABLE"
    in_zone = zone == "ENGAGING"
    label = f"PACE {int(round(wpm))} WPM  •  STD {std:.1f}  [{zone}]"
    return label, in_zone


def ensure_background(path: str) -> None:
    """Write a flat #101014 1280×720 plate when the Artastyle still is not on disk."""
    if os.path.isfile(path) and os.path.getsize(path) > 0:
        return
    parent = os.path.dirname(path)
    if parent:
        os.makedirs(parent, exist_ok=True)
    import subprocess
    subprocess.run(
        [
            "ffmpeg", "-y", "-hide_banner", "-loglevel", "error",
            "-f", "lavfi", "-i", "color=c=0x101014:s=1280x720:r=1",
            "-frames:v", "1", path,
        ],
        check=True,
    )


def load_personas() -> dict:
    with open(PERSONAS_PATH, encoding="utf-8") as f:
        return json.load(f)


def esc_drawtext(s: str) -> str:
    return s.replace("\\", "\\\\").replace(":", "\\:").replace("'", "\\'")


def write_atomic(path: str, text: str):
    tmp = f"{path}.tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(tmp, path)


def build_ffmpeg_cmd(personas: dict, sink: str, *, limit_sec: float | None = None) -> list[str]:
    if str(sink).startswith("rtmp"):
        raise ValueError("ffmpeg sink must be a local file; the ingest URL belongs in a mode-600 file")
    host = personas["speakers"]["host"]
    guest = personas["speakers"]["guest"]

    h_init = esc_drawtext(host["initials"])
    h_name = esc_drawtext(host["display_name"])
    h_dept = esc_drawtext(host["department"])
    g_init = esc_drawtext(guest["initials"])
    g_name = esc_drawtext(guest["display_name"])
    g_dept = esc_drawtext(guest["department"])

    filter_complex = (
        f"[1:a]asplit=2[ha_mix][ha_wave];"
        f"[2:a]asplit=2[ga_mix][ga_wave];"
        f"[ha_mix]aresample=48000:async=1:first_pts=0,aformat=channel_layouts=stereo[ha];"
        f"[ga_mix]aresample=48000:async=1:first_pts=0,aformat=channel_layouts=stereo[ga];"
        f"[ha][ga]amix=inputs=2:duration=longest:dropout_transition=2:normalize=0,"
        f"loudnorm=I=-14:TP=-1.0:LRA=11,aresample=48000:async=1[aout];"
        f"[ha_wave]showwaves=s=440x64:mode=cline:rate=30:colors=0xFFA642@0.95,split=2[hw1][hw2];"
        f"[ga_wave]showwaves=s=440x64:mode=cline:rate=30:colors=0x42A6FF@0.95,split=2[gw1][gw2];"
        f"[0:v]scale=1280:720,format=yuv420p,"
        f"drawbox=x=80:y=124:w=520:h=316:color=0x161619@0.88:t=fill,"
        f"drawbox=x=680:y=124:w=520:h=316:color=0x161619@0.88:t=fill,"
        f"drawbox=x=112:y=158:w=92:h=92:color=0x232328@0.98:t=fill,"
        f"drawbox=x=712:y=158:w=92:h=92:color=0x232328@0.98:t=fill,"
        f"drawtext=fontfile={FONT_HEAD}:text='{h_init}':fontsize=34:fontcolor=0xFFA642:x=131:y=190,"
        f"drawtext=fontfile={FONT_HEAD}:text='{h_name}':fontsize=28:fontcolor=0xF5F5F7:x=224:y=170,"
        f"drawtext=fontfile={FONT_BODY}:text='{h_dept}':fontsize=18:fontcolor=0xA1A1AA:x=224:y=210,"
        f"drawtext=fontfile={FONT_HEAD}:text='{g_init}':fontsize=34:fontcolor=0x42A6FF:x=736:y=190,"
        f"drawtext=fontfile={FONT_HEAD}:text='{g_name}':fontsize=28:fontcolor=0xF5F5F7:x=824:y=170,"
        f"drawtext=fontfile={FONT_BODY}:text='{g_dept}':fontsize=18:fontcolor=0xA1A1AA:x=824:y=210,"
        f"drawtext=fontfile={FONT_HEAD}:text='AI VOICES':fontsize=14:fontcolor=0xD4D4D8:"
        f"box=1:boxcolor=0x161619@0.90:boxborderw=8:x=36:y=28,"
        f"split=3[bg_h][bg_g][bg_s];"
        f"[bg_h]drawbox=x=80:y=124:w=520:h=316:color=0xFFA642@0.95:t=4[bg_hb];"
        f"[bg_hb][hw1]overlay=x=120:y=342[scene_host];"
        f"[bg_g]drawbox=x=680:y=124:w=520:h=316:color=0x42A6FF@0.95:t=4[bg_gb];"
        f"[bg_gb][gw1]overlay=x=720:y=342[scene_guest];"
        f"[bg_s]drawbox=x=80:y=124:w=520:h=316:color=0xFFA642@0.95:t=4,"
        f"drawbox=x=680:y=124:w=520:h=316:color=0x42A6FF@0.95:t=4[bg_sb];"
        f"[bg_sb][hw2]overlay=x=120:y=342[bg_sb1];"
        f"[bg_sb1][gw2]overlay=x=720:y=342[scene_split];"
        f"[scene_host][scene_guest][scene_split]mix@switcher=inputs=3:weights=0\\ 0\\ 1:duration=longest,"
        f"zmq=b=tcp\\\\://127.0.0.1\\\\:5555,"
        f"drawtext=textfile={PACE_INZONE_FILE}:reload=1:expansion=none:fontfile={FONT_HEAD}:"
        f"fontsize=16:fontcolor=0x42A6FF:box=1:boxcolor=0x161619@0.90:boxborderw=9:x=w-tw-36:y=26,"
        f"drawtext=textfile={PACE_OUTZONE_FILE}:reload=1:expansion=none:fontfile={FONT_HEAD}:"
        f"fontsize=16:fontcolor=0xA1A1AA:box=1:boxcolor=0x161619@0.90:boxborderw=9:x=w-tw-36:y=26,"
        f"drawtext=textfile={QA_OVERLAY_FILE}:reload=1:expansion=none:fontfile={FONT_BODY}:"
        f"fontsize=19:fontcolor=0xF5F5F7:line_spacing=6:box=1:boxcolor=0x161619@0.94:boxborderw=14:x=80:y=464,"
        f"drawbox=x=80:y=464:w=5:h=52:color=0xA642FF@0.95:t=fill:enable='gt(t,715)*lt(t,900)',"
        f"drawtext=textfile={CAPTIONS_FILE}:reload=1:expansion=none:fontfile={FONT_BODY}:"
        f"fontsize=21:fontcolor=0xF5F5F7:line_spacing=6:box=1:boxcolor=0x101014@0.88:boxborderw=12:x=(w-tw)/2:y=h-th-28[vout]"
    )

    return [
        "ffmpeg", "-hide_banner", "-loglevel", "warning", "-progress", "pipe:1", "-nostats",
        "-loop", "1", "-r", "30", "-i", BG_IMAGE,
        "-thread_queue_size", "2048", "-f", "s16le", "-ar", "48000", "-ac", "1", "-i", host["fifo"],
        "-thread_queue_size", "2048", "-f", "s16le", "-ar", "48000", "-ac", "1", "-i", guest["fifo"],
        "-filter_complex", filter_complex,
        "-map", "[vout]", "-map", "[aout]",
        "-c:v", "libx264", "-profile:v", "high", "-level", "3.1",
        "-preset", "veryfast", "-tune", "zerolatency",
        "-b:v", "1500k", "-minrate", "1500k", "-maxrate", "1500k", "-bufsize", "3000k",
        "-x264-params", "nal-hrd=cbr:force-cfr=1:scenecut=0",
        "-pix_fmt", "yuv420p", "-r", "30", "-fps_mode", "cfr",
        "-g", "60", "-keyint_min", "60", "-sc_threshold", "0",
        "-c:a", "aac", "-b:a", "160k", "-ar", "48000", "-ac", "2",
        "-max_interleave_delta", "0",
        *(["-t", str(limit_sec)] if limit_sec else []),
        "-f", "mp4" if limit_sec else "flv", sink,
    ]


class AudioVisualCompositor:
    def __init__(self, personas: dict, rtmps_url: str):
        self.personas = personas
        self.rtmps_url = rtmps_url
        self.stop_ev = asyncio.Event()
        self.ffmpeg_proc: asyncio.subprocess.Process | None = None

        self.zmq_ctx = zmq.asyncio.Context()
        self.zmq_sock = self.zmq_ctx.socket(zmq.REQ)
        self.zmq_sock.setsockopt(zmq.RCVTIMEO, 250)
        self.zmq_sock.setsockopt(zmq.LINGER, 0)
        self.zmq_sock.connect(ZMQ_ADDR)

        now = time.monotonic()
        self.current_scene = "split"
        self.forced_split = True
        self.last_switch_ts = now
        self.transitioning = False
        self.speaking = {"host": False, "guest": False}
        self.speech_start = {"host": 0.0, "guest": 0.0}
        self.silent_since = {"host": now, "guest": now}
        self.wpm_window: list[float] = []
        self._push_stop: threading.Event | None = None
        self._word_seq = 0
        self._episode_t0 = time.monotonic()
        from neon_c_overlay import DualSpeakerOverlayController, OverlaySidecarLoop
        side = Path(os.environ.get("NEON_C_SIDECAR_DIR", "/tmp/artacast-meters"))
        side.mkdir(parents=True, exist_ok=True)
        self.meters = DualSpeakerOverlayController(side)
        self.meters.reset_episode("live")
        self.meter_loop = OverlaySidecarLoop(self.meters)
        self.meter_loop.start()

        for path in (CAPTIONS_FILE, PACE_INZONE_FILE, QA_OVERLAY_FILE):
            write_atomic(path, "")
        write_atomic(PACE_OUTZONE_FILE, "PACE -- WPM  •  STD --  [TARGET 29-39]")

        ensure_background(BG_IMAGE)
        for role in ("host", "guest"):
            fifo = personas["speakers"][role]["fifo"]
            if not os.path.exists(fifo):
                os.mkfifo(fifo)

    async def _send_weights(self, w_h: float, w_g: float, w_s: float):
        cmd = f"mix@switcher weights {w_h:.4f} {w_g:.4f} {w_s:.4f}"
        try:
            await self.zmq_sock.send_string(cmd)
            await self.zmq_sock.recv_string()
        except zmq.ZMQError:
            # Reconnect REQ socket cleanly if ffmpeg restarted mid-command
            self.zmq_sock.close()
            self.zmq_sock = self.zmq_ctx.socket(zmq.REQ)
            self.zmq_sock.setsockopt(zmq.RCVTIMEO, 250)
            self.zmq_sock.setsockopt(zmq.LINGER, 0)
            self.zmq_sock.connect(ZMQ_ADDR)

    async def ease_to(self, target_scene: str):
        if target_scene == self.current_scene or self.transitioning:
            return
        self.transitioning = True
        src = SCENE_WEIGHTS[self.current_scene]
        dst = SCENE_WEIGHTS[target_scene]
        steps = max(1, int(FADE_DURATION_SEC * FADE_FPS))
        dt = FADE_DURATION_SEC / steps

        print(f"[Compositor] Easing {self.current_scene.upper()} -> {target_scene.upper()} ({int(FADE_DURATION_SEC * 1000)}ms)")
        for i in range(1, steps + 1):
            if self.stop_ev.is_set():
                break
            t = i / steps
            e = 0.5 * (1.0 - math.cos(math.pi * t))
            w = tuple(src[k] + (dst[k] - src[k]) * e for k in range(3))
            await self._send_weights(*w)
            await asyncio.sleep(dt)

        self.current_scene = target_scene
        self.last_switch_ts = time.monotonic()
        self.transitioning = False

    def update_speech(self, role: str, is_speaking: bool):
        now = time.monotonic()
        if is_speaking and not self.speaking[role]:
            self.speaking[role] = True
            self.speech_start[role] = now
        elif not is_speaking and self.speaking[role]:
            self.speaking[role] = False
            self.silent_since[role] = now

    async def evaluate_loop(self):
        while not self.stop_ev.is_set():
            await asyncio.sleep(0.05)
            if self.transitioning:
                continue

            now = time.monotonic()
            nxt = choose_scene(
                current=self.current_scene,
                forced_split=self.forced_split,
                now=now,
                last_switch=self.last_switch_ts,
                transitioning=self.transitioning,
                speaking=self.speaking,
                speech_start=self.speech_start,
                silent_since=self.silent_since,
            )
            if nxt:
                await self.ease_to(nxt)

    async def bus_loop(self):
        while not self.stop_ev.is_set():
            try:
                reader, _ = await asyncio.open_connection("127.0.0.1", 8765)
                while not self.stop_ev.is_set():
                    line = await reader.readline()
                    if not line:
                        break
                    ev = json.loads(line)
                    t = ev.get("type")

                    if t == "speech_state":
                        self.update_speech(ev["role"], bool(ev["speaking"]))
                    elif t == "transcript":
                        speaker = ev["speaker"]
                        text = ev["text"]
                        wrapped = "\n".join(textwrap.wrap(f"{speaker}: {text}", width=76)[:2])
                        await asyncio.to_thread(write_atomic, CAPTIONS_FILE, wrapped)

                        words = text.split()
                        dur = max(float(ev.get("duration_sec", len(words) / 2.46)), 0.5)
                        wpm = round((len(words) / dur) * 60.0)
                        self.wpm_window.append(wpm)
                        self.wpm_window = self.wpm_window[-10:]
                        self._ingest_words(ev, words, dur)
                        label, in_zone = pace_readout(self.wpm_window, wpm)
                        if in_zone:
                            await asyncio.to_thread(write_atomic, PACE_INZONE_FILE, label)
                            await asyncio.to_thread(write_atomic, PACE_OUTZONE_FILE, "")
                        else:
                            await asyncio.to_thread(write_atomic, PACE_INZONE_FILE, "")
                            await asyncio.to_thread(write_atomic, PACE_OUTZONE_FILE, label)
                    elif t == "clock":
                        cue = ev.get("cue", "")
                        if "01:00" in cue:
                            self.forced_split = False
                        elif "14:00" in cue:
                            self.forced_split = True
                            await asyncio.to_thread(write_atomic, QA_OVERLAY_FILE, "")
                    elif t == "qa_on_air":
                        q = ev["question"]
                        card = f"TOP QUESTION ({q.get('votes_count', 1)} votes) — @{q['author_handle']}:\n{q['question_text']}"
                        await asyncio.to_thread(write_atomic, QA_OVERLAY_FILE, card)
                        self.forced_split = True
                        asyncio.get_running_loop().call_later(12.0, setattr, self, "forced_split", False)
            except Exception as e:
                print(f"[Compositor] EventBus reconnect ({e})...")
                await asyncio.sleep(1.0)

    def _ingest_words(self, ev: dict, words: list[str], dur: float) -> None:
        """Per-speaker word timestamps on the episode clock the 1 Hz meter loop uses."""
        from neon_c_overlay import SpeakerWordEvent
        role = ev.get("role")
        if role not in ("host", "guest"):
            handle = str(ev.get("speaker", ""))
            host_handle = str(self.personas.get("speakers", {}).get("host", {}).get("handle", ""))
            role = "host" if handle and handle == host_handle else "guest"
        elapsed = (time.monotonic() - self._episode_t0) * 1000.0
        dur_ms = max(dur, 0.05) * 1000.0
        start = max(0.0, elapsed - dur_ms)
        step = dur_ms / max(len(words), 1)
        for i, word in enumerate(words):
            self._word_seq += 1
            self.meters.ingest_event(
                SpeakerWordEvent(role, word, start + i * step, self.meters.episode_id, self.meters.nonce, self._word_seq)
            )

    def _local_sink(self) -> str:
        """FLV path ffmpeg may open. An ingest URL is written to a mode-600 file instead."""
        sink = self.rtmps_url
        if not str(sink).startswith("rtmp"):
            return sink
        from rtmps_push import push_flv, read_url_file, write_url_file
        run_dir = Path(os.environ.get("ARTACAST_RUN_DIR", "/tmp/artacast-run"))
        run_dir.mkdir(parents=True, exist_ok=True)
        url_file = run_dir / "show-rtmps.url"
        write_url_file(sink, url_file)
        fifo = run_dir / "show.flv"
        if fifo.exists() and not fifo.is_fifo():
            fifo.unlink()
        if not fifo.exists():
            os.mkfifo(fifo, 0o600)
        self._push_stop = threading.Event()

        def _push() -> None:
            try:
                url = read_url_file(url_file)
                fd = os.open(fifo, os.O_RDWR)
                with os.fdopen(fd, "rb", buffering=0) as flv:
                    push_flv(url, flv, self._push_stop)
            except Exception as exc:
                print(f"[Compositor] RTMPS push stopped ({type(exc).__name__})")

        threading.Thread(target=_push, name="rtmps-push", daemon=True).start()
        return str(fifo)

    async def ffmpeg_loop(self):
        cmd = build_ffmpeg_cmd(self.personas, self._local_sink())
        while not self.stop_ev.is_set():
            print("[Compositor] Starting CPU ffmpeg (720p30 1500k + AAC 160k 48kHz -14 LUFS)...")
            self.ffmpeg_proc = await asyncio.create_subprocess_exec(
                *cmd, stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.STDOUT
            )
            try:
                assert self.ffmpeg_proc.stdout is not None
                while not self.stop_ev.is_set():
                    line_b = await self.ffmpeg_proc.stdout.readline()
                    if not line_b:
                        break
                    line = line_b.decode("utf-8", "ignore").strip()
                    if line.startswith(("bitrate=", "speed=", "drop_frames=")):
                        if line.startswith("speed="):
                            print(f"[Compositor Health] {line}")
            finally:
                await self._reap_ffmpeg()
            if not self.stop_ev.is_set():
                print("[Compositor] ffmpeg exited; restarting in 2s...")
                await asyncio.sleep(2.0)

    async def _reap_ffmpeg(self):
        if self.ffmpeg_proc and self.ffmpeg_proc.returncode is None:
            with contextlib.suppress(ProcessLookupError):
                self.ffmpeg_proc.terminate()
            try:
                await asyncio.wait_for(self.ffmpeg_proc.wait(), timeout=5.0)
            except asyncio.TimeoutError:
                with contextlib.suppress(ProcessLookupError):
                    self.ffmpeg_proc.kill()
                await self.ffmpeg_proc.wait()

    async def run(self):
        loop = asyncio.get_running_loop()
        for sig in (signal.SIGINT, signal.SIGTERM):
            loop.add_signal_handler(sig, self.stop_ev.set)

        tasks = [
            asyncio.create_task(self.ffmpeg_loop()),
            asyncio.create_task(self.bus_loop()),
            asyncio.create_task(self.evaluate_loop()),
        ]
        await self.stop_ev.wait()
        if self._push_stop is not None:
            self._push_stop.set()
        self.meter_loop.stop()
        for t in tasks:
            t.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
        await self._reap_ffmpeg()
        self.zmq_sock.close()
        self.zmq_ctx.term()


if __name__ == "__main__":
    rtmps = os.environ.get("YOUTUBE_RTMPS_URL")
    if not rtmps:
        raise RuntimeError("YOUTUBE_RTMPS_URL must be set.")
    asyncio.run(AudioVisualCompositor(load_personas(), rtmps).run())
