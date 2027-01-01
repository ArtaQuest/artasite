#!/usr/bin/env python3
"""Automated learning-curve driver: batches new data against frozen test set until plateau."""
import csv, glob, json, os, shutil, subprocess, sys, tarfile, time
from datetime import datetime, timezone, timedelta
import numpy as np
import pandas as pd

WORK = "/workspace/gender_fb"
CLEAN = os.path.join(WORK, "clean")
CRAWL = os.path.join(WORK, "crawl")
KAGGLE = os.path.join(WORK, "kaggle")
SCRIPTS = os.path.join(WORK, "scripts")
SEASON_ASTRO = os.path.join(WORK, "season_astro")
REPO = os.path.join(WORK, "artasite-gender")
LC_CSV = os.path.join(CLEAN, "learning_curve.csv")
LC_PNG = os.path.join(CLEAN, "learning_curve.png")
PLATEAU_JSON = os.path.join(CLEAN, "plateau_status.json")
STOP_CRAWL = os.path.join(CRAWL, "STOP_CRAWL")
PY_DET = "/workspace/cp_work/clean/venv_det/bin/python"
PY_ML = "/workspace/cp_work/venv/bin/python"
KAGGLE_BIN = "/home/box/.local/bin/kaggle"
IST_TZ = timezone(timedelta(hours=3))

ACCOUNTS = ["ashranet", "arash0ash", "artafather"]

def now_iso():
    return datetime.now(IST_TZ).isoformat(timespec="seconds")

def log(msg):
    print(f"[lc_driver {now_iso()}] {msg}", flush=True)

def ensure_kcfg(acc):
    cfg = f"/tmp/kcfg_{acc}"
    os.makedirs(cfg, exist_ok=True)
    dst = os.path.join(cfg, "kaggle.json")
    if not os.path.exists(dst):
        shutil.copy(f"/home/box/.kaggle/kaggle.{acc}.json", dst)
        os.chmod(dst, 0o600)
    return cfg

def kaggle_cmd(acc, args, check=False):
    env = os.environ.copy()
    env["KAGGLE_CONFIG_DIR"] = ensure_kcfg(acc)
    return subprocess.run([KAGGLE_BIN] + args, env=env, capture_output=True, text=True, check=check)

def account_is_busy(acc, known_kernels):
    """Respect Kaggle per-account GPU concurrency (including kernels from other workers)."""
    # Check known kernels + latest 5 kernels on the account
    refs = set(known_kernels.get(acc, []))
    r = kaggle_cmd(acc, ["kernels", "list", "--mine", "--page-size", "6", "--csv"])
    if r.returncode == 0:
        for line in r.stdout.splitlines()[1:]:
            ref = line.split(",")[0].strip()
            if ref:
                refs.add(ref)
    for ref in refs:
        st = kaggle_cmd(acc, ["kernels", "status", ref])
        out = (st.stdout + st.stderr).upper()
        if "RUNNING" in out or "QUEUED" in out:
            log(f"account {acc} busy with {ref}")
            return True
    return False

def wait_for_account(acc, known_kernels, max_wait_s=3600):
    t0 = time.time()
    while account_is_busy(acc, known_kernels):
        if time.time() - t0 > max_wait_s:
            return False
        time.sleep(60)
    return True

def estimate_ready_train_people():
    """Count clean photo-ready unique people not in frozen_test_ids.csv without full rebuild."""
    ft = set()
    ft_path = os.path.join(CLEAN, "frozen_test_ids.csv")
    if os.path.exists(ft_path):
        ft = set(pd.read_csv(ft_path)["slug"].astype(str).tolist())
    crops_dir = os.path.join(WORK, "crops")
    if not os.path.isdir(crops_dir):
        return 0
    slugs = set()
    for fn in os.listdir(crops_dir):
        if fn.endswith(".jpg") and "_" in fn:
            sl = fn.rsplit("_", 1)[0]
            if sl not in ft:
                slugs.add(sl)
    # Rough factor ~0.85 for text/photo cleaning + val split
    return int(len(slugs) * 0.85)

def get_last_batch_info():
    if not os.path.exists(LC_CSV):
        return 3, 6706
    df = pd.read_csv(LC_CSV)
    if df.empty:
        return 3, 6706
    batches = df["batch"].astype(str).tolist()
    nums = [int(b.lstrip("v")) for b in batches if b.startswith("v") and b[1:].isdigit()]
    last_v = max(nums) if nums else 3
    last_n = int(df[df["batch"] == f"v{last_v}"]["n_train_people"].max())
    return last_v, last_n

def check_plateau():
    """Evaluate plateau rule per head: <0.2pp gain OR inside previous 95% CI on 2 consecutive batches."""
    if not os.path.exists(LC_CSV):
        return {}
    df = pd.read_csv(LC_CSV)
    if df.empty:
        return {}
    status = {"last_batch": str(df.iloc[-1]["batch"]), "last_n_train": int(df.iloc[-1]["n_train_people"]), "n_test": int(df.iloc[-1]["n_test_people"]), "heads": {}}
    for head, hdf in df.groupby("head"):
        # Best model per batch
        per_b = []
        for b, bdf in hdf.groupby("batch"):
            bnum = int(str(b).lstrip("v")) if str(b).startswith("v") and str(b)[1:].isdigit() else 0
            best = bdf.sort_values("accuracy", ascending=False).iloc[0]
            per_b.append((bnum, str(b), float(best["accuracy"]), float(best["acc_ci_lo"]), float(best["acc_ci_hi"]), str(best["model"])))
        per_b.sort(key=lambda x: x[0])
        consec_flat = 0
        for i in range(1, len(per_b)):
            prev_acc, prev_hi = per_b[i-1][2], per_b[i-1][4]
            cur_acc = per_b[i][2]
            if (cur_acc - prev_acc) < 0.002 or cur_acc <= prev_hi:
                consec_flat += 1
            else:
                consec_flat = 0
        latest = per_b[-1]
        plateaued = consec_flat >= 2
        status["heads"][str(head)] = {
            "batches": len(per_b),
            "consec_flat": consec_flat,
            "plateaued": plateaued,
            "best_acc": latest[2],
            "best_ci_lo": latest[3],
            "best_ci_hi": latest[4],
            "best_model": latest[5],
        }
        if plateaued:
            log(f"PLATEAU reached for head={head}: best={latest[2]*100:.2f}% [{latest[3]*100:.2f}, {latest[4]*100:.2f}] ({latest[5]})")
    with open(PLATEAU_JSON, "w") as f:
        json.dump(status, f, indent=2)
    return status

def find_multihead_script():
    """Look for a joint multi-head kernel script under /workspace/gender_fb/season_astro/ without editing it."""
    if not os.path.isdir(SEASON_ASTRO):
        return None
    patterns = [
        os.path.join(SEASON_ASTRO, "*multihead*kaggle*.py"),
        os.path.join(SEASON_ASTRO, "*joint*kaggle*.py"),
        os.path.join(SEASON_ASTRO, "kaggle*", "train.py"),
        os.path.join(SEASON_ASTRO, "kernel*", "*.py"),
    ]
    for pat in patterns:
        hits = sorted(glob.glob(pat))
        if hits:
            return hits[0]
    return None

def package_and_upload_dataset(ver):
    ds_dir = os.path.join(KAGGLE, f"dataset_{ver}")
    os.makedirs(ds_dir, exist_ok=True)
    shutil.copy(os.path.join(CLEAN, "clean_people.csv"), os.path.join(ds_dir, "clean_people.csv"))
    shutil.copy(os.path.join(CLEAN, "clean_photos.csv"), os.path.join(ds_dir, "clean_photos.csv"))
    df = pd.read_csv(os.path.join(ds_dir, "clean_photos.csv"))
    crops = sorted(set(df["crop_rel"].tolist()))
    tar_path = os.path.join(ds_dir, "crops.tar")
    with tarfile.open(tar_path, "w") as tf:
        for c in crops:
            tf.add(os.path.join(WORK, "crops", c), arcname=c)
    log(f"[{ver}] Packed {len(crops)} crops ({os.path.getsize(tar_path)/1e6:.1f} MB)")
    for acc in ACCOUNTS:
        slug = "fb-gender-lc"
        meta = {"title": "FamousBirthdays Gender Learning Curve", "id": f"{acc}/{slug}", "licenses": [{"name": "CC0-1.0"}]}
        with open(os.path.join(ds_dir, "dataset-metadata.json"), "w") as f:
            json.dump(meta, f, indent=2)
        st = kaggle_cmd(acc, ["datasets", "status", f"{acc}/{slug}"])
        if st.returncode == 0:
            r = kaggle_cmd(acc, ["datasets", "version", "-p", ds_dir, "-m", f"Batch {ver}", "--dir-mode", "zip"])
        else:
            r = kaggle_cmd(acc, ["datasets", "create", "-p", ds_dir, "--dir-mode", "zip"])
        log(f"[{ver}] upload {acc}/{slug} rc={r.returncode}")
    time.sleep(25)

def push_and_poll_kernels(ver, plateau_status):
    gender_done = plateau_status.get("heads", {}).get("gender", {}).get("plateaued", False)
    pushed = []
    known = {a: [] for a in ACCOUNTS}

    def push_one(acc, kslug, title, src_py):
        if not wait_for_account(acc, known):
            log(f"[{ver}] skipping {acc}/{kslug}: account stayed busy")
            return None
        kdir = os.path.join(KAGGLE, f"kernel_lc_{kslug}")
        os.makedirs(kdir, exist_ok=True)
        shutil.copy(src_py, os.path.join(kdir, "train.py"))
        meta = {
            "id": f"{acc}/{kslug}", "title": title, "code_file": "train.py", "language": "python",
            "kernel_type": "script", "is_private": "true", "enable_gpu": "true", "enable_tpu": "false",
            "enable_internet": "true", "dataset_sources": [f"{acc}/fb-gender-lc"],
            "competition_sources": [], "kernel_sources": [], "model_sources": [],
        }
        with open(os.path.join(kdir, "kernel-metadata.json"), "w") as f:
            json.dump(meta, f, indent=2)
        r = kaggle_cmd(acc, ["kernels", "push", "-p", kdir])
        log(f"[{ver}] push {acc}/{kslug} rc={r.returncode}")
        if r.returncode == 0:
            known[acc].append(f"{acc}/{kslug}")
            return (acc, f"{acc}/{kslug}", kslug)
        return None

    if not gender_done:
        p1 = push_one("ashranet", "fb-gender-lc-siglip2", "FB Gender LC SigLIP2", os.path.join(KAGGLE, "kernel_v3_siglip2_bl", "train.py"))
        if p1: pushed.append(p1)
        p2 = push_one("arash0ash", "fb-gender-lc-so400m", "FB Gender LC SO400M", os.path.join(KAGGLE, "kernel_v3_siglip2_so400m", "train.py"))
        if p2: pushed.append(p2)

    mh_script = find_multihead_script()
    if mh_script:
        log(f"[{ver}] Found multi-head script: {mh_script}")
        p3 = push_one("artafather", "fb-gender-lc-multihead", "FB Gender LC Multihead", mh_script)
        if p3: pushed.append(p3)
    elif not gender_done and os.path.exists(os.path.join(SCRIPTS, "train_gender_kaggle.py")):
        p3 = push_one("artafather", "fb-gender-lc-convnext-ft", "FB Gender LC ConvNeXt FT", os.path.join(SCRIPTS, "train_gender_kaggle.py"))
        if p3: pushed.append(p3)

    # Poll until all pushed kernels finish
    out_dirs = {}
    pending = list(pushed)
    while pending:
        still = []
        for acc, ref, kslug in pending:
            st = kaggle_cmd(acc, ["kernels", "status", ref])
            out = (st.stdout + st.stderr).upper()
            if "COMPLETE" in out:
                odir = os.path.join(KAGGLE, f"out_{ver}_{kslug}")
                os.makedirs(odir, exist_ok=True)
                kaggle_cmd(acc, ["kernels", "output", ref, "-p", odir])
                out_dirs[kslug] = odir
                log(f"[{ver}] COMPLETE {ref} -> {odir}")
            elif "ERROR" in out or "CANCEL" in out:
                log(f"[{ver}] FAILED {ref}: {out.strip()[:120]}")
            else:
                still.append((acc, ref, kslug))
        pending = still
        if pending:
            time.sleep(45)
    return out_dirs

def evaluate_and_append(ver, out_dirs):
    people = pd.read_csv(os.path.join(CLEAN, "clean_people.csv"))
    test_df = people[people["split"] == "test"].copy().reset_index(drop=True)
    n_train = int((people["split"] == "train").sum())
    n_val = int((people["split"] == "val").sum())
    n_test = int(len(test_df))
    y_test = test_df["y"].to_numpy()

    from sklearn.metrics import accuracy_score, roc_auc_score
    def boot(y, p):
        rng = np.random.default_rng(42)
        pred = (p >= 0.5).astype(int)
        accs, aucs = [], []
        n = len(y)
        for _ in range(2000):
            idx = rng.integers(0, n, size=n)
            yt = y[idx]
            if len(np.unique(yt)) < 2: continue
            accs.append(accuracy_score(yt, pred[idx]))
            aucs.append(roc_auc_score(yt, p[idx]))
        return (
            float(accuracy_score(y, pred)), float(np.percentile(accs, 2.5)), float(np.percentile(accs, 97.5)),
            float(roc_auc_score(y, p)), float(np.percentile(aucs, 2.5)), float(np.percentile(aucs, 97.5)),
            int(np.sum(pred != y)),
        )

    rows = []
    ts = now_iso()
    # Frozen probe predictions
    for kslug, odir in out_dirs.items():
        pdir = os.path.join(odir, "preds")
        if os.path.isdir(pdir):
            for fp in sorted(glob.glob(os.path.join(pdir, "test_*.csv"))):
                mname = os.path.basename(fp)[len("test_"):-len(".csv")]
                m = test_df[["slug", "y"]].merge(pd.read_csv(fp)[["slug", "prob"]], on="slug")
                if len(m) == n_test:
                    acc, alo, ahi, auc, ulo, uhi, errs = boot(m["y"].to_numpy(), m["prob"].to_numpy())
                    rows.append([ver, n_train, n_val, n_test, "gender", mname, round(acc,5), round(alo,5), round(ahi,5), round(auc,5), round(ulo,5), round(uhi,5), errs, ts])
        # Multi-head metrics json if produced by season_astro kernel
        for mf in ("multihead_metrics.json", "metrics.json", "head_metrics.json"):
            mp = os.path.join(odir, mf)
            if os.path.exists(mp):
                try:
                    md = json.load(open(mp))
                    for head, info in md.items():
                        if isinstance(info, dict) and "accuracy" in info:
                            rows.append([ver, n_train, n_val, n_test, head, info.get("model", kslug), round(float(info["accuracy"]),5), round(float(info.get("acc_ci_lo", info["accuracy"])),5), round(float(info.get("acc_ci_hi", info["accuracy"])),5), round(float(info.get("roc_auc", 0.0)),5), round(float(info.get("auc_ci_lo", 0.0)),5), round(float(info.get("auc_ci_hi", 0.0)),5), int(info.get("errors", 0)), ts])
                except Exception as e:
                    log(f"warn parsing {mp}: {e}")

    header = ["batch","n_train_people","n_val_people","n_test_people","head","model","accuracy","acc_ci_lo","acc_ci_hi","roc_auc","auc_ci_lo","auc_ci_hi","errors","ts"]
    write_hdr = not os.path.exists(LC_CSV)
    with open(LC_CSV, "a", newline="") as f:
        w = csv.writer(f)
        if write_hdr: w.writerow(header)
        w.writerows(rows)
    log(f"[{ver}] appended {len(rows)} rows to {LC_CSV}")
    subprocess.run([PY_ML, os.path.join(SCRIPTS, "plot_learning_curve.py")], check=False)

def commit_and_push(ver):
    if not os.path.isdir(REPO):
        return
    dst_dir = os.path.join(REPO, "research", "gender-classifier", "results")
    os.makedirs(dst_dir, exist_ok=True)
    if os.path.exists(LC_CSV): shutil.copy(LC_CSV, os.path.join(dst_dir, "learning_curve.csv"))
    if os.path.exists(LC_PNG): shutil.copy(LC_PNG, os.path.join(dst_dir, "learning_curve.png"))
    if os.path.exists(os.path.join(WORK, "STATUS.md")): shutil.copy(os.path.join(WORK, "STATUS.md"), os.path.join(REPO, "research", "gender-classifier", "STATUS.md"))
    cmds = [
        ["git", "-C", REPO, "pull", "--rebase", "origin", "gender-classifier"],
        ["git", "-C", REPO, "add", "research/gender-classifier/results/learning_curve.csv", "research/gender-classifier/results/learning_curve.png", "research/gender-classifier/STATUS.md"],
        ["git", "-C", REPO, "commit", "-m", f"gender-classifier: learning curve batch {ver}"],
        ["git", "-C", REPO, "push", "origin", "gender-classifier"],
    ]
    for c in cmds:
        r = subprocess.run(c, capture_output=True, text=True)
        if r.returncode != 0:
            log(f"git cmd {c[3]} rc={r.returncode}: {r.stderr.strip()[:160]}")

def main():
    pid_path = os.path.join(CLEAN, "lc_driver.pid")
    with open(pid_path, "w") as f:
        f.write(str(os.getpid()))
    log("=== LEARNING CURVE DRIVER START ===")
    while True:
        try:
            last_v, last_n = get_last_batch_info()
            plateau = check_plateau()
            heads = plateau.get("heads", {})
            if heads and all(v.get("plateaued") for v in heads.values()):
                log("ALL HEADS PLATEAUED! Writing STOP_CRAWL and exiting cleanly.")
                with open(STOP_CRAWL, "w") as f:
                    f.write(f"All heads plateaued at {now_iso()}\n")
                subprocess.run(["python3", os.path.join(SCRIPTS, "update_status.py")], check=False)
                return

            est_ready = estimate_ready_train_people()
            growth_needed = min(int(last_n * 0.5), 3000)
            target_n = last_n + max(500, growth_needed)
            log(f"check: last=v{last_v} (n_train={last_n}), est_ready={est_ready}, trigger_at={target_n}")
            if est_ready >= target_n:
                next_v = f"v{last_v + 1}"
                log(f"TRIGGERING BATCH {next_v}!")
                subprocess.run([PY_DET, "-u", os.path.join(SCRIPTS, "clean_gender_dataset.py")], check=True)
                subprocess.run([PY_ML, "-u", os.path.join(SCRIPTS, "eval_baselines.py")], check=False)
                package_and_upload_dataset(next_v)
                out_dirs = push_and_poll_kernels(next_v, plateau)
                evaluate_and_append(next_v, out_dirs)
                check_plateau()
                subprocess.run(["python3", os.path.join(SCRIPTS, "update_status.py")], check=False)
                commit_and_push(next_v)
        except Exception as e:
            log(f"ERROR in loop: {repr(e)}")
        time.sleep(600)

if __name__ == "__main__":
    main()
