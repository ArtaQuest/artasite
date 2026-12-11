"""Visual relay tests for the librtmp-first forwarder, RTMP fallback, and WAV recorder.

The socket fallback is exercised against a local listener only. It is not a
claim that the fallback has been tested against a real ingest server.
"""
from __future__ import annotations

import importlib.util
import io
import shutil
import socket
import subprocess
import sys
import threading
import time
import wave
from pathlib import Path
from types import ModuleType

import pytest

_THIS_DIR = Path(__file__).resolve().parent


def _load_local_module(mod_name: str, filename: str) -> ModuleType:
    path = _THIS_DIR / filename
    loaded = sys.modules.get(mod_name)
    if loaded is not None and Path(getattr(loaded, "__file__", "")).resolve() == path.resolve():
        return loaded
    spec = importlib.util.spec_from_file_location(mod_name, path)
    assert spec is not None and spec.loader is not None
    mod = importlib.util.module_from_spec(spec)
    sys.modules[mod_name] = mod
    spec.loader.exec_module(mod)
    return mod


_relay = _load_local_module("live_visual_relay", "live_visual_relay.py")
_push = _load_local_module("rtmps_push", "rtmps_push.py")

CHUNK_BYTES = _relay.CHUNK_BYTES
RTMP_HANDSHAKE_SIZE = _relay.RTMP_HANDSHAKE_SIZE
RTMP_VERSION = _relay.RTMP_VERSION
LocalLoopbackRtmpsBridge = _relay.LocalLoopbackRtmpsBridge
UpstreamRtmpsForwarder = _relay.UpstreamRtmpsForwarder
WavEpisodeRecorder = _relay.WavEpisodeRecorder
push_flv = _push.push_flv


class _FakeStream:
    def __init__(self, calls: list) -> None:
        self._calls = calls

    def write(self, data: bytes) -> None:
        self._calls.append(("write", bytes(data)))

    def close(self) -> None:
        self._calls.append(("stream_close",))


class _FakeConn:
    def __init__(self, calls: list, url: str, live: bool = True) -> None:
        self._calls = calls
        calls.append(("init", url, live))

    def connect(self) -> None:
        self._calls.append(("connect",))

    def create_stream(self, writeable: bool = True) -> _FakeStream:
        self._calls.append(("create_stream", writeable))
        return _FakeStream(self._calls)

    def close(self) -> None:
        self._calls.append(("conn_close",))


class _FakeLibrtmp:
    LOG_CRIT = 2

    def __init__(self, calls: list) -> None:
        self._calls = calls

    def set_log_level(self, level: int) -> None:
        self._calls.append(("log", level))

    def RTMP(self, url: str, live: bool = True) -> _FakeConn:
        return _FakeConn(self._calls, url, live)


def test_librtmp_path_is_not_replaced_by_the_socket_fallback() -> None:
    """A provided librtmp module handles the push. No TCP connection is opened."""
    calls: list = []
    lib = _FakeLibrtmp(calls)
    # Port 1 refuses connections. If the socket fallback ran, this would raise.
    push_flv(
        "rtmp://127.0.0.1:1/live/secret-key",
        io.BytesIO(b"FLVDATA"),
        None,
        librtmp_module=lib,
    )
    assert ("write", b"FLVDATA") in calls
    assert ("connect",) in calls
    assert ("create_stream", True) in calls
    assert not any(name == "socket" for name, *_rest in calls)


def _recv_exact_srv(sock: socket.socket, nbytes: int) -> bytes:
    buf = bytearray()
    while len(buf) < nbytes:
        chunk = sock.recv(nbytes - len(buf))
        if not chunk:
            raise ConnectionError("EOF")
        buf.extend(chunk)
    return bytes(buf)


def test_end_to_end_rtmp_handshake_and_chunk_framing_without_librtmp() -> None:
    received_wire: bytearray = bytearray()
    handshake_ok = threading.Event()
    srv = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    srv.bind(("127.0.0.1", 0))
    srv.listen(4)
    srv.settimeout(3.0)
    port = srv.getsockname()[1]

    def _accept_rtmp_server() -> None:
        try:
            conn, _ = srv.accept()
            with conn:
                conn.settimeout(3.0)
                c0_c1 = _recv_exact_srv(conn, 1 + RTMP_HANDSHAKE_SIZE)
                assert c0_c1[0] == RTMP_VERSION
                s0 = bytes([RTMP_VERSION])
                s1 = b"\x00\x00\x00\x01\x00\x00\x00\x00" + (b"\x11" * (RTMP_HANDSHAKE_SIZE - 8))
                s2 = c0_c1[1:]
                conn.sendall(s0 + s1 + s2)
                c2 = _recv_exact_srv(conn, RTMP_HANDSHAKE_SIZE)
                assert len(c2) == RTMP_HANDSHAKE_SIZE
                handshake_ok.set()
                while True:
                    data = conn.recv(4096)
                    if not data:
                        break
                    received_wire.extend(data)
        except Exception:
            pass
        finally:
            srv.close()

    sink_t = threading.Thread(target=_accept_rtmp_server, daemon=True)
    sink_t.start()

    secret_key = "yt-e2e-key-secret"

    def _no_librtmp_factory(url: str) -> UpstreamRtmpsForwarder:
        fwd = UpstreamRtmpsForwarder(url)
        fwd._librtmp = None
        return fwd

    bridge = LocalLoopbackRtmpsBridge(
        upstream_rtmps_url=f"rtmp://127.0.0.1:{port}/live/{secret_key}",
        port=0,
        forwarder_factory=_no_librtmp_factory,
    )
    bridge.start()
    try:
        payload = b"FLV\x01\x05" + (b"\xaa" * 512)
        with socket.create_connection(("127.0.0.1", bridge.port), timeout=2.0) as client:
            client.sendall(payload)
        deadline = time.monotonic() + 2.0
        while bridge.total_forwarded_bytes < len(payload) and time.monotonic() < deadline:
            time.sleep(0.02)
        bridge.stop()
        sink_t.join(timeout=3.0)
        assert handshake_ok.is_set()
        assert payload in bytes(received_wire)
        assert len(received_wire) > len(payload)
        assert bridge.total_forwarded_bytes == len(payload)
    finally:
        bridge.stop()


def test_wav_recorder_phase_transitions_and_concurrent_close_are_thread_safe(tmp_path: Path) -> None:
    recorder = WavEpisodeRecorder(tmp_path)
    p1 = recorder.sync_phase(True, b"\x00" * CHUNK_BYTES)
    assert p1 is not None
    recorder.sync_phase(True, b"\x10\x00" * (CHUNK_BYTES // 2))

    closed_p1 = recorder.sync_phase(False, b"\x20\x00" * (CHUNK_BYTES // 2))
    assert closed_p1 == p1
    assert p1.is_file()

    p2 = recorder.sync_phase(True, b"\x30\x00" * (CHUNK_BYTES // 2))
    assert p2 is not None and p2 != p1

    errors: list[BaseException] = []

    def _write() -> None:
        try:
            for _ in range(10):
                recorder.write_pcm(b"\x01\x00" * (CHUNK_BYTES // 2))
        except BaseException as exc:
            errors.append(exc)

    def _close() -> None:
        try:
            recorder.close(permanent=True)
        except BaseException as exc:
            errors.append(exc)

    writer_t = threading.Thread(target=_write)
    closer_t = threading.Thread(target=_close)
    writer_t.start()
    closer_t.start()
    writer_t.join(timeout=2.0)
    closer_t.join(timeout=2.0)
    assert errors == []
    assert not writer_t.is_alive()
    assert not closer_t.is_alive()

    with wave.open(str(p1), "rb") as wf:
        assert wf.getnchannels() == 1
        assert wf.getsampwidth() == 2
        assert wf.getframerate() == 48000
        assert wf.getnframes() == CHUNK_BYTES

    if shutil.which("ffprobe"):
        res = subprocess.run(
            ["ffprobe", "-v", "error", "-show_format", "-show_streams", str(p1)],
            capture_output=True,
            text=True,
            check=False,
        )
        assert res.returncode == 0
        assert "pcm_s16le" in res.stdout
