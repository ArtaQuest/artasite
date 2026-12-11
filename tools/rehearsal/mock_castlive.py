#!/usr/bin/env python3
"""
In-process aiohttp mock server for WordPress CastLive (/wp-json/aquest/v1/cast/...).

Supports:
  - GET  /aquest/v1/cast/rooms/{room_id}
  - POST /aquest/v1/cast/rooms/{room_id}/state
  - GET  /aquest/v1/cast/rooms/{room_id}/chat
  - POST /aquest/v1/cast/rooms/{room_id}/chat
  - GET  /aquest/v1/cast/rooms/{room_id}/questions
  - POST /aquest/v1/cast/rooms/{room_id}/questions
  - POST /aquest/v1/cast/rooms/{room_id}/questions/{question_id}/vote
  - GET  /aquest/v1/cast/rooms/{room_id}/enqueue
  - POST /aquest/v1/cast/rooms/{room_id}/enqueue   (live room Q&A cue handoff)
  - POST /aquest/v1/cast/post/enqueue              (CastPostQueue.php parity)
"""
from __future__ import annotations

import re
import time
from typing import Any, Dict, List, Optional
from aiohttp import web

_SECRET_PARAM_RE = re.compile(
    r"(?:^|_)(?:token|access_token|api_key|apikey|secret|password|key)$",
    re.IGNORECASE,
)

DEFAULT_TOKENS: Dict[str, Dict[str, str]] = {
    "tok-host-emre": {"handle": "emrekarahan", "name": "Emre Karahan", "role": "host"},
    "tok-guest-selin": {"handle": "quester", "name": "Selin Demirsoy", "role": "guest"},
    "tok-aud-caner": {"handle": "canerylmz", "name": "Caner Yilmaz", "role": "audience"},
    "tok-aud-duru": {"handle": "duruaksoy", "name": "Duru Aksoy", "role": "audience"},
    "tok-aud-mert": {"handle": "mertozdemir", "name": "Mert Ozdemir", "role": "audience"},
}


class MockCastLiveServer:
    """Self-contained HTTP mock for /wp-json/aquest/v1/cast/... routes."""

    def __init__(self, tokens: Optional[Dict[str, Dict[str, str]]] = None) -> None:
        self.tokens = dict(tokens or DEFAULT_TOKENS)
        self.rooms: Dict[str, Dict[str, Any]] = {}
        self.post_jobs: List[Dict[str, Any]] = []
        self.request_log: List[Dict[str, Any]] = []
        self._runner: Optional[web.AppRunner] = None
        self._site: Optional[web.TCPSite] = None
        self.base_url: str = ""

    def _get_room(self, room_id: str) -> Dict[str, Any]:
        if room_id not in self.rooms:
            self.rooms[room_id] = {
                "room_id": room_id,
                "episode_id": f"ep-{room_id}",
                "status": "live",
                "current_segment": "intro",
                "elapsed_s": 0.0,
                "yt_broadcast_id": "",
                "yt_live_chat_id": "",
                "chat": [],
                "questions": [],
                "enqueued": [],
                "active_question": None,
            }
        return self.rooms[room_id]

    def _auth_user(self, request: web.Request) -> Optional[Dict[str, str]]:
        for k, v in request.query.items():
            if _SECRET_PARAM_RE.search(k) or str(v).startswith(("tok-", "yt-tok-")):
                raise web.HTTPBadRequest(text="Secrets must not be passed in URL query strings")
        auth = request.headers.get("Authorization", "")
        if not auth.startswith("Bearer "):
            return None
        tok = auth.removeprefix("Bearer ").strip()
        return self.tokens.get(tok)

    def _record(self, request: web.Request, user: Optional[Dict[str, str]]) -> None:
        self.request_log.append({
            "method": request.method,
            "path": request.path,
            "query": dict(request.query),
            "actor": user["handle"] if user else None,
        })

    async def handle_get_room(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        ranked = sorted(room["questions"], key=lambda q: (q["votes_count"], -q["posted_at_s"]), reverse=True)
        return web.json_response({
            "ok": True,
            "room_id": room["room_id"],
            "episode_id": room["episode_id"],
            "status": room["status"],
            "current_segment": room["current_segment"],
            "elapsed_s": room["elapsed_s"],
            "yt_broadcast_id": room["yt_broadcast_id"],
            "yt_live_chat_id": room["yt_live_chat_id"],
            "questions": ranked,
            "active_question": room["active_question"],
            "chat_count": len(room["chat"]),
        })

    async def handle_post_state(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        body = await request.json()
        for field in ("episode_id", "status", "current_segment", "elapsed_s", "yt_broadcast_id", "yt_live_chat_id"):
            if field in body:
                room[field] = body[field]
        return web.json_response({"ok": True, "room_id": room["room_id"], "status": room["status"], "current_segment": room["current_segment"]})

    async def handle_get_chat(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        return web.json_response({"ok": True, "messages": list(room["chat"])})

    async def handle_post_chat(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        body = await request.json()
        text = str(body.get("text") or "").strip()
        if not text:
            return web.json_response({"code": "empty_text"}, status=400)
        msg = {
            "id": f"cmsg_{len(room['chat']) + 1}",
            "author_handle": user["handle"],
            "author_name": user["name"],
            "text": text,
            "ts_s": float(body.get("ts_s") or room["elapsed_s"]),
        }
        room["chat"].append(msg)
        return web.json_response({"ok": True, "id": msg["id"], "message": msg})

    async def handle_get_questions(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        ranked = sorted(room["questions"], key=lambda q: (q["votes_count"], -q["posted_at_s"]), reverse=True)
        return web.json_response({
            "ok": True,
            "questions": ranked,
            "active_question": room["active_question"],
            "yt_live_chat_id": room["yt_live_chat_id"],
        })

    async def handle_post_question(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        body = await request.json()
        q_text = str(body.get("question") or body.get("text") or "").strip()
        if not q_text:
            return web.json_response({"code": "empty_question"}, status=400)
        qid = f"q_{len(room['questions']) + 1}"
        q_obj = {
            "id": qid,
            "author_handle": user["handle"],
            "author_name": user["name"],
            "question": q_text,
            "posted_at_s": float(body.get("ts_s") or room["elapsed_s"]),
            "votes_count": 1,
            "voters": [user["handle"]],
        }
        room["questions"].append(q_obj)
        return web.json_response({"ok": True, "id": qid, "votes_count": 1, "question": q_obj})

    async def handle_vote_question(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        qid = request.match_info["question_id"]
        target = next((q for q in room["questions"] if q["id"] == qid), None)
        if not target:
            return web.json_response({"code": "not_found"}, status=404)
        if target["author_handle"] == user["handle"]:
            return web.json_response({"code": "self_vote_forbidden"}, status=409)
        if user["handle"] not in target["voters"]:
            target["voters"].append(user["handle"])
            target["votes_count"] += 1
        return web.json_response({"ok": True, "id": qid, "votes_count": target["votes_count"], "voters": list(target["voters"])})

    async def handle_get_enqueue(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        return web.json_response({"ok": True, "enqueued": list(room["enqueued"]), "active_question": room["active_question"]})

    async def handle_post_enqueue(self, request: web.Request) -> web.Response:
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        room = self._get_room(request.match_info["room_id"])
        body = await request.json()
        qid = str(body.get("question_id") or "")
        q_obj = next((q for q in room["questions"] if q["id"] == qid), None)
        if q_obj is None and room["questions"]:
            ranked = sorted(room["questions"], key=lambda q: (q["votes_count"], -q["posted_at_s"]), reverse=True)
            q_obj = ranked[0]
        entry = {
            "seq": len(room["enqueued"]) + 1,
            "action": str(body.get("action") or "qa_handoff"),
            "question_id": q_obj["id"] if q_obj else qid,
            "cue_text": str(body.get("cue_text") or ""),
            "segment": str(body.get("segment") or room["current_segment"]),
            "ts_s": float(body.get("ts_s") or room["elapsed_s"]),
            "recorded_at": time.time(),
        }
        room["enqueued"].append(entry)
        if q_obj is not None:
            room["active_question"] = dict(q_obj)
        return web.json_response({"ok": True, "entry": entry, "active_question": room["active_question"]})

    async def handle_post_job_enqueue(self, request: web.Request) -> web.Response:
        """Parity endpoint for CastPostQueue::rest_enqueue (/wp-json/aquest/v1/cast/post/enqueue)."""
        user = self._auth_user(request)
        self._record(request, user)
        if not user:
            return web.json_response({"code": "unauthorized"}, status=401)
        body = await request.json()
        job = {"job_id": len(self.post_jobs) + 1, "status": "queued", **body}
        self.post_jobs.append(job)
        return web.json_response({"ok": True, "job_id": job["job_id"], "status": "queued", "deduped": False})

    async def start(self, host: str = "127.0.0.1", port: int = 0) -> str:
        app = web.Application()
        for prefix in ("/wp-json/aquest/v1/cast", "/aquest/v1/cast"):
            app.router.add_get(f"{prefix}/rooms/{{room_id}}", self.handle_get_room)
            app.router.add_post(f"{prefix}/rooms/{{room_id}}/state", self.handle_post_state)
            app.router.add_get(f"{prefix}/rooms/{{room_id}}/chat", self.handle_get_chat)
            app.router.add_post(f"{prefix}/rooms/{{room_id}}/chat", self.handle_post_chat)
            app.router.add_get(f"{prefix}/rooms/{{room_id}}/questions", self.handle_get_questions)
            app.router.add_post(f"{prefix}/rooms/{{room_id}}/questions", self.handle_post_question)
            app.router.add_post(f"{prefix}/rooms/{{room_id}}/questions/{{question_id}}/vote", self.handle_vote_question)
            app.router.add_get(f"{prefix}/rooms/{{room_id}}/enqueue", self.handle_get_enqueue)
            app.router.add_post(f"{prefix}/rooms/{{room_id}}/enqueue", self.handle_post_enqueue)
            app.router.add_post(f"{prefix}/post/enqueue", self.handle_post_job_enqueue)

        self._runner = web.AppRunner(app, access_log=None)
        await self._runner.setup()
        self._site = web.TCPSite(self._runner, host, port)
        await self._site.start()
        sockets = self._site._server.sockets  # type: ignore[attr-defined]
        bound_port = sockets[0].getsockname()[1]
        self.base_url = f"http://{host}:{bound_port}/wp-json"
        return self.base_url

    async def stop(self) -> None:
        if self._runner is not None:
            await self._runner.cleanup()
            self._runner = None
            self._site = None
