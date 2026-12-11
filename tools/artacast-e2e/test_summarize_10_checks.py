#!/usr/bin/env python3
"""
Unit tests for tools/artacast-e2e/summarize_10_checks.py.

Covers:
  1. All-10-pass happy path (exit 0, valid 10-check-summary.json, stdout table)
  2. Single-check failure (Check 9 tail-silence fail -> exit 1, failed_checks == ["9_recording_saved"])
  3. Missing artifact handling (e.g. missing keypool_status.json & stream-url.txt -> exit 1, no crash)
  4. Secret redaction (Bearer tokens, AIza keys, aq- tokens never appear in JSON or stdout)

Stdlib-only Python 3; zero live network calls.
"""
from __future__ import annotations

import json
import subprocess
import sys
import tempfile
from pathlib import Path
from typing import Any, Dict, List

REPO_ROOT = Path(__file__).resolve().parents[2]
SCRIPT = REPO_ROOT / "tools" / "artacast-e2e" / "summarize_10_checks.py"


def _write_passing_run(run_dir: Path) -> None:
    run_dir.mkdir(parents=True, exist_ok=True)
    (run_dir / "stream-url.txt").write_text("https://youtu.be/abc123XYZ\n", encoding="utf-8")
    (run_dir / "keypool_status.json").write_text(json.dumps({"healthy_keys": 5}), encoding="utf-8")
    (run_dir / "castlive-questions.json").write_text(
        json.dumps([{"id": 1, "text": "How do you study?", "votes": 3}]),
        encoding="utf-8",
    )
    e2e_checks: List[Dict[str, Any]] = [
        {"id": 1, "name": "1_live_stream_broadcast", "pass": True, "message": "broadcast live"},
        {"id": 3, "name": "3_keypool_healthy", "pass": True, "message": "keypool ok"},
        {"id": 4, "name": "4_live_chat_and_castlive", "pass": True, "message": "chat + castlive ok"},
        {"id": 5, "name": "5_host_guest_conversation", "pass": True, "message": "host/guest turns ok"},
        {"id": 6, "name": "6_show_pacing_and_timeline", "pass": True, "message": "pacing in zone"},
        {"id": 7, "name": "7_clean_wrap_and_teardown", "pass": True, "message": "clean wrap"},
    ]
    (run_dir / "e2e-report.json").write_text(
        json.dumps({"status": "PASS", "checks": e2e_checks}),
        encoding="utf-8",
    )
    media_checks: List[Dict[str, Any]] = [
        {"name": "2_real_audio_both_voices", "pass": True, "message": "both voices above -45 LUFS"},
        {"name": "8_captions", "pass": True, "message": "captions valid (12 cues, max drift 0.30s)"},
        {"name": "9_recording_saved", "pass": True, "message": "recording valid (900.2s, codec=aac, max_gap=0.40s)"},
        {"name": "10_signup_signin_browser", "pass": True, "message": "browser mock sign-in ok"},
    ]
    (run_dir / "media-checks.json").write_text(
        json.dumps({"ok": True, "checks": media_checks}),
        encoding="utf-8",
    )


def _run_cli(run_dir: Path) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        [sys.executable, str(SCRIPT), str(run_dir)],
        capture_output=True,
        text=True,
    )


def test_all_10_pass() -> None:
    with tempfile.TemporaryDirectory() as td:
        rd = Path(td) / "run-pass"
        _write_passing_run(rd)

        res = _run_cli(rd)
        assert res.returncode == 0, f"expected rc=0, got {res.returncode}: {res.stdout}\n{res.stderr}"
        assert "VERDICT: PASS (10/10)" in res.stdout

        summary_path = rd / "10-check-summary.json"
        assert summary_path.is_file()
        data = json.loads(summary_path.read_text(encoding="utf-8"))
        assert data["passed"] is True
        assert data["passed_count"] == 10
        assert data["total_checks"] == 10
        assert data["failed_checks"] == []
        assert [c["id"] for c in data["checks"]] == list(range(1, 11))
        assert all(c["pass"] is True for c in data["checks"])


def test_single_check_failure_tail_silence() -> None:
    with tempfile.TemporaryDirectory() as td:
        rd = Path(td) / "run-fail-c9"
        _write_passing_run(rd)

        media = json.loads((rd / "media-checks.json").read_text(encoding="utf-8"))
        media["ok"] = False
        for c in media["checks"]:
            if c["name"] == "9_recording_saved":
                c["pass"] = False
                c["message"] = "Recording failed max-gap check: 5.0s trailing silence at EOF"
        (rd / "media-checks.json").write_text(json.dumps(media), encoding="utf-8")

        res = _run_cli(rd)
        assert res.returncode == 1, f"expected rc=1, got {res.returncode}"
        assert "VERDICT: FAIL (9/10)" in res.stdout
        assert "9_recording_saved" in res.stdout

        data = json.loads((rd / "10-check-summary.json").read_text(encoding="utf-8"))
        assert data["passed"] is False
        assert data["passed_count"] == 9
        assert data["failed_checks"] == ["9_recording_saved"]
        c9 = next(c for c in data["checks"] if c["id"] == 9)
        assert c9["pass"] is False
        assert "trailing silence" in c9["reason"]


def test_missing_artifacts_handled_cleanly() -> None:
    with tempfile.TemporaryDirectory() as td:
        rd = Path(td) / "run-missing"
        _write_passing_run(rd)
        (rd / "keypool_status.json").unlink()
        (rd / "stream-url.txt").unlink()

        res = _run_cli(rd)
        assert res.returncode == 1
        data = json.loads((rd / "10-check-summary.json").read_text(encoding="utf-8"))
        assert data["passed"] is False
        assert "1_live_stream_broadcast" in data["failed_checks"]
        assert "3_keypool_healthy" in data["failed_checks"]
        c1 = next(c for c in data["checks"] if c["id"] == 1)
        c3 = next(c for c in data["checks"] if c["id"] == 3)
        assert "missing artifact" in c1["reason"]
        assert "missing artifact" in c3["reason"]


def test_secret_redaction_in_json_and_stdout() -> None:
    with tempfile.TemporaryDirectory() as td:
        rd = Path(td) / "run-secrets"
        _write_passing_run(rd)

        sentinels = [
            "aq-super-secret-token-999",
            "AIzaSyDummySecretKey1234567890",
            "ya29.oauthsecret",
        ]
        e2e = json.loads((rd / "e2e-report.json").read_text(encoding="utf-8"))
        e2e["checks"][2]["pass"] = False
        e2e["checks"][2]["message"] = (
            f"HTTP 401 Authorization: Bearer {sentinels[0]} "
            f"api_key={sentinels[1]} token={sentinels[2]}"
        )
        (rd / "e2e-report.json").write_text(json.dumps(e2e), encoding="utf-8")

        res = _run_cli(rd)
        assert res.returncode == 1
        summary_raw = (rd / "10-check-summary.json").read_text(encoding="utf-8")
        combined = res.stdout + "\n" + res.stderr + "\n" + summary_raw
        for s in sentinels:
            assert s not in combined, f"secret sentinel leaked: {s}"
        assert "[REDACTED]" in summary_raw


def test_keypool_keys_array_fail_closed_and_ok_field() -> None:
    with tempfile.TemporaryDirectory() as td:
        rd = Path(td) / "run-keypool-exhausted"
        _write_passing_run(rd)
        (rd / "keypool_status.json").write_text(
            json.dumps(
                {
                    "keys": [
                        {"index": 0, "status": "exhausted", "cooldown_remaining_s": 60},
                        {"index": 1, "ok": False},
                    ]
                }
            ),
            encoding="utf-8",
        )
        res = _run_cli(rd)
        assert res.returncode == 1
        data = json.loads((rd / "10-check-summary.json").read_text(encoding="utf-8"))
        assert data["failed_checks"] == ["3_keypool_healthy"]


def main() -> int:
    test_all_10_pass()
    test_single_check_failure_tail_silence()
    test_missing_artifacts_handled_cleanly()
    test_secret_redaction_in_json_and_stdout()
    test_keypool_keys_array_fail_closed_and_ok_field()
    print("artacast 10-check summary tests ok")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
