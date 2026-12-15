#!/usr/bin/env python3
"""
Streaming 16 kHz mono s16le PCM -> JSONL speech transcript worker for ArtaCast Live relay.

Reads raw 16 kHz 16-bit little-endian mono PCM on stdin and writes JSON lines on stdout:
  {"text": "...", "final": false|true, "start_s": 12.4, "end_s": 15.1}

Optional on the relay: `python3 asr_worker.py --check` exits 0 only when faster_whisper is
installed, so development/CI runners without Python ASR skip it cleanly without affecting
the FFmpeg RTMPS broadcast pipeline.
"""
import json
import math
import os
import struct
import sys

SAMPLE_RATE = 16000
FRAME_SAMPLES = 1600          # 100 ms per frame
FRAME_BYTES = FRAME_SAMPLES * 2
RMS_SPEECH = 260.0            # ~ -42 dBFS speech gate
PAUSE_FRAMES = 5              # 500 ms silence finalises an utterance
INTERIM_FRAMES = 12           # emit interim hypothesis every 1.2 s while speaking
MAX_UTTER_FRAMES = 140        # force-finalise at 14 s so captions stay snappy


def check_only() -> int:
    try:
        import faster_whisper  # noqa: F401
        import numpy  # noqa: F401
        return 0
    except Exception:
        return 1


def rms_s16le(buf: bytes) -> float:
    n = len(buf) // 2
    if n <= 0:
        return 0.0
    samples = struct.unpack(f"<{n}h", buf[: n * 2])
    acc = 0.0
    for s in samples:
        acc += float(s) * float(s)
    return math.sqrt(acc / n)


def utterance_end_s(utter_start_frame: int, stream_frames: int, quiet_frames: int) -> float:
    """Return utterance end time in seconds with the trailing pause silence trimmed."""
    end_frame = max(utter_start_frame + 1, stream_frames - max(0, quiet_frames))
    return round(end_frame * 0.1, 2)


def emit(obj: dict) -> None:
    sys.stdout.write(json.dumps(obj, ensure_ascii=False) + "\n")
    sys.stdout.flush()


def main() -> int:
    if "--check" in sys.argv:
        return check_only()

    try:
        import numpy as np
        from faster_whisper import WhisperModel
    except Exception as exc:
        emit({"status": "unavailable", "reason": str(exc)})
        return 0

    model_name = os.environ.get("ASR_MODEL", "base")
    compute_type = os.environ.get("ASR_COMPUTE", "int8")
    threads = max(1, int(os.environ.get("ASR_THREADS", "2")))
    lang = os.environ.get("ASR_LANG", "").strip() or None

    try:
        model = WhisperModel(model_name, device="cpu", compute_type=compute_type, cpu_threads=threads)
    except Exception as exc:
        emit({"status": "unavailable", "reason": str(exc)})
        return 0

    emit({"status": "ready", "model": model_name})

    stream_frames = 0
    utter_buf = bytearray()
    utter_start_frame = 0
    voiced_frames = 0
    quiet_frames = 0
    since_interim = 0

    def transcribe_buffer(is_final: bool) -> None:
        if len(utter_buf) < FRAME_BYTES * 3:
            return
        pcm = np.frombuffer(bytes(utter_buf), dtype=np.int16).astype(np.float32) / 32768.0
        # Keep without_timestamps=True in this PR; enabling word_timestamps is a planned follow-up.
        segs, _ = model.transcribe(
            pcm,
            language=lang,
            beam_size=1 if not is_final else 2,
            best_of=1,
            vad_filter=False,
            condition_on_previous_text=False,
            without_timestamps=True,
        )
        text = " ".join(s.text.strip() for s in segs if s.text and s.text.strip()).strip()
        if text:
            emit({
                "text": text,
                "final": is_final,
                "start_s": round(utter_start_frame * 0.1, 2),
                "end_s": utterance_end_s(utter_start_frame, stream_frames, quiet_frames),
            })

    stdin = sys.stdin.buffer
    while True:
        chunk = stdin.read(FRAME_BYTES)
        if not chunk:
            if voiced_frames > 0:
                transcribe_buffer(True)
            break
        if len(chunk) < FRAME_BYTES:
            chunk = chunk + b"\x00" * (FRAME_BYTES - len(chunk))

        stream_frames += 1
        speaking = rms_s16le(chunk) >= RMS_SPEECH

        if speaking:
            if voiced_frames == 0:
                utter_start_frame = max(0, stream_frames - 1)
            utter_buf.extend(chunk)
            voiced_frames += 1
            quiet_frames = 0
            since_interim += 1
            if voiced_frames >= MAX_UTTER_FRAMES:
                transcribe_buffer(True)
                utter_buf.clear()
                voiced_frames = 0
                quiet_frames = 0
                since_interim = 0
            elif since_interim >= INTERIM_FRAMES:
                transcribe_buffer(False)
                since_interim = 0
        elif voiced_frames > 0:
            utter_buf.extend(chunk)
            quiet_frames += 1
            if quiet_frames >= PAUSE_FRAMES:
                transcribe_buffer(True)
                utter_buf.clear()
                voiced_frames = 0
                quiet_frames = 0
                since_interim = 0

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
