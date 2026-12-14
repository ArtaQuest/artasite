#!/usr/bin/env python3
"""
Finalize an ArtaCast e2e test episode on every exit path after booking.

Reads the episode state file that provision_broadcast.py writes (ARTACAST_EPISODE_FILE:
{"request_id": .., "broadcast_id": ..}), then best-effort:
  1. host  POST artacast/live/stop  {id}   (ends the broadcast if it is live; harmless otherwise)
  2. guest POST artacast/withdraw          (cancels the meeting and the application)
and prints one JSON line naming the YouTube video id that a human must still delete in YouTube
Studio (deleting a video is never automated). Never prints cookies, nonces or keys.
Always exits 0: a finalizer must not mask the run's own exit code.
"""
from __future__ import annotations

import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request


def post(base: str, path: str, cookie: str, nonce: str, payload: dict) -> str:
    req = urllib.request.Request(
        f"{base.rstrip('/')}/{path}",
        data=json.dumps(payload).encode("utf-8"),
        method="POST",
        headers={"Accept": "application/json", "Content-Type": "application/json; charset=UTF-8",
                 "Cookie": cookie, "X-WP-Nonce": nonce},
    )
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            return f"ok {resp.status}"
    except urllib.error.HTTPError as e:
        return f"http {e.code}"
    except Exception as e:  # noqa: BLE001
        return f"error {type(e).__name__}"


def main() -> int:
    path = os.environ.get("ARTACAST_EPISODE_FILE", "")
    try:
        with open(path, encoding="utf-8") as fh:
            st = json.load(fh)
    except Exception:
        print(json.dumps({"finalized": False, "reason": "no episode state"}))
        return 0
    rid = int(st.get("request_id") or 0)
    vid = str(st.get("broadcast_id") or "")
    base = os.environ.get("ARTAQUEST_BASE", "https://artaquest.com/wp-json/aq/v1")
    out: dict = {"finalized": True, "request_id": rid, "delete_video_id": vid}
    if rid > 0:
        out["live_stop"] = post(base, "artacast/live/stop", os.environ.get("AQ_HOST_COOKIE", ""),
                                os.environ.get("AQ_HOST_NONCE", ""), {"id": rid})
        out["withdraw"] = post(base, "artacast/withdraw", os.environ.get("AQ_GUEST_COOKIE", ""),
                               os.environ.get("AQ_GUEST_NONCE", ""), {})
    if vid:
        out["todo"] = f"delete the test broadcast https://studio.youtube.com/video/{urllib.parse.quote(vid)}/edit"
    print(json.dumps(out))
    return 0


if __name__ == "__main__":
    sys.exit(main())
