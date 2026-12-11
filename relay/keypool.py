from __future__ import annotations

import asyncio
import fcntl
import hashlib
import json
import os
import random
import stat
import tempfile
import threading
import time
from contextlib import contextmanager
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Awaitable, Callable, Dict, Iterator, List, Optional, Tuple


class AllKeysExhaustedError(RuntimeError):
    """Raised when every key in the pool is currently quarantined and no immediate retry is allowed."""


def _key_fingerprint(api_key: str) -> str:
    """Return a non-reversible sha256 prefix for monitoring without exposing key material."""
    return hashlib.sha256(api_key.encode("utf-8")).hexdigest()[:12]


def _normalize_key_entry(raw_line: str) -> Optional[str]:
    s = raw_line.strip()
    if not s or s.startswith("#"):
        return None
    if "=" in s:
        key_name, val = s.split("=", 1)
        if not key_name.strip().startswith("GEMINI_API_KEY") and key_name.strip() not in ("KEY", "API_KEY"):
            return None
        s = val.strip()
    if len(s) >= 2 and ((s.startswith('"') and s.endswith('"')) or (s.startswith("'") and s.endswith("'"))):
        s = s[1:-1].strip()
    if not s or s.upper() == "REPLACE_ME":
        return None
    return s


def parse_key_lines(raw_text: str) -> List[str]:
    """Parse key lines, stripping optional GEMINI_API_KEY*= prefixes and rejecting empty or REPLACE_ME entries."""
    keys: List[str] = []
    for line in raw_text.splitlines():
        normalized = _normalize_key_entry(line)
        if normalized is not None and normalized not in keys:
            keys.append(normalized)
    return keys


def is_quota_exhausted_error(exc: BaseException) -> bool:
    """Detect 429 / RESOURCE_EXHAUSTED errors across SDK exceptions, HTTP statuses, and messages."""
    status_code = getattr(exc, "status_code", None) or getattr(exc, "code", None)
    if status_code == 429 or str(status_code) == "429":
        return True
    msg = f"{type(exc).__name__}: {exc}".upper()
    return "429" in msg or "RESOURCE_EXHAUSTED" in msg or "QUOTA" in msg


@contextmanager
def _locked_file(lock_path: Path) -> Iterator[None]:
    lock_path.parent.mkdir(parents=True, exist_ok=True)
    fd = os.open(str(lock_path), os.O_CREAT | os.O_RDWR, 0o600)
    try:
        os.chmod(lock_path, 0o600)
        fcntl.flock(fd, fcntl.LOCK_EX)
        try:
            yield
        finally:
            fcntl.flock(fd, fcntl.LOCK_UN)
    finally:
        os.close(fd)


@dataclass
class KeySlot:
    index: int
    key: str = field(repr=False)
    sha256_prefix: str = field(init=False)
    quarantined_until: float = 0.0
    consecutive_failures: int = 0
    total_429s: int = 0
    total_failures: int = 0
    last_error_code: str = ""
    last_used_monotonic: Optional[float] = None

    def __post_init__(self) -> None:
        cleaned = _normalize_key_entry(self.key)
        if not cleaned:
            raise ValueError(f"Key at index {self.index} is empty or a placeholder")
        self.key = cleaned
        self.sha256_prefix = _key_fingerprint(self.key)

    def __repr__(self) -> str:
        return f"KeySlot(index={self.index}, sha256_prefix={self.sha256_prefix!r})"

    def is_healthy(self, now: float) -> bool:
        return now >= self.quarantined_until

    def to_status_dict(self, now: float, active_index: int) -> Dict[str, Any]:
        remaining_s = max(0.0, round(self.quarantined_until - now, 2))
        return {
            "index": self.index,
            "sha256_prefix": self.sha256_prefix,
            "active": self.index == active_index,
            "healthy": self.is_healthy(now),
            "quarantine_remaining_s": remaining_s,
            "consecutive_failures": self.consecutive_failures,
            "total_429s": self.total_429s,
            "total_failures": self.total_failures,
            "last_error_code": self.last_error_code,
        }


class GeminiKeyPool:
    """
    Cross-process and thread-safe 5-key Gemini AI Studio pool for 24/7 Live API
    and audience workers. Never logs, prints, or exposes raw API key strings.
    """

    def __init__(
        self,
        keys: List[str],
        *,
        state_file: Optional[Path] = None,
        base_cooldown_s: float = 30.0,
        max_cooldown_s: float = 300.0,
        jitter_s: float = 5.0,
        clock: Callable[[], float] = time.monotonic,
        rng: Optional[random.Random] = None,
    ) -> None:
        sanitized_keys = [k for k in (_normalize_key_entry(x) for x in keys) if k is not None]
        if len(sanitized_keys) != 5:
            raise ValueError(f"Expected 5 non-placeholder AI Studio keys, got {len(sanitized_keys)}")

        self._thread_lock = threading.Lock()
        self._clock = clock
        self._rng = rng if rng is not None else random.Random()
        self._base_cooldown_s = float(base_cooldown_s)
        self._max_cooldown_s = float(max_cooldown_s)
        self._jitter_s = float(jitter_s)
        self._slots: List[KeySlot] = [KeySlot(index=i, key=k) for i, k in enumerate(sanitized_keys)]
        self._cursor: int = 0
        self._active_index: int = 0

        env_state = os.environ.get("GEMINI_KEYPOOL_STATE_FILE", "").strip()
        self._state_file: Optional[Path] = (
            state_file if state_file is not None else (Path(env_state) if env_state else None)
        )
        self._lock_file: Optional[Path] = (
            self._state_file.parent / f".{self._state_file.name}.lock"
            if self._state_file is not None
            else None
        )

        if self._state_file is not None and self._lock_file is not None:
            with self._thread_lock, _locked_file(self._lock_file):
                self._sync_from_disk_unlocked(self._clock())
                self._write_state_unlocked()

    @classmethod
    def from_env_file(
        cls,
        env_var: str = "GEMINI_KEYS_FILE",
        *,
        state_env_var: str = "GEMINI_KEYPOOL_STATE_FILE",
        state_file: Optional[Path] = None,
        require_mode_0600: bool = True,
        base_cooldown_s: float = 30.0,
        max_cooldown_s: float = 300.0,
        jitter_s: float = 5.0,
        clock: Callable[[], float] = time.monotonic,
        rng: Optional[random.Random] = None,
    ) -> "GeminiKeyPool":
        raw_path = os.environ.get(env_var, "").strip()
        if not raw_path:
            raise RuntimeError(f"Environment variable {env_var} is not set")
        path = Path(raw_path)
        if not path.is_file():
            raise FileNotFoundError(f"Key file not found: {path}")

        if require_mode_0600 and os.name == "posix":
            mode = stat.S_IMODE(path.stat().st_mode)
            if mode != 0o600:
                raise PermissionError(f"Key file {path} must have permissions 0600, got {oct(mode)}")

        keys = parse_key_lines(path.read_text(encoding="utf-8"))
        if len(keys) != 5:
            raise ValueError(f"Key file {path} must contain 5 valid keys, found {len(keys)}")

        resolved_state = state_file
        if resolved_state is None:
            env_state_path = os.environ.get(state_env_var, "").strip()
            if env_state_path:
                resolved_state = Path(env_state_path)

        return cls(
            keys,
            state_file=resolved_state,
            base_cooldown_s=base_cooldown_s,
            max_cooldown_s=max_cooldown_s,
            jitter_s=jitter_s,
            clock=clock,
            rng=rng,
        )

    def _sync_from_disk_unlocked(self, now: float) -> None:
        if self._state_file is None or not self._state_file.is_file():
            return
        try:
            data = json.loads(self._state_file.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return
        if not isinstance(data, dict):
            return

        if isinstance(data.get("cursor"), int):
            self._cursor = data["cursor"] % len(self._slots)
        if isinstance(data.get("active_key_index"), int):
            self._active_index = data["active_key_index"] % len(self._slots)

        saved_now = data.get("saved_at_monotonic")
        entries = data.get("keys")
        if not isinstance(entries, list):
            return

        by_prefix: Dict[str, Dict[str, Any]] = {}
        for item in entries:
            if isinstance(item, dict) and isinstance(item.get("sha256_prefix"), str):
                by_prefix[item["sha256_prefix"]] = item

        for slot in self._slots:
            rec = by_prefix.get(slot.sha256_prefix)
            if not rec:
                continue
            rem_s = float(rec.get("quarantine_remaining_s", 0.0) or 0.0)
            if "quarantined_until_monotonic" in rec and isinstance(saved_now, (int, float)):
                raw_until = float(rec["quarantined_until_monotonic"])
                rem_from_saved = max(0.0, raw_until - float(saved_now))
                slot.quarantined_until = now + rem_from_saved if rem_from_saved > 0.0 else 0.0
            else:
                slot.quarantined_until = (now + rem_s) if rem_s > 0.0 else 0.0

            slot.consecutive_failures = int(rec.get("consecutive_failures", 0) or 0)
            slot.total_429s = int(rec.get("total_429s", 0) or 0)
            slot.total_failures = int(rec.get("total_failures", 0) or 0)
            slot.last_error_code = str(rec.get("last_error_code", "") or "")

    def _build_status_payload_unlocked(self, now: float) -> Dict[str, Any]:
        slots_payload = [s.to_status_dict(now, self._active_index) for s in self._slots]
        for idx, s in enumerate(self._slots):
            slots_payload[idx]["quarantined_until_monotonic"] = s.quarantined_until
        healthy_count = sum(1 for s in slots_payload if s["healthy"])
        return {
            "pool_size": len(self._slots),
            "healthy_keys": healthy_count,
            "active_key_index": self._active_index,
            "cursor": self._cursor,
            "saved_at_monotonic": now,
            "keys": slots_payload,
        }

    def _write_state_unlocked(self, now: Optional[float] = None) -> None:
        if self._state_file is None:
            return
        t = self._clock() if now is None else now
        payload = self._build_status_payload_unlocked(t)
        self._state_file.parent.mkdir(parents=True, exist_ok=True)
        fd, tmp_name = tempfile.mkstemp(
            prefix=f".{self._state_file.name}.",
            dir=str(self._state_file.parent),
        )
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as fh:
                fh.write(json.dumps(payload, indent=2) + "\n")
                fh.flush()
                os.fsync(fh.fileno())
            os.chmod(tmp_name, 0o600)
            os.replace(tmp_name, self._state_file)
        except Exception:
            try:
                os.unlink(tmp_name)
            except OSError:
                pass
            raise

    def acquire_key(self, preferred_index: Optional[int] = None) -> Tuple[int, str]:
        """Select the next healthy key via round-robin, sharing state across processes."""
        with self._thread_lock:
            lock_ctx = _locked_file(self._lock_file) if self._lock_file is not None else _nullcontext()
            with lock_ctx:
                now = self._clock()
                self._sync_from_disk_unlocked(now)
                total = len(self._slots)
                order: List[int] = []
                if preferred_index is not None and 0 <= preferred_index < total:
                    order.append(preferred_index)
                for offset in range(total):
                    idx = (self._cursor + offset) % total
                    if idx not in order:
                        order.append(idx)

                for idx in order:
                    slot = self._slots[idx]
                    if slot.is_healthy(now):
                        slot.last_used_monotonic = now
                        self._active_index = idx
                        self._cursor = (idx + 1) % total
                        self._write_state_unlocked(now)
                        return idx, slot.key

                raise AllKeysExhaustedError("All 5 Gemini API keys are currently in cooldown")

    def _validate_slot_index(self, index: int) -> None:
        if isinstance(index, bool) or not isinstance(index, int) or not (0 <= index < len(self._slots)):
            raise IndexError(f"Key slot index {index!r} out of range (expected 0..{len(self._slots) - 1})")

    def redact_secrets(self, add_secret: Callable[[str], None]) -> None:
        """Hand each raw key to add_secret. Callers never read ``_slots``."""
        with self._thread_lock:
            keys = [slot.key for slot in self._slots]
        for key in keys:
            add_secret(key)

    def indices_holding_secret(self, api_key: str, *, healthy_only: bool = False) -> List[int]:
        """Return slot indices that hold ``api_key``. The secret itself is not returned."""
        with self._thread_lock:
            now = self._clock()
            found: List[int] = []
            for slot in self._slots:
                if slot.key != api_key:
                    continue
                if healthy_only and not slot.is_healthy(now):
                    continue
                found.append(slot.index)
            return found

    def mark_success(self, index: int) -> None:
        self._validate_slot_index(index)
        with self._thread_lock:
            lock_ctx = _locked_file(self._lock_file) if self._lock_file is not None else _nullcontext()
            with lock_ctx:
                now = self._clock()
                self._sync_from_disk_unlocked(now)
                slot = self._slots[index]
                slot.consecutive_failures = 0
                slot.quarantined_until = 0.0
                self._write_state_unlocked(now)

    def quarantine_key(
        self,
        index: int,
        *,
        error_code: str = "429_RESOURCE_EXHAUSTED",
        cooldown_s: Optional[float] = None,
    ) -> float:
        """Quarantine a key with exponential backoff plus jitter and share across processes."""
        self._validate_slot_index(index)
        with self._thread_lock:
            lock_ctx = _locked_file(self._lock_file) if self._lock_file is not None else _nullcontext()
            with lock_ctx:
                now = self._clock()
                self._sync_from_disk_unlocked(now)
                slot = self._slots[index]
                slot.consecutive_failures += 1
                slot.total_failures += 1
                if "429" in error_code.upper() or "RESOURCE_EXHAUSTED" in error_code.upper():
                    slot.total_429s += 1
                slot.last_error_code = str(error_code)[:64]

                if cooldown_s is not None:
                    delay = max(0.1, float(cooldown_s))
                else:
                    exp_delay = self._base_cooldown_s * (2 ** max(0, slot.consecutive_failures - 1))
                    capped = min(self._max_cooldown_s, exp_delay)
                    jitter = self._rng.uniform(0.0, self._jitter_s) if self._jitter_s > 0 else 0.0
                    delay = capped + jitter

                slot.quarantined_until = now + delay
                if self._active_index == index:
                    self._cursor = (index + 1) % len(self._slots)
                self._write_state_unlocked(now)
                return delay

    def status_snapshot(self) -> Dict[str, Any]:
        """Return safe status summary containing only key index and sha256 prefix."""
        with self._thread_lock:
            lock_ctx = _locked_file(self._lock_file) if self._lock_file is not None else _nullcontext()
            with lock_ctx:
                now = self._clock()
                self._sync_from_disk_unlocked(now)
                slots_payload = [s.to_status_dict(now, self._active_index) for s in self._slots]
                healthy_count = sum(1 for s in slots_payload if s["healthy"])
                return {
                    "pool_size": len(self._slots),
                    "healthy_keys": healthy_count,
                    "active_key_index": self._active_index,
                    "keys": slots_payload,
                }

    def write_status_json(self, output_path: Path) -> None:
        """Atomically write the non-secret monitor status JSON."""
        payload = self.status_snapshot()
        output_path.parent.mkdir(parents=True, exist_ok=True)
        fd, tmp_name = tempfile.mkstemp(prefix=f".{output_path.name}.", dir=str(output_path.parent))
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as fh:
                fh.write(json.dumps(payload, indent=2) + "\n")
                fh.flush()
                os.fsync(fh.fileno())
            os.chmod(tmp_name, 0o640)
            os.replace(tmp_name, output_path)
        except Exception:
            try:
                os.unlink(tmp_name)
            except OSError:
                pass
            raise

    async def run_live_session_with_failover(
        self,
        connect_and_stream: Callable[[str, Optional[str]], Awaitable[Optional[str]]],
        *,
        initial_resumption_handle: Optional[str] = None,
        max_failovers: int = 12,
        sleep_fn: Optional[Callable[[float], Awaitable[None]]] = None,
    ) -> Optional[str]:
        """
        Run a persistent Live API session, failing over to another healthy key on
        429/RESOURCE_EXHAUSTED or transient errors while preserving the latest session
        resumption handle across reconnects.
        """
        sleeper = sleep_fn if sleep_fn is not None else asyncio.sleep
        resumption_handle = initial_resumption_handle
        preferred_idx: Optional[int] = None
        attempts = 0

        while attempts < max_failovers:
            attempts += 1
            try:
                key_idx, api_key = self.acquire_key(preferred_index=preferred_idx)
            except AllKeysExhaustedError:
                snap = self.status_snapshot()
                soonest = min(
                    (float(k.get("quarantine_remaining_s", 0.05)) for k in snap["keys"]),
                    default=0.05,
                )
                await sleeper(max(0.05, soonest))
                preferred_idx = None
                continue

            try:
                updated_handle = await connect_and_stream(api_key, resumption_handle)
                if updated_handle:
                    resumption_handle = updated_handle
                self.mark_success(key_idx)
                return resumption_handle
            except Exception as exc:
                err_code = "429_RESOURCE_EXHAUSTED" if is_quota_exhausted_error(exc) else type(exc).__name__
                self.quarantine_key(key_idx, error_code=err_code)
                preferred_idx = None

        raise AllKeysExhaustedError("Exceeded maximum failover attempts across Gemini key pool")


@contextmanager
def _nullcontext() -> Iterator[None]:
    yield
