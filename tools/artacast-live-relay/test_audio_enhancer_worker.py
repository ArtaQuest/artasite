import io
import json
import struct
import unittest
from audio_enhancer_worker import HEADER_FMT, MAX_FRAME_BYTES, process_stream


class AudioEnhancerWorkerTest(unittest.TestCase):
    def test_stub_roundtrip(self):
        pcm = b"\x01\x02" * 480
        inp = io.BytesIO(struct.pack(HEADER_FMT, 1, 0, len(pcm)) + pcm)
        outp = io.BytesIO()
        errp = io.StringIO()
        frames = process_stream(inp, outp, errp, backend="stub")
        self.assertEqual(frames, 1)
        outp.seek(0)
        spk, seq, nbytes = struct.unpack(HEADER_FMT, outp.read(12))
        self.assertEqual((spk, seq, nbytes), (1, 0, len(pcm)))
        self.assertEqual(outp.read(nbytes), pcm)

    def test_truncated_frame_raises(self):
        inp = io.BytesIO(struct.pack(HEADER_FMT, 1, 0, 100) + b"\x00" * 10)
        with self.assertRaises(ValueError):
            process_stream(inp, io.BytesIO(), io.StringIO(), backend="stub")

    def test_oversized_frame_raises(self):
        inp = io.BytesIO(struct.pack(HEADER_FMT, 1, 0, MAX_FRAME_BYTES + 1))
        with self.assertRaisesRegex(ValueError, "frame-too-large"):
            process_stream(inp, io.BytesIO(), io.StringIO(), backend="stub")

    def test_missing_df3_falls_back_to_stub(self):
        pcm = b"\x00\x00" * 160
        inp = io.BytesIO(struct.pack(HEADER_FMT, 2, 1, len(pcm)) + pcm)
        outp = io.BytesIO()
        errp = io.StringIO()
        self.assertEqual(process_stream(inp, outp, errp, backend="df3"), 1)
        ev = json.loads(errp.getvalue().strip().splitlines()[0])
        self.assertEqual(ev["event"], "fallback")
        self.assertEqual(ev["reason"], "df3-not-implemented")


if __name__ == "__main__":
    unittest.main()
