#!/usr/bin/env python3
"""
Deterministic offline/mock test suite for tools/artacast-e2e/run_e2e_automated.sh.

Verifies without hitting live YouTube or Gemini:
  1. Preflight GETs /artacast/page, /artacast/live/room and /artacast/live/feed
  2. Distinct fail-fast exit codes:
       - 2: missing WordPress/relay auth, or a manual YOUTUBE_STREAM_ID / YOUTUBE_STREAM_KEY
       - 3: ArtaCast route preflight 404 failure
       - 4: broadcast provisioning failure (including JSON without a relay ticket)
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
import urllib.parse
from pathlib import Path
from typing import Dict, List, Tuple

REPO_ROOT = Path(__file__).resolve().parents[2]
RUNNER = REPO_ROOT / "tools" / "artacast-e2e" / "run_e2e_automated.sh"
ROOM_KEY = "room-e2e-1"


class _MockCastServer:
    def __init__(self, *, fail_feed_404: bool = False, rooms: Tuple[str, ...] = (ROOM_KEY,)) -> None:
        self.requests: List[Tuple[str, str, str]] = []
        self.fail_feed_404 = fail_feed_404
        self.rooms = set(rooms)
        parent = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def _handle(self, method: str) -> None:
                auth = self.headers.get("Authorization", "")
                parent.requests.append((method, self.path, auth))
                bare = self.path.split("?", 1)[0]
                if parent.fail_feed_404 and bare.endswith("/artacast/live/feed"):
                    # A route that is not registered: WordPress answers rest_no_route.
                    self._json(404, b'{"code":"rest_no_route","message":"No route was found.","data":{"status":404}}')
                    return
                if bare.endswith("/artacast/live/room") or bare.endswith("/artacast/live/feed"):
                    key = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query).get("key", [""])[0]
                    if key not in parent.rooms:
                        # Production: an unknown room is an application 404, not a missing route.
                        self._json(404, b'{"error":"not_found","message":"There is no ArtaCast room here."}')
                        return
                if bare.endswith("/artacast/live/feed"):
                    self._json(200, b'{"ok":true,"chat":[],"questions":[]}')
                else:
                    self._json(200, b'{"ok":true}')

            def _json(self, code: int, body: bytes) -> None:
                self.send_response(code)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                self.wfile.write(body)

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
            "AQ_GUEST_COOKIE": "guest-cookie",
            "AQ_GUEST_NONCE": "guest-nonce",
            "AQ_HOST_COOKIE": "host-cookie",
            "AQ_HOST_NONCE": "host-nonce",
            "CAST_LIVE_RELAY_SECRET": "r" * 40,
            "ARTAQUEST_BASE": f"http://127.0.0.1:{port}",
            "ARTAQUEST_API_TOKEN": token,
            "E2E_REPORT_DIR": str(report_dir),
            "RECORDING_DIR": str(rec_dir),
            "ARTACAST_LOG_DIR": str(log_dir),
            "ARTACAST_KEYPOOL_STATUS": str(keypool_status),
            "ARTACAST_RTMPS_URL_FILE": str(tmp / "run" / "rtmps-url"),
        }
    )
    env.pop("YOUTUBE_STREAM_ID", None)
    env.pop("YOUTUBE_STREAM_KEY", None)
    env.pop("YT_STREAM_KEY", None)
    env.pop("ARTACAST_RELAY_TICKET", None)
    return env


def test_preflight_numeric_vote_and_happy_path() -> None:
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        prov = _write_script(
            tmp / "prov.py",
            '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"request_id":42,"broadcast_id":"vid123","room_key":"room-e2e-1"}))\n',
        )
        harness = _write_script(
            tmp / "harness.py",
            (
                "#!/usr/bin/env python3\nimport json, os\nfrom pathlib import Path\n"
                "Path(os.environ['E2E_REPORT_DIR'], 'e2e-report.json').write_text(json.dumps({'status':'PASS'}))\n"
                "Path(os.environ['E2E_REPORT_DIR'], 'harness-env.json').write_text(json.dumps({'ticket': 'ARTACAST_RELAY_TICKET' in os.environ, 'room': os.environ.get('ROOM_ID','')}))\n"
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

        preflight = srv.requests[:3]
        assert len(preflight) == 3, f"expected 3 preflight requests, got {preflight}"
        assert preflight[0][0] == "GET" and preflight[0][1] == "/artacast/page", preflight[0]
        assert preflight[1][0] == "GET" and preflight[1][1].startswith("/artacast/live/room?key="), preflight[1]
        assert preflight[2][0] == "GET" and "/artacast/live/feed?key=" in preflight[2][1], preflight[2]
        assert preflight[0][2] == "Bearer aq-secret-token-sentinel"
        assert any("/artacast/live/feed?key=" in path for _method, path, _auth in srv.requests[3:]), srv.requests
        henv = json.loads((tmp / "reports" / "harness-env.json").read_text())
        assert henv == {"ticket": False, "room": ROOM_KEY}, henv
        # The probe key is not a room yet: preflight must pass on the application 404 ...
        assert "room-e2e-1" not in preflight[1][1], preflight[1]
        # ... and after booking, the real audience room is checked and the Q&A snapshot reads it.
        later = [path for _m, path, _a in srv.requests[3:]]
        assert f"/artacast/live/room?key={ROOM_KEY}" in later, later
        assert sum(1 for x in later if x == f"/artacast/live/feed?key={ROOM_KEY}") >= 2, later

        # Secret hygiene: token and relay secret must never appear in stdout/stderr
        assert "aq-secret-token-sentinel" not in (res.stdout + res.stderr)
        assert "r" * 40 not in (res.stdout + res.stderr)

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
    # Exit 2: missing relay secret, and a manual stream id or key is refused
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        env.pop("CAST_LIVE_RELAY_SECRET", None)
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 2, f"expected exit 2 for missing env, got {res.returncode}: {res.stderr}"

    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        env["YOUTUBE_STREAM_ID"] = "mock-stream-id-123"
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 2, f"expected exit 2 when YOUTUBE_STREAM_ID is set, got {res.returncode}: {res.stderr}"

    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        env["YOUTUBE_STREAM_KEY"] = "manual-key"
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 2, f"expected exit 2 when YOUTUBE_STREAM_KEY is set, got {res.returncode}: {res.stderr}"
        assert "manual-key" not in (res.stdout + res.stderr)

    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        env["YT_STREAM_KEY"] = "static-key"
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 2, f"expected exit 2 when YT_STREAM_KEY is set, got {res.returncode}: {res.stderr}"
        assert "static-key" not in (res.stdout + res.stderr)
        assert srv.requests == [], "nothing may be booked with a static stream key set"

    # Exit 3: ArtaCast live feed preflight 404
    with tempfile.TemporaryDirectory() as td, _MockCastServer(fail_feed_404=True) as srv:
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

    # Exit 4: old broadcast JSON has no request id or room key
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        prov = _write_script(
            tmp / "prov_old.py",
            '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"broadcast_id":"vid123","live_chat_id":"chat123"}))\n',
        )
        env["E2E_PROVISION_SCRIPT"] = str(prov)
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 4, f"expected exit 4 for JSON without a room key, got {res.returncode}: {res.stderr}"

    # Exit 5: post-run media_checks.py failure (e.g. Check 9 tail-silence fail)
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        prov = _write_script(
            tmp / "prov.py",
            '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"request_id":42,"broadcast_id":"vid123","room_key":"room-e2e-1"}))\n',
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


def test_room_key_required_and_reachable() -> None:
    """Provisioning must return the episode's audience room key, and that room must answer 200."""
    for prov_json, rooms in (
        ('{"request_id":42,"broadcast_id":"vid123"}', (ROOM_KEY,)),
        ('{"request_id":42,"broadcast_id":"vid123","room_key":"room-e2e-1"}', ()),
    ):
        with tempfile.TemporaryDirectory() as td, _MockCastServer(rooms=rooms) as srv:
            tmp = Path(td)
            env = _base_env(tmp, srv.port)
            prov = _write_script(tmp / "prov.py", "#!/usr/bin/env python3\nprint(" + repr(prov_json) + ")\n")
            harness = _write_script(tmp / "harness.py", "#!/usr/bin/env python3\nraise SystemExit(0)\n")
            env["E2E_PROVISION_SCRIPT"] = str(prov)
            env["E2E_HARNESS_SCRIPT"] = str(harness)
            res = subprocess.run(["bash", str(RUNNER), "--max-attempts", "1"], env=env, capture_output=True, text=True)
            assert res.returncode == 4, f"expected exit 4, got {res.returncode}: {res.stderr}"
            assert not any(path.startswith("/harness") for _m, path, _a in srv.requests)
            assert "aq-secret-token-sentinel" not in (res.stdout + res.stderr)


def test_ingest_url_file_is_0600() -> None:
    import importlib.util, stat
    spec = importlib.util.spec_from_file_location("provision_broadcast", RUNNER.parent / "provision_broadcast.py")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)  # type: ignore[union-attr]
    old = os.umask(0)
    try:
        with tempfile.TemporaryDirectory() as td:
            f = Path(td) / "rtmps-url"
            mod.write_secret_file(str(f), "rtmps://a.rtmps.youtube.com/live2/k")
            assert stat.S_IMODE(f.stat().st_mode) == 0o600, oct(f.stat().st_mode)
            f.chmod(0o644)
            mod.write_secret_file(str(f), "rtmps://a.rtmps.youtube.com/live2/k2")
            assert stat.S_IMODE(f.stat().st_mode) == 0o600, "an existing file is tightened to 0600"
    finally:
        os.umask(old)


def test_one_attempt_and_finalizer_on_every_exit_path() -> None:
    """--loop is refused; after booking, the finalizer runs on success, failure and provision errors."""
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        env = _base_env(Path(td), srv.port)
        for args in (["--loop"], ["--max-attempts", "3"]):
            res = subprocess.run(["bash", str(RUNNER), *args], env=env, capture_output=True, text=True)
            assert res.returncode == 2, (args, res.returncode, res.stderr)
        assert srv.requests == [], "a refused run must not touch WordPress"

    book = (
        "#!/usr/bin/env python3\nimport json, os, sys\n"
        "open(os.environ['ARTACAST_EPISODE_FILE'],'w').write(json.dumps({'request_id':42,'broadcast_id':'vid123'}))\n"
        "if os.path.exists(__file__ + '.fail'): sys.exit(1)\n"
        "print(json.dumps({'request_id':42,'broadcast_id':'vid123','room_key':'room-e2e-1'}))\n"
    )
    for case, harness_rc, prov_fail, want in (("pass", 0, "", 0), ("harness-fail", 1, "", 5), ("provision-fail", 0, "1", 4)):
        with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
            tmp = Path(td)
            env = _base_env(tmp, srv.port)
            marker = tmp / "finalized.json"
            env["E2E_PROVISION_SCRIPT"] = str(_write_script(tmp / "prov.py", book))
            if prov_fail:
                (tmp / "prov.py.fail").write_text("1")
            env["E2E_HARNESS_SCRIPT"] = str(_write_script(tmp / "harness.py", f"#!/usr/bin/env python3\nraise SystemExit({harness_rc})\n"))
            env["E2E_MEDIA_CHECKS_SCRIPT"] = str(_write_script(tmp / "media.py", "#!/usr/bin/env python3\nprint('{}')\n"))
            env["E2E_SUMMARIZE_SCRIPT"] = str(_write_script(tmp / "sum.py", "#!/usr/bin/env python3\nraise SystemExit(0)\n"))
            env["E2E_FINALIZE_SCRIPT"] = str(_write_script(
                tmp / "fin.py",
                "#!/usr/bin/env python3\nimport os, shutil, json\n"
                f"shutil.copy(os.environ['ARTACAST_EPISODE_FILE'], {str(marker)!r})\n"
                "print(json.dumps({'finalized': True, 'delete_video_id': 'vid123'}))\n",
            ))
            res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
            assert res.returncode == want, (case, res.returncode, res.stderr)
            assert marker.is_file(), f"{case}: finalizer did not run"
            assert json.loads(marker.read_text())["request_id"] == 42
            assert "delete_video_id" in res.stderr, case


def test_slot_and_live_window_rules() -> None:
    import importlib.util
    spec = importlib.util.spec_from_file_location("provision_broadcast", RUNNER.parent / "provision_broadcast.py")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)  # type: ignore[union-attr]
    now = 1_800_000_000
    assert mod.pick_slot([now + 600, now + 3600, now + 7200], now, 2400) == now + 3600
    assert mod.pick_slot([str(now + 7200), now + 3600], now, 2400) == now + 3600
    for bad in ([], [now + 60]):
        try:
            mod.pick_slot(bad, now, 2400)
        except RuntimeError:
            pass
        else:
            raise AssertionError("pick_slot must refuse when the grid has nothing far enough ahead")
    start, end = now + 3600, now + 7200
    assert mod.live_start_wait(now, start, end, 3600) == 1800
    assert mod.live_start_wait(start - 1800, start, end, 0) == 0
    assert mod.live_start_wait(end + 3 * 3600, start, end, 0) == 0
    for args in ((end + 3 * 3600 + 1, start, end, 0), (now, start, end, 1799)):
        try:
            mod.live_start_wait(*args)
        except RuntimeError:
            pass
        else:
            raise AssertionError(f"live_start_wait must refuse {args}")


def test_per_process_env_allowlist() -> None:
    """Env files are not exported wholesale: provisioning never sees AI keys; the harness never sees
    the WordPress cookies or the relay secret."""
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        ai = tmp / "ai.env"
        ai.write_text("GEMINI_API_KEY=gem-sentinel\nUNLISTED_EXTRA=extra-sentinel\n")
        env["AI_ENV_FILE"] = str(ai)
        dump = "#!/usr/bin/env python3\nimport json, os, sys\nopen(sys.argv[0] + '.env.json','w').write(json.dumps(sorted(os.environ)))\n"
        prov = _write_script(tmp / "prov.py", dump + "print(json.dumps({'request_id':42,'broadcast_id':'vid123','room_key':'room-e2e-1'}))\n")
        harness = _write_script(tmp / "harness.py", dump)
        env["E2E_PROVISION_SCRIPT"] = str(prov)
        env["E2E_HARNESS_SCRIPT"] = str(harness)
        env["E2E_MEDIA_CHECKS_SCRIPT"] = str(_write_script(tmp / "media.py", "#!/usr/bin/env python3\nprint('{}')\n"))
        env["E2E_SUMMARIZE_SCRIPT"] = str(_write_script(tmp / "sum.py", "#!/usr/bin/env python3\nraise SystemExit(0)\n"))
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode == 0, res.stderr
        pe = set(json.loads((tmp / "prov.py.env.json").read_text()))
        he = set(json.loads((tmp / "harness.py.env.json").read_text()))
        assert {"AQ_GUEST_COOKIE", "AQ_HOST_NONCE", "CAST_LIVE_RELAY_SECRET", "ARTACAST_RTMPS_URL_FILE"} <= pe, pe
        assert not ({"GEMINI_API_KEY", "UNLISTED_EXTRA", "ARTAQUEST_API_TOKEN"} & pe), pe
        assert "GEMINI_API_KEY" in he and "ROOM_ID" in he, he
        assert not ({"AQ_GUEST_COOKIE", "AQ_GUEST_NONCE", "AQ_HOST_COOKIE", "AQ_HOST_NONCE", "CAST_LIVE_RELAY_SECRET", "ARTACAST_RTMPS_URL_FILE", "UNLISTED_EXTRA"} & he), he


def test_trap_cleans_subprocesses_and_preserves_artifacts_on_sigterm() -> None:
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        aux_pid_file = tmp / "aux.pid"
        harness_pid_file = tmp / "harness.pid"

        prov = _write_script(
            tmp / "prov.py",
            '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"request_id":99,"broadcast_id":"vid999","room_key":"room-e2e-1"}))\n',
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


def test_extra_args_empty_and_nonempty_and_no_false_green_early_abort() -> None:
    """Empty EXTRA_ARGS must not crash Bash 3.2 `set -u`, extra args must forward cleanly,
    and an early abort before harness completion must never exit 0."""
    runner_text = RUNNER.read_text(encoding="utf-8")
    assert '${EXTRA_ARGS[@]+"${EXTRA_ARGS[@]}"}' in runner_text
    assert '    "${EXTRA_ARGS[@]}"' not in runner_text
    assert "HARNESS_COMPLETED=0" in runner_text and "HARNESS_COMPLETED=1" in runner_text

    # Empty EXTRA_ARGS (no CLI args) and non-empty EXTRA_ARGS both execute harness cleanly.
    for cli_args, expected_tail in (([], []), (["--custom-flag", "value with space"], ["--custom-flag", "value with space"])):
        with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
            tmp = Path(td)
            env = _base_env(tmp, srv.port)
            argv_out = tmp / "harness-argv.json"
            prov = _write_script(
                tmp / "prov.py",
                '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"request_id":42,"broadcast_id":"vid123","room_key":"room-e2e-1"}))\n',
            )
            harness = _write_script(
                tmp / "harness.py",
                (
                    "#!/usr/bin/env python3\nimport json, sys\nfrom pathlib import Path\n"
                    f"Path({str(argv_out)!r}).write_text(json.dumps(sys.argv[1:]))\n"
                ),
            )
            env["E2E_PROVISION_SCRIPT"] = str(prov)
            env["E2E_HARNESS_SCRIPT"] = str(harness)
            env["E2E_MEDIA_CHECKS_SCRIPT"] = str(_write_script(tmp / "media.py", "#!/usr/bin/env python3\nprint('{}')\n"))
            env["E2E_SUMMARIZE_SCRIPT"] = str(_write_script(tmp / "sum.py", "#!/usr/bin/env python3\nraise SystemExit(0)\n"))

            res = subprocess.run(["bash", str(RUNNER), *cli_args], env=env, capture_output=True, text=True)
            assert res.returncode == 0, f"cli_args={cli_args}: expected rc=0, got {res.returncode}: {res.stderr}"
            got_argv = json.loads(argv_out.read_text(encoding="utf-8"))
            assert got_argv[4:] == expected_tail, f"expected forwarded args {expected_tail}, got {got_argv}"

    # Early abort before harness completion (e.g. set -e on systemctl) must exit non-zero.
    with tempfile.TemporaryDirectory() as td, _MockCastServer() as srv:
        tmp = Path(td)
        env = _base_env(tmp, srv.port)
        fake_bin = tmp / "bin"
        fake_bin.mkdir()
        _write_script(fake_bin / "systemctl", "#!/usr/bin/env bash\nexit 3\n")
        harness_ran = tmp / "harness-ran"
        env["PATH"] = f"{fake_bin}:{env['PATH']}"
        env["E2E_SKIP_SYSTEMCTL"] = "0"
        env["E2E_HARNESS_SCRIPT"] = str(_write_script(
            tmp / "harness.py",
            f"#!/usr/bin/env python3\nfrom pathlib import Path\nPath({str(harness_ran)!r}).write_text('1')\n",
        ))
        res = subprocess.run(["bash", str(RUNNER)], env=env, capture_output=True, text=True)
        assert res.returncode != 0, f"early abort must never exit 0: {res.stdout}\n{res.stderr}"
        assert not harness_ran.exists(), "harness must not run after early abort"

    # Simulate Bash 3.2 `set -u` entering cleanup() with $? == 0 while HARNESS_COMPLETED=0.
    trap_check = subprocess.run(
        [
            "bash",
            "-euo",
            "pipefail",
            "-c",
            (
                "CLEANUP_DONE=0; HARNESS_COMPLETED=0; HARNESS_RC=1; RUN_PASSED=0; "
                "cleanup() { local exit_code=$?; [[ \"$CLEANUP_DONE\" -eq 1 ]] && return; CLEANUP_DONE=1; "
                "if [[ \"$exit_code\" -eq 0 && ( \"$HARNESS_COMPLETED\" -ne 1 || \"$HARNESS_RC\" -ne 0 || \"$RUN_PASSED\" -ne 1 ) ]]; then exit_code=1; fi; "
                "exit \"$exit_code\"; }; "
                "trap cleanup EXIT; exit 0"
            ),
        ],
        capture_output=True,
        text=True,
    )
    assert trap_check.returncode == 1, f"cleanup guard must convert false-green 0 to 1, got {trap_check.returncode}"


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
                '#!/usr/bin/env python3\nimport json\nprint(json.dumps({"request_id":7,"broadcast_id":"vidReal123","room_key":"room-e2e-1"}))\n',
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
    test_room_key_required_and_reachable()
    test_ingest_url_file_is_0600()
    test_slot_and_live_window_rules()
    test_per_process_env_allowlist()
    test_one_attempt_and_finalizer_on_every_exit_path()
    test_distinct_failure_exit_codes()
    test_trap_cleans_subprocesses_and_preserves_artifacts_on_sigterm()
    test_extra_args_empty_and_nonempty_and_no_false_green_early_abort()
    test_e2e_runner_with_real_summarize_10_checks()
    print("artacast e2e harness tests ok")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
