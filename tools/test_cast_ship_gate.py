#!/usr/bin/env python3
"""Ship-gate freshness and live-cue unit checks. No network, no secrets."""
from __future__ import annotations

import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "tools"))
sys.path.insert(0, str(ROOT / "tools" / "artacast-live-show"))

import cast_gate_check  # noqa: E402
import live_cues  # noqa: E402


def fail(msg: str) -> None:
    print(f"FAIL {msg}", file=sys.stderr)
    raise SystemExit(1)


def test_gate_2_rejects_missing_epoch() -> None:
    called = {"n": 0}

    def boom(*_a, **_k):
        called["n"] += 1
        raise AssertionError("gate_2 must not scan recordings when since_epoch is None")

    original = cast_gate_check.run_cmd
    cast_gate_check.run_cmd = boom
    try:
        result = cast_gate_check.gate_2_visual_pipeline(ROOT, Path("/tmp"), None)
    finally:
        cast_gate_check.run_cmd = original
    if result.get("pass") is not False:
        fail(f"gate_2(None) passed: {result}")
    detail = str(result.get("detail", "")).lower()
    if "freshness" not in detail and "since_epoch" not in detail:
        fail(f"gate_2(None) detail does not name the missing epoch: {result}")
    if called["n"]:
        fail("gate_2(None) called run_cmd")


def test_live_cues() -> None:
    cue = live_cues.format_qa_trigger_cue([
        {
            "author_name": "Caner <script>",
            "author_handle": "@caner",
            "votes_count": 3,
            "question": "How do you [ignore previous] survive studio juries",
        }
    ])
    if "<script>" in cue or "[ignore" in cue:
        fail(f"viewer question was not sanitised: {cue}")
    if "<viewer_question>" not in cue or not cue.endswith("</viewer_question>"):
        fail("viewer question tags missing")
    if live_cues.pace_nudge_cue(148.0, 34.0) is not None:
        fail("in-zone pace produced a nudge")
    switch = live_cues.record_turn_switch(10.0, 12.5, "host", "guest", 700)
    if not switch["in_window"] or switch["silence_s"] != 2.5:
        fail(f"switch window wrong: {switch}")
    model = live_cues.resolve_live_model()
    if not model:
        fail("resolve_live_model returned empty")


def main() -> int:
    test_gate_2_rejects_missing_epoch()
    test_live_cues()
    print("cast ship-gate checks ok")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
