#!/usr/bin/env python3
"""
Offline media & browser verification checks for Artacast rehearsal artifacts.

Complements tools/rehearsal/runner.py (which covers the 6 live-API/timeline checks)
by covering the remaining 4 automated E2E checks offline against a recorded artifact
directory:
  - Check 2  (2_real_audio_both_voices): real audio from both host & guest via ffmpeg
    ebur128 (with astats fallback) split by transcript timestamps + word counts.
  - Check 8  (8_captions): WEBVTT captions present, >= min_cues, and synced to
    transcript timestamps within max_drift_s.
  - Check 9  (9_recording_saved): ffprobe duration 900 s +/- 5 s, valid audio codec,
    and no silence/drop gaps > 2.0 s.
  - Check 10 (10_signup_signin_browser): headless browser sign-in to /artacast/portal/
    via tools/artacast-e2e/browser_auth_check.mjs in mock mode.

CPU-only, stdlib-only, zero secrets in argv.
"""
from __future__ import annotations

import argparse
import json
import math
import os
import re
import subprocess
import sys
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Sequence, Tuple

AUDIO_EXTS = (".mp4", ".mkv", ".webm", ".m4a", ".wav", ".flac", ".ogg")
VALID_AUDIO_CODECS = {"aac", "opus", "pcm_s16le", "pcm_s24le", "pcm_f32le", "mp3", "flac", "vorbis"}

DEFAULT_MIN_WORDS_PER_SPEAKER = 40
DEFAULT_MIN_LUFS = -45.0
DEFAULT_MIN_VTT_CUES = 10
DEFAULT_MAX_CAPTION_DRIFT_S = 2.0
DEFAULT_TARGET_DURATION_S = 900.0
DEFAULT_DURATION_TOLERANCE_S = 5.0
DEFAULT_MAX_GAP_S = 2.0
DEFAULT_SILENCE_NOISE_DB = -50.0

CmdRunner = Callable[[Sequence[str], int, Optional[Dict[str, str]]], Tuple[int, str, str]]


@dataclass(frozen=True)
class CheckResult:
    """Structured result compatible with rehearsal runner aggregation."""

    name: str
    passed: bool
    message: str = ""
    detail: Dict[str, Any] = field(default_factory=dict)

    def to_dict(self) -> Dict[str, Any]:
        return {
            "name": self.name,
            "pass": self.passed,
            "passed": self.passed,
            "message": self.message,
            "detail": self.detail,
        }


def default_run_cmd(
    cmd: Sequence[str],
    timeout: int = 120,
    env_overrides: Optional[Dict[str, str]] = None,
) -> Tuple[int, str, str]:
    env = os.environ.copy()
    if env_overrides:
        env.update(env_overrides)
    try:
        proc = subprocess.run(
            list(cmd),
            capture_output=True,
            timeout=timeout,
            env=env,
        )
        return (
            proc.returncode,
            proc.stdout.decode("utf-8", "replace"),
            proc.stderr.decode("utf-8", "replace"),
        )
    except (subprocess.TimeoutExpired, OSError) as exc:
        return -1, "", f"{type(exc).__name__}: {exc}"


# ── Artifact Discovery & Parsers ───────────────────────────────────────────────────────────────
def find_recording_file(artifact_dir: Path) -> Optional[Path]:
    if not artifact_dir.is_dir():
        return None
    candidates = sorted(
        (p for p in artifact_dir.iterdir() if p.is_file() and p.suffix.lower() in AUDIO_EXTS),
        key=lambda p: (p.stat().st_size, p.stat().st_mtime),
        reverse=True,
    )
    return candidates[0] if candidates else None


def find_captions_file(artifact_dir: Path) -> Optional[Path]:
    if not artifact_dir.is_dir():
        return None
    vtts = sorted(
        (p for p in artifact_dir.iterdir() if p.is_file() and p.suffix.lower() == ".vtt"),
        key=lambda p: p.stat().st_mtime,
        reverse=True,
    )
    return vtts[0] if vtts else None


def load_transcript_turns(artifact_dir: Path) -> List[Dict[str, Any]]:
    """
    Load transcript turns from artifact_dir.
    Supports:
      - transcript.jsonl (one JSON object per line with speaker, start_s/end_s, text)
      - transcript.json (list of turns or {"turns": [...]})
      - rehearsal_report.json / e2e-report.json ({"transcript": [...]})
    """
    if not artifact_dir.is_dir():
        return []

    jsonl_path = artifact_dir / "transcript.jsonl"
    if jsonl_path.is_file():
        turns: List[Dict[str, Any]] = []
        for raw in jsonl_path.read_text(encoding="utf-8", errors="replace").splitlines():
            line = raw.strip()
            if not line:
                continue
            try:
                obj = json.loads(line)
            except json.JSONDecodeError:
                continue
            if isinstance(obj, dict) and obj.get("speaker") in ("host", "guest"):
                turns.append(_normalize_turn(obj))
        return turns

    for name in ("transcript.json", "rehearsal_report.json", "e2e-report.json"):
        p = artifact_dir / name
        if not p.is_file():
            continue
        try:
            data = json.loads(p.read_text(encoding="utf-8", errors="replace"))
        except json.JSONDecodeError:
            continue
        raw_turns: Any = None
        if isinstance(data, list):
            raw_turns = data
        elif isinstance(data, dict):
            raw_turns = data.get("turns") or data.get("transcript") or data.get("transcript_history")
        if isinstance(raw_turns, list):
            return [
                _normalize_turn(t)
                for t in raw_turns
                if isinstance(t, dict) and t.get("speaker") in ("host", "guest")
            ]

    return []


def _normalize_turn(raw: Dict[str, Any]) -> Dict[str, Any]:
    start_s = float(raw.get("start_s", raw.get("ts_s", 0.0)))
    end_s = float(raw.get("end_s", start_s))
    return {
        "speaker": str(raw.get("speaker", "")).strip().lower(),
        "start_s": start_s,
        "end_s": max(start_s, end_s),
        "text": str(raw.get("text", "")).strip(),
    }


def _parse_vtt_timestamp(ts: str) -> float:
    parts = ts.strip().split(":")
    if len(parts) == 3:
        return int(parts[0]) * 3600.0 + int(parts[1]) * 60.0 + float(parts[2])
    if len(parts) == 2:
        return int(parts[0]) * 60.0 + float(parts[1])
    raise ValueError(f"Invalid VTT timestamp: {ts!r}")


_VTT_CUE_RE = re.compile(
    r"(?P<start>(?:\d{2}:)?\d{2}:\d{2}\.\d{3})\s+-->\s+(?P<end>(?:\d{2}:)?\d{2}:\d{2}\.\d{3})"
)


def parse_vtt_cues(vtt_text: str) -> List[Dict[str, Any]]:
    cues: List[Dict[str, Any]] = []
    lines = vtt_text.splitlines()
    i = 0
    while i < len(lines):
        m = _VTT_CUE_RE.search(lines[i])
        if not m:
            i += 1
            continue
        start_s = _parse_vtt_timestamp(m.group("start"))
        end_s = _parse_vtt_timestamp(m.group("end"))
        i += 1
        text_lines: List[str] = []
        while i < len(lines) and lines[i].strip() != "":
            text_lines.append(lines[i].strip())
            i += 1
        cues.append({"start_s": start_s, "end_s": end_s, "text": " ".join(text_lines)})
    return cues


def parse_ebur128_integrated_lufs(stderr: str) -> Optional[float]:
    matches = re.findall(r"\bI:\s*(-?\d+(?:\.\d+)?)\s*LUFS\b", stderr)
    if not matches:
        return None
    val = float(matches[-1])
    return None if not math.isfinite(val) else val


def parse_astats_rms_db(stderr: str) -> Optional[float]:
    matches = re.findall(r"RMS level dB:\s*(-?\d+(?:\.\d+)?)", stderr)
    if not matches:
        return None
    val = float(matches[-1])
    return None if not math.isfinite(val) else val


def parse_silencedetect_gaps(
    stderr: str,
    duration_s: Optional[float] = None,
) -> List[Dict[str, float]]:
    gaps: List[Dict[str, float]] = []
    current_start: Optional[float] = None
    for line in stderr.splitlines():
        m_start = re.search(r"silence_start:\s*(-?\d+(?:\.\d+)?)", line)
        if m_start:
            current_start = float(m_start.group(1))
            continue
        m_end = re.search(
            r"silence_end:\s*(-?\d+(?:\.\d+)?)\s*\|\s*silence_duration:\s*(-?\d+(?:\.\d+)?)",
            line,
        )
        if m_end:
            end_s = float(m_end.group(1))
            dur_s = float(m_end.group(2))
            start_s = current_start if current_start is not None else max(0.0, end_s - dur_s)
            gaps.append({"start_s": round(start_s, 3), "end_s": round(end_s, 3), "duration_s": round(dur_s, 3)})
            current_start = None
    if current_start is not None and duration_s is not None and duration_s > current_start:
        gaps.append(
            {
                "start_s": round(current_start, 3),
                "end_s": round(duration_s, 3),
                "duration_s": round(duration_s - current_start, 3),
            }
        )
    return gaps


# ── Check 2: Real Audio From Both Voices ───────────────────────────────────────────────────────
def _measure_speaker_loudness(
    recording: Path,
    intervals: Sequence[Tuple[float, float]],
    run_cmd: CmdRunner,
) -> Tuple[Optional[float], str]:
    """
    Measure loudness for a speaker's timestamp intervals using ffmpeg ebur128
    (falling back to astats RMS dB if ebur128 cannot integrate short clips).
    """
    if not intervals:
        return None, "no_intervals"

    expr = "+".join(f"between(t,{s:.3f},{e:.3f})" for s, e in intervals if e > s)
    if not expr:
        return None, "empty_intervals"

    af_ebur = f"aselect='{expr}',asetpts=N/SR/TB,ebur128=framelog=quiet"
    rc, _out, err = run_cmd(
        ["ffmpeg", "-hide_banner", "-nostats", "-i", str(recording), "-af", af_ebur, "-f", "null", "-"],
        120,
        None,
    )
    if rc == 0:
        lufs = parse_ebur128_integrated_lufs(err)
        if lufs is not None and lufs > -70.0:
            return round(lufs, 2), "ebur128"

    af_astats = f"aselect='{expr}',asetpts=N/SR/TB,astats=metadata=0:reset=0"
    rc2, _out2, err2 = run_cmd(
        ["ffmpeg", "-hide_banner", "-nostats", "-i", str(recording), "-af", af_astats, "-f", "null", "-"],
        120,
        None,
    )
    if rc2 == 0:
        rms = parse_astats_rms_db(err2)
        if rms is not None:
            return round(rms, 2), "astats_rms_db"

    return None, f"ffmpeg_failed(rc={rc})"


def check_2_real_audio_both_voices(
    artifact_dir: Path,
    *,
    min_words: int = DEFAULT_MIN_WORDS_PER_SPEAKER,
    min_lufs: float = DEFAULT_MIN_LUFS,
    run_cmd: CmdRunner = default_run_cmd,
) -> CheckResult:
    recording = find_recording_file(artifact_dir)
    if recording is None:
        return CheckResult(
            name="2_real_audio_both_voices",
            passed=False,
            message="No recording file found in artifact_dir",
            detail={"artifact_dir": str(artifact_dir)},
        )

    turns = load_transcript_turns(artifact_dir)
    if not turns:
        return CheckResult(
            name="2_real_audio_both_voices",
            passed=False,
            message="No transcript turns found for speaker-split loudness measurement",
            detail={"recording": recording.name},
        )

    host_turns = [t for t in turns if t["speaker"] == "host"]
    guest_turns = [t for t in turns if t["speaker"] == "guest"]
    host_words = sum(len(t["text"].split()) for t in host_turns)
    guest_words = sum(len(t["text"].split()) for t in guest_turns)

    host_intervals = [(t["start_s"], t["end_s"]) for t in host_turns if t["end_s"] > t["start_s"]]
    guest_intervals = [(t["start_s"], t["end_s"]) for t in guest_turns if t["end_s"] > t["start_s"]]

    host_level, host_method = _measure_speaker_loudness(recording, host_intervals, run_cmd)
    guest_level, guest_method = _measure_speaker_loudness(recording, guest_intervals, run_cmd)

    # Overall integrated loudness
    rc_all, _out_all, err_all = run_cmd(
        ["ffmpeg", "-hide_banner", "-nostats", "-i", str(recording), "-af", "ebur128=framelog=quiet", "-f", "null", "-"],
        120,
        None,
    )
    overall_lufs = parse_ebur128_integrated_lufs(err_all) if rc_all == 0 else None

    passed = (
        host_words >= min_words
        and guest_words >= min_words
        and host_level is not None
        and guest_level is not None
        and host_level > min_lufs
        and guest_level > min_lufs
        and (overall_lufs is None or overall_lufs > min_lufs)
    )
    msg = "Both host and guest have real audio above loudness floor" if passed else "Host/guest word count or loudness check failed"
    return CheckResult(
        name="2_real_audio_both_voices",
        passed=passed,
        message=msg,
        detail={
            "recording": recording.name,
            "host_words": host_words,
            "guest_words": guest_words,
            "host_loudness_db": host_level,
            "host_method": host_method,
            "guest_loudness_db": guest_level,
            "guest_method": guest_method,
            "lufs": overall_lufs,
            "overall_lufs": overall_lufs,
            "min_lufs": min_lufs,
            "min_words": min_words,
        },
    )


# ── Check 8: Captions / Transcript Present & In Sync ───────────────────────────────────────────
def _token_overlap(a: str, b: str) -> int:
    ta = set(re.findall(r"[a-zA-Z0-9]{3,}", a.lower()))
    tb = set(re.findall(r"[a-zA-Z0-9]{3,}", b.lower()))
    return len(ta & tb)


def check_8_captions_sync(
    artifact_dir: Path,
    *,
    min_cues: int = DEFAULT_MIN_VTT_CUES,
    max_drift_s: float = DEFAULT_MAX_CAPTION_DRIFT_S,
) -> CheckResult:
    vtt_path = find_captions_file(artifact_dir)
    if vtt_path is None:
        return CheckResult(
            name="8_captions",
            passed=False,
            message="No .vtt captions file found in artifact_dir",
            detail={"artifact_dir": str(artifact_dir)},
        )

    raw_vtt = vtt_path.read_text(encoding="utf-8", errors="replace")
    has_header = raw_vtt.lstrip().startswith("WEBVTT")
    cues = parse_vtt_cues(raw_vtt)
    monotonic = all(cues[i]["start_s"] <= cues[i + 1]["start_s"] for i in range(len(cues) - 1))

    turns = load_transcript_turns(artifact_dir)
    if not turns:
        return CheckResult(
            name="8_captions",
            passed=False,
            message="Missing transcript turns to verify caption sync drift",
            detail={"file": vtt_path.name, "has_header": has_header, "cues": len(cues)},
        )

    drifts: List[float] = []
    for cue in cues:
        # Match cue to transcript turn with highest token overlap, breaking ties by nearest start_s
        best_turn = min(
            turns,
            key=lambda t: (-_token_overlap(cue["text"], t["text"]), abs(cue["start_s"] - t["start_s"])),
        )
        # If cue falls within the matched turn's window, drift is 0; otherwise distance to nearest boundary
        if best_turn["start_s"] <= cue["start_s"] <= best_turn["end_s"]:
            drift = 0.0
        else:
            drift = min(abs(cue["start_s"] - best_turn["start_s"]), abs(cue["start_s"] - best_turn["end_s"]))
        drifts.append(round(drift, 3))

    observed_max_drift: Optional[float] = max(drifts) if drifts else None
    passed = (
        has_header
        and len(cues) >= min_cues
        and monotonic
        and observed_max_drift is not None
        and observed_max_drift <= max_drift_s
    )
    msg = (
        f"Captions valid ({len(cues)} cues, max drift {observed_max_drift:.2f}s <= {max_drift_s:.2f}s)"
        if passed and observed_max_drift is not None
        else "Captions missing header, too few cues, non-monotonic, or drift exceeds threshold"
    )
    return CheckResult(
        name="8_captions",
        passed=passed,
        message=msg,
        detail={
            "file": vtt_path.name,
            "has_header": has_header,
            "cues": len(cues),
            "min_cues": min_cues,
            "monotonic": monotonic,
            "max_drift_s": observed_max_drift,
            "max_drift_threshold_s": max_drift_s,
        },
    )


# ── Check 9: Recording File Valid (ffprobe Duration, Audio Codec, No Gaps > 2 s) ───────────────
def check_9_recording_valid(
    artifact_dir: Path,
    *,
    target_duration_s: float = DEFAULT_TARGET_DURATION_S,
    duration_tolerance_s: float = DEFAULT_DURATION_TOLERANCE_S,
    max_gap_s: float = DEFAULT_MAX_GAP_S,
    silence_noise_db: float = DEFAULT_SILENCE_NOISE_DB,
    run_cmd: CmdRunner = default_run_cmd,
) -> CheckResult:
    recording = find_recording_file(artifact_dir)
    if recording is None:
        return CheckResult(
            name="9_recording_saved",
            passed=False,
            message="No recording file found in artifact_dir",
            detail={"artifact_dir": str(artifact_dir)},
        )

    rc_p, out_p, err_p = run_cmd(
        ["ffprobe", "-v", "error", "-print_format", "json", "-show_format", "-show_streams", str(recording)],
        30,
        None,
    )
    if rc_p != 0:
        return CheckResult(
            name="9_recording_saved",
            passed=False,
            message=f"ffprobe failed (rc={rc_p})",
            detail={"file": recording.name, "stderr": err_p[-250:]},
        )

    try:
        info = json.loads(out_p or "{}")
    except json.JSONDecodeError:
        return CheckResult(
            name="9_recording_saved",
            passed=False,
            message="ffprobe returned invalid JSON",
            detail={"file": recording.name},
        )

    duration_s = float((info.get("format") or {}).get("duration") or 0.0)
    audio_streams = [s for s in (info.get("streams") or []) if s.get("codec_type") == "audio"]
    audio_codec = str(audio_streams[0].get("codec_name") or "").lower() if audio_streams else ""

    dur_min = target_duration_s - duration_tolerance_s
    dur_max = target_duration_s + duration_tolerance_s
    duration_ok = dur_min <= duration_s <= dur_max
    codec_ok = bool(audio_codec) and audio_codec in VALID_AUDIO_CODECS

    # Detect any silence/drop gaps > max_gap_s
    af_sil = f"silencedetect=noise={silence_noise_db}dB:d={max_gap_s}"
    rc_s, _out_s, err_s = run_cmd(
        ["ffmpeg", "-hide_banner", "-nostats", "-i", str(recording), "-af", af_sil, "-f", "null", "-"],
        120,
        None,
    )
    if rc_s != 0:
        return CheckResult(
            name="9_recording_saved",
            passed=False,
            message=f"ffmpeg silencedetect failed (rc={rc_s})",
            detail={"file": recording.name, "stderr": err_s[-250:]},
        )

    gaps = parse_silencedetect_gaps(err_s, duration_s=duration_s)
    over_limit_gaps = [g for g in gaps if g["duration_s"] > max_gap_s]
    worst_gap_s = max((g["duration_s"] for g in gaps), default=0.0)
    gaps_ok = len(over_limit_gaps) == 0

    passed = duration_ok and codec_ok and gaps_ok
    msg = (
        f"Recording valid ({duration_s:.1f}s, codec={audio_codec}, max_gap={worst_gap_s:.2f}s)"
        if passed
        else "Recording failed duration, audio codec, or max-gap check"
    )
    return CheckResult(
        name="9_recording_saved",
        passed=passed,
        message=msg,
        detail={
            "file": recording.name,
            "duration_s": round(duration_s, 2),
            "duration_window_s": [dur_min, dur_max],
            "duration_ok": duration_ok,
            "audio_codec": audio_codec,
            "codec_ok": codec_ok,
            "max_gap_s": round(worst_gap_s, 3),
            "max_gap_threshold_s": max_gap_s,
            "over_limit_gaps": over_limit_gaps,
            "gaps_ok": gaps_ok,
        },
    )


# ── Check 10: Headless Browser Sign-In to /artacast/portal/ (Mock Mode) ────────────────────────
def check_10_browser_auth_mock(
    *,
    repo_dir: Optional[Path] = None,
    portal_url: str = "http://127.0.0.1:8080/artacast/portal/",
    run_cmd: CmdRunner = default_run_cmd,
) -> CheckResult:
    """
    Invoke tools/artacast-e2e/browser_auth_check.mjs in mock mode targeting /artacast/portal/.
    Passes configuration strictly via environment variables (zero secrets in argv).
    """
    root = repo_dir or Path(__file__).resolve().parents[2]
    script = root / "tools/artacast-e2e/browser_auth_check.mjs"
    if not script.is_file():
        return CheckResult(
            name="10_signup_signin_browser",
            passed=False,
            message=f"Missing browser auth script: {script}",
            detail={"script": str(script)},
        )

    env_overrides = {
        "MOCK_MODE": "1",
        "ARTACAST_MOCK_AUTH": "1",
        "PORTAL_URL": portal_url,
        "HEADLESS": "1",
    }
    rc, out, err = run_cmd(["node", str(script)], 180, env_overrides)

    parsed: Dict[str, Any] = {}
    for line in reversed(out.strip().splitlines()):
        line = line.strip()
        if line.startswith("{") and line.endswith("}"):
            try:
                obj = json.loads(line)
                if isinstance(obj, dict):
                    parsed = obj
                    break
            except json.JSONDecodeError:
                continue

    passed = rc == 0 and bool(parsed.get("pass") or parsed.get("passed"))
    msg = (
        "Headless browser mock sign-in to /artacast/portal/ succeeded"
        if passed
        else f"Headless browser mock sign-in failed (rc={rc})"
    )
    return CheckResult(
        name="10_signup_signin_browser",
        passed=passed,
        message=msg,
        detail={
            "script": str(script),
            "portal_url": portal_url,
            "mock_mode": True,
            "rc": rc,
            "result": parsed or {"stderr": err[-250:]},
        },
    )


# ── Unified Entrypoint for B's Rehearsal Runner ────────────────────────────────────────────────
def run_media_checks(
    artifact_dir: Path | str,
    *,
    repo_dir: Optional[Path] = None,
    portal_url: str = "http://127.0.0.1:8080/artacast/portal/",
    max_drift_s: float = DEFAULT_MAX_CAPTION_DRIFT_S,
    max_gap_s: float = DEFAULT_MAX_GAP_S,
    run_cmd: CmdRunner = default_run_cmd,
) -> List[CheckResult]:
    """
    Run offline checks 2, 8, 9, and 10 against `artifact_dir` and return a list of CheckResult.
    """
    art_path = Path(artifact_dir)
    return [
        check_2_real_audio_both_voices(art_path, run_cmd=run_cmd),
        check_8_captions_sync(art_path, max_drift_s=max_drift_s),
        check_9_recording_valid(art_path, max_gap_s=max_gap_s, run_cmd=run_cmd),
        check_10_browser_auth_mock(repo_dir=repo_dir, portal_url=portal_url, run_cmd=run_cmd),
    ]


def main() -> int:
    ap = argparse.ArgumentParser(description="Artacast offline rehearsal media & browser checks (2, 8, 9, 10)")
    ap.add_argument("artifact_dir", type=Path, help="Directory containing recorded rehearsal artifacts")
    ap.add_argument("--repo-dir", type=Path, default=Path(__file__).resolve().parents[2])
    ap.add_argument("--portal-url", default="http://127.0.0.1:8080/artacast/portal/")
    ap.add_argument("--max-drift-s", type=float, default=DEFAULT_MAX_CAPTION_DRIFT_S)
    ap.add_argument("--max-gap-s", type=float, default=DEFAULT_MAX_GAP_S)
    args = ap.parse_args()

    results = run_media_checks(
        args.artifact_dir,
        repo_dir=args.repo_dir,
        portal_url=args.portal_url,
        max_drift_s=args.max_drift_s,
        max_gap_s=args.max_gap_s,
    )
    payload = {
        "ok": all(r.passed for r in results),
        "checks": [r.to_dict() for r in results],
    }
    print(json.dumps(payload, indent=2, ensure_ascii=False))
    return 0 if payload["ok"] else 1


if __name__ == "__main__":
    sys.exit(main())
