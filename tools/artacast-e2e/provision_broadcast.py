#!/usr/bin/env python3
"""
Mint and bind a fresh UNLISTED YouTube Live broadcast unattended (v3, PR #142).
- Requires YOUTUBE_STREAM_ID (fails fast; never silently creates an unbound stream).
- Reads OAuth2 refresh credentials strictly from env vars; never puts secrets in URLs or logs.
- Outputs JSON: {"broadcast_id": "...", "live_chat_id": "..."}
"""
from __future__ import annotations

import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone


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
        raise RuntimeError(f"HTTP {e.code} on {urllib.parse.urlsplit(url).path}") from None


def get_access_token() -> str:
    data = urllib.parse.urlencode({
        "client_id": env("YOUTUBE_LIVE_CLIENT_ID"),
        "client_secret": env("YOUTUBE_LIVE_CLIENT_SECRET"),
        "refresh_token": env("YOUTUBE_LIVE_REFRESH_TOKEN"),
        "grant_type": "refresh_token",
    }).encode("utf-8")
    resp = http_json(
        "POST",
        "https://oauth2.googleapis.com/token",
        headers={"Content-Type": "application/x-www-form-urlencoded"},
        body=data,
    )
    return str(resp["access_token"])


def main() -> int:
    stream_id = env("YOUTUBE_STREAM_ID")
    token = get_access_token()
    hdrs = {"Authorization": f"Bearer {token}", "Content-Type": "application/json; charset=UTF-8"}
    now_iso = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    title = os.environ.get("E2E_BROADCAST_TITLE", f"ArtaCast Live Test {now_iso}")[:100]

    broadcast = http_json(
        "POST",
        "https://www.googleapis.com/youtube/v3/liveBroadcasts?part=snippet,status,contentDetails",
        headers=hdrs,
        body=json.dumps({
            "snippet": {
                "title": title,
                "description": "Automated ArtaCast 15-minute unlisted interview.",
                "scheduledStartTime": now_iso,
            },
            "status": {"privacyStatus": "unlisted", "selfDeclaredMadeForKids": False},
            "contentDetails": {"enableAutoStart": True, "enableAutoStop": True},
        }).encode("utf-8"),
    )
    bid = str(broadcast["id"])
    chat_id = str(broadcast["snippet"]["liveChatId"])

    http_json(
        "POST",
        f"https://www.googleapis.com/youtube/v3/liveBroadcasts/bind?part=id,contentDetails&id={urllib.parse.quote(bid)}&streamId={urllib.parse.quote(stream_id)}",
        headers=hdrs,
        body=b"",
    )
    print(json.dumps({"broadcast_id": bid, "live_chat_id": chat_id}))
    return 0


if __name__ == "__main__":
    sys.exit(main())
