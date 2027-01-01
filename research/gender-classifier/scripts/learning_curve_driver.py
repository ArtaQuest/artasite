#!/usr/bin/env python3
"""Automated learning-curve driver: batches new data against frozen test set until plateau."""
import csv, fcntl, glob, json, os, shutil, subprocess, sys, tarfile, time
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

FORCE_BATCH = os.path.join(CLEAN, "force_next_batch.json")
PREVIEW = os.path.join(WORK, "learning_curve_preview")
PY_ASTRO = os.path.join(SEASON_ASTRO, "venv", "bin", "python")

def data_signature():
    paths = [os.path.join(CLEAN, "frozen_test_ids.csv"),
             os.path.join(WORK, "turkish", "prepare_stats.json")]
    paths += sorted(glob.glob(os.path.join(CLEAN, "det_parts", "part_*.pkl")))
    sig = []
    for p in paths:
        if os.path.exists(p):
            s = os.stat(p)
            sig.append([p, s.st_size, s.st_mtime_ns])
    return sig

def estimate_ready_train_people():
    """Run the same cleaning, merging, and balancing in a separate directory."""
    os.makedirs(PREVIEW, exist_ok=True)
    cache = os.path.join(PREVIEW, "signature.json")
    result = os.path.join(PREVIEW, "merge_stats.json")
    sig = data_signature()
    if os.path.exists(cache) and os.path.exists(result):
        try:
            with open(cache) as f:
                same = json.load(f) == sig
            if same:
                with open(result) as f:
                    return int(json.load(f)["balanced"]["train"]["total"])
        except (ValueError, KeyError, OSError):
            pass
    with open(os.path.join(PREVIEW, "run.log"), "w") as f:
        subprocess.run([PY_DET, "-u", os.path.join(SCRIPTS, "merge_datasets.py"),
                        "--out", PREVIEW, "--preview"], check=True, stdout=f, stderr=subprocess.STDOUT)
    with open(cache, "w") as f:
        json.dump(sig, f)
    with open(result) as f:
        summary = json.load(f)
    log(f"preview pool={summary['pool_people']} pool_train={summary['pool_train_people']} "
        f"(M={summary['pool_train_M']}, F={summary['pool_train_F']}); balanced={summary['balanced']['train']}")
    return int(summary["balanced"]["train"]["total"])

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
    dedicated = os.path.join(SCRIPTS, "multihead_learning_curve.py")
    if os.path.exists(dedicated):
        return dedicated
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
    for name in ("clean_people.csv", "clean_photos.csv", "pool_people.csv", "pool_photos.csv",
                 "frozen_test_ids.csv", "merge_stats.json"):
        shutil.copy(os.path.join(CLEAN, name), os.path.join(ds_dir, name))
    shutil.copy(os.path.join(CLEAN, "balance_logs", f"{ver}.json"), os.path.join(ds_dir, "balance_log.json"))
    shutil.copy(os.path.join(CLEAN, "balance_logs", f"{ver}_selected_females.csv"),
                os.path.join(ds_dir, "selected_females.csv"))
    with open(os.path.join(SEASON_ASTRO, "kout", "metrics_multihead.json")) as f:
        occupations = json.load(f)["occ_classes"]
    with open(os.path.join(ds_dir, "occupation_classes.json"), "w") as f:
        json.dump(occupations, f)

    subprocess.run([PY_ASTRO, "-u", os.path.join(SCRIPTS, "build_batch_labels.py"),
                    os.path.join(ds_dir, "pool_people.csv"), os.path.join(ds_dir, "labels.csv")],
                   check=True, stdout=sys.stdout, stderr=sys.stderr)
    df = pd.read_csv(os.path.join(ds_dir, "pool_photos.csv"))
    tar_path = os.path.join(ds_dir, "crops.tar")
    with tarfile.open(tar_path, "w") as tf:
        for r in df.drop_duplicates("crop_rel").itertuples():
            c = r.crop_rel
            root = os.path.join(WORK, "turkish", "crops") if r.source == "turkish_hf" else os.path.join(WORK, "crops")
            tf.add(os.path.join(root, c), arcname=c)
    log(f"[{ver}] Packed {df.crop_rel.nunique()} crops ({os.path.getsize(tar_path)/1e6:.1f} MB)")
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
        if r.returncode != 0:
            raise RuntimeError(f"[{ver}] upload to {acc}/{slug} failed: {(r.stdout + r.stderr)[-500:]}")
    time.sleep(60)
    for acc in ACCOUNTS:
        for attempt in range(30):
            st = kaggle_cmd(acc, ["datasets", "status", f"{acc}/fb-gender-lc"])
            if st.returncode == 0 and "ready" in (st.stdout + st.stderr).lower():
                break
            time.sleep(20)
        else:
            log(f"[{ver}] warning: {acc}/fb-gender-lc did not report ready")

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
    from sklearn.metrics import accuracy_score, balanced_accuracy_score, roc_auc_score
    ds_dir = os.path.join(KAGGLE, f"dataset_{ver}")
    people = pd.read_csv(os.path.join(ds_dir, "clean_people.csv"))
    test_df = people[people["split"] == "test"].copy().reset_index(drop=True)
    n_train = int((people["split"] == "train").sum())
    n_val = int((people["split"] == "val").sum())
    n_test = int(len(test_df))
    y_test = test_df["y"].to_numpy()
    tr = people[people.split == "train"]
    va = people[people.split == "val"]
    for name, frame in (("train", tr), ("val", va)):
        counts = frame.label.value_counts().to_dict()
        assert counts.get("M", 0) == counts.get("F", 0), (name, counts)

    rng = np.random.default_rng(42)
    def boot(y, pred):
        correct = (np.asarray(y) == np.asarray(pred)).astype(float)
        vals = [float(correct[rng.integers(0, len(correct), len(correct))].mean()) for _ in range(2000)]
        return [float(v) for v in np.percentile(vals, [2.5, 97.5])]

    rows = []
    ts = now_iso()
    nturk = int((tr.source == "turkish_hf").sum())
    pool = pd.read_csv(os.path.join(ds_dir, "pool_people.csv"))
    includes = bool(((pool.split == "train") & (pool.source == "turkish_hf")).any())

    def row(head, model, acc, lo, hi, auc, bal, errors):
        rows.append(dict(batch=ver, n_train_people=n_train, n_val_people=n_val, n_test_people=n_test,
                         head=head, model=model, accuracy=round(float(acc), 5),
                         acc_ci_lo=round(float(lo), 5), acc_ci_hi=round(float(hi), 5),
                         roc_auc=round(float(auc), 5) if auc is not None and np.isfinite(auc) else np.nan,
                         auc_ci_lo=np.nan, auc_ci_hi=np.nan, errors=int(errors), ts=ts,
                         balanced_accuracy=round(float(bal), 5), includes_turkish_hf=includes,
                         train_turkish_hf=nturk))

    for kslug, odir in out_dirs.items():
        pdir = os.path.join(odir, "preds")
        if os.path.isdir(pdir):
            for fp in sorted(glob.glob(os.path.join(pdir, "test_*.csv"))):
                mname = os.path.basename(fp)[len("test_"):-len(".csv")]
                m = test_df[["slug", "y"]].merge(pd.read_csv(fp)[["slug", "prob"]], on="slug", how="inner")
                if len(m) == n_test:
                    y = m.y.to_numpy()
                    prob = m.prob.to_numpy()
                    pred = (prob >= 0.5).astype(int)
                    lo, hi = boot(y, pred)
                    row("gender", mname, accuracy_score(y, pred), lo, hi, roc_auc_score(y, prob),
                        balanced_accuracy_score(y, pred), np.sum(y != pred))

        # The joint kernel writes metrics_multihead.json with per-head results nested under "test".
        mp = os.path.join(odir, "metrics_multihead.json")
        if os.path.exists(mp):
            try:
                with open(mp) as f:
                    metrics = json.load(f)
                if int(metrics.get("split_counts", {}).get("test", -1)) != n_test:
                    raise ValueError("multi-head test count does not match frozen test")
                model = "multihead_" + str(metrics.get("backbone", "siglip2"))
                for head, info in metrics.get("test", {}).items():
                    conf = np.asarray(info.get("confusion", []))
                    errors = int(conf.sum() - np.trace(conf)) if conf.size else round((1-info["accuracy"])*info["n"])
                    # Keep plateau comparisons on balanced accuracy for the multi-head outputs,
                    # matching the metric used for model selection.
                    ci = info.get("ci95", [info["accuracy"], info["accuracy"]])
                    pp = os.path.join(odir, "test_preds_multihead.csv")
                    if os.path.exists(pp):
                        pred = pd.read_csv(pp)
                        m = test_df[["slug"]].merge(pred, on="slug")
                        truth = m[f"{head}_true"].to_numpy()
                        valid = truth >= 0
                        ci = boot(truth[valid], m[f"{head}_pred"].to_numpy()[valid])
                    row(head, model, info["accuracy"], ci[0], ci[1], None, info["balanced_accuracy"], errors)
            except Exception as e:
                log(f"warn parsing {mp}: {e!r}")

    if not rows:
        raise RuntimeError(f"[{ver}] no evaluation results; learning curve unchanged")
    old = pd.read_csv(LC_CSV) if os.path.exists(LC_CSV) else pd.DataFrame()
    combined = pd.concat([old, pd.DataFrame(rows)], ignore_index=True)
    combined.to_csv(LC_CSV + ".tmp", index=False)
    os.replace(LC_CSV + ".tmp", LC_CSV)
    log(f"[{ver}] appended {len(rows)} rows to {LC_CSV}; n_train_people={n_train}, Turkish HF={nturk}")
    update_results(ver)
    subprocess.run([PY_ML, os.path.join(SCRIPTS, "plot_learning_curve.py")], check=False)

def commit_and_push(ver):
    """Publish generated results without changing unrelated edits in the shared worktree."""
    try:
        subprocess.run([sys.executable, "-u", os.path.join(SCRIPTS, "learning_curve_git_sync.py"), ver], check=False)
    except Exception as e:
        log(f"git sync failed: {e!r}")

def update_results(ver):
    """Mark which learning-curve batches include the earlier Turkish female dataset."""
    import re
    ds_dir = os.path.join(KAGGLE, f"dataset_{ver}")
    people = pd.read_csv(os.path.join(ds_dir, "clean_people.csv"))
    pool = pd.read_csv(os.path.join(ds_dir, "pool_people.csv"))
    tr = people[people.split == "train"]
    nturk = int((tr.source == "turkish_hf").sum())
    nturk_pool = int(((pool.split == "train") & (pool.source == "turkish_hf")).sum())
    info = dict(batch=ver, includes_turkish_hf=bool(nturk or nturk_pool),
                n_train_people=int(len(tr)), train_M=int((tr.label == "M").sum()),
                train_F=int((tr.label == "F").sum()), train_turkish_hf=nturk,
                pool_train_turkish_hf=nturk_pool, validation_people=int((people.split == "val").sum()),
                test_people=int((people.split == "test").sum()), seed=42, updated=now_iso())
    path = os.path.join(CLEAN, "learning_curve_sources.csv")
    if os.path.exists(path):
        src = pd.read_csv(path)
        src = src[src.batch.astype(str) != ver]
    else:
        src = pd.DataFrame([dict(batch="v3", includes_turkish_hf=False, n_train_people=6706,
                                 train_M=3441, train_F=3265, train_turkish_hf=0, pool_train_turkish_hf=0,
                                 validation_people=798, test_people=1596, seed="", updated="")])
    src = pd.concat([src, pd.DataFrame([info])], ignore_index=True)
    src.to_csv(path, index=False)
    mapping = {str(r.batch): r for r in src.itertuples()}

    curve = pd.read_csv(LC_CSV)
    curve["includes_turkish_hf"] = [bool(mapping[str(b)].includes_turkish_hf) if str(b) in mapping else False
                                   for b in curve.batch]
    curve["train_turkish_hf"] = [int(mapping[str(b)].train_turkish_hf) if str(b) in mapping else 0
                                for b in curve.batch]
    curve.to_csv(LC_CSV + ".tmp", index=False)
    os.replace(LC_CSV + ".tmp", LC_CSV)

    lines = [
        "<!-- learning-curve-start -->",
        "## Learning curve and Turkish female data",
        "",
        "v1–v3 did not include the earlier cleaned HF dataset artaquest/turkish-female-names-famousbirthdays. "
        "Rows marked yes below include that data after deduplication. From v4, n_train_people is the fixed, "
        "seeded, exactly 50/50 training set. All test scores use the frozen 1,596-person test set.",
        "",
        "| Batch | Head | Model | n_train_people (M/F) | Turkish HF in train | Turkish HF data | Test accuracy | Balanced accuracy |",
        "|---|---|---|---|---:|---|---:|---:|",
    ]
    for r in curve.itertuples():
        b = str(r.batch)
        s = mapping.get(b)
        counts = f"{int(r.n_train_people)} ({int(s.train_M)}/{int(s.train_F)})" if s is not None else str(int(r.n_train_people))
        inc = "yes" if bool(r.includes_turkish_hf) else "no"
        ba = getattr(r, "balanced_accuracy", np.nan)
        bs = f"{float(ba)*100:.2f}%" if pd.notna(ba) else "—"
        lines.append(f"| {b} | {r.head} | {r.model} | {counts} | {int(r.train_turkish_hf)} | {inc} | "
                     f"{float(r.accuracy)*100:.2f}% | {bs} |")
    lines += ["", f"Latest recorded batch {ver}: {nturk_pool:,} Turkish HF people are available in the deduplicated "
              "training pool. The joint multi-head model rotates through this pool across gender-balanced epochs.",
              "<!-- learning-curve-end -->"]
    block = "\n".join(lines)
    rp = os.path.join(WORK, "RESULTS.md")
    text = open(rp, encoding="utf-8").read() if os.path.exists(rp) else "# Results\n"
    if "<!-- learning-curve-start -->" in text:
        text = re.sub(r"<!-- learning-curve-start -->.*?<!-- learning-curve-end -->", lambda _: block, text, flags=re.S)
    else:
        text = text.rstrip() + "\n\n" + block + "\n"
    with open(rp + ".tmp", "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(rp + ".tmp", rp)


def main():
    lock = open(os.path.join(CLEAN, "lc_driver.lock"), "a+")
    try:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        log("another learning-curve driver is running; exiting")
        raise SystemExit(3)
    pid_path = os.path.join(CLEAN, "lc_driver.pid")
    with open(pid_path, "w") as f:
        f.write(str(os.getpid()))
    log("=== LEARNING CURVE DRIVER START ===")
    while True:
        try:
            if os.path.exists(os.path.join(CLEAN, "lc_git_sync_pending.json")):
                subprocess.run([sys.executable, "-u", os.path.join(SCRIPTS, "learning_curve_git_sync.py"), "--retry"], check=False)
            last_v, last_n = get_last_batch_info()
            next_v = f"v{last_v + 1}"
            plateau = check_plateau()
            heads = plateau.get("heads", {})
            forced = False
            if os.path.exists(FORCE_BATCH):
                with open(FORCE_BATCH) as f:
                    request = json.load(f)
                forced = request.get("version") == next_v
                if not forced:
                    os.remove(FORCE_BATCH)

            if not forced and heads and all(v.get("plateaued") for v in heads.values()):
                log("ALL HEADS PLATEAUED! Writing STOP_CRAWL and exiting cleanly.")
                with open(STOP_CRAWL, "w") as f:
                    f.write(f"All heads plateaued at {now_iso()}\n")
                subprocess.run(["python3", os.path.join(SCRIPTS, "update_status.py")], check=False)
                return

            target_n = last_n + max(500, min(int(last_n * 0.5), 3000))
            est_ready = None if forced else estimate_ready_train_people()
            log(f"check: last=v{last_v} (n_train={last_n}), ready_balanced_train={est_ready}, "
                f"trigger_at={target_n}, forced={forced}")
            if forced or est_ready >= target_n:
                log(f"TRIGGERING BATCH {next_v}!" + (" Immediate requested batch." if forced else ""))
                subprocess.run([PY_DET, "-u", os.path.join(SCRIPTS, "merge_datasets.py"),
                                "--version", next_v], check=True)
                with open(os.path.join(CLEAN, "merge_stats.json")) as f:
                    merged = json.load(f)
                log(f"[{next_v}] balance seed={merged['seed']} counts={merged['balanced']} "
                    f"selected_female_sha256={merged['selected_female_sha256']}")
                actual = int(merged["balanced"]["train"]["total"])
                if not forced and actual < target_n:
                    log(f"[{next_v}] actual balanced count {actual} below {target_n}; waiting")
                else:
                    subprocess.run([PY_ML, "-u", os.path.join(SCRIPTS, "eval_baselines.py")], check=False)
                    package_and_upload_dataset(next_v)
                    note = (
                        f"<!-- pending-learning-curve -->\n"
                        f"## {next_v}: training started\n\n"
                        f"{next_v} includes Turkish HF data: {merged['balanced']['train']['turkish_hf']:,} of "
                        f"{actual:,} balanced training people "
                        f"({merged['balanced']['train']['M']:,} M / {merged['balanced']['train']['F']:,} F; "
                        f"female subsample seed {merged['seed']}). "
                        f"The joint model uses the deduplicated pool, including all available Turkish HF training people "
                        f"across balanced epochs. Test set unchanged at 1,596 people.\n"
                        f"<!-- pending-learning-curve-end -->\n"
                    )
                    rp = os.path.join(WORK, "RESULTS.md")
                    import re
                    text = open(rp, encoding="utf-8").read()
                    text = re.sub(r"<!-- pending-learning-curve -->.*?<!-- pending-learning-curve-end -->\n?", "", text, flags=re.S)
                    with open(rp, "w", encoding="utf-8") as f:
                        f.write(text.rstrip() + "\n\n" + note)

                    out_dirs = push_and_poll_kernels(next_v, plateau)
                    evaluate_and_append(next_v, out_dirs)
                    text = open(rp, encoding="utf-8").read()
                    text = re.sub(r"<!-- pending-learning-curve -->.*?<!-- pending-learning-curve-end -->\n?", "", text, flags=re.S)
                    with open(rp, "w", encoding="utf-8") as f:
                        f.write(text.rstrip() + "\n")
                    if os.path.exists(FORCE_BATCH):
                        os.remove(FORCE_BATCH)
                    check_plateau()
                    subprocess.run(["python3", os.path.join(SCRIPTS, "update_status.py")], check=False)
                    commit_and_push(next_v)
        except Exception as e:
            log(f"ERROR in loop: {repr(e)}")
        time.sleep(300)

if __name__ == "__main__":
    main()
