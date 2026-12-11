#!/usr/bin/env python3
"""Unit checks for the post-production worker. No network and no API keys."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from worker import resume_offset_from_308


class H(dict):
    def get(self, key, default=None):
        return super().get(key, default)


def check(cond, label):
    print(("PASS  " if cond else "FAIL  ") + label)
    if not cond:
        raise SystemExit(1)


def main():
    headers = H({"Range": "bytes=0-1048575"})
    check(resume_offset_from_308(headers, 0) == 1048576, "308 Range advances to the byte after END")
    # A partial accept must not skip the rest of the chunk we thought we sent.
    check(resume_offset_from_308(headers, 0) != 8 * 1024 * 1024, "308 does not assume the whole 8 MiB chunk landed")
    check(resume_offset_from_308(H({}), 4096) == 4096, "308 without Range retries the same offset")
    check(resume_offset_from_308(None, 10) == 10, "308 without headers retries the same offset")
    print("ok")


if __name__ == "__main__":
    main()
