import hashlib
import io
import json
import os
import struct
import tempfile
import unittest
from audio_enhancer_worker import (
    HEADER_FMT,
    MAX_FRAME_BYTES,
    PINNED_DF3_MODEL_NAME,
    PINNED_DF3_PACKAGE,
    PINNED_TORCH_PACKAGE,
    check_backend,
    process_stream,
    verify_model_dir,
)


def _make_fake_model_dir(root: str, tamper_manifest: bool = False) -> tuple[str, str]:
    ckpt_dir = os.path.join(root, "checkpoints")
    os.makedirs(ckpt_dir, exist_ok=True)
    cfg = os.path.join(root, "config.ini")
    wt = os.path.join(ckpt_dir, "model.ckpt")
    with open(cfg, "wb") as f:
        f.write(b"[df]\nsr = 48000\n")
    with open(wt, "wb") as f:
        f.write(b"fake-df3-weights-v3")
    with open(cfg, "rb") as f:
        cfg_h = hashlib.sha256(f.read()).hexdigest()
    with open(wt, "rb") as f:
        wt_h = hashlib.sha256(f.read()).hexdigest()
    manifest = os.path.join(root, "model.sha256")
    with open(manifest, "w", encoding="utf-8") as f:
        f.write(f"{cfg_h}  config.ini\n")
        f.write(f"{'0' * 64 if tamper_manifest else wt_h}  checkpoints/model.ckpt\n")
    combined = hashlib.sha256()
    combined.update(b"config.ini\0" + cfg_h.encode("ascii") + b"\n")
    combined.update(b"checkpoints/model.ckpt\0" + wt_h.encode("ascii") + b"\n")
    return root, combined.hexdigest()


class _ExplodingEnhancer:
    name = "df3"

    def __init__(self):
        self.calls = 0

    def process(self, speaker_id: int, pcm_bytes: bytes) -> bytes:
        self.calls += 1
        if self.calls == 2:
            raise RuntimeError("simulated-oom")
        return pcm_bytes

    def close(self) -> None:
        pass


class _StatefulDummyEnhancer:
    """Verifies per-speaker routing passes distinct speaker_ids intact."""

    name = "dummy"

    def __init__(self):
        self.seen = {}

    def process(self, speaker_id: int, pcm_bytes: bytes) -> bytes:
        self.seen[speaker_id] = self.seen.get(speaker_id, 0) + 1
        return pcm_bytes

    def close(self) -> None:
        pass


class AudioEnhancerWorkerTest(unittest.TestCase):
    def test_pinned_metadata(self):
        self.assertEqual(PINNED_DF3_MODEL_NAME, "DeepFilterNet3")
        self.assertIn("==", PINNED_DF3_PACKAGE)
        self.assertIn("+cpu", PINNED_TORCH_PACKAGE)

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
        events = [json.loads(line) for line in errp.getvalue().splitlines() if line.strip()]
        self.assertEqual(events[0]["event"], "ready")
        self.assertEqual(events[0]["backend"], "stub")

    def test_truncated_header_raises(self):
        inp = io.BytesIO(b"\x01\x02\x03")
        with self.assertRaisesRegex(ValueError, "truncated-header"):
            process_stream(inp, io.BytesIO(), io.StringIO(), backend="stub")

    def test_truncated_payload_raises(self):
        inp = io.BytesIO(struct.pack(HEADER_FMT, 1, 0, 100) + b"\x00" * 10)
        with self.assertRaisesRegex(ValueError, "truncated-payload"):
            process_stream(inp, io.BytesIO(), io.StringIO(), backend="stub")

    def test_oversized_frame_raises(self):
        inp = io.BytesIO(struct.pack(HEADER_FMT, 1, 0, MAX_FRAME_BYTES + 1))
        with self.assertRaisesRegex(ValueError, "frame-too-large"):
            process_stream(inp, io.BytesIO(), io.StringIO(), backend="stub")

    def test_verify_model_dir_checks_manifest_and_expected_sha(self):
        with tempfile.TemporaryDirectory() as tmp:
            model_dir, digest = _make_fake_model_dir(tmp)
            ok, reason, got = verify_model_dir(model_dir, expected_sha256=digest)
            self.assertTrue(ok)
            self.assertEqual(reason, "ok")
            self.assertEqual(got, digest)

            ok_bad, reason_bad, _ = verify_model_dir(model_dir, expected_sha256="f" * 64)
            self.assertFalse(ok_bad)
            self.assertEqual(reason_bad, "df3-checksum-mismatch")

        with tempfile.TemporaryDirectory() as tmp_bad:
            bad_dir, _ = _make_fake_model_dir(tmp_bad, tamper_manifest=True)
            ok_tamper, reason_tamper, _ = verify_model_dir(bad_dir)
            self.assertFalse(ok_tamper)
            self.assertIn("df3-checksum-mismatch", reason_tamper)

        ok_missing, reason_missing, _ = verify_model_dir("/nonexistent/df3/dir")
        self.assertFalse(ok_missing)
        self.assertEqual(reason_missing, "df3-model-dir-missing")

    def test_missing_df3_falls_back_cleanly(self):
        pcm = b"\x00\x00" * 160
        inp = io.BytesIO(struct.pack(HEADER_FMT, 2, 1, len(pcm)) + pcm)
        outp = io.BytesIO()
        errp = io.StringIO()
        env = {"DF3_MODEL_DIR": "/nonexistent/df3/model"}
        self.assertEqual(process_stream(inp, outp, errp, backend="df3", env=env), 1)
        events = [json.loads(line) for line in errp.getvalue().splitlines() if line.strip()]
        fb = [e for e in events if e.get("event") == "fallback"]
        self.assertTrue(len(fb) >= 1)
        self.assertEqual(fb[0]["from"], "df3")
        self.assertIn(fb[0]["to"], ("rnnoise", "stub"))
        self.assertEqual(fb[0]["reason"], "df3-model-dir-missing")

    def test_runtime_exception_falls_back_without_crashing(self):
        pcm = b"\x10\x00" * 480
        stream = b"".join(struct.pack(HEADER_FMT, 1, i, len(pcm)) + pcm for i in range(3))
        outp = io.BytesIO()
        errp = io.StringIO()
        frames = process_stream(io.BytesIO(stream), outp, errp, backend="df3", enhancer_override=_ExplodingEnhancer())
        self.assertEqual(frames, 3)
        events = [json.loads(line) for line in errp.getvalue().splitlines() if line.strip()]
        fb = [e for e in events if e.get("event") == "fallback"]
        self.assertEqual(len(fb), 1)
        self.assertEqual(fb[0]["to"], "stub")
        self.assertIn("runtime-error:RuntimeError", fb[0]["reason"])

    def test_telemetry_emitted_every_50_frames_and_per_speaker_routing(self):
        pcm = b"\x00\x00" * 960
        stream = b"".join(
            struct.pack(HEADER_FMT, (i % 3) + 1, i, len(pcm)) + pcm for i in range(50)
        )
        dummy = _StatefulDummyEnhancer()
        outp = io.BytesIO()
        errp = io.StringIO()
        frames = process_stream(io.BytesIO(stream), outp, errp, backend="stub", enhancer_override=dummy)
        self.assertEqual(frames, 50)
        self.assertEqual(set(dummy.seen.keys()), {1, 2, 3})
        events = [json.loads(line) for line in errp.getvalue().splitlines() if line.strip()]
        telem = [e for e in events if e.get("event") == "telemetry"]
        self.assertEqual(len(telem), 1)
        self.assertIn("rtf", telem[0])
        self.assertIn("frame_ms", telem[0])
        self.assertIn("max_frame_ms", telem[0])

    def test_check_backend_helper(self):
        ok_stub, info_stub = check_backend("stub", env={})
        self.assertTrue(ok_stub)
        self.assertEqual(info_stub["active"], "stub")
        ok_df3, info_df3 = check_backend("df3", env={"DF3_MODEL_DIR": "/nonexistent/df3"})
        self.assertFalse(ok_df3)
        self.assertIn(info_df3["active"], ("rnnoise", "stub"))


if __name__ == "__main__":
    unittest.main()
