#!/usr/bin/env python3
"""
Autonomous Audience Agent (1 OS process per account).
- Loads persona from PERSONAS_PATH; the account email and API token come from env
- Uses dedicated per-account GEMINI_API_KEY (own Google Cloud 'artacast' project)
- Comments, questions, and thumbs-up go to the ArtaQuest audience room
  (artacast/live/chat, /ask, /vote). A YouTube live-chat mirror is optional.
- Zero sync I/O on asyncio loop (ai.aio + asyncio.to_thread)
"""
import argparse
import asyncio
import json
import os
import random

from aquest_auth import GMAIL_SCOPES, ask_path, chat_path, feed_path, login_artaquest, vote_path

# Verified against the Gemini API model list on 2026-12-10. gemini-2.5-flash is
# deprecated and routes to this model; the string is the current id.
TEXT_MODEL = os.environ.get("GEMINI_TEXT_MODEL", "gemini-3.5-flash-lite")
PERSONAS_PATH = os.environ.get("PERSONAS_PATH", "/etc/artacast/personas.json")


def require_api_key() -> str:
    key = os.environ.get("GEMINI_API_KEY", "").strip()
    if not key:
        raise RuntimeError("GEMINI_API_KEY must be set in the audience agent's env file.")
    return key


def load_audience_profile(account_key: str) -> dict:
    with open(PERSONAS_PATH, encoding="utf-8") as f:
        data = json.load(f)
    if account_key not in data.get("audience", {}):
        raise KeyError(f"Audience account '{account_key}' not found in {PERSONAS_PATH}")
    return data["audience"][account_key]


def account_email() -> str:
    email = os.environ.get("AQ_EMAIL", "").strip()
    if not email:
        raise RuntimeError("AQ_EMAIL must be set in the agent's env file (never in the repo).")
    return email


def _yt_post_sync(yt, live_chat_id: str, text: str):
    yt.liveChatMessages().insert(
        part="snippet",
        body={
            "snippet": {
                "liveChatId": live_chat_id,
                "type": "textMessageEvent",
                "textMessageDetails": {"messageText": text[:180]},
            }
        },
    ).execute()


def _youtube_client(live_chat_id: str):
    """Optional mirror. Absent chat id or library means the room is the only surface."""
    if not live_chat_id:
        return None
    token_path = os.environ.get("AQ_YT_TOKEN_PATH", "").strip()
    if not token_path or not os.path.isfile(token_path):
        print("[Audience] YouTube mirror skipped: AQ_YT_TOKEN_PATH is not a readable OAuth file.")
        return None
    try:
        from google.oauth2.credentials import Credentials
        from googleapiclient.discovery import build
    except ImportError:
        print("[Audience] YouTube mirror skipped: google API client is not installed.")
        return None
    creds = Credentials.from_authorized_user_file(token_path, GMAIL_SCOPES)
    return build("youtube", "v3", credentials=creds)


async def run_audience(account_key: str, room_key: str, live_chat_id: str = ""):
    if os.environ.get("PRIVACY_STATUS", "unlisted").lower() != "unlisted":
        print(f"[Audience:{account_key}] Exiting: automated audience bots are restricted to unlisted dry runs.")
        return
    if not room_key:
        raise RuntimeError("ROOM_KEY / --room-key is the audience-room key from the episode.")

    api_key = require_api_key()
    cfg = load_audience_profile(account_key)
    aq_session = await asyncio.to_thread(login_artaquest, account_email(), cfg.get("token", ""))
    yt = await asyncio.to_thread(_youtube_client, live_chat_id)

    from google import genai
    from google.genai import types

    ai = genai.Client(api_key=api_key)

    reader, _ = await asyncio.open_connection("127.0.0.1", 8765)
    transcript_memory: list[str] = []
    sent_comments: list[str] = []
    voted_ids: set[int] = set()
    own_question_ids: set[int] = set()
    questions_asked = 0

    async def listen_bus():
        while line := await reader.readline():
            try:
                ev = json.loads(line)
                if ev.get("type") == "transcript":
                    transcript_memory.append(f"{ev['speaker']}: {ev['text']}")
            except Exception:
                continue

    asyncio.create_task(listen_bus())

    while True:
        await asyncio.sleep(random.uniform(75, 150))
        if len(transcript_memory) < 2:
            continue

        try:
            open_resp = await asyncio.to_thread(
                lambda: aq_session.get(feed_path(), params={"key": room_key}, timeout=8)
            )
            payload = open_resp.json() if open_resp.ok else {}
            open_qs = payload.get("questions", []) if isinstance(payload, dict) else []
            votable_qs = [
                {"id": int(q["id"]), "text": q.get("body") or ""}
                for q in open_qs
                if q.get("state") == "open"
                and int(q["id"]) not in own_question_ids
                and int(q["id"]) not in voted_ids
                and not q.get("mine")
            ]
            votable_id_set = {q["id"] for q in votable_qs}

            prompt = (
                f"Recent live transcript:\n{chr(10).join(transcript_memory[-6:])}\n\n"
                f"Open ArtaQuest Q&A questions you can upvote:\n{json.dumps(votable_qs)}\n\n"
                f"Your past comments (do not repeat): {sent_comments[-5:]}\n"
                f"Questions you already asked: {questions_asked} (max 2).\n"
                "Decide ONE autonomous action as JSON: "
                '{"action": "comment"|"ask"|"vote"|"wait", "text": "...", "question_id": 123}'
            )
            resp = await ai.aio.models.generate_content(
                model=TEXT_MODEL,
                contents=prompt,
                config=types.GenerateContentConfig(
                    system_instruction=(
                        f"You are @{account_key} watching Artacast Live. {cfg['persona']} "
                        "Output valid JSON only."
                    ),
                    response_mime_type="application/json",
                    temperature=0.85,
                ),
            )
            decision = json.loads(resp.text or "{}")
            act = str(decision.get("action", "wait")).lower()

            if act == "comment" and isinstance(decision.get("text"), str) and decision["text"].strip():
                msg = decision["text"].strip()[:180]
                r = await asyncio.to_thread(
                    lambda: aq_session.post(chat_path(), json={"key": room_key, "body": msg}, timeout=8)
                )
                if r.ok:
                    sent_comments.append(msg)
                    print(f"[Audience:{account_key}] Room comment sent")
                    if yt and live_chat_id:
                        await asyncio.to_thread(_yt_post_sync, yt, live_chat_id, msg)

            elif act == "ask" and questions_asked < 2 and isinstance(decision.get("text"), str) and decision["text"].strip():
                q_text = decision["text"].strip()[:240]
                r = await asyncio.to_thread(
                    lambda: aq_session.post(ask_path(), json={"key": room_key, "body": q_text}, timeout=8)
                )
                if r.ok:
                    qid = int(r.json()["id"])
                    own_question_ids.add(qid)
                    questions_asked += 1
                    print(f"[Audience:{account_key}] Asked room question {qid}")
                    if yt and live_chat_id:
                        await asyncio.to_thread(_yt_post_sync, yt, live_chat_id, f"[Q&A] {q_text}")

            elif act == "vote" and decision.get("question_id") is not None:
                try:
                    qid = int(decision["question_id"])
                except (TypeError, ValueError):
                    continue
                if qid in votable_id_set:
                    vr = await asyncio.to_thread(
                        lambda: aq_session.post(
                            vote_path(), json={"key": room_key, "id": qid, "on": 1}, timeout=8
                        )
                    )
                    if vr.status_code in (200, 409):
                        voted_ids.add(qid)
                        if vr.status_code == 200:
                            print(f"[Audience:{account_key}] Upvoted question {qid}")
        except Exception as e:
            print(f"[Audience:{account_key}] Loop warning (recovered): {type(e).__name__}")


if __name__ == "__main__":
    p = argparse.ArgumentParser()
    p.add_argument("--account", required=True)
    p.add_argument("--room-key", default=os.environ.get("ROOM_KEY", ""))
    p.add_argument("--live-chat-id", default=os.environ.get("YOUTUBE_LIVE_CHAT_ID", ""))
    args = p.parse_args()
    asyncio.run(run_audience(args.account, args.room_key, args.live_chat_id))
