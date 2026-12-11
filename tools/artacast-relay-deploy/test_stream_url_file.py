#!/usr/bin/env python3
"""Locks the RTMPS URL file mode and the redeploy/healthcheck reconciliation."""
from __future__ import annotations

import importlib.util
import os
import stat
import tempfile
import unittest
from pathlib import Path

DEPLOY_DIR = Path(__file__).resolve().parent
RUNNER_PATH = DEPLOY_DIR / "bin" / "artacast-stream-runner.py"


def _load_runner():
    spec = importlib.util.spec_from_file_location("artacast_stream_runner", RUNNER_PATH)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"cannot load {RUNNER_PATH}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class StreamUrlFileTests(unittest.TestCase):
    def test_url_file_is_atomic_and_mode_0600_even_with_permissive_umask(self) -> None:
        runner = _load_runner()
        url = "rtmps://a.rtmp.youtube.com/live2/dummy-ingest-token"
        old_umask = os.umask(0)
        try:
            with tempfile.TemporaryDirectory() as tmp:
                dest = Path(tmp) / "rtmps.url"
                dest.write_text("stale\n", encoding="utf-8")
                os.chmod(dest, 0o644)

                runner.write_url_file(dest, url)

                self.assertEqual(dest.read_text(encoding="utf-8"), url + "\n")
                self.assertEqual(stat.S_IMODE(dest.stat().st_mode), 0o600)
                self.assertFalse(dest.with_suffix(".url.tmp").exists())
                self.assertFalse(any(p.name.endswith(".tmp") for p in Path(tmp).iterdir()))
        finally:
            os.umask(old_umask)

    def test_non_rtmp_url_is_refused_and_writes_nothing(self) -> None:
        runner = _load_runner()
        with tempfile.TemporaryDirectory() as tmp:
            dest = Path(tmp) / "rtmps.url"
            with self.assertRaises(ValueError):
                runner.write_url_file(dest, "https://example.test/not-rtmp")
            self.assertFalse(dest.exists())

    def test_runtime_dir_is_0750_and_redeploy_has_no_grace_flag(self) -> None:
        service = (DEPLOY_DIR / "systemd" / "artacast-stream.service").read_text(encoding="utf-8")
        self.assertIn("RuntimeDirectoryMode=0750", service)
        self.assertNotIn("RuntimeDirectoryMode=0755", service)

        redeploy = (DEPLOY_DIR / "redeploy.sh").read_text(encoding="utf-8")
        self.assertIn("sleep 5", redeploy)
        self.assertIn('"${BIN_DIR}/healthcheck.sh" --post-deploy', redeploy)
        self.assertNotIn("--grace-seconds", redeploy)

        health = (DEPLOY_DIR / "bin" / "healthcheck.sh").read_text(encoding="utf-8")
        self.assertIn("MAX_WAIT_S=20", health)
        self.assertIn("--config -", health)
        self.assertNotIn('-H "x-goog-api-key:', health)

        pre_run = (DEPLOY_DIR / "pre_run_check.sh").read_text(encoding="utf-8")
        self.assertIn('|| "${YOUTUBE_ENV_FILE}" != "/etc/artacast/youtube.env"', pre_run)
        self.assertNotIn("vert{}", pre_run)

        runtime = (DEPLOY_DIR / "etc" / "runtime.env.example").read_text(encoding="utf-8")
        self.assertIn("ARTACAST_LIVE_MODEL=gemini-4-live", runtime)
        ai_keys = (DEPLOY_DIR / "etc" / "ai-keys.env.example").read_text(encoding="utf-8")
        self.assertNotIn("ARTACAST_LIVE_MODEL=gemini-4-live", ai_keys)
        bootstrap = (DEPLOY_DIR / "bootstrap.sh").read_text(encoding="utf-8")
        self.assertIn('ensure_env_key "${ENV_DIR}/runtime.env" "ARTACAST_LIVE_MODEL" "gemini-4-live"', bootstrap)
        self.assertNotIn('ensure_env_key "${ENV_DIR}/ai-keys.env" "ARTACAST_LIVE_MODEL"', bootstrap)


if __name__ == "__main__":
    unittest.main()
