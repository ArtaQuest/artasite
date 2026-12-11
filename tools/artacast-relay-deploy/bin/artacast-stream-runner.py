#!/usr/bin/env python3
"""
24/7 CPU FFmpeg RTMPS supervisor for artacast-relay.
- Hosts a local Unix-socket 48 kHz stereo s16le PCM bus (/run/artacast/audio.sock).
- Feeds continuous 20 ms PCM frames to FFmpeg stdin (live audio when a show is connected,
  digital silence during intermissions) and flushes stale queued audio immediately on disconnect.
- Renders an Orbit v2 CPU visual (#0D0D0F/#161619 cosmos, #FFA642 Yang waveform, #42A6FF Yin accents,
  reloadable slate with expansion=none) at 1080p30 BT.709 limited range.
- Sends systemd sd_notify READY=1 / WATCHDOG=1 ONLY while FFmpeg progress advances.
- Survives network blips with jittered exponential backoff and redacts YT_STREAM_KEY from logs.
"""
import collections
import json
import os
import random
import signal
import socket
import stat
import subprocess
import sys
import threading
import time
from pathlib import Path

SAMPLE_RATE = 48000
CHANNELS = 2
BYTES_PER_SAMPLE = 2
CHUNK_MS = 20
CHUNK_BYTES = int(SAMPLE_RATE * CHANNELS * BYTES_PER_SAMPLE * CHUNK_MS / 1000)  # 3840 bytes
SILENCE_CHUNK = b"\x00" * CHUNK_BYTES

STALL_TIMEOUT_S = 20.0
MAX_CONSECUTIVE_FAILS = 8
BACKOFF_MIN_S = 2.0
BACKOFF_MAX_S = 30.0
HEALTHY_RESET_S = 60.0


def sd_notify(msg: str) -> None:
    addr = os.environ.get("NOTIFY_SOCKET")
    if not addr:
        return
    if addr.startswith("@"):
        addr = "\0" + addr[1:]
    try:
        with socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM) as s:
            s.sendto(msg.encode("utf-8"), addr)
    except OSError:
        pass


def atomic_write_text(path: str, text: str) -> None:
    os.makedirs(os.path.dirname(path), exist_ok=True)
    tmp = f"{path}.tmp.{os.getpid()}"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(tmp, path)


def write_url_file(url_path: Path, rtmps_target: str) -> None:
    """Publish the RTMPS ingest URL atomically as mode 0600.

    The URL contains YT_STREAM_KEY. It is written to a temp file opened with
    0600, then renamed into place, so a crash cannot leave a world-readable key.
    """
    url = rtmps_target.strip()
    if not url.startswith("rtmp"):
        raise ValueError("refusing a non-rtmp ingest URL")
    url_path.parent.mkdir(parents=True, exist_ok=True)
    tmp = url_path.with_suffix(".url.tmp")
    fd = os.open(
        str(tmp),
        os.O_WRONLY | os.O_CREAT | os.O_TRUNC,
        0o600,
    )
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            fh.write(url + "\n")
        os.chmod(tmp, 0o600)
    except Exception:
        tmp.unlink(missing_ok=True)
        raise
    os.replace(tmp, url_path)
    os.chmod(url_path, 0o600)


class AudioBus:
    """Accepts one active PCM producer on a Unix stream socket; pads silence on underrun."""

    def __init__(self, sock_path: str):
        self.sock_path = sock_path
        self.queue = collections.deque(maxlen=100)  # <= 2.0 s jitter buffer
        self.lock = threading.Lock()
        self.stop_event = threading.Event()
        self.producer_connected = False
        self.server_sock = None
        self.thread = threading.Thread(target=self._serve, daemon=True)

    def start(self) -> None:
        os.makedirs(os.path.dirname(self.sock_path), exist_ok=True)
        try:
            os.unlink(self.sock_path)
        except FileNotFoundError:
            pass
        self.server_sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        self.server_sock.bind(self.sock_path)
        os.chmod(self.sock_path, 0o660)
        self.server_sock.listen(4)
        self.server_sock.settimeout(1.0)
        self.thread.start()

    def _serve(self) -> None:
        while not self.stop_event.is_set():
            try:
                conn, _ = self.server_sock.accept()
            except socket.timeout:
                continue
            except OSError:
                break
            self.producer_connected = True
            buf = bytearray()
            conn.settimeout(1.0)
            try:
                while not self.stop_event.is_set():
                    try:
                        data = conn.recv(16384)
                    except socket.timeout:
                        continue
                    if not data:
                        break
                    buf.extend(data)
                    while len(buf) >= CHUNK_BYTES:
                        chunk = bytes(buf[:CHUNK_BYTES])
                        del buf[:CHUNK_BYTES]
                        with self.lock:
                            self.queue.append(chunk)
            except OSError:
                pass
            finally:
                self.producer_connected = False
                # Clear buffered tail so intermission silence starts immediately with zero stale bleed
                with self.lock:
                    self.queue.clear()
                try:
                    conn.close()
                except OSError:
                    pass

    def pop_chunk(self) -> bytes:
        with self.lock:
            if self.queue:
                return self.queue.popleft()
        return SILENCE_CHUNK

    def stop(self) -> None:
        self.stop_event.set()
        if self.server_sock:
            try:
                self.server_sock.close()
            except OSError:
                pass
        try:
            os.unlink(self.sock_path)
        except OSError:
            pass


def build_ffmpeg_cmd(flv_out: str, slate_file: str, font_path: str, preset: str, v_bitrate: str, a_bitrate: str, fps: int) -> list[str]:
    if str(flv_out).startswith("rtmp"):
        raise ValueError("ffmpeg output must be a local FLV path")
    esc_slate = slate_file.replace("\\", "/").replace(":", "\\:").replace("'", "\\'")
    esc_font = font_path.replace("\\", "/").replace(":", "\\:").replace("'", "\\'")
    # Orbit v2 dark cosmos (#0D0D0F / #161619), Yang Orange (#FFA642) waveform, Yin Blue (#42A6FF) trim, expansion=none on slate
    vfilt = (
        f"color=c=0x0D0D0F:s=1920x1080:r={fps}[bg];"
        f"[bg]drawbox=x=96:y=160:w=1728:h=760:color=0x161619:t=fill,"
        f"drawbox=x=96:y=160:w=1728:h=4:color=0x42A6FF:t=fill,"
        f"drawbox=x=96:y=916:w=1728:h=4:color=0x42A6FF:t=fill,"
        f"drawtext=fontfile='{esc_font}':text='ARTACAST · LIVE AUDIO INTERVIEW':fontcolor=0xFFA642:fontsize=36:x=140:y=210,"
        f"drawtext=fontfile='{esc_font}':textfile='{esc_slate}':reload=1:expansion=none:fontcolor=0xE6E6EC:fontsize=42:x=140:y=280[panel];"
        f"[0:a]showwaves=s=1640x360:mode=cline:rate={fps}:colors=0xFFA642[sw];"
        f"[panel][sw]overlay=(W-w)/2:430,format=yuv420p[vout]"
    )
    gop = str(fps * 2)
    bufsize = str(int(v_bitrate.rstrip("kK")) * 2) + "k" if v_bitrate.lower().endswith("k") else "9000k"
    return [
        "ffmpeg",
        "-hide_banner",
        "-loglevel", "warning",
        "-progress", "pipe:1",
        "-f", "s16le",
        "-ar", str(SAMPLE_RATE),
        "-ac", str(CHANNELS),
        "-i", "pipe:0",
        "-filter_complex", vfilt,
        "-map", "[vout]",
        "-map", "0:a:0",
        "-c:v", "libx264",
        "-preset", preset,
        "-tune", "zerolatency",
        "-b:v", v_bitrate,
        "-maxrate", v_bitrate,
        "-bufsize", bufsize,
        "-g", gop,
        "-keyint_min", gop,
        "-sc_threshold", "0",
        "-vsync", "cfr",
        "-r", str(fps),
        "-color_primaries", "bt709",
        "-color_trc", "bt709",
        "-colorspace", "bt709",
        "-color_range", "tv",
        "-pix_fmt", "yuv420p",
        "-c:a", "aac",
        "-b:a", a_bitrate,
        "-ar", str(SAMPLE_RATE),
        "-ac", str(CHANNELS),
        "-f", "flv",
        "-flvflags", "no_duration_filesize",
        flv_out,
    ]


def main() -> int:
    rtmps_url = os.environ.get("YT_RTMPS_URL", "rtmps://a.rtmp.youtube.com/live2").strip().rstrip("/")
    stream_key = os.environ.get("YT_STREAM_KEY", "").strip()
    if not stream_key or stream_key == "REPLACE_ME":
        print("[artacast-stream] ERROR: YT_STREAM_KEY is unset or placeholder in /etc/artacast/youtube.env", file=sys.stderr, flush=True)
        time.sleep(30)
        return 1

    audio_sock = os.environ.get("ARTACAST_AUDIO_SOCK", "/run/artacast/audio.sock")
    slate_file = os.environ.get("ARTACAST_SLATE_FILE", "/run/artacast/slate.txt")
    status_file = os.environ.get("ARTACAST_STREAM_STATUS_FILE", "/run/artacast/stream-status.json")
    log_dir = os.environ.get("ARTACAST_LOG_DIR", "/var/log/artacast")
    font_path = os.environ.get("ARTACAST_FONT_PATH", "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf")
    preset = os.environ.get("ARTACAST_FFMPEG_PRESET", "veryfast")
    v_bitrate = os.environ.get("ARTACAST_VIDEO_BITRATE", "4500k")
    a_bitrate = os.environ.get("ARTACAST_AUDIO_BITRATE", "192k")
    fps = int(os.environ.get("ARTACAST_FPS", "30"))

    os.makedirs(log_dir, exist_ok=True)
    if not os.path.isfile(slate_file):
        atomic_write_text(slate_file, "STANDBY · Next 15-minute ArtaCast interview starting soon\n")

    stopping = threading.Event()

    def on_sig(signum, _frame):
        print(f"[artacast-stream] received signal {signum}, shutting down", flush=True)
        stopping.set()

    signal.signal(signal.SIGTERM, on_sig)
    signal.signal(signal.SIGINT, on_sig)

    bus = AudioBus(audio_sock)
    bus.start()
    sd_notify("READY=1\nSTATUS=Audio bus ready, starting RTMPS push")

    rtmps_target = f"{rtmps_url}/{stream_key}"
    url_path = os.environ.get("ARTACAST_RTMPS_URL_FILE", "/run/artacast/rtmps.url")
    fifo_path = os.environ.get("ARTACAST_FLV_FIFO", "/run/artacast/program.flv")
    show_dir = os.path.dirname(os.path.abspath(__file__))
    repo_show = os.path.normpath(os.path.join(show_dir, "..", "..", "artacast-live-show"))
    for candidate in (show_dir, repo_show, os.path.join(os.environ.get("ARTACAST_REPO", "/opt/artacast/repo"), "tools", "artacast-live-show")):
        if candidate and candidate not in sys.path and os.path.isdir(candidate):
            sys.path.insert(0, candidate)
    from rtmps_push import push_flv
    write_url_file(Path(url_path), rtmps_target)
    if os.path.exists(fifo_path) and not stat.S_ISFIFO(os.stat(fifo_path).st_mode):
        os.remove(fifo_path)
    if not os.path.exists(fifo_path):
        os.mkfifo(fifo_path, 0o600)
    def _push() -> None:
        try:
            from rtmps_push import read_url_file
            url = read_url_file(__import__("pathlib").Path(url_path))
            fd = os.open(fifo_path, os.O_RDWR)
            with os.fdopen(fd, "rb", buffering=0) as flv:
                push_flv(url, flv, stopping)
        except Exception as exc:
            print(f"[artacast-stream] RTMPS push stopped ({type(exc).__name__})", file=sys.stderr, flush=True)

    threading.Thread(target=_push, name="rtmps-push", daemon=True).start()
    child_env = {k: v for k, v in os.environ.items() if k not in ("YT_STREAM_KEY", "ARTACAST_RTMPS_URL")}
    backoff = BACKOFF_MIN_S
    consecutive_fails = 0
    log_path = os.path.join(log_dir, "stream.log")

    try:
        while not stopping.is_set():
            cmd = build_ffmpeg_cmd(fifo_path, slate_file, font_path, preset, v_bitrate, a_bitrate, fps)
            if stream_key and stream_key in " ".join(cmd):
                print("[artacast-stream] refusing to start ffmpeg with the stream key on the command line", file=sys.stderr, flush=True)
                return 1
            proc = subprocess.Popen(
                cmd,
                stdin=subprocess.PIPE,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                env=child_env,
                bufsize=0,
            )
            started_mono = time.monotonic()
            state = {"frame": 0, "out_time_us": 0, "speed": "", "last_progress": time.monotonic()}
            proc_done = threading.Event()

            def feed_audio():
                next_t = time.monotonic()
                try:
                    while not proc_done.is_set() and not stopping.is_set():
                        chunk = bus.pop_chunk()
                        proc.stdin.write(chunk)
                        next_t += CHUNK_MS / 1000.0
                        sleep_s = next_t - time.monotonic()
                        if sleep_s > 0:
                            time.sleep(sleep_s)
                        elif sleep_s < -0.5:
                            next_t = time.monotonic()
                except (BrokenPipeError, OSError, ValueError):
                    pass
                finally:
                    try:
                        proc.stdin.close()
                    except OSError:
                        pass

            def read_progress():
                try:
                    for raw_line in iter(proc.stdout.readline, b""):
                        line = raw_line.decode("utf-8", "replace").strip()
                        if "=" not in line:
                            continue
                        k, v = line.split("=", 1)
                        if k == "frame" and v.isdigit():
                            state["frame"] = int(v)
                        elif k == "out_time_us" and v.lstrip("-").isdigit():
                            val = int(v)
                            if val > state["out_time_us"]:
                                state["out_time_us"] = val
                                state["last_progress"] = time.monotonic()
                        elif k == "speed":
                            state["speed"] = v
                except OSError:
                    pass

            def read_stderr():
                with open(log_path, "a", encoding="utf-8") as lf:
                    try:
                        for raw_line in iter(proc.stderr.readline, b""):
                            line = raw_line.decode("utf-8", "replace").replace(stream_key, "[REDACTED]")
                            lf.write(f"{time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime())} {line}")
                            lf.flush()
                    except OSError:
                        pass

            t_feed = threading.Thread(target=feed_audio, daemon=True)
            t_prog = threading.Thread(target=read_progress, daemon=True)
            t_err = threading.Thread(target=read_stderr, daemon=True)
            t_feed.start()
            t_prog.start()
            t_err.start()

            last_notify = 0.0
            last_status = 0.0
            while proc.poll() is None and not stopping.is_set():
                now_m = time.monotonic()
                stall_age = now_m - state["last_progress"]
                if stall_age > STALL_TIMEOUT_S:
                    print(f"[artacast-stream] FFmpeg stalled for {stall_age:.1f}s, killing for reconnect", file=sys.stderr, flush=True)
                    proc.kill()
                    break
                if now_m - started_mono >= HEALTHY_RESET_S:
                    backoff = BACKOFF_MIN_S
                    consecutive_fails = 0
                if now_m - last_notify >= 10.0:
                    sd_notify(f"WATCHDOG=1\nSTATUS=Streaming frame={state['frame']} speed={state['speed']} producer={bus.producer_connected}")
                    last_notify = now_m
                if now_m - last_status >= 2.0:
                    atomic_write_text(
                        status_file,
                        json.dumps({
                            "ok": True,
                            "pid": proc.pid,
                            "ts": int(time.time()),
                            "frame": state["frame"],
                            "out_time_us": state["out_time_us"],
                            "speed": state["speed"],
                            "producer_connected": bus.producer_connected,
                            "uptime_s": round(now_m - started_mono, 1),
                        }) + "\n",
                    )
                    last_status = now_m
                time.sleep(0.5)

            proc_done.set()
            if proc.poll() is None:
                proc.terminate()
                try:
                    proc.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    proc.kill()
                    proc.wait()
            rc = proc.returncode
            t_feed.join(timeout=2)
            t_prog.join(timeout=2)
            t_err.join(timeout=2)

            if stopping.is_set():
                break

            consecutive_fails += 1
            atomic_write_text(
                status_file,
                json.dumps({"ok": False, "ts": int(time.time()), "rc": rc, "consecutive_fails": consecutive_fails}) + "\n",
            )
            print(f"[artacast-stream] FFmpeg exited rc={rc} (fails={consecutive_fails}), retrying in {backoff:.1f}s", file=sys.stderr, flush=True)
            if consecutive_fails >= MAX_CONSECUTIVE_FAILS:
                print("[artacast-stream] too many consecutive failures; exiting for systemd restart", file=sys.stderr, flush=True)
                return 1

            wait_until = time.monotonic() + backoff + random.uniform(0.0, 1.0)
            while time.monotonic() < wait_until and not stopping.is_set():
                sd_notify("WATCHDOG=1\nSTATUS=Reconnecting to YouTube RTMPS")
                time.sleep(1.0)
            backoff = min(BACKOFF_MAX_S, backoff * 2.0)
    finally:
        bus.stop()
        sd_notify("STOPPING=1")
    return 0


if __name__ == "__main__":
    sys.exit(main())

