#!/usr/bin/env python3
"""
Asynchronous CPU post-production runner invoked by artacast-postprod@<ep_id>.service.
Runs tools/artacast-live-relay/artacast-finish.py in the background at low CPU priority
so the next 20-minute live episode is never delayed.
"""
import json
import os
import re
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


def pick_ready_key(state_path: str) -> tuple[str, str]:
    keys = []
    for i in range(1, 6):
        val = os.environ.get(f"GEMINI_API_KEY_{i}", "").strip()
        if val and val != "REPLACE_ME":
            keys.append((str(i), val))
    if not keys:
        fb = os.environ.get("GEMINI_API_KEY", "").strip()
        if fb and fb != "REPLACE_ME":
            keys.append(("default", fb))
    if not keys:
        return "", ""
    cursor, cooldowns = 0, {}
    try:
        if os.path.isfile(state_path):
            d = json.load(open(state_path, encoding="utf-8"))
            cursor = int(d.get("cursor", 0))
            cooldowns = dict(d.get("cooldowns") or {})
    except Exception:
        pass
    now = time.time()
    n = len(keys)
    ordered = [keys[(cursor + i) % n] for i in range(n)]
    for slot, val in ordered:
        if float(cooldowns.get(slot, 0)) <= now:
            return slot, val
    return ordered[0]


def main() -> int:
    if len(sys.argv) < 2 or not re.fullmatch(r"[0-9]{8}-[0-9]{6}", sys.argv[1]):
        print("Usage: artacast-postprod-runner.py <YYYYMMDD-HHMMSS>", file=sys.stderr)
        return 2
    ep_id = sys.argv[1]

    repo_dir = os.environ.get("ARTACAST_REPO_DIR", "/opt/artacast/repo")
    venv_dir = os.environ.get("ARTACAST_VENV_DIR", "/opt/artacast/venv")
    state_dir = os.environ.get("ARTACAST_STATE_DIR", "/var/lib/artacast/state")
    rec_dir = os.environ.get("ARTACAST_RECORDINGS_DIR", "/var/lib/artacast/recordings")
    post_dir = os.environ.get("ARTACAST_POSTPROD_DIR", "/var/lib/artacast/postprod")
    log_dir = os.environ.get("ARTACAST_LOG_DIR", "/var/log/artacast")

    rec_path = os.path.join(rec_dir, f"artacast-{ep_id}.wav")
    if not os.path.isfile(rec_path):
        print(f"[artacast-postprod] recording not found: {rec_path}", file=sys.stderr)
        return 1

    finish_script = os.path.join(repo_dir, "tools", "artacast-live-relay", "artacast-finish.py")
    if not os.path.isfile(finish_script):
        print(f"[artacast-postprod] finish script missing: {finish_script}", file=sys.stderr)
        return 1

    slot, api_key = pick_ready_key(os.path.join(state_dir, "key-state.json"))
    if not api_key:
        print("[artacast-postprod] no GEMINI_API_KEY available", file=sys.stderr)
        return 1

    py_bin = os.path.join(venv_dir, "bin", "python3") if os.path.isfile(os.path.join(venv_dir, "bin", "python3")) else sys.executable
    ep_out_dir = os.path.join(post_dir, f"ep-{ep_id}")
    os.makedirs(ep_out_dir, exist_ok=True)
    os.makedirs(log_dir, exist_ok=True)

    env = os.environ.copy()
    env["GEMINI_API_KEY"] = api_key
    cmd = [py_bin, finish_script, "--raw", rec_path, "--out-dir", ep_out_dir, "--out-base", f"artacast-{ep_id}"]

    sd_notify(f"READY=1\nSTATUS=Post-producing {ep_id}")
    stop_wd = threading.Event()

    def wd():
        while not stop_wd.wait(15.0):
            sd_notify(f"WATCHDOG=1\nSTATUS=Post-producing {ep_id}")

    t = threading.Thread(target=wd, daemon=True)
    t.start()
    try:
        with open(os.path.join(log_dir, "postprod.log"), "a", encoding="utf-8") as plf:
            plf.write(f"\n=== Post-prod {ep_id} (key slot #{slot}) ===\n")
            plf.flush()
            proc = subprocess.Popen(cmd, env=env, stdout=plf, stderr=subprocess.STDOUT)
            try:
                rc = proc.wait(timeout=360)
            except subprocess.TimeoutExpired:
                proc.terminate()
                try:
                    proc.wait(timeout=15)
                except subprocess.TimeoutExpired:
                    proc.kill()
                    proc.wait()
                rc = 124
        return rc
    finally:
        stop_wd.set()
        sd_notify("STOPPING=1")


if __name__ == "__main__":
    sys.exit(main())

