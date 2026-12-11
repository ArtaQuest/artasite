#!/usr/bin/env python3
"""Offline unit tests for tools/artacast-relay-deploy/pre_run_check.sh."""
from __future__ import annotations

import os
import subprocess
import tempfile
import unittest
from pathlib import Path

DEPLOY_DIR = Path(__file__).resolve().parent
PRE_RUN_SCRIPT = DEPLOY_DIR / "pre_run_check.sh"

DUMMY_GEMINI_KEYS = (
    "AIzaDummyPreRunSecretKey_0001_XYZ",
    "AIzaDummyPreRunSecretKey_0002_XYZ",
    "AIzaDummyPreRunSecretKey_0003_XYZ",
    "AIzaDummyPreRunSecretKey_0004_XYZ",
    "AIzaDummyPreRunSecretKey_0005_XYZ",
)
DUMMY_RELAY_TOKEN = "dummy_prerun_relay_token_776655"
DUMMY_CANER_TOKEN = "dummy_prerun_caner_token_1111"
DUMMY_DURU_TOKEN = "dummy_prerun_duru_token_2222"
DUMMY_MERT_TOKEN = "dummy_prerun_mert_token_3333"
DUMMY_YT_STREAM_ID = "yt-prerun-stream-99999"
PR142_UNITS = (
    "artacast-show.service",
    "artacast-stream.service",
    "artacast-scheduler.timer",
    "artacast-postprod@.service",
    "artacast-healthcheck.timer",
)

ALL_SECRETS = (
    *DUMMY_GEMINI_KEYS,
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


def _make_stub_bin_dir(root: Path, *, omit: set[str] | None = None, systemctl_rc: int = 0) -> Path:
    omit = omit or set()
    bin_dir = root / "bin"
    bin_dir.mkdir(parents=True, exist_ok=True)
    for tool in ("ffmpeg", "ffprobe", "curl"):
        if tool in omit:
            continue
        stub = bin_dir / tool
        stub.write_text("#!/usr/bin/env bash\nexit 0\n", encoding="utf-8")
        stub.chmod(0o755)

    if "systemctl" not in omit:
        sc = bin_dir / "systemctl"
        sc.write_text(f"#!/usr/bin/env bash\nexit {systemctl_rc}\n", encoding="utf-8")
        sc.chmod(0o755)
    return bin_dir


def _make_valid_env_fixture(root: Path) -> tuple[Path, Path, Path, Path]:
    keys_file = root / "ai-keys.env"
    relay_env = root / "relay.env"
    systemd_dir = root / "systemd"
    rec_dir = root / "recordings"
    systemd_dir.mkdir(parents=True, exist_ok=True)
    rec_dir.mkdir(parents=True, exist_ok=True)

    _write_0600(
        keys_file,
        "\n".join(
            f"GEMINI_API_KEY_{idx}={key}"
            for idx, key in enumerate(DUMMY_GEMINI_KEYS, start=1)
        ) + "\n",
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
            "ExecStart=/usr/bin/echo audience-runner",
        ]) + "\n",
        encoding="utf-8",
    )
    _write_pr142_units(systemd_dir)

    return relay_env, keys_file, systemd_dir, rec_dir


def _run_pre_run(
    env_overrides: dict[str, str],
    bin_dir: Path,
    *,
    strict_path: bool = False,
) -> subprocess.CompletedProcess[str]:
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
            "RELAY_ENV_FILE",
            "RUNTIME_ENV_FILE",
            "YOUTUBE_ENV_FILE",
            "E2E_ENV_FILE",
            "GEMINI_KEYS_FILE",
            "AI_ENV_FILE",
            "SYSTEMD_DIR",
            "RECORDING_DIR",
            "MIN_FREE_MB",
            "PRE_RUN_SKIP_PERM_CHECK",
            "PRE_RUN_SKIP_SYSTEMCTL",
        }
    }
    if strict_path:
        clean_env["PATH"] = str(bin_dir)
    else:
        clean_env["PATH"] = f"{bin_dir}:{clean_env.get('PATH', '/usr/bin:/bin')}"
    env_overrides = dict(env_overrides)
    env_overrides.setdefault("E2E_ENV_FILE", str(bin_dir / "missing-e2e.env"))
    clean_env.update(env_overrides)
    # Absolute path so a strict PATH that hides ffmpeg still can launch the script.
    bash = "/bin/bash" if os.path.isfile("/bin/bash") else "/usr/bin/bash"
    return subprocess.run(
        [bash, str(PRE_RUN_SCRIPT)],
        capture_output=True,
        text=True,
        env=clean_env,
        check=False,
    )


def _assert_no_secrets_leaked(proc: subprocess.CompletedProcess[str]) -> None:
    combined = f"{proc.stdout}\n{proc.stderr}"
    for secret in ALL_SECRETS:
        assert secret not in combined, f"Secret leaked in output: {secret}"


class PreRunCheckTests(unittest.TestCase):
    def test_happy_path_passes_and_never_leaks_secrets(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            bin_dir = _make_stub_bin_dir(root, systemctl_rc=0)
            relay_env, keys_file, systemd_dir, rec_dir = _make_valid_env_fixture(root)

            proc = _run_pre_run(
                {
                    "RELAY_ENV_FILE": str(relay_env),
                    "GEMINI_KEYS_FILE": str(keys_file),
                    "SYSTEMD_DIR": str(systemd_dir),
                    "RECORDING_DIR": str(rec_dir),
                    "MIN_FREE_MB": "1",
                    "PRE_RUN_SKIP_SYSTEMCTL": "0",
                },
                bin_dir,
            )
            _assert_no_secrets_leaked(proc)
            self.assertEqual(proc.returncode, 0, msg=proc.stderr)
            self.assertIn("PASS [pre_run_check]", proc.stdout)

    def test_missing_required_binary_exits_nonzero_with_fail_binaries_and_no_secrets(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            bin_dir = _make_stub_bin_dir(root, omit={"ffmpeg"}, systemctl_rc=0)
            # Provide python3 in stub bin_dir so strict_path isolates missing ffmpeg cleanly
            py_stub = bin_dir / "python3"
            py_stub.write_text(f"#!/usr/bin/env bash\nexec {os.sys.executable} \"$@\"\n", encoding="utf-8")
            py_stub.chmod(0o755)

            relay_env, keys_file, systemd_dir, rec_dir = _make_valid_env_fixture(root)

            proc = _run_pre_run(
                {
                    "RELAY_ENV_FILE": str(relay_env),
                    "GEMINI_KEYS_FILE": str(keys_file),
                    "SYSTEMD_DIR": str(systemd_dir),
                    "RECORDING_DIR": str(rec_dir),
                    "MIN_FREE_MB": "1",
                    "PRE_RUN_SKIP_SYSTEMCTL": "1",
                },
                bin_dir,
                strict_path=True,
            )
            _assert_no_secrets_leaked(proc)
            self.assertNotEqual(proc.returncode, 0)
            self.assertIn("FAIL [binaries]", proc.stderr)
            self.assertIn("ffmpeg", proc.stderr)

    def test_failing_validate_deploy_env_exits_nonzero_without_leaking_secrets(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            bin_dir = _make_stub_bin_dir(root)
            relay_env, keys_file, systemd_dir, rec_dir = _make_valid_env_fixture(root)

            # Corrupt relay_env with a REPLACE_ME token while keeping real secrets present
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

            proc = _run_pre_run(
                {
                    "RELAY_ENV_FILE": str(relay_env),
                    "GEMINI_KEYS_FILE": str(keys_file),
                    "SYSTEMD_DIR": str(systemd_dir),
                    "RECORDING_DIR": str(rec_dir),
                    "MIN_FREE_MB": "1",
                    "PRE_RUN_SKIP_SYSTEMCTL": "1",
                },
                bin_dir,
            )
            _assert_no_secrets_leaked(proc)
            self.assertNotEqual(proc.returncode, 0)
            self.assertIn("FAIL [deploy_env]", proc.stderr)
            self.assertIn("ARTACAST_RELAY_TOKEN", proc.stderr)

    def test_low_disk_space_failure(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            bin_dir = _make_stub_bin_dir(root)
            relay_env, keys_file, systemd_dir, rec_dir = _make_valid_env_fixture(root)

            # Require an impossibly large free disk threshold (100 PB in MB)
            proc = _run_pre_run(
                {
                    "RELAY_ENV_FILE": str(relay_env),
                    "GEMINI_KEYS_FILE": str(keys_file),
                    "SYSTEMD_DIR": str(systemd_dir),
                    "RECORDING_DIR": str(rec_dir / "nonexistent-subdir"),
                    "MIN_FREE_MB": "100000000000",
                    "PRE_RUN_SKIP_SYSTEMCTL": "1",
                },
                bin_dir,
            )
            _assert_no_secrets_leaked(proc)
            self.assertNotEqual(proc.returncode, 0)
            self.assertIn("FAIL [disk_space]", proc.stderr)

    def test_skip_perm_check_forwarded_and_inactive_service_caught(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            bin_dir = _make_stub_bin_dir(root, systemctl_rc=3)
            relay_env, keys_file, systemd_dir, rec_dir = _make_valid_env_fixture(root)
            os.chmod(keys_file, 0o644)

            # Fails without PRE_RUN_SKIP_PERM_CHECK=1
            proc_perm = _run_pre_run(
                {
                    "RELAY_ENV_FILE": str(relay_env),
                    "GEMINI_KEYS_FILE": str(keys_file),
                    "SYSTEMD_DIR": str(systemd_dir),
                    "RECORDING_DIR": str(rec_dir),
                    "MIN_FREE_MB": "1",
                    "PRE_RUN_SKIP_SYSTEMCTL": "1",
                },
                bin_dir,
            )
            _assert_no_secrets_leaked(proc_perm)
            self.assertNotEqual(proc_perm.returncode, 0)
            self.assertIn("FAIL [deploy_env]", proc_perm.stderr)

            # With PRE_RUN_SKIP_PERM_CHECK=1, reaches systemctl check and fails on inactive service
            proc_svc = _run_pre_run(
                {
                    "RELAY_ENV_FILE": str(relay_env),
                    "GEMINI_KEYS_FILE": str(keys_file),
                    "SYSTEMD_DIR": str(systemd_dir),
                    "RECORDING_DIR": str(rec_dir),
                    "MIN_FREE_MB": "1",
                    "PRE_RUN_SKIP_PERM_CHECK": "1",
                    "PRE_RUN_SKIP_SYSTEMCTL": "0",
                },
                bin_dir,
            )
            _assert_no_secrets_leaked(proc_svc)
            self.assertNotEqual(proc_svc.returncode, 0)
            self.assertIn("FAIL [systemd_service]", proc_svc.stderr)

    def test_split_youtube_env_and_missing_e2e_passes_without_leaking_secrets(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            bin_dir = _make_stub_bin_dir(root, systemctl_rc=0)
            relay_env, keys_file, systemd_dir, rec_dir = _make_valid_env_fixture(root)
            youtube_env = root / "youtube.env"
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
            _write_0600(youtube_env, f"YOUTUBE_STREAM_ID={DUMMY_YT_STREAM_ID}\n")

            proc = _run_pre_run(
                {
                    "RUNTIME_ENV_FILE": str(relay_env),
                    "YOUTUBE_ENV_FILE": str(youtube_env),
                    "E2E_ENV_FILE": str(root / "missing-e2e.env"),
                    "GEMINI_KEYS_FILE": str(keys_file),
                    "SYSTEMD_DIR": str(systemd_dir),
                    "RECORDING_DIR": str(rec_dir),
                    "MIN_FREE_MB": "1",
                    "PRE_RUN_SKIP_SYSTEMCTL": "0",
                },
                bin_dir,
            )
            _assert_no_secrets_leaked(proc)
            self.assertEqual(proc.returncode, 0, msg=proc.stderr)
            self.assertIn("PASS [pre_run_check]", proc.stdout)


if __name__ == "__main__":
    unittest.main()
