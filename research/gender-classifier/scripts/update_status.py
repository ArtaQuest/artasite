#!/usr/bin/env python3
"""Update /workspace/gender_fb/STATUS.md with live pipeline counts, PIDs, rates, and ETAs."""
import json
import os
import subprocess
from datetime import datetime, timezone, timedelta

WORK_DIR = "/workspace/gender_fb"
CRAWL_DIR = os.path.join(WORK_DIR, "crawl")
CLEAN_DIR = os.path.join(WORK_DIR, "clean")
CROPS_DIR = os.path.join(WORK_DIR, "crops")
STATUS_MD = os.path.join(WORK_DIR, "STATUS.md")
MODEL_SUMMARY_MD = os.path.join(CLEAN_DIR, "model_results_summary.md")
IST_TZ = timezone(timedelta(hours=3))

def count_lines(path: str) -> int:
    if not os.path.exists(path):
        return 0
    n = 0
    with open(path, "rb") as f:
        for _ in f:
            n += 1
    return n

def read_pid(path: str):
    if not os.path.exists(path):
        return None
    try:
        pid = int(open(path).read().strip() or "0")
        if pid > 0:
            os.kill(pid, 0)
            return pid
    except Exception:
        return None
    return None

def main():
    now = datetime.now(IST_TZ).isoformat(timespec="seconds")
    total_world_names = max(0, count_lines(os.path.join(WORK_DIR, "namelists", "world_names.csv")) - 1)
    names_done = count_lines(os.path.join(CRAWL_DIR, "name_pages_done.jsonl"))
    discovered = count_lines(os.path.join(CRAWL_DIR, "discovered_profiles.jsonl"))
    profiles_ok = count_lines(os.path.join(CRAWL_DIR, "profiles.jsonl"))
    profiles_err = count_lines(os.path.join(CRAWL_DIR, "profiles_errors.jsonl"))
    photos_man = count_lines(os.path.join(CRAWL_DIR, "photos_manifest.jsonl"))

    photos_ok = 0
    photo_people = set()
    man_path = os.path.join(CRAWL_DIR, "photos_manifest.jsonl")
    if os.path.exists(man_path):
        with open(man_path, "r", encoding="utf-8") as f:
            for line in f:
                if not line.strip():
                    continue
                try:
                    d = json.loads(line)
                    if d.get("ok"):
                        photos_ok += 1
                        photo_people.add(d["slug"])
                except Exception:
                    pass

    crops_cnt = len(os.listdir(CROPS_DIR)) if os.path.exists(CROPS_DIR) else 0

    disc_complete = None
    disc_marker = os.path.join(CRAWL_DIR, "discover_complete.json")
    if os.path.exists(disc_marker):
        try:
            disc_complete = json.load(open(disc_marker))
        except Exception:
            disc_complete = {"reason": "complete"}

    block_count = count_lines(os.path.join(CRAWL_DIR, "block_events.jsonl"))

    last_500_new = None
    done_path = os.path.join(CRAWL_DIR, "name_pages_done.jsonl")
    if os.path.exists(done_path) and names_done > 0:
        try:
            out = subprocess.check_output(["tail", "-n", "500", done_path], text=True)
            vals = []
            for line in out.splitlines():
                if line.strip():
                    o = json.loads(line)
                    vals.append(int(o.get("n_new", o.get("n_people", 0))))
            if vals:
                last_500_new = sum(vals) * 100.0 / len(vals)
        except Exception:
            pass

    pids = {
        "supervisor": read_pid(os.path.join(CRAWL_DIR, "supervisor.pid")),
        "discover": read_pid(os.path.join(CRAWL_DIR, "discover.lock")),
        "profiles": read_pid(os.path.join(CRAWL_DIR, "profiles.lock")),
        "photos": read_pid(os.path.join(CRAWL_DIR, "photos.lock")),
        "insightface": read_pid(os.path.join(CLEAN_DIR, "insightface.lock")),
        "lc_driver": read_pid(os.path.join(CLEAN_DIR, "lc_driver.pid")),
    }

    rem_profiles = max(0, discovered - (profiles_ok + profiles_err))
    est_photos_per_prof = 1.25
    rem_photos_est = max(0, int(discovered * est_photos_per_prof) - photos_ok)
    eta_profiles_hr = rem_profiles / 8640.0
    eta_photos_hr = rem_photos_est / 8640.0

    disc_note = ""
    if disc_complete:
        disc_note = f" (COMPLETE: {disc_complete.get('reason')})"
    elif last_500_new is not None:
        disc_note = f" (rolling yield: {last_500_new:.1f} new profiles / 100 names)"

    lines = [
        "# FamousBirthdays Binary Gender Classifier — Status",
        "",
        f"Updated: {now} (Europe/Istanbul, UTC+3)",
        "",
        "## Live Crawl & Face Detection Pipeline",
        f"- **World names checked:** {names_done:,} / {total_world_names:,}{disc_note}",
        f"- **Unique profiles discovered:** {discovered:,}",
        f"- **Profiles scraped:** {profiles_ok:,} ok, {profiles_err:,} errors ({rem_profiles:,} remaining of currently discovered)",
        f"- **Photos downloaded:** {photos_ok:,} ok across {len(photo_people):,} unique people ({photos_man:,} manifest rows)",
        f"- **Face crops on disk (InsightFace):** {crops_cnt:,}",
        f"- **Block/403/429 events logged:** {block_count}",
        f"- **Rough ETA (for currently discovered {discovered:,} profiles at ~2.4 req/s):** ~{eta_profiles_hr:.1f}h profiles + ~{eta_photos_hr:.1f}h photos (excluding remaining name discovery)",
        "",
        "## Active Pipeline PIDs",
        "- " + ", ".join(f"{k}={v if v else 'idle'}" for k, v in pids.items()),
        "- Logs: /workspace/gender_fb/crawl/supervisor.log, /workspace/gender_fb/clean/insightface_watch.log",
        "",
    ]

    plateau_path = os.path.join(CLEAN_DIR, "plateau_status.json")
    if os.path.exists(plateau_path):
        try:
            ps = json.load(open(plateau_path))
            lines.append("## Learning-Curve & Plateau Status")
            lines.append(f"- Last completed batch: {ps.get('last_batch')} (n_train={ps.get('last_n_train')}, frozen_test={ps.get('n_test')})")
            for h, info in ps.get("heads", {}).items():
                tag = "PLATEAU reached" if info.get("plateaued") else "active"
                lines.append(f"- Head {h}: {tag} | best={info.get('best_acc', 0)*100:.2f}% [{info.get('best_ci_lo', 0)*100:.2f}, {info.get('best_ci_hi', 0)*100:.2f}] ({info.get('best_model')})")
            lines.append("")
        except Exception:
            pass

    if os.path.exists(MODEL_SUMMARY_MD):
        lines.append(open(MODEL_SUMMARY_MD, "r", encoding="utf-8").read().strip())
        lines.append("")
    else:
        lines.extend([
            "## Model Results",
            "- PR: https://github.com/ArtaQuest/artasite/pull/659 (branch gender-classifier)",
            "- v2 best: frozen SigLIP2 LogReg 99.54% [99.09, 99.89], AUC 0.9978 [0.9935, 1.0000] on n=878 test people (3,118 people total).",
            "",
        ])

    tmp = STATUS_MD + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write("\n".join(lines))
    os.replace(tmp, STATUS_MD)

if __name__ == "__main__":
    main()
