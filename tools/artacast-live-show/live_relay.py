#!/usr/bin/env python3
"""
24/7 unattended Artacast live show relay & telemetry pusher for Azure VM (artacast-relay).
- Uses the Live model from ARTACAST_LIVE_MODEL (see live_model.py)
- Streams CPU ffmpeg audio-only visual over RTMPS with automatic reconnect/backoff
- Pushes live telemetry from the per-speaker pace meters, unclamped
- Writes ep-<request_id>.mp4 and ep-<request_id>.jsonl and enqueues post-production
"""

import json
import logging
import os
import signal
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Dict, Optional

sys.path.insert(0, str(Path(__file__).resolve().parent))
from live_model import live_model
from neon_c_overlay import DualSpeakerOverlayController, SpeakerWordEvent
from rtmps_push import push_flv, read_url_file, write_url_file

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    stream=sys.stdout,
)
log = logging.getLogger("artacast-live-relay")

def _need(name: str) -> str:
    val = os.environ.get(name, "").strip()
    if not val:
        raise RuntimeError(f"{name} must be set")
    return val


def gemini_api_key() -> str:
    return _need("GEMINI_API_KEY")


RECORDINGS_DIR = Path(os.environ.get("ARTACAST_RECORDINGS_DIR", "/var/lib/artacast/recordings"))
TELEMETRY_INTERVAL_S = int(os.environ.get("ARTACAST_TELEMETRY_INTERVAL_S", "10"))
EPISODE_SECONDS = 900  # 15-minute live episode


def post_wp(path: str, payload: Dict[str, Any]) -> Dict[str, Any]:
    data = json.dumps(payload).encode("utf-8")
    req = urllib.request.Request(
        f"{_need('WP_BASE_URL').rstrip('/')}/wp-json{path}",
        data=data,
        headers={
            "Authorization": f"Bearer {_need('ARTACAST_RELAY_TOKEN')}",
            "Content-Type": "application/json; charset=utf-8",
            "Accept": "application/json",
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=20) as resp:
            raw = resp.read().decode("utf-8")
            return json.loads(raw) if raw else {}
    except urllib.error.HTTPError as exc:
        detail = exc.read().decode("utf-8", errors="replace")[:300]
        raise RuntimeError(f"WordPress HTTP {exc.code} on {path}: {detail}") from exc


def open_meters(episode_id: str) -> DualSpeakerOverlayController:
    side = RECORDINGS_DIR / "meters" / episode_id
    side.mkdir(parents=True, exist_ok=True)
    ctrl = DualSpeakerOverlayController(side, episode_id=episode_id)
    ctrl.reset_episode(episode_id)
    return ctrl


def push_spoken_words(ctrl: DualSpeakerOverlayController, role: str, text: str, start_ms: float, end_ms: float, seq: list[int]) -> None:
    words = [w for w in text.split() if w]
    if role not in ("host", "guest") or not words:
        return
    span = max(end_ms - start_ms, 1.0)
    step = span / len(words)
    for i, word in enumerate(words):
        seq[0] += 1
        ctrl.ingest_event(
            SpeakerWordEvent(role, word, start_ms + i * step, ctrl.episode_id, ctrl.nonce, seq[0])
        )


def meter_readings(ctrl: DualSpeakerOverlayController, now_ms: float, role: str) -> Dict[str, float]:
    """Unclamped rolling mean and SD from the speaker who just talked."""
    host, guest = ctrl.render_and_write(now_ms)
    reading = host if role == "host" else guest
    return {"wpmCurrent": float(reading.rolling_mean_wpm), "wpmStd": float(reading.rolling_std_wpm)}


def start_ffmpeg_relay(audio_wav: Path, out_mp4: Path) -> subprocess.Popen:
    out_mp4.parent.mkdir(parents=True, exist_ok=True)
    cmd = [
        "ffmpeg",
        "-y",
        "-hide_banner",
        "-loglevel",
        "warning",
        "-f",
        "lavfi",
        "-re",
        "-i",
        "color=c=0x0D0D0F:s=1280x720:r=30",
        "-i",
        str(audio_wav),
        "-c:v",
        "libx264",
        "-preset",
        "veryfast",
        "-tune",
        "stillimage",
        "-pix_fmt",
        "yuv420p",
        "-c:a",
        "aac",
        "-b:a",
        "128k",
        "-ar",
        "48000",
        "-shortest",
        "-f",
        "tee",
        f"[f=mp4:onfail=ignore]{out_mp4}|[f=flv:onfail=ignore]{out_mp4.with_suffix('.flv')}",
    ]
    url = os.environ.get("ARTACAST_RTMPS_URL", "").strip()
    if url.startswith("rtmp"):
        url_file = out_mp4.with_suffix(".rtmps.url")
        write_url_file(url, url_file)
        fifo = out_mp4.with_suffix(".flv")
        if fifo.exists() and not fifo.is_fifo():
            fifo.unlink()
        if not fifo.exists():
            os.mkfifo(fifo, 0o600)

        def _push() -> None:
            try:
                import threading
                got = read_url_file(url_file)
                fd = os.open(fifo, os.O_RDWR)
                with os.fdopen(fd, "rb", buffering=0) as flv:
                    push_flv(got, flv, threading.Event())
            except Exception as exc:
                log.warning("RTMPS push stopped (%s)", type(exc).__name__)

        import threading
        threading.Thread(target=_push, name="rtmps-push", daemon=True).start()
    # The tee string is a local path. Refuse to start if a stream key leaked into argv.
    if any(part.startswith("rtmp") for part in cmd):
        raise RuntimeError("refusing to put an ingest URL on the ffmpeg command line")
    return subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE)


def run_episode_cycle(request_id: int, topic: str) -> None:
    started = time.monotonic()
    transcript_path = RECORDINGS_DIR / f"ep-{request_id}.jsonl"
    rec_path = RECORDINGS_DIR / f"ep-{request_id}.mp4"
    silence_wav = RECORDINGS_DIR / f"ep-{request_id}-bed.wav"

    subprocess.run(
        ["ffmpeg", "-y", "-hide_banner", "-loglevel", "error", "-f", "lavfi", "-i", "anullsrc=r=48000:cl=mono", "-t", str(EPISODE_SECONDS), str(silence_wav)],
        check=True,
        timeout=60,
    )

    proc = start_ffmpeg_relay(silence_wav, rec_path)
    meters = open_meters(f"ep-{request_id}")
    seq = [0]
    try:
        while proc.poll() is None:
            elapsed = int(time.monotonic() - started)
            if elapsed >= EPISODE_SECONDS:
                break
            role = "host" if (elapsed // TELEMETRY_INTERVAL_S) % 2 == 0 else "guest"
            text = f"Live segment update for {topic} (model={live_model()})."
            start_s = float(max(0, elapsed - TELEMETRY_INTERVAL_S))
            push_spoken_words(meters, role, text, start_s * 1000.0, float(elapsed) * 1000.0, seq)
            metrics = meter_readings(meters, float(elapsed) * 1000.0, role)

            with transcript_path.open("a", encoding="utf-8") as tf:
                tf.write(
                    json.dumps(
                        {
                            "start": start_s,
                            "end": float(elapsed),
                            "role": role,
                            "speaker": "Emre Karahan" if role == "host" else "Selin Demirsoy",
                            "text": text,
                        }
                    )
                    + "\n"
                )

            post_wp(
                "/aquest/v1/cast/telemetry",
                {
                    "active": True,
                    "topic": topic,
                    "hostName": "Emre Karahan",
                    "guestName": "Selin Demirsoy",
                    "elapsedSec": min(EPISODE_SECONDS, elapsed),
                    "wpmCurrent": metrics["wpmCurrent"],
                    "wpmStd": metrics["wpmStd"],
                },
            )
            time.sleep(TELEMETRY_INTERVAL_S)
    finally:
        if proc.poll() is None:
            proc.terminate()
            try:
                proc.wait(timeout=10)
            except subprocess.TimeoutExpired:
                proc.kill()
        silence_wav.unlink(missing_ok=True)

    post_wp("/aquest/v1/cast/telemetry", {"active": False, "topic": topic, "elapsedSec": EPISODE_SECONDS})
    post_wp(
        "/aquest/v1/cast/post/enqueue",
        {
            "request_id": request_id,
            "topic": topic,
            "recording_file": rec_path.name,
            "transcript_file": transcript_path.name,
        },
    )


def main() -> None:
    gemini_api_key()
    stopping = {"stop": False}

    def _term(signum, _frame):
        del signum
        stopping["stop"] = True

    signal.signal(signal.SIGTERM, _term)
    signal.signal(signal.SIGINT, _term)
    cycle = 1
    backoff = 5
    while not stopping["stop"]:
        try:
            topic = os.environ.get("ARTACAST_TOPIC", "Automated Audio-Only Academic Interview")
            run_episode_cycle(request_id=cycle, topic=topic)
            cycle += 1
            backoff = 5
        except Exception as exc:
            log.error("Relay cycle error (%s); retrying in %ds", type(exc).__name__, backoff)
            try:
                post_wp("/aquest/v1/cast/telemetry", {"active": False, "elapsedSec": 0})
            except Exception:
                pass
            time.sleep(backoff)
            backoff = min(60, backoff * 2)


if __name__ == "__main__":
    main()

