from __future__ import annotations

import asyncio
import importlib.util
import json
import os
import random
import stat
import sys
from pathlib import Path
from types import ModuleType
from typing import List, Optional

import pytest

_THIS_DIR = Path(__file__).resolve().parent


def _load_keypool_module() -> ModuleType:
    """Load relay/keypool.py by path.

    Works from the repo root and when this directory is on sys.path. The
    module name is private so it does not collide with the show-directory
    ``keypool`` shim that audience workers import.
    """
    path = _THIS_DIR / "keypool.py"
    name = "_relay_keypool_file"
    loaded = sys.modules.get(name)
    if loaded is not None and Path(getattr(loaded, "__file__", "")).resolve() == path.resolve():
        return loaded
    repo = _THIS_DIR.parent
    if str(repo) not in sys.path:
        sys.path.insert(0, str(repo))
    spec = importlib.util.spec_from_file_location(name, path)
    assert spec is not None and spec.loader is not None
    mod = importlib.util.module_from_spec(spec)
    sys.modules[name] = mod
    spec.loader.exec_module(mod)
    return mod


_kp = _load_keypool_module()
AllKeysExhaustedError = _kp.AllKeysExhaustedError
GeminiKeyPool = _kp.GeminiKeyPool
KeySlot = _kp.KeySlot
_key_fingerprint = _kp._key_fingerprint


class FakeQuotaError(Exception):
    def __init__(self, message: str = "RESOURCE_EXHAUSTED", status_code: int = 429) -> None:
        super().__init__(message)
        self.status_code = status_code


class FakeLiveApi:
    """Fake Gemini Live API that drops once with 429 and resumes cleanly on a second key."""

    def __init__(self, fail_key_once: str) -> None:
        self.fail_key_once = fail_key_once
        self.calls: List[tuple[str, Optional[str]]] = []
        self._failed = False

    async def stream(self, api_key: str, resumption_handle: Optional[str]) -> Optional[str]:
        self.calls.append((api_key, resumption_handle))
        if api_key == self.fail_key_once and not self._failed:
            self._failed = True
            raise FakeQuotaError("429 RESOURCE_EXHAUSTED: quota exceeded", status_code=429)
        return resumption_handle or "handle-ep1-resumed-99"


def _write_key_file(tmp_path: Path, lines: List[str], mode: int = 0o600) -> Path:
    p = tmp_path / "ai-keys.env"
    p.write_text("\n".join(lines) + "\n", encoding="utf-8")
    os.chmod(p, mode)
    return p


def test_invalid_slot_index_raises_index_error() -> None:
    keys = [f"AIzaBoundsKey_{i}_Secret" for i in range(5)]
    pool = GeminiKeyPool(keys)
    for bad_idx in (-1, 5, 99, True):
        with pytest.raises(IndexError, match="out of range"):
            pool.quarantine_key(bad_idx)  # type: ignore[arg-type]
        with pytest.raises(IndexError, match="out of range"):
            pool.mark_success(bad_idx)  # type: ignore[arg-type]


def test_keyslot_repr_hides_raw_key() -> None:
    secret = "test-key-must-not-appear-in-repr"
    slot = KeySlot(index=2, key=secret)
    rendered = repr(slot)
    assert secret not in rendered
    assert "index=2" in rendered
    assert _key_fingerprint(secret) in rendered


def test_loads_five_keys_enforces_0600_and_rejects_placeholders(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    prefixed_lines = [
        "GEMINI_API_KEY_1=AIzaKeyOneSecret0001",
        "GEMINI_API_KEY_2='AIzaKeyTwoSecret0002'",
        'GEMINI_API_KEY_3="AIzaKeyThreeSecret0003"',
        "GEMINI_API_KEY_4=AIzaKeyFourSecret0004",
        "GEMINI_API_KEY_5=AIzaKeyFiveSecret0005",
        "GEMINI_POSTPROD_MODEL=gemini-4-hydrogen",
    ]
    bad_perm_file = _write_key_file(tmp_path, prefixed_lines, mode=0o644)
    monkeypatch.setenv("GEMINI_KEYS_FILE", str(bad_perm_file))
    with pytest.raises(PermissionError, match="0600"):
        GeminiKeyPool.from_env_file()

    os.chmod(bad_perm_file, 0o600)
    pool = GeminiKeyPool.from_env_file()
    snap = pool.status_snapshot()
    assert snap["pool_size"] == 5
    assert snap["healthy_keys"] == 5
    for k in ("AIzaKeyOneSecret0001", "AIzaKeyTwoSecret0002", "AIzaKeyThreeSecret0003"):
        assert k not in json.dumps(snap)

    bad_placeholder_file = _write_key_file(
        tmp_path,
        [
            "GEMINI_API_KEY_1=AIzaKeyOneSecret0001",
            "GEMINI_API_KEY_2=REPLACE_ME",
            "GEMINI_API_KEY_3=AIzaKeyThreeSecret0003",
            "GEMINI_API_KEY_4=AIzaKeyFourSecret0004",
            "GEMINI_API_KEY_5=AIzaKeyFiveSecret0005",
        ],
        mode=0o600,
    )
    monkeypatch.setenv("GEMINI_KEYS_FILE", str(bad_placeholder_file))
    with pytest.raises(ValueError, match="5 valid keys"):
        GeminiKeyPool.from_env_file()


def test_cross_process_shared_quarantine_via_locked_state_file(tmp_path: Path) -> None:
    keys = [f"AIzaCrossProcKey_{i}_Secret" for i in range(5)]
    state_path = tmp_path / "shared_pool_state.json"

    now_a = 500.0
    now_b = 502.0

    pool_a = GeminiKeyPool(
        keys,
        state_file=state_path,
        base_cooldown_s=45.0,
        jitter_s=0.0,
        clock=lambda: now_a,
    )
    pool_b = GeminiKeyPool(
        keys,
        state_file=state_path,
        base_cooldown_s=45.0,
        jitter_s=0.0,
        clock=lambda: now_b,
    )

    idx_a, key_a = pool_a.acquire_key()
    assert idx_a == 0 and key_a == keys[0]
    pool_a.quarantine_key(idx_a, error_code="429_RESOURCE_EXHAUSTED")

    assert state_path.is_file()
    assert stat.S_IMODE(state_path.stat().st_mode) == 0o600
    assert keys[0] not in state_path.read_text(encoding="utf-8")

    idx_b, _ = pool_b.acquire_key()
    assert idx_b != 0
    snap_b = pool_b.status_snapshot()
    assert snap_b["keys"][0]["healthy"] is False
    assert snap_b["keys"][0]["total_429s"] == 1


def test_mid_session_live_failover_preserves_resumption_handle() -> None:
    keys = [f"AIzaLiveKey_{i}_Token" for i in range(5)]
    pool = GeminiKeyPool(keys, base_cooldown_s=30.0, jitter_s=0.0, rng=random.Random(1))
    fake_api = FakeLiveApi(fail_key_once=keys[0])

    async def _run() -> Optional[str]:
        return await pool.run_live_session_with_failover(
            fake_api.stream,
            initial_resumption_handle="sess-handle-start-1",
        )

    final_handle = asyncio.run(_run())
    assert final_handle == "sess-handle-start-1"
    assert len(fake_api.calls) == 2
    assert fake_api.calls[0] == (keys[0], "sess-handle-start-1")
    assert fake_api.calls[1] == (keys[1], "sess-handle-start-1")
    assert pool.status_snapshot()["keys"][0]["total_429s"] == 1


def test_all_keys_exhausted_raises_when_max_failovers_exceeded() -> None:
    keys = [f"AIzaExhaustKey_{i}" for i in range(5)]
    pool = GeminiKeyPool(keys, base_cooldown_s=60.0, jitter_s=0.0)

    async def always_429(api_key: str, handle: Optional[str]) -> Optional[str]:
        raise FakeQuotaError("RESOURCE_EXHAUSTED", status_code=429)

    async def _no_sleep(_: float) -> None:
        return None

    with pytest.raises(AllKeysExhaustedError):
        asyncio.run(
            pool.run_live_session_with_failover(
                always_429,
                max_failovers=5,
                sleep_fn=_no_sleep,
            )
        )
