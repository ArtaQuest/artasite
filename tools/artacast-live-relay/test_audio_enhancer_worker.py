from __future__ import annotations

import hashlib
import io
import json
import os
import re
import shlex
import struct
import tempfile
import time
import unittest
from audio_enhancer_worker import (
    DEFAULT_DF3_MODEL_DIR,
    DeepFilterNet3Enhancer,
    HEADER_FMT,
    MAX_FRAME_BYTES,
    PINNED_DF3_MODEL_NAME,
    PINNED_DF3_PACKAGE,
    PINNED_TORCH_PACKAGE,
    check_backend,
    process_stream,
    verify_model_dir,
)


def _make_fake_model_dir(root: str, tamper_manifest: bool = False, ckpt_name: str = "model.ckpt") -> tuple[str, str]:
    ckpt_dir = os.path.join(root, "checkpoints")
    os.makedirs(ckpt_dir, exist_ok=True)
    cfg = os.path.join(root, "config.ini")
    wt = os.path.join(ckpt_dir, ckpt_name)
    with open(cfg, "wb") as f:
        f.write(b"[df]\nsr = 48000\n")
    with open(wt, "wb") as f:
        f.write(b"fake-df3-weights-v3")
    with open(cfg, "rb") as f:
        cfg_h = hashlib.sha256(f.read()).hexdigest()
    with open(wt, "rb") as f:
        wt_h = hashlib.sha256(f.read()).hexdigest()
    rel_wt = f"checkpoints/{ckpt_name}"
    manifest = os.path.join(root, "model.sha256")
    with open(manifest, "w", encoding="utf-8") as f:
        f.write(f"{cfg_h}  config.ini\n")
        f.write(f"{'0' * 64 if tamper_manifest else wt_h}  {rel_wt}\n")
    combined = hashlib.sha256()
    combined.update(b"config.ini\0" + cfg_h.encode("ascii") + b"\n")
    combined.update(rel_wt.encode("utf-8") + b"\0" + wt_h.encode("ascii") + b"\n")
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

    def __init__(self, sleep_sec: float = 0.0, name: str = "dummy"):
        self.seen = {}
        self.sleep_sec = sleep_sec
        self.name = name

    def process(self, speaker_id: int, pcm_bytes: bytes) -> bytes:
        self.seen[speaker_id] = self.seen.get(speaker_id, 0) + 1
        if self.sleep_sec > 0:
            time.sleep(self.sleep_sec)
        return pcm_bytes

    def close(self) -> None:
        pass


def _build_mock_df3_runtime():
    """Lightweight numpy-backed mock of torch + libdf + DfNet to verify streaming statefulness."""
    import numpy as np

    class _Handle:
        def __init__(self, lst, fn):
            self._lst = lst
            self._fn = fn

        def remove(self):
            if self._fn in self._lst:
                self._lst.remove(self._fn)

    class _Tensor:
        def __init__(self, arr):
            self._arr = np.asarray(arr)

        @property
        def shape(self):
            return self._arr.shape

        @property
        def ndim(self):
            return self._arr.ndim

        @property
        def dtype(self):
            return self._arr.dtype

        def __getitem__(self, idx):
            return _Tensor(self._arr[idx])

        def __setitem__(self, idx, val):
            self._arr[idx] = val._arr if isinstance(val, _Tensor) else val

        def __mul__(self, other):
            o = other._arr if isinstance(other, _Tensor) else other
            return _Tensor(self._arr * o)

        def sum(self, dim=None):
            return _Tensor(self._arr.sum(axis=dim))

        def unsqueeze(self, dim):
            return _Tensor(np.expand_dims(self._arr, axis=dim))

        def squeeze(self, dim):
            return _Tensor(np.squeeze(self._arr, axis=dim))

        @property
        def device(self):
            return None

        def view(self, *shape):
            if len(shape) == 1 and isinstance(shape[0], (tuple, list)):
                shape = tuple(shape[0])
            return _Tensor(self._arr.reshape(shape))

        def permute(self, *dims):
            return _Tensor(np.transpose(self._arr, dims))

        def contiguous(self):
            return _Tensor(np.ascontiguousarray(self._arr))

        def detach(self):
            return _Tensor(self._arr.copy())

        def cpu(self):
            return self

        def numpy(self):
            return self._arr

    class _FakeGRU:
        def __init__(self):
            self._pre = []
            self._post = []
            self.received_h = []

        def register_forward_pre_hook(self, fn):
            self._pre.append(fn)
            return _Handle(self._pre, fn)

        def register_forward_hook(self, fn):
            self._post.append(fn)
            return _Handle(self._post, fn)

        def __call__(self, x, h=None):
            args = (x,) if h is None else (x, h)
            for fn in self._pre:
                res = fn(self, args)
                if res is not None:
                    args = res
            x_in = args[0]
            h_in = args[1] if len(args) > 1 else _Tensor(np.zeros((1, 1, 1), dtype=np.float32))
            self.received_h.append(float(h_in.numpy().ravel()[0]))
            # Accumulate state across hops so persistent GRU state diverges from stateless zero-init.
            h_next = _Tensor(h_in.numpy() + np.float32(x_in.shape[1]))
            out = (x_in, h_next)
            for fn in self._post:
                fn(self, args, out)
            return out

    class _FakeConv0:
        def __init__(self):
            self._post = []
            self.seen_input_t = []

        def register_forward_hook(self, fn):
            self._post.append(fn)
            return _Handle(self._post, fn)

        def __call__(self, x):
            self.seen_input_t.append(int(x.shape[2]))
            out = x
            for fn in self._post:
                r = fn(self, (x,), out)
                if r is not None:
                    out = r
            return out

    class _NoGrad:
        def __enter__(self):
            return self

        def __exit__(self, *_a):
            return False

    class _FakeConv2d:
        def __init__(self, kernel_size):
            self.kernel_size = kernel_size

    class _FakeDfConvp:
        """Matches Conv2dNormAct(..., kernel_size=(5, 1)) in deepfilternet==0.5.6."""

        def __init__(self, df_out_ch: int = 10, kernel_size_t: int = 5):
            self._df_out_ch = df_out_ch
            self._kt = kernel_size_t
            self._pre = []
            self._post = []
            self.seen_input_t = []
            self.seen_inputs = []
            self._submodules = [self, _FakeConv2d((kernel_size_t, 1)), _FakeConv2d((1, 1))]

        def modules(self):
            return iter(self._submodules)

        def register_forward_pre_hook(self, fn):
            self._pre.append(fn)
            return _Handle(self._pre, fn)

        def register_forward_hook(self, fn):
            self._post.append(fn)
            return _Handle(self._post, fn)

        def __call__(self, x):
            args = (x,)
            for fn in self._pre:
                res = fn(self, args)
                if res is not None:
                    args = res
            x_in = args[0]
            arr = x_in.numpy()
            self.seen_input_t.append(int(arr.shape[2]))
            self.seen_inputs.append(arr.copy())
            # Causal 5-tap temporal conv with ConstantPad2d((0, 0, kt - 1, 0), 0.0).
            padded = np.pad(arr, ((0, 0), (0, 0), (self._kt - 1, 0), (0, 0)), mode="constant")
            t_len = arr.shape[2]
            out_arr = np.zeros((arr.shape[0], self._df_out_ch, t_len, arr.shape[3]), dtype=np.float32)
            for t in range(t_len):
                # Sum the 5 causal taps of channel 0 into center-tap real channel (index 4).
                win_mean = padded[:, 0, t : t + self._kt, :].mean(axis=1)
                out_arr[:, 4, t, :] = win_mean * 0.01
            out = _Tensor(out_arr)
            for fn in self._post:
                r = fn(self, args, out)
                if r is not None:
                    out = r
            return out

    class _FakeTorch:
        class nn:
            GRU = _FakeGRU
            Conv2d = _FakeConv2d

        @staticmethod
        def no_grad():
            return _NoGrad()

        @staticmethod
        def from_numpy(arr):
            return _Tensor(arr)

        @staticmethod
        def zeros(shape, dtype=np.float32, device=None):
            return _Tensor(np.zeros(shape, dtype=dtype))

        @staticmethod
        def cat(tensors, dim=0):
            return _Tensor(np.concatenate([t.numpy() for t in tensors], axis=dim))

        @staticmethod
        def empty(shape, dtype=np.complex64):
            return _Tensor(np.empty(shape, dtype=dtype))

        @staticmethod
        def view_as_real(t):
            a = t.numpy()
            return _Tensor(np.stack([a.real, a.imag], axis=-1).astype(np.float32))

        @staticmethod
        def view_as_complex(t):
            a = t.numpy()
            return _Tensor((a[..., 0] + 1j * a[..., 1]).astype(np.complex64))

    class _FakeEnc:
        def __init__(self):
            self.erb_conv0 = _FakeConv0()
            self.df_conv0 = _FakeConv0()
            self.emb_gru = _FakeGRU()

        def __call__(self, feat_erb, feat_spec):
            e0 = self.erb_conv0(feat_erb)
            c0 = self.df_conv0(feat_spec)
            hops = e0.shape[2]
            emb, _ = self.emb_gru(_Tensor(np.ones((1, hops, 4), dtype=np.float32)))
            return e0, e0, e0, e0, emb, c0, _Tensor(np.zeros((1, hops, 1), dtype=np.float32))

    class _FakeErbDec:
        def __init__(self):
            self.emb_gru = _FakeGRU()

        def __call__(self, emb, _e3, _e2, _e1, _e0):
            emb_out, _ = self.emb_gru(emb)
            return _Tensor(np.ones((1, 1, emb_out.shape[1], 32), dtype=np.float32))

    class _FakeDfDec:
        def __init__(self):
            self.df_order = 5
            self.df_out_ch = self.df_order * 2
            self.df_convp = _FakeDfConvp(df_out_ch=self.df_out_ch, kernel_size_t=5)
            self.df_gru = _FakeGRU()

        def __call__(self, emb, c0):
            emb_out, h_out = self.df_gru(emb)
            hops = emb_out.shape[1]
            # Matches DfDecoder.forward: c0 = self.df_convp(c0).permute(0, 2, 3, 1) -> [B, T, F, O*2].
            c0_p = self.df_convp(c0).permute(0, 2, 3, 1)
            # Put a state-dependent gain on the center tap (index 2 of 5 -> real channel 4).
            gain = min(1.0, 0.25 + 0.05 * float(h_out.numpy().ravel()[0]))
            coefs = np.zeros((1, hops, 96, self.df_out_ch), dtype=np.float32)
            coefs[:, :, :, 4] = gain
            coefs = coefs + c0_p.numpy()
            return _Tensor(coefs)

    class _FakeDfNet:
        def __init__(self):
            self.nb_df = 96
            self.df_order = 5
            self.df_lookahead = 2
            self.conv_lookahead = 2
            self.enc = _FakeEnc()
            self.erb_dec = _FakeErbDec()
            self.df_dec = _FakeDfDec()
            self.df_out_transform_calls = 0

        def eval(self):
            return self

        def mask(self, spec_ri, _m):
            return spec_ri

        def df_out_transform(self, coefs):
            # Matches DfOutputReshapeMF.forward: [B, T, F, O*2] -> [B, O, T, F, 2].
            self.df_out_transform_calls += 1
            new_shape = list(coefs.shape)
            new_shape[-1] = -1
            new_shape.append(2)
            return coefs.view(new_shape).permute(0, 3, 1, 2, 4)

        def named_modules(self):
            return [
                ("enc.emb_gru.gru", self.enc.emb_gru),
                ("erb_dec.emb_gru.gru", self.erb_dec.emb_gru),
                ("df_dec.df_gru.gru", self.df_dec.df_gru),
            ]

    created_dfs = []

    class _FakeDF:
        def __init__(self, sr=48000, fft_size=960, hop_size=480, nb_bands=32):
            self._sr = sr
            self._fft = fft_size
            self._hop = hop_size
            self._nb = nb_bands
            self.analysis_resets = []
            self.synthesis_resets = []
            created_dfs.append(self)

        def sr(self):
            return self._sr

        def fft_size(self):
            return self._fft

        def hop_size(self):
            return self._hop

        def nb_erb(self):
            return self._nb

        def erb_widths(self):
            return np.full((self._nb,), 15, dtype=np.int32)

        def analysis(self, audio, reset=True):
            self.analysis_resets.append(reset)
            n_hops = audio.shape[1] // self._hop
            out = np.zeros((1, n_hops, self._fft // 2 + 1), dtype=np.complex64)
            for h in range(n_hops):
                seg = audio[0, h * self._hop : (h + 1) * self._hop]
                out[0, h, 1] = np.mean(np.abs(seg)) + 0j
            return out

        def synthesis(self, spec, reset=True):
            self.synthesis_resets.append(reset)
            n_hops = spec.shape[1]
            out = np.zeros((1, n_hops * self._hop), dtype=np.float32)
            for h in range(n_hops):
                out[0, h * self._hop : (h + 1) * self._hop] = float(np.real(spec[0, h, 1]))
            return out

    model = _FakeDfNet()

    def _init_df(**_kwargs):
        return model, _FakeDF(), ""

    def _erb(spec, _widths):
        return np.zeros((spec.shape[0], spec.shape[1], 32), dtype=np.float32)

    runtime = {
        "np": np,
        "torch": _FakeTorch,
        "init_df": _init_df,
        "DF": _FakeDF,
        "erb": _erb,
    }
    return runtime, model, created_dfs


def _has_numpy() -> bool:
    try:
        import numpy  # noqa: F401
        return True
    except Exception:
        return False


def _has_real_df3() -> bool:
    model_dir = os.environ.get("DF3_MODEL_DIR", DEFAULT_DF3_MODEL_DIR)
    ok, _, _ = verify_model_dir(model_dir)
    if not ok:
        return False
    try:
        import numpy  # noqa: F401
        import torch  # noqa: F401
        from df.enhance import init_df  # noqa: F401
        from libdf import DF  # noqa: F401
        return True
    except Exception:
        return False


_APT_VALUE_OPTS = {
    "-o", "--option",
    "-t", "--target-release", "--default-release",
    "-c", "--config-file",
    "-a", "--host-architecture",
}


def _extract_apt_install_packages(dockerfile_text: str) -> set[str]:
    """Return net package names installed via `apt-get`/`apt` in Dockerfile RUN layers."""
    logical_lines = []
    buf = ""
    for raw_line in dockerfile_text.splitlines():
        stripped = raw_line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if stripped.endswith("\\"):
            buf += stripped[:-1] + " "
        else:
            logical_lines.append(buf + stripped)
            buf = ""
    if buf:
        logical_lines.append(buf)

    packages: set[str] = set()
    for line in logical_lines:
        if not re.match(r"^RUN\s+", line, re.IGNORECASE):
            continue
        body = re.sub(r"^RUN\s+", "", line, count=1, flags=re.IGNORECASE)
        for segment in re.split(r"&&|\|\||[;|]", body):
            try:
                tokens = shlex.split(segment, comments=True)
            except ValueError:
                tokens = segment.split()
            for i, tok in enumerate(tokens):
                if tok not in ("apt-get", "apt"):
                    continue
                j = i + 1
                while j < len(tokens) and tokens[j].startswith("-"):
                    opt = tokens[j]
                    j += 1
                    if opt in _APT_VALUE_OPTS and j < len(tokens):
                        j += 1
                if j < len(tokens) and tokens[j] in ("install", "remove", "purge", "autoremove"):
                    subcmd = tokens[j]
                    k = j + 1
                    while k < len(tokens):
                        pkg = tokens[k]
                        k += 1
                        if pkg.startswith("-"):
                            if pkg in _APT_VALUE_OPTS and k < len(tokens):
                                k += 1
                            continue
                        pkg_name = pkg.split("=", 1)[0]
                        if subcmd == "install":
                            packages.add(pkg_name)
                        else:
                            packages.discard(pkg_name)
    return packages


class AudioEnhancerWorkerTest(unittest.TestCase):
    def test_pinned_metadata(self):
        self.assertEqual(PINNED_DF3_MODEL_NAME, "DeepFilterNet3")
        self.assertIn("==", PINNED_DF3_PACKAGE)
        self.assertIn("+cpu", PINNED_TORCH_PACKAGE)

    def test_worker_enables_future_annotations_for_py39(self):
        worker_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "audio_enhancer_worker.py")
        with open(worker_path, "r", encoding="utf-8") as fh:
            text = fh.read()
        self.assertIn("from __future__ import annotations", text)

    def test_dockerfile_pins_numpy_and_uses_df_utils_get_cache_dir(self):
        dockerfile = os.path.join(os.path.dirname(os.path.abspath(__file__)), "Dockerfile")
        with open(dockerfile, "r", encoding="utf-8") as fh:
            text = fh.read()
        self.assertIn('"numpy<2"', text)
        self.assertIn("from df.utils import get_cache_dir", text)
        self.assertNotIn("from df.io import get_cache_dir", text)

    def test_dockerfile_installs_git_via_apt(self):
        dockerfile = os.path.join(os.path.dirname(os.path.abspath(__file__)), "Dockerfile")
        with open(dockerfile, "r", encoding="utf-8") as fh:
            text = fh.read()
        self.assertIn("git", _extract_apt_install_packages(text))
        # Guard must reject comments or unrelated package names and handle line continuations.
        self.assertNotIn("git", _extract_apt_install_packages("# install git\nRUN apt-get install -y ffmpeg\n"))
        self.assertNotIn("git", _extract_apt_install_packages("RUN apt-get install -y git-lfs\n"))
        self.assertIn(
            "git",
            _extract_apt_install_packages(
                "RUN apt-get update && apt-get install -y --no-install-recommends \\\n"
                "  # comment inside RUN\n"
                "  ffmpeg git \\\n"
                "  && rm -rf /var/lib/apt/lists/*\n"
            ),
        )
        self.assertIn("git", _extract_apt_install_packages("RUN apt install -y git\n"))
        self.assertIn(
            "git",
            _extract_apt_install_packages("RUN apt-get -o Acquire::Retries=3 -t bookworm install -y git\n"),
        )
        self.assertNotIn(
            "git",
            _extract_apt_install_packages("RUN apt-get install -y git\nRUN apt-get purge -y git\n"),
        )
        self.assertNotIn(
            "git",
            _extract_apt_install_packages("RUN apt install -y git && apt remove -y git\n"),
        )
        self.assertNotIn(
            "git",
            _extract_apt_install_packages("RUN apt-get install -y git && apt-get autoremove -y git\n"),
        )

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

    def test_verify_model_dir_accepts_ckpt_best(self):
        with tempfile.TemporaryDirectory() as tmp:
            model_dir, digest = _make_fake_model_dir(tmp, ckpt_name="model_120.ckpt.best")
            ok, reason, got = verify_model_dir(model_dir, expected_sha256=digest)
            self.assertTrue(ok)
            self.assertEqual(reason, "ok")
            self.assertEqual(got, digest)

    def test_server_wires_expected_speakers_to_audio_ingest(self):
        server_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "server.mjs")
        with open(server_path, "r", encoding="utf-8") as fh:
            text = fh.read()
        self.assertIn("export function resolveExpectedSpeakers(", text)
        self.assertIn("audioIngest.attachBroadcast(rid, ff.stdio[4], { expectedSpeakers })", text)
        self.assertIn("audioIngest.setExpectedSpeakers(rid, expectedSpeakers)", text)
        self.assertIn("body.expected_speaker_uids", text)
        self.assertIn("body.expected_speakers", text)

    @unittest.skipUnless(_has_numpy(), "numpy not installed")
    def test_df3_streaming_state_persists_across_frames_and_isolates_speakers(self):
        with tempfile.TemporaryDirectory() as tmp:
            model_dir, _ = _make_fake_model_dir(tmp, ckpt_name="model_120.ckpt.best")
            runtime, model, created_dfs = _build_mock_df3_runtime()
            np = runtime["np"]
            enh = DeepFilterNet3Enhancer(model_dir=model_dir, max_speakers=2, _runtime=runtime)
            try:
                frame = struct.pack("<960h", *([8000] * 960))
                # Stream 3 consecutive 20 ms frames for speaker 1, interleaved with speaker 2.
                out_s1_f0 = enh.process(1, frame)
                out_s1_f1 = enh.process(1, frame)
                out_s2_f0 = enh.process(2, frame)
                out_s1_f2 = enh.process(1, frame)

                self.assertEqual(len(out_s1_f0), 1920)
                self.assertEqual(len(out_s1_f1), 1920)
                self.assertEqual(len(out_s2_f0), 1920)
                self.assertEqual(len(out_s1_f2), 1920)

                # Conv0 received H + lookahead = 4 hops on every 20 ms frame.
                self.assertEqual(model.enc.erb_conv0.seen_input_t, [4, 4, 4, 4])
                self.assertEqual(model.enc.df_conv0.seen_input_t, [4, 4, 4, 4])

                # df_out_transform was invoked on every frame to reshape 4D -> 5D [B, O, T, F, 2].
                self.assertEqual(model.df_out_transform_calls, 4)

                # df_convp (5-tap causal conv) received 4 past hops + 2 current hops = 6 on every frame.
                self.assertEqual(model.df_dec.df_convp.seen_input_t, [6, 6, 6, 6])
                # Speaker 1 frame 0 starts with 4 zero past hops; frame 1 carries frame 0's 2 hops in slots [2:4].
                self.assertTrue(np.all(model.df_dec.df_convp.seen_inputs[0][:, :, :4, :] == 0))
                self.assertTrue(
                    np.allclose(
                        model.df_dec.df_convp.seen_inputs[1][:, :, 2:4, :],
                        model.df_dec.df_convp.seen_inputs[0][:, :, 4:6, :],
                    )
                )
                # Speaker 2 frame 0 starts with fresh zero past hops (isolated from speaker 1).
                self.assertTrue(np.all(model.df_dec.df_convp.seen_inputs[2][:, :, :4, :] == 0))

                # Persistent GRU hidden states: speaker 1 advances 0 -> 2 -> 4; speaker 2 starts at 0 independently.
                self.assertEqual(model.enc.emb_gru.received_h, [0.0, 2.0, 0.0, 4.0])
                self.assertEqual(model.erb_dec.emb_gru.received_h, [0.0, 2.0, 0.0, 4.0])
                self.assertEqual(model.df_dec.df_gru.received_h, [0.0, 2.0, 0.0, 4.0])

                # STFT analysis & synthesis always pass reset=False on per-speaker DF instances.
                spk_dfs = created_dfs[1:]  # index 0 is init_df's template df_state
                self.assertEqual(len(spk_dfs), 2)
                for df_inst in spk_dfs:
                    self.assertTrue(all(r is False for r in df_inst.analysis_resets))
                    self.assertTrue(all(r is False for r in df_inst.synthesis_resets))

                # Because speaker 1's GRU state grows across frames, frame 2 output differs from frame 1.
                self.assertNotEqual(out_s1_f1, out_s1_f2)

                # Adding speaker 3 evicts LRU speaker 2 (since speaker 1 was used most recently).
                enh.process(3, frame)
                self.assertEqual(set(enh._states.keys()), {1, 3})
            finally:
                enh.close()

    @unittest.skipUnless(_has_numpy(), "numpy not installed")
    def test_df3_unexpected_df_coefs_shape_raises_instead_of_bypassing(self):
        with tempfile.TemporaryDirectory() as tmp:
            model_dir, _ = _make_fake_model_dir(tmp, ckpt_name="model_120.ckpt.best")
            runtime, model, _ = _build_mock_df3_runtime()
            # Force df_out_transform to return unreshaped 4D tensor; worker must raise, not bypass DF.
            model.df_out_transform = lambda coefs: coefs
            enh = DeepFilterNet3Enhancer(model_dir=model_dir, max_speakers=1, _runtime=runtime)
            try:
                frame = struct.pack("<960h", *([8000] * 960))
                with self.assertRaisesRegex(RuntimeError, "unexpected-df-coefs-shape"):
                    enh.process(1, frame)
            finally:
                enh.close()

    @unittest.skipUnless(_has_real_df3(), "real DF3 runtime/weights not installed on this host")
    def test_df3_real_weights_streaming_continuity(self):
        import numpy as np
        import torch
        from df.enhance import enhance, init_df

        model_dir = os.environ.get("DF3_MODEL_DIR", DEFAULT_DF3_MODEL_DIR)
        n_frames = 125  # 2.5 s at 48 kHz (960 samples / 20 ms per frame)
        n_samples = n_frames * 960
        t = np.arange(n_samples, dtype=np.float32) / 48000.0
        rng = np.random.default_rng(42)
        tone = 0.25 * np.sin(2.0 * np.pi * 440.0 * t) + 0.12 * np.sin(2.0 * np.pi * 880.0 * t)
        noise = 0.05 * rng.standard_normal(n_samples).astype(np.float32)
        in_i16 = np.clip(np.rint((tone + noise) * 32768.0), -32768, 32767).astype(np.int16)
        in_f32 = in_i16.astype(np.float32) / 32768.0

        off_model, off_state, _ = init_df(
            model_base_dir=model_dir,
            post_filter=False,
            log_level="ERROR",
            config_allow_defaults=True,
        )
        offline = enhance(off_model, off_state, torch.from_numpy(in_f32[None, :])).squeeze(0).cpu().numpy()

        enh = DeepFilterNet3Enhancer(model_dir=model_dir, max_speakers=2, threads=1)
        try:
            chunks = []
            for f in range(n_frames):
                pcm = in_i16[f * 960 : (f + 1) * 960].tobytes()
                out = enh.process(1, pcm)
                self.assertEqual(len(out), 1920)
                chunks.append(np.frombuffer(out, dtype=np.int16))
            # Persistent GRU state tensors must be populated for speaker 1.
            self.assertTrue(len(enh._states[1].gru_states) >= 1)
        finally:
            enh.close()

        stream_f32 = np.concatenate(chunks).astype(np.float32) / 32768.0
        # Compare after 1.0 s warm-up, lag-aligned around 2 lookahead hops + 1 STFT OLA hop (~1440 samples).
        warmup = 48000
        max_lag = 1800
        ref = offline[warmup : n_samples - max_lag]
        ref_c = ref - float(np.mean(ref))
        ref_norm = float(np.linalg.norm(ref_c))
        self.assertGreater(ref_norm, 1e-4)

        best_corr = -1.0
        best_lag = 0
        best_hyp = None
        for lag in range(1200, 1681):
            hyp = stream_f32[warmup + lag : warmup + lag + len(ref)]
            hyp_c = hyp - float(np.mean(hyp))
            denom = ref_norm * float(np.linalg.norm(hyp_c))
            if denom <= 0.0:
                continue
            corr = float(np.dot(ref_c, hyp_c) / denom)
            if corr > best_corr:
                best_corr = corr
                best_lag = lag
                best_hyp = hyp

        self.assertIsNotNone(best_hyp)
        self.assertGreaterEqual(
            best_corr,
            0.95,
            f"streaming-vs-offline correlation too low: {best_corr:.4f} at lag {best_lag}",
        )
        ref_rms = float(np.sqrt(np.mean(ref ** 2)))
        hyp_rms = float(np.sqrt(np.mean(best_hyp ** 2)))
        self.assertGreater(ref_rms, 1e-5)
        rms_ratio = hyp_rms / ref_rms
        self.assertGreaterEqual(rms_ratio, 0.5, f"streaming/offline RMS ratio too low: {rms_ratio:.3f}")
        self.assertLessEqual(rms_ratio, 2.0, f"streaming/offline RMS ratio too high: {rms_ratio:.3f}")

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
        self.assertIn("rtf_per_speaker", telem[0])
        self.assertEqual(telem[0]["speakers"], 3)
        self.assertIn("frame_ms", telem[0])
        self.assertIn("max_frame_ms", telem[0])

    def test_telemetry_reports_aggregate_multi_speaker_rtf(self):
        pcm = b"\x00\x00" * 960  # 20 ms per frame
        # 150 frames across 3 speakers = 3 telemetry windows; 2 ms/frame -> 0.10/speaker, 0.30 aggregate.
        stream = b"".join(
            struct.pack(HEADER_FMT, (i % 3) + 1, i, len(pcm)) + pcm for i in range(150)
        )
        dummy = _StatefulDummyEnhancer(sleep_sec=0.002, name="df3")
        outp = io.BytesIO()
        errp = io.StringIO()
        env = {"CAST_AUDIO_RTF_LIMIT": "0.20"}
        frames = process_stream(io.BytesIO(stream), outp, errp, backend="df3", env=env, enhancer_override=dummy)
        self.assertEqual(frames, 150)
        events = [json.loads(line) for line in errp.getvalue().splitlines() if line.strip()]
        telem = [e for e in events if e.get("event") == "telemetry"]
        self.assertEqual(len(telem), 3)
        self.assertEqual(telem[0]["speakers"], 3)
        # Aggregate RTF must be ~3x per-speaker RTF (NOT divided by speaker count).
        self.assertGreater(telem[0]["rtf"], telem[0]["rtf_per_speaker"] * 2.5)
        self.assertGreater(telem[0]["rtf"], 0.20)
        # 3 consecutive overrun windows must trigger fallback even though per-speaker RTF < 0.20.
        fb = [e for e in events if e.get("event") == "fallback"]
        self.assertEqual(len(fb), 1)
        self.assertIn("rtf-overrun:", fb[0]["reason"])

    def test_check_backend_helper(self):
        ok_stub, info_stub = check_backend("stub", env={})
        self.assertTrue(ok_stub)
        self.assertEqual(info_stub["active"], "stub")
        ok_df3, info_df3 = check_backend("df3", env={"DF3_MODEL_DIR": "/nonexistent/df3"})
        self.assertFalse(ok_df3)
        self.assertIn(info_df3["active"], ("rnnoise", "stub"))


if __name__ == "__main__":
    unittest.main()
