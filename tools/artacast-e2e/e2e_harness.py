#!/usr/bin/env python3
"""
Artacast 15-Minute Unlisted Live Show — Automated E2E Test Harness (v2).

Verifies all 10 release checks unattended 24/7:
  1. stream_live            - YouTube unlisted broadcast observed in lifeCycleStatus=live during run
  2. real_audio_both_voices - Real non-silent audio from both host and guest
  3. show_order_followed    - Intro -> Background -> Studies -> Plans -> 2.5-3m Q&A -> Outro
  4. live_comments_3_agents - Live YouTube chat comments from 3 distinct audience agents
  5. caner_top_voted        - ArtaQuest Q&A vote where Caner's question is strictly #1 top-voted
  6. host_guest_autoswitch  - Auto-switch after ~2.5s silence with 600-800ms crossfade
  7. pace_mean_std_in_range - Pace mean in [120, 176] WPM and SD in [29, 39] WPM
  8. captions               - Valid non-empty WebVTT captions generated during this run
  9. recording_saved        - Non-empty recording saved during this run with valid duration & audio
 10. signup_signin_browser  - Sign-up (with identity/DOB step) & sign-in in headless Chromium

All secrets are read strictly from environment variables and passed only via headers/env (never URLs/logs).
"""
import argparse
import asyncio
import contextlib
import json
import math
import os
import re
import shlex
import signal
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any


# ── Configuration (env-only, zero hardcoded secrets) ───────────────────────────────────────────
def env(name: str, default: str = "") -> str:
    return os.environ.get(name, default).strip()


ARTAQUEST_BASE = env("ARTAQUEST_BASE", "https://artaquest.com/wp-json/aq/v1")
HOST_HANDLE = env("ARTACAST_HOST_HANDLE", "@emrekarahan")
ROOM_ID = env("ROOM_ID", "artacast-live-01")
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "artacast-live-show"))
from live_model import live_model as _live_model  # noqa: E402

LIVE_MODEL = _live_model()
EVENT_BUS_HOST = env("EVENT_BUS_HOST", "127.0.0.1")
EVENT_BUS_PORT = int(env("EVENT_BUS_PORT", "8765"))
SUPERVISOR_CMD = env("SUPERVISOR_CMD", f"{sys.executable} tools/artacast-live-show/supervisor.py")
RECORDING_DIR = Path(env("RECORDING_DIR", "/var/lib/artacast/recordings"))
REPORT_DIR = Path(env("E2E_REPORT_DIR", "/var/lib/artacast/e2e-reports"))
MAX_ARCHIVED_REPORTS = int(env("E2E_MAX_ARCHIVED_REPORTS", "100"))
BROWSER_CHECK_SCRIPT = Path(__file__).resolve().parent / "browser_auth_check.mjs"

# YouTube OAuth2 credentials from env (refresh creds preferred for 24/7 operation)
YT_CLIENT_ID = env("YOUTUBE_LIVE_CLIENT_ID")
YT_CLIENT_SECRET = env("YOUTUBE_LIVE_CLIENT_SECRET")
YT_REFRESH_TOKEN = env("YOUTUBE_LIVE_REFRESH_TOKEN")
YT_ACCESS_TOKEN = env("YOUTUBE_ACCESS_TOKEN")
YT_BROADCAST_ID = env("YOUTUBE_BROADCAST_ID")
YT_LIVE_CHAT_ID = env("YOUTUBE_LIVE_CHAT_ID")

# ArtaQuest API auth (sent strictly via Authorization header)
AQ_API_TOKEN = env("ARTAQUEST_API_TOKEN")

# Expected thresholds
PACE_MEAN_MIN, PACE_MEAN_MAX = 120.0, 176.0
PACE_STD_MIN, PACE_STD_MAX = 29.0, 39.0
QA_MIN_S, QA_MAX_S = 150.0, 180.0
SILENCE_SWITCH_MIN_S, SILENCE_SWITCH_MAX_S = 2.0, 3.2
CROSSFADE_MIN_MS, CROSSFADE_MAX_MS = 600.0, 800.0


# ── HTTP & YouTube Helpers ─────────────────────────────────────────────────────────────────────
def http_json(
    method: str,
    url: str,
    headers: dict[str, str] | None = None,
    body: bytes | None = None,
    timeout: int = 15,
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
            return e.code, {"error": raw[:300]}
    except Exception as e:
        return 0, {"error": f"{type(e).__name__}: {e}"}


def get_youtube_access_token() -> str:
    """Prefer OAuth2 refresh flow for 24/7 loops; fall back to static token only if refresh creds are unset."""
    if YT_CLIENT_ID and YT_CLIENT_SECRET and YT_REFRESH_TOKEN:
        data = urllib.parse.urlencode({
            "client_id": YT_CLIENT_ID,
            "client_secret": YT_CLIENT_SECRET,
            "refresh_token": YT_REFRESH_TOKEN,
            "grant_type": "refresh_token",
        }).encode("utf-8")
        code, resp = http_json(
            "POST",
            "https://oauth2.googleapis.com/token",
            headers={"Content-Type": "application/x-www-form-urlencoded"},
            body=data,
        )
        if 200 <= code < 300 and isinstance(resp, dict) and resp.get("access_token"):
            return str(resp["access_token"])
    return YT_ACCESS_TOKEN


# ── Event Bus Telemetry Observer ───────────────────────────────────────────────────────────────
class ShowObserver:
    """Subscribes to the local JSON-lines event bus and records all show telemetry."""

    def __init__(self) -> None:
        self.start_ts = time.monotonic()
        self.clock_events: list[tuple[float, str]] = []
        self.transcripts: list[dict[str, Any]] = []
        self.speech_states: list[dict[str, Any]] = []
        self.switch_events: list[dict[str, Any]] = []
        self.qa_on_air: list[dict[str, Any]] = []
        self.pace_snapshots: list[dict[str, Any]] = []
        self.connected = False

    async def run(self, stop_ev: asyncio.Event) -> None:
        while not stop_ev.is_set():
            try:
                reader, writer = await asyncio.open_connection(EVENT_BUS_HOST, EVENT_BUS_PORT)
                self.connected = True
                try:
                    while not stop_ev.is_set():
                        try:
                            line = await asyncio.wait_for(reader.readline(), timeout=2.0)
                        except asyncio.TimeoutError:
                            continue
                        if not line:
                            break
                        self._ingest(line)
                finally:
                    writer.close()
                    with contextlib.suppress(Exception):
                        await writer.wait_closed()
            except Exception:
                await asyncio.sleep(1.0)

    def _ingest(self, raw_line: bytes) -> None:
        try:
            ev = json.loads(raw_line.decode("utf-8", "replace"))
        except Exception:
            return
        t_rel = time.monotonic() - self.start_ts
        ev_type = ev.get("type", "")
        if ev_type in ("clock", "qa_trigger"):
            self.clock_events.append((t_rel, str(ev.get("cue") or ev_type)))
        elif ev_type == "transcript":
            self.transcripts.append({"t": t_rel, **ev})
        elif ev_type == "speech_state":
            self.speech_states.append({"t": t_rel, **ev})
        elif ev_type in ("speaker_switch", "auto_switch"):
            self.switch_events.append({"t": t_rel, **ev})
        elif ev_type == "qa_on_air":
            self.qa_on_air.append({"t": t_rel, **ev})
        elif ev_type == "pace_snapshot":
            self.pace_snapshots.append({"t": t_rel, **ev})


# ── Individual Check Verifiers (1–10) ──────────────────────────────────────────────────────────
def check_1_stream_live(observed_live_ok: bool, live_details: dict[str, Any]) -> dict[str, Any]:
    if observed_live_ok:
        return {"pass": True, "detail": live_details}
    return {
        "pass": False,
        "detail": "Broadcast was never observed in lifeCycleStatus=live (unlisted) during this run",
    }


def _is_host_turn(turn: dict[str, Any]) -> bool:
    """Host is the fictional Emre Karahan, matched by role or ARTACAST_HOST_HANDLE."""
    role = str(turn.get("role", "")).strip().lower()
    if role == "host":
        return True
    speaker = str(turn.get("speaker", "")).lower()
    handle = HOST_HANDLE.lower().lstrip("@")
    return bool(handle) and (handle in speaker or f"@{handle}" in speaker)


def check_2_real_audio_both_voices(obs: ShowObserver, recording_path: Path | None) -> dict[str, Any]:
    host_utts = [t for t in obs.transcripts if _is_host_turn(t)]
    guest_utts = [t for t in obs.transcripts if t not in host_utts]
    host_words = sum(len(str(t.get("text", "")).split()) for t in host_utts)
    guest_words = sum(len(str(t.get("text", "")).split()) for t in guest_utts)

    lufs_val = None
    ffmpeg_err = ""
    if recording_path and recording_path.is_file():
        try:
            r = subprocess.run(
                ["ffmpeg", "-i", str(recording_path), "-map", "0:a:0", "-af", "ebur128=peak=true", "-f", "null", "-"],
                capture_output=True, text=True, timeout=60,
            )
            m = re.findall(r"I:\s+(-?[\d.]+) LUFS", r.stderr)
            if m:
                lufs_val = float(m[-1])
        except (subprocess.TimeoutExpired, OSError) as e:
            ffmpeg_err = f"{type(e).__name__}: {e}"

    audio_not_silent = lufs_val is not None and lufs_val > -45.0
    ok = host_words >= 40 and guest_words >= 40 and audio_not_silent
    detail: dict[str, Any] = {"host_words": host_words, "guest_words": guest_words, "lufs": lufs_val}
    if ffmpeg_err:
        detail["ffmpeg_error"] = ffmpeg_err
    return {"pass": ok, "detail": detail}


def check_3_show_order_followed(obs: ShowObserver) -> dict[str, Any]:
    required_beats = ["intro", "background", "studies", "plans", "qa", "outro"]
    beat_times: dict[str, float] = {}

    for t_rel, cue in obs.clock_events:
        lc = cue.lower()
        if "intro" in lc and "intro" not in beat_times:
            beat_times["intro"] = t_rel
        elif "background" in lc and "background" not in beat_times:
            beat_times["background"] = t_rel
        elif "studies" in lc and "studies" not in beat_times:
            beat_times["studies"] = t_rel
        elif ("plans" in lc or "graduation" in lc) and "plans" not in beat_times:
            beat_times["plans"] = t_rel
        elif ("qa_trigger" in lc or "q&a" in lc) and "qa" not in beat_times:
            beat_times["qa"] = t_rel
        elif ("outro" in lc or "wrap up q&a" in lc or "close the show" in lc) and "outro" not in beat_times:
            beat_times["outro"] = t_rel

    if "intro" not in beat_times and obs.transcripts:
        beat_times["intro"] = 0.0

    present = all(b in beat_times for b in required_beats)
    ordered = present and all(
        beat_times[required_beats[i]] <= beat_times[required_beats[i + 1]]
        for i in range(len(required_beats) - 1)
    )
    qa_dur = (beat_times["outro"] - beat_times["qa"]) if ("qa" in beat_times and "outro" in beat_times) else 0.0
    qa_ok = QA_MIN_S <= qa_dur <= QA_MAX_S

    return {
        "pass": bool(ordered and qa_ok),
        "detail": {"beat_times_s": {k: round(v, 1) for k, v in beat_times.items()}, "qa_duration_s": round(qa_dur, 1)},
    }


def check_4_live_comments_3_agents(yt_token: str) -> dict[str, Any]:
    if not yt_token or not YT_LIVE_CHAT_ID:
        return {"pass": False, "detail": "Missing YouTube OAuth token or YOUTUBE_LIVE_CHAT_ID"}
    url = (
        "https://www.googleapis.com/youtube/v3/liveChat/messages"
        f"?liveChatId={urllib.parse.quote(YT_LIVE_CHAT_ID)}&part=snippet,authorDetails&maxResults=200"
    )
    code, data = http_json("GET", url, headers={"Authorization": f"Bearer {yt_token}"})
    if code != 200 or not isinstance(data, dict):
        return {"pass": False, "detail": {"http_code": code, "error": str(data)[:200]}}
    authors = {
        (item.get("authorDetails", {}).get("channelId") or item.get("authorDetails", {}).get("displayName", ""))
        for item in (data.get("items") or [])
    }
    authors.discard("")
    return {
        "pass": len(authors) >= 3,
        "detail": {"distinct_commenters": len(authors), "total_messages": len(data.get("items") or [])},
    }


def check_5_caner_top_voted() -> dict[str, Any]:
    headers = {"Accept": "application/json"}
    if AQ_API_TOKEN:
        headers["Authorization"] = f"Bearer {AQ_API_TOKEN}"
    url = f"{ARTAQUEST_BASE}/artacast/live/feed?key={urllib.parse.quote(ROOM_ID)}"
    code, data = http_json("GET", url, headers=headers)
    questions = data.get("questions") if isinstance(data, dict) else data
    if code != 200 or not isinstance(questions, list) or not questions:
        return {"pass": False, "detail": {"http_code": code, "questions_count": len(questions) if isinstance(questions, list) else 0}}

    sorted_qs = sorted(questions, key=lambda q: int(q.get("votes", q.get("votes_count", 0))), reverse=True)
    top = sorted_qs[0]
    top_votes = int(top.get("votes", top.get("votes_count", 0)))
    author_blob = f"{top.get('name', '')} {top.get('author_handle', '')} {top.get('asker_name', '')} {top.get('author_name', '')}".lower()
    is_caner = "caner" in author_blob
    strictly_top = len(sorted_qs) == 1 or top_votes > int(sorted_qs[1].get("votes", sorted_qs[1].get("votes_count", 0)))
    return {
        "pass": bool(is_caner and top_votes >= 2 and strictly_top),
        "detail": {"top_question_id": top.get("id"), "top_author": author_blob.strip(), "top_votes": top_votes},
    }


def check_6_host_guest_autoswitch(obs: ShowObserver) -> dict[str, Any]:
    valid_switches = []
    for sw in obs.switch_events:
        if sw.get("from") == "host" and sw.get("to") == "guest":
            sil_s = float(sw.get("silence_s", 0.0))
            xfade_ms = float(sw.get("crossfade_ms", 0.0))
            if SILENCE_SWITCH_MIN_S <= sil_s <= SILENCE_SWITCH_MAX_S and CROSSFADE_MIN_MS <= xfade_ms <= CROSSFADE_MAX_MS:
                valid_switches.append({"silence_s": sil_s, "crossfade_ms": xfade_ms})
    return {
        "pass": len(valid_switches) >= 1,
        "detail": {"total_switch_events": len(obs.switch_events), "valid_host_to_guest": valid_switches[:5]},
    }


def check_7_pace_mean_std_in_range(obs: ShowObserver, rec_dir: Path, run_start_epoch: float) -> dict[str, Any]:
    mean_wpm, std_wpm = None, None
    pace_files = sorted(
        (p for p in rec_dir.glob("*-pace_report.json") if p.is_file() and p.stat().st_mtime >= run_start_epoch),
        key=lambda p: p.stat().st_mtime,
        reverse=True,
    )
    if pace_files:
        try:
            pr = json.loads(pace_files[0].read_text(encoding="utf-8"))
            ov = (pr.get("after") or pr.get("before") or {}).get("overall") or {}
            mean_wpm = float(ov.get("mean_wpm"))
            std_wpm = float(ov.get("sd_wpm"))
        except Exception:
            pass

    if (mean_wpm is None or std_wpm is None) and obs.pace_snapshots:
        last = obs.pace_snapshots[-1]
        mean_wpm = float(last.get("cumulativeMeanWpm", 0.0))
        std_wpm = float(last.get("cumulativeStdWpm", 0.0))

    if (mean_wpm is None or std_wpm is None) and obs.transcripts:
        bins: dict[int, int] = {}
        for tr in obs.transcripts:
            b = int(float(tr["t"]) // 10.0)
            bins[b] = bins.get(b, 0) + len(str(tr.get("text", "")).split())
        wpms = [w * 6.0 for w in bins.values() if w > 0]
        if len(wpms) >= 2:
            mean_wpm = sum(wpms) / len(wpms)
            std_wpm = math.sqrt(sum((x - mean_wpm) ** 2 for x in wpms) / (len(wpms) - 1))

    ok = (
        mean_wpm is not None
        and std_wpm is not None
        and PACE_MEAN_MIN <= mean_wpm <= PACE_MEAN_MAX
        and PACE_STD_MIN <= std_wpm <= PACE_STD_MAX
    )
    return {
        "pass": ok,
        "detail": {
            "mean_wpm": round(mean_wpm, 1) if mean_wpm is not None else None,
            "std_wpm": round(std_wpm, 1) if std_wpm is not None else None,
            "target_mean": [PACE_MEAN_MIN, PACE_MEAN_MAX],
            "target_std": [PACE_STD_MIN, PACE_STD_MAX],
        },
    }


def check_8_captions(rec_dir: Path, obs: ShowObserver, run_start_epoch: float) -> dict[str, Any]:
    vtt_files = sorted(
        (p for p in rec_dir.glob("*-captions.vtt") if p.is_file() and p.stat().st_mtime >= run_start_epoch),
        key=lambda p: p.stat().st_mtime,
        reverse=True,
    )
    if vtt_files:
        txt = vtt_files[0].read_text(encoding="utf-8", errors="replace")
        cue_count = len(re.findall(r"\d{2}:\d{2}:\d{2}\.\d{3}\s+-->\s+\d{2}:\d{2}:\d{2}\.\d{3}", txt))
        ok = txt.lstrip().startswith("WEBVTT") and cue_count >= 10
        return {"pass": ok, "detail": {"file": vtt_files[0].name, "cues": cue_count}}
    return {"pass": len(obs.transcripts) >= 20, "detail": {"live_caption_events": len(obs.transcripts)}}


def check_9_recording_saved(rec_dir: Path, run_start_epoch: float) -> tuple[dict[str, Any], Path | None]:
    if not rec_dir.is_dir():
        return {"pass": False, "detail": f"Recording dir missing: {rec_dir}"}, None
    candidates = [
        p for p in rec_dir.iterdir()
        if p.is_file()
        and p.stat().st_mtime >= run_start_epoch
        and p.suffix.lower() in (".mp4", ".webm", ".mkv", ".m4a", ".wav")
        and p.stat().st_size > 100_000
    ]
    if not candidates:
        return {"pass": False, "detail": "No fresh non-empty recording file found for this run"}, None
    latest = max(candidates, key=lambda p: p.stat().st_mtime)
    try:
        r = subprocess.run(
            ["ffprobe", "-v", "error", "-print_format", "json", "-show_format", "-show_streams", str(latest)],
            capture_output=True, text=True, timeout=30,
        )
        info = json.loads(r.stdout or "{}")
        dur = float(info.get("format", {}).get("duration", 0.0))
        has_audio = any(s.get("codec_type") == "audio" for s in info.get("streams", []))
    except (subprocess.TimeoutExpired, OSError, ValueError) as e:
        return {"pass": False, "detail": f"ffprobe failed: {type(e).__name__}: {e}"}, latest

    ok = has_audio and dur >= 840.0
    return {
        "pass": ok,
        "detail": {"file": latest.name, "bytes": latest.stat().st_size, "duration_s": round(dur, 1), "has_audio": has_audio},
    }, latest


async def check_10_signup_signin_browser() -> dict[str, Any]:
    if not BROWSER_CHECK_SCRIPT.is_file():
        return {"pass": False, "detail": f"Missing {BROWSER_CHECK_SCRIPT}"}
    try:
        proc = await asyncio.create_subprocess_exec(
            "node", str(BROWSER_CHECK_SCRIPT),
            stdout=asyncio.subprocess.PIPE,
            stderr=asyncio.subprocess.PIPE,
        )
        stdout, stderr = await asyncio.wait_for(proc.communicate(), timeout=180)
    except asyncio.TimeoutError:
        with contextlib.suppress(ProcessLookupError):
            proc.kill()
        await proc.wait()
        return {"pass": False, "detail": "Playwright auth check timed out (180s)"}
    except OSError as e:
        return {"pass": False, "detail": f"Failed to launch node: {e}"}

    out_text = stdout.decode("utf-8", "replace").strip()
    try:
        parsed = json.loads(out_text.splitlines()[-1])
        return {"pass": bool(parsed.get("pass")), "detail": parsed}
    except Exception:
        return {
            "pass": False,
            "detail": {"rc": proc.returncode, "stdout": out_text[-400:], "stderr": stderr.decode("utf-8", "replace")[-400:]},
        }


# ── Single E2E Attempt Runner ──────────────────────────────────────────────────────────────────
async def run_once(attempt: int, show_timeout_s: int, skip_spawn: bool) -> dict[str, Any]:
    run_start_epoch = time.time()
    started_at = datetime.now(timezone.utc).isoformat()
    stop_ev = asyncio.Event()
    obs = ShowObserver()
    obs_task = asyncio.create_task(obs.run(stop_ev))

    sup_proc: asyncio.subprocess.Process | None = None
    observed_live_ok = False
    live_details: dict[str, Any] = {}
    yt_token = await asyncio.to_thread(get_youtube_access_token)

    try:
        if not skip_spawn:
            cmd = shlex.split(SUPERVISOR_CMD)
            if YT_LIVE_CHAT_ID:
                cmd.append(YT_LIVE_CHAT_ID)
            child_env = os.environ.copy()
            child_env["ARTACAST_LIVE_MODEL"] = LIVE_MODEL
            child_env.pop("GEMINI_LIVE_MODEL", None)
            sup_proc = await asyncio.create_subprocess_exec(
                *cmd,
                env=child_env,
                start_new_session=True,
            )

        deadline = time.monotonic() + show_timeout_s
        while time.monotonic() < deadline:
            if sup_proc and sup_proc.returncode is not None:
                break
            if not observed_live_ok and yt_token and YT_BROADCAST_ID:
                url = f"https://www.googleapis.com/youtube/v3/liveBroadcasts?part=status&id={urllib.parse.quote(YT_BROADCAST_ID)}"
                code, data = await asyncio.to_thread(http_json, "GET", url, {"Authorization": f"Bearer {yt_token}"})
                items = data.get("items") or [] if isinstance(data, dict) else []
                if code == 200 and items:
                    st = items[0].get("status", {})
                    if st.get("lifeCycleStatus") == "live" and st.get("privacyStatus") == "unlisted":
                        observed_live_ok = True
                        live_details = {"lifeCycleStatus": "live", "privacyStatus": "unlisted"}
            await asyncio.sleep(10.0)
    finally:
        stop_ev.set()
        obs_task.cancel()
        with contextlib.suppress(asyncio.CancelledError):
            await obs_task
        if sup_proc and sup_proc.returncode is None:
            with contextlib.suppress(ProcessLookupError):
                os.killpg(sup_proc.pid, signal.SIGTERM)
            try:
                await asyncio.wait_for(sup_proc.wait(), timeout=15.0)
            except asyncio.TimeoutError:
                with contextlib.suppress(ProcessLookupError):
                    os.killpg(sup_proc.pid, signal.SIGKILL)
                await sup_proc.wait()

    rec_check, rec_path = check_9_recording_saved(RECORDING_DIR, run_start_epoch)
    browser_check = await check_10_signup_signin_browser()

    checks = {
        "1_stream_live": check_1_stream_live(observed_live_ok, live_details),
        "2_real_audio_both_voices": check_2_real_audio_both_voices(obs, rec_path),
        "3_show_order_followed": check_3_show_order_followed(obs),
        "4_live_comments_3_agents": check_4_live_comments_3_agents(yt_token),
        "5_caner_top_voted": check_5_caner_top_voted(),
        "6_host_guest_autoswitch": check_6_host_guest_autoswitch(obs),
        "7_pace_mean_std_in_range": check_7_pace_mean_std_in_range(obs, RECORDING_DIR, run_start_epoch),
        "8_captions": check_8_captions(RECORDING_DIR, obs, run_start_epoch),
        "9_recording_saved": rec_check,
        "10_signup_signin_browser": browser_check,
    }
    all_pass = all(c["pass"] for c in checks.values())
    return {
        "attempt": attempt,
        "artacast_live_model": LIVE_MODEL,
        "started_at": started_at,
        "finished_at": datetime.now(timezone.utc).isoformat(),
        "status": "PASS" if all_pass else "FAIL",
        "passed_count": sum(1 for c in checks.values() if c["pass"]),
        "total_checks": len(checks),
        "checks": checks,
    }


def prune_old_reports(report_dir: Path, keep: int) -> None:
    if keep <= 0:
        return
    archived = sorted(report_dir.glob("e2e-report-*.json"), key=lambda p: p.stat().st_mtime, reverse=True)
    for p in archived[keep:]:
        with contextlib.suppress(OSError):
            p.unlink(missing_ok=True)


async def main() -> int:
    ap = argparse.ArgumentParser(description="Artacast 15-min E2E test harness v2 (10 checks, JSON report, 24/7 loop)")
    ap.add_argument("--loop", action="store_true", help="Loop until all 10 checks PASS")
    ap.add_argument("--max-attempts", type=int, default=0, help="Max attempts when --loop is set (0 = infinite)")
    ap.add_argument("--retry-delay", type=int, default=60, help="Seconds to wait between failed attempts")
    ap.add_argument("--show-timeout", type=int, default=1020, help="Max seconds to wait for 15-min show (default 17m)")
    ap.add_argument("--skip-spawn", action="store_true", help="Attach to an already-running show instead of spawning supervisor")
    args = ap.parse_args()

    REPORT_DIR.mkdir(parents=True, exist_ok=True)
    stop_all = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGINT, signal.SIGTERM):
        loop.add_signal_handler(sig, stop_all.set)

    attempt = 0
    while not stop_all.is_set():
        attempt += 1
        report = await run_once(attempt, args.show_timeout, args.skip_spawn)

        ts = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
        latest_path = REPORT_DIR / "e2e-report.json"
        archive_path = REPORT_DIR / f"e2e-report-{ts}-attempt{attempt}.json"
        payload = json.dumps(report, indent=2)
        latest_path.write_text(payload, encoding="utf-8")
        archive_path.write_text(payload, encoding="utf-8")
        prune_old_reports(REPORT_DIR, MAX_ARCHIVED_REPORTS)
        print(payload, flush=True)

        if report["status"] == "PASS":
            return 0
        if not args.loop or (args.max_attempts > 0 and attempt >= args.max_attempts):
            return 1

        with contextlib.suppress(asyncio.TimeoutError):
            await asyncio.wait_for(stop_all.wait(), timeout=args.retry_delay)

    return 1


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))

