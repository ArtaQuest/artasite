#!/usr/bin/env python3
"""
Unattended 15-minute ArtaCast live-show runner wrapper.
- Enforces single-episode exclusivity via /run/artacast/show.lock (flock).
- Rotates across the 5 Google AI Studio keys in /etc/artacast/ai-keys.env with persistent
  cooldown tracking (stores slot numbers only, never API key values).
- Resolves PR #139's supervisor.py (or configured entrypoint), passes all settings via env vars
  plus supported CLI flags, and enforces a hard proc.wait(timeout=duration_s + 90) ceiling.
- Pets systemd WATCHDOG=1 ONLY when the child is alive AND either show.log advanced within 60 s
  or the audio bus reports producer_connected=true within 15 s.
- Triggers post-production asynchronously via artacast-postprod@<ep_id>.service so the next
  20-minute live show slot is never delayed.
"""
import fcntl
import json
import os
import shlex
import shutil
import signal
import socket
import subprocess
import sys
import threading
import time


def sd_notify(msg: str) -> None:
    addr = os.environ.get("NOTIFY_SOCKET")
    if not addr:
        return
    if addr.startswith("@"):
        addr = "\0" + addr[1:]
    try:
        with socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM) as s:
            s.sendto(msg.encode("utf-8"), addr)
    except OSError:
        pass


def atomic_write_text(path: str, text: str) -> None:
    os.makedirs(os.path.dirname(path), exist_ok=True)
    tmp = f"{path}.tmp.{os.getpid()}"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(tmp, path)


def load_ai_keys() -> list[tuple[str, str]]:
    keys = []
    for i in range(1, 6):
        val = os.environ.get(f"GEMINI_API_KEY_{i}", "").strip()
        if val and val != "REPLACE_ME":
            keys.append((str(i), val))
    if not keys:
        fallback = os.environ.get("GEMINI_API_KEY", "").strip()
        if fallback and fallback != "REPLACE_ME":
            keys.append(("default", fallback))
    return keys


def load_key_state(path: str) -> dict:
    if not os.path.isfile(path):
        return {"cursor": 0, "cooldowns": {}}
    try:
        with open(path, encoding="utf-8") as f:
            data = json.load(f)
        if isinstance(data, dict):
            return {"cursor": int(data.get("cursor", 0)), "cooldowns": dict(data.get("cooldowns") or {})}
    except Exception:
        pass
    return {"cursor": 0, "cooldowns": {}}


def save_key_state(path: str, state: dict) -> None:
    atomic_write_text(path, json.dumps(state, indent=1) + "\n")


def ordered_key_slots(keys: list[tuple[str, str]], state: dict) -> list[tuple[str, str]]:
    now = time.time()
    n = len(keys)
    start = state["cursor"] % n
    rotated = [keys[(start + i) % n] for i in range(n)]
    cooldowns = state.get("cooldowns") or {}
    ready = [k for k in rotated if float(cooldowns.get(k[0], 0)) <= now]
    cooling = [k for k in rotated if float(cooldowns.get(k[0], 0)) > now]
    return ready + cooling


def _append_supported_flags(base_cmd: list[str], audio_sock: str, duration_s: int, rec_path: str, slate_file: str) -> list[str]:
    """Inspect --help once so we only pass flags accepted by supervisor.py or legacy entrypoints."""
    help_txt = ""
    try:
        r = subprocess.run(base_cmd + ["--help"], capture_output=True, text=True, timeout=8, check=False)
        help_txt = (r.stdout or "") + "\n" + (r.stderr or "")
    except Exception:
        help_txt = ""
    flag_map = [
        ("--audio-sock", audio_sock),
        ("--duration", str(duration_s)),
        ("--recording-out", rec_path),
        ("--slate-file", slate_file),
    ]
    out = list(base_cmd)
    for flag, val in flag_map:
        if flag in help_txt:
            out.extend([flag, val])
    return out


def resolve_show_command(repo_dir: str, venv_dir: str, audio_sock: str, duration_s: int, rec_path: str, slate_file: str) -> list[str]:
    override = os.environ.get("ARTACAST_SHOW_CMD", "").strip()
    if override:
        return _append_supported_flags(shlex.split(override), audio_sock, duration_s, rec_path, slate_file)
    show_dir = os.path.join(repo_dir, "tools", "artacast-live-show")
    py_bin = os.path.join(venv_dir, "bin", "python3") if os.path.isfile(os.path.join(venv_dir, "bin", "python3")) else sys.executable
    for py_cand in ("supervisor.py", "run.py", "main.py", "live_show.py"):
        p = os.path.join(show_dir, py_cand)
        if os.path.isfile(p):
            return _append_supported_flags([py_bin, p], audio_sock, duration_s, rec_path, slate_file)
    for js_cand in ("run.mjs", "index.mjs", "server.mjs", "index.js"):
        p = os.path.join(show_dir, js_cand)
        if os.path.isfile(p):
            return _append_supported_flags(["node", p], audio_sock, duration_s, rec_path, slate_file)
    raise FileNotFoundError(f"No live-show entrypoint found in {show_dir} (set ARTACAST_SHOW_CMD or merge PR #139)")


def prune_old_files(directory: str, keep_days: int) -> None:
    if keep_days <= 0 or not os.path.isdir(directory):
        return
    cutoff = time.time() - keep_days * 86400
    for name in os.listdir(directory):
        p = os.path.join(directory, name)
        try:
            if os.path.getmtime(p) < cutoff:
                if os.path.isdir(p):
                    shutil.rmtree(p, ignore_errors=True)
                else:
                    os.unlink(p)
        except OSError:
            pass


def child_is_making_progress(proc: subprocess.Popen, show_log: str, status_file: str, start_mono: float) -> bool:
    if proc.poll() is not None:
        return False
    now_wall = time.time()
    # Allow 30 s startup grace before requiring log or audio-bus activity
    if time.monotonic() - start_mono < 30.0:
        return True
    try:
        if os.path.isfile(show_log) and (now_wall - os.path.getmtime(show_log)) <= 60.0:
            return True
    except OSError:
        pass
    try:
        if os.path.isfile(status_file):
            with open(status_file, encoding="utf-8") as f:
                st = json.load(f)
            if st.get("producer_connected") and (now_wall - float(st.get("ts", 0))) <= 15.0:
                return True
    except Exception:
        pass
    return False


def trigger_async_postprod(ep_id: str, rec_path: str, post_dir: str, log_dir: str) -> None:
    unit = f"artacast-postprod@{ep_id}.service"
    r = subprocess.run(["systemctl", "start", "--no-block", unit], capture_output=True, text=True, check=False)
    if r.returncode == 0:
        print(f"[artacast-show] queued asynchronous post-production unit {unit}", flush=True)
        return
    # Fallback if D-Bus/polkit is unavailable in a non-systemd test harness
    runner = "/opt/artacast/bin/artacast-postprod-runner.py"
    if os.path.isfile(runner):
        with open(os.path.join(log_dir, "postprod.log"), "a", encoding="utf-8") as plf:
            subprocess.Popen([sys.executable, runner, ep_id], stdout=plf, stderr=subprocess.STDOUT, start_new_session=True)


def main() -> int:
    repo_dir = os.environ.get("ARTACAST_REPO_DIR", "/opt/artacast/repo")
    venv_dir = os.environ.get("ARTACAST_VENV_DIR", "/opt/artacast/venv")
    state_dir = os.environ.get("ARTACAST_STATE_DIR", "/var/lib/artacast/state")
    rec_dir = os.environ.get("ARTACAST_RECORDINGS_DIR", "/var/lib/artacast/recordings")
    post_dir = os.environ.get("ARTACAST_POSTPROD_DIR", "/var/lib/artacast/postprod")
    log_dir = os.environ.get("ARTACAST_LOG_DIR", "/var/log/artacast")
    run_dir = os.environ.get("ARTACAST_RUN_DIR", "/run/artacast")
    audio_sock = os.environ.get("ARTACAST_AUDIO_SOCK", "/run/artacast/audio.sock")
    slate_file = os.environ.get("ARTACAST_SLATE_FILE", "/run/artacast/slate.txt")
    status_file = os.environ.get("ARTACAST_STREAM_STATUS_FILE", "/run/artacast/stream-status.json")
    duration_s = int(os.environ.get("ARTACAST_SHOW_DURATION_S", "900"))
    cooldown_s = int(os.environ.get("ARTACAST_KEY_COOLDOWN_S", "900"))
    retention_days = int(os.environ.get("ARTACAST_RECORDING_RETENTION_DAYS", "7"))
    run_postprod = os.environ.get("ARTACAST_RUN_POSTPROD", "1") == "1"

    for d in (state_dir, rec_dir, post_dir, log_dir, run_dir):
        os.makedirs(d, exist_ok=True)

    lock_path = os.path.join(run_dir, "show.lock")
    lock_fd = open(lock_path, "w", encoding="utf-8")
    try:
        fcntl.flock(lock_fd.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        print("[artacast-show] another episode is already running; skipping overlap", flush=True)
        return 0

    keys = load_ai_keys()
    if not keys:
        print("[artacast-show] ERROR: no GEMINI_API_KEY_1..5 configured in /etc/artacast/ai-keys.env", file=sys.stderr, flush=True)
        return 1

    stopping = threading.Event()
    active_proc = {"proc": None, "started": 0.0}

    def on_sig(signum, _frame):
        print(f"[artacast-show] received signal {signum}, stopping active episode", flush=True)
        stopping.set()
        p = active_proc["proc"]
        if p and p.poll() is None:
            p.terminate()

    signal.signal(signal.SIGTERM, on_sig)
    signal.signal(signal.SIGINT, on_sig)

    ep_id = time.strftime("%Y%m%d-%H%M%S", time.gmtime())
    rec_path = os.path.join(rec_dir, f"artacast-{ep_id}.wav")
    key_state_path = os.path.join(state_dir, "key-state.json")
    show_log = os.path.join(log_dir, "show.log")

    state = load_key_state(key_state_path)
    candidates = ordered_key_slots(keys, state)
    state["cursor"] = (state["cursor"] + 1) % len(keys)
    save_key_state(key_state_path, state)

    sd_notify(f"READY=1\nSTATUS=Starting episode {ep_id}")
    watchdog_stop = threading.Event()

    def watchdog_loop():
        while not watchdog_stop.wait(15.0):
            p = active_proc["proc"]
            if p is None:
                sd_notify(f"WATCHDOG=1\nSTATUS=Preparing episode {ep_id}")
            elif child_is_making_progress(p, show_log, status_file, active_proc["started"]):
                sd_notify(f"WATCHDOG=1\nSTATUS=Episode {ep_id} active")
            else:
                print(f"[artacast-show] watchdog detected stalled child for {ep_id}; terminating", file=sys.stderr, flush=True)
                p.terminate()
                break

    t_wd = threading.Thread(target=watchdog_loop, daemon=True)
    t_wd.start()

    try:
        cmd = resolve_show_command(repo_dir, venv_dir, audio_sock, duration_s, rec_path, slate_file)
        succeeded = False

        for attempt_idx, (slot, key_val) in enumerate(candidates):
            if stopping.is_set():
                break
            ordered_vals = [kv for _, kv in candidates[attempt_idx:] + candidates[:attempt_idx]]
            env = os.environ.copy()
            env["GEMINI_API_KEY"] = key_val
            env["GEMINI_API_KEYS"] = ",".join(ordered_vals)
            env["ARTACAST_EPISODE_ID"] = ep_id
            env["ARTACAST_KEY_SLOT"] = slot
            env["ARTACAST_AUDIO_SOCK"] = audio_sock
            env["ARTACAST_SHOW_DURATION_S"] = str(duration_s)
            env["ARTACAST_RECORDING_OUT"] = rec_path
            env["ARTACAST_SLATE_FILE"] = slate_file

            atomic_write_text(slate_file, f"ON AIR · ArtaCast Episode {ep_id} (15 min live)\n")
            start_m = time.monotonic()
            print(f"[artacast-show] launching episode {ep_id} on AI key slot #{slot}", flush=True)

            with open(show_log, "a", encoding="utf-8") as lf:
                lf.write(f"\n=== Episode {ep_id} start (key slot #{slot}) ===\n")
                lf.flush()
                proc = subprocess.Popen(cmd, env=env, stdout=lf, stderr=subprocess.STDOUT)
                active_proc["proc"] = proc
                active_proc["started"] = start_m
                try:
                    rc = proc.wait(timeout=duration_s + 90)
                except subprocess.TimeoutExpired:
                    print(f"[artacast-show] episode {ep_id} exceeded {duration_s + 90}s timeout; killing", file=sys.stderr, flush=True)
                    proc.terminate()
                    try:
                        proc.wait(timeout=15)
                    except subprocess.TimeoutExpired:
                        proc.kill()
                        proc.wait()
                    rc = 124
                finally:
                    active_proc["proc"] = None

            elapsed = time.monotonic() - start_m
            if rc == 0:
                succeeded = True
                print(f"[artacast-show] episode {ep_id} completed in {elapsed:.1f}s (slot #{slot})", flush=True)
                break

            state["cooldowns"][slot] = time.time() + cooldown_s
            save_key_state(key_state_path, state)
            print(f"[artacast-show] slot #{slot} failed rc={rc} after {elapsed:.1f}s; cooling down {cooldown_s}s", file=sys.stderr, flush=True)
            if elapsed >= 60.0 or rc == 124:
                break
            time.sleep(2.0)

        if succeeded and run_postprod and os.path.isfile(rec_path) and os.path.getsize(rec_path) > 10000:
            trigger_async_postprod(ep_id, rec_path, post_dir, log_dir)

        prune_old_files(rec_dir, retention_days)
        prune_old_files(post_dir, retention_days)
        return 0 if succeeded else 1
    finally:
        watchdog_stop.set()
        atomic_write_text(slate_file, "STANDBY · Next 15-minute ArtaCast interview starting soon\n")
        sd_notify("STOPPING=1")
        try:
            fcntl.flock(lock_fd.fileno(), fcntl.LOCK_UN)
            lock_fd.close()
        except OSError:
            pass


if __name__ == "__main__":
    sys.exit(main())

