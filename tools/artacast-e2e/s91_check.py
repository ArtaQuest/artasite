#!/usr/bin/env python3
"""
Read-only helper for Handoff §9.1 (manual unlisted Go-live E2E runbook).

Strictly read-only: performs only GET requests (or reads local JSON snapshots)
and prints secret-free JSON/text summaries. Never prints, logs, or writes
cookies, nonces, relay tickets, stream keys, or RTMPS URLs, and never executes
Azure power commands or mutates WordPress/YouTube state.

Subcommands:
  live-state        Check GET artacast/live/state?id=<id> (or --from-file)
                    and assert yt_state, privacy == "unlisted", broadcast id,
                    relay_check badge, and Go-live window.
  vm-guard          Verify it is safe to deallocate artacast-relay (not live,
                    healthz streams == 0, and no booked episode within T-35).
  cleanup-checklist Emit the operator cleanup checklist for a test episode.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any

# Constants matching wp-content/plugins/aquest/src/CastLive.php and CastRelay.php
EARLY_S = 30 * 60        # CastLive::EARLY_S (Go live opens T-30 min)
LATE_S = 3 * 3600        # CastLive::LATE_S  (window closes end + 3 h)
RELAY_LEAD_S = 35 * 60   # CastRelay::LEAD_S (VM starts T-35 min; do not deallocate inside)
EXPECT_MAX_STREAMS = 1   # CastRelay::EXPECT_MAX

DEFAULT_WP_BASE = "https://artaquest.com/wp-json/aq/v1"
DEFAULT_HEALTHZ_URL = "https://artacast-live.spaincentral.cloudapp.azure.com/healthz"
RELAY_VM_NAME = "artacast-relay"
RELAY_RG_NAME = "rg-artacast-relay"


def http_get_json(url: str, headers: dict[str, str] | None = None, timeout: int = 20) -> dict[str, Any]:
    """Perform a read-only GET expecting JSON. Never includes secrets in errors."""
    req = urllib.request.Request(url, method="GET", headers=headers or {"Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read(1_000_000).decode("utf-8")
            data = json.loads(raw)
            if not isinstance(data, dict):
                raise RuntimeError(f"Expected JSON object from {urllib.parse.urlsplit(url).path}")
            return data
    except urllib.error.HTTPError as exc:
        why = ""
        try:
            body = json.loads(exc.read(65536).decode("utf-8", "replace"))
            if isinstance(body, dict):
                why = str(body.get("error") or body.get("code") or "")[:60]
        except Exception:
            pass
        path = urllib.parse.urlsplit(url).path
        raise RuntimeError(f"HTTP {exc.code} on {path}" + (f" ({why})" if why else "")) from None
    except urllib.error.URLError as exc:
        host = urllib.parse.urlsplit(url).netloc
        raise RuntimeError(f"Network error contacting {host}: {type(exc.reason).__name__}") from None


def load_json_file(path: str) -> dict[str, Any]:
    with open(path, encoding="utf-8") as fh:
        data = json.load(fh)
    if not isinstance(data, dict):
        raise RuntimeError(f"Expected JSON object in {path}")
    return data


def fetch_live_state(request_id: int, wp_base: str) -> dict[str, Any]:
    """Read GET artacast/live/state?id=<id> using AQ_HOST_COOKIE and AQ_HOST_NONCE from env."""
    cookie = os.environ.get("AQ_HOST_COOKIE", "").strip()
    nonce = os.environ.get("AQ_HOST_NONCE", "").strip()
    if not cookie or not nonce:
        raise RuntimeError("Missing required env vars: AQ_HOST_COOKIE and AQ_HOST_NONCE (or pass --from-file)")
    url = f"{wp_base.rstrip('/')}/artacast/live/state?" + urllib.parse.urlencode({"id": request_id})
    return http_get_json(url, headers={
        "Accept": "application/json",
        "Cookie": cookie,
        "X-WP-Nonce": nonce,
    })


def evaluate_live_state(
    data: dict[str, Any],
    *,
    expect_state: str | None = "ready",
    require_relay_ready: bool = False,
    check_window: bool = False,
    now: int | None = None,
) -> dict[str, Any]:
    """Evaluate a CastLive::state payload against §9.1 unlisted E2E invariants."""
    now_ts = int(time.time()) if now is None else int(now)
    failures: list[str] = []

    if data.get("ok") is not True:
        failures.append("response ok is not true")
    if data.get("connected") is not True:
        failures.append("YouTube is not connected (connected != true)")
    if data.get("relay_ready") is not True:
        failures.append("relay is not configured (relay_ready != true)")

    live = data.get("live") if isinstance(data.get("live"), dict) else {}
    yt_state = str(live.get("state") or "")
    yt_note = str(live.get("note") or "")[:250]
    privacy = str(live.get("privacy") or "")
    broadcast_id = str(live.get("video_id") or "")
    room_key = str(live.get("key") or "")

    # Binding rule 4: test broadcast must ALWAYS be unlisted.
    if privacy != "unlisted":
        failures.append(f"privacy must be 'unlisted', got {privacy!r}")

    if not broadcast_id:
        failures.append("broadcast_id (live.video_id) is missing")

    if not room_key:
        failures.append("audience room_key (live.key) is missing")

    if expect_state is not None and yt_state != expect_state:
        failures.append(f"expected yt_state={expect_state!r}, got {yt_state!r}" + (f" (yt_note={yt_note!r})" if yt_note else ""))

    relay_check = data.get("relay_check") if isinstance(data.get("relay_check"), dict) else {}
    badge_state = str(relay_check.get("state") or "")
    badge_label = str(relay_check.get("label") or "")
    if require_relay_ready and badge_state != "ready":
        failures.append(f"relay badge not ready: state={badge_state!r} label={badge_label!r}")

    start_ts = int(data.get("start_ts") or 0)
    end_ts = int(data.get("end_ts") or 0)
    window_open_ts = start_ts - EARLY_S if start_ts > 0 else 0
    window_close_ts = end_ts + LATE_S if end_ts > 0 else 0

    window_status = "unknown"
    seconds_until_open = 0
    if start_ts > 0 and end_ts > 0:
        if now_ts < window_open_ts:
            window_status = "too_early"
            seconds_until_open = window_open_ts - now_ts
        elif now_ts > window_close_ts:
            window_status = "too_late"
        else:
            window_status = "open"

    if check_window and window_status != "open":
        if window_status == "too_early":
            failures.append(f"Go-live window not open yet (opens in {seconds_until_open}s at T-30m)")
        elif window_status == "too_late":
            failures.append("Go-live window has closed (past end_ts + 3h)")
        else:
            failures.append("missing booked meeting timestamps (start_ts/end_ts)")

    return {
        "pass": len(failures) == 0,
        "failures": failures,
        "request_id": int(data.get("request_id") or 0),
        "yt_state": yt_state,
        "yt_note": yt_note,
        "privacy": privacy,
        "broadcast_id": broadcast_id,
        "watch_url": str(live.get("watch_url") or ""),
        "room_key": room_key,
        "audience_path": str(live.get("audience") or ""),
        "relay_badge_state": badge_state,
        "relay_badge_label": badge_label,
        "start_ts": start_ts,
        "end_ts": end_ts,
        "window_status": window_status,
        "seconds_until_open": seconds_until_open,
    }


def evaluate_vm_guard(
    *,
    live_state: dict[str, Any] | None = None,
    healthz: dict[str, Any] | None = None,
    next_start_ts: list[int] | None = None,
    now: int | None = None,
) -> dict[str, Any]:
    """
    Determine whether deallocating artacast-relay is permitted under Handoff §3 rules:
      - Never stop/deallocate while an episode is live (yt_state in starting/live).
      - Never stop/deallocate while relay /healthz reports active streams > 0.
      - Never stop/deallocate within T-35 (2100 s) of any booked episode start,
        or while a booked episode window is active.
    """
    now_ts = int(time.time()) if now is None else int(now)
    reasons: list[str] = []

    if live_state is not None:
        live = live_state.get("live") if isinstance(live_state.get("live"), dict) else {}
        yt_state = str(live.get("state") or "")
        if yt_state in ("starting", "live"):
            reasons.append(f"episode is active (yt_state={yt_state!r})")
        st_start = int(live_state.get("start_ts") or 0)
        st_end = int(live_state.get("end_ts") or 0)
        if yt_state not in ("complete", "deleted") and st_start > 0:
            if st_start - RELAY_LEAD_S <= now_ts <= (st_end if st_end > 0 else st_start + 3600):
                reasons.append(f"state episode (start_ts={st_start}) is within T-35 or currently in session")

    if healthz is not None:
        streams = healthz.get("streams")
        if not isinstance(streams, int):
            reasons.append("relay /healthz missing integer 'streams' count (fail closed)")
        elif streams > 0:
            reasons.append(f"relay /healthz reports {streams} active stream(s)")

    for ts in next_start_ts or []:
        delta = int(ts) - now_ts
        if -3600 <= delta <= RELAY_LEAD_S:
            reasons.append(f"booked episode at start_ts={int(ts)} is within T-35 ({delta}s from now)")

    return {
        "safe_to_deallocate": len(reasons) == 0,
        "reasons": reasons,
        "vm": RELAY_VM_NAME,
        "resource_group": RELAY_RG_NAME,
        "deallocate_command": f"/home/box/azcli/bin/az vm deallocate -g {RELAY_RG_NAME} -n {RELAY_VM_NAME}",
        "verify_command": (
            f"/home/box/azcli/bin/az vm get-instance-view -g {RELAY_RG_NAME} -n {RELAY_VM_NAME} "
            '--query "instanceView.statuses[?starts_with(code, \'PowerState/\')].code" -o tsv'
        ),
    }


def build_cleanup_checklist(request_id: int, broadcast_id: str, room_key: str = "") -> dict[str, Any]:
    """Build the operator cleanup checklist for §9.1 step 7 (never mutates anything)."""
    studio_url = (
        f"https://studio.youtube.com/video/{urllib.parse.quote(broadcast_id)}/edit"
        if broadcast_id else "(check YouTube Studio -> Content -> Live)"
    )
    steps = [
        {
            "step": 1,
            "owner": "browser_operator (host)",
            "action": "Confirm broadcast ended: press End live in meeting room and verify yt_state == 'complete'.",
            "verify": f"python3 tools/artacast-e2e/s91_check.py live-state --request-id {request_id} --expect-state complete",
        },
        {
            "step": 2,
            "owner": "vm_operator",
            "action": "Confirm no episode is live and no booking is within T-35 before deallocating.",
            "verify": f"python3 tools/artacast-e2e/s91_check.py vm-guard --request-id {request_id} --check-healthz",
        },
        {
            "step": 3,
            "owner": "vm_operator",
            "action": f"Deallocate {RELAY_VM_NAME} (never stop-without-deallocate) and confirm PowerState/deallocated.",
            "command": f"/home/box/azcli/bin/az vm deallocate -g {RELAY_RG_NAME} -n {RELAY_VM_NAME}",
            "verify": (
                f"/home/box/azcli/bin/az vm get-instance-view -g {RELAY_RG_NAME} -n {RELAY_VM_NAME} "
                '--query "instanceView.statuses[?starts_with(code, \'PowerState/\')].code" -o tsv'
            ),
        },
        {
            "step": 4,
            "owner": "browser_operator (guest + host)",
            "action": (
                f"Withdraw test episode request_id={request_id} from /artacast/ (guest POST artacast/withdraw) "
                "and cancel the booked meeting as host if still open."
            ),
        },
        {
            "step": 5,
            "owner": "browser_operator (YouTube Studio)",
            "action": f"Delete the unlisted test broadcast {broadcast_id or '<broadcast_id>'} by hand in YouTube Studio.",
            "studio_url": studio_url,
        },
    ]
    return {
        "request_id": request_id,
        "broadcast_id": broadcast_id,
        "room_key": room_key,
        "studio_url": studio_url,
        "steps": steps,
    }


def format_cleanup_text(checklist: dict[str, Any]) -> str:
    lines = [
        f"ArtaCast §9.1 Cleanup Checklist (request_id={checklist['request_id']}, broadcast_id={checklist['broadcast_id'] or 'N/A'})",
    ]
    for item in checklist["steps"]:
        lines.append(f"{item['step']}. [{item['owner']}] {item['action']}")
        if item.get("command"):
            lines.append(f"   Run:    {item['command']}")
        if item.get("verify"):
            lines.append(f"   Verify: {item['verify']}")
        if item.get("studio_url"):
            lines.append(f"   Studio: {item['studio_url']}")
    return "\n".join(lines)


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(description="Read-only checker and guards for Handoff §9.1 unlisted Go-live E2E.")
    sub = p.add_subparsers(dest="cmd", required=True)

    ls = sub.add_parser("live-state", help="Assert GET artacast/live/state invariants (unlisted, yt_state, broadcast id).")
    ls.add_argument("--request-id", type=int, default=0, help="ArtaCast request id to query.")
    ls.add_argument("--wp-base", default=os.environ.get("ARTAQUEST_BASE", DEFAULT_WP_BASE))
    ls.add_argument("--from-file", default="", help="Read a saved live/state JSON file instead of calling WordPress.")
    ls.add_argument("--expect-state", default="ready", choices=["ready", "starting", "live", "complete", "any"],
                    help="Expected live.state (default: ready; use 'any' to skip state check).")
    ls.add_argument("--require-relay-ready", action="store_true", help="Assert relay_check.state == 'ready'.")
    ls.add_argument("--check-window", action="store_true", help="Assert current time is inside [start-30m, end+3h].")
    ls.add_argument("--now", type=int, default=None, help="Override Unix timestamp for deterministic checks.")

    vg = sub.add_parser("vm-guard", help="Check whether artacast-relay may be safely deallocated (Handoff §3).")
    vg.add_argument("--request-id", type=int, default=0, help="Optional request id to fetch GET artacast/live/state.")
    vg.add_argument("--wp-base", default=os.environ.get("ARTAQUEST_BASE", DEFAULT_WP_BASE))
    vg.add_argument("--state-file", default="", help="Optional saved live/state JSON file.")
    vg.add_argument("--check-healthz", action="store_true", help="Fetch relay /healthz and require streams == 0.")
    vg.add_argument("--healthz-url", default=DEFAULT_HEALTHZ_URL)
    vg.add_argument("--healthz-file", default="", help="Optional saved /healthz JSON file.")
    vg.add_argument("--next-start-ts", type=int, action="append", default=[],
                    help="Unix start timestamp of any upcoming booked episode (repeatable).")
    vg.add_argument("--now", type=int, default=None, help="Override Unix timestamp for deterministic checks.")

    cc = sub.add_parser("cleanup-checklist", help="Print the operator cleanup checklist for step 7.")
    cc.add_argument("--request-id", type=int, required=True)
    cc.add_argument("--broadcast-id", default="")
    cc.add_argument("--room-key", default="")
    cc.add_argument("--format", choices=["json", "text"], default="text")
    return p


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    try:
        if args.cmd == "live-state":
            if args.from_file:
                data = load_json_file(args.from_file)
            elif args.request_id > 0:
                data = fetch_live_state(args.request_id, args.wp_base)
            else:
                raise RuntimeError("Pass either --request-id <id> or --from-file <path>")
            expect = None if args.expect_state == "any" else args.expect_state
            res = evaluate_live_state(
                data,
                expect_state=expect,
                require_relay_ready=args.require_relay_ready,
                check_window=args.check_window,
                now=args.now,
            )
            print(json.dumps(res, indent=2))
            return 0 if res["pass"] else 1

        if args.cmd == "vm-guard":
            live_state = None
            if args.state_file:
                live_state = load_json_file(args.state_file)
            elif args.request_id > 0:
                live_state = fetch_live_state(args.request_id, args.wp_base)

            healthz = None
            if args.healthz_file:
                healthz = load_json_file(args.healthz_file)
            elif args.check_healthz:
                healthz = http_get_json(args.healthz_url)

            res = evaluate_vm_guard(
                live_state=live_state,
                healthz=healthz,
                next_start_ts=args.next_start_ts,
                now=args.now,
            )
            print(json.dumps(res, indent=2))
            return 0 if res["safe_to_deallocate"] else 1

        if args.cmd == "cleanup-checklist":
            checklist = build_cleanup_checklist(args.request_id, args.broadcast_id, args.room_key)
            if args.format == "json":
                print(json.dumps(checklist, indent=2))
            else:
                print(format_cleanup_text(checklist))
            return 0
    except RuntimeError as exc:
        print(json.dumps({"error": str(exc)}), file=sys.stderr)
        return 2
    return 2


if __name__ == "__main__":
    sys.exit(main())
