#!/usr/bin/env python3
"""Unit tests for tools/artacast-relay-deploy/validate_deploy_env.py."""
from __future__ import annotations

import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

DEPLOY_DIR = Path(__file__).resolve().parent
VALIDATOR_PATH = DEPLOY_DIR / "validate_deploy_env.py"

DUMMY_GEMINI_KEY_1 = "AIzaDummySecretKey_0001_ABCDEF"
DUMMY_GEMINI_KEY_2 = "AIzaDummySecretKey_0002_ABCDEF"
DUMMY_GEMINI_KEY_3 = "AIzaDummySecretKey_0003_ABCDEF"
DUMMY_GEMINI_KEY_4 = "AIzaDummySecretKey_0004_ABCDEF"
DUMMY_GEMINI_KEY_5 = "AIzaDummySecretKey_0005_ABCDEF"
DUMMY_RELAY_TOKEN = "dummy_relay_bearer_token_998877"
DUMMY_CANER_TOKEN = "dummy_caner_token_1111"
DUMMY_DURU_TOKEN = "dummy_duru_token_2222"
DUMMY_MERT_TOKEN = "dummy_mert_token_3333"
DUMMY_YT_STREAM_ID = "yt-stream-test-12345"
PR142_UNITS = (
    "artacast-show.service",
    "artacast-stream.service",
    "artacast-scheduler.timer",
    "artacast-postprod@.service",
    "artacast-healthcheck.timer",
)

ALL_DUMMIES = (
    DUMMY_GEMINI_KEY_1,
    DUMMY_GEMINI_KEY_2,
    DUMMY_GEMINI_KEY_3,
    DUMMY_GEMINI_KEY_4,
    DUMMY_GEMINI_KEY_5,
    DUMMY_RELAY_TOKEN,
    DUMMY_CANER_TOKEN,
    DUMMY_DURU_TOKEN,
    DUMMY_MERT_TOKEN,
)


def _write_0600(path: Path, content: str) -> None:
    path.write_text(content, encoding="utf-8")
    os.chmod(path, 0o600)


def _write_pr142_units(systemd_dir: Path) -> None:
    for unit in PR142_UNITS:
        path = systemd_dir / unit
        if path.exists():
            continue
        section = "[Timer]\nOnCalendar=hourly\n" if unit.endswith(".timer") else "[Service]\nExecStart=/usr/bin/true\n"
        path.write_text(f"[Unit]\nDescription={unit}\n\n{section}", encoding="utf-8")


def _make_valid_fixture(root: Path, existing_env_ref: Path) -> tuple[Path, Path, Path]:
    keys_file = root / "ai-keys.env"
    relay_env = root / "relay.env"
    systemd_dir = root / "systemd"
    systemd_dir.mkdir(parents=True, exist_ok=True)

    _write_0600(
        keys_file,
        "\n".join([
            f"GEMINI_API_KEY_1={DUMMY_GEMINI_KEY_1}",
            f"GEMINI_API_KEY_2={DUMMY_GEMINI_KEY_2}",
            f"GEMINI_API_KEY_3={DUMMY_GEMINI_KEY_3}",
            f"GEMINI_API_KEY_4={DUMMY_GEMINI_KEY_4}",
            f"GEMINI_API_KEY_5={DUMMY_GEMINI_KEY_5}",
        ]) + "\n",
    )

    _write_0600(
        relay_env,
        "\n".join([
            "ARTACAST_LIVE_MODEL=gemini-4-live",
            f"YOUTUBE_STREAM_ID={DUMMY_YT_STREAM_ID}",
            f"ARTACAST_RELAY_TOKEN={DUMMY_RELAY_TOKEN}",
            f"ARTACAST_TOKEN_CANER={DUMMY_CANER_TOKEN}",
            f"ARTACAST_TOKEN_DURU={DUMMY_DURU_TOKEN}",
            f"ARTACAST_TOKEN_MERT={DUMMY_MERT_TOKEN}",
        ]) + "\n",
    )

    (systemd_dir / "artacast-show.service").write_text(
        "[Unit]\nDescription=Show\n\n[Service]\nExecStart=/usr/bin/true\n",
        encoding="utf-8",
    )
    (systemd_dir / "artacast-audience.service").write_text(
        "\n".join([
            "[Unit]",
            "Description=Audience",
            "BindsTo=artacast-show.service",
            "PartOf=artacast-show.service",
            "",
            "[Service]",
            f"EnvironmentFile={existing_env_ref}",
            "EnvironmentFile=-/nonexistent/optional-override.env",
            "ExecStart=/usr/bin/echo audience-runner",
        ]) + "\n",
        encoding="utf-8",
    )
    _write_pr142_units(systemd_dir)

    return relay_env, keys_file, systemd_dir


def _run_cli(*args: str) -> subprocess.CompletedProcess[str]:
    clean_env = {
        k: v for k, v in os.environ.items()
        if k not in {
            "ARTACAST_LIVE_MODEL",
            "GEMINI_LIVE_MODEL",
            "YOUTUBE_STREAM_ID",
            "ARTACAST_RELAY_TOKEN",
            "ARTACAST_TOKEN_CANER",
            "ARTACAST_TOKEN_DURU",
            "ARTACAST_TOKEN_MERT",
        }
    }
    return subprocess.run(
        [sys.executable, str(VALIDATOR_PATH), *args],
        capture_output=True,
        text=True,
        env=clean_env,
        check=False,
    )


def _assert_no_secrets_leaked(proc: subprocess.CompletedProcess[str]) -> None:
    combined = f"{proc.stdout}\n{proc.stderr}"
    for secret in ALL_DUMMIES:
        assert secret not in combined, f"Secret leaked in output: {secret}"


class ValidateDeployEnvTests(unittest.TestCase):
    def test_valid_config_passes_with_json_and_no_secret_leak(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            ref_env = root / "shared.env"
            _write_0600(ref_env, "SHARED_FLAG=1\n")
            relay_env, keys_file, systemd_dir = _make_valid_fixture(root, ref_env)

            proc = _run_cli(
                "--env-file", str(relay_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc)
            self.assertEqual(proc.returncode, 0, msg=proc.stderr)
            payload = json.loads(proc.stdout)
            self.assertTrue(payload["passed"])
            self.assertEqual(payload["status"], "PASS")
            self.assertEqual(payload["valid_gemini_keys"], 5)

    def test_0644_permission_failure(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            ref_env = root / "shared.env"
            _write_0600(ref_env, "SHARED_FLAG=1\n")
            relay_env, keys_file, systemd_dir = _make_valid_fixture(root, ref_env)
            os.chmod(keys_file, 0o644)

            proc = _run_cli(
                "--env-file", str(relay_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc)
            self.assertNotEqual(proc.returncode, 0)
            payload = json.loads(proc.stdout)
            self.assertFalse(payload["passed"])
            self.assertTrue(any("0o644" in e for e in payload["errors"]))

    def test_replace_me_placeholder_detected(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            ref_env = root / "shared.env"
            _write_0600(ref_env, "SHARED_FLAG=1\n")
            relay_env, keys_file, systemd_dir = _make_valid_fixture(root, ref_env)
            _write_0600(
                relay_env,
                "\n".join([
                    "ARTACAST_LIVE_MODEL=gemini-4-live",
                    f"YOUTUBE_STREAM_ID={DUMMY_YT_STREAM_ID}",
                    "ARTACAST_RELAY_TOKEN=REPLACE_ME",
                    f"ARTACAST_TOKEN_CANER={DUMMY_CANER_TOKEN}",
                    f"ARTACAST_TOKEN_DURU={DUMMY_DURU_TOKEN}",
                    f"ARTACAST_TOKEN_MERT={DUMMY_MERT_TOKEN}",
                ]) + "\n",
            )

            proc = _run_cli(
                "--env-file", str(relay_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc)
            self.assertNotEqual(proc.returncode, 0)
            payload = json.loads(proc.stdout)
            self.assertTrue(any("ARTACAST_RELAY_TOKEN" in e for e in payload["errors"]))

    def test_fewer_than_five_keys_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            ref_env = root / "shared.env"
            _write_0600(ref_env, "SHARED_FLAG=1\n")
            relay_env, keys_file, systemd_dir = _make_valid_fixture(root, ref_env)
            _write_0600(
                keys_file,
                "\n".join([
                    f"GEMINI_API_KEY_1={DUMMY_GEMINI_KEY_1}",
                    f"GEMINI_API_KEY_2={DUMMY_GEMINI_KEY_2}",
                    f"GEMINI_API_KEY_3={DUMMY_GEMINI_KEY_3}",
                ]) + "\n",
            )

            proc = _run_cli(
                "--env-file", str(relay_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc)
            self.assertNotEqual(proc.returncode, 0)
            payload = json.loads(proc.stdout)
            self.assertEqual(payload["valid_gemini_keys"], 3)
            self.assertTrue(any("insufficient_keys:3/5" in e for e in payload["errors"]))

    def test_missing_binds_to_in_audience_service_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            ref_env = root / "shared.env"
            _write_0600(ref_env, "SHARED_FLAG=1\n")
            relay_env, keys_file, systemd_dir = _make_valid_fixture(root, ref_env)
            (systemd_dir / "artacast-audience.service").write_text(
                "\n".join([
                    "[Unit]",
                    "Description=Audience",
                    "PartOf=artacast-show.service",
                    "",
                    "[Service]",
                    f"EnvironmentFile={ref_env}",
                    "ExecStart=/usr/bin/echo audience-runner",
                ]) + "\n",
                encoding="utf-8",
            )

            proc = _run_cli(
                "--env-file", str(relay_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc)
            self.assertNotEqual(proc.returncode, 0)
            payload = json.loads(proc.stdout)
            self.assertTrue(any("missing_BindsTo_artacast-show.service" in e for e in payload["errors"]))

    def test_missing_pr142_unit_empty_unit_and_optional_audience(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            ref_env = root / "shared.env"
            _write_0600(ref_env, "SHARED_FLAG=1\n")
            relay_env, keys_file, systemd_dir = _make_valid_fixture(root, ref_env)
            (systemd_dir / "artacast-healthcheck.timer").unlink()

            proc_missing = _run_cli(
                "--env-file", str(relay_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc_missing)
            self.assertNotEqual(proc_missing.returncode, 0)
            payload_missing = json.loads(proc_missing.stdout)
            self.assertFalse(payload_missing["passed"])
            self.assertTrue(any("systemd:artacast-healthcheck.timer:missing" in e for e in payload_missing["errors"]))

            (systemd_dir / "artacast-healthcheck.timer").write_text(
                "[Unit]\nDescription=Healthcheck\n\n[Timer]\nOnBootSec=30s\n",
                encoding="utf-8",
            )
            (systemd_dir / "artacast-audience.service").unlink()
            proc_without_aud = _run_cli(
                "--env-file", str(relay_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc_without_aud)
            self.assertEqual(proc_without_aud.returncode, 0, msg=proc_without_aud.stderr)
            payload_without_aud = json.loads(proc_without_aud.stdout)
            self.assertTrue(payload_without_aud["passed"], msg=payload_without_aud["errors"])

            (systemd_dir / "artacast-healthcheck.timer").write_text("", encoding="utf-8")
            proc_empty = _run_cli(
                "--env-file", str(relay_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc_empty)
            self.assertNotEqual(proc_empty.returncode, 0)
            payload_empty = json.loads(proc_empty.stdout)
            self.assertTrue(any("systemd:artacast-healthcheck.timer:empty" in e for e in payload_empty["errors"]))

    def test_extra_env_file_supplies_youtube_stream_id_and_0644_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            ref_env = root / "shared.env"
            _write_0600(ref_env, "SHARED_FLAG=1\n")
            relay_env, keys_file, systemd_dir = _make_valid_fixture(root, ref_env)
            _write_0600(
                relay_env,
                "\n".join([
                    "ARTACAST_LIVE_MODEL=gemini-4-live",
                    f"ARTACAST_RELAY_TOKEN={DUMMY_RELAY_TOKEN}",
                    f"ARTACAST_TOKEN_CANER={DUMMY_CANER_TOKEN}",
                    f"ARTACAST_TOKEN_DURU={DUMMY_DURU_TOKEN}",
                    f"ARTACAST_TOKEN_MERT={DUMMY_MERT_TOKEN}",
                ]) + "\n",
            )
            youtube_env = root / "youtube.env"
            _write_0600(youtube_env, f"YOUTUBE_STREAM_ID={DUMMY_YT_STREAM_ID}\n")

            proc_ok = _run_cli(
                "--env-file", str(relay_env),
                "--extra-env-file", str(youtube_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc_ok)
            self.assertEqual(proc_ok.returncode, 0, msg=proc_ok.stderr)
            self.assertTrue(json.loads(proc_ok.stdout)["passed"])

            os.chmod(youtube_env, 0o644)
            proc_perm = _run_cli(
                "--env-file", str(relay_env),
                "--extra-env-file", str(youtube_env),
                "--keys-file", str(keys_file),
                "--systemd-dir", str(systemd_dir),
                "--json",
            )
            _assert_no_secrets_leaked(proc_perm)
            self.assertNotEqual(proc_perm.returncode, 0)
            payload_perm = json.loads(proc_perm.stdout)
            self.assertFalse(payload_perm["passed"])
            self.assertTrue(any("youtube.env" in e and "0o644" in e for e in payload_perm["errors"]))


if __name__ == "__main__":
    unittest.main()
