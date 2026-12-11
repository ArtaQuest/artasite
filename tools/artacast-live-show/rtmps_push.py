#!/usr/bin/env python3
"""Push an FLV byte stream to YouTube without putting the stream key on an ffmpeg argv.

The ingest URL is read from a mode-600 file (or from ARTACAST_RTMPS_URL when no
file is given). ffmpeg writes FLV to a local fifo or pipe. This process forwards
those bytes with librtmp, so `ps` on the encoder never shows the key.
"""
from __future__ import annotations

import argparse
import os
import sys
import threading
from pathlib import Path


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


def push_flv(url: str, flv, stop: threading.Event | None = None) -> None:
    """Forward FLV bytes from a binary reader to the ingest URL. Never logs ``url``."""
    import librtmp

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
