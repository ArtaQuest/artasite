#!/usr/bin/env python3
"""Push an FLV byte stream to YouTube without putting the stream key on an ffmpeg argv.

The ingest URL is read from a mode-600 file (or from ARTACAST_RTMPS_URL when no
file is given). ffmpeg writes FLV to a local fifo or pipe. This process forwards
those bytes with librtmp, so `ps` on the encoder never shows the key.
"""
from __future__ import annotations

import argparse
import os
import socket
import ssl
import struct
import sys
import threading
import time
from pathlib import Path
from urllib.parse import urlparse


def write_url_file(url: str, path: Path) -> None:
    """Write the ingest URL to ``path`` as mode 600. The URL is not logged."""
    url = url.strip()
    if not url.startswith("rtmp"):
        raise ValueError("refusing a non-rtmp ingest URL")
    path.parent.mkdir(parents=True, exist_ok=True)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    try:
        os.write(fd, url.encode("utf-8") + b"\n")
    finally:
        os.close(fd)
    os.chmod(path, 0o600)


def read_url_file(path: Path) -> str:
    st = path.stat()
    if st.st_mode & 0o077:
        raise PermissionError(f"{path} must be mode 600")
    url = path.read_text(encoding="utf-8").strip()
    if not url.startswith("rtmp"):
        raise ValueError("refusing a non-rtmp ingest URL")
    return url


def resolve_url(url_file: str = "", env: dict | None = None) -> str:
    source = env if env is not None else os.environ
    if url_file:
        return read_url_file(Path(url_file))
    inline = source.get("ARTACAST_RTMPS_URL", "").strip()
    if inline.startswith("rtmp"):
        return inline
    named = source.get("ARTACAST_RTMPS_URL_FILE", "").strip()
    if named:
        return read_url_file(Path(named))
    raise RuntimeError("No RTMPS URL file or ARTACAST_RTMPS_URL")


RTMP_VERSION = 0x03
RTMP_HANDSHAKE_SIZE = 1536
RTMP_CHUNK_SIZE = 4096

# Sentinel: production callers omit librtmp_module and we import it.
# An explicit None means librtmp is absent and the socket fallback may run.
_LIBRTMP_AUTO = object()


def _load_librtmp():
    try:
        import librtmp  # type: ignore[import-not-found]
    except ImportError:
        return None
    return librtmp


def _recv_exact(sock: socket.socket, nbytes: int) -> bytes:
    buf = bytearray()
    while len(buf) < nbytes:
        chunk = sock.recv(nbytes - len(buf))
        if not chunk:
            raise ConnectionError("Unexpected EOF during RTMP handshake")
        buf.extend(chunk)
    return bytes(buf)


def perform_rtmp_client_handshake(sock: socket.socket) -> None:
    """Perform standard RTMP C0/C1 -> S0/S1/S2 -> C2 handshake over TCP or TLS."""
    c0 = bytes([RTMP_VERSION])
    c1_ts = struct.pack(">I", int(time.time()) & 0xFFFFFFFF)
    c1_zero = b"\x00\x00\x00\x00"
    c1_rand = os.urandom(RTMP_HANDSHAKE_SIZE - 8)
    c1 = c1_ts + c1_zero + c1_rand
    sock.sendall(c0 + c1)

    s0 = _recv_exact(sock, 1)
    if s0[0] != RTMP_VERSION:
        raise ValueError(f"Unsupported RTMP server version: {s0[0]}")
    s1 = _recv_exact(sock, RTMP_HANDSHAKE_SIZE)
    _recv_exact(sock, RTMP_HANDSHAKE_SIZE)

    c2 = s1[:4] + c1_ts + s1[8:]
    sock.sendall(c2)


def encode_rtmp_chunk_stream(
    payload: bytes,
    *,
    csid: int = 4,
    msg_type_id: int = 22,
    msg_stream_id: int = 1,
    timestamp_ms: int = 0,
    chunk_size: int = RTMP_CHUNK_SIZE,
) -> bytes:
    """Wrap FLV bytes in RTMP Type-0 / Type-3 chunk headers."""
    if not payload:
        return b""
    out = bytearray()
    ts_field = min(timestamp_ms & 0xFFFFFF, 0xFFFFFF)
    type0_hdr = (
        bytes([(0 << 6) | (csid & 0x3F)])
        + ts_field.to_bytes(3, "big")
        + len(payload).to_bytes(3, "big")
        + bytes([msg_type_id & 0xFF])
        + struct.pack("<I", msg_stream_id)
    )
    out.extend(type0_hdr)
    out.extend(payload[:chunk_size])

    type3_hdr = bytes([(3 << 6) | (csid & 0x3F)])
    offset = chunk_size
    while offset < len(payload):
        out.extend(type3_hdr)
        out.extend(payload[offset : offset + chunk_size])
        offset += chunk_size
    return bytes(out)


def _push_via_librtmp(librtmp, url: str, flv, stop: threading.Event | None) -> None:
    """Existing librtmp forwarder. This is the production path whenever the library imports."""
    librtmp.set_log_level(librtmp.LOG_CRIT)
    conn = librtmp.RTMP(url, live=True)
    conn.connect()
    stream = conn.create_stream(writeable=True)
    try:
        while stop is None or not stop.is_set():
            chunk = flv.read(65536)
            if not chunk:
                break
            stream.write(chunk)
    finally:
        try:
            stream.close()
        except Exception:
            pass
        try:
            conn.close()
        except Exception:
            pass


def _push_via_rtmp_socket(url: str, flv, stop: threading.Event | None) -> None:
    """Framed RTMP/RTMPS client used only when librtmp cannot be imported.

    This speaks C0/C1/C2 and chunk headers. It does not send AMF connect /
    createStream / publish, and it has not been tested against a real ingest.
    """
    parsed = urlparse(url)
    host = parsed.hostname or "127.0.0.1"
    default_port = 443 if parsed.scheme == "rtmps" else 1935
    port = parsed.port or default_port
    use_tls = parsed.scheme == "rtmps"

    raw_sock = socket.create_connection((host, port), timeout=5.0)
    out_sock: socket.socket = raw_sock
    if use_tls:
        ctx = ssl.create_default_context()
        out_sock = ctx.wrap_socket(raw_sock, server_hostname=host)

    try:
        out_sock.settimeout(5.0)
        perform_rtmp_client_handshake(out_sock)
        out_sock.settimeout(2.0)
        start_ms = int(time.monotonic() * 1000)
        while stop is None or not stop.is_set():
            data = flv.read(65536)
            if not data:
                break
            ts_ms = max(0, int(time.monotonic() * 1000) - start_ms)
            out_sock.sendall(encode_rtmp_chunk_stream(data, timestamp_ms=ts_ms))
    finally:
        try:
            out_sock.close()
        except OSError:
            pass


def push_flv(
    url: str,
    flv,
    stop: threading.Event | None = None,
    *,
    librtmp_module=_LIBRTMP_AUTO,
) -> None:
    """Forward FLV bytes from a binary reader to the ingest URL. Never logs ``url``.

    librtmp is always used when it can be imported. The socket fallback cannot
    replace that path: it runs only when the library is missing, or when a test
    passes ``librtmp_module=None``.
    """
    lib = _load_librtmp() if librtmp_module is _LIBRTMP_AUTO else librtmp_module
    if lib is not None:
        _push_via_librtmp(lib, url, flv, stop)
        return
    _push_via_rtmp_socket(url, flv, stop)


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description="Forward a local FLV fifo to the RTMPS URL file")
    p.add_argument("--url-file", required=True)
    p.add_argument("--input", required=True, help="FLV fifo or file. Not a URL.")
    args = p.parse_args(argv)
    url = read_url_file(Path(args.url_file))
    path = Path(args.input)
    if not path.exists():
        # A fifo may be created by the caller before we open it.
        if not path.parent.is_dir():
            raise SystemExit("FLV input path is missing")
    stop = threading.Event()

    def _stop(signum, _frame):
        stop.set()

    import signal
    signal.signal(signal.SIGTERM, _stop)
    signal.signal(signal.SIGINT, _stop)
    with open(path, "rb", buffering=0) as flv:
        push_flv(url, flv, stop)
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as exc:
        # Never include the URL or the key in the message we print.
        print(f"rtmps push failed: {type(exc).__name__}", file=sys.stderr)
        raise SystemExit(1) from None
