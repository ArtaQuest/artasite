#!/usr/bin/env python3
"""Supervised 48 kHz mono PCM speech enhancer worker for artacast-relay.

Framing protocol on stdin/stdout:
  12-byte little-endian header: <III (speaker_id, seq, payload_bytes)
  followed by payload_bytes of s16le 48 kHz mono PCM.

Backends:
  - stub (default / CI): identity pass-through, zero model download.
  - df3: not yet implemented in Phase 1; logs explicit fallback event and uses stub.
"""
import json
import os
import struct
import sys
import time

HEADER_FMT = "<III"
HEADER_SIZE = struct.calcsize(HEADER_FMT)
SAMPLE_RATE = 48000
BYTES_PER_SAMPLE = 2
MAX_FRAME_BYTES = SAMPLE_RATE * BYTES_PER_SAMPLE * 2  # 2 s @ 48 kHz s16le mono (192000 bytes)


class StubEnhancer:
    name = "stub"

    def process(self, speaker_id: int, pcm_bytes: bytes) -> bytes:
        return pcm_bytes


def build_enhancer(backend: str, errp=None):
    out_err = errp if errp is not None else sys.stderr
    if backend == "df3":
        # Phase 2b: DF3 streaming integration is deferred pending 4-vCPU relay headroom benchmarks.
        out_err.write(json.dumps({"event": "fallback", "reason": "df3-not-implemented"}) + "\n")
        out_err.flush()
        return StubEnhancer()
    return StubEnhancer()


def process_stream(inp, outp, errp, backend: str = "stub") -> int:
    enhancer = build_enhancer(backend, errp=errp)
    frames = 0
    win_frames = 0
    sum_dt = 0.0
    sum_audio_sec = 0.0
    max_dt = 0.0
    while True:
        hdr = inp.read(HEADER_SIZE)
        if not hdr:
            return frames
        if len(hdr) < HEADER_SIZE:
            raise ValueError("truncated-header")
        speaker_id, seq, nbytes = struct.unpack(HEADER_FMT, hdr)
        if nbytes > MAX_FRAME_BYTES:
            raise ValueError("frame-too-large")
        pcm = inp.read(nbytes)
        if len(pcm) < nbytes:
            raise ValueError("truncated-payload")
        t0 = time.perf_counter()
        out_pcm = enhancer.process(speaker_id, pcm)
        dt = time.perf_counter() - t0
        audio_sec = max(len(pcm) / (SAMPLE_RATE * BYTES_PER_SAMPLE), 1e-6)
        outp.write(struct.pack(HEADER_FMT, speaker_id, seq, len(out_pcm)))
        outp.write(out_pcm)
        outp.flush()
        frames += 1
        win_frames += 1
        sum_dt += dt
        sum_audio_sec += audio_sec
        if dt > max_dt:
            max_dt = dt
        if win_frames >= 50:
            errp.write(json.dumps({
                "event": "telemetry",
                "backend": enhancer.name,
                "rtf": round(sum_dt / max(sum_audio_sec, 1e-6), 4),
                "frame_ms": round((sum_dt / win_frames) * 1000.0, 2),
                "max_frame_ms": round(max_dt * 1000.0, 2),
            }) + "\n")
            errp.flush()
            win_frames = 0
            sum_dt = 0.0
            sum_audio_sec = 0.0
            max_dt = 0.0


def main() -> int:
    backend = os.environ.get("CAST_AUDIO_ENHANCER_BACKEND", "stub")
    try:
        process_stream(sys.stdin.buffer, sys.stdout.buffer, sys.stderr, backend=backend)
        return 0
    except ValueError as exc:
        sys.stderr.write(json.dumps({"event": "error", "error": str(exc)}) + "\n")
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
