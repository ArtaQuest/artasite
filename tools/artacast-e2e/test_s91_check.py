#!/usr/bin/env python3
"""Unit tests for tools/artacast-e2e/s91_check.py (offline, no network or secrets)."""
from __future__ import annotations

import importlib
import io
import json
import os
import shlex
import shutil
import sys
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import s91_check  # noqa: E402


def sample_state(
    *,
    yt_state: str = "ready",
    privacy: str = "unlisted",
    video_id: str = "ytVid123456",
    room_key: str = "roomkey99",
    badge_state: str = "ready",
    badge_label: str = "Relay ready ✓ — checked just now",
    start_ts: int = 1_800_003_600,
    end_ts: int = 1_800_007_200,
    connected: bool = True,
    relay_ready: bool = True,
) -> dict:
    return {
        "ok": True,
        "request_id": 42,
        "connected": connected,
        "relay_ready": relay_ready,
        "relay_check": {"state": badge_state, "label": badge_label, "at": start_ts - 1800},
        "live": {
            "key": room_key,
            "audience": f"/artacast/live/{room_key}/" if room_key else "",
            "state": yt_state,
            "privacy": privacy,
            "note": "Broadcast ready." if yt_state == "ready" else "",
            "video_id": video_id,
            "watch_url": f"https://www.youtube.com/watch?v={video_id}" if video_id else "",
        },
        "start_ts": start_ts,
        "end_ts": end_ts,
        "window": [start_ts - s91_check.EARLY_S, end_ts + s91_check.LATE_S],
    }


class TestEvaluateLiveState(unittest.TestCase):
    def test_ready_unlisted_passes(self) -> None:
        st = sample_state()
        res = s91_check.evaluate_live_state(
            st,
            expect_state="ready",
            require_relay_ready=True,
            check_window=True,
            now=st["start_ts"] - 1200,  # T-20m (inside T-30m window)
        )
        self.assertTrue(res["pass"], res)
        self.assertEqual(res["privacy"], "unlisted")
        self.assertEqual(res["broadcast_id"], "ytVid123456")
        self.assertEqual(res["window_status"], "open")

    def test_public_privacy_is_rejected(self) -> None:
        st = sample_state(privacy="public")
        res = s91_check.evaluate_live_state(st, expect_state="ready")
        self.assertFalse(res["pass"])
        self.assertTrue(any("unlisted" in f for f in res["failures"]))

    def test_missing_broadcast_id_is_rejected(self) -> None:
        st = sample_state(video_id="")
        res = s91_check.evaluate_live_state(st, expect_state="ready")
        self.assertFalse(res["pass"])
        self.assertTrue(any("broadcast_id" in f for f in res["failures"]))

    def test_wrong_yt_state_is_rejected(self) -> None:
        st = sample_state(yt_state="starting")
        res = s91_check.evaluate_live_state(st, expect_state="live")
        self.assertFalse(res["pass"])
        self.assertTrue(any("expected yt_state='live'" in f for f in res["failures"]))

    def test_relay_badge_not_ready_is_rejected_when_required(self) -> None:
        st = sample_state(badge_state="checking", badge_label="Relay starting — checks run before the show")
        res = s91_check.evaluate_live_state(st, expect_state="ready", require_relay_ready=True)
        self.assertFalse(res["pass"])
        self.assertTrue(any("relay badge not ready" in f for f in res["failures"]))

    def test_window_too_early_reports_seconds_until_open(self) -> None:
        st = sample_state()
        # T-50m: Go live opens at T-30m -> 20 min (1200s) left
        res = s91_check.evaluate_live_state(st, expect_state="ready", check_window=True, now=st["start_ts"] - 3000)
        self.assertFalse(res["pass"])
        self.assertEqual(res["window_status"], "too_early")
        self.assertEqual(res["seconds_until_open"], 1200)


class TestEvaluateVmGuard(unittest.TestCase):
    def test_safe_when_complete_zero_streams_and_no_upcoming_t35(self) -> None:
        now = 1_800_010_000
        st = sample_state(yt_state="complete", start_ts=now - 7200, end_ts=now - 3600)
        res = s91_check.evaluate_vm_guard(
            live_state=st,
            healthz={"streams": 0, "max": 1},
            next_start_ts=[now + 7200],  # T-120m (outside T-35m)
            now=now,
        )
        self.assertTrue(res["safe_to_deallocate"], res)
        self.assertIn("az vm deallocate", res["deallocate_command"])

    def test_refuses_when_episode_is_live(self) -> None:
        now = 1_800_004_000
        st = sample_state(yt_state="live", start_ts=now - 400, end_ts=now + 3200)
        res = s91_check.evaluate_vm_guard(live_state=st, healthz={"streams": 0, "max": 1}, now=now)
        self.assertFalse(res["safe_to_deallocate"])
        self.assertTrue(any("active" in r for r in res["reasons"]))

    def test_refuses_when_healthz_has_active_stream(self) -> None:
        now = 1_800_010_000
        res = s91_check.evaluate_vm_guard(healthz={"streams": 1, "max": 1}, now=now)
        self.assertFalse(res["safe_to_deallocate"])
        self.assertTrue(any("active stream" in r for r in res["reasons"]))

    def test_refuses_when_healthz_malformed(self) -> None:
        res = s91_check.evaluate_vm_guard(healthz={"ok": True}, now=1_800_010_000)
        self.assertFalse(res["safe_to_deallocate"])
        self.assertTrue(any("fail closed" in r for r in res["reasons"]))

    def test_refuses_within_t35_of_booked_episode(self) -> None:
        now = 1_800_000_000
        res = s91_check.evaluate_vm_guard(
            healthz={"streams": 0, "max": 1},
            next_start_ts=[now + 1800],  # T-30m (inside T-35m)
            now=now,
        )
        self.assertFalse(res["safe_to_deallocate"])
        self.assertTrue(any("T-35" in r for r in res["reasons"]))


class TestCliAndChecklist(unittest.TestCase):
    def test_cli_live_state_from_file_pass_and_fail(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            good_path = os.path.join(tmp, "good.json")
            bad_path = os.path.join(tmp, "bad.json")
            with open(good_path, "w", encoding="utf-8") as fh:
                json.dump(sample_state(yt_state="live"), fh)
            with open(bad_path, "w", encoding="utf-8") as fh:
                json.dump(sample_state(yt_state="live", privacy="public"), fh)

            buf = io.StringIO()
            with redirect_stdout(buf):
                rc = s91_check.main(["live-state", "--from-file", good_path, "--expect-state", "live"])
            self.assertEqual(rc, 0)
            out = json.loads(buf.getvalue())
            self.assertTrue(out["pass"])

            buf2 = io.StringIO()
            with redirect_stdout(buf2):
                rc2 = s91_check.main(["live-state", "--from-file", bad_path, "--expect-state", "live"])
            self.assertEqual(rc2, 1)

    def test_cli_vm_guard_from_files(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            st_path = os.path.join(tmp, "st.json")
            hz_path = os.path.join(tmp, "hz.json")
            with open(st_path, "w", encoding="utf-8") as fh:
                json.dump(sample_state(yt_state="complete", start_ts=1_799_990_000, end_ts=1_799_993_600), fh)
            with open(hz_path, "w", encoding="utf-8") as fh:
                json.dump({"streams": 0, "max": 1}, fh)

            buf = io.StringIO()
            with redirect_stdout(buf):
                rc = s91_check.main([
                    "vm-guard",
                    "--state-file", st_path,
                    "--healthz-file", hz_path,
                    "--now", "1800000000",
                ])
            self.assertEqual(rc, 0)
            self.assertTrue(json.loads(buf.getvalue())["safe_to_deallocate"])

    def test_cli_cleanup_checklist_json_and_text(self) -> None:
        buf = io.StringIO()
        with redirect_stdout(buf):
            rc = s91_check.main([
                "cleanup-checklist",
                "--request-id", "42",
                "--broadcast-id", "ytVid123456",
                "--format", "json",
            ])
        self.assertEqual(rc, 0)
        out = json.loads(buf.getvalue())
        self.assertEqual(out["request_id"], 42)
        self.assertEqual(out["broadcast_id"], "ytVid123456")
        self.assertIn("studio.youtube.com/video/ytVid123456/edit", out["studio_url"])
        self.assertEqual(len(out["steps"]), 6)
        self.assertEqual([s["step"] for s in out["steps"]], [1, 2, 3, 4, 5, 6])
        self.assertIn("End live", out["steps"][0]["action"])
        self.assertIn("withdraw", out["steps"][1]["action"].lower())
        self.assertIn("--next-start-ts", out["steps"][2]["action"])
        self.assertIn("vm-guard", out["steps"][3]["verify"])
        self.assertIn("--no-episode-state", out["steps"][3]["verify"])
        self.assertIn("--check-healthz", out["steps"][3]["verify"])
        self.assertIn("az vm deallocate", out["steps"][4]["command"])
        self.assertIn("Stop relay", out["steps"][4]["action"])
        self.assertIn("YouTube Studio", out["steps"][5]["action"])

        buf_txt = io.StringIO()
        with redirect_stdout(buf_txt):
            rc_txt = s91_check.main([
                "cleanup-checklist",
                "--request-id", "42",
                "--broadcast-id", "ytVid123456",
                "--format", "text",
            ])
        self.assertEqual(rc_txt, 0)
        self.assertIn("az vm deallocate -g rg-artacast-relay -n artacast-relay", buf_txt.getvalue())

    def test_missing_env_returns_exit_2_without_leaking_secrets(self) -> None:
        old_cookie = os.environ.pop("AQ_HOST_COOKIE", None)
        old_nonce = os.environ.pop("AQ_HOST_NONCE", None)
        try:
            err = io.StringIO()
            with redirect_stderr(err):
                rc = s91_check.main(["live-state", "--request-id", "42"])
            self.assertEqual(rc, 2)
            self.assertIn("AQ_HOST_COOKIE", err.getvalue())
        finally:
            if old_cookie is not None:
                os.environ["AQ_HOST_COOKIE"] = old_cookie
            if old_nonce is not None:
                os.environ["AQ_HOST_NONCE"] = old_nonce


class TestAzBinConstant(unittest.TestCase):
    def test_default_and_env_override(self) -> None:
        try:
            with mock.patch.dict(os.environ, {}, clear=False), mock.patch.object(shutil, "which", return_value="/usr/local/bin/az"):
                os.environ.pop("AZ_BIN", None)
                importlib.reload(s91_check)
                self.assertEqual(s91_check.AZ_BIN, "/usr/local/bin/az")

            with mock.patch.dict(os.environ, {}, clear=False), mock.patch.object(shutil, "which", return_value=None):
                os.environ.pop("AZ_BIN", None)
                importlib.reload(s91_check)
                self.assertEqual(s91_check.AZ_BIN, "az")

            with mock.patch.dict(os.environ, {"AZ_BIN": "   "}, clear=False), mock.patch.object(shutil, "which", return_value="/usr/bin/az"):
                importlib.reload(s91_check)
                self.assertEqual(s91_check.AZ_BIN, "/usr/bin/az")

            with mock.patch.dict(os.environ, {"AZ_BIN": "   "}, clear=False), mock.patch.object(shutil, "which", return_value=None):
                importlib.reload(s91_check)
                self.assertEqual(s91_check.AZ_BIN, "az")

            with mock.patch.dict(os.environ, {"AZ_BIN": "/opt/custom/bin/az"}, clear=False), mock.patch.object(shutil, "which", return_value="/usr/bin/az"):
                importlib.reload(s91_check)
                self.assertEqual(s91_check.AZ_BIN, "/opt/custom/bin/az")
        finally:
            importlib.reload(s91_check)

    def test_printed_commands_use_az_bin_constant(self) -> None:
        for az_path in (s91_check.DEFAULT_AZ_BIN, "/opt/custom/bin/az"):
            with mock.patch.object(s91_check, "AZ_BIN", az_path):
                guard = s91_check.evaluate_vm_guard(
                    healthz={"streams": 0, "max": 1},
                    now=1_800_010_000,
                )
                self.assertTrue(guard["deallocate_command"].startswith(f"{az_path} vm deallocate "))
                self.assertTrue(guard["verify_command"].startswith(f"{az_path} vm get-instance-view "))

                cl = s91_check.build_cleanup_checklist(42, "ytVid123456")
                step5 = cl["steps"][4]
                self.assertTrue(step5["command"].startswith(f"{az_path} vm deallocate "))
                self.assertTrue(step5["verify"].startswith(f"{az_path} vm get-instance-view "))

                buf_txt = io.StringIO()
                with redirect_stdout(buf_txt):
                    rc = s91_check.main([
                        "cleanup-checklist",
                        "--request-id", "42",
                        "--broadcast-id", "ytVid123456",
                        "--format", "text",
                    ])
                self.assertEqual(rc, 0)
                rendered = buf_txt.getvalue()
                self.assertIn(f"Run:    {az_path} vm deallocate ", rendered)
                self.assertIn(f"Verify: {az_path} vm get-instance-view ", rendered)

    def test_printed_commands_quote_az_bin_with_spaces(self) -> None:
        az_path = "/opt/my tools/bin/az"
        quoted = shlex.quote(az_path)
        self.assertEqual(quoted, "'/opt/my tools/bin/az'")
        with mock.patch.object(s91_check, "AZ_BIN", az_path):
            guard = s91_check.evaluate_vm_guard(
                healthz={"streams": 0, "max": 1},
                now=1_800_010_000,
            )
            self.assertTrue(guard["deallocate_command"].startswith(f"{quoted} vm deallocate "))
            self.assertTrue(guard["verify_command"].startswith(f"{quoted} vm get-instance-view "))

            cl = s91_check.build_cleanup_checklist(42, "ytVid123456")
            step5 = cl["steps"][4]
            self.assertTrue(step5["command"].startswith(f"{quoted} vm deallocate "))
            self.assertTrue(step5["verify"].startswith(f"{quoted} vm get-instance-view "))

            buf_txt = io.StringIO()
            with redirect_stdout(buf_txt):
                rc = s91_check.main([
                    "cleanup-checklist",
                    "--request-id", "42",
                    "--broadcast-id", "ytVid123456",
                    "--format", "text",
                ])
            self.assertEqual(rc, 0)
            rendered = buf_txt.getvalue()
            self.assertIn(f"Run:    {quoted} vm deallocate ", rendered)
            self.assertIn(f"Verify: {quoted} vm get-instance-view ", rendered)


if __name__ == "__main__":
    unittest.main()
