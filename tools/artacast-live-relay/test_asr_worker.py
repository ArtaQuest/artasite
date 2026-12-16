import io
import math
import os
import struct
import types
import unittest

import asr_worker


def _make_word(word: str, start, end):
    return types.SimpleNamespace(word=word, start=start, end=end)


def _make_seg(text: str, words=None):
    return types.SimpleNamespace(text=text, words=words)


def _frame(amplitude: int) -> bytes:
    return struct.pack(f"<{asr_worker.FRAME_SAMPLES}h", *([amplitude] * asr_worker.FRAME_SAMPLES))


class AsrWorkerWordTimestampsTest(unittest.TestCase):
    def test_build_transcript_event_handles_generator_and_offsets_words(self):
        def seg_gen():
            yield _make_seg(
                " Hello world",
                [
                    _make_word(" Hello", 0.12, 0.48),
                    _make_word(" world ", 0.52, 0.91),
                ],
            )
            yield _make_seg(
                " again",
                [_make_word(" again", 1.05, 1.44)],
            )

        ev = asr_worker.build_transcript_event(seg_gen(), is_final=True, start_s=10.0, end_s=12.0)
        self.assertIsNotNone(ev)
        self.assertEqual(ev["text"], "Hello world again")
        self.assertTrue(ev["final"])
        self.assertEqual(ev["start_s"], 10.0)
        self.assertEqual(ev["end_s"], 12.0)
        self.assertEqual(
            ev["words"],
            [
                {"word": "Hello", "start_s": 10.12, "end_s": 10.48},
                {"word": "world", "start_s": 10.52, "end_s": 10.91},
                {"word": "again", "start_s": 11.05, "end_s": 11.44},
            ],
        )

    def test_extract_words_clamps_bounds_and_skips_invalid_entries(self):
        segs = [
            _make_seg(
                "edge cases",
                [
                    _make_word("   ", 0.1, 0.2),
                    _make_word("nan_start", math.nan, 0.4),
                    _make_word("none_end", 0.1, None),
                    _make_word("neg", -0.5, 0.3),
                    _make_word("inverted", 0.8, 0.6),
                    _make_word("past_end", 1.9, 2.7),
                ],
            ),
            _make_seg("no_words_attr", None),
        ]
        words = asr_worker.extract_words(segs, offset_s=5.0, max_end_s=7.0)
        self.assertEqual(
            words,
            [
                {"word": "neg", "start_s": 5.0, "end_s": 5.3},
                {"word": "inverted", "start_s": 5.8, "end_s": 5.8},
                {"word": "past_end", "start_s": 6.9, "end_s": 7.0},
            ],
        )

    def test_build_transcript_event_returns_none_for_blank_segments(self):
        ev = asr_worker.build_transcript_event([_make_seg("   ", [])], is_final=True, start_s=0.0, end_s=1.0)
        self.assertIsNone(ev)

    def test_process_pcm_stream_emits_interim_and_final_word_timestamps(self):
        # 5 silent frames (0.5 s) + 15 voiced frames (1.5 s) + 5 silent frames (0.5 s pause)
        pcm = (_frame(0) * 5) + (_frame(1000) * 15) + (_frame(0) * 5)
        calls = []

        def fake_transcribe(raw_pcm: bytes, is_final: bool):
            dur_s = len(raw_pcm) / (asr_worker.SAMPLE_RATE * 2)
            calls.append((dur_s, is_final))
            if not is_final:
                return iter([_make_seg("testing one", [_make_word("testing", 0.05, 0.45), _make_word("one", 0.5, 0.85)])])
            return iter([
                _make_seg(
                    "testing one two",
                    [
                        _make_word("testing", 0.05, 0.45),
                        _make_word("one", 0.5, 0.85),
                        _make_word("two", 0.9, 1.35),
                    ],
                )
            ])

        emitted = []
        asr_worker.process_pcm_stream(io.BytesIO(pcm), fake_transcribe, emitted.append)

        self.assertEqual(len(emitted), 2)
        interim, final = emitted
        self.assertFalse(interim["final"])
        self.assertEqual(interim["start_s"], 0.5)
        self.assertEqual(interim["end_s"], 1.7)
        self.assertEqual(
            interim["words"],
            [
                {"word": "testing", "start_s": 0.55, "end_s": 0.95},
                {"word": "one", "start_s": 1.0, "end_s": 1.35},
            ],
        )

        self.assertTrue(final["final"])
        self.assertEqual(final["text"], "testing one two")
        self.assertEqual(final["start_s"], 0.5)
        self.assertEqual(final["end_s"], 2.5)
        self.assertEqual(
            final["words"],
            [
                {"word": "testing", "start_s": 0.55, "end_s": 0.95},
                {"word": "one", "start_s": 1.0, "end_s": 1.35},
                {"word": "two", "start_s": 1.4, "end_s": 1.85},
            ],
        )

    def test_main_enables_word_timestamps_in_transcribe_call(self):
        src_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "asr_worker.py")
        with open(src_path, "r", encoding="utf-8") as fh:
            text = fh.read()
        self.assertIn("word_timestamps=True", text)
        self.assertIn("without_timestamps=False", text)


if __name__ == "__main__":
    unittest.main()
