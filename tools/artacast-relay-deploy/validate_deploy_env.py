#!/usr/bin/env python3
"""Pre-deploy dry-run validator for artacast-relay env files and systemd units."""
from __future__ import annotations

import argparse
import json
import os
import re
import stat
import sys
from pathlib import Path
from typing import Any

PLACEHOLDER_TOKENS = ("REPLACE_ME", "CHANGEME", "TODO", "YOUR_", "EXAMPLE_")
KEY_LINE_RE = re.compile(r"^(?:export\s+)?(GEMINI_API_KEY(?:_[1-9][0-9]*)?)=(.*)$")
ENV_ASSIGN_RE = re.compile(r"^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)=(.*)$")
AUDIENCE_TOKENS = ("ARTACAST_TOKEN_CANER", "ARTACAST_TOKEN_DURU", "ARTACAST_TOKEN_MERT")
REQUIRED_SYSTEMD_UNITS = (
    "artacast-show.service",
    "artacast-stream.service",
    "artacast-scheduler.timer",
    "artacast-postprod@.service",
    "artacast-healthcheck.timer",
)
SENSITIVE_VAR_NAMES = (
    "GEMINI_API_KEY",
    "GEMINI_API_KEY_1",
    "GEMINI_API_KEY_2",
    "GEMINI_API_KEY_3",
    "GEMINI_API_KEY_4",
    "GEMINI_API_KEY_5",
    "ARTACAST_RELAY_TOKEN",
    "ARTACAST_TOKEN_CANER",
    "ARTACAST_TOKEN_DURU",
    "ARTACAST_TOKEN_MERT",
    "YT_STREAM_KEY",
    "YOUTUBE_LIVE_CLIENT_SECRET",
    "YOUTUBE_LIVE_REFRESH_TOKEN",
    "YOUTUBE_ACCESS_TOKEN",
    "ARTAQUEST_API_TOKEN",
)


def _strip_quotes(raw: str) -> str:
    val = raw.strip()
    if len(val) >= 2 and ((val[0] == '"' and val[-1] == '"') or (val[0] == "'" and val[-1] == "'")):
        val = val[1:-1]
    return val.strip()


def _is_placeholder(val: str) -> bool:
    norm = val.strip().upper()
    if not norm:
        return True
    return any(tok in norm for tok in PLACEHOLDER_TOKENS)


def _parse_env_file(path: Path) -> tuple[dict[str, str], list[str]]:
    """Parse a shell-style env file into key->value map and collect syntax issues."""
    values: dict[str, str] = {}
    issues: list[str] = []
    try:
        lines = path.read_text(encoding="utf-8").splitlines()
    except OSError as exc:
        return values, [f"unreadable:{type(exc).__name__}"]

    for lineno, raw_line in enumerate(lines, start=1):
        stripped = raw_line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        m = ENV_ASSIGN_RE.match(stripped)
        if not m:
            issues.append(f"line_{lineno}:malformed_assignment")
            continue
        key, rhs = m.group(1), m.group(2)
        rhs_clean = rhs.strip()
        if not rhs_clean.startswith(("'", '"')) and " #" in rhs_clean:
            rhs_clean = rhs_clean.split(" #", 1)[0].strip()
        values[key] = _strip_quotes(rhs_clean)
    return values, issues


def _parse_keys_file(path: Path) -> tuple[list[str], list[str]]:
    """Extract candidate API keys from a keys file (KEY=... or raw key lines)."""
    keys: list[str] = []
    problems: list[str] = []
    try:
        lines = path.read_text(encoding="utf-8").splitlines()
    except OSError as exc:
        return keys, [f"unreadable:{type(exc).__name__}"]

    for lineno, raw_line in enumerate(lines, start=1):
        stripped = raw_line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        m_kv = KEY_LINE_RE.match(stripped)
        if m_kv:
            candidate = _strip_quotes(m_kv.group(2))
            if _is_placeholder(candidate):
                problems.append(f"line_{lineno}:{m_kv.group(1)}:placeholder_or_empty")
                continue
            keys.append(candidate)
            continue

        if "=" in stripped and not stripped.startswith("AIza"):
            continue

        candidate = _strip_quotes(stripped)
        if _is_placeholder(candidate):
            problems.append(f"line_{lineno}:key:placeholder_or_empty")
            continue
        keys.append(candidate)

    return keys, problems


def _check_mode_0600(path: Path, skip_perm_check: bool) -> str | None:
    if skip_perm_check:
        return None
    try:
        mode = stat.S_IMODE(path.stat().st_mode)
    except OSError as exc:
        return f"stat_failed:{type(exc).__name__}"
    if mode != 0o600:
        return f"mode_{oct(mode)}_expected_0o600"
    return None


def _redact_text(text: str, known_secrets: list[str]) -> str:
    out = text
    for secret in known_secrets:
        if secret and len(secret) >= 4:
            out = out.replace(secret, "[REDACTED]")
    out = re.sub(r"AIza[0-9A-Za-z_-]{8,}", "[REDACTED_GEMINI_KEY]", out)
    out = re.sub(r"rtmps?://[^\s\"']+/[^\s\"']+", "[REDACTED_STREAM_URL]", out)
    return out


def validate_deployment(
    relay_env_path: Path,
    keys_file_path: Path,
    systemd_dir: Path,
    skip_perm_check: bool = False,
    extra_env_paths: list[Path] | None = None,
) -> dict[str, Any]:
    errors: list[str] = []
    warnings: list[str] = []
    known_secrets: list[str] = []

    merged_env: dict[str, str] = {}
    for k, v in os.environ.items():
        if v.strip():
            merged_env[k] = v.strip()

    # 1. Validate relay env file plus any extra env files (youtube, optional e2e).
    env_files_to_load: list[Path] = [relay_env_path]
    if extra_env_paths:
        for ep in extra_env_paths:
            if ep not in env_files_to_load:
                env_files_to_load.append(ep)

    for env_path in env_files_to_load:
        if not env_path.is_file():
            errors.append(f"relay_env:missing:{env_path.name}")
            continue
        perm_err = _check_mode_0600(env_path, skip_perm_check)
        if perm_err:
            errors.append(f"relay_env:{env_path.name}:{perm_err}")
        parsed_values, syntax_issues = _parse_env_file(env_path)
        for issue in syntax_issues:
            errors.append(f"relay_env:{env_path.name}:{issue}")
        for k, v in parsed_values.items():
            merged_env[k] = v
            if any(
                k == s or k.endswith("_TOKEN") or k.endswith("_SECRET") or k.endswith("_KEY")
                for s in SENSITIVE_VAR_NAMES
            ):
                if v and not _is_placeholder(v):
                    known_secrets.append(v)

    # 2. Validate GEMINI_KEYS_FILE
    valid_keys: list[str] = []
    if not keys_file_path.is_file():
        errors.append(f"keys_file:missing:{keys_file_path.name}")
    else:
        perm_err = _check_mode_0600(keys_file_path, skip_perm_check)
        if perm_err:
            errors.append(f"keys_file:{keys_file_path.name}:{perm_err}")
        valid_keys, key_problems = _parse_keys_file(keys_file_path)
        known_secrets.extend(valid_keys)
        for kp in key_problems:
            errors.append(f"keys_file:{keys_file_path.name}:{kp}")
        if len(valid_keys) < 5:
            errors.append(f"keys_file:{keys_file_path.name}:insufficient_keys:{len(valid_keys)}/5")
        elif len(valid_keys) > 5:
            warnings.append(f"keys_file:{keys_file_path.name}:extra_keys:{len(valid_keys)}")

    # 3. Validate required runtime config
    live_model = merged_env.get("ARTACAST_LIVE_MODEL", "").strip()
    legacy_live_model = merged_env.get("GEMINI_LIVE_MODEL", "").strip()
    if not live_model:
        if legacy_live_model:
            warnings.append("runtime:GEMINI_LIVE_MODEL:deprecated_use_ARTACAST_LIVE_MODEL")
        else:
            errors.append("runtime:ARTACAST_LIVE_MODEL:missing_or_empty")
    elif _is_placeholder(live_model):
        errors.append("runtime:ARTACAST_LIVE_MODEL:placeholder_value")

    for req_var in ("YOUTUBE_STREAM_ID", "ARTACAST_RELAY_TOKEN", *AUDIENCE_TOKENS):
        val = merged_env.get(req_var, "").strip()
        if not val:
            errors.append(f"runtime:{req_var}:missing_or_empty")
        elif _is_placeholder(val):
            errors.append(f"runtime:{req_var}:placeholder_value")
        elif req_var in SENSITIVE_VAR_NAMES:
            known_secrets.append(val)

    # 4. Validate systemd unit invariants
    if not systemd_dir.is_dir():
        errors.append(f"systemd:missing_dir:{systemd_dir}")
    else:
        unit_files = sorted(
            p for p in systemd_dir.iterdir()
            if p.is_file() and p.suffix in (".service", ".timer", ".socket", ".target")
        )
        if not unit_files:
            errors.append(f"systemd:no_units_in:{systemd_dir}")

        unit_names = {uf.name for uf in unit_files}
        for req_unit in REQUIRED_SYSTEMD_UNITS:
            if req_unit not in unit_names:
                errors.append(f"systemd:{req_unit}:missing")

        # artacast-audience.service ships in this repo. Coupling is enforced when the
        # unit is present, including on the real systemd dir pre_run_check passes.
        audience_unit = systemd_dir / "artacast-audience.service"
        if audience_unit.is_file():
            aud_text = audience_unit.read_text(encoding="utf-8", errors="replace")
            if not re.search(r"^\s*BindsTo\s*=\s*artacast-show\.service\s*$", aud_text, re.M):
                errors.append("systemd:artacast-audience.service:missing_BindsTo_artacast-show.service")
            if not re.search(r"^\s*PartOf\s*=\s*artacast-show\.service\s*$", aud_text, re.M):
                errors.append("systemd:artacast-audience.service:missing_PartOf_artacast-show.service")

        for req_unit in REQUIRED_SYSTEMD_UNITS:
            if req_unit in unit_names and not (systemd_dir / req_unit).read_text(encoding="utf-8", errors="replace").strip():
                errors.append(f"systemd:{req_unit}:empty")

        for uf in unit_files:
            utext = uf.read_text(encoding="utf-8", errors="replace")
            for lineno, line in enumerate(utext.splitlines(), start=1):
                sline = line.strip()
                if not sline or sline.startswith(("#", ";")):
                    continue
                if sline.startswith("EnvironmentFile="):
                    raw_target = sline.split("=", 1)[1].strip()
                    optional = raw_target.startswith("-")
                    if optional:
                        raw_target = raw_target[1:].strip()
                    target_path = Path(raw_target)
                    if not target_path.exists():
                        if optional:
                            warnings.append(f"systemd:{uf.name}:line_{lineno}:optional_env_missing:{raw_target}")
                        else:
                            errors.append(f"systemd:{uf.name}:line_{lineno}:env_file_not_found:{raw_target}")
                elif sline.startswith("ExecStart="):
                    exec_rhs = sline.split("=", 1)[1]
                    for secret in known_secrets:
                        if secret and secret in exec_rhs:
                            errors.append(f"systemd:{uf.name}:line_{lineno}:secret_in_ExecStart")
                    if re.search(r"AIza[0-9A-Za-z_-]{8,}|rtmps?://[^\s\"']+/[^\s\"']+", exec_rhs):
                        errors.append(f"systemd:{uf.name}:line_{lineno}:inline_secret_pattern_in_ExecStart")

    redacted_errors = [_redact_text(e, known_secrets) for e in errors]
    redacted_warnings = [_redact_text(w, known_secrets) for w in warnings]
    passed = len(redacted_errors) == 0

    return {
        "status": "PASS" if passed else "FAIL",
        "passed": passed,
        "error_count": len(redacted_errors),
        "warning_count": len(redacted_warnings),
        "valid_gemini_keys": len(valid_keys),
        "errors": redacted_errors,
        "warnings": redacted_warnings,
    }


def _default_systemd_dir() -> Path:
    repo_root = Path(__file__).resolve().parents[2]
    return repo_root / "tools" / "artacast-relay-deploy" / "systemd"


def parse_args(argv: list[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Dry-run validator for Artacast relay environment files and systemd units."
    )
    parser.add_argument(
        "--env-file",
        "--relay-env",
        dest="relay_env",
        type=Path,
        default=Path("/etc/artacast/runtime.env"),
        help="Path to the relay runtime env file (default: /etc/artacast/runtime.env).",
    )
    parser.add_argument(
        "--extra-env-file",
        dest="extra_env_files",
        action="append",
        type=Path,
        default=[],
        help="Additional env file to merge (youtube.env, optional e2e.env). Repeatable.",
    )
    parser.add_argument(
        "--keys-file",
        "--gemini-keys-file",
        dest="keys_file",
        type=Path,
        default=Path("/etc/artacast/ai-keys.env"),
        help="Path to GEMINI_KEYS_FILE (default: /etc/artacast/ai-keys.env).",
    )
    parser.add_argument(
        "--systemd-dir",
        type=Path,
        default=_default_systemd_dir(),
        help="Directory containing systemd unit files.",
    )
    parser.add_argument(
        "--skip-perm-check",
        action="store_true",
        help="Skip 0600 file permission checks for CI or non-root dry runs.",
    )
    parser.add_argument(
        "--json",
        action="store_true",
        help="Emit structured JSON summary.",
    )
    return parser.parse_args(argv)


def main(argv: list[str] | None = None) -> int:
    args = parse_args(argv)
    summary = validate_deployment(
        relay_env_path=args.relay_env,
        keys_file_path=args.keys_file,
        systemd_dir=args.systemd_dir,
        skip_perm_check=args.skip_perm_check,
        extra_env_paths=args.extra_env_files,
    )

    if args.json:
        print(json.dumps(summary, indent=2))
    else:
        print(
            f"[{summary['status']}] errors={summary['error_count']} "
            f"warnings={summary['warning_count']} keys={summary['valid_gemini_keys']}/5"
        )
        for err in summary["errors"]:
            print(f"  ERROR: {err}", file=sys.stderr)
        for warn in summary["warnings"]:
            print(f"  WARN:  {warn}")

    return 0 if summary["passed"] else 1


if __name__ == "__main__":
    sys.exit(main())
