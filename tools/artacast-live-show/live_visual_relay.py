#!/usr/bin/env python3
"""Loopback RTMP bridge and episode WAV recorder for the Artacast visual relay.

Upstream bytes go through ``rtmps_push.push_flv``. That function uses librtmp
whenever the library imports. The socket handshake in ``rtmps_push`` runs only
when librtmp is absent, so this module cannot replace a working librtmp path.
"""
from __future__ import annotations

import os
import socket
import sys
import threading
import time
import wave
from pathlib import Path
from typing import Callable, List, Optional

_SHOW_DIR = Path(__file__).resolve().parent
if str(_SHOW_DIR) not in sys.path:
    sys.path.insert(0, str(_SHOW_DIR))

from rtmps_push import (  # noqa: E402
    RTMP_HANDSHAKE_SIZE,
    RTMP_VERSION,
    _load_librtmp,
    push_flv,
)

_LIBRTMP_UNSET = object()

SAMPLE_RATE = 48_000
CHANNELS = 1
SAMPLE_WIDTH = 2
CHUNK_MS = 20
CHUNK_BYTES = SAMPLE_RATE * CHANNELS * SAMPLE_WIDTH * CHUNK_MS // 1000  # 1920 bytes

__all__ = [
    "CHUNK_BYTES",
    "RTMP_HANDSHAKE_SIZE",
    "RTMP_VERSION",
    "LocalLoopbackRtmpsBridge",
    "UpstreamRtmpsForwarder",
    "WavEpisodeRecorder",
]


class _SocketReader:
    """File-like reader over a connected socket. Timeouts are not end-of-stream."""

    def __init__(self, sock: socket.socket, stop: threading.Event) -> None:
        self._sock = sock
        self._stop = stop
        self.forwarded = 0
        sock.settimeout(1.0)

    def read(self, n: int) -> bytes:
        while not self._stop.is_set():
            try:
                data = self._sock.recv(n)
            except TimeoutError:
                continue
            except OSError:
                return b""
            if not data:
                return b""
            self.forwarded += len(data)
            return data
        return b""


class UpstreamRtmpsForwarder:
    """Forward local FLV bytes through ``rtmps_push.push_flv``.

    The default loads librtmp and uses that path when the import succeeds.
    Pass a module to force the librtmp path. Pass ``None``, or set
    ``_librtmp = None`` before ``forward_stream``, to force the socket
    fallback. A loaded librtmp module is never replaced by the socket path.
    """

    def __init__(self, upstream_url: str, librtmp_mod: object = _LIBRTMP_UNSET) -> None:
        self.upstream_url = upstream_url
        if librtmp_mod is _LIBRTMP_UNSET:
            self._librtmp = _load_librtmp()
        else:
            # An explicit module is the librtmp path. None forces the socket
            # fallback, which is how tests exercise framing without replacing
            # a present librtmp install on the production path.
            self._librtmp = librtmp_mod
        self.forwarded_bytes = 0

    def forward_stream(self, local_conn: socket.socket, stop_event: threading.Event) -> None:
        reader = _SocketReader(local_conn, stop_event)
        if self._librtmp is not None:
            push_flv(self.upstream_url, reader, stop_event, librtmp_module=self._librtmp)
        else:
            push_flv(self.upstream_url, reader, stop_event, librtmp_module=None)
        self.forwarded_bytes += reader.forwarded


class LocalLoopbackRtmpsBridge:
    """Accept local FLV connections and forward them upstream.

    ``total_forwarded_bytes`` is updated under ``_stats_lock`` because client
    handlers run on their own threads.
    """

    def __init__(
        self,
        upstream_rtmps_url: str,
        port: int = 0,
        forwarder_factory: Optional[Callable[[str], UpstreamRtmpsForwarder]] = None,
    ) -> None:
        self.upstream_rtmps_url = upstream_rtmps_url
        self.port = port
        self._forwarder_factory = forwarder_factory or (lambda u: UpstreamRtmpsForwarder(u))
        self._srv_sock: Optional[socket.socket] = None
        self._stop = threading.Event()
        self._thread: Optional[threading.Thread] = None
        self._client_threads: List[threading.Thread] = []
        self._stats_lock = threading.Lock()
        self._total_forwarded_bytes = 0

    @property
    def total_forwarded_bytes(self) -> int:
        with self._stats_lock:
            return self._total_forwarded_bytes

    @property
    def local_url(self) -> str:
        return f"rtmp://127.0.0.1:{self.port}/live/artacast"

    def start(self) -> None:
        sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        sock.bind(("127.0.0.1", self.port))
        sock.listen(8)
        sock.settimeout(0.5)
        self._srv_sock = sock
        self.port = sock.getsockname()[1]
        self._stop.clear()
        self._thread = threading.Thread(target=self._serve, daemon=True)
        self._thread.start()

    def _serve(self) -> None:
        assert self._srv_sock is not None
        while not self._stop.is_set():
            try:
                conn, _addr = self._srv_sock.accept()
            except TimeoutError:
                continue
            except OSError:
                break

            def _handle_client(c: socket.socket) -> None:
                fwd = self._forwarder_factory(self.upstream_rtmps_url)
                try:
                    fwd.forward_stream(c, self._stop)
                except Exception:
                    pass
                finally:
                    with self._stats_lock:
                        self._total_forwarded_bytes += fwd.forwarded_bytes
                    try:
                        c.close()
                    except OSError:
                        pass

            ct = threading.Thread(target=_handle_client, args=(conn,), daemon=True)
            ct.start()
            self._client_threads.append(ct)

    def stop(self) -> None:
        self._stop.set()
        if self._srv_sock is not None:
            try:
                self._srv_sock.close()
            except OSError:
                pass
            self._srv_sock = None
        if self._thread is not None:
            self._thread.join(timeout=2.0)
        for ct in self._client_threads:
            ct.join(timeout=2.0)


class WavEpisodeRecorder:
    """RIFF/WAV recorder for ``live_show`` episodes.

    ``sync_phase`` finalizes the file when the phase leaves ``live_show``.
    ``close(permanent=True)`` and ``write_pcm`` share an ``RLock`` so a signal
    handler cannot race a writer.
    """

    def __init__(self, recordings_dir: Path) -> None:
        self.recordings_dir = recordings_dir
        self._wav: Optional[wave.Wave_write] = None
        self._current_path: Optional[Path] = None
        self._seq = 0
        self._closed_permanently = False
        self._lock = threading.RLock()

    def _open_unlocked(self) -> Path:
        if self._wav is not None and self._current_path is not None:
            return self._current_path
        self.recordings_dir.mkdir(parents=True, exist_ok=True)
        self._seq += 1
        stamp = time.strftime("%Y%m%dT%H%M%SZ", time.gmtime())
        path = self.recordings_dir / f"artacast-{stamp}-{os.getpid()}-{self._seq}.wav"
        wf = wave.open(str(path), "wb")
        wf.setnchannels(CHANNELS)
        wf.setsampwidth(SAMPLE_WIDTH)
        wf.setframerate(SAMPLE_RATE)
        self._wav = wf
        self._current_path = path
        return path

    def open_if_needed(self) -> Path:
        with self._lock:
            return self._open_unlocked()

    def sync_phase(self, active: bool, chunk: Optional[bytes] = None) -> Optional[Path]:
        """Write PCM while ``live_show`` is active, or finalize on any other phase."""
        with self._lock:
            if self._closed_permanently or not active:
                return self._close_unlocked()
            out_path = self._open_unlocked()
            if chunk:
                assert self._wav is not None
                self._wav.writeframes(chunk)
            return out_path

    def write_pcm(self, chunk: bytes) -> Optional[Path]:
        with self._lock:
            if self._closed_permanently:
                return None
            out_path = self._open_unlocked()
            assert self._wav is not None
            self._wav.writeframes(chunk)
            return out_path

    def _close_unlocked(self) -> Optional[Path]:
        finished = self._current_path
        wav_obj = self._wav
        self._wav = None
        self._current_path = None
        if wav_obj is not None:
            wav_obj.close()
        return finished

    def close(self, *, permanent: bool = False) -> Optional[Path]:
        with self._lock:
            if permanent:
                self._closed_permanently = True
            return self._close_unlocked()
