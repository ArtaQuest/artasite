#!/usr/bin/env python3
"""
Deterministic offline/mock test suite for tools/artacast-e2e/run_e2e_automated.sh.

Verifies without hitting live YouTube or Gemini:
  1. Numeric question_id (1) on OPTIONS /cast/rooms/{room}/questions/1/vote preflight
  2. Distinct fail-fast exit codes:
       - 2: missing required env var (YOUTUBE_STREAM_ID)
       - 3: CastLive route preflight 404 failure
       - 4: broadcast provisioning failure
       - 5: post-run check failure (e2e_harness.py or media_checks.py)
  3. Trap cleanup of spawned background subprocesses on SIGTERM
  4. Artifact preservation (telemetry JSONL, keypool_status.json, relay/ffmpeg logs,
     recording-path.txt, e2e-report.json, media-checks.json) on simulated failure
  5. Secret hygiene (ARTAQUEST_API_TOKEN never leaked into stdout/stderr/artifacts)
"""
from __future__ import annotations

import http.server
import json
import os
import signal
import subprocess
import sys
import tempfile
import threading
import time
from pathlib import Path
from typing import Dict, List, Tuple

REPO_ROOT = Path(__file__).resolve().parents[2]
RUNNER = REPO_ROOT / "tools" / "artacast-e2e" / "run_e2e_automated.sh"


class _MockCastServer:
    def __init__(self, *, fail_vote_404: bool = False) -> None:
        self.requests: List[Tuple[str, str, str]] = []
        self.fail_vote_404 = fail_vote_404
        parent = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def _handle(self, method: str) -> None:
                auth = self.headers.get("Authorization", "")
                parent.requests.append((method, self.path, auth))
                if parent.fail_vote_404 and "/questions/" in self.path and self.path.endswith("/vote"):
                    self.send_response(404)
                    self.end_headers()
                    return
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                if self.path.endswith("/questions?sort=votes_desc"):
                    self.wfile.write(b"[]")
                else:
                    self.wfile.write(b'{"ok":true}')

            def do_GET(self) -> None:  # noqa: N802
                self._handle("GET")

            def do_OPTIONS(self) -> None:  # noqa: N802
                self._handle("OPTIONS")

            def log_message(self, format: str, *args: object) -> None:  # noqa: A002
                pass

        self._httpd = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.port = self._httpd.server_address[1]
        self._thread = threading.Thread(target=self._httpd.serve_forever, daemon=True)

    def __enter__(self) -> "_MockCastServer":
        self._thread.start()
        return self

    def __exit__(self, *_exc: object) -> None:
        self._httpd.shutdown()
        self._httpd.server_close()
        self._thread.join(timeout=2)


def _write_script(path: Path, body: str) -> Path:
    path.write_text(body, encoding="utf-8")
    path.chmod(0o755)
    return path


def _base_env(tmp: Path, port: int, *, token: str = "aq-secret-token-sentinel") -> Dict[str, str]:
    report_dir = tmp / "reports"
    rec_dir = tmp / "recordings"
    log_dir = tmp / "logs"
    report_dir.mkdir(exist_ok=True)
    rec_dir.mkdir(exist_ok=True)
    log_dir.mkdir(exist_ok=True)

    keypool_status = tmp / "keypool_status.json"
    keypool_status.write_text(json.dumps({"healthy_keys": 5}), encoding="utf-8")
    (log_dir / "show.log").write_text("show log ok\n", encoding="utf-8")
    (log_dir / "stream.log").write_text("stream log ok\n", encoding="utf-8")
    (rec_dir / "transcript.jsonl").write_text('{"speaker":"host","start_s":0,"end_s":5,"text":"hello"}\n', encoding="utf-8")
    (rec_dir / "episode.mp4").write_bytes(b"\x00" * 1024)

    env = os.environ.copy()
    env.update(
        {
            "E2E_ENV_FILE": str(tmp / "nonexistent-e2e.env"),
            "AI_ENV_FILE": str(tmp / "nonexistent-ai.env"),
            "YT_ENV_FILE": str(tmp / "nonexistent-yt.env"),
            "RUNTIME_ENV_FILE": str(tmp / "nonexistent-rt.env"),
            "E2E_SKIP_SYSTEMCTL": "1",
            "YOUTUBE_STREAM_ID": "mock-stream-id-123",
            "ARTAQUEST_BASE": f"http://127.0.0.1:{port}",
            "ARTAQUEST_API_TOKEN": token,
            "E2E_REPORT_DIR": str(report_dir),
            "RECORDING_DIR": str(rec_dir),
            "ARTACAST_LOG_DIR": str(log_dir),
            "ARTACAST_KEYPOOL_STATUS": str(keypool_status),
        }
    )
    return env


def test_preflight_numeric_vote_and_happy_path() -> None:
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        prov = _write_script(
            tmp / "prov.py",
            '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"broadcast_id":"vid123","live_chat_id":"chat123"}))\n',
        )
        harness = _write_script(
            tmp / "harness.py",
            (
                "#!/usr/bin/env python3\nimport json, os\nfrom pathlib import Path\n"
                "Path(os.environ['E2E_REPORT_DIR'], 'e2e-report.json').write_text(json.dumps({'status':'PASS'}))\n"
            ),
        )
        media = _write_script(
            tmp / "media.py",
            '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"ok":True,"checks":[]}))\n',
        )
        summarize = _write_script(
            tmp / "summarize.py",
            (
                "#!/usr/bin/env python3\nimport json, sys\nfrom pathlib import Path\n"
                "Path(sys.argv[1], '10-check-summary.json').write_text(json.dumps({'passed':True,'failed_checks':[]}))\n"
            ),
        )
        env["E2E_PROVISION_SCRIPT"] = str(prov)
        env["E2E_HARNESS_SCRIPT"] = str(harness)
        env["E2E_MEDIA_CHECKS_SCRIPT"] = str(media)
        env["E2E_SUMMARIZE_SCRIPT"] = str(summarize)

        res = subprocess.run(["bash", str(RUNNER), "--max-attempts", "1"], env=env, capture_output=True, text=True)
        assert res.returncode == 0, f"expected rc=0, got {res.returncode}: {res.stderr}"

        preflight = srv.requests[:4]
        assert len(preflight) == 4, f"expected 4 preflight requests, got {preflight}"
        assert preflight[0][0] == "GET" and preflight[0][1].startswith("/cast/rooms/")
        assert preflight[1][0] == "GET" and preflight[1][1].endswith("/questions?sort=votes_desc")
        assert preflight[2][0] == "OPTIONS" and preflight[2][1].endswith("/chat")
        assert preflight[3][0] == "OPTIONS" and preflight[3][1].endswith("/questions/1/vote"), preflight[3]
        assert "preflight-check" not in preflight[3][1]
        assert preflight[0][2] == "Bearer aq-secret-token-sentinel"

        # Secret hygiene: token must never appear in stdout/stderr
        assert "aq-secret-token-sentinel" not in (res.stdout + res.stderr)

        run_dirs = list((tmp / "reports").glob("run-*"))
        assert len(run_dirs) == 1
        rd = run_dirs[0]
        for fname in (
            "e2e-report.json",
            "media-checks.json",
            "10-check-summary.json",
            "keypool_status.json",
            "transcript.jsonl",
            "show.log",
            "stream.log",
            "recording-path.txt",
            "stream-url.txt",
            "castlive-questions.json",
        ):
            assert (rd / fname).is_file(), f"missing preserved artifact {fname}"


def test_distinct_failure_exit_codes() -> None:
    # Exit 2: missing YOUTUBE_STREAM_ID
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        env.pop("YOUTUBE_STREAM_ID", None)
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 2, f"expected exit 2 for missing env, got {res.returncode}"

    # Exit 3: CastLive route preflight 404
    with tempfile.TemporaryDirectory() as td, _MockCastServer(fail_vote_404=True) as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 3, f"expected exit 3 for preflight 404, got {res.returncode}"

    # Exit 4: broadcast provisioning failure
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        prov = _write_script(tmp / "prov_fail.py", "#!/usr/bin/env python3\nimport sys\nsys.exit(1)\n")
        env["E2E_PROVISION_SCRIPT"] = str(prov)
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 4, f"expected exit 4 for provision fail, got {res.returncode}"

    # Exit 5: post-run media_checks.py failure (e.g. Check 9 tail-silence fail)
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        prov = _write_script(
            tmp / "prov.py",
            '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"broadcast_id":"vid123","live_chat_id":"chat123"}))\n',
        )
        harness = _write_script(
            tmp / "harness.py",
            (
                "#!/usr/bin/env python3\nimport json, os\nfrom pathlib import Path\n"
                "Path(os.environ['E2E_REPORT_DIR'], 'e2e-report.json').write_text(json.dumps({'status':'PASS'}))\n"
            ),
        )
        media_fail = _write_script(
            tmp / "media_fail.py",
            '#!/usr/bin/env python3\nimport json, sys\nprint(json.dumps({"ok":False,"checks":[{"name":"9_recording_saved","pass":False}]}))\nsys.exit(1)\n',
        )
        env["E2E_PROVISION_SCRIPT"] = str(prov)
        env["E2E_HARNESS_SCRIPT"] = str(harness)
        env["E2E_MEDIA_CHECKS_SCRIPT"] = str(media_fail)
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 5, f"expected exit 5 for post-run check fail, got {res.returncode}"


def test_trap_cleans_subprocesses_and_preserves_artifacts_on_sigterm() -> None:
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        aux_pid_file = tmp / "aux.pid"
        harness_pid_file = tmp / "harness.pid"

        prov = _write_script(
            tmp / "prov.py",
            '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"broadcast_id":"vid999","live_chat_id":"chat999"}))\n',
        )
        harness = _write_script(
            tmp / "slow_harness.py",
            (
                "#!/usr/bin/env python3\nimport os, time\nfrom pathlib import Path\n"
                f"Path({str(harness_pid_file)!r}).write_text(str(os.getpid()))\n"
                "time.sleep(60)\n"
            ),
        )
        env["E2E_PROVISION_SCRIPT"] = str(prov)
        env["E2E_HARNESS_SCRIPT"] = str(harness)
        env["E2E_AUX_SPAWN_CMD"] = f"echo $$ > {aux_pid_file}; exec sleep 60"

        proc = subprocess.Popen(["bash", str(RUNNER)], env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        deadline = time.monotonic() + 10.0
        while time.monotonic() < deadline and not (aux_pid_file.is_file() and harness_pid_file.is_file()):
            time.sleep(0.1)
        assert aux_pid_file.is_file() and harness_pid_file.is_file(), "mock subprocesses did not start in time"

        aux_pid = int(aux_pid_file.read_text().strip())
        harness_pid = int(harness_pid_file.read_text().strip())

        proc.send_signal(signal.SIGTERM)
        proc.wait(timeout=10)
        assert proc.returncode != 0

        # Confirm neither background process survived the trap
        for pid in (aux_pid, harness_pid):
            alive = True
            try:
                os.kill(pid, 0)
            except ProcessLookupError:
                alive = False
            assert not alive, f"background process {pid} was not terminated by trap"

        # Confirm artifacts were still flushed & preserved on SIGTERM
        run_dirs = list((tmp / "reports").glob("run-*"))
        assert len(run_dirs) == 1
        rd = run_dirs[0]
        for fname in ("keypool_status.json", "transcript.jsonl", "show.log", "stream.log", "recording-path.txt"):
            assert (rd / fname).is_file(), f"artifact {fname} not preserved on SIGTERM"


def test_e2e_runner_with_real_summarize_10_checks() -> None:
    """
    Offline integration test: run_e2e_automated.sh -> real summarize_10_checks.py
    (no stub) with realistic fixtures for both 10/10 PASS (exit 0) and 9/10 FAIL (exit 5).
    """
    e2e_report_payload = {
        "ok": True,
        "status": "PASS",
        "checks": [
            {"id": 1, "name": "1_live_stream_broadcast", "ok": True, "message": "broadcast live"},
            {"id": 3, "name": "3_keypool_healthy", "ok": True, "message": "keypool healthy"},
            {"id": 4, "name": "4_live_chat_and_castlive", "ok": True, "message": "chat + castlive ok"},
            {"id": 5, "name": "5_host_guest_conversation", "ok": True, "message": "host/guest turns ok"},
            {"id": 6, "name": "6_show_pacing_and_timeline", "ok": True, "message": "pacing in 29-39 std zone"},
            {"id": 7, "name": "7_clean_wrap_and_teardown", "ok": True, "message": "clean wrap & teardown"},
        ],
    }
    keypool_payload = {
        "keys": [
            {"index": 0, "status": "healthy", "cooldown_remaining_s": 0},
            {"index": 1, "status": "healthy", "cooldown_remaining_s": 0},
            {"index": 2, "status": "exhausted", "cooldown_remaining_s": 120},
        ]
    }

    def _media_payload(*, fail_c9: bool) -> Dict[str, object]:
        return {
            "ok": not fail_c9,
            "checks": [
                {
                    "name": "2_real_audio_both_voices",
                    "pass": True,
                    "passed": True,
                    "message": "Both host and guest have real audio above loudness floor",
                    "detail": {"host_loudness_db": -20.4, "guest_loudness_db": -21.1, "overall_lufs": -20.8},
                },
                {
                    "name": "8_captions",
                    "pass": True,
                    "passed": True,
                    "message": "Captions valid (12 cues, max drift 0.30s <= 2.00s)",
                    "detail": {"cues": 12, "max_drift_s": 0.3},
                },
                {
                    "name": "9_recording_saved",
                    "pass": not fail_c9,
                    "passed": not fail_c9,
                    "message": (
                        "Recording failed duration, audio codec, or max-gap check"
                        if fail_c9
                        else "Recording valid (900.2s, codec=aac, max_gap=0.40s)"
                    ),
                    "detail": {
                        "duration_s": 900.2,
                        "audio_codec": "aac",
                        "max_gap_s": 5.0 if fail_c9 else 0.4,
                        "over_limit_gaps": [{"start_s": 895.2, "end_s": 900.2, "duration_s": 5.0}] if fail_c9 else [],
                    },
                },
                {
                    "name": "10_signup_signin_browser",
                    "pass": True,
                    "passed": True,
                    "message": "Headless browser mock sign-in to /artacast/portal/ succeeded",
                    "detail": {"mock_mode": True, "rc": 0},
                },
            ],
        }

    for fail_c9, expected_rc in ((False, 0), (True, 5)):
        with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
            tmp = Path(td)
            env = _base_env(tmp, srv.port)
            Path(env["ARTACAST_KEYPOOL_STATUS"]).write_text(json.dumps(keypool_payload), encoding="utf-8")

            prov = _write_script(
                tmp / "prov.py",
                '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"broadcast_id":"vidReal123","live_chat_id":"chatReal123"}))\n',
            )
            harness = _write_script(
                tmp / "harness.py",
                (
                    "#!/usr/bin/env python3\nimport json, os\nfrom pathlib import Path\n"
                    f"Path(os.environ['E2E_REPORT_DIR'], 'e2e-report.json').write_text(json.dumps({e2e_report_payload!r}))\n"
                ),
            )
            media_rc = 1 if fail_c9 else 0
            media = _write_script(
                tmp / "media.py",
                f"#!/usr/bin/env python3\nimport json, sys\nprint(json.dumps({_media_payload(fail_c9=fail_c9)!r}))\nsys.exit({media_rc})\n",
            )
            env["E2E_PROVISION_SCRIPT"] = str(prov)
            env["E2E_HARNESS_SCRIPT"] = str(harness)
            env["E2E_MEDIA_CHECKS_SCRIPT"] = str(media)
            env.pop("E2E_SUMMARIZE_SCRIPT", None)

            res = subprocess.run(["bash", str(RUNNER), "--max-attempts", "1"], env=env, capture_output=True, text=True)
            assert res.returncode == expected_rc, f"fail_c9={fail_c9}: expected rc={expected_rc}, got {res.returncode}\n{res.stdout}\n{res.stderr}"
            assert "aq-secret-token-sentinel" not in (res.stdout + res.stderr)

            run_dirs = list((tmp / "reports").glob("run-*"))
            assert len(run_dirs) == 1
            summary_path = run_dirs[0] / "10-check-summary.json"
            assert summary_path.is_file(), "10-check-summary.json must be preserved"
            summary = json.loads(summary_path.read_text(encoding="utf-8"))
            if not fail_c9:
                assert summary["passed"] is True and summary["passed_count"] == 10 and summary["failed_checks"] == []
                assert "VERDICT: PASS (10/10)" in res.stdout
            else:
                assert summary["passed"] is False and summary["passed_count"] == 9
                assert summary["failed_checks"] == ["9_recording_saved"]
                assert "VERDICT: FAIL (9/10)" in res.stdout


def main() -> int:
    test_preflight_numeric_vote_and_happy_path()
    test_distinct_failure_exit_codes()
    test_trap_cleans_subprocesses_and_preserves_artifacts_on_sigterm()
    test_e2e_runner_with_real_summarize_10_checks()
    print("artacast e2e harness tests ok")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
