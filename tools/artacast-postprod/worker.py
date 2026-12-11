#!/usr/bin/env python3
"""
Artacast 24/7 CPU-only post-production worker v2 (Azure VM: artacast-relay).
- Polls WordPress CastPostQueue (/wp-json/aquest/v1/cast/post/claim)
- Sends periodic /heartbeat pings every 5 minutes during long ffmpeg/upload runs
- Renders CPU-only 720p30 CFR + -14 LUFS master via atomic .tmp.mp4 rename
- Calls Google AI Studio (gemini-4-hydrogen) with x-goog-api-key header (never in URL)
- Computes PR #140 pace telemetry (mean WPM, 10s-bin SD WPM, green/engaging zones)
- Streams MP4 upload to YouTube (UNLISTED) in 8 MiB chunks and checkpoints yt_video_id
- Attaches WebVTT captions idempotently (capped cleanly at <= 480 KB on cue boundaries)
- Scrubs all secrets from error logs; safe to run unattended 24/7.
"""

import json
import logging
import math
import os
import re
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "artacast-live-show"))
from live_model import live_model

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    stream=sys.stdout,
)
log = logging.getLogger("artacast-postprod")

# Paths have defaults. Secrets are read when used, never at import.
RECORDINGS_DIR = Path(os.environ.get("ARTACAST_RECORDINGS_DIR", "/var/lib/artacast/recordings")).resolve()
WORK_DIR = Path(os.environ.get("ARTACAST_WORK_DIR", "/var/lib/artacast/work")).resolve()
POLL_SECONDS = int(os.environ.get("ARTACAST_POLL_SECONDS", "15"))
HEARTBEAT_SECONDS = int(os.environ.get("ARTACAST_HEARTBEAT_SECONDS", "300"))
UPLOAD_CHUNK_BYTES = 8 * 1024 * 1024  # 8 MiB streaming chunks (multiple of 256 KiB)
MAX_VTT_BYTES = 480_000
CAST_PREFIX = "/wp-json/aquest/v1/cast"


def _need(name: str) -> str:
    val = os.environ.get(name, "").strip()
    if not val:
        raise RuntimeError(f"{name} must be set")
    return val


def wp_base() -> str:
    return _need("WP_BASE_URL").rstrip("/")


def relay_token() -> str:
    return _need("ARTACAST_RELAY_TOKEN")


def gemini_api_key() -> str:
    return _need("GEMINI_API_KEY")


def postprod_model() -> str:
    return os.environ.get("GEMINI_POSTPROD_MODEL", "gemini-4-hydrogen").strip() or "gemini-4-hydrogen"


def scrub_secrets(text: str) -> str:
    for name in (
        "ARTACAST_RELAY_TOKEN",
        "GEMINI_API_KEY",
        "YOUTUBE_CLIENT_ID",
        "YOUTUBE_CLIENT_SECRET",
        "YOUTUBE_REFRESH_TOKEN",
    ):
        secret = os.environ.get(name, "").strip()
        if secret:
            text = text.replace(secret, "[REDACTED]")
    return text


def resume_offset_from_308(headers, sent_offset: int) -> int:
    """Byte to send next after YouTube's 308 Resume Incomplete.

    The Range header is ``bytes=START-END`` and END is the last byte stored.
    The next offset is END+1. When Range is missing, stay at ``sent_offset``
    so the chunk is retried instead of skipped.
    """
    raw = ""
    if headers is not None:
        raw = str(headers.get("Range") or headers.get("range") or "")
    match = re.search(r"bytes\s*=\s*(\d+)\s*-\s*(\d+)", raw)
    if not match:
        return sent_offset
    nxt = int(match.group(2)) + 1
    if nxt < sent_offset:
        return sent_offset
    return nxt


def http_json(
    url: str,
    method: str = "GET",
    body: Optional[Dict[str, Any]] = None,
    headers: Optional[Dict[str, str]] = None,
    timeout: int = 60,
) -> Dict[str, Any]:
    hdrs = {"Accept": "application/json", **(headers or {})}
    data = None
    if body is not None:
        data = json.dumps(body).encode("utf-8")
        hdrs["Content-Type"] = "application/json; charset=utf-8"
    req = urllib.request.Request(url, data=data, headers=hdrs, method=method)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read(4_000_000).decode("utf-8", errors="replace")
            return json.loads(raw) if raw.strip() else {}
    except urllib.error.HTTPError as e:
        err_body = e.read(1024).decode("utf-8", errors="replace")
        raise RuntimeError(scrub_secrets(f"HTTP {e.code} {url}: {err_body}")) from None
    except Exception as e:
        raise RuntimeError(scrub_secrets(f"Request failed {url}: {type(e).__name__}: {e}")) from None


def wp_post(path: str, body: Dict[str, Any]) -> Dict[str, Any]:
    return http_json(
        f"{wp_base()}{CAST_PREFIX}{path}",
        method="POST",
        body=body,
        headers={"Authorization": f"Bearer {relay_token()}"},
        timeout=30,
    )


class LeaseHeartbeat:
    """Extends the job lease in the background during long ffmpeg/upload runs."""

    def __init__(self, job_id: int, claim_token: str) -> None:
        self.job_id = job_id
        self.claim_token = claim_token
        self._stop = threading.Event()
        self._thread = threading.Thread(target=self._run, daemon=True)

    def start(self) -> None:
        self._thread.start()

    def stop(self) -> None:
        self._stop.set()
        self._thread.join(timeout=5)

    def _run(self) -> None:
        while not self._stop.wait(HEARTBEAT_SECONDS):
            try:
                wp_post("/post/heartbeat", {"job_id": self.job_id, "claim_token": self.claim_token})
                log.info("Heartbeat extended lease for job=%d", self.job_id)
            except Exception as exc:
                log.warning("Heartbeat failed for job=%d: %s", self.job_id, scrub_secrets(str(exc)))


def safe_resolve_in(base: Path, filename: str) -> Path:
    cand = (base / os.path.basename(filename)).resolve()
    if not cand.is_relative_to(base):
        raise ValueError(f"Path escapes base dir: {filename}")
    return cand


def find_episode_files(request_id: int, payload: Dict[str, Any]) -> Tuple[Path, Path]:
    rec_name = str(payload.get("recording_file") or f"ep-{request_id}.mp4")
    tr_name = str(payload.get("transcript_file") or f"ep-{request_id}.jsonl")
    rec = safe_resolve_in(RECORDINGS_DIR, rec_name)
    if not rec.exists():
        for ext in (".mp4", ".mkv", ".webm"):
            cand = safe_resolve_in(RECORDINGS_DIR, f"ep-{request_id}{ext}")
            if cand.exists():
                rec = cand
                break
    tr = safe_resolve_in(RECORDINGS_DIR, tr_name)
    raw_url = str(payload.get("raw_url") or "")
    if not rec.exists() and raw_url.startswith("https://") and not any(q in raw_url.lower() for q in ("key=", "token=", "sig=")):
        rec.parent.mkdir(parents=True, exist_ok=True)
        req = urllib.request.Request(raw_url, headers={"User-Agent": "artacast-postprod"})
        with urllib.request.urlopen(req, timeout=180) as resp, rec.open("wb") as out:
            while True:
                chunk = resp.read(1024 * 1024)
                if not chunk:
                    break
                out.write(chunk)
    if not rec.exists():
        raise FileNotFoundError(f"Recording not found: {rec.name}")
    if not tr.exists():
        raise FileNotFoundError(f"Transcript not found: {tr.name}")
    return rec, tr


def load_transcript_cues(transcript_path: Path) -> List[Dict[str, Any]]:
    cues: List[Dict[str, Any]] = []
    with transcript_path.open("r", encoding="utf-8") as f:
        for line in f:
            line = line.strip()
            if not line:
                continue
            item = json.loads(line)
            text = str(item.get("text", "")).strip()
            if text:
                cues.append(
                    {
                        "start": max(0.0, float(item.get("start", 0.0))),
                        "end": max(0.0, float(item.get("end", 0.0))),
                        "speaker": str(item.get("speaker", "")).strip(),
                        "text": text,
                    }
                )
    return cues


def compute_pace_summary(cues: List[Dict[str, Any]]) -> Dict[str, Any]:
    """Compute PR #140 pace telemetry: mean WPM (green 120-176) and 10s-bin SD (engaging 29-39)."""
    bins: Dict[int, int] = {}
    total_words = 0
    max_end = 0.0
    for c in cues:
        words = len(c["text"].split())
        total_words += words
        max_end = max(max_end, c["end"], c["start"])
        b = int(c["start"] // 10.0)
        bins[b] = bins.get(b, 0) + words
    wpms = [w * 6.0 for w in bins.values() if w > 0]
    mean_wpm = round(sum(wpms) / len(wpms), 1) if wpms else 0.0
    sd_wpm = (
        round(math.sqrt(sum((x - mean_wpm) ** 2 for x in wpms) / (len(wpms) - 1)), 1)
        if len(wpms) >= 2
        else 0.0
    )
    return {
        "total_words": total_words,
        "duration_s": round(max_end, 1),
        "mean_wpm": mean_wpm,
        "sd_wpm": sd_wpm,
        "in_green_zone": 120.0 <= mean_wpm <= 176.0,
        "in_engaging_sd": 29.0 <= sd_wpm <= 39.0,
        "live_model": live_model(),
    }


def fmt_vtt_ts(sec: float) -> str:
    ms = int(round(sec * 1000))
    h, rem = divmod(ms, 3_600_000)
    m, rem = divmod(rem, 60_000)
    s, ms = divmod(rem, 1000)
    return f"{h:02d}:{m:02d}:{s:02d}.{ms:03d}"


def build_vtt(cues: List[Dict[str, Any]], max_bytes: int = MAX_VTT_BYTES) -> bytes:
    out = bytearray(b"WEBVTT\n\n")
    for cue in cues:
        end = max(cue["end"], cue["start"] + 0.5)
        prefix = f"{cue['speaker']}: " if cue["speaker"] else ""
        block = f"{fmt_vtt_ts(cue['start'])} --> {fmt_vtt_ts(end)}\n{prefix}{cue['text']}\n\n".encode("utf-8")
        if len(out) + len(block) > max_bytes:
            log.warning("VTT truncated cleanly at cue boundary (%d bytes)", len(out))
            break
        out.extend(block)
    return bytes(out)


def generate_metadata_ai_studio(payload: Dict[str, Any], cues: List[Dict[str, Any]]) -> Dict[str, Any]:
    transcript_text = "\n".join(
        f"[{int(c['start']//60):02d}:{int(c['start']%60):02d}] {c['speaker']}: {c['text']}"
        for c in cues
    )[:30_000]

    prompt = (
        "You are the post-production editor for ArtaCast, a 15-minute audio-only academic interview.\n"
        f"Guest: {payload.get('guest_name', '')} | {payload.get('department', '')} | {payload.get('university', '')}\n"
        f"Topic: {payload.get('topic', '')}\n\n"
        "Return strict JSON with keys:\n"
        '- "title": concise YouTube title (max 90 chars)\n'
        '- "description": plain YouTube description (max 1200 chars) including chapters\n'
        '- "chapters": array of {"time": "MM:SS", "label": "short chapter title"}\n\n'
        f"Transcript:\n{transcript_text}"
    )

    url = f"https://generativelanguage.googleapis.com/v1beta/models/{urllib.parse.quote(postprod_model())}:generateContent"
    resp = http_json(
        url,
        method="POST",
        body={
            "contents": [{"parts": [{"text": prompt}]}],
            "generationConfig": {"responseMimeType": "application/json", "temperature": 0.3},
        },
        headers={"x-goog-api-key": gemini_api_key()},
        timeout=90,
    )
    candidates = resp.get("candidates") or []
    parts = (candidates[0].get("content") or {}).get("parts") or [] if candidates else []
    raw_text = (parts[0].get("text") or "").strip() if parts else ""
    if not raw_text:
        raise RuntimeError("Empty response from Gemini API")

    # Strip optional markdown code fences if present
    raw_text = re.sub(r"^```(?:json)?\s*|\s*```$", "", raw_text, flags=re.IGNORECASE).strip()
    meta = json.loads(raw_text)
    return {
        "title": str(meta.get("title") or payload.get("topic") or "ArtaCast Episode")[:95],
        "description": str(meta.get("description") or "")[:4500],
        "chapters": meta.get("chapters") if isinstance(meta.get("chapters"), list) else [],
    }


def render_cpu_master(src: Path, dst: Path) -> None:
    dst.parent.mkdir(parents=True, exist_ok=True)
    tmp_dst = dst.with_suffix(".tmp.mp4")
    cmd = [
        "ffmpeg", "-y", "-hide_banner", "-loglevel", "warning",
        "-i", str(src),
        "-vf", "fps=30,scale=1280:720:force_original_aspect_ratio=decrease,pad=1280:720:(ow-iw)/2:(oh-ih)/2,setpts=PTS-STARTPTS",
        "-af", "loudnorm=I=-14:TP=-1.5:LRA=11,aresample=48000",
        "-c:v", "libx264", "-preset", "veryfast", "-crf", "23", "-pix_fmt", "yuv420p",
        "-c:a", "aac", "-b:a", "160k", "-ar", "48000",
        "-movflags", "+faststart",
        str(tmp_dst),
    ]
    try:
        subprocess.run(cmd, check=True, timeout=900)
        tmp_dst.replace(dst)
    except Exception:
        tmp_dst.unlink(missing_ok=True)
        raise


def youtube_access_token() -> str:
    data = urllib.parse.urlencode(
        {
            "client_id": _need("YOUTUBE_CLIENT_ID"),
            "client_secret": _need("YOUTUBE_CLIENT_SECRET"),
            "refresh_token": _need("YOUTUBE_REFRESH_TOKEN"),
            "grant_type": "refresh_token",
        }
    ).encode("utf-8")
    req = urllib.request.Request(
        "https://oauth2.googleapis.com/token",
        data=data,
        headers={"Content-Type": "application/x-www-form-urlencoded"},
        method="POST",
    )
    with urllib.request.urlopen(req, timeout=30) as resp:
        return json.loads(resp.read().decode("utf-8"))["access_token"]


def youtube_upload_unlisted_streaming(master_path: Path, title: str, description: str, token: str) -> str:
    """Stream MP4 in 8 MiB chunks via YouTube resumable upload (UNLISTED) to keep RAM bounded."""
    total_size = master_path.stat().st_size
    init_body = json.dumps(
        {
            "snippet": {"title": title, "description": description, "categoryId": "27"},
            "status": {"privacyStatus": "unlisted", "selfDeclaredMadeForKids": False},
        }
    ).encode("utf-8")

    init_req = urllib.request.Request(
        "https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status",
        data=init_body,
        headers={
            "Authorization": f"Bearer {token}",
            "Content-Type": "application/json; charset=UTF-8",
            "X-Upload-Content-Length": str(total_size),
            "X-Upload-Content-Type": "video/mp4",
        },
        method="POST",
    )
    with urllib.request.urlopen(init_req, timeout=60) as resp:
        upload_url = resp.headers["Location"]

    offset = 0
    with master_path.open("rb") as f:
        while offset < total_size:
            chunk = f.read(UPLOAD_CHUNK_BYTES)
            if not chunk:
                break
            end = offset + len(chunk) - 1
            put_req = urllib.request.Request(
                upload_url,
                data=chunk,
                headers={
                    "Authorization": f"Bearer {token}",
                    "Content-Length": str(len(chunk)),
                    "Content-Range": f"bytes {offset}-{end}/{total_size}",
                    "Content-Type": "video/mp4",
                },
                method="PUT",
            )
            try:
                with urllib.request.urlopen(put_req, timeout=180) as resp:
                    res = json.loads(resp.read().decode("utf-8"))
                    return str(res["id"])
            except urllib.error.HTTPError as e:
                if e.code == 308:
                    try:
                        e.read(256)
                    except Exception:
                        pass
                    nxt = resume_offset_from_308(e.headers, offset)
                    if nxt <= offset:
                        raise RuntimeError(scrub_secrets("YouTube 308 did not include a usable Range")) from None
                    offset = nxt
                    f.seek(offset)
                    continue
                err_body = e.read(512).decode("utf-8", errors="replace")
                raise RuntimeError(scrub_secrets(f"YouTube chunk upload HTTP {e.code}: {err_body}")) from None
    raise RuntimeError("YouTube resumable upload finished without returning a video ID")


def youtube_sync_captions(video_id: str, vtt_bytes: bytes, token: str) -> None:
    listing = http_json(
        f"https://www.googleapis.com/youtube/v3/captions?part=snippet&videoId={urllib.parse.quote(video_id)}",
        headers={"Authorization": f"Bearer {token}"},
        timeout=30,
    )
    if any(item.get("snippet", {}).get("language") == "en" for item in listing.get("items", [])):
        return

    boundary = "artacast_vtt_boundary"
    meta_json = json.dumps(
        {"snippet": {"videoId": video_id, "language": "en", "name": "English", "isDraft": False}}
    ).encode("utf-8")
    body = (
        f"--{boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n".encode("utf-8")
        + meta_json
        + f"\r\n--{boundary}\r\nContent-Type: text/vtt\r\n\r\n".encode("utf-8")
        + vtt_bytes
        + f"\r\n--{boundary}--\r\n".encode("utf-8")
    )
    req = urllib.request.Request(
        "https://www.googleapis.com/upload/youtube/v3/captions?uploadType=multipart&part=snippet",
        data=body,
        headers={
            "Authorization": f"Bearer {token}",
            "Content-Type": f"multipart/related; boundary={boundary}",
        },
        method="POST",
    )
    with urllib.request.urlopen(req, timeout=60):
        pass


def prune_stale_work_files(max_age_s: int = 86400) -> None:
    cutoff = time.time() - max_age_s
    for p in WORK_DIR.glob("ep-*"):
        try:
            if p.is_file() and p.stat().st_mtime < cutoff:
                p.unlink(missing_ok=True)
        except OSError:
            pass


def process_job(job: Dict[str, Any]) -> None:
    job_id = int(job["id"])
    req_id = int(job["request_id"])
    token = str(job["claim_token"])
    payload = job.get("payload") or {}
    existing_vid = str(job.get("yt_video_id") or "").strip()
    log.info("Processing job=%d request_id=%d attempt=%d", job_id, req_id, int(job.get("attempts", 1)))

    hb = LeaseHeartbeat(job_id, token)
    hb.start()
    master_path = WORK_DIR / f"ep-{req_id}-master.mp4"
    try:
        rec_path, tr_path = find_episode_files(req_id, payload)
        cues = load_transcript_cues(tr_path)
        vtt_bytes = build_vtt(cues)
        wpm_summary = compute_pace_summary(cues)
        meta = generate_metadata_ai_studio(payload, cues)
        yt_token = youtube_access_token()

        if existing_vid:
            video_id = existing_vid
            log.info("Resuming job=%d from checkpointed YouTube video %s", job_id, video_id)
        else:
            render_cpu_master(rec_path, master_path)
            video_id = youtube_upload_unlisted_streaming(master_path, meta["title"], meta["description"], yt_token)
            wp_post(
                "/post/checkpoint",
                {
                    "job_id": job_id,
                    "claim_token": token,
                    "yt_video_id": video_id,
                    "yt_final_url": f"https://youtu.be/{video_id}",
                },
            )

        if vtt_bytes:
            youtube_sync_captions(video_id, vtt_bytes, yt_token)

        wp_post(
            "/post/complete",
            {
                "job_id": job_id,
                "claim_token": token,
                "yt_video_id": video_id,
                "yt_final_url": f"https://youtu.be/{video_id}",
                "title": meta["title"],
                "description": meta["description"],
                "chapters": meta["chapters"],
                "vtt_bytes": len(vtt_bytes),
                "wpm_summary": wpm_summary,
            },
        )
        log.info("Completed job=%d -> https://youtu.be/%s (unlisted)", job_id, video_id)
    finally:
        hb.stop()
        master_path.unlink(missing_ok=True)
        prune_stale_work_files()


def main() -> None:
    WORK_DIR.mkdir(parents=True, exist_ok=True)
    log.info(
        "Artacast post-production worker v2 started (postprod=%s, live=%s, poll=%ds)",
        postprod_model(),
        live_model(),
        POLL_SECONDS,
    )
    while True:
        try:
            res = wp_post("/post/claim", {})
            job = res.get("job")
            if not job:
                time.sleep(POLL_SECONDS)
                continue
            try:
                process_job(job)
            except Exception as exc:
                safe_err = scrub_secrets(str(exc))
                log.error("Job %s failed: %s", job.get("id"), safe_err)
                try:
                    wp_post(
                        "/post/fail",
                        {
                            "job_id": job["id"],
                            "claim_token": job["claim_token"],
                            "error": safe_err[:500],
                        },
                    )
                except Exception as rep_exc:
                    log.error("Failed to report job failure: %s", scrub_secrets(str(rep_exc)))
        except Exception as exc:
            log.error("Poll loop error (%s); backing off %ds", scrub_secrets(str(exc)), POLL_SECONDS)
            time.sleep(POLL_SECONDS)


if __name__ == "__main__":
    main()

