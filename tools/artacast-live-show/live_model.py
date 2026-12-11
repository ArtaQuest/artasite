"""The one Live-model setting for the show, the relay, and post-production telemetry.

Read ``ARTACAST_LIVE_MODEL`` at call time. When it is unset, the default below is
the only copy of the model id in this repository.
"""
import os

_DEFAULT = "gemini-4-live"


def live_model() -> str:
    chosen = os.environ.get("ARTACAST_LIVE_MODEL", "").strip()
    return chosen or _DEFAULT
