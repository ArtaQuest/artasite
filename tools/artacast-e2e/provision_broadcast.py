#!/usr/bin/env python3
"""
Book an ArtaCast episode via WordPress API (aq/v1) and verify WordPress provisions
an UNLISTED YouTube broadcast by default, issues a sealed relay ticket, and serves
an rtmps:// ingest URL to the relay via Bearer CAST_LIVE_RELAY_SECRET.

The host must confirm before a slot can be booked (Cast::schedule). The save body
matches Cast::save (guest fields + bio) and a portrait is uploaded so the
application is complete. Privacy is omitted on artacast/schedule so the channel
default is what gets asserted.
"""
from __future__ import annotations

import base64
import json
import os
import struct
import sys
import time
import zlib
import urllib.error
import urllib.parse
import urllib.request


def env(name: str) -> str:
    v = os.environ.get(name, "").strip()
    if not v:
        raise RuntimeError(f"Missing required env var: {name}")
    return v


def http_json(method: str, url: str, headers: dict[str, str], body: bytes | None = None) -> dict:
    req = urllib.request.Request(url, data=body, method=method, headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            return json.loads(resp.read(1_000_000).decode("utf-8"))
    except urllib.error.HTTPError as e:
        # The WordPress error code (e.g. "too_soon") says why; it never carries a secret.
        why = ""
        try:
            j = json.loads(e.read(65536).decode("utf-8", "replace"))
            if isinstance(j, dict):
                why = str(j.get("error") or j.get("code") or "")[:60]
        except Exception:
            pass
        raise RuntimeError(f"HTTP {e.code} on {urllib.parse.urlsplit(url).path}" + (f" ({why})" if why else "")) from None


def wp_req(
    base: str,
    method: str,
    path: str,
    *,
    cookie: str = "",
    nonce: str = "",
    bearer: str = "",
    payload: dict | None = None,
) -> dict:
    headers = {"Accept": "application/json"}
    if cookie:
        headers["Cookie"] = cookie
    if nonce:
        headers["X-WP-Nonce"] = nonce
    if bearer:
        headers["Authorization"] = f"Bearer {bearer}"
    body = None
    if payload is not None:
        headers["Content-Type"] = "application/json; charset=UTF-8"
        body = json.dumps(payload).encode("utf-8")
    return http_json(method, f"{base.rstrip('/')}/{path.lstrip('/')}", headers=headers, body=body)


def write_secret_file(path: str, value: str) -> None:
    """Atomically write a secret to a 0600 file (never world-readable or half-written)."""
    parent = os.path.dirname(path) or "."
    base = os.path.basename(path)
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_NOFOLLOW", 0)
    tmp_path = os.path.join(parent, f".{base}.{os.getpid()}.{os.urandom(8).hex()}.tmp")
    fd = os.open(tmp_path, flags, 0o600)
    try:
        try:
            os.fchmod(fd, 0o600)
            fh = os.fdopen(fd, "w", encoding="utf-8")
        except BaseException:
            os.close(fd)
            raise
        with fh:
            fh.write(value + "\n")
            fh.flush()
            os.fsync(fh.fileno())
        os.replace(tmp_path, path)
    except BaseException:
        try:
            os.unlink(tmp_path)
        except OSError:
            pass
        raise


def record_episode(**fields: object) -> None:
    """Remember the booked episode for finalize_episode.py (ids only, no secrets)."""
    path = os.environ.get("ARTACAST_EPISODE_FILE", "").strip()
    if not path:
        return
    try:
        with open(path, encoding="utf-8") as fh:
            st = json.load(fh)
    except Exception:
        st = {}
    st.update(fields)
    write_secret_file(path, json.dumps(st))


EARLY_S = 30 * 60      # CastLive::EARLY_S: Go live opens 30 minutes before the booked start
LATE_S = 3 * 3600      # CastLive::LATE_S: the live window closes 3 hours after the booked end


def pick_slot(slots: list, now: int, lead_s: int) -> int:
    """The first real on-grid free start from book/slots at least lead_s away. Never invents a time
    (and never edits the rule's notice_h): if the host's grid has nothing, the run stops."""
    starts = sorted(int(s) for s in slots if isinstance(s, (int, float, str)) and str(s).strip().lstrip("-").isdigit())
    for s in starts:
        if s >= now + lead_s:
            return s
    raise RuntimeError("book/slots offered no artacast slot far enough ahead")


def live_start_wait(now: int, start: int, end: int, max_wait_s: int) -> int:
    """Seconds to wait before live/start may be called: only inside [start-30m, end+3h]."""
    if now > end + LATE_S:
        raise RuntimeError("the episode's live window has closed")
    wait = max(0, (start - EARLY_S) - now)
    if wait > max_wait_s:
        raise RuntimeError(f"live/start opens in {wait}s, past E2E_MAX_WAIT_S={max_wait_s}")
    return wait


def portrait_data_url() -> str:
    """A 64×64 PNG. Cast::photo refuses anything smaller, and a face is required to book."""
    w = h = 64
    def chunk(tag: bytes, data: bytes) -> bytes:
        return struct.pack(">I", len(data)) + tag + data + struct.pack(">I", zlib.crc32(tag + data) & 0xFFFFFFFF)
    raw = b"".join(b"\x00" + (b"\xff\x80\x40" * w) for _ in range(h))
    ihdr = struct.pack(">IIBBBBB", w, h, 8, 2, 0, 0, 0)
    png = b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr) + chunk(b"IDAT", zlib.compress(raw)) + chunk(b"IEND", b"")
    return "data:image/png;base64," + base64.b64encode(png).decode("ascii")


def main() -> int:
    if any(os.environ.get(n, "").strip() for n in ("YOUTUBE_STREAM_ID", "YOUTUBE_STREAM_KEY", "YT_STREAM_KEY")):
        raise RuntimeError("YOUTUBE_STREAM_ID, YOUTUBE_STREAM_KEY and YT_STREAM_KEY must not be set")
    url_file = env("ARTACAST_RTMPS_URL_FILE")

    wp_base = os.environ.get("ARTAQUEST_BASE", "https://artaquest.com/wp-json/aq/v1").rstrip("/")
    guest_cookie = env("AQ_GUEST_COOKIE")
    guest_nonce = env("AQ_GUEST_NONCE")
    host_cookie = env("AQ_HOST_COOKIE")
    host_nonce = env("AQ_HOST_NONCE")
    relay_secret = env("CAST_LIVE_RELAY_SECRET")

    # 1. Guest saves ArtaCast application (Cast::save field names).
    saved = wp_req(
        wp_base, "POST", "artacast/save",
        cookie=guest_cookie, nonce=guest_nonce,
        payload={
            "a": {"name": "E2E Honor Guest"},
            "guest": {
                "university": "Bilkent University",
                "department": "Computer Engineering",
                "honor": "high_honor",
                "topic": "Automated YouTube E2E Verification",
            },
            "bio": "Automated end-to-end test episode.",
        },
    )
    request = saved.get("request") if isinstance(saved.get("request"), dict) else {}
    request_id = int(saved.get("id") or request.get("id") or 0)
    if request_id <= 0:
        raise RuntimeError("artacast/save did not return a request id")
    record_episode(request_id=request_id)

    # A portrait is required before a time can be booked.
    wp_req(
        wp_base, "POST", "artacast/photo",
        cookie=guest_cookie, nonce=guest_nonce,
        payload={"side": "a", "image": portrait_data_url()},
    )

    # 2. Host confirms the episode. A slot cannot be taken before this.
    wp_req(
        wp_base, "POST", "artacast/confirm",
        cookie=host_cookie, nonce=host_nonce,
        payload={"id": request_id, "ok": 1},
    )

    # 3. Guest schedules the slot. Privacy is omitted so WordPress must default to unlisted.
    # A real free slot on the host's artacast grid (book/slots already applies notice_h, the 5-minute
    # floor, hours and buffers). E2E_START_LEAD_MIN adds slack for the relay's T-35 start.
    page = wp_req(wp_base, "GET", "artacast/page", cookie=guest_cookie, nonce=guest_nonce)
    host = page.get("host") if isinstance(page.get("host"), dict) else {}
    host_ref = str(host.get("slug") or host.get("id") or "")
    if not host_ref:
        raise RuntimeError("artacast/page names no host")
    lead_min = int(os.environ.get("E2E_START_LEAD_MIN", "40") or "40")
    offered = wp_req(wp_base, "GET", "book/slots?" + urllib.parse.urlencode({"user": host_ref, "type": "artacast"}))
    now = int(time.time())
    start_ts = pick_slot(offered.get("slots") or [], now, lead_min * 60)
    end_ts = start_ts + int(offered.get("minutes") or 60) * 60
    record_episode(start=start_ts, end=end_ts)
    wp_req(
        wp_base, "POST", "artacast/schedule",
        cookie=guest_cookie, nonce=guest_nonce,
        payload={"id": request_id, "start": start_ts},
    )

    # 4. Poll live/state until ready and assert default unlisted privacy
    live: dict = {}
    for _ in range(15):
        state = wp_req(wp_base, "GET", f"artacast/live/state?id={request_id}", cookie=host_cookie, nonce=host_nonce)
        live = state.get("live", {})
        if live.get("state") == "ready" and live.get("video_id"):
            break
        time.sleep(2)
    if live.get("video_id"):
        record_episode(broadcast_id=str(live["video_id"]))
    if live.get("state") != "ready" or not live.get("video_id"):
        # yt_state / yt_note say why YouTube refused (quota, not connected, ...); no secrets.
        note = str(live.get("note") or "")[:200]
        raise RuntimeError(f"Broadcast not ready: yt_state={live.get('state')!r} yt_note={note!r}")
    if live.get("privacy") != "unlisted":
        raise RuntimeError(f"Expected default privacy 'unlisted', got {live.get('privacy')!r}")
    record_episode(broadcast_id=str(live.get("video_id") or ""))
    room_key = str(live.get("key") or "").strip()
    if not room_key:
        raise RuntimeError("live/state returned no audience room key")

    # 5. Only inside the live window: wait for start-30m (bounded), never call live/start outside it.
    wait = live_start_wait(int(time.time()), start_ts, end_ts, int(os.environ.get("E2E_MAX_WAIT_S", "3600") or "3600"))
    if wait:
        time.sleep(wait)
    # 5. Host calls live/start to mint sealed relay ticket ({r, e})
    started = wp_req(
        wp_base, "POST", "artacast/live/start",
        cookie=host_cookie, nonce=host_nonce,
        payload={"id": request_id},
    )
    relay_info = started.get("relay") or {}
    relay_ticket = str(relay_info.get("ticket") or "")
    if not relay_ticket:
        raise RuntimeError("artacast/live/start did not return a sealed relay ticket")

    # 6. Verify relay ingest endpoint returns strict rtmps:// URL (never print the URL/key)
    ingest = wp_req(wp_base, "POST", "artacast/live/ingest", bearer=relay_secret, payload={"id": request_id})
    rtmps_url = str(ingest.get("rtmps_url", ""))
    if not ingest.get("ok") or not rtmps_url.startswith("rtmps://"):
        raise RuntimeError("artacast/live/ingest did not return an rtmps:// URL")
    write_secret_file(url_file, rtmps_url)

    print(json.dumps({
        "request_id": request_id,
        "broadcast_id": str(live["video_id"]),
        "stream_id": str(ingest.get("stream_id", "")),
        "privacy": str(live["privacy"]),
        "room_key": room_key,
    }))
    return 0


if __name__ == "__main__":
    sys.exit(main())
