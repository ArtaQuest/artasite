#!/usr/bin/env python3
"""Pytest suite for tools/rehearsal/media_checks.py and cast_gate_check.gate_2_visual_pipeline."""
from __future__ import annotations

import json
from pathlib import Path
from typing import Dict, List, Optional, Sequence, Tuple

import pytest

from tools.cast_gate_check import gate_2_visual_pipeline
from tools.rehearsal.media_checks import (
    CheckResult,
    check_2_real_audio_both_voices,
    check_8_captions_sync,
    check_9_recording_valid,
    check_10_browser_auth_mock,
    run_media_checks,
)


def _write_sample_artifacts(art_dir: Path, *, drift_s: float = 0.2, host_words: int = 45, guest_words: int = 50) -> None:
    (art_dir / "episode.mp4").write_bytes(b"\x00" * 2048)

    host_text = " ".join(f"hostword{i}" for i in range(host_words))
    guest_text = " ".join(f"guestword{i}" for i in range(guest_words))

    turns = []
    vtt_lines = ["WEBVTT", ""]
    for idx in range(10):
        start_s = idx * 10.0
        end_s = start_s + 8.0
        speaker = "host" if idx % 2 == 0 else "guest"
        text = host_text if idx == 0 else (guest_text if idx == 1 else f"{speaker} turn number {idx} studio design")
        turns.append({"speaker": speaker, "start_s": start_s, "end_s": end_s, "text": text})

        c_start = start_s + drift_s
        c_end = end_s + drift_s
        vtt_lines.append(f"00:{int(c_start // 60):02d}:{c_start % 60:06.3f} --> 00:{int(c_end // 60):02d}:{c_end % 60:06.3f}")
        vtt_lines.append(text)
        vtt_lines.append("")

    (art_dir / "transcript.jsonl").write_text("\n".join(json.dumps(t) for t in turns) + "\n", encoding="utf-8")
    (art_dir / "episode-captions.vtt").write_text("\n".join(vtt_lines), encoding="utf-8")


def test_check_2_real_audio_both_voices_pass_and_fail(tmp_path: Path) -> None:
    _write_sample_artifacts(tmp_path)

    def fake_ffmpeg_ok(cmd: Sequence[str], timeout: int, env: Optional[Dict[str, str]]) -> Tuple[int, str, str]:
        assert cmd[0] == "ffmpeg"
        return 0, "", "Summary:\n  Integrated loudness:\n    I:         -20.4 LUFS\n"

    res = check_2_real_audio_both_voices(tmp_path, run_cmd=fake_ffmpeg_ok)
    assert isinstance(res, CheckResult)
    assert res.name == "2_real_audio_both_voices"
    assert res.passed is True
    assert res.detail["host_loudness_db"] == -20.4
    assert res.detail["guest_loudness_db"] == -20.4
    assert res.detail["lufs"] == -20.4
    assert res.detail["overall_lufs"] == -20.4

    # Failing case: guest audio is silent (-62.0 LUFS < -45.0 LUFS)
    calls = {"n": 0}

    def fake_ffmpeg_silent_guest(cmd: Sequence[str], timeout: int, env: Optional[Dict[str, str]]) -> Tuple[int, str, str]:
        calls["n"] += 1
        lufs = -21.0 if calls["n"] == 1 else -62.0
        return 0, "", f"    I:         {lufs} LUFS\n"

    res_fail = check_2_real_audio_both_voices(tmp_path, run_cmd=fake_ffmpeg_silent_guest)
    assert res_fail.passed is False


def test_check_8_captions_sync_pass_and_drift_fail(tmp_path: Path) -> None:
    _write_sample_artifacts(tmp_path, drift_s=0.4)
    res_ok = check_8_captions_sync(tmp_path, max_drift_s=2.0)
    assert res_ok.name == "8_captions"
    assert res_ok.passed is True
    assert res_ok.detail["cues"] == 10
    assert res_ok.detail["max_drift_s"] <= 2.0

    # Drift beyond threshold (cue starts 12s after turn end)
    bad_dir = tmp_path / "drifted"
    bad_dir.mkdir()
    _write_sample_artifacts(bad_dir, drift_s=12.0)
    res_bad = check_8_captions_sync(bad_dir, max_drift_s=2.0)
    assert res_bad.passed is False
    assert res_bad.detail["max_drift_s"] > 2.0

    # Empty VTT cues must emit None (not Infinity) so strict JSON serialization succeeds
    empty_dir = tmp_path / "empty_vtt"
    empty_dir.mkdir()
    _write_sample_artifacts(empty_dir)
    (empty_dir / "episode-captions.vtt").write_text("WEBVTT\n\n", encoding="utf-8")
    res_empty = check_8_captions_sync(empty_dir, max_drift_s=2.0)
    assert res_empty.passed is False
    assert res_empty.detail["max_drift_s"] is None
    json.dumps(res_empty.to_dict(), allow_nan=False)


def test_check_9_recording_valid_duration_codec_and_gaps(tmp_path: Path) -> None:
    _write_sample_artifacts(tmp_path)

    def make_runner(duration_s: float, codec: str, gap_stderr: str):
        def _run(cmd: Sequence[str], timeout: int, env: Optional[Dict[str, str]]) -> Tuple[int, str, str]:
            if cmd[0] == "ffprobe":
                payload = {
                    "format": {"duration": str(duration_s)},
                    "streams": [{"codec_type": "audio", "codec_name": codec}],
                }
                return 0, json.dumps(payload), ""
            return 0, "", gap_stderr

        return _run

    # Passing: 900.4 s, aac, no gaps > 2.0 s
    res_ok = check_9_recording_valid(tmp_path, run_cmd=make_runner(900.4, "aac", ""))
    assert res_ok.name == "9_recording_saved"
    assert res_ok.passed is True

    # Failing: duration out of 900 +/- 5 window
    res_short = check_9_recording_valid(tmp_path, run_cmd=make_runner(880.0, "aac", ""))
    assert res_short.passed is False
    assert res_short.detail["duration_ok"] is False

    # Failing: silence gap 3.4 s > 2.0 s
    gap_log = "[silencedetect @ 0x1] silence_start: 120.0\n[silencedetect @ 0x1] silence_end: 123.4 | silence_duration: 3.4\n"
    res_gap = check_9_recording_valid(tmp_path, run_cmd=make_runner(900.0, "aac", gap_log))
    assert res_gap.passed is False
    assert res_gap.detail["gaps_ok"] is False
    assert res_gap.detail["max_gap_s"] == 3.4

    # Failing: unclosed silence_start at EOF (895.0 on a 900.0s recording => 5.0s trailing silence)
    eof_gap_log = "[silencedetect @ 0x1] silence_start: 895.0\n"
    res_eof_gap = check_9_recording_valid(tmp_path, run_cmd=make_runner(900.0, "aac", eof_gap_log))
    assert res_eof_gap.passed is False
    assert res_eof_gap.detail["gaps_ok"] is False
    assert res_eof_gap.detail["max_gap_s"] == 5.0


def test_check_10_browser_auth_mock_env_and_no_argv_secrets(tmp_path: Path) -> None:
    script = tmp_path / "tools/artacast-e2e/browser_auth_check.mjs"
    script.parent.mkdir(parents=True)
    script.write_text("// mock stub\n", encoding="utf-8")

    seen: Dict[str, object] = {}

    def fake_node(cmd: Sequence[str], timeout: int, env: Optional[Dict[str, str]]) -> Tuple[int, str, str]:
        seen["cmd"] = list(cmd)
        seen["env"] = dict(env or {})
        return 0, json.dumps({"pass": True, "url": "http://127.0.0.1:8080/artacast/portal/"}), ""

    res = check_10_browser_auth_mock(repo_dir=tmp_path, run_cmd=fake_node)
    assert res.name == "10_signup_signin_browser"
    assert res.passed is True
    assert seen["cmd"] == ["node", str(script)]
    assert seen["env"]["MOCK_MODE"] == "1"
    assert seen["env"]["PORTAL_URL"].endswith("/artacast/portal/")


def test_run_media_checks_returns_all_four_results(tmp_path: Path) -> None:
    art_dir = tmp_path / "artifacts"
    art_dir.mkdir()
    _write_sample_artifacts(art_dir)

    script = tmp_path / "tools/artacast-e2e/browser_auth_check.mjs"
    script.parent.mkdir(parents=True)
    script.write_text("// mock stub\n", encoding="utf-8")

    def fake_all(cmd: Sequence[str], timeout: int, env: Optional[Dict[str, str]]) -> Tuple[int, str, str]:
        if cmd[0] == "ffprobe":
            return 0, json.dumps({"format": {"duration": "900.0"}, "streams": [{"codec_type": "audio", "codec_name": "aac"}]}), ""
        if cmd[0] == "ffmpeg":
            return 0, "", "    I:         -19.5 LUFS\n"
        if cmd[0] == "node":
            return 0, json.dumps({"pass": True}), ""
        return 1, "", "unexpected"

    results: List[CheckResult] = run_media_checks(art_dir, repo_dir=tmp_path, run_cmd=fake_all)
    assert [r.name for r in results] == [
        "2_real_audio_both_voices",
        "8_captions",
        "9_recording_saved",
        "10_signup_signin_browser",
    ]
    assert all(r.passed for r in results)


def test_gate_2_visual_pipeline_fails_when_since_epoch_is_none(tmp_path: Path) -> None:
    res = gate_2_visual_pipeline(tmp_path, tmp_path, since_epoch=None)
    assert res["pass"] is False
    assert "freshness" in str(res["detail"]).lower()
