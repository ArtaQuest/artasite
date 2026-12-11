#!/usr/bin/env python3
"""
Autonomous Host or Guest via Gemini Live API (gemini-3.8-live).
- Loads persona, handle, token path, voice, and ports from PERSONAS_PATH
- Explicit per-agent GEMINI_API_KEY (separate Google Cloud 'artacast' project per account)
- Zero synchronous I/O on the asyncio loop (FIFO runs in a dedicated OS thread; HTTP via to_thread)
- Peer-to-peer 16kHz PCM over local UDP; anti-aliased resampling via scipy.signal.resample_poly
"""
import argparse
import asyncio
import json
import os
import queue
import socket
import threading
import time

import numpy as np
from scipy.signal import resample_poly

from aquest_auth import login_artaquest, moderate_path, feed_path

# Verified against the Gemini API model list on 2026-12-10: gemini-3.8-live is a
# current Live model (gemini-4-live is newer and was not substituted).
LIVE_MODEL = os.environ.get("GEMINI_LIVE_MODEL", "gemini-3.8-live")
PERSONAS_PATH = os.environ.get("PERSONAS_PATH", "/etc/artacast/personas.json")


def require_api_key() -> str:
    key = os.environ.get("GEMINI_API_KEY", "").strip()
    if not key:
        raise RuntimeError("GEMINI_API_KEY must be set in the agent's dedicated env file.")
    return key


def load_speaker_profile(role: str) -> dict:
    with open(PERSONAS_PATH, encoding="utf-8") as f:
        data = json.load(f)
    if role not in data.get("speakers", {}):
        raise KeyError(f"Speaker role '{role}' not found in {PERSONAS_PATH}")
    return data["speakers"][role]


def account_email() -> str:
    email = os.environ.get("AQ_EMAIL", "").strip()
    if not email:
        raise RuntimeError("AQ_EMAIL must be set in the agent's env file (never in the repo).")
    return email


def resample_24k_to_48k(pcm24k: bytes) -> bytes:
    if not pcm24k:
        return b""
    arr = np.frombuffer(pcm24k, dtype=np.int16).astype(np.float32)
    out = resample_poly(arr, up=2, down=1)
    return np.clip(out, -32768, 32767).astype(np.int16).tobytes()


def resample_24k_to_16k(pcm24k: bytes) -> bytes:
    if not pcm24k:
        return b""
    arr = np.frombuffer(pcm24k, dtype=np.int16).astype(np.float32)
    out = resample_poly(arr, up=2, down=3)
    return np.clip(out, -32768, 32767).astype(np.int16).tobytes()


class FifoWriterThread(threading.Thread):
    """Dedicated OS thread for blocking POSIX FIFO open/write at 20 ms cadence (48kHz s16le)."""
    def __init__(self, fifo_path: str):
        super().__init__(daemon=True)
        self.fifo_path = fifo_path
        self.q: queue.Queue[bytes | None] = queue.Queue(maxsize=256)
        self.stop_ev = threading.Event()
        if not os.path.exists(fifo_path):
            os.mkfifo(fifo_path)

    def push(self, pcm48k: bytes):
        try:
            self.q.put_nowait(pcm48k)
        except queue.Full:
            try:
                self.q.get_nowait()
                self.q.put_nowait(pcm48k)
            except queue.Empty:
                pass

    def flush(self):
        with self.q.mutex:
            self.q.queue.clear()
        self.q.put_nowait(None)

    def run(self):
        chunk_bytes = 1920
        silence = b"\x00" * chunk_bytes
        buf = bytearray()
        while not self.stop_ev.is_set():
            try:
                with open(self.fifo_path, "wb", buffering=0) as pipe:
                    next_tick = time.monotonic()
                    while not self.stop_ev.is_set():
                        while True:
                            try:
                                item = self.q.get_nowait()
                                if item is None:
                                    buf.clear()
                                else:
                                    buf.extend(item)
                            except queue.Empty:
                                break
                        if len(buf) >= chunk_bytes:
                            out = bytes(buf[:chunk_bytes])
                            del buf[:chunk_bytes]
                        else:
                            out = silence
                        pipe.write(out)
                        next_tick += 0.02
                        sleep_s = next_tick - time.monotonic()
                        if sleep_s > 0:
                            time.sleep(sleep_s)
            except BrokenPipeError:
                time.sleep(0.2)


class PeerAudioProtocol(asyncio.DatagramProtocol):
    def __init__(self, peer_q: asyncio.Queue[bytes]):
        self.peer_q = peer_q

    def datagram_received(self, data: bytes, addr):
        if self.peer_q.full():
            try:
                self.peer_q.get_nowait()
            except asyncio.QueueEmpty:
                pass
        try:
            self.peer_q.put_nowait(data)
        except asyncio.QueueFull:
            pass


def _author_label(q: dict) -> str:
    handle = str(q.get("handle") or "").lstrip("@")
    if handle:
        return handle
    return str(q.get("name") or "audience")


def _fetch_top_question_sync(aq_session):
    """Top open question from the real audience room, then try to put it on air.

    The room has no /castlive/rooms join or PATCH status route. Reading the feed
    is public; marking on-air is the host's moderate action and is best-effort
    so a guest process still hears the question.
    """
    key = os.environ.get("ROOM_KEY", "").strip()
    if not key:
        return None
    r = aq_session.get(feed_path(), params={"key": key}, timeout=5)
    r.raise_for_status()
    body = r.json() if r.headers.get("content-type", "").startswith("application/json") or r.text[:1] in "{[" else {}
    if not isinstance(body, dict):
        return None
    ranked = [q for q in (body.get("questions") or []) if q.get("state") in ("open", "onair")]
    if not ranked:
        return None
    q = ranked[0]
    if q.get("state") != "onair":
        try:
            aq_session.post(
                moderate_path(),
                json={"id": int(q["id"]), "kind": "question", "action": "onair"},
                timeout=5,
            )
        except Exception:
            pass
    return {
        "id": int(q["id"]),
        "author_handle": _author_label(q),
        "votes_count": int(q.get("votes") or 0),
        "question_text": str(q.get("body") or ""),
    }


async def run_speaker(role: str):
    from google import genai
    from google.genai import types

    api_key = require_api_key()
    cfg = load_speaker_profile(role)
    loop = asyncio.get_running_loop()

    aq_session = await asyncio.to_thread(login_artaquest, account_email(), cfg.get("token", ""))

    fifo_thread = FifoWriterThread(cfg["fifo"])
    fifo_thread.start()

    peer_audio_q: asyncio.Queue[bytes] = asyncio.Queue(maxsize=64)
    udp_transport, _ = await loop.create_datagram_endpoint(
        lambda: PeerAudioProtocol(peer_audio_q),
        local_addr=("127.0.0.1", int(cfg["udp_listen_port"])),
    )
    udp_send_sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    udp_peer_addr = ("127.0.0.1", int(cfg["udp_peer_port"]))

    reader, writer = await asyncio.open_connection("127.0.0.1", 8765)
    ai_client = genai.Client(api_key=api_key)
    memory: list[str] = []

    async def publish(event: dict):
        writer.write((json.dumps(event) + "\n").encode())
        await writer.drain()

    try:
        while True:
            context_note = "\nRecent conversation so far:\n" + "\n".join(memory[-8:]) if memory else ""
            live_cfg = types.LiveConnectConfig(
                response_modalities=["AUDIO"],
                output_audio_transcription={},
                system_instruction=types.Content(parts=[types.Part.from_text(text=cfg["system"] + context_note)]),
                speech_config=types.SpeechConfig(
                    voice_config=types.VoiceConfig(
                        prebuilt_voice_config=types.PrebuiltVoiceConfig(voice_name=cfg["voice"])
                    )
                ),
            )

            try:
                async with ai_client.aio.live.connect(model=LIVE_MODEL, config=live_cfg) as session:
                    print(f"[{role.upper()}] Connected to {LIVE_MODEL}")
                    if role == "host" and not memory:
                        await session.send_client_content(
                            turns=types.Content(role="user", parts=[types.Part.from_text(text="[CLOCK: 00:00] Start the show and welcome the guest.")]),
                            turn_complete=True,
                        )

                    async def peer_udp_to_gemini():
                        while True:
                            pcm16k = await peer_audio_q.get()
                            await session.send_realtime_input(
                                media=types.Blob(data=pcm16k, mime_type="audio/pcm;rate=16000")
                            )

                    async def bus_to_gemini():
                        while line := await reader.readline():
                            ev = json.loads(line)
                            t = ev.get("type")
                            if t == "clock" and role == "host":
                                await session.send_client_content(
                                    turns=types.Content(role="user", parts=[types.Part.from_text(text=ev["cue"])]),
                                    turn_complete=True,
                                )
                            elif t == "qa_trigger" and role == "host":
                                q = await asyncio.to_thread(_fetch_top_question_sync, aq_session)
                                if q:
                                    await publish({"type": "qa_on_air", "question": q})
                                    cue = (
                                        f"[TOP QUESTION] From @{q['author_handle']} ({q['votes_count']} votes): "
                                        f"{q['question_text']}. Read it aloud with their name and ask the guest to answer."
                                    )
                                    await session.send_client_content(
                                        turns=types.Content(role="user", parts=[types.Part.from_text(text=cue)]),
                                        turn_complete=True,
                                    )

                    async def gemini_to_fifo_and_peer():
                        is_speaking = False
                        turn_start_ts = 0.0
                        async for msg in session.receive():
                            sc = msg.server_content
                            if not sc:
                                continue
                            if sc.interrupted:
                                fifo_thread.flush()
                                if is_speaking:
                                    is_speaking = False
                                    await publish({"type": "speech_state", "role": role, "speaking": False})
                                continue
                            if sc.model_turn:
                                for part in sc.model_turn.parts:
                                    if part.inline_data and part.inline_data.data:
                                        pcm24k = part.inline_data.data
                                        if not is_speaking:
                                            is_speaking = True
                                            turn_start_ts = time.monotonic()
                                            await publish({"type": "speech_state", "role": role, "speaking": True})
                                        pcm48k = await asyncio.to_thread(resample_24k_to_48k, pcm24k)
                                        pcm16k = await asyncio.to_thread(resample_24k_to_16k, pcm24k)
                                        fifo_thread.push(pcm48k)
                                        for i in range(0, len(pcm16k), 3200):
                                            udp_send_sock.sendto(pcm16k[i:i + 3200], udp_peer_addr)
                            if sc.output_transcription and sc.output_transcription.text:
                                text = sc.output_transcription.text.strip()
                                if text:
                                    dur = max(time.monotonic() - turn_start_ts, 0.5) if turn_start_ts else 2.0
                                    memory.append(f"{cfg['handle']}: {text}")
                                    await publish({
                                        "type": "transcript",
                                        "speaker": cfg["handle"],
                                        "text": text,
                                        "duration_sec": round(dur, 2),
                                    })
                            if sc.turn_complete and is_speaking:
                                is_speaking = False
                                await publish({"type": "speech_state", "role": role, "speaking": False})

                    await asyncio.gather(peer_udp_to_gemini(), bus_to_gemini(), gemini_to_fifo_and_peer())
            except Exception as e:
                print(f"[{role.upper()}] Live API dropped ({e}); reconnecting in 1.5s...")
                await asyncio.sleep(1.5)
    finally:
        fifo_thread.stop_ev.set()
        udp_transport.close()
        udp_send_sock.close()


if __name__ == "__main__":
    p = argparse.ArgumentParser()
    p.add_argument("--role", choices=["host", "guest"], required=True)
    asyncio.run(run_speaker(p.parse_args().role))
