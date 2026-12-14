#!/usr/bin/env python3
"""Regression tests for PR #163 review fixes (fail-closed vm-guard, HTTPS-only, cleanup order)."""
from __future__ import annotations

import contextlib
import io
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent))
import s91_check  # noqa: E402


class TestVmGuardFailClosed(unittest.TestCase):
    def setUp(self) -> None:
        self.now = 1_800_000_000
        self.valid_complete_state = {
            "ok": True,
            "connected": True,
            "relay_ready": True,
            "request_id": 101,
            "start_ts": self.now - 3600,
            "end_ts": self.now - 1800,
            "live": {
                "state": "complete",
                "privacy": "unlisted",
                "video_id": "FAKE_VID_101",
                "key": "FAKE_KEY_101",
            },
        }

    def test_healthz_none_fails_closed(self) -> None:
        res = s91_check.evaluate_vm_guard(
            live_state=self.valid_complete_state,
            healthz=None,
            now=self.now,
        )
        self.assertFalse(res["safe_to_deallocate"])
        self.assertTrue(any("healthz" in r for r in res["reasons"]))

    def test_healthz_bool_streams_fails_closed(self) -> None:
        for bad in (False, True):
            res = s91_check.evaluate_vm_guard(
                live_state=self.valid_complete_state,
                healthz={"streams": bad},
                now=self.now,
            )
            self.assertFalse(res["safe_to_deallocate"], f"streams={bad!r} must fail closed")

    def test_healthz_negative_streams_fails_closed(self) -> None:
        res = s91_check.evaluate_vm_guard(
            live_state=self.valid_complete_state,
            healthz={"streams": -1},
            now=self.now,
        )
        self.assertFalse(res["safe_to_deallocate"])

    def test_malformed_live_state_fails_closed(self) -> None:
        cases = [
            {"ok": False},
            {"ok": True, "live": "not-a-dict"},
            {"ok": True, "live": {"state": ""}},
            {"ok": True, "live": {}},
        ]
        for payload in cases:
            res = s91_check.evaluate_vm_guard(
                live_state=payload,
                healthz={"streams": 0},
                now=self.now,
            )
            self.assertFalse(res["safe_to_deallocate"], f"payload={payload!r} must fail closed")

    def test_next_start_ts_covers_long_episode_and_tail(self) -> None:
        # 75 min after start (past old 60 min assumption, inside TAIL_S) -> must block
        res_tail = s91_check.evaluate_vm_guard(
            live_state=self.valid_complete_state,
            healthz={"streams": 0},
            next_start_ts=[self.now - 4500],
            now=self.now,
        )
        self.assertFalse(res_tail["safe_to_deallocate"])

        # 2h + 29m after start -> still inside DEFAULT_EPISODE_S (2h) + TAIL_S (30m) -> must block
        res_long = s91_check.evaluate_vm_guard(
            live_state=self.valid_complete_state,
            healthz={"streams": 0},
            next_start_ts=[self.now - (2 * 3600 + 1740)],
            now=self.now,
        )
        self.assertFalse(res_long["safe_to_deallocate"])

        # Past DEFAULT_EPISODE_S + TAIL_S -> safe
        res_past = s91_check.evaluate_vm_guard(
            live_state=self.valid_complete_state,
            healthz={"streams": 0},
            next_start_ts=[self.now - (s91_check.DEFAULT_EPISODE_S + s91_check.RELAY_TAIL_S + 60)],
            now=self.now,
        )
        self.assertTrue(res_past["safe_to_deallocate"])

    def test_next_windows_covers_explicit_end_plus_tail(self) -> None:
        # 3-hour episode that ended 20 minutes ago (inside 30 min TAIL_S) -> must block
        start_ts = self.now - (3 * 3600 + 1200)
        end_ts = self.now - 1200
        res = s91_check.evaluate_vm_guard(
            live_state=self.valid_complete_state,
            healthz={"streams": 0},
            next_windows=[(start_ts, end_ts)],
            now=self.now,
        )
        self.assertFalse(res["safe_to_deallocate"])

        # Same 3-hour episode ended 35 minutes ago (past TAIL_S) -> safe
        res_after = s91_check.evaluate_vm_guard(
            live_state=self.valid_complete_state,
            healthz={"streams": 0},
            next_windows=[(start_ts - 900, end_ts - 900)],
            now=self.now,
        )
        self.assertTrue(res_after["safe_to_deallocate"])

    def test_cli_vm_guard_requires_state_and_healthz(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            hz_path = os.path.join(td, "healthz.json")
            st_path = os.path.join(td, "state.json")
            with open(hz_path, "w", encoding="utf-8") as fh:
                json.dump({"streams": 0, "max": 1}, fh)
            with open(st_path, "w", encoding="utf-8") as fh:
                json.dump(self.valid_complete_state, fh)

            # No flags at all -> exit 2 (never fails open)
            with contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(s91_check.main(["vm-guard"]), 2)

            # Missing --request-id / --state-file without --no-episode-state -> exit 2
            with contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(s91_check.main(["vm-guard", "--healthz-file", hz_path]), 2)

            # Missing --check-healthz / --healthz-file -> exit 2
            with contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(s91_check.main(["vm-guard", "--state-file", st_path]), 2)

            # Explicit --no-episode-state + valid --healthz-file -> exit 0
            out = io.StringIO()
            with contextlib.redirect_stdout(out):
                rc = s91_check.main(["vm-guard", "--no-episode-state", "--healthz-file", hz_path])
            self.assertEqual(rc, 0)
            self.assertTrue(json.loads(out.getvalue())["safe_to_deallocate"])

            # Unreadable --healthz-file -> clean exit 2 (no traceback)
            err = io.StringIO()
            with contextlib.redirect_stderr(err):
                rc = s91_check.main([
                    "vm-guard",
                    "--no-episode-state",
                    "--healthz-file",
                    os.path.join(td, "missing.json"),
                ])
            self.assertEqual(rc, 2)
            self.assertIn("error", json.loads(err.getvalue()))


class TestHttpsEnforcement(unittest.TestCase):
    def test_http_get_json_rejects_http_and_file_schemes(self) -> None:
        for bad_url in (
            "http://artaquest.com/wp-json/aq/v1/artacast/live/state?id=1",
            "file:///etc/passwd",
            "ftp://example.com/data.json",
            "https:///missing-host",
        ):
            with self.assertRaises(RuntimeError):
                s91_check.http_get_json(bad_url)

    def test_fetch_live_state_rejects_http_and_file_schemes(self) -> None:
        fake_env = {
            "AQ_HOST_COOKIE": "FAKE_COOKIE_VALUE",
            "AQ_HOST_NONCE": "FAKE_NONCE_VALUE",
        }
        with mock.patch.dict(os.environ, fake_env, clear=False):
            for bad_base in (
                "http://artaquest.com/wp-json/aq/v1",
                "file:///tmp/fake",
            ):
                with self.assertRaises(RuntimeError):
                    s91_check.fetch_live_state(42, bad_base)


class TestCleanupChecklistOrder(unittest.TestCase):
    def test_withdraw_and_hold_clear_precede_deallocate(self) -> None:
        cl = s91_check.build_cleanup_checklist(42, "FAKE/ID+1", "FAKE_ROOM")
        steps = cl["steps"]

        withdraw_idx = next(i for i, s in enumerate(steps) if "withdraw" in s["action"].lower())
        admin_idx = next(i for i, s in enumerate(steps) if "host/admin" in s["owner"].lower())
        guard_idx = next(i for i, s in enumerate(steps) if "vm-guard" in s.get("verify", ""))
        dealloc_idx = next(i for i, s in enumerate(steps) if "az vm deallocate" in s.get("command", ""))

        self.assertLess(withdraw_idx, guard_idx)
        self.assertLess(admin_idx, guard_idx)
        self.assertLess(guard_idx, dealloc_idx)
        self.assertIn("--next-start-ts", steps[guard_idx]["verify"])
        self.assertIn("Stop relay", steps[admin_idx]["action"])
        self.assertIn("FAKE%2FID%2B1", cl["studio_url"])


if __name__ == "__main__":
    unittest.main()
