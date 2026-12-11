#!/usr/bin/env python3
"""
In-process aiohttp mock server for YouTube Data API v3 Live Streaming & Live Chat.

Supports:
  - POST /youtube/v3/liveStreams
  - POST /youtube/v3/liveBroadcasts
  - GET  /youtube/v3/liveBroadcasts
  - POST /youtube/v3/liveBroadcasts/bind
  - POST /youtube/v3/liveBroadcasts/transition
  - GET  /youtube/v3/liveChat/messages   (and /youtube/v3/liveChatMessages alias)
  - POST /youtube/v3/liveChat/messages   (and /youtube/v3/liveChatMessages alias)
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

DEFAULT_YT_TOKENS: Dict[str, Dict[str, str]] = {
    "yt-tok-host": {"handle": "emrekarahan", "displayName": "ArtaCast Live", "channelId": "UC_ARTACAST_HOST"},
    "yt-tok-caner": {"handle": "canerylmz", "displayName": "Caner Yilmaz", "channelId": "UC_CANER_YILMAZ"},
    "yt-tok-duru": {"handle": "duruaksoy", "displayName": "Duru Aksoy", "channelId": "UC_DURU_AKSOY"},
    "yt-tok-mert": {"handle": "mertozdemir", "displayName": "Mert Ozdemir", "channelId": "UC_MERT_OZDEMIR"},
}


class MockYouTubeServer:
    """Self-contained HTTP mock for YouTube Data API v3 liveBroadcasts, liveStreams & liveChat."""

    def __init__(self, tokens: Optional[Dict[str, Dict[str, str]]] = None) -> None:
        self.tokens = dict(tokens or DEFAULT_YT_TOKENS)
        self.streams: Dict[str, Dict[str, Any]] = {}
        self.broadcasts: Dict[str, Dict[str, Any]] = {}
        self.chat_messages: Dict[str, List[Dict[str, Any]]] = {}
        self.request_log: List[Dict[str, Any]] = []
        self._runner: Optional[web.AppRunner] = None
        self._site: Optional[web.TCPSite] = None
        self.base_url: str = ""

    def _auth_actor(self, request: web.Request) -> Optional[Dict[str, str]]:
        for k, v in request.query.items():
            if _SECRET_PARAM_RE.search(k) or str(v).startswith(("tok-", "yt-tok-")):
                raise web.HTTPBadRequest(text="Secrets must not be passed in URL query strings")
        auth = request.headers.get("Authorization", "")
        if not auth.startswith("Bearer "):
            return None
        tok = auth.removeprefix("Bearer ").strip()
        return self.tokens.get(tok)

    def _record(self, request: web.Request, actor: Optional[Dict[str, str]]) -> None:
        self.request_log.append({
            "method": request.method,
            "path": request.path,
            "query": dict(request.query),
            "actor": actor["handle"] if actor else None,
        })

    async def handle_insert_stream(self, request: web.Request) -> web.Response:
        actor = self._auth_actor(request)
        self._record(request, actor)
        if not actor:
            return web.json_response({"error": {"code": 401, "message": "Unauthorized"}}, status=401)
        body = await request.json() if request.can_read_body else {}
        sid = f"stream_{len(self.streams) + 1}"
        obj = {
            "kind": "youtube#liveStream",
            "id": sid,
            "snippet": {"title": body.get("snippet", {}).get("title", f"ArtaCast Stream {sid}")},
            "cdn": {
                "frameRate": "30fps",
                "ingestionType": "rtmp",
                "resolution": "1080p",
                "ingestionInfo": {
                    "streamName": f"mock-key-{sid}",
                    "ingestionAddress": "rtmps://a.rtmp.youtube.com/live2",
                },
            },
            "status": {"streamStatus": "active"},
        }
        self.streams[sid] = obj
        return web.json_response(obj)

    async def handle_insert_broadcast(self, request: web.Request) -> web.Response:
        actor = self._auth_actor(request)
        self._record(request, actor)
        if not actor:
            return web.json_response({"error": {"code": 401, "message": "Unauthorized"}}, status=401)
        body = await request.json() if request.can_read_body else {}
        bid = f"bcast_{len(self.broadcasts) + 1}"
        cid = f"chat_{bid}"
        privacy = body.get("status", {}).get("privacyStatus", "unlisted")
        obj = {
            "kind": "youtube#liveBroadcast",
            "id": bid,
            "snippet": {
                "title": body.get("snippet", {}).get("title", "ArtaCast Live Interview"),
                "scheduledStartTime": body.get("snippet", {}).get("scheduledStartTime", "2026-12-11T09:00:00Z"),
                "liveChatId": cid,
            },
            "status": {
                "lifeCycleStatus": "created",
                "privacyStatus": privacy,
                "recordingStatus": "notRecording",
            },
            "contentDetails": {
                "boundStreamId": None,
                "enableAutoStart": True,
                "enableAutoStop": True,
            },
        }
        self.broadcasts[bid] = obj
        self.chat_messages.setdefault(cid, [])
        return web.json_response(obj)

    async def handle_list_broadcasts(self, request: web.Request) -> web.Response:
        actor = self._auth_actor(request)
        self._record(request, actor)
        if not actor:
            return web.json_response({"error": {"code": 401, "message": "Unauthorized"}}, status=401)
        bid = request.query.get("id", "")
        items = [self.broadcasts[bid]] if bid in self.broadcasts else list(self.broadcasts.values())
        return web.json_response({"kind": "youtube#liveBroadcastListResponse", "items": items})

    async def handle_bind_broadcast(self, request: web.Request) -> web.Response:
        actor = self._auth_actor(request)
        self._record(request, actor)
        if not actor:
            return web.json_response({"error": {"code": 401, "message": "Unauthorized"}}, status=401)
        bid = request.query.get("id", "")
        sid = request.query.get("streamId", "")
        if bid not in self.broadcasts or sid not in self.streams:
            return web.json_response({"error": {"code": 404, "message": "Broadcast or stream not found"}}, status=404)
        b = self.broadcasts[bid]
        b["contentDetails"]["boundStreamId"] = sid
        b["status"]["lifeCycleStatus"] = "ready"
        return web.json_response(b)

    async def handle_transition_broadcast(self, request: web.Request) -> web.Response:
        actor = self._auth_actor(request)
        self._record(request, actor)
        if not actor:
            return web.json_response({"error": {"code": 401, "message": "Unauthorized"}}, status=401)
        bid = request.query.get("id", "")
        target_status = request.query.get("broadcastStatus", "")
        if bid not in self.broadcasts:
            return web.json_response({"error": {"code": 404, "message": "Broadcast not found"}}, status=404)
        if target_status not in ("testing", "live", "complete"):
            return web.json_response({"error": {"code": 400, "message": f"Invalid broadcastStatus: {target_status}"}}, status=400)
        b = self.broadcasts[bid]
        b["status"]["lifeCycleStatus"] = target_status
        b["status"]["recordingStatus"] = "recording" if target_status == "live" else "recorded"
        return web.json_response(b)

    async def handle_insert_chat_message(self, request: web.Request) -> web.Response:
        actor = self._auth_actor(request)
        self._record(request, actor)
        if not actor:
            return web.json_response({"error": {"code": 401, "message": "Unauthorized"}}, status=401)
        body = await request.json()
        snippet = body.get("snippet") or {}
        cid = str(snippet.get("liveChatId") or "").strip()
        msg_text = str((snippet.get("textMessageDetails") or {}).get("messageText") or "").strip()
        if not cid or cid not in self.chat_messages:
            return web.json_response({"error": {"code": 404, "message": "liveChatId not found"}}, status=404)
        if not msg_text:
            return web.json_response({"error": {"code": 400, "message": "messageText required"}}, status=400)

        items = self.chat_messages[cid]
        item = {
            "kind": "youtube#liveChatMessage",
            "id": f"ytmsg_{len(items) + 1}",
            "snippet": {
                "type": "textMessageEvent",
                "liveChatId": cid,
                "publishedAt": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
                "displayMessage": msg_text,
                "textMessageDetails": {"messageText": msg_text},
            },
            "authorDetails": {
                "channelId": actor["channelId"],
                "displayName": actor["displayName"],
                "handle": actor["handle"],
            },
        }
        items.append(item)
        return web.json_response(item)

    async def handle_list_chat_messages(self, request: web.Request) -> web.Response:
        actor = self._auth_actor(request)
        self._record(request, actor)
        if not actor:
            return web.json_response({"error": {"code": 401, "message": "Unauthorized"}}, status=401)
        cid = request.query.get("liveChatId", "")
        if cid not in self.chat_messages:
            return web.json_response({"error": {"code": 404, "message": "liveChatId not found"}}, status=404)
        items = list(self.chat_messages[cid])
        return web.json_response({
            "kind": "youtube#liveChatMessageListResponse",
            "pollingIntervalMillis": 1000,
            "pageInfo": {"totalResults": len(items), "resultsPerPage": len(items)},
            "items": items,
        })

    async def start(self, host: str = "127.0.0.1", port: int = 0) -> str:
        app = web.Application()
        app.router.add_post("/youtube/v3/liveStreams", self.handle_insert_stream)
        app.router.add_post("/youtube/v3/liveBroadcasts", self.handle_insert_broadcast)
        app.router.add_get("/youtube/v3/liveBroadcasts", self.handle_list_broadcasts)
        app.router.add_post("/youtube/v3/liveBroadcasts/bind", self.handle_bind_broadcast)
        app.router.add_post("/youtube/v3/liveBroadcasts/transition", self.handle_transition_broadcast)
        for path in ("/youtube/v3/liveChat/messages", "/youtube/v3/liveChatMessages"):
            app.router.add_post(path, self.handle_insert_chat_message)
            app.router.add_get(path, self.handle_list_chat_messages)

        self._runner = web.AppRunner(app, access_log=None)
        await self._runner.setup()
        self._site = web.TCPSite(self._runner, host, port)
        await self._site.start()
        sockets = self._site._server.sockets  # type: ignore[attr-defined]
        bound_port = sockets[0].getsockname()[1]
        self.base_url = f"http://{host}:{bound_port}"
        return self.base_url

    async def stop(self) -> None:
        if self._runner is not None:
            await self._runner.cleanup()
            self._runner = None
            self._site = None
