#!/usr/bin/env python3
"""
Artacast Live Show — Automated Ship-Gate Verifier (v3, reconciled with PR #142).

Evaluates all 12 objective ship-gate items after a test episode by inspecting:
  - Repo configs & scripts (cast_config.json, prompts, audience_agents.py, neon_c_overlay.py)
  - Google AI Studio Models API (both ARTACAST_LIVE_MODEL via live_model.py and GEMINI_TEXT_MODEL;
    supports GEMINI_API_KEY_1 / GEMINI_API_KEY / 0600 GEMINI_KEYS_FILE fallback)
  - Relay systemd units & logs (artacast-stream, artacast-show, artacast-postprod, journalctl)
  - YouTube Data API v3 (liveBroadcasts, liveChat/messages)
  - CastLive REST API (/wp-json/aquest/v1/cast/..., with /wp-json/aq/v1/... fallback)
  - Post-run artifacts (e2e-report.json, pace_report.json, captions.vtt, valid recording container)

Secrets are read strictly from environment variables or chmod-600 files, never argv.
Prints PASS/FAIL per gate item and emits a JSON summary mapped to the 10 E2E checks.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import stat
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any


# ── Env & Secret Hygiene ───────────────────────────────────────────────────────────────────────
SECRET_ENV_NAMES = (
    "GEMINI_API_KEY",
    "GEMINI_API_KEY_1",
    "GEMINI_API_KEY_2",
    "GEMINI_API_KEY_3",
    "GEMINI_API_KEY_4",
    "GEMINI_API_KEY_5",
    "YOUTUBE_LIVE_CLIENT_SECRET",
    "YOUTUBE_LIVE_REFRESH_TOKEN",
    "YOUTUBE_ACCESS_TOKEN",
    "ARTAQUEST_API_TOKEN",
    "ARTACAST_RELAY_TOKEN",
    "ARTACAST_TOKEN_CANER",
    "ARTACAST_TOKEN_DURU",
    "ARTACAST_TOKEN_MERT",
    "YT_TOKEN_CANER",
    "YT_TOKEN_DURU",
    "YT_TOKEN_MERT",
    "YT_REFRESH_TOKEN_CANER",
    "YT_REFRESH_TOKEN_DURU",
    "YT_REFRESH_TOKEN_MERT",
    "YT_STREAM_KEY",
    "ARTACAST_RTMPS_URL",
)

SECRET_PATTERN_RE = re.compile(
    r"AIza[0-9A-Za-z_-]{10,}|ya29\.[0-9A-Za-z_-]{20,}|rtmps://[^\s\"']+/[^\s\"']+"
)

_RUNTIME_SECRETS: set[str] = set()


def load_protected_env_file(path: Path) -> None:
    if not path.is_file():
        return
    mode = stat.S_IMODE(path.stat().st_mode)
    if mode & 0o077:
        raise PermissionError(f"Refusing to load insecure env file {path} (mode {oct(mode)}; expected 0600)")
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        k = k.strip()
        v = v.strip().strip('"').strip("'")
        if k and k not in os.environ:
            os.environ[k] = v


def load_first_key_from_file(path: Path) -> tuple[str, str]:
    """Read the first usable API key from a 0600 GEMINI_KEYS_FILE (strips KEY= prefixes, skips REPLACE_ME)."""
    if not path.is_file():
        return "", f"GEMINI_KEYS_FILE not found: {path}"
    mode = stat.S_IMODE(path.stat().st_mode)
    if mode & 0o077:
        return "", f"Refusing insecure GEMINI_KEYS_FILE {path} (mode {oct(mode)}; expected 0600)"
    for raw in path.read_text(encoding="utf-8").splitlines():
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        if "=" in line:
            line = line.split("=", 1)[1].strip()
        val = line.strip('"').strip("'").strip()
        if not val or "REPLACE_ME" in val.upper():
            continue
        _RUNTIME_SECRETS.add(val)
        return val, f"GEMINI_KEYS_FILE:{path}"
    return "", f"No usable key found in {path}"


def env(name: str, default: str = "") -> str:
    return os.environ.get(name, default).strip()


def scrub(text: str) -> str:
    for name in SECRET_ENV_NAMES:
        val = os.environ.get(name, "").strip()
        if val and len(val) >= 6:
            text = text.replace(val, "[REDACTED]")
    for val in _RUNTIME_SECRETS:
        if len(val) >= 6:
            text = text.replace(val, "[REDACTED]")
    return SECRET_PATTERN_RE.sub("[REDACTED]", text)


def http_json(
    method: str,
    url: str,
    headers: dict[str, str] | None = None,
    body: bytes | None = None,
    timeout: int = 20,
) -> tuple[int, Any]:
    req = urllib.request.Request(url, data=body, method=method, headers=headers or {})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read(2_000_000).decode("utf-8", "replace")
            return resp.status, json.loads(raw) if raw.strip() else {}
    except urllib.error.HTTPError as e:
        raw = e.read(500_000).decode("utf-8", "replace")
        try:
            return e.code, json.loads(raw)
        except Exception:
            return e.code, {"error": scrub(raw[:250])}
    except Exception as e:
        return 0, {"error": scrub(f"{type(e).__name__}: {e}")}


def get_youtube_access_token() -> str:
    cid = env("YOUTUBE_LIVE_CLIENT_ID")
    csec = env("YOUTUBE_LIVE_CLIENT_SECRET")
    rtok = env("YOUTUBE_LIVE_REFRESH_TOKEN")
    if cid and csec and rtok:
        data = urllib.parse.urlencode({
            "client_id": cid,
            "client_secret": csec,
            "refresh_token": rtok,
            "grant_type": "refresh_token",
        }).encode("utf-8")
        code, resp = http_json(
            "POST",
            "https://oauth2.googleapis.com/token",
            headers={"Content-Type": "application/x-www-form-urlencoded"},
            body=data,
        )
        if 200 <= code < 300 and isinstance(resp, dict) and resp.get("access_token"):
            tok = str(resp["access_token"])
            _RUNTIME_SECRETS.add(tok)
            return tok
    return env("YOUTUBE_ACCESS_TOKEN")


def load_json_file(path: Path) -> dict[str, Any]:
    if not path.is_file():
        return {}
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except Exception:
        return {}


def resolve_since_epoch(explicit_since: float, e2e_report: dict[str, Any]) -> tuple[float | None, str]:
    if explicit_since > 0.0:
        return explicit_since, "cli"
    started_at = str(e2e_report.get("started_at") or "").strip()
    if not started_at:
        return None, "missing_started_at"
    try:
        dt = datetime.fromisoformat(started_at.replace("Z", "+00:00"))
        if dt.tzinfo is None:
            dt = dt.replace(tzinfo=timezone.utc)
        return dt.timestamp(), "e2e_report.started_at"
    except ValueError:
        return None, "invalid_started_at"


def _journal_since_arg(since_epoch: float | None, fallback: str = "-25 min") -> str:
    """Format a journalctl --since value from since_epoch when available."""
    if since_epoch is None:
        return fallback
    return datetime.fromtimestamp(since_epoch, tz=timezone.utc).strftime("%Y-%m-%d %H:%M:%S UTC")


def _resolve_repo_file(repo_dir: Path, *candidates: str) -> Path:
    """Return the first existing candidate path under repo_dir, or the primary candidate."""
    for rel in candidates:
        p = repo_dir / rel
        if p.is_file():
            return p
    return repo_dir / candidates[0]


def run_cmd(cmd: list[str], timeout: int = 30, input_bytes: bytes | None = None) -> tuple[int, str, str]:
    try:
        r = subprocess.run(cmd, input=input_bytes, capture_output=True, timeout=timeout)
        return r.returncode, r.stdout.decode("utf-8", "replace"), r.stderr.decode("utf-8", "replace")
    except (subprocess.TimeoutExpired, OSError) as e:
        return -1, "", scrub(f"{type(e).__name__}: {e}")


# ── Gate Verifiers (1–12) ──────────────────────────────────────────────────────────────────────
def _verify_gemini_model(api_key: str, model_id: str, required_method: str) -> dict[str, Any]:
    url = f"https://generativelanguage.googleapis.com/v1beta/models/{urllib.parse.quote(model_id, safe='')}"
    code, resp = http_json("GET", url, headers={"x-goog-api-key": api_key})
    methods = resp.get("supportedGenerationMethods") or [] if isinstance(resp, dict) else []
    ok = code == 200 and required_method in methods
    return {
        "ok": ok,
        "model": model_id,
        "required_method": required_method,
        "http_code": code,
        "supported": required_method in methods,
    }


def _resolve_gemini_api_key() -> tuple[str, str]:
    for name in ("GEMINI_API_KEY_1", "GEMINI_API_KEY"):
        val = env(name)
        if val and "REPLACE_ME" not in val.upper():
            return val, f"env:{name}"
    keys_file = env("GEMINI_KEYS_FILE")
    if keys_file:
        return load_first_key_from_file(Path(keys_file))
    return "", "No GEMINI_API_KEY / GEMINI_API_KEY_1 or GEMINI_KEYS_FILE configured"


def _resolve_live_model(repo_dir: Path) -> str:
    show_py = _resolve_repo_file(
        repo_dir,
        "tools/artacast-live-show/live_model.py",
        "artacast-live-show/live_model.py",
    )
    if show_py.is_file():
        show_dir = str(show_py.parent)
        if show_dir not in sys.path:
            sys.path.insert(0, show_dir)
        from live_model import live_model
        return live_model()
    return env("ARTACAST_LIVE_MODEL") or env("GEMINI_LIVE_MODEL", "gemini-4-live")


def gate_1_models_and_resilience(repo_dir: Path) -> dict[str, Any]:
    cfg_path = _resolve_repo_file(
        repo_dir,
        "tools/artacast-live-show/cast_config.json",
        "artacast-live-show/cast_config.json",
        "cast_config.json",
    )
    cfg = load_json_file(cfg_path)
    if not cfg:
        return {"pass": False, "detail": f"Missing or invalid {cfg_path}"}

    default_model = cfg.get("default_model")
    live_model = _resolve_live_model(repo_dir)
    resil = cfg.get("session_resilience") or {}
    host_gen = (cfg.get("host") or {}).get("generation_config") or {}
    guest_gen = (cfg.get("guest") or {}).get("generation_config") or {}
    cfg_ok = all([
        bool(default_model) and default_model in (live_model, "gemini-4-live"),
        bool(resil.get("context_window_compression")),
        bool(resil.get("session_resumption")),
        "input_audio_transcription" in host_gen and "output_audio_transcription" in host_gen,
        "input_audio_transcription" in guest_gen and "output_audio_transcription" in guest_gen,
        int(host_gen.get("max_output_tokens") or 0) > 0,
        int(guest_gen.get("max_output_tokens") or 0) > 0,
    ])

    api_key, key_source = _resolve_gemini_api_key()
    text_model = env("GEMINI_TEXT_MODEL") or env("ARTACAST_AUDIENCE_MODEL", "gemini-3.5-flash-lite")

    if not api_key:
        return {
            "pass": False,
            "detail": {"config_ok": cfg_ok, "error": key_source},
        }

    live_check = _verify_gemini_model(api_key, live_model, "bidiGenerateContent")
    text_check = _verify_gemini_model(api_key, text_model, "generateContent")

    return {
        "pass": bool(cfg_ok and live_check["ok"] and text_check["ok"]),
        "detail": {
            "config_path": str(cfg_path.relative_to(repo_dir)),
            "config_ok": cfg_ok,
            "key_source": key_source,
            "live_model_check": live_check,
            "text_model_check": text_check,
        },
    }


def gate_2_visual_pipeline(repo_dir: Path, rec_dir: Path, since_epoch: float | None) -> dict[str, Any]:
    """Verify PR #142 visual pipeline: artacast-stream.service active, neon_c_overlay.py present, zero filter/font errors, valid recording container."""
    if since_epoch is None:
        return {
            "pass": False,
            "detail": "Cannot verify freshness: since_epoch is unset",
        }

    rc_st, out_st, _ = run_cmd(["systemctl", "is-active", "artacast-stream.service"], timeout=10)
    stream_active = rc_st == 0 and out_st.strip() == "active"

    journal_since = _journal_since_arg(since_epoch, fallback="-25 min")
    rc_j, out_j, _ = run_cmd(
        ["journalctl", "-u", "artacast-stream.service", "-u", "artacast-show.service", "--since", journal_since, "--no-pager"],
        timeout=15,
    )
    bad_map = "Stream map '1:a' matches no streams" in out_j if rc_j == 0 else False
    bad_font = "Cannot find a valid font" in out_j if rc_j == 0 else False

    container_ok = False
    container_detail: Any = "No recording container found"
    if rec_dir.is_dir():
        min_mtime = since_epoch
        recs = sorted(
            (
                p for p in rec_dir.iterdir()
                if p.is_file()
                and p.stat().st_mtime >= min_mtime
                and p.suffix.lower() in (".mp4", ".wav", ".mkv", ".webm", ".m4a")
                and p.stat().st_size > 100_000
            ),
            key=lambda p: p.stat().st_mtime,
            reverse=True,
        )
        if recs:
            rc_p, out_p, err_p = run_cmd(
                ["ffprobe", "-v", "error", "-print_format", "json", "-show_format", "-show_streams", str(recs[0])],
                timeout=30,
            )
            if rc_p == 0:
                info = json.loads(out_p or "{}")
                fmt = (info.get("format") or {}).get("format_name", "")
                has_audio = any(s.get("codec_type") == "audio" for s in (info.get("streams") or []))
                container_ok = bool(fmt) and has_audio
                container_detail = {"file": recs[0].name, "format": fmt, "has_audio": has_audio}
            else:
                container_detail = {"file": recs[0].name, "ffprobe_rc": rc_p, "stderr": scrub(err_p[-200:])}

    overlay_module = _resolve_repo_file(
        repo_dir,
        "tools/artacast-live-show/neon_c_overlay.py",
        "artacast-live-show/neon_c_overlay.py",
    ).is_file()
    relay_script = _resolve_repo_file(
        repo_dir,
        "tools/artacast-live-show/live_visual_relay.py",
        "artacast-live-show/live_visual_relay.py",
    ).is_file()
    ok = stream_active and overlay_module and not bad_map and not bad_font and container_ok
    return {
        "pass": ok,
        "detail": {
            "stream_service_active": stream_active,
            "journal_since": journal_since,
            "neon_c_overlay_present": overlay_module,
            "live_visual_relay_present": relay_script,
            "bad_stream_map": bad_map,
            "bad_font": bad_font,
            "recording_container": container_detail,
        },
    }


def gate_3_continuity_and_standby(yt_token: str, e2e_report: dict[str, Any]) -> dict[str, Any]:
    rc_svc, out_svc, _ = run_cmd(["systemctl", "is-active", "artacast-stream.service"], timeout=10)
    svc_active = rc_svc == 0 and out_svc.strip() == "active"

    rc_j, out_j, _ = run_cmd(
        ["journalctl", "-u", "artacast-stream.service", "-u", "artacast-show.service", "--since", "-25 min", "--no-pager"],
        timeout=15,
    )
    rtmps_fatal = bool(re.search(r"Broken pipe|Connection reset by peer|RTMPS.*failed", out_j, re.I)) if rc_j == 0 else False

    report_live_ok = bool((e2e_report.get("checks") or {}).get("1_stream_live", {}).get("pass"))
    bid = env("YOUTUBE_BROADCAST_ID")
    yt_status: dict[str, Any] = {}
    live_poll_ok = False
    if yt_token and bid:
        url = f"https://www.googleapis.com/youtube/v3/liveBroadcasts?part=status&id={urllib.parse.quote(bid)}"
        code, data = http_json("GET", url, headers={"Authorization": f"Bearer {yt_token}"})
        items = data.get("items") or [] if isinstance(data, dict) else []
        if code == 200 and items:
            yt_status = items[0].get("status") or {}
            live_poll_ok = (
                yt_status.get("privacyStatus") == "unlisted"
                and yt_status.get("lifeCycleStatus") == "live"
            )

    yt_ok = report_live_ok and (live_poll_ok or yt_status.get("privacyStatus") in (None, "unlisted"))
    return {
        "pass": bool(svc_active and yt_ok and not rtmps_fatal),
        "detail": {
            "stream_service_active": svc_active,
            "rtmps_fatal_in_journal": rtmps_fatal,
            "report_check_1_pass": report_live_ok,
            "yt_live_poll_ok": live_poll_ok,
            "yt_status": yt_status,
        },
    }


def gate_4_secret_hygiene(repo_dir: Path, log_dir: Path) -> dict[str, Any]:
    leaks: list[str] = []

    if log_dir.is_dir():
        for p in log_dir.glob("*.log"):
            try:
                txt = p.read_text(encoding="utf-8", errors="replace")
                if SECRET_PATTERN_RE.search(txt):
                    leaks.append(str(p))
            except OSError:
                pass

    rc_j, out_j, _ = run_cmd(
        ["journalctl", "-u", "artacast-stream", "-u", "artacast-show", "-u", "artacast-postprod", "--since", "-30 min", "--no-pager"],
        timeout=15,
    )
    if rc_j == 0 and SECRET_PATTERN_RE.search(out_j):
        leaks.append("journalctl:artacast-*")

    rc_ps, out_ps, _ = run_cmd(["ps", "-eo", "args"], timeout=10)
    if rc_ps == 0:
        for line in out_ps.splitlines():
            if "ffmpeg" in line and SECRET_PATTERN_RE.search(line):
                leaks.append("ps:ffmpeg_argv")
                break

    agents_py = _resolve_repo_file(
        repo_dir,
        "tools/artacast-live-show/audience_agents.py",
        "artacast-live-show/audience_agents.py",
    )
    silent_swallow = False
    if agents_py.is_file():
        src = agents_py.read_text(encoding="utf-8", errors="replace")
        swallow_re = re.compile(r"except\s+Exception(?:\s+as\s+\w+)?\s*:(?:\s*pass\b|\s*\n\s+pass\b)")
        silent_swallow = bool(swallow_re.search(src))

    return {
        "pass": len(leaks) == 0 and not silent_swallow,
        "detail": {"leaked_sources": leaks, "silent_exception_swallow": silent_swallow},
    }


def gate_5_real_audio_both_voices(e2e_report: dict[str, Any]) -> dict[str, Any]:
    chk = (e2e_report.get("checks") or {}).get("2_real_audio_both_voices") or {}
    det = chk.get("detail") or {}
    ok = (
        bool(chk.get("pass"))
        and int(det.get("host_words") or 0) >= 40
        and int(det.get("guest_words") or 0) >= 40
        and float(det.get("lufs") or -99.0) > -45.0
    )
    return {"pass": ok, "detail": det or "Missing 2_real_audio_both_voices in e2e-report.json"}


def gate_6_show_order(e2e_report: dict[str, Any]) -> dict[str, Any]:
    chk = (e2e_report.get("checks") or {}).get("3_show_order_followed") or {}
    det = chk.get("detail") or {}
    qa_s = float(det.get("qa_duration_s") or 0.0)
    ok = bool(chk.get("pass")) and 150.0 <= qa_s <= 180.0
    return {"pass": ok, "detail": det or "Missing 3_show_order_followed in e2e-report.json"}


def gate_7_live_comments_3_agents(yt_token: str, e2e_report: dict[str, Any]) -> dict[str, Any]:
    chat_id = env("YOUTUBE_LIVE_CHAT_ID")
    if yt_token and chat_id:
        url = (
            "https://www.googleapis.com/youtube/v3/liveChat/messages"
            f"?liveChatId={urllib.parse.quote(chat_id)}&part=snippet,authorDetails&maxResults=200"
        )
        code, data = http_json("GET", url, headers={"Authorization": f"Bearer {yt_token}"})
        if code == 200 and isinstance(data, dict):
            authors = {
                (item.get("authorDetails", {}).get("channelId") or item.get("authorDetails", {}).get("displayName", ""))
                for item in (data.get("items") or [])
            }
            authors.discard("")
            return {"pass": len(authors) >= 3, "detail": {"distinct_commenters": len(authors), "source": "youtube_api"}}

    chk = (e2e_report.get("checks") or {}).get("4_live_comments_3_agents") or {}
    return {"pass": bool(chk.get("pass")), "detail": chk.get("detail") or "Missing YouTube chat data"}


def gate_8_dynamic_qa_and_caner_top(repo_dir: Path, e2e_report: dict[str, Any]) -> dict[str, Any]:
    hardcoded_hits: list[str] = []
    for candidates in (
        ("tools/artacast-live-show/prompts/host_emre.txt", "artacast-live-show/prompts/host_emre.txt"),
        ("tools/artacast-live-show/text_state.py", "artacast-live-show/text_state.py"),
    ):
        p = _resolve_repo_file(repo_dir, *candidates)
        if p.is_file() and re.search(r"\bcaner\b", p.read_text(encoding="utf-8", errors="replace"), re.I):
            hardcoded_hits.append(str(p.relative_to(repo_dir)))

    agents_py = _resolve_repo_file(
        repo_dir,
        "tools/artacast-live-show/audience_agents.py",
        "artacast-live-show/audience_agents.py",
    )
    agents_static_ok = True
    agents_static_detail: dict[str, Any] = {}
    if agents_py.is_file():
        src = agents_py.read_text(encoding="utf-8", errors="replace")
        has_one_vote = bool(re.search(r"max_peer_votes\s*(?::\s*int)?\s*=\s*1\b", src))
        m_handoff = re.search(r"(?:DEFAULT_)?QA_HANDOFF_S\s*=\s*([0-9]+(?:\.[0-9]+)?)", src)
        handoff_val = float(m_handoff.group(1)) if m_handoff else 9999.0
        handoff_ok = handoff_val < 675.0
        agents_static_ok = has_one_vote and handoff_ok
        agents_static_detail = {"max_peer_votes_1": has_one_vote, "qa_handoff_s": handoff_val, "handoff_before_675": handoff_ok}

    base = env("ARTAQUEST_BASE", "https://artaquest.com/wp-json/aquest/v1").rstrip("/")
    room_id = env("ROOM_ID", "artacast-live-01")
    qa_path = env("CASTLIVE_QA_PATH", f"/cast/rooms/{urllib.parse.quote(room_id)}/questions?sort=votes_desc")
    headers = {"Accept": "application/json"}
    tok = env("ARTAQUEST_API_TOKEN")
    if tok:
        headers["Authorization"] = f"Bearer {tok}"

    alt_base = re.sub(r"/aquest/v1$", "/aq/v1", base)
    room_q = urllib.parse.quote(room_id)
    candidate_urls = [
        f"{base}{qa_path}",
        f"{base}/castlive/rooms/{room_q}/questions?sort=votes_desc",
        f"{alt_base}/castlive/rooms/{room_q}/questions?sort=votes_desc",
        f"{alt_base}/cast/rooms/{room_q}/questions?sort=votes_desc",
    ]
    code, data, matched_url = 0, {}, ""
    for url in dict.fromkeys(candidate_urls):
        code, data = http_json("GET", url, headers=headers)
        if code == 200:
            matched_url = url
            break

    qa_ok = False
    qa_detail: Any = {}
    items = data if isinstance(data, list) else (data.get("questions") if isinstance(data, dict) else [])
    if code == 200 and isinstance(items, list) and items:
        ranked = sorted(items, key=lambda q: int(q.get("votes_count", q.get("upvotes", q.get("votes", 0)))), reverse=True)
        top = ranked[0]
        top_votes = int(top.get("votes_count", top.get("upvotes", top.get("votes", 0))))
        sec_votes = int(ranked[1].get("votes_count", ranked[1].get("upvotes", ranked[1].get("votes", 0)))) if len(ranked) > 1 else -1
        blob = f"{top.get('author_handle', '')} {top.get('asker_name', '')} {top.get('author_name', '')}".lower()
        qa_ok = "caner" in blob and top_votes >= 2 and top_votes > sec_votes
        qa_detail = {
            "top_author": blob.strip(),
            "top_votes": top_votes,
            "second_votes": sec_votes,
            "source": "castlive_api",
            "endpoint": matched_url,
        }
    else:
        chk = (e2e_report.get("checks") or {}).get("5_caner_top_voted") or {}
        qa_ok = bool(chk.get("pass"))
        qa_detail = chk.get("detail") or {"http_code": code}

    return {
        "pass": len(hardcoded_hits) == 0 and agents_static_ok and qa_ok,
        "detail": {
            "hardcoded_caner_files": hardcoded_hits,
            "audience_agents_static": agents_static_detail,
            "qa_vote": qa_detail,
        },
    }


def gate_9_autoswitch(e2e_report: dict[str, Any]) -> dict[str, Any]:
    chk = (e2e_report.get("checks") or {}).get("6_host_guest_autoswitch") or {}
    return {"pass": bool(chk.get("pass")), "detail": chk.get("detail") or "Missing 6_host_guest_autoswitch"}


def gate_10_pace_and_sd(rec_dir: Path, since_epoch: float | None, e2e_report: dict[str, Any]) -> dict[str, Any]:
    if since_epoch is None:
        return {"pass": False, "detail": "Cannot verify freshness: --since-epoch unset and e2e_report.started_at missing"}

    pace_files = sorted(
        (p for p in rec_dir.glob("*-pace_report.json") if p.is_file() and p.stat().st_mtime >= since_epoch),
        key=lambda p: p.stat().st_mtime,
        reverse=True,
    ) if rec_dir.is_dir() else []

    if pace_files:
        pr = load_json_file(pace_files[0])
        ov = (pr.get("after") or pr.get("before") or {}).get("overall") or {}
        try:
            mean_wpm = float(ov["mean_wpm"])
            sd_wpm = float(ov["sd_wpm"])
            ok = 120.0 <= mean_wpm <= 176.0 and 29.0 <= sd_wpm <= 39.0
            return {"pass": ok, "detail": {"file": pace_files[0].name, "mean_wpm": mean_wpm, "sd_wpm": sd_wpm}}
        except Exception:
            pass

    chk = (e2e_report.get("checks") or {}).get("7_pace_mean_std_in_range") or {}
    return {"pass": bool(chk.get("pass")), "detail": chk.get("detail") or "Missing fresh pace telemetry"}


def gate_11_captions_and_recording(
    rec_dir: Path,
    since_epoch: float | None,
    e2e_report: dict[str, Any],
) -> tuple[dict[str, Any], bool, bool]:
    if since_epoch is None:
        return {
            "pass": False,
            "detail": "Cannot verify freshness: --since-epoch unset and e2e_report.started_at missing",
        }, False, False

    vtt_ok, rec_ok = False, False
    vtt_det: Any = {}
    rec_det: Any = {}

    if rec_dir.is_dir():
        vtts = sorted(
            (p for p in rec_dir.glob("*-captions.vtt") if p.is_file() and p.stat().st_mtime >= since_epoch),
            key=lambda p: p.stat().st_mtime,
            reverse=True,
        )
        if vtts:
            txt = vtts[0].read_text(encoding="utf-8", errors="replace")
            cues = len(re.findall(r"\d{2}:\d{2}:\d{2}\.\d{3}\s+-->\s+\d{2}:\d{2}:\d{2}\.\d{3}", txt))
            vtt_ok = txt.lstrip().startswith("WEBVTT") and cues >= 10
            vtt_det = {"file": vtts[0].name, "cues": cues}

        recs = sorted(
            (
                p for p in rec_dir.iterdir()
                if p.is_file()
                and p.stat().st_mtime >= since_epoch
                and p.suffix.lower() in (".mp4", ".webm", ".mkv", ".m4a", ".wav")
                and p.stat().st_size > 100_000
            ),
            key=lambda p: p.stat().st_mtime,
            reverse=True,
        )
        if recs:
            rc, out, _ = run_cmd(
                ["ffprobe", "-v", "error", "-print_format", "json", "-show_format", "-show_streams", str(recs[0])],
                timeout=30,
            )
            if rc == 0:
                info = json.loads(out or "{}")
                dur = float((info.get("format") or {}).get("duration") or 0.0)
                has_audio = any(s.get("codec_type") == "audio" for s in (info.get("streams") or []))
                rec_ok = has_audio and dur >= 840.0
                rec_det = {"file": recs[0].name, "duration_s": round(dur, 1), "has_audio": has_audio}

    if not vtt_det:
        c8 = (e2e_report.get("checks") or {}).get("8_captions") or {}
        vtt_ok, vtt_det = bool(c8.get("pass")), c8.get("detail") or "Missing fresh captions"
    if not rec_det:
        c9 = (e2e_report.get("checks") or {}).get("9_recording_saved") or {}
        rec_ok, rec_det = bool(c9.get("pass")), c9.get("detail") or "Missing fresh recording"

    return {"pass": bool(vtt_ok and rec_ok), "detail": {"captions": vtt_det, "recording": rec_det}}, vtt_ok, rec_ok


def gate_12_browser_auth(repo_dir: Path, e2e_report: dict[str, Any], run_browser: bool) -> dict[str, Any]:
    if run_browser:
        script = repo_dir / "tools/artacast-e2e/browser_auth_check.mjs"
        rc, out, err = run_cmd(["node", str(script)], timeout=180)
        try:
            parsed = json.loads(out.strip().splitlines()[-1])
            return {"pass": bool(parsed.get("pass")), "detail": parsed}
        except Exception:
            return {"pass": False, "detail": {"rc": rc, "stderr": scrub(err[-250:])}}

    chk = (e2e_report.get("checks") or {}).get("10_signup_signin_browser") or {}
    return {"pass": bool(chk.get("pass")), "detail": chk.get("detail") or "Missing 10_signup_signin_browser"}


# ── Main ───────────────────────────────────────────────────────────────────────────────────────
def main() -> int:
    ap = argparse.ArgumentParser(description="Artacast Ship-Gate Verifier v3 (PR #142)")
    ap.add_argument("--repo-dir", type=Path, default=Path(__file__).resolve().parent.parent)
    ap.add_argument("--env-file", type=Path, action="append", default=[])
    ap.add_argument("--report-file", type=Path, default=Path(env("E2E_REPORT_FILE", "/var/lib/artacast/e2e-reports/e2e-report.json")))
    ap.add_argument("--recording-dir", type=Path, default=Path(env("RECORDING_DIR", "/var/lib/artacast/recordings")))
    ap.add_argument("--log-dir", type=Path, default=Path(env("ARTACAST_LOG_DIR", "/var/log/artacast")))
    ap.add_argument("--since-epoch", type=float, default=0.0, help="Only accept artifacts with mtime >= this epoch (defaults to e2e_report.started_at)")
    ap.add_argument("--run-browser", action="store_true", help="Execute browser_auth_check.mjs live instead of reading e2e-report.json")
    ap.add_argument("--json-out", type=Path, default=None, help="Optional path to write the JSON summary")
    args = ap.parse_args()

    for ef in args.env_file:
        load_protected_env_file(ef)

    e2e_report = load_json_file(args.report_file)
    since_epoch, since_source = resolve_since_epoch(args.since_epoch, e2e_report)
    yt_token = get_youtube_access_token()

    g1 = gate_1_models_and_resilience(args.repo_dir)
    g2 = gate_2_visual_pipeline(args.repo_dir, args.recording_dir, since_epoch)
    g3 = gate_3_continuity_and_standby(yt_token, e2e_report)
    g4 = gate_4_secret_hygiene(args.repo_dir, args.log_dir)
    g5 = gate_5_real_audio_both_voices(e2e_report)
    g6 = gate_6_show_order(e2e_report)
    g7 = gate_7_live_comments_3_agents(yt_token, e2e_report)
    g8 = gate_8_dynamic_qa_and_caner_top(args.repo_dir, e2e_report)
    g9 = gate_9_autoswitch(e2e_report)
    g10 = gate_10_pace_and_sd(args.recording_dir, since_epoch, e2e_report)
    g11, vtt_ok, rec_ok = gate_11_captions_and_recording(args.recording_dir, since_epoch, e2e_report)
    g12 = gate_12_browser_auth(args.repo_dir, e2e_report, args.run_browser)

    gates = {
        "gate_01_models_and_resilience": g1,
        "gate_02_visual_pipeline": g2,
        "gate_03_continuity_and_standby": g3,
        "gate_04_secret_hygiene": g4,
        "gate_05_real_audio_both_voices": g5,
        "gate_06_show_order": g6,
        "gate_07_live_comments_3_agents": g7,
        "gate_08_dynamic_qa_and_caner_top": g8,
        "gate_09_autoswitch": g9,
        "gate_10_pace_and_sd": g10,
        "gate_11_captions_and_recording": g11,
        "gate_12_browser_auth": g12,
    }

    e2e_checks = {
        "1_stream_live": bool(g1["pass"] and g2["pass"] and g3["pass"]),
        "2_real_audio_both_voices": bool(g1["pass"] and g5["pass"]),
        "3_show_order_followed": bool(g6["pass"]),
        "4_live_comments_3_agents": bool(g7["pass"]),
        "5_caner_top_voted": bool(g8["pass"]),
        "6_host_guest_autoswitch": bool(g9["pass"]),
        "7_pace_mean_std_in_range": bool(g1["pass"] and g10["pass"]),
        "8_captions": bool(g1["pass"] and vtt_ok),
        "9_recording_saved": bool(g2["pass"] and g3["pass"] and rec_ok),
        "10_signup_signin_browser": bool(g12["pass"]),
    }

    all_pass = all(g["pass"] for g in gates.values()) and all(e2e_checks.values())
    summary = {
        "checked_at": datetime.now(timezone.utc).isoformat(),
        "since_epoch": since_epoch,
        "since_epoch_source": since_source,
        "status": "PASS" if all_pass else "FAIL",
        "gates_passed": sum(1 for g in gates.values() if g["pass"]),
        "gates_total": len(gates),
        "e2e_passed": sum(1 for ok in e2e_checks.values() if ok),
        "e2e_total": len(e2e_checks),
        "e2e_checks": e2e_checks,
        "gates": gates,
    }

    for name, res in gates.items():
        tag = "PASS" if res["pass"] else "FAIL"
        print(f"[{tag}] {name}", file=sys.stderr)
    print(
        f"\nOVERALL: {summary['status']} "
        f"(gates {summary['gates_passed']}/{summary['gates_total']}, "
        f"e2e {summary['e2e_passed']}/{summary['e2e_total']})",
        file=sys.stderr,
    )

    payload = json.dumps(summary, indent=2)
    if args.json_out:
        args.json_out.parent.mkdir(parents=True, exist_ok=True)
        args.json_out.write_text(payload, encoding="utf-8")
    print(payload)
    return 0 if all_pass else 1


if __name__ == "__main__":
    sys.exit(main())
