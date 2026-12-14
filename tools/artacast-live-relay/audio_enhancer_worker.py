#!/usr/bin/env python3
"""Supervised 48 kHz mono PCM speech enhancer worker for artacast-relay.

Framing protocol on stdin/stdout:
  12-byte little-endian header: <III (speaker_id, seq, payload_bytes)
  followed by payload_bytes of s16le 48 kHz mono PCM.

Backends:
  - stub (default / CI): identity pass-through, zero model download.
  - df3: DeepFilterNet3 CPU streaming enhancer (falls back to stub if unavailable).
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


class StubEnhancer:
    name = "stub"

    def process(self, speaker_id: int, pcm_bytes: bytes) -> bytes:
        return pcm_bytes


def build_enhancer(backend: str):
    if backend == "df3":
        try:
            # TODO(phase-2b): instantiate DeepFilterNet3 per-speaker streaming state
            # when `deepfilternet` is baked into tools/artacast-live-relay/Dockerfile.
            import df  # noqa: F401
        except Exception as exc:
            sys.stderr.write(json.dumps({"event": "fallback", "reason": str(exc)}) + "\n")
            sys.stderr.flush()
            return StubEnhancer()
    return StubEnhancer()


def process_stream(inp, outp, errp, backend: str = "stub") -> int:
    enhancer = build_enhancer(backend)
    frames = 0
    while True:
        hdr = inp.read(HEADER_SIZE)
        if not hdr:
            return frames
        if len(hdr) < HEADER_SIZE:
            raise ValueError("truncated-header")
        speaker_id, seq, nbytes = struct.unpack(HEADER_FMT, hdr)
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
        if frames % 50 == 0:
            errp.write(json.dumps({
                "event": "telemetry",
                "backend": enhancer.name,
                "rtf": round(dt / audio_sec, 4),
                "frame_ms": round(dt * 1000.0, 2),
            }) + "\n")
            errp.flush()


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
