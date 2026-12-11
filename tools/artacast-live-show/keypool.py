"""Show-directory import path for the shared Gemini key pool.

``live_cues`` and ``audience_agents`` import ``keypool`` with this directory
on ``sys.path``. The implementation stays in ``relay/keypool.py`` so the
pool, its tests, and its cross-process state file are not forked.
"""
from __future__ import annotations

import sys
from pathlib import Path

_REPO_ROOT = Path(__file__).resolve().parents[2]
if str(_REPO_ROOT) not in sys.path:
    sys.path.insert(0, str(_REPO_ROOT))

from relay.keypool import (  # noqa: E402
    AllKeysExhaustedError,
    GeminiKeyPool,
    KeySlot,
    is_quota_exhausted_error,
    parse_key_lines,
)

__all__ = [
    "AllKeysExhaustedError",
    "GeminiKeyPool",
    "KeySlot",
    "is_quota_exhausted_error",
    "parse_key_lines",
]
