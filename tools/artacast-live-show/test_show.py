#!/usr/bin/env python3
"""Unit checks for the audio-only show. No network, no API keys, no GPU.

    python3 test_show.py
"""
import json
import os
import subprocess
import sys
import tempfile
import threading
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

os.environ.setdefault("PERSONAS_PATH", str(HERE / "personas.json"))

from audio_visual_compositor import (  # noqa: E402
    FADE_DURATION_SEC,
    SILENCE_BEFORE_CUT_SEC,
    build_ffmpeg_cmd,
    choose_scene,
    ensure_background,
    esc_drawtext,
    pace_readout,
)
from aquest_auth import ask_path, chat_path, vote_path  # noqa: E402
from speaker_agent import resample_24k_to_16k, resample_24k_to_48k  # noqa: E402

FAILS = 0


def check(cond, label):
    global FAILS
    if cond:
        print(f"PASS  {label}")
    else:
        FAILS += 1
        print(f"FAIL  {label}")


def test_personas():
    data = json.loads((HERE / "personas.json").read_text())
    host = data["speakers"]["host"]
    guest = data["speakers"]["guest"]
    check(host["handle"] == "@emrekarahan", "host is @emrekarahan")
    check(guest["handle"] == "@quester", "guest is @quester")
    check("EEE" in host["department"] and "High Honor" in host["department"], "host card is EEE High Honor")
    check("IAED" in guest["department"], "guest card is IAED")
    check(set(data["audience"]) == {"canerylmz", "duruaksoy", "mertozdemir"}, "audience is the three Bilkent students")
    blob = (HERE / "personas.json").read_text()
    check("vault_" not in blob and "@gmail" not in blob and "password" not in blob.lower(), "personas hold no email, vault id, or password")
    for person in (host, guest, *data["audience"].values()):
        check("email" not in person, f"no email field on {person.get('handle') or person.get('persona', '')[:24]}")
    check("fictional" in host["system"].lower() and "AI-generated" in host["system"], "host discloses fictional AI voices")
    check(host["voice"] == "Fenrir" and guest["voice"] == "Aoede", "approved Gemini voices kept")


def test_switch_and_pace():
    check(abs(SILENCE_BEFORE_CUT_SEC - 2.5) < 1e-9, "silence before a cut is 2.5 s")
    check(abs(FADE_DURATION_SEC - 0.70) < 1e-9, "crossfade is 700 ms")
    now = 100.0
    base = dict(
        current="host",
        forced_split=False,
        now=now,
        last_switch=now - 10,
        transitioning=False,
        speaking={"host": False, "guest": True},
        speech_start={"host": 0.0, "guest": now - 0.5},
        silent_since={"host": now - 2.5, "guest": now},
    )
    check(choose_scene(**base) == "guest", "guest takes the picture after 2.5 s of host silence")
    early = dict(base, silent_since={"host": now - 2.4, "guest": now})
    check(choose_scene(**early) is None, "2.4 s of silence does not cut")
    brief = dict(base, speech_start={"host": 0.0, "guest": now - 0.2})
    check(choose_scene(**brief) is None, "speech under 400 ms does not cut")
    held = dict(base, last_switch=now - 1.0)
    check(choose_scene(**held) is None, "hold time blocks a cut")
    check(choose_scene(**dict(base, forced_split=True, current="host")) == "split", "forced split returns to both cards")
    label, in_zone = pace_readout([10, 80, 10, 80], 40)
    check(in_zone and "ENGAGING" in label, "std inside 29–39 is ENGAGING")
    label, in_zone = pace_readout([30, 31, 30, 31], 30)
    check(not in_zone and "MONOTONE" in label, "a tight window is MONOTONE, not ENGAGING")
    label, in_zone = pace_readout([10, 120, 10, 120, 10, 120], 65)
    check(not in_zone and "ERRATIC" in label, "a wide window is ERRATIC")
    check(esc_drawtext("A: B") == "A\\: B", "drawtext escapes colons")


def test_graph_is_cpu_only():
    personas = json.loads((HERE / "personas.json").read_text())
    cmd = build_ffmpeg_cmd(personas, os.path.join(tempfile.gettempdir(), "artacast-test.flv"))
    text = " ".join(cmd)
    check("libx264" in cmd and "h264_nvenc" not in text and "cuda" not in text and "veo" not in text.lower(), "encoder is CPU libx264, no GPU and no Veo")
    check("AI VOICES" in text and "loudnorm=I=-14" in text, "badge and -14 LUFS loudnorm are in the graph")
    check("expansion=none" in text, "dynamic drawtext does not expand percent tokens")
    check(cmd[-2] == "flv" and "rtmps://" not in text and "EXAMPLE" not in text, "the live sink is a local FLV path, not the ingest URL")
    for token in ("chat", "ask", "vote"):
        path = {"chat": chat_path, "ask": ask_path, "vote": vote_path}[token]()
        check(path.endswith(f"/artacast/live/{token}"), f"audience {token} uses the CastQA route")
    check("/castlive/" not in chat_path(), "draft /castlive path is not used")


def test_resample():
    pcm = (b"\x00\x10" * 240)  # 240 samples at 24 kHz, 10 ms
    up = resample_24k_to_48k(pcm)
    down = resample_24k_to_16k(pcm)
    check(len(up) == 480 * 2, "24 kHz → 48 kHz doubles the samples")
    check(abs(len(down) / 2 - 160) <= 2, "24 kHz → 16 kHz is two-thirds")
    check(resample_24k_to_48k(b"") == b"", "empty PCM stays empty")


def test_ffmpeg_smoke():
    font = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"
    if not os.path.isfile(font) or not shutil_which("ffmpeg"):
        print("SKIP  ffmpeg smoke (ffmpeg or a font is missing)")
        return
    personas = json.loads((HERE / "personas.json").read_text())
    with tempfile.TemporaryDirectory() as td:
        host_fifo = os.path.join(td, "host.pcm")
        guest_fifo = os.path.join(td, "guest.pcm")
        os.mkfifo(host_fifo)
        os.mkfifo(guest_fifo)
        personas["speakers"]["host"]["fifo"] = host_fifo
        personas["speakers"]["guest"]["fifo"] = guest_fifo
        bg = os.path.join(td, "bg.png")
        out = os.path.join(td, "out.mp4")
        os.environ["FONT_HEAD"] = font
        os.environ["FONT_BODY"] = font
        os.environ["COSMOS_BG"] = bg
        # rebuild module-level paths already captured at import — pass via the
        # function defaults by patching the globals the command builder reads.
        import audio_visual_compositor as comp
        comp.FONT_HEAD = font
        comp.FONT_BODY = font
        comp.BG_IMAGE = bg
        ensure_background(bg)
        for overlay in (comp.CAPTIONS_FILE, comp.PACE_INZONE_FILE, comp.PACE_OUTZONE_FILE, comp.QA_OVERLAY_FILE):
            Path(overlay).write_text("")
        stop = threading.Event()

        def feed(path):
            silence = b"\x00" * 1920
            try:
                with open(path, "wb", buffering=0) as pipe:
                    while not stop.is_set():
                        pipe.write(silence)
            except BrokenPipeError:
                return

        threads = [threading.Thread(target=feed, args=(p,), daemon=True) for p in (host_fifo, guest_fifo)]
        for t in threads:
            t.start()
        cmd = build_ffmpeg_cmd(personas, out, limit_sec=1.0)
        # The live graph's zmq receiver binds 5555. A busy port is a skip, not a pass.
        proc = subprocess.run(cmd, capture_output=True, timeout=40)
        stop.set()
        if proc.returncode != 0:
            err = proc.stderr.decode("utf-8", "ignore")[-800:]
            check(False, "ffmpeg CPU graph produced a 1s mp4\n" + err)
            return
        check(os.path.getsize(out) > 1000, "ffmpeg CPU graph produced a 1s mp4")


def shutil_which(name):
    from shutil import which
    return which(name)


def main():
    test_personas()
    test_switch_and_pace()
    test_graph_is_cpu_only()
    test_resample()
    test_ffmpeg_smoke()
    if FAILS:
        print(f"\n{FAILS} failed")
        return 1
    print("\nshow tests passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
