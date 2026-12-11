#!/usr/bin/env python3
"""
Fault-isolated supervisor for the 15-minute Artacast Live audio-only show.
- Spawns event_bus, audio_visual_compositor (ffmpeg + ZMQ switcher), host, guest, and 3 audience agents
- Injects each agent's isolated /etc/artacast/agents/<name>.env (separate GCP project per key)
- Loads audience account keys from PERSONAS_PATH (no hard-coded personas)
- Guarantees clean termination and reaping of ALL child processes on exit/SIGINT/SIGTERM
"""
import asyncio
import contextlib
import json
import os
import signal
import sys

ROOT = os.environ.get("ARTACAST_HOME", "/opt/artacast")
AGENT_ENV_DIR = os.environ.get("AGENT_ENV_DIR", "/etc/artacast/agents")
PERSONAS_PATH = os.environ.get("PERSONAS_PATH", "/etc/artacast/personas.json")

SCHEDULE_CUES = [
    (60,  "clock", "[CLOCK: 01:00] Wrap up the intro and ask the guest about their background."),
    (240, "clock", "[CLOCK: 04:00] Transition to the guest's university studies."),
    (450, "clock", "[CLOCK: 07:30] Move into the guest's plans after graduation."),
    (720, "qa_trigger", ""),
    (810, "qa_trigger", ""),
    (840, "clock", "[CLOCK: 14:00] Wrap up Q&A, thank the guest and audience, and close the show."),
]


def load_env_with_agent_key(agent_name: str | None, *, keep_stream_key: bool = False) -> dict[str, str]:
    env = os.environ.copy()
    env.setdefault("PERSONAS_PATH", PERSONAS_PATH)
    env.setdefault("ARTACAST_HOME", ROOT)
    # The RTMPS URL contains the YouTube stream key. Only the compositor pushes it.
    if not keep_stream_key:
        env.pop("YOUTUBE_RTMPS_URL", None)
    if agent_name:
        env_path = os.path.join(AGENT_ENV_DIR, f"{agent_name}.env")
        if os.path.exists(env_path):
            with open(env_path, encoding="utf-8") as f:
                for line in f:
                    line = line.strip()
                    if line and not line.startswith("#") and "=" in line:
                        k, v = line.split("=", 1)
                        env[k.strip()] = v.strip()
    return env


async def reap_process(name: str, proc: asyncio.subprocess.Process):
    if proc.returncode is not None:
        return
    print(f"[Supervisor] Terminating {name} (PID {proc.pid})...")
    with contextlib.suppress(ProcessLookupError):
        proc.terminate()
    try:
        await asyncio.wait_for(proc.wait(), timeout=5.0)
    except asyncio.TimeoutError:
        print(f"[Supervisor] Force-killing {name} (PID {proc.pid})")
        with contextlib.suppress(ProcessLookupError):
            proc.kill()
        await proc.wait()


async def supervise_process(name: str, cmd: list[str], stop_ev: asyncio.Event, agent_env: str | None = None, *, keep_stream_key: bool = False):
    env = load_env_with_agent_key(agent_env, keep_stream_key=keep_stream_key)
    while not stop_ev.is_set():
        proc = await asyncio.create_subprocess_exec(*cmd, env=env)
        print(f"[Supervisor] Started {name} (PID {proc.pid})")
        wait_task = asyncio.create_task(proc.wait())
        stop_task = asyncio.create_task(stop_ev.wait())
        try:
            _, pending = await asyncio.wait({wait_task, stop_task}, return_when=asyncio.FIRST_COMPLETED)
            for p in pending:
                p.cancel()
            if stop_ev.is_set():
                await reap_process(name, proc)
                break
            rc = wait_task.result()
            print(f"[Supervisor] {name} exited (rc={rc}); restarting in 2s...")
            await asyncio.sleep(2.0)
        finally:
            await reap_process(name, proc)


async def run_clock(stop_ev: asyncio.Event):
    await asyncio.sleep(4)
    _, writer = await asyncio.open_connection("127.0.0.1", 8765)
    elapsed = 0
    try:
        for target_sec, ev_type, cue in SCHEDULE_CUES:
            wait_s = max(0, target_sec - elapsed)
            try:
                await asyncio.wait_for(stop_ev.wait(), timeout=wait_s)
                return
            except asyncio.TimeoutError:
                pass
            elapsed = target_sec
            writer.write((json.dumps({"type": ev_type, "cue": cue}) + "\n").encode())
            await writer.drain()
            print(f"[Clock] Sent {ev_type} at {target_sec}s")
        with contextlib.suppress(asyncio.TimeoutError):
            await asyncio.wait_for(stop_ev.wait(), timeout=65)
    finally:
        stop_ev.set()
        writer.close()
        with contextlib.suppress(Exception):
            await writer.wait_closed()


def _py(script: str) -> list[str]:
    return [sys.executable, os.path.join(ROOT, script)]


async def main(room_key: str):
    os.environ["ROOM_KEY"] = room_key
    with open(PERSONAS_PATH, encoding="utf-8") as f:
        personas = json.load(f)

    stop_ev = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGINT, signal.SIGTERM):
        loop.add_signal_handler(sig, stop_ev.set)

    tasks = [
        asyncio.create_task(supervise_process("event_bus", _py("event_bus.py"), stop_ev)),
        asyncio.create_task(supervise_process(
            "audio_visual_compositor", _py("audio_visual_compositor.py"), stop_ev, keep_stream_key=True,
        )),
        asyncio.create_task(supervise_process("host", _py("speaker_agent.py") + ["--role", "host"], stop_ev, agent_env="host")),
        asyncio.create_task(supervise_process("guest", _py("speaker_agent.py") + ["--role", "guest"], stop_ev, agent_env="guest")),
        asyncio.create_task(run_clock(stop_ev)),
    ]

    yt_chat = os.environ.get("YOUTUBE_LIVE_CHAT_ID", "").strip()
    if os.environ.get("PRIVACY_STATUS", "unlisted").lower() == "unlisted":
        for acct in personas.get("audience", {}).keys():
            cmd = _py("audience_agent.py") + ["--account", acct, "--room-key", room_key]
            if yt_chat:
                cmd += ["--live-chat-id", yt_chat]
            tasks.append(asyncio.create_task(supervise_process(
                f"aud_{acct}",
                cmd,
                stop_ev,
                agent_env=acct,
            )))

    await stop_ev.wait()
    await asyncio.gather(*tasks, return_exceptions=True)
    print("[Supervisor] All child processes cleanly reaped.")


if __name__ == "__main__":
    room = sys.argv[1] if len(sys.argv) > 1 else os.environ.get("ROOM_KEY", "")
    if not room:
        raise SystemExit("Set ROOM_KEY or pass the ArtaQuest audience-room key as argv[1].")
    asyncio.run(main(room))
