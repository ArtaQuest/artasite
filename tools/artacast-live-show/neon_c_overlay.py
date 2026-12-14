from __future__ import annotations

import collections
import io
import json
import math
import os
import random
import re
import secrets
import signal
import socket
import subprocess
import sys
import tempfile
import threading
import time
from collections import deque
from dataclasses import dataclass, field
from pathlib import Path
from typing import Callable, Deque, Dict, Iterable, List, Literal, Optional, Sequence, TextIO, Tuple

sys.path.insert(0, str(Path(__file__).resolve().parent))
from live_model import live_model

SpeakerRole = Literal["host", "guest"]
SteadinessLabel = Literal["Engaging", "Acceptable", "Monotone", "Erratic"]

WPM_CONSTANTS = {
    "WINDOW_MS": 60000,
    "BIN_MS": 10000,
    "BINS": 6,
    "DENOM_FLOOR_MS": 4000,
    "MEAN_TARGET": 150,
    "MEAN_GREEN_MIN": 117,
    "MEAN_GREEN_MAX": 183,
    "STD_TARGET": 18,
    "STD_GREEN_MIN": 12,
    "STD_GREEN_MAX": 24,
    "STALE_MS": 5000,
    "PUSH_MS": 1500,
}

PACE_TARGET_MEAN = float(WPM_CONSTANTS["MEAN_TARGET"])
PACE_ZONE_LOW = float(WPM_CONSTANTS["MEAN_GREEN_MIN"])
PACE_ZONE_HIGH = float(WPM_CONSTANTS["MEAN_GREEN_MAX"])
STD_TARGET = float(WPM_CONSTANTS["STD_TARGET"])
STD_ENGAGING_LOW = float(WPM_CONSTANTS["STD_GREEN_MIN"])
STD_ENGAGING_HIGH = float(WPM_CONSTANTS["STD_GREEN_MAX"])
STD_ACCEPTABLE_LOW = float(WPM_CONSTANTS["STD_GREEN_MIN"])
STD_ACCEPTABLE_HIGH = float(WPM_CONSTANTS["STD_GREEN_MAX"])

BIN_DURATION_MS = float(WPM_CONSTANTS["BIN_MS"])
ROLLING_WINDOW_MS = float(WPM_CONSTANTS["WINDOW_MS"])
DENOM_FLOOR_MS = float(WPM_CONSTANTS["DENOM_FLOOR_MS"])
WINDOW_BINS = int(WPM_CONSTANTS["BINS"])
LISTENING_HOLD_MS = 10_000.0

SAMPLE_RATE = 48_000
CHANNELS = 2
CHUNK_MS = 20
CHUNK_BYTES = int(SAMPLE_RATE * CHANNELS * 2 * CHUNK_MS / 1000)  # 3840 bytes
SILENCE_CHUNK = b"\x00" * CHUNK_BYTES

SECRET_ENV_KEYS = ("YT_STREAM_KEY", "YOUTUBE_STREAM_KEY", "ARTACAST_RTMPS_URL", "GEMINI_API_KEY")


def is_overlay_enabled(env: Optional[Dict[str, str]] = None) -> bool:
    """Return True by default; disable only when NEON_C_OVERLAY is set to 0/false/no/off."""
    source = env if env is not None else os.environ
    raw = source.get("NEON_C_OVERLAY", "1").strip().lower()
    return raw not in {"0", "false", "no", "off"}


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


@dataclass(frozen=True)
class SpeakerWordEvent:
    """Per-speaker word event emitted by the #139 Gemini Live audio/caption compositor."""

    speaker: SpeakerRole
    word: str
    ts_ms: float
    episode_id: str = ""
    nonce: str = ""
    seq: int = 0


@dataclass(frozen=True)
class BinWpmSample:
    """Completed 10-second active-speech bin sample."""

    bin_index: int
    start_ms: float
    end_ms: float
    word_count: int
    wpm: float


@dataclass(frozen=True)
class SpeakerMeterReading:
    """Rolling 30-second telemetry snapshot for one speaker."""

    speaker: SpeakerRole
    rolling_mean_wpm: float
    rolling_std_wpm: float
    pace_in_zone: bool
    steadiness_label: SteadinessLabel
    steadiness_in_zone: bool
    both_in_zone: bool
    is_listening: bool
    window_bin_count: int
    window_words: int
    drawtext_line: str


def _coerce_seq(value: object) -> int:
    """Word-event sequence numbers are optional. A bad value must not raise."""
    try:
        seq = int(value)  # type: ignore[arg-type]
    except (TypeError, ValueError):
        return 0
    if seq < 0 or seq > 1_000_000_000:
        return 0
    return seq


def classify_steadiness(std_wpm: float) -> SteadinessLabel:
    """Classify 10s-bin WPM standard deviation into Engaging, Acceptable, Monotone, or Erratic."""
    if std_wpm < STD_ACCEPTABLE_LOW:
        return "Monotone"
    if std_wpm > STD_ACCEPTABLE_HIGH:
        return "Erratic"
    if STD_ENGAGING_LOW <= std_wpm <= STD_ENGAGING_HIGH:
        return "Engaging"
    return "Acceptable"


def _sample_std(values: Sequence[float]) -> float:
    """Unbiased sample standard deviation (ddof=1); returns 0.0 when fewer than 2 points."""
    n = len(values)
    if n < 2:
        return 0.0
    mean = sum(values) / n
    sq_sum = sum((v - mean) ** 2 for v in values)
    return math.sqrt(sq_sum / (n - 1))


def _escape_drawtext(text: str) -> str:
    """Escape text and FFmpeg filtergraph delimiters safely for drawtext/filter options."""
    cleaned = re.sub(r"[\r\n\x00]+", " ", text)
    return (
        cleaned.replace("\\", "\\\\")
        .replace(":", "\\:")
        .replace("'", "\\'")
        .replace("%", "\\%")
        .replace(",", "\\,")
        .replace(";", "\\;")
        .replace("[", "\\[")
        .replace("]", "\\]")
    )


def redact_secret(text: str, secret: str) -> str:
    if not secret:
        return text
    return text.replace(secret, "[REDACTED]")


def resolve_font_file(font_file: Optional[str] = None) -> str:
    """Validate that a font file exists on disk."""
    if font_file:
        p = Path(font_file)
        if p.is_file():
            return str(p)
        raise FileNotFoundError(f"Font file not found: {font_file}")

    candidates = (
        "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
        "/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf",
        "/System/Library/Fonts/Supplemental/Arial Bold.ttf",
    )
    for c in candidates:
        if Path(c).is_file():
            return c
    raise FileNotFoundError("No usable TrueType font file found; pass font_file explicitly")


@dataclass
class SpeakerRollingMeter:
    """Maintains per-speaker 10s active-speech WPM bins and a 30s sliding word window."""

    speaker: SpeakerRole
    bin_duration_ms: float = BIN_DURATION_MS
    rolling_window_ms: float = ROLLING_WINDOW_MS
    listening_hold_ms: float = LISTENING_HOLD_MS
    _active_bin_index: Optional[int] = field(default=None, init=False)
    _active_bin_words: int = field(default=0, init=False)
    _bins: Deque[BinWpmSample] = field(default_factory=deque, init=False)
    _all_bins: List[BinWpmSample] = field(default_factory=list, init=False)
    _word_window: Deque[Tuple[float, str]] = field(default_factory=deque, init=False)
    _last_event_ts_ms: Optional[float] = field(default=None, init=False)
    _last_speech_ts_ms: Optional[float] = field(default=None, init=False)
    _speech_origin_ms: Optional[float] = field(default=None, init=False)

    def reset(self) -> None:
        """Reset all clocks, sliding words, and bins for a new 15-minute episode."""
        self._active_bin_index = None
        self._active_bin_words = 0
        self._bins.clear()
        self._all_bins.clear()
        self._word_window.clear()
        self._last_event_ts_ms = None
        self._last_speech_ts_ms = None
        self._speech_origin_ms = None

    def _flush_up_to_bin(self, target_bin_index: int) -> None:
        if self._active_bin_index is None:
            return
        while self._active_bin_index < target_bin_index:
            start_ms = self._active_bin_index * self.bin_duration_ms
            end_ms = start_ms + self.bin_duration_ms
            wpm = self._active_bin_words * (60_000.0 / self.bin_duration_ms)
            sample = BinWpmSample(
                bin_index=self._active_bin_index,
                start_ms=start_ms,
                end_ms=end_ms,
                word_count=self._active_bin_words,
                wpm=wpm,
            )
            self._bins.append(sample)
            self._all_bins.append(sample)
            self._active_bin_index += 1
            self._active_bin_words = 0

    def _prune_window(self, reference_end_ms: float) -> None:
        cutoff_ms = reference_end_ms - self.rolling_window_ms
        while self._bins and self._bins[0].end_ms <= cutoff_ms:
            self._bins.popleft()
        while self._word_window and self._word_window[0][0] <= cutoff_ms:
            self._word_window.popleft()

    def push_word(self, word: str, ts_ms: float) -> bool:
        """Ingest one word. False when the timestamp is behind the clock (dropped)."""
        tok = (word or "").strip()
        if not tok or not math.isfinite(ts_ms) or ts_ms < 0:
            return False
        if self._last_event_ts_ms is not None and ts_ms < self._last_event_ts_ms:
            return False

        self._last_event_ts_ms = ts_ms
        self._last_speech_ts_ms = ts_ms
        if self._speech_origin_ms is None:
            self._speech_origin_ms = ts_ms
        self._word_window.append((ts_ms, tok))

        bin_idx = int(math.floor(ts_ms / self.bin_duration_ms))
        if self._active_bin_index is None:
            self._active_bin_index = bin_idx
            self._active_bin_words = 1
        elif bin_idx > self._active_bin_index:
            self._flush_up_to_bin(bin_idx)
            self._active_bin_index = bin_idx
            self._active_bin_words = 1
        else:
            self._active_bin_words += 1

        self._prune_window(ts_ms)
        return True

    def advance_clock(self, now_ms: float) -> bool:
        """Advance clock while speaking; hold cadence state when listening to the other speaker."""
        if not math.isfinite(now_ms) or now_ms < 0:
            return False
        if self._last_event_ts_ms is not None and now_ms < self._last_event_ts_ms:
            now_ms = self._last_event_ts_ms
        else:
            self._last_event_ts_ms = now_ms

        if self._last_speech_ts_ms is None:
            return True

        idle_ms = now_ms - self._last_speech_ts_ms
        is_listening = idle_ms > self.listening_hold_ms
        effective_ms = min(now_ms, self._last_speech_ts_ms + self.listening_hold_ms)

        if self._active_bin_index is not None:
            current_bin = int(math.floor(effective_ms / self.bin_duration_ms))
            if current_bin > self._active_bin_index:
                self._flush_up_to_bin(current_bin)
                if is_listening:
                    self._active_bin_index = None
                    self._active_bin_words = 0
                else:
                    self._active_bin_index = current_bin
                    self._active_bin_words = 0

        self._prune_window(effective_ms)
        return is_listening

    def snapshot(self, now_ms: Optional[float] = None) -> SpeakerMeterReading:
        """Compute exact 30s sliding-window mean WPM and 10s-bin sample SD without mid-bin inflation."""
        ref_ms = now_ms if now_ms is not None else (self._last_event_ts_ms or 0.0)
        is_listening = self.advance_clock(ref_ms)

        if self._last_speech_ts_ms is not None and self._speech_origin_ms is not None:
            effective_ms = min(ref_ms, self._last_speech_ts_ms + self.listening_hold_ms)
            # While the other person talks, freeze the rate at the last spoken word.
            # Extending the span through the hold would report a false slowdown.
            rate_end_ms = self._last_speech_ts_ms if is_listening else effective_ms
            window_start_ms = max(self._speech_origin_ms, rate_end_ms - self.rolling_window_ms)
            in_window_words = [w for (t, w) in self._word_window if window_start_ms <= t <= rate_end_ms]
            word_count = len(in_window_words)
            window_bins = [b for b in self._bins if b.end_ms > window_start_ms]

            if word_count > 0:
                span_ms = min(self.rolling_window_ms, max(DENOM_FLOOR_MS, rate_end_ms - window_start_ms))
                rolling_mean = word_count * (60_000.0 / span_ms)
                rolling_std = _sample_std([b.wpm for b in window_bins])
            else:
                rolling_mean = 0.0
                rolling_std = 0.0
        else:
            word_count = 0
            window_bins = []
            rolling_mean = 0.0
            rolling_std = 0.0

        pace_in_zone = PACE_ZONE_LOW <= rolling_mean <= PACE_ZONE_HIGH
        steadiness_label = classify_steadiness(rolling_std)
        steadiness_in_zone = steadiness_label == "Engaging"
        both_in_zone = pace_in_zone and steadiness_in_zone

        role_tag = self.speaker.upper()
        state_tag = " [LISTENING]" if is_listening else (" [SYNC]" if both_in_zone else "")
        line = (
            f"{role_tag}{state_tag}  "
            f"PACE {rolling_mean:.0f} WPM ({int(PACE_ZONE_LOW)}-{int(PACE_ZONE_HIGH)})  |  "
            f"STD {rolling_std:.1f} ({steadiness_label})"
        )

        return SpeakerMeterReading(
            speaker=self.speaker,
            rolling_mean_wpm=round(rolling_mean, 1),
            rolling_std_wpm=round(rolling_std, 1),
            pace_in_zone=pace_in_zone,
            steadiness_label=steadiness_label,
            steadiness_in_zone=steadiness_in_zone,
            both_in_zone=both_in_zone,
            is_listening=is_listening,
            window_bin_count=len(window_bins),
            window_words=word_count,
            drawtext_line=line,
        )

    def episode_summary(self) -> Dict[str, object]:
        """Return full-episode Welford/sample stats for #138 post-production handoff."""
        active_wpms = [b.wpm for b in self._all_bins if b.word_count > 0]
        n = len(active_wpms)
        mean = (sum(active_wpms) / n) if n else 0.0
        sd = _sample_std(active_wpms)
        return {
            "speaker": self.speaker,
            "active_bins": n,
            "mean_wpm": round(mean, 1),
            "sd_wpm": round(sd, 1),
            "pace_in_zone": PACE_ZONE_LOW <= mean <= PACE_ZONE_HIGH if n else False,
            "steadiness_label": classify_steadiness(sd) if n > 1 else "Monotone",
        }


class CombinedWpmMeter:
    """Canonical 60 s combined-speech WPM engine matching shared/wpm-constants.json."""

    def __init__(self) -> None:
        self._started_at: Optional[float] = None
        self._first_bucket: Optional[int] = None
        self._samples: Deque[Tuple[float, int]] = deque()
        self._buckets: Dict[int, int] = {}

    def reset(self) -> None:
        self._started_at = None
        self._first_bucket = None
        self._samples.clear()
        self._buckets.clear()

    def add_words(self, count: int, at_ms: float) -> Dict[str, object]:
        words = int(count)
        if not math.isfinite(at_ms):
            return {"mean": 0, "std": None, "meanZone": "idle", "stdZone": "idle", "bins": [], "ts": 0}
        if words <= 0:
            return self.snapshot(at_ms)
        if self._started_at is None:
            self._started_at = at_ms
        b = int(math.floor(at_ms / BIN_DURATION_MS))
        if self._first_bucket is None or b < self._first_bucket:
            self._first_bucket = b
        self._samples.append((at_ms, words))
        self._buckets[b] = self._buckets.get(b, 0) + words
        return self.snapshot(at_ms)

    def _prune(self, now_ms: float) -> None:
        cutoff = now_ms - ROLLING_WINDOW_MS
        while self._samples and self._samples[0][0] < cutoff:
            self._samples.popleft()
        min_b = int(math.floor(now_ms / BIN_DURATION_MS)) - WINDOW_BINS - 2
        for k in [k for k in self._buckets if k < min_b]:
            del self._buckets[k]

    def snapshot(self, now_ms: float) -> Dict[str, object]:
        self._prune(now_ms)
        if self._started_at is None:
            return {"mean": 0, "std": None, "meanZone": "idle", "stdZone": "idle", "bins": [], "ts": round(now_ms)}
        window_words = sum(w for _, w in self._samples)
        elapsed = min(ROLLING_WINDOW_MS, max(DENOM_FLOOR_MS, now_ms - self._started_at))
        mean = max(0, round((window_words * 60_000.0) / elapsed)) if window_words > 0 else 0

        cur_b = int(math.floor(now_ms / BIN_DURATION_MS))
        bins: List[int] = []
        if self._first_bucket is not None and cur_b > self._first_bucket:
            start_b = max(self._first_bucket, cur_b - WINDOW_BINS)
            mult = 60_000.0 / BIN_DURATION_MS
            for b in range(start_b, cur_b):
                bins.append(round(self._buckets.get(b, 0) * mult))

        if len(bins) < 2:
            std: Optional[float] = None
        else:
            avg = sum(bins) / len(bins)
            sq = sum((x - avg) ** 2 for x in bins)
            std = round(math.sqrt(sq / (len(bins) - 1)), 1)

        if mean <= 0:
            m_zone = "idle"
        elif mean < PACE_ZONE_LOW:
            m_zone = "low"
        elif mean <= PACE_ZONE_HIGH:
            m_zone = "green"
        else:
            m_zone = "high"

        if std is None:
            s_zone = "idle"
        elif std < STD_ENGAGING_LOW:
            s_zone = "low"
        elif std <= STD_ENGAGING_HIGH:
            s_zone = "green"
        else:
            s_zone = "high"

        return {"mean": mean, "std": std, "meanZone": m_zone, "stdZone": s_zone, "bins": bins, "ts": round(now_ms)}


class DualSpeakerOverlayController:
    """Coordinates Host and Guest meters, episode nonces, and atomic in-zone/out-of-zone sidecars."""

    def __init__(
        self,
        sidecar_dir: Path,
        episode_id: str = "",
        nonce: str = "",
    ) -> None:
        self.sidecar_dir = Path(sidecar_dir)
        self.host_inzone_path = self.sidecar_dir / "host_inzone.txt"
        self.host_outzone_path = self.sidecar_dir / "host_outzone.txt"
        self.guest_inzone_path = self.sidecar_dir / "guest_inzone.txt"
        self.guest_outzone_path = self.sidecar_dir / "guest_outzone.txt"
        self.combined_inzone_path = self.sidecar_dir / "combined_inzone.txt"
        self.combined_outzone_path = self.sidecar_dir / "combined_outzone.txt"
        self.slate_path = self.sidecar_dir / "slate.txt"
        self.state_json_path = self.sidecar_dir / "meters_state.json"

        self.host_meter = SpeakerRollingMeter("host")
        self.guest_meter = SpeakerRollingMeter("guest")
        self.combined_meter = CombinedWpmMeter()
        self.episode_id = episode_id or time.strftime("%Y%m%d-%H%M%S", time.gmtime())
        self.nonce = nonce or secrets.token_hex(16)
        self._last_seq = -1
        self._clock_origin_ms: Optional[float] = None
        self._lock = threading.Lock()

    def episode_clock_ms(self) -> float:
        """Milliseconds since this episode started. Same base as word timestamps.

        The 1 Hz sidecar must use this clock. ``time.monotonic()`` itself is system
        uptime; feeding that into ``render_and_write`` sets the meter's last event
        far ahead of every episode-relative word and drops the rest of the show.
        """
        if self._clock_origin_ms is None:
            self._clock_origin_ms = time.monotonic() * 1000.0
        return max(0.0, (time.monotonic() * 1000.0) - self._clock_origin_ms)

    def reset_episode(self, episode_id: str, nonce: Optional[str] = None) -> str:
        """Reset meters and issue a fresh episode nonce so consecutive 15-min shows never collide."""
        with self._lock:
            self.host_meter.reset()
            self.guest_meter.reset()
            self.combined_meter.reset()
            self.episode_id = episode_id
            self.nonce = nonce or secrets.token_hex(16)
            self._last_seq = -1
            self._clock_origin_ms = time.monotonic() * 1000.0
        self.render_and_write(0.0)
        return self.nonce

    def ingest_event(self, event: SpeakerWordEvent) -> bool:
        """Validate episode_id/nonce/seq and route word event to the matching speaker meter."""
        if event.speaker not in ("host", "guest"):
            return False
        with self._lock:
            if event.episode_id and event.episode_id != self.episode_id:
                return False
            if event.nonce and event.nonce != self.nonce:
                return False
            seq = _coerce_seq(event.seq)
            if seq > 0:
                if seq <= self._last_seq:
                    return False
                self._last_seq = seq

            if event.speaker == "host":
                accepted = self.host_meter.push_word(event.word, event.ts_ms)
            else:
                accepted = self.guest_meter.push_word(event.word, event.ts_ms)
            if accepted:
                self.combined_meter.add_words(1, event.ts_ms)
            return accepted

    def ingest_events(self, events: Iterable[SpeakerWordEvent]) -> int:
        accepted = 0
        for ev in events:
            if self.ingest_event(ev):
                accepted += 1
        return accepted

    @staticmethod
    def _atomic_write_text(target: Path, content: str) -> None:
        target.parent.mkdir(parents=True, exist_ok=True)
        fd, tmp_name = tempfile.mkstemp(prefix=f".{target.name}.", dir=str(target.parent))
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as handle:
                handle.write(content)
                handle.flush()
                os.fsync(handle.fileno())
            os.chmod(tmp_name, 0o640)
            os.replace(tmp_name, str(target))
        except Exception:
            if os.path.exists(tmp_name):
                os.unlink(tmp_name)
            raise

    def set_slate(self, text: str) -> None:
        clean = re.sub(r"[\r\n\x00]+", " ", text).strip() or "ARTACAST · LIVE"
        self._atomic_write_text(self.slate_path, clean + "\n")

    def render_and_write(self, now_ms: float) -> Tuple[SpeakerMeterReading, SpeakerMeterReading]:
        with self._lock:
            host_reading = self.host_meter.snapshot(now_ms)
            guest_reading = self.guest_meter.snapshot(now_ms)
            combined_snap = self.combined_meter.snapshot(now_ms)
            ep_id = self.episode_id
            ep_nonce = self.nonce

        self._atomic_write_text(
            self.host_inzone_path,
            (host_reading.drawtext_line + "\n") if host_reading.both_in_zone else "",
        )
        self._atomic_write_text(
            self.host_outzone_path,
            "" if host_reading.both_in_zone else (host_reading.drawtext_line + "\n"),
        )
        self._atomic_write_text(
            self.guest_inzone_path,
            (guest_reading.drawtext_line + "\n") if guest_reading.both_in_zone else "",
        )
        self._atomic_write_text(
            self.guest_outzone_path,
            "" if guest_reading.both_in_zone else (guest_reading.drawtext_line + "\n"),
        )
        c_mean = combined_snap["mean"]
        c_std = combined_snap["std"]
        c_both = combined_snap["meanZone"] == "green" and combined_snap["stdZone"] == "green"
        c_std_txt = "--" if c_std is None else f"{c_std:.1f}"
        c_sync = " [SYNC]" if c_both else ""
        combined_line = (
            f"COMBINED{c_sync}  "
            f"MEAN {c_mean} WPM ({int(PACE_ZONE_LOW)}-{int(PACE_ZONE_HIGH)})  |  "
            f"STD {c_std_txt} ({int(STD_ENGAGING_LOW)}-{int(STD_ENGAGING_HIGH)})"
        )
        self._atomic_write_text(
            self.combined_inzone_path,
            (combined_line + "\n") if c_both else "",
        )
        self._atomic_write_text(
            self.combined_outzone_path,
            "" if c_both else (combined_line + "\n"),
        )

        payload = {
            "episode_id": ep_id,
            "nonce": ep_nonce,
            "model": live_model(),
            "ts_ms": now_ms,
            "targets": {
                "pace_mean": PACE_TARGET_MEAN,
                "pace_zone": [PACE_ZONE_LOW, PACE_ZONE_HIGH],
                "steadiness_engaging": [STD_ENGAGING_LOW, STD_ENGAGING_HIGH],
                "steadiness_acceptable": [STD_ACCEPTABLE_LOW, STD_ACCEPTABLE_HIGH],
            },
            "combined": combined_snap,
            "host": {
                "rolling_mean_wpm": host_reading.rolling_mean_wpm,
                "rolling_std_wpm": host_reading.rolling_std_wpm,
                "pace_in_zone": host_reading.pace_in_zone,
                "steadiness_label": host_reading.steadiness_label,
                "steadiness_in_zone": host_reading.steadiness_in_zone,
                "both_in_zone": host_reading.both_in_zone,
                "is_listening": host_reading.is_listening,
            },
            "guest": {
                "rolling_mean_wpm": guest_reading.rolling_mean_wpm,
                "rolling_std_wpm": guest_reading.rolling_std_wpm,
                "pace_in_zone": guest_reading.pace_in_zone,
                "steadiness_label": guest_reading.steadiness_label,
                "steadiness_in_zone": guest_reading.steadiness_in_zone,
                "both_in_zone": guest_reading.both_in_zone,
                "is_listening": guest_reading.is_listening,
            },
        }
        self._atomic_write_text(self.state_json_path, json.dumps(payload, indent=2) + "\n")
        return host_reading, guest_reading

    def export_episode_summary(self, out_path: Path) -> Dict[str, object]:
        """Write final episode pace summary for #138 post-production ingestion."""
        with self._lock:
            summary = {
                "episode_id": self.episode_id,
                "nonce": self.nonce,
                "model": live_model(),
                "host": self.host_meter.episode_summary(),
                "guest": self.guest_meter.episode_summary(),
            }
        self._atomic_write_text(Path(out_path), json.dumps(summary, indent=2) + "\n")
        return summary


class JsonlEventIngestor:
    """Consumes newline-delimited JSON word events from #139 into DualSpeakerOverlayController."""

    def __init__(self, controller: DualSpeakerOverlayController) -> None:
        self.controller = controller

    def consume_stream(self, stream: TextIO) -> int:
        accepted = 0
        for raw_line in stream:
            line = raw_line.strip()
            if not line:
                continue
            try:
                obj = json.loads(line)
            except json.JSONDecodeError:
                continue
            if not isinstance(obj, dict):
                continue
            speaker = obj.get("speaker")
            word = obj.get("word")
            ts_ms = obj.get("ts_ms")
            if speaker not in ("host", "guest") or not isinstance(word, str):
                continue
            try:
                ts_val = float(ts_ms)
            except (TypeError, ValueError):
                continue
            ev = SpeakerWordEvent(
                speaker=speaker,
                word=word,
                ts_ms=ts_val,
                episode_id=str(obj.get("episode_id") or ""),
                nonce=str(obj.get("nonce") or ""),
                seq=int(obj.get("seq") or 0),
            )
            if self.controller.ingest_event(ev):
                accepted += 1
        return accepted


def build_ffmpeg_overlay_filtergraph(
    sidecar_dir: Path,
    font_file: Optional[str] = None,
    fps: int = 30,
) -> str:
    """Build 1080p30 Orbit v2 CPU visual filtergraph with live Yin Blue / Yang Orange pace meters."""
    verified_font = resolve_font_file(font_file)
    d = Path(sidecar_dir)
    esc_font = _escape_drawtext(verified_font)
    esc_slate = _escape_drawtext(str(d / "slate.txt"))
    esc_h_in = _escape_drawtext(str(d / "host_inzone.txt"))
    esc_h_out = _escape_drawtext(str(d / "host_outzone.txt"))
    esc_g_in = _escape_drawtext(str(d / "guest_inzone.txt"))
    esc_g_out = _escape_drawtext(str(d / "guest_outzone.txt"))
    esc_c_in = _escape_drawtext(str(d / "combined_inzone.txt"))
    esc_c_out = _escape_drawtext(str(d / "combined_outzone.txt"))

    return (
        f"color=c=0x0D0D0F:s=1920x1080:r={fps}[bg];"
        f"[bg]drawbox=x=64:y=110:w=1792:h=720:color=0x161619:t=fill,"
        f"drawbox=x=64:y=110:w=1792:h=4:color=0x42A6FF:t=fill,"
        f"drawbox=x=64:y=826:w=1792:h=4:color=0x42A6FF:t=fill,"
        f"drawtext=fontfile='{esc_font}':text='ARTACAST · LIVE AUDIO INTERVIEW':fontcolor=0xFFA642:fontsize=34:x=108:y=156,"
        f"drawtext=fontfile='{esc_font}':textfile='{esc_slate}':reload=1:expansion=none:fontcolor=0xE6E6EC:fontsize=38:x=108:y=220[panel];"
        f"[0:a]showwaves=s=1700x420:mode=cline:rate={fps}:colors=0xFFA642[sw];"
        f"[panel][sw]overlay=(W-w)/2:330,"
        f"drawbox=x=64:y=868:w=876:h=124:color=0x161619:t=fill,"
        f"drawbox=x=64:y=868:w=876:h=3:color=0x42A6FF:t=fill,"
        f"drawbox=x=980:y=868:w=876:h=124:color=0x161619:t=fill,"
        f"drawbox=x=980:y=868:w=876:h=3:color=0xFFA642:t=fill,"
        f"drawtext=fontfile='{esc_font}':textfile='{esc_h_in}':reload=1:expansion=none:x=96:y=914:fontsize=26:fontcolor=0x42A6FF@0.95,"
        f"drawtext=fontfile='{esc_font}':textfile='{esc_h_out}':reload=1:expansion=none:x=96:y=914:fontsize=26:fontcolor=0xFFA642@0.95,"
        f"drawtext=fontfile='{esc_font}':textfile='{esc_g_in}':reload=1:expansion=none:x=1012:y=914:fontsize=26:fontcolor=0x42A6FF@0.95,"
        f"drawtext=fontfile='{esc_font}':textfile='{esc_g_out}':reload=1:expansion=none:x=1012:y=914:fontsize=26:fontcolor=0xFFA642@0.95,"
        f"drawtext=fontfile='{esc_font}':textfile='{esc_c_in}':reload=1:expansion=none:x=(W-text_w)/2:y=1014:fontsize=24:fontcolor=0x42A6FF@0.95,"
        f"drawtext=fontfile='{esc_font}':textfile='{esc_c_out}':reload=1:expansion=none:x=(W-text_w)/2:y=1014:fontsize=24:fontcolor=0xFFA642@0.95,"
        f"format=yuv420p[vout]"
    )


def build_rtmps_relay_command(
    sidecar_dir: Path,
    flv_out: str,
    font_file: Optional[str] = None,
    fps: int = 30,
    preset: str = "veryfast",
    v_bitrate: str = "4500k",
    a_bitrate: str = "192k",
    rtmps_target: str = "",
) -> List[str]:
    """Assemble the CPU ffmpeg command. ``flv_out`` is a local path, never an ingest URL.

    ``rtmps_target`` is accepted and ignored so a caller cannot put the stream key
    on the ffmpeg command line by passing it here.
    """
    del rtmps_target
    if not flv_out or flv_out.startswith("rtmp"):
        raise ValueError("ffmpeg output must be a local FLV path, not an ingest URL")

    filtergraph = build_ffmpeg_overlay_filtergraph(sidecar_dir=sidecar_dir, font_file=font_file, fps=fps)
    gop = str(fps * 2)
    return [
        "ffmpeg",
        "-hide_banner",
        "-loglevel",
        "warning",
        "-progress",
        "pipe:1",
        "-f",
        "s16le",
        "-ar",
        str(SAMPLE_RATE),
        "-ac",
        str(CHANNELS),
        "-i",
        "pipe:0",
        "-filter_complex",
        filtergraph,
        "-map",
        "[vout]",
        "-map",
        "0:a:0",
        "-c:v",
        "libx264",
        "-preset",
        preset,
        "-tune",
        "zerolatency",
        "-b:v",
        v_bitrate,
        "-maxrate",
        v_bitrate,
        "-bufsize",
        "9000k",
        "-g",
        gop,
        "-keyint_min",
        gop,
        "-sc_threshold",
        "0",
        "-vsync",
        "cfr",
        "-r",
        str(fps),
        "-color_primaries",
        "bt709",
        "-color_trc",
        "bt709",
        "-colorspace",
        "bt709",
        "-color_range",
        "tv",
        "-pix_fmt",
        "yuv420p",
        "-c:a",
        "aac",
        "-b:a",
        a_bitrate,
        "-ar",
        str(SAMPLE_RATE),
        "-ac",
        str(CHANNELS),
        "-f",
        "flv",
        "-flvflags",
        "no_duration_filesize",
        flv_out,
    ]


class OverlaySidecarLoop:
    """1 Hz background loop updating Host and Guest sidecar files while overlay is enabled."""

    def __init__(
        self,
        controller: DualSpeakerOverlayController,
        clock_fn: Optional[Callable[[], float]] = None,
        interval_sec: float = 1.0,
        env: Optional[Dict[str, str]] = None,
    ) -> None:
        self.controller = controller
        self.clock_fn = clock_fn or controller.episode_clock_ms
        self.interval_sec = interval_sec
        self.enabled = is_overlay_enabled(env)
        self._stop_event = threading.Event()
        self._thread: Optional[threading.Thread] = None

    def start(self) -> None:
        if not self.enabled or (self._thread and self._thread.is_alive()):
            return
        self._stop_event.clear()
        self._thread = threading.Thread(target=self._run, name="neon-c-overlay", daemon=True)
        self._thread.start()

    def _run(self) -> None:
        while not self._stop_event.is_set():
            try:
                self.controller.render_and_write(self.clock_fn())
            except Exception:
                pass
            self._stop_event.wait(self.interval_sec)

    def stop(self) -> None:
        self._stop_event.set()
        if self._thread and self._thread.is_alive():
            self._thread.join(timeout=2.0)


def load_stream_key_from_env_or_file(env: Optional[Dict[str, str]] = None) -> str:
    """Load stream key from a 0600 file or env without printing or logging it."""
    source = env if env is not None else os.environ
    key_file = source.get("YT_STREAM_KEY_FILE", "").strip()
    if key_file and os.path.isfile(key_file):
        st = os.stat(key_file)
        if st.st_mode & 0o077:
            raise PermissionError(f"Secret file {key_file} must have mode 0600")
        for line in Path(key_file).read_text(encoding="utf-8").splitlines():
            line = line.strip()
            if line.startswith("YT_STREAM_KEY=") or line.startswith("YOUTUBE_STREAM_KEY="):
                val = line.split("=", 1)[1].strip()
                if val and val != "REPLACE_ME":
                    return val
    for k in ("YT_STREAM_KEY", "YOUTUBE_STREAM_KEY"):
        val = source.get(k, "").strip()
        if val and val != "REPLACE_ME":
            return val
    return ""


class SupervisedRtmpsRelay:
    """24/7 FFmpeg supervisor with stderr redaction, stall watchdog, jittered reconnect, and SIGTERM cleanup."""

    def __init__(
        self,
        sidecar_dir: Path,
        rtmps_base: str = "rtmps://a.rtmp.youtube.com/live2",
        stream_key: str = "",
        font_file: Optional[str] = None,
        log_path: Optional[Path] = None,
        stall_timeout_s: float = 20.0,
    ) -> None:
        self.sidecar_dir = Path(sidecar_dir)
        self.rtmps_base = rtmps_base.rstrip("/")
        self.stream_key = stream_key or load_stream_key_from_env_or_file()
        if not self.stream_key:
            raise RuntimeError("Missing YT_STREAM_KEY / YOUTUBE_STREAM_KEY")
        self.font_file = resolve_font_file(font_file)
        self.log_path = log_path
        self.stall_timeout_s = stall_timeout_s
        self._pcm_queue: collections.deque[bytes] = collections.deque(maxlen=100)
        self._q_lock = threading.Lock()
        self._stop = threading.Event()
        self._proc: Optional[subprocess.Popen[bytes]] = None

    def push_pcm(self, pcm_bytes: bytes) -> None:
        for off in range(0, len(pcm_bytes) - CHUNK_BYTES + 1, CHUNK_BYTES):
            with self._q_lock:
                self._pcm_queue.append(pcm_bytes[off : off + CHUNK_BYTES])

    def _pop_pcm(self) -> bytes:
        with self._q_lock:
            if self._pcm_queue:
                return self._pcm_queue.popleft()
        return SILENCE_CHUNK

    def _append_log(self, lf: Optional[TextIO], text: str) -> None:
        sanitized = redact_secret(text, self.stream_key)
        for env_k in SECRET_ENV_KEYS:
            val = os.environ.get(env_k, "")
            if val:
                sanitized = redact_secret(sanitized, val)
        if lf:
            lf.write(sanitized)
            lf.flush()

    def stop(self) -> None:
        self._stop.set()
        push_stop = getattr(self, "_push_stop", None)
        if push_stop is not None:
            push_stop.set()
        p = self._proc
        if p and p.poll() is None:
            p.terminate()
            try:
                p.wait(timeout=5)
            except subprocess.TimeoutExpired:
                p.kill()

    def run_forever(self) -> int:
        def _on_term(signum, _frame):
            del signum
            self.stop()

        signal.signal(signal.SIGTERM, _on_term)
        signal.signal(signal.SIGINT, _on_term)
        backoff = 2.0
        target = f"{self.rtmps_base}/{self.stream_key}"
        from rtmps_push import write_url_file
        url_path = self.sidecar_dir / "rtmps.url"
        write_url_file(target, url_path)
        fifo = self.sidecar_dir / "program.flv"
        if fifo.exists() and not fifo.is_fifo():
            fifo.unlink()
        if not fifo.exists():
            os.mkfifo(fifo, 0o600)
        cmd = build_rtmps_relay_command(
            sidecar_dir=self.sidecar_dir,
            flv_out=str(fifo),
            font_file=self.font_file,
        )
        push_stop = threading.Event()
        self._push_stop = push_stop

        def _push() -> None:
            from rtmps_push import push_flv, read_url_file
            try:
                url = read_url_file(url_path)
                # O_RDWR so opening the fifo does not deadlock against ffmpeg.
                fd = os.open(fifo, os.O_RDWR)
                with os.fdopen(fd, "rb", buffering=0) as flv:
                    push_flv(url, flv, push_stop)
            except Exception:
                pass

        push_thread = threading.Thread(target=_push, name="rtmps-push", daemon=True)
        push_thread.start()
        child_env = {k: v for k, v in os.environ.items() if k not in SECRET_ENV_KEYS}

        while not self._stop.is_set():
            proc = subprocess.Popen(
                cmd,
                stdin=subprocess.PIPE,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                env=child_env,
                bufsize=0,
            )
            self._proc = proc
            started = time.monotonic()
            state = {"out_time_us": 0, "last_progress": time.monotonic()}
            done = threading.Event()

            def feed_stdin() -> None:
                nxt = time.monotonic()
                try:
                    while not done.is_set() and not self._stop.is_set():
                        assert proc.stdin is not None
                        proc.stdin.write(self._pop_pcm())
                        nxt += CHUNK_MS / 1000.0
                        slp = nxt - time.monotonic()
                        if slp > 0:
                            time.sleep(slp)
                        elif slp < -0.5:
                            nxt = time.monotonic()
                except OSError:
                    pass
                finally:
                    if proc.stdin:
                        try:
                            proc.stdin.close()
                        except OSError:
                            pass

            def drain_progress() -> None:
                assert proc.stdout is not None
                for raw in iter(proc.stdout.readline, b""):
                    line = raw.decode("utf-8", "replace").strip()
                    if line.startswith("out_time_us="):
                        val = line.split("=", 1)[1]
                        if val.lstrip("-").isdigit() and int(val) > state["out_time_us"]:
                            state["out_time_us"] = int(val)
                            state["last_progress"] = time.monotonic()

            def drain_stderr() -> None:
                assert proc.stderr is not None
                lf = open(self.log_path, "a", encoding="utf-8") if self.log_path else None
                try:
                    for raw in iter(proc.stderr.readline, b""):
                        self._append_log(lf, raw.decode("utf-8", "replace"))
                finally:
                    if lf:
                        lf.close()

            threads = [
                threading.Thread(target=feed_stdin, daemon=True),
                threading.Thread(target=drain_progress, daemon=True),
                threading.Thread(target=drain_stderr, daemon=True),
            ]
            for t in threads:
                t.start()

            while proc.poll() is None and not self._stop.is_set():
                now_m = time.monotonic()
                if now_m - state["last_progress"] > self.stall_timeout_s:
                    proc.kill()
                    break
                if now_m - started >= 60.0:
                    backoff = 2.0
                sd_notify("WATCHDOG=1\nSTATUS=RTMPS stream active")
                time.sleep(1.0)

            done.set()
            if proc.poll() is None:
                proc.terminate()
                try:
                    proc.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    proc.kill()
                    proc.wait()
            for t in threads:
                t.join(timeout=2.0)

            if self._stop.is_set():
                break
            wait_until = time.monotonic() + backoff + random.uniform(0.0, 1.0)
            while time.monotonic() < wait_until and not self._stop.is_set():
                sd_notify("WATCHDOG=1\nSTATUS=Reconnecting RTMPS")
                time.sleep(1.0)
            backoff = min(30.0, backoff * 2.0)
        return 0


def default_sidecar_dir() -> Path:
    env_dir = os.environ.get("NEON_C_SIDECAR_DIR", "").strip()
    if env_dir:
        return Path(env_dir)
    if os.path.isdir("/run/artacast"):
        return Path("/run/artacast/overlay")
    return Path(tempfile.mkdtemp(prefix="artacast_overlay_"))


if __name__ == "__main__":
    out_dir = default_sidecar_dir()
    ctrl = DualSpeakerOverlayController(sidecar_dir=out_dir)
    ctrl.set_slate("STANDBY · Next 15-minute ArtaCast interview starting soon")
    h_read, g_read = ctrl.render_and_write(0.0)
    print("Episode:", ctrl.episode_id, "Nonce:", ctrl.nonce)
    print("Host:", h_read.drawtext_line)
    print("Guest:", g_read.drawtext_line)

