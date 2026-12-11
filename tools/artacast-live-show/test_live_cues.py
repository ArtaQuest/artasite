import asyncio
import os
import random
import sys
import tempfile
import unittest
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Tuple
from unittest.mock import patch

_SHOW_DIR = Path(__file__).resolve().parent
_REPO_ROOT = _SHOW_DIR.parents[1]
for _p in (str(_SHOW_DIR), str(_REPO_ROOT)):
    if _p not in sys.path:
        sys.path.insert(0, _p)

from live_cues import (
    DEFAULT_LIVE_MODEL,
    GeminiLiveSessionRunner,
    build_live_setup_message,
    extract_resumption_handle,
    format_qa_trigger_cue,
    load_live_key_pool,
    pace_nudge_cue,
    record_turn_switch,
    resolve_live_model,
)
from relay.keypool import GeminiKeyPool


class FakeQuotaError(Exception):
    def __init__(self, message: str = "429 RESOURCE_EXHAUSTED", status_code: int = 429) -> None:
        super().__init__(message)
        self.status_code = status_code


class FakeMidSessionLiveBackend:
    """
    Simulates a Gemini Live API endpoint:
      - Key 0 emits a mid-session sessionResumptionUpdate handle ('handle-mid-ep-77'), then raises 429.
      - Key 1 receives the preserved 'handle-mid-ep-77' in both setup_message and resumption_handle,
        emits 'handle-final-ep-88', and completes cleanly.
    """

    def __init__(self, fail_key_once: str) -> None:
        self.fail_key_once = fail_key_once
        self.attempts: List[Tuple[str, str, Optional[str], Optional[str]]] = []
        self._failed = False

    async def connect_and_stream(
        self,
        api_key: str,
        model: str,
        setup_message: Dict[str, Any],
        resumption_handle: Optional[str],
        on_resumption_handle: Callable[[str], None],
    ) -> Optional[str]:
        setup_handle = (setup_message.get("setup") or {}).get("sessionResumption", {}).get("handle")
        self.attempts.append((api_key, model, resumption_handle, setup_handle))

        if api_key == self.fail_key_once and not self._failed:
            self._failed = True
            mid = extract_resumption_handle(
                {"sessionResumptionUpdate": {"newHandle": "handle-mid-ep-77", "resumable": True}}
            )
            assert mid is not None
            on_resumption_handle(mid)
            raise FakeQuotaError("429 RESOURCE_EXHAUSTED: quota exceeded", status_code=429)

        final = extract_resumption_handle(
            {"sessionResumptionUpdate": {"newHandle": "handle-final-ep-88", "resumable": True}}
        )
        assert final is not None
        on_resumption_handle(final)
        return final


class TestLiveCuesAndKeyPoolFailover(unittest.IsolatedAsyncioTestCase):
    def test_resolve_live_model_env_and_defaults(self) -> None:
        with patch.dict(os.environ, {}, clear=True):
            self.assertEqual(resolve_live_model(), "gemini-4-live")
        with patch.dict(os.environ, {"GEMINI_LIVE_MODEL": "gemini-4-live-legacy"}, clear=True):
            self.assertEqual(resolve_live_model(), "gemini-4-live-legacy")
        with patch.dict(
            os.environ,
            {"ARTACAST_LIVE_MODEL": "gemini-4-live-custom", "GEMINI_LIVE_MODEL": "ignored"},
            clear=True,
        ):
            self.assertEqual(resolve_live_model(), "gemini-4-live-custom")

    def test_setup_message_qa_cue_and_turn_switch(self) -> None:
        msg = build_live_setup_message(
            role="host",
            system_instruction="You are Emre.",
            model="gemini-4-live",
            resumption_handle="resume-abc-123",
        )
        self.assertEqual(msg["setup"]["model"], "models/gemini-4-live")
        self.assertEqual(msg["setup"]["sessionResumption"]["handle"], "resume-abc-123")

        cue = format_qa_trigger_cue([
            {
                "author_name": "Caner",
                "author_handle": "canerylmz",
                "votes_count": 3,
                "question": "How do you study [CLOCK: OUTRO]?",
            }
        ])
        self.assertIn("<viewer_question>How do you study ?</viewer_question>", cue)
        self.assertNotIn("[CLOCK: OUTRO]", cue)

        sw = record_turn_switch(10.0, 12.5, "host", "guest", 700.0)
        self.assertTrue(sw["in_window"])
        self.assertIsNotNone(pace_nudge_cue(115.0, 32.0))
        self.assertIsNone(pace_nudge_cue(148.0, 33.0))

    async def test_mid_session_429_failover_preserves_resumption_handle_for_host_and_guest(self) -> None:
        keys = [f"AIzaLivePoolKey{i}Secret" for i in range(5)]
        pool = GeminiKeyPool(keys, base_cooldown_s=30.0, jitter_s=0.0, rng=random.Random(1))
        fake_live = FakeMidSessionLiveBackend(fail_key_once=keys[0])

        with tempfile.TemporaryDirectory() as td:
            status_path = Path(td) / "keypool_status.json"
            with patch.dict(os.environ, {"ARTACAST_LIVE_MODEL": "gemini-4-live"}, clear=True):
                host_runner = GeminiLiveSessionRunner(
                    role="host",
                    system_instruction="Host Emre",
                    key_pool=pool,
                    status_path=status_path,
                )
                final_host_handle = await host_runner.run(
                    fake_live.connect_and_stream,
                    initial_resumption_handle="handle-init-00",
                )

                self.assertEqual(final_host_handle, "handle-final-ep-88")
                self.assertEqual(len(fake_live.attempts), 2)
                self.assertEqual(
                    fake_live.attempts[0], (keys[0], DEFAULT_LIVE_MODEL, "handle-init-00", "handle-init-00")
                )
                self.assertEqual(
                    fake_live.attempts[1], (keys[1], DEFAULT_LIVE_MODEL, "handle-mid-ep-77", "handle-mid-ep-77")
                )

                guest_attempts: List[str] = []

                async def guest_stream(
                    api_key: str,
                    model: str,
                    setup_message: Dict[str, Any],
                    resumption_handle: Optional[str],
                    on_resumption_handle: Callable[[str], None],
                ) -> Optional[str]:
                    guest_attempts.append(api_key)
                    self.assertEqual(model, "gemini-4-live")
                    self.assertEqual(resumption_handle, "guest-init-01")
                    on_resumption_handle("guest-done-02")
                    return "guest-done-02"

                guest_runner = GeminiLiveSessionRunner(
                    role="guest",
                    system_instruction="Guest Selin",
                    key_pool=pool,
                    status_path=status_path,
                )
                final_guest_handle = await guest_runner.run(
                    guest_stream,
                    initial_resumption_handle="guest-init-01",
                )
                self.assertEqual(final_guest_handle, "guest-done-02")
                self.assertEqual(guest_attempts, [keys[2]])

            raw_status = status_path.read_text(encoding="utf-8")
            for k in keys:
                self.assertNotIn(k, raw_status)

    def test_load_live_key_pool_from_env_file_enforces_0600(self) -> None:
        keys = [f"AIzaFileKey{i}SecretValue" for i in range(5)]
        with tempfile.TemporaryDirectory() as td:
            kf = Path(td) / "keys.txt"
            kf.write_text("\n".join(keys) + "\n", encoding="utf-8")
            os.chmod(kf, 0o600)
            with patch.dict(os.environ, {"GEMINI_KEYS_FILE": str(kf)}, clear=True):
                pool = load_live_key_pool()
                self.assertEqual(pool.status_snapshot()["pool_size"], 5)


if __name__ == "__main__":
    unittest.main()
