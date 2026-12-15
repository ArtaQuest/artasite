#!/usr/bin/env python3
"""Unit tests for tools/artacast-live-relay/asr_worker.py (no faster_whisper required)."""
import struct
import unittest

import asr_worker


class TestAsrWorker(unittest.TestCase):
    def test_utterance_end_s_trims_full_pause_tail(self) -> None:
        # Utterance started at frame 10 (1.0 s), finalised at frame 45 after 5 quiet frames (0.5 s)
        self.assertEqual(
            asr_worker.utterance_end_s(10, 45, asr_worker.PAUSE_FRAMES),
            4.0,
        )

    def test_utterance_end_s_trims_partial_quiet_at_eof(self) -> None:
        # Stream ended with 3 trailing quiet frames before hitting PAUSE_FRAMES
        self.assertEqual(asr_worker.utterance_end_s(10, 43, 3), 4.0)

    def test_utterance_end_s_keeps_active_speech_end(self) -> None:
        # Interim or max-utterance finalisation while still speaking (quiet_frames == 0)
        self.assertEqual(asr_worker.utterance_end_s(10, 40, 0), 4.0)

    def test_utterance_end_s_clamps_negative_quiet_frames(self) -> None:
        self.assertEqual(asr_worker.utterance_end_s(10, 40, -4), 4.0)

    def test_utterance_end_s_floors_above_start(self) -> None:
        # Even if quiet_frames exceeds utterance length, end_s stays strictly > start_s
        self.assertEqual(asr_worker.utterance_end_s(10, 12, asr_worker.PAUSE_FRAMES), 1.1)

    def test_rms_s16le_silence_and_speech_gate(self) -> None:
        self.assertEqual(asr_worker.rms_s16le(b""), 0.0)
        self.assertEqual(asr_worker.rms_s16le(b"\x01"), 0.0)
        silent = b"\x00\x00" * asr_worker.FRAME_SAMPLES
        self.assertLess(asr_worker.rms_s16le(silent), asr_worker.RMS_SPEECH)
        loud = struct.pack("<h", 2000) * asr_worker.FRAME_SAMPLES
        self.assertGreaterEqual(asr_worker.rms_s16le(loud), asr_worker.RMS_SPEECH)


if __name__ == "__main__":
    unittest.main()
