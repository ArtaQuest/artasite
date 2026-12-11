#!/usr/bin/env python3
"""
Unified 10-check E2E report aggregator for Artacast 15-minute unlisted runs.

Ingests a completed run directory containing:
  - e2e-report.json
  - media-checks.json
  - keypool_status.json
  - castlive-questions.json
  - stream-url.txt

Emits:
  - <run_dir>/10-check-summary.json
  - Concise human-readable 10-check scorecard table to stdout

Exit code:
  - 0 if and only if all 10 checks pass
  - 1 otherwise

Stdlib-only Python 3. Never prints secrets or raw tokens.
"""
from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

CHECK_SPECS: List[Tuple[int, str]] = [
    (1, "1_live_stream_broadcast"),
    (2, "2_real_audio_both_voices"),
    (3, "3_keypool_healthy"),
    (4, "4_live_chat_and_castlive"),
    (5, "5_host_guest_conversation"),
    (6, "6_show_pacing_and_timeline"),
    (7, "7_clean_wrap_and_teardown"),
    (8, "8_captions"),
    (9, "9_recording_saved"),
    (10, "10_signup_signin_browser"),
]

_SECRET_PATTERNS: List[Tuple[re.Pattern[str], str]] = [
    (re.compile(r"(?i)\bBearer\s+[A-Za-z0-9._~+/=-]+"), "Bearer [REDACTED]"),
    (re.compile(r"\bAIza[0-9A-Za-z_-]{10,}\b"), "[REDACTED]"),
    (re.compile(r"\bya29\.[0-9A-Za-z._-]+\b"), "[REDACTED]"),
    (re.compile(r"\bsk-[A-Za-z0-9_-]{10,}\b"), "[REDACTED]"),
    (re.compile(r"\baq-[A-Za-z0-9._-]{6,}\b"), "[REDACTED]"),
    (
        re.compile(
            r"(?i)\b(api[_-]?key|access[_-]?token|refresh[_-]?token|auth[_-]?token|token|secret|password|authorization)\s*([:=])\s*['\"]?[^\s'\",;}{]+['\"]?"
        ),
        r"\1\2[REDACTED]",
    ),
]


def redact_secrets(text: str) -> str:
    """Scrub bearer tokens, API keys, and secret assignments from text."""
    cleaned = str(text or "")
    for pat, repl in _SECRET_PATTERNS:
        cleaned = pat.sub(repl, cleaned)
    return cleaned


def _load_json_file(path: Path) -> Tuple[Optional[Any], Optional[str]]:
    if not path.is_file():
        return None, f"missing artifact: {path.name}"
    try:
        raw = path.read_text(encoding="utf-8", errors="replace").strip()
        if not raw:
            return None, f"empty artifact: {path.name}"
        return json.loads(raw), None
    except json.JSONDecodeError as exc:
        return None, f"invalid JSON in {path.name}: {exc.msg}"
    except OSError as exc:
        return None, f"unreadable {path.name}: {exc.strerror or exc}"


def _extract_check_map(payload: Any) -> Dict[str, Dict[str, Any]]:
    """
    Normalize check entries from either a list ([{"name": ..., "pass": ...}])
    or a dict ({"2_real_audio_both_voices": {"pass": ...}}) into a lookup map
    keyed by both check name and numeric prefix string (e.g. "9").
    """
    out: Dict[str, Dict[str, Any]] = {}
    if not isinstance(payload, dict):
        return out

    checks = payload.get("checks") if "checks" in payload else payload.get("results")
    if isinstance(checks, list):
        for item in checks:
            if not isinstance(item, dict):
                continue
            name = str(item.get("name") or "").strip()
            cid = item.get("id")
            if name:
                out[name] = item
                m = re.match(r"^(\d+)_", name)
                if m:
                    out[m.group(1)] = item
            if cid is not None:
                out[str(cid)] = item
    elif isinstance(checks, dict):
        for key, val in checks.items():
            if isinstance(val, bool):
                entry: Dict[str, Any] = {"pass": val}
            elif isinstance(val, dict):
                entry = val
            else:
                continue
            out[str(key)] = entry
            m = re.match(r"^(\d+)_", str(key))
            if m:
                out[m.group(1)] = entry
    return out


def _entry_passed(entry: Dict[str, Any]) -> bool:
    for key in ("pass", "passed", "ok"):
        if key in entry:
            return bool(entry[key])
    status = str(entry.get("status") or "").strip().upper()
    return status in ("PASS", "PASSED", "OK", "TRUE")


def _entry_reason(entry: Dict[str, Any], default_pass: str, default_fail: str) -> str:
    msg = entry.get("reason") or entry.get("message") or ""
    if not msg and isinstance(entry.get("detail"), dict):
        detail = entry["detail"]
        if detail.get("over_limit_gaps"):
            gaps = detail["over_limit_gaps"]
            max_gap = detail.get("max_gap_s", "?")
            msg = f"silence/drop gap exceeded threshold (max_gap_s={max_gap}, count={len(gaps)})"
        elif "max_drift_s" in detail and detail.get("max_drift_s") is not None:
            msg = f"max_drift_s={detail['max_drift_s']}"
    if not msg:
        msg = default_pass if _entry_passed(entry) else default_fail
    return redact_secrets(str(msg))


def _e2e_overall_pass(e2e_data: Any) -> bool:
    if not isinstance(e2e_data, dict):
        return False
    for key in ("ok", "passed", "pass"):
        if key in e2e_data:
            return bool(e2e_data[key])
    return str(e2e_data.get("status") or "").strip().upper() in ("PASS", "PASSED", "OK")


def _key_entry_healthy(entry: Dict[str, Any]) -> bool:
    if "healthy" in entry:
        return bool(entry["healthy"])
    if "ok" in entry:
        return bool(entry["ok"])
    if entry.get("disabled"):
        return False
    cooldown = entry.get("cooldown_remaining_s")
    if isinstance(cooldown, (int, float)) and not isinstance(cooldown, bool) and cooldown > 0:
        return False
    if "status" in entry:
        return str(entry.get("status") or "").strip().lower() in ("healthy", "ok", "active", "ready", "available")
    return False


def _count_healthy_keys(keypool_data: Dict[str, Any]) -> Optional[int]:
    for field in ("healthy_keys", "healthy_count", "available_keys"):
        val = keypool_data.get(field)
        if isinstance(val, (int, float)) and not isinstance(val, bool):
            return int(val)
    keys = keypool_data.get("keys")
    if isinstance(keys, list):
        return sum(1 for k in keys if isinstance(k, dict) and _key_entry_healthy(k))
    return None


def _make_check(cid: int, name: str, passed: bool, reason: str) -> Dict[str, Any]:
    return {
        "id": cid,
        "name": name,
        "pass": bool(passed),
        "reason": redact_secrets(reason).strip(),
    }


def _eval_media_check(
    cid: int,
    name: str,
    media_map: Dict[str, Dict[str, Any]],
    media_err: Optional[str],
) -> Dict[str, Any]:
    if media_err:
        return _make_check(cid, name, False, media_err)
    entry = media_map.get(name) or media_map.get(str(cid))
    if not entry:
        return _make_check(cid, name, False, f"check {name} missing from media-checks.json")
    passed = _entry_passed(entry)
    reason = _entry_reason(entry, f"{name} passed", f"{name} failed")
    return _make_check(cid, name, passed, reason)


def _eval_e2e_check(
    cid: int,
    name: str,
    e2e_data: Any,
    e2e_map: Dict[str, Dict[str, Any]],
    e2e_err: Optional[str],
) -> Dict[str, Any]:
    if e2e_err:
        return _make_check(cid, name, False, e2e_err)
    entry = e2e_map.get(name) or e2e_map.get(str(cid))
    if entry:
        passed = _entry_passed(entry)
        reason = _entry_reason(entry, f"{name} passed", f"{name} failed")
        return _make_check(cid, name, passed, reason)
    overall = _e2e_overall_pass(e2e_data)
    reason = "e2e-report.json status PASS" if overall else "e2e-report.json did not pass"
    return _make_check(cid, name, overall, reason)


def aggregate_run(run_dir: Path) -> Dict[str, Any]:
    e2e_data, e2e_err = _load_json_file(run_dir / "e2e-report.json")
    media_data, media_err = _load_json_file(run_dir / "media-checks.json")
    keypool_data, keypool_err = _load_json_file(run_dir / "keypool_status.json")
    castlive_data, castlive_err = _load_json_file(run_dir / "castlive-questions.json")

    stream_url_path = run_dir / "stream-url.txt"
    stream_url = ""
    stream_err: Optional[str] = None
    if not stream_url_path.is_file():
        stream_err = "missing artifact: stream-url.txt"
    else:
        stream_url = stream_url_path.read_text(encoding="utf-8", errors="replace").strip()
        if not stream_url:
            stream_err = "empty artifact: stream-url.txt"
        elif not re.match(r"^https://(youtu\.be/|www\.youtube\.com/)", stream_url):
            stream_err = f"invalid stream URL in stream-url.txt: {redact_secrets(stream_url)}"

    e2e_map = _extract_check_map(e2e_data)
    media_map = _extract_check_map(media_data)

    results: List[Dict[str, Any]] = []

    # Check 1: Live stream broadcast URL + e2e-report check 1
    if stream_err:
        results.append(_make_check(1, "1_live_stream_broadcast", False, stream_err))
    else:
        c1 = _eval_e2e_check(1, "1_live_stream_broadcast", e2e_data, e2e_map, e2e_err)
        if c1["pass"]:
            c1["reason"] = f"stream URL valid ({redact_secrets(stream_url)})"
        results.append(c1)

    # Check 2: Real audio from both voices (media-checks.json)
    results.append(_eval_media_check(2, "2_real_audio_both_voices", media_map, media_err))

    # Check 3: Keypool healthy (keypool_status.json + e2e-report check 3)
    if keypool_err:
        results.append(_make_check(3, "3_keypool_healthy", False, keypool_err))
    elif not isinstance(keypool_data, dict):
        results.append(_make_check(3, "3_keypool_healthy", False, "keypool_status.json must be a JSON object"))
    else:
        healthy_keys = _count_healthy_keys(keypool_data)
        if healthy_keys is None or healthy_keys < 1:
            results.append(
                _make_check(3, "3_keypool_healthy", False, f"keypool unhealthy (healthy_keys={healthy_keys})")
            )
        else:
            c3 = _eval_e2e_check(3, "3_keypool_healthy", e2e_data, e2e_map, e2e_err)
            if c3["pass"]:
                c3["reason"] = f"keypool healthy ({int(healthy_keys)} healthy keys)"
            results.append(c3)

    # Check 4: Live chat & CastLive Q&A (castlive-questions.json + e2e-report check 4)
    if castlive_err:
        results.append(_make_check(4, "4_live_chat_and_castlive", False, castlive_err))
    elif not isinstance(castlive_data, (list, dict)):
        results.append(_make_check(4, "4_live_chat_and_castlive", False, "castlive-questions.json invalid structure"))
    else:
        q_count = (
            len(castlive_data)
            if isinstance(castlive_data, list)
            else len(castlive_data.get("questions", []))
            if isinstance(castlive_data.get("questions"), list)
            else len(castlive_data.get("items", []))
            if isinstance(castlive_data.get("items"), list)
            else 0
        )
        c4 = _eval_e2e_check(4, "4_live_chat_and_castlive", e2e_data, e2e_map, e2e_err)
        if c4["pass"]:
            c4["reason"] = f"CastLive Q&A snapshot valid ({q_count} questions)"
        results.append(c4)

    # Checks 5, 6, 7: Live harness checks from e2e-report.json
    results.append(_eval_e2e_check(5, "5_host_guest_conversation", e2e_data, e2e_map, e2e_err))
    results.append(_eval_e2e_check(6, "6_show_pacing_and_timeline", e2e_data, e2e_map, e2e_err))
    results.append(_eval_e2e_check(7, "7_clean_wrap_and_teardown", e2e_data, e2e_map, e2e_err))

    # Checks 8, 9, 10: Offline media & browser checks (media-checks.json)
    results.append(_eval_media_check(8, "8_captions", media_map, media_err))
    results.append(_eval_media_check(9, "9_recording_saved", media_map, media_err))
    results.append(_eval_media_check(10, "10_signup_signin_browser", media_map, media_err))

    failed_checks = [c["name"] for c in results if not c["pass"]]
    passed_count = sum(1 for c in results if c["pass"])
    overall_passed = len(failed_checks) == 0

    return {
        "run_dir": str(run_dir),
        "passed": overall_passed,
        "passed_count": passed_count,
        "total_checks": len(results),
        "failed_checks": failed_checks,
        "checks": results,
    }


def format_summary_table(summary: Dict[str, Any]) -> str:
    lines: List[str] = []
    lines.append("ID  | Check                      | Status | Reason")
    lines.append("----+----------------------------+--------+----------------------------------------")
    for c in summary["checks"]:
        status = "PASS" if c["pass"] else "FAIL"
        reason = redact_secrets(c["reason"])
        lines.append(f"{c['id']:>2}  | {c['name']:<26} | {status:<6} | {reason}")
    verdict = "PASS" if summary["passed"] else "FAIL"
    tail = (
        f"VERDICT: {verdict} ({summary['passed_count']}/{summary['total_checks']})"
        if summary["passed"]
        else f"VERDICT: {verdict} ({summary['passed_count']}/{summary['total_checks']}) — failed: {', '.join(summary['failed_checks'])}"
    )
    lines.append(tail)
    return "\n".join(lines)


def main(argv: Optional[List[str]] = None) -> int:
    ap = argparse.ArgumentParser(description="Aggregate 10-check Artacast E2E run artifacts into one scorecard.")
    ap.add_argument("run_dir", type=Path, help="Completed E2E run directory")
    ap.add_argument(
        "--output",
        type=Path,
        default=None,
        help="Output JSON path (default: <run_dir>/10-check-summary.json)",
    )
    args = ap.parse_args(argv)

    run_dir = args.run_dir
    out_path = args.output or (run_dir / "10-check-summary.json")

    summary = aggregate_run(run_dir)
    out_path.parent.mkdir(parents=True, exist_ok=True)
    out_path.write_text(json.dumps(summary, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")

    print(format_summary_table(summary))
    return 0 if summary["passed"] else 1


if __name__ == "__main__":
    raise SystemExit(main())
