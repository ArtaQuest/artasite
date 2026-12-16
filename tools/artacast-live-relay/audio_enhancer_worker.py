#!/usr/bin/env python3
"""Supervised 48 kHz mono PCM speech enhancer worker for artacast-relay.

Framing protocol on stdin/stdout:
  12-byte little-endian header: <III (speaker_id, seq, payload_bytes)
  followed by payload_bytes of s16le 48 kHz mono PCM.

Backends:
  - stub (default / CI): identity pass-through, zero model download.
  - df3: per-speaker streaming DeepFilterNet3 on CPU (deepfilternet==0.5.6 + torch==2.2.2+cpu),
         loaded strictly from a pre-baked local model directory with SHA-256 verification.
         Maintains per-speaker libdf STFT overlap-add state (reset=False), stateful feature
         normalization, lookahead/DF-order ring buffers, and persistent GRU hidden states
         across 20 ms frames without cloning model weights.
         Automatically falls back to rnnoise (if available) or stub on missing runtime,
         checksum mismatch, runtime error, or sustained aggregate RTF overrun.
  - rnnoise: optional CPU RNNoise fallback (pyrnnoise / librnnoise.so) with stub fallback.
"""
from __future__ import annotations

from collections import OrderedDict
import ctypes
import ctypes.util
import hashlib
import json
import math
import os
import struct
import sys
import time

HEADER_FMT = "<III"
HEADER_SIZE = struct.calcsize(HEADER_FMT)
SAMPLE_RATE = 48000
BYTES_PER_SAMPLE = 2
RNNOISE_FRAME_SAMPLES = 480  # 10 ms @ 48 kHz
MAX_FRAME_BYTES = SAMPLE_RATE * BYTES_PER_SAMPLE * 2  # 2 s @ 48 kHz s16le mono (192000 bytes)

PINNED_DF3_PACKAGE = "deepfilternet==0.5.6"
PINNED_TORCH_PACKAGE = "torch==2.2.2+cpu"
PINNED_TORCHAUDIO_PACKAGE = "torchaudio==2.2.2+cpu"
PINNED_DF3_MODEL_NAME = "DeepFilterNet3"
DEFAULT_DF3_MODEL_DIR = "/app/models/DeepFilterNet3"
WEIGHT_EXTENSIONS = (".ckpt", ".ckpt.best", ".pth", ".pt", ".onnx", ".safetensors")


def _sha256_file(path: str) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        while True:
            chunk = fh.read(65536)
            if not chunk:
                break
            h.update(chunk)
    return h.hexdigest()


def verify_model_dir(model_dir: str, expected_sha256: str = "") -> tuple[bool, str, str]:
    """Verify a pre-baked local DeepFilterNet3 model directory without network access.

    Checks:
      1. Directory exists and contains config.ini plus at least one weight file under checkpoints/.
      2. If model.sha256 exists in model_dir, every listed relative file matches its SHA-256.
      3. Computes a deterministic manifest digest over all weight files + config.ini; if
         expected_sha256 (DF3_MODEL_SHA256) is configured, it must match verbatim.
    """
    if not model_dir or not os.path.isdir(model_dir):
        return (False, "df3-model-dir-missing", "")
    config_path = os.path.join(model_dir, "config.ini")
    if not os.path.isfile(config_path):
        return (False, "df3-config-missing", "")

    manifest_path = os.path.join(model_dir, "model.sha256")
    if os.path.isfile(manifest_path):
        try:
            with open(manifest_path, "r", encoding="utf-8") as mf:
                entries = [line.strip() for line in mf if line.strip() and not line.strip().startswith("#")]
            if not entries:
                return (False, "df3-manifest-empty", "")
            for line in entries:
                parts = line.split(None, 1)
                if len(parts) != 2:
                    return (False, "df3-manifest-malformed", "")
                want_hex, rel_path = parts[0].lower(), parts[1].lstrip("*").strip()
                target = os.path.normpath(os.path.join(model_dir, rel_path))
                if not target.startswith(os.path.normpath(model_dir) + os.sep) or not os.path.isfile(target):
                    return (False, f"df3-manifest-file-missing:{rel_path}", "")
                got_hex = _sha256_file(target)
                if got_hex != want_hex:
                    return (False, f"df3-checksum-mismatch:{rel_path}", got_hex)
        except OSError as exc:
            return (False, f"df3-manifest-read-error:{exc.strerror or 'io'}", "")

    weight_files = []
    ckpt_dir = os.path.join(model_dir, "checkpoints")
    if os.path.isdir(ckpt_dir):
        for root, _, files in os.walk(ckpt_dir):
            for fname in files:
                if fname.endswith(WEIGHT_EXTENSIONS):
                    weight_files.append(os.path.join(root, fname))
    weight_files.sort()
    if not weight_files:
        return (False, "df3-weights-missing", "")

    combined = hashlib.sha256()
    for path in [config_path] + weight_files:
        rel = os.path.relpath(path, model_dir).replace("\\", "/")
        combined.update(rel.encode("utf-8") + b"\0" + _sha256_file(path).encode("ascii") + b"\n")
    digest = combined.hexdigest()

    expected = (expected_sha256 or "").strip().lower()
    if expected and digest != expected:
        return (False, "df3-checksum-mismatch", digest)
    return (True, "ok", digest)


class StubEnhancer:
    name = "stub"

    def process(self, speaker_id: int, pcm_bytes: bytes) -> bytes:
        return pcm_bytes

    def close(self) -> None:
        pass


class RnnoiseEnhancer:
    """Optional CPU RNNoise fallback via librnnoise shared library (per-speaker state)."""

    name = "rnnoise"

    def __init__(self, max_speakers: int = 3):
        lib_name = os.environ.get("RNNOISE_LIB_PATH") or ctypes.util.find_library("rnnoise")
        if not lib_name:
            raise RuntimeError("rnnoise-lib-missing")
        lib = ctypes.CDLL(lib_name)
        lib.rnnoise_create.argtypes = [ctypes.c_void_p]
        lib.rnnoise_create.restype = ctypes.c_void_p
        lib.rnnoise_destroy.argtypes = [ctypes.c_void_p]
        lib.rnnoise_destroy.restype = None
        lib.rnnoise_process_frame.argtypes = [
            ctypes.c_void_p,
            ctypes.POINTER(ctypes.c_float),
            ctypes.POINTER(ctypes.c_float),
        ]
        lib.rnnoise_process_frame.restype = ctypes.c_float
        self._lib = lib
        self._max_speakers = max(1, int(max_speakers))
        self._states: OrderedDict[int, int] = OrderedDict()

    def _get_state(self, speaker_id: int) -> int:
        if speaker_id in self._states:
            self._states.move_to_end(speaker_id)
            return self._states[speaker_id]
        while len(self._states) >= self._max_speakers:
            _, old_st = self._states.popitem(last=False)
            self._lib.rnnoise_destroy(old_st)
        st = self._lib.rnnoise_create(None)
        if not st:
            raise RuntimeError("rnnoise-create-failed")
        self._states[speaker_id] = st
        return st

    def process(self, speaker_id: int, pcm_bytes: bytes) -> bytes:
        n_samples = len(pcm_bytes) // BYTES_PER_SAMPLE
        if n_samples == 0:
            return pcm_bytes
        st = self._get_state(speaker_id)
        samples = list(struct.unpack(f"<{n_samples}h", pcm_bytes[: n_samples * 2]))
        out = []
        buf_type = ctypes.c_float * RNNOISE_FRAME_SAMPLES
        i = 0
        while i < n_samples:
            chunk = samples[i : i + RNNOISE_FRAME_SAMPLES]
            actual = len(chunk)
            if actual < RNNOISE_FRAME_SAMPLES:
                chunk = chunk + [0] * (RNNOISE_FRAME_SAMPLES - actual)
            in_buf = buf_type(*[float(x) for x in chunk])
            out_buf = buf_type()
            self._lib.rnnoise_process_frame(st, out_buf, in_buf)
            for j in range(actual):
                v = int(round(out_buf[j]))
                out.append(max(-32768, min(32767, v)))
            i += RNNOISE_FRAME_SAMPLES
        return struct.pack(f"<{len(out)}h", *out)

    def close(self) -> None:
        for st in self._states.values():
            try:
                self._lib.rnnoise_destroy(st)
            except Exception:
                pass
        self._states.clear()


class _Df3SpeakerState:
    """Lightweight per-speaker streaming state for DeepFilterNet3 (no weight cloning)."""

    __slots__ = (
        "df_state",
        "erb_norm_state",
        "unit_norm_state",
        "pcm_carry",
        "erb_la_buf",
        "spec_feat_la_buf",
        "spec_ring",
        "df_convp_buf",
        "gru_states",
    )

    def __init__(self, np_mod, df_state, nb_bands: int, nb_df: int, nb_freqs: int, lookahead: int, df_past: int):
        self.df_state = df_state
        # Matches libDF/src/lib.rs mean_norm_init (-60..-90 dB) and unit_norm_init (1e-3..1e-4).
        self.erb_norm_state = np_mod.linspace(-60.0, -90.0, nb_bands, dtype=np_mod.float32)
        self.unit_norm_state = np_mod.linspace(0.001, 0.0001, nb_df, dtype=np_mod.float32)
        self.pcm_carry = np_mod.zeros((0,), dtype=np_mod.float32)
        self.erb_la_buf = np_mod.zeros((1, 1, lookahead, nb_bands), dtype=np_mod.float32)
        self.spec_feat_la_buf = np_mod.zeros((1, 2, lookahead, nb_df), dtype=np_mod.float32)
        self.spec_ring = np_mod.zeros((1, df_past + lookahead, nb_freqs), dtype=np_mod.complex64)
        self.df_convp_buf = None
        self.gru_states: dict = {}


def _detect_conv_time_kernel(mod, conv2d_cls) -> int:
    if mod is None:
        return 1
    kt = 1
    if conv2d_cls is not None and hasattr(mod, "modules"):
        for sub in mod.modules():
            if isinstance(sub, conv2d_cls):
                ks = getattr(sub, "kernel_size", (1, 1))
                t_k = int(ks[0]) if isinstance(ks, (tuple, list)) else int(ks)
                if t_k > kt:
                    kt = t_k
    elif hasattr(mod, "kernel_size"):
        ks = getattr(mod, "kernel_size", (1, 1))
        t_k = int(ks[0]) if isinstance(ks, (tuple, list)) else int(ks)
        if t_k > kt:
            kt = t_k
    return kt


class DeepFilterNet3Enhancer:
    """Per-speaker stateful streaming DeepFilterNet3 on CPU (deepfilternet==0.5.6).

    Shares a single read-only DfNet instance across speakers and preserves per-speaker:
      - libdf.DF STFT analysis/synthesis overlap-add state (reset=False),
      - exponential running-mean ERB and complex unit normalizer state,
      - conv_lookahead + df_order STFT/feature ring buffers (eliminating 50 Hz boundary cuts),
      - persistent nn.GRU hidden states across enc, erb_dec, and df_dec.
    """

    name = "df3"

    def __init__(
        self,
        model_dir: str = DEFAULT_DF3_MODEL_DIR,
        expected_sha256: str = "",
        max_speakers: int = 3,
        threads: int = 1,
        _runtime: dict | None = None,
    ):
        ok, reason, digest = verify_model_dir(model_dir, expected_sha256=expected_sha256)
        if not ok:
            raise RuntimeError(reason)
        self.model_digest = digest
        self.model_dir = model_dir
        self._max_speakers = max(1, int(max_speakers))

        if _runtime is not None:
            np = _runtime["np"]
            torch = _runtime["torch"]
            init_df = _runtime["init_df"]
            DF = _runtime["DF"]
            erb_fn = _runtime["erb"]
        else:
            try:
                import numpy as np
                import torch
                from df.enhance import init_df
                from libdf import DF, erb as erb_fn
            except Exception as exc:
                raise RuntimeError(f"df3-runtime-unavailable:{type(exc).__name__}") from exc

            torch.set_num_threads(max(1, int(threads)))
            try:
                torch.set_num_interop_threads(1)
            except RuntimeError:
                pass

        self._np = np
        self._torch = torch
        self._df_cls = DF
        self._erb_fn = erb_fn

        # Load strictly from the local pre-baked directory (no runtime download).
        model, df_state, _ = init_df(
            model_base_dir=model_dir,
            post_filter=False,
            log_level="ERROR",
            config_allow_defaults=True,
        )
        model.eval()
        self._base_model = model
        self._sr = int(df_state.sr())
        self._fft_size = int(df_state.fft_size())
        self._hop_size = int(df_state.hop_size())
        self._nb_bands = int(df_state.nb_erb())
        self._nb_freqs = self._fft_size // 2 + 1
        self._erb_widths = df_state.erb_widths()
        self._nb_df = int(getattr(model, "nb_df", 96))
        self._df_order = int(getattr(getattr(model, "df_dec", None), "df_order", getattr(model, "df_order", 5)))
        self._df_lookahead = int(getattr(getattr(model, "df_op", None), "df_lookahead", getattr(model, "df_lookahead", 2)))
        self._conv_lookahead = int(getattr(model, "conv_lookahead", 2))
        self._lookahead = max(self._conv_lookahead, self._df_lookahead)
        self._df_past = max(0, self._df_order - 1 - self._df_lookahead)
        conv2d_cls = getattr(getattr(torch, "nn", None), "Conv2d", None)
        df_convp = getattr(getattr(model, "df_dec", None), "df_convp", None)
        self._df_convp_past = max(0, _detect_conv_time_kernel(df_convp, conv2d_cls) - 1)
        # Matches libdf default norm_tau = 1.0 s.
        self._norm_alpha = float(math.exp(-self._hop_size / float(self._sr)))

        self._states: OrderedDict[int, _Df3SpeakerState] = OrderedDict()
        self._active_speaker_state: _Df3SpeakerState | None = None
        self._active_hops: int = 0
        self._hook_handles: list = []
        self._install_streaming_hooks()

    def _install_streaming_hooks(self) -> None:
        torch = self._torch
        gru_cls = getattr(getattr(torch, "nn", None), "GRU", None)
        if gru_cls is not None and hasattr(self._base_model, "named_modules"):
            for mod_name, mod in self._base_model.named_modules():
                if isinstance(mod, gru_cls):
                    def _make_pre(key):
                        def _pre(_m, args):
                            st = self._active_speaker_state
                            if st is None:
                                return None
                            prev_h = st.gru_states.get(key)
                            if prev_h is None:
                                return None
                            if len(args) >= 2:
                                return (args[0], prev_h, *args[2:])
                            return (args[0], prev_h)
                        return _pre

                    def _make_post(key):
                        def _post(_m, _args, output):
                            st = self._active_speaker_state
                            if st is not None and isinstance(output, tuple) and len(output) >= 2 and output[1] is not None:
                                h_out = output[1]
                                st.gru_states[key] = h_out.detach() if hasattr(h_out, "detach") else h_out
                        return _post

                    self._hook_handles.append(mod.register_forward_pre_hook(_make_pre(mod_name)))
                    self._hook_handles.append(mod.register_forward_hook(_make_post(mod_name)))

        enc = getattr(self._base_model, "enc", None)
        if enc is not None:
            for conv_name in ("erb_conv0", "df_conv0"):
                conv_mod = getattr(enc, conv_name, None)
                if conv_mod is not None and hasattr(conv_mod, "register_forward_hook"):
                    def _trim_lookahead(_m, _args, output):
                        hops = self._active_hops
                        if hops > 0 and getattr(output, "ndim", 0) >= 3 and output.shape[2] > hops:
                            return output[:, :, -hops:, :]
                        return output
                    self._hook_handles.append(conv_mod.register_forward_hook(_trim_lookahead))

        df_dec = getattr(self._base_model, "df_dec", None)
        df_convp = getattr(df_dec, "df_convp", None) if df_dec is not None else None
        if (
            self._df_convp_past > 0
            and df_convp is not None
            and hasattr(df_convp, "register_forward_pre_hook")
            and hasattr(df_convp, "register_forward_hook")
        ):
            past = self._df_convp_past

            def _df_convp_pre(_m, args):
                st = self._active_speaker_state
                if st is None or not args:
                    return None
                x = args[0]
                if st.df_convp_buf is None:
                    st.df_convp_buf = torch.zeros(
                        (x.shape[0], x.shape[1], past, x.shape[3]),
                        dtype=x.dtype,
                        device=getattr(x, "device", None),
                    )
                x_cat = torch.cat([st.df_convp_buf, x], dim=2)
                buf = x_cat[:, :, -past:, :]
                st.df_convp_buf = buf.detach() if hasattr(buf, "detach") else buf
                return (x_cat, *args[1:])

            def _df_convp_post(_m, _args, output):
                hops = self._active_hops
                if hops > 0 and getattr(output, "ndim", 0) >= 3 and output.shape[2] > hops:
                    return output[:, :, -hops:, :]
                return output

            self._hook_handles.append(df_convp.register_forward_pre_hook(_df_convp_pre))
            self._hook_handles.append(df_convp.register_forward_hook(_df_convp_post))

    def _get_speaker_state(self, speaker_id: int) -> _Df3SpeakerState:
        if speaker_id in self._states:
            self._states.move_to_end(speaker_id)
            return self._states[speaker_id]
        while len(self._states) >= self._max_speakers:
            self._states.popitem(last=False)
        spk_df = self._df_cls(
            sr=self._sr,
            fft_size=self._fft_size,
            hop_size=self._hop_size,
            nb_bands=self._nb_bands,
        )
        st = _Df3SpeakerState(
            self._np,
            spk_df,
            nb_bands=self._nb_bands,
            nb_df=self._nb_df,
            nb_freqs=self._nb_freqs,
            lookahead=self._lookahead,
            df_past=self._df_past,
        )
        self._states[speaker_id] = st
        return st

    def _extract_streaming_features(self, spk_state: _Df3SpeakerState, spec_new):
        """Stateful ERB + complex unit normalization matching libdf across 20 ms chunks."""
        np = self._np
        alpha = self._norm_alpha
        one_minus = 1.0 - alpha

        # Log-ERB energies: shape (1, H, nb_bands)
        erb_raw = np.asarray(self._erb_fn(spec_new, self._erb_widths), dtype=np.float32)
        if erb_raw.ndim == 2:
            erb_raw = erb_raw[None, :, :]
        n_hops = erb_raw.shape[1]

        feat_erb = np.empty((1, 1, n_hops, self._nb_bands), dtype=np.float32)
        erb_st = spk_state.erb_norm_state
        for t in range(n_hops):
            x = erb_raw[0, t]
            erb_st = x * one_minus + erb_st * alpha
            feat_erb[0, 0, t] = (x - erb_st) / 40.0
        spk_state.erb_norm_state = erb_st

        # Complex DF-band unit normalization: shape (1, 2, H, nb_df)
        spec_df = spec_new[0, :, : self._nb_df]
        feat_spec = np.empty((1, 2, n_hops, self._nb_df), dtype=np.float32)
        unit_st = spk_state.unit_norm_state
        for t in range(n_hops):
            z = spec_df[t]
            mag = np.abs(z).astype(np.float32)
            unit_st = mag * one_minus + unit_st * alpha
            normed = z / np.sqrt(np.maximum(unit_st, 1e-12))
            feat_spec[0, 0, t] = normed.real
            feat_spec[0, 1, t] = normed.imag
        spk_state.unit_norm_state = unit_st

        return feat_erb, feat_spec

    def _process_hops(self, spk_state: _Df3SpeakerState, audio_f32):
        np = self._np
        torch = self._torch
        model = self._base_model

        # Stateful STFT analysis (preserves overlap buffer across frames).
        spec_new = np.asarray(spk_state.df_state.analysis(audio_f32[None, :], reset=False), dtype=np.complex64)
        if spec_new.ndim == 2:
            spec_new = spec_new[None, :, :]
        n_hops = spec_new.shape[1]
        if n_hops == 0:
            return np.zeros((0,), dtype=np.float32)

        feat_erb_new, feat_spec_new = self._extract_streaming_features(spk_state, spec_new)
        la = self._lookahead
        if la > 0:
            feat_erb_win = np.concatenate([spk_state.erb_la_buf, feat_erb_new], axis=2)
            feat_spec_win = np.concatenate([spk_state.spec_feat_la_buf, feat_spec_new], axis=2)
            spk_state.erb_la_buf = feat_erb_win[:, :, -la:, :].copy()
            spk_state.spec_feat_la_buf = feat_spec_win[:, :, -la:, :].copy()
        else:
            feat_erb_win = feat_erb_new
            feat_spec_win = feat_spec_new

        spec_full = np.concatenate([spk_state.spec_ring, spec_new], axis=1)
        ring_len = self._df_past + la
        if ring_len > 0:
            spk_state.spec_ring = spec_full[:, -ring_len:, :].copy()
        spec_target = spec_full[:, self._df_past : self._df_past + n_hops, :]

        self._active_speaker_state = spk_state
        self._active_hops = n_hops
        try:
            with torch.no_grad():
                feat_erb_t = torch.from_numpy(np.ascontiguousarray(feat_erb_win))
                feat_spec_t = torch.from_numpy(np.ascontiguousarray(feat_spec_win))
                e0, e1, e2, e3, emb, c0, _lsnr = model.enc(feat_erb_t, feat_spec_t)
                m = model.erb_dec(emb, e3, e2, e1, e0)

                spec_target_c = torch.from_numpy(np.ascontiguousarray(spec_target))
                spec_target_ri = torch.view_as_real(spec_target_c).unsqueeze(1)
                spec_m_ri = model.mask(spec_target_ri, m)
                spec_enh_c = torch.view_as_complex(spec_m_ri.squeeze(1).contiguous())

                df_out = model.df_dec(emb, c0)
                df_coefs = df_out[0] if isinstance(df_out, tuple) else df_out
                if hasattr(model, "df_out_transform"):
                    df_coefs = model.df_out_transform(df_coefs)
                if df_coefs.ndim != 5 or df_coefs.shape[-1] != 2:
                    raise RuntimeError(f"unexpected-df-coefs-shape:{tuple(df_coefs.shape)}")
                if (
                    df_coefs.shape[1] == self._df_order
                    and df_coefs.shape[2] == n_hops
                    and df_coefs.shape[3] == self._nb_df
                ):
                    df_coefs = df_coefs.permute(0, 2, 1, 3, 4)
                elif (
                    df_coefs.shape[1] == n_hops
                    and df_coefs.shape[2] == self._nb_df
                    and df_coefs.shape[3] == self._df_order
                ):
                    df_coefs = df_coefs.permute(0, 1, 3, 2, 4)
                elif not (
                    df_coefs.shape[1] == n_hops
                    and df_coefs.shape[2] == self._df_order
                    and df_coefs.shape[3] == self._nb_df
                ):
                    raise RuntimeError(f"unexpected-df-coefs-shape:{tuple(df_coefs.shape)}")
                df_coefs_c = torch.view_as_complex(df_coefs.contiguous())
                spec_full_df_c = torch.from_numpy(np.ascontiguousarray(spec_full[:, :, : self._nb_df]))
                spec_df_out = torch.empty((1, n_hops, self._nb_df), dtype=spec_enh_c.dtype)
                for i in range(n_hops):
                    win = spec_full_df_c[:, i : i + self._df_order, :]
                    spec_df_out[:, i, :] = (win * df_coefs_c[:, i, :, :]).sum(dim=1)
                spec_enh_c[:, :, : self._nb_df] = spec_df_out

                spec_enh_np = spec_enh_c.detach().cpu().numpy().astype(np.complex64)
        finally:
            self._active_speaker_state = None
            self._active_hops = 0

        # Stateful STFT synthesis (preserves overlap-add buffer across frames).
        out_f32 = np.asarray(spk_state.df_state.synthesis(spec_enh_np, reset=False), dtype=np.float32)
        if out_f32.ndim == 2:
            out_f32 = out_f32[0]
        return out_f32

    def process(self, speaker_id: int, pcm_bytes: bytes) -> bytes:
        n_samples = len(pcm_bytes) // BYTES_PER_SAMPLE
        if n_samples == 0:
            return pcm_bytes
        spk_state = self._get_speaker_state(speaker_id)
        np = self._np
        arr = np.frombuffer(pcm_bytes[: n_samples * 2], dtype=np.int16).astype(np.float32) / 32768.0
        if spk_state.pcm_carry.size > 0:
            buf = np.concatenate([spk_state.pcm_carry, arr])
        else:
            buf = arr

        usable = (buf.size // self._hop_size) * self._hop_size
        spk_state.pcm_carry = buf[usable:].copy()
        if usable == 0:
            return bytes(n_samples * BYTES_PER_SAMPLE)

        out_arr = self._process_hops(spk_state, buf[:usable])
        if len(out_arr) < n_samples:
            out_arr = np.pad(out_arr, (0, n_samples - len(out_arr)))
        elif len(out_arr) > n_samples:
            out_arr = out_arr[:n_samples]
        out_i16 = np.clip(np.rint(out_arr * 32768.0), -32768, 32767).astype(np.int16)
        return out_i16.tobytes()

    def close(self) -> None:
        for h in self._hook_handles:
            try:
                h.remove()
            except Exception:
                pass
        self._hook_handles.clear()
        self._states.clear()


def _emit_err(errp, obj: dict) -> None:
    errp.write(json.dumps(obj) + "\n")
    errp.flush()


def _build_fallback_after_df3(errp, reason: str, max_speakers: int):
    try:
        enhancer = RnnoiseEnhancer(max_speakers=max_speakers)
        _emit_err(errp, {"event": "fallback", "from": "df3", "to": "rnnoise", "reason": reason})
        return enhancer
    except Exception:
        _emit_err(errp, {"event": "fallback", "from": "df3", "to": "stub", "reason": reason})
        return StubEnhancer()


def build_enhancer(backend: str, errp=None, env=None):
    out_err = errp if errp is not None else sys.stderr
    cfg = env if env is not None else os.environ
    max_speakers = max(1, int(cfg.get("CAST_AUDIO_MAX_SPEAKERS", "3")))
    threads = max(1, int(cfg.get("CAST_AUDIO_ENHANCER_THREADS", "1")))
    model_dir = cfg.get("DF3_MODEL_DIR", DEFAULT_DF3_MODEL_DIR)
    expected_sha = cfg.get("DF3_MODEL_SHA256", "")

    if backend == "df3":
        try:
            return DeepFilterNet3Enhancer(
                model_dir=model_dir,
                expected_sha256=expected_sha,
                max_speakers=max_speakers,
                threads=threads,
            )
        except Exception as exc:
            reason = str(exc) or type(exc).__name__
            return _build_fallback_after_df3(out_err, reason, max_speakers)
    if backend == "rnnoise":
        try:
            return RnnoiseEnhancer(max_speakers=max_speakers)
        except Exception as exc:
            _emit_err(out_err, {
                "event": "fallback",
                "from": "rnnoise",
                "to": "stub",
                "reason": str(exc) or type(exc).__name__,
            })
            return StubEnhancer()
    return StubEnhancer()


def process_stream(
    inp,
    outp,
    errp,
    backend: str = "stub",
    env=None,
    enhancer_override=None,
) -> int:
    cfg = env if env is not None else os.environ
    rtf_limit = float(cfg.get("CAST_AUDIO_RTF_LIMIT", "0.85"))
    max_speakers = max(1, int(cfg.get("CAST_AUDIO_MAX_SPEAKERS", "3")))
    enhancer = enhancer_override if enhancer_override is not None else build_enhancer(backend, errp=errp, env=cfg)

    _emit_err(errp, {
        "event": "ready",
        "requested": backend,
        "backend": enhancer.name,
        "pinned": {
            "model": PINNED_DF3_MODEL_NAME,
            "package": PINNED_DF3_PACKAGE,
            "torch": PINNED_TORCH_PACKAGE,
            "torchaudio": PINNED_TORCHAUDIO_PACKAGE,
        },
    })

    frames = 0
    win_frames = 0
    win_speaker_ids: set[int] = set()
    sum_dt = 0.0
    sum_audio_sec = 0.0
    max_dt = 0.0
    overrun_windows = 0

    try:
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
            try:
                out_pcm = enhancer.process(speaker_id, pcm)
            except Exception as exc:
                prev_name = enhancer.name
                enhancer.close()
                enhancer = StubEnhancer()
                _emit_err(errp, {
                    "event": "fallback",
                    "from": prev_name,
                    "to": "stub",
                    "reason": f"runtime-error:{type(exc).__name__}",
                })
                out_pcm = pcm
            dt = time.perf_counter() - t0
            audio_sec = max(len(pcm) / (SAMPLE_RATE * BYTES_PER_SAMPLE), 1e-6)
            outp.write(struct.pack(HEADER_FMT, speaker_id, seq, len(out_pcm)))
            outp.write(out_pcm)
            outp.flush()
            frames += 1
            win_frames += 1
            win_speaker_ids.add(speaker_id)
            sum_dt += dt
            sum_audio_sec += audio_sec
            if dt > max_dt:
                max_dt = dt
            if win_frames >= 50:
                win_speakers = max(1, len(win_speaker_ids))
                win_rtf = round(sum_dt / max(sum_audio_sec / win_speakers, 1e-6), 4)
                win_rtf_per_speaker = round(sum_dt / max(sum_audio_sec, 1e-6), 4)
                _emit_err(errp, {
                    "event": "telemetry",
                    "backend": enhancer.name,
                    "rtf": win_rtf,
                    "rtf_per_speaker": win_rtf_per_speaker,
                    "speakers": win_speakers,
                    "frame_ms": round((sum_dt / win_frames) * 1000.0, 2),
                    "max_frame_ms": round(max_dt * 1000.0, 2),
                })
                if enhancer.name == "df3" and win_rtf > rtf_limit:
                    overrun_windows += 1
                    if overrun_windows >= 3:
                        enhancer.close()
                        enhancer = _build_fallback_after_df3(errp, f"rtf-overrun:{win_rtf:.2f}", max_speakers)
                        overrun_windows = 0
                else:
                    overrun_windows = 0
                win_frames = 0
                win_speaker_ids.clear()
                sum_dt = 0.0
                sum_audio_sec = 0.0
                max_dt = 0.0
    finally:
        try:
            enhancer.close()
        except Exception:
            pass


def check_backend(backend: str, env=None) -> tuple[bool, dict]:
    cfg = env if env is not None else os.environ
    err_buf = []

    class _Sink:
        def write(self, s):
            err_buf.append(s)

        def flush(self):
            pass

    enh = build_enhancer(backend, errp=_Sink(), env=cfg)
    active = enh.name
    enh.close()
    ok = active == backend
    return ok, {
        "ok": ok,
        "requested": backend,
        "active": active,
        "model_dir": cfg.get("DF3_MODEL_DIR", DEFAULT_DF3_MODEL_DIR),
        "pinned": {
            "model": PINNED_DF3_MODEL_NAME,
            "package": PINNED_DF3_PACKAGE,
            "torch": PINNED_TORCH_PACKAGE,
            "torchaudio": PINNED_TORCHAUDIO_PACKAGE,
        },
        "events": [json.loads(x) for x in "".join(err_buf).splitlines() if x.strip()],
    }


def main() -> int:
    backend = os.environ.get("CAST_AUDIO_ENHANCER_BACKEND", "stub")
    if "--backend" in sys.argv:
        idx = sys.argv.index("--backend")
        if idx + 1 < len(sys.argv):
            backend = sys.argv[idx + 1]
    if "--check" in sys.argv:
        ok, info = check_backend(backend)
        sys.stdout.write(json.dumps(info) + "\n")
        return 0 if ok else 1
    try:
        process_stream(sys.stdin.buffer, sys.stdout.buffer, sys.stderr, backend=backend)
        return 0
    except ValueError as exc:
        _emit_err(sys.stderr, {"event": "error", "error": str(exc)})
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
