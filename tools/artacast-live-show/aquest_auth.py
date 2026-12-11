#!/usr/bin/env python3
"""ArtaQuest session for the live show.

Account email, API token, and the YouTube stream key come from the process
environment or from a mode-600 env file on the VM. This module never reads a
secret out of the repository and never logs one.
"""
import json
import os

import requests

# Verified path prefix of the plugin's CastQA routes (Rest.php), not the
# fictional /castlive/rooms tree the design draft used.
ARTAQUEST_BASE = os.environ.get("ARTAQUEST_BASE", "https://artaquest.com/wp-json/aq/v1").rstrip("/")
GMAIL_SCOPES = ["https://www.googleapis.com/auth/youtube.force-ssl"]


def feed_path() -> str:
    return f"{ARTAQUEST_BASE}/artacast/live/feed"


def chat_path() -> str:
    return f"{ARTAQUEST_BASE}/artacast/live/chat"


def ask_path() -> str:
    return f"{ARTAQUEST_BASE}/artacast/live/ask"


def vote_path() -> str:
    return f"{ARTAQUEST_BASE}/artacast/live/vote"


def moderate_path() -> str:
    return f"{ARTAQUEST_BASE}/artacast/live/moderate"


def _token_from_file(path: str) -> str:
    if not path or not os.path.isfile(path):
        return ""
    with open(path, encoding="utf-8") as f:
        raw = f.read().strip()
    if not raw:
        return ""
    if raw.startswith("{"):
        data = json.loads(raw)
        return str(data.get("api_token") or "").strip()
    if raw.startswith("aq_"):
        return raw
    return ""


def login_artaquest(email: str, token_path: str):
    """Cookie-less session signed in with the account's ArtaQuest API token.

    `email` is accepted because every caller passes the persona address; the
    address itself is AQ_EMAIL in that process's env file. It is not printed.
    """
    del email  # credentials are the token, not a password
    session = requests.Session()
    token = os.environ.get("AQ_API_TOKEN", "").strip() or _token_from_file(
        os.environ.get("AQ_TOKEN_PATH", token_path or "")
    )
    if token:
        session.headers["Authorization"] = f"Bearer {token}"
        session.headers["X-AQ-Token"] = token
    session.headers["Accept"] = "application/json"
    return session
