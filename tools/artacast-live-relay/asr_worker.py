#!/usr/bin/env python3
"""
Streaming 16 kHz mono s16le PCM -> JSONL speech transcript worker for ArtaCast Live relay.

Reads raw 16 kHz 16-bit little-endian mono PCM on stdin and writes JSON lines on stdout:
  {
    "text": "...",
    "final": false|true,
    "start_s": 12.4,
    "end_s": 15.1,
    "words": [{"word": "...", "start_s": 12.42, "end_s": 12.68}]
  }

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


def emit(obj: dict) -> None:
    sys.stdout.write(json.dumps(obj, ensure_ascii=False) + "\n")
    sys.stdout.flush()


def extract_words(segments, offset_s: float, max_end_s=None) -> list[dict]:
    """Extract stream-aligned word timestamps from faster_whisper segments."""
    base_s = max(0.0, float(offset_s)) if math.isfinite(offset_s) else 0.0
    cap_s = None
    if max_end_s is not None:
        try:
            v = float(max_end_s)
            if math.isfinite(v) and v >= base_s:
                cap_s = v
        except (TypeError, ValueError):
            cap_s = None

    out: list[dict] = []
    for seg in segments:
        raw_words = getattr(seg, "words", None) or ()
        for w in raw_words:
            token = str(getattr(w, "word", "") or "").strip()
            if not token:
                continue
            raw_start = getattr(w, "start", None)
            raw_end = getattr(w, "end", None)
            if raw_start is None or raw_end is None:
                continue
            try:
                s_rel = float(raw_start)
                e_rel = float(raw_end)
            except (TypeError, ValueError):
                continue
            if not (math.isfinite(s_rel) and math.isfinite(e_rel)):
                continue
            w_start = base_s + max(0.0, s_rel)
            w_end = base_s + max(0.0, e_rel)
            if cap_s is not None:
                w_start = min(w_start, cap_s)
                w_end = min(w_end, cap_s)
            if w_end < w_start:
                w_end = w_start
            w_start_r = round(w_start, 3)
            w_end_r = round(max(w_end, w_start_r), 3)
            out.append({"word": token, "start_s": w_start_r, "end_s": w_end_r})
    return out


def build_transcript_event(segments, is_final: bool, start_s: float, end_s: float):
    """Build one JSONL transcript event with segment text and word-level timestamps."""
    seg_list = list(segments)
    text = " ".join(
        s.text.strip() for s in seg_list if getattr(s, "text", None) and s.text.strip()
    ).strip()
    if not text:
        return None
    seg_start = round(max(0.0, float(start_s)), 2)
    seg_end = round(max(seg_start, float(end_s)), 2)
    words = extract_words(seg_list, offset_s=seg_start, max_end_s=seg_end)
    return {
        "text": text,
        "final": bool(is_final),
        "start_s": seg_start,
        "end_s": seg_end,
        "words": words,
    }


def process_pcm_stream(stdin_buf, transcribe_fn, emit_fn=emit) -> None:
    """Read 16 kHz s16le mono PCM frames, run transcribe_fn per utterance, emit JSON events."""
    stream_frames = 0
    utter_buf = bytearray()
    utter_start_frame = 0
    voiced_frames = 0
    quiet_frames = 0
    since_interim = 0

    def transcribe_buffer(is_final: bool) -> None:
        if len(utter_buf) < FRAME_BYTES * 3:
            return
        segs = transcribe_fn(bytes(utter_buf), is_final)
        ev = build_transcript_event(
            segs,
            is_final=is_final,
            start_s=utter_start_frame * 0.1,
            end_s=stream_frames * 0.1,
        )
        if ev is not None:
            emit_fn(ev)

    while True:
        chunk = stdin_buf.read(FRAME_BYTES)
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

    def transcribe_pcm(pcm_bytes: bytes, is_final: bool):
        pcm = np.frombuffer(pcm_bytes, dtype=np.int16).astype(np.float32) / 32768.0
        segs, _ = model.transcribe(
            pcm,
            language=lang,
            beam_size=1 if not is_final else 2,
            best_of=1,
            vad_filter=False,
            condition_on_previous_text=False,
            without_timestamps=False,
            word_timestamps=True,
        )
        return segs

    process_pcm_stream(sys.stdin.buffer, transcribe_pcm, emit)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
