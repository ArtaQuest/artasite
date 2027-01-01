#!/usr/bin/env python3
"""Evaluate all v3 models + val-tuned ensembles with 2,000-resample bootstrap 95% CIs."""
import glob, json, os
import numpy as np
import pandas as pd
from sklearn.metrics import accuracy_score, balanced_accuracy_score, roc_auc_score, log_loss

WORK = "/workspace/gender_fb"
CLEAN = os.path.join(WORK, "clean")
OUT_GLOBS = [
    os.path.join(WORK, "kaggle", "out_v3_siglip2_bl", "preds"),
    os.path.join(WORK, "kaggle", "out_v3_siglip2_so400m", "preds"),
    os.path.join(WORK, "kaggle", "out_v3_other_families", "preds"),
]

def logit(p):
    p = np.clip(p, 1e-6, 1.0 - 1e-6)
    return np.log(p / (1.0 - p))

def sigmoid(z):
    return 1.0 / (1.0 + np.exp(-np.clip(z, -30, 30)))

def bootstrap_metrics(y, prob, n_boot=2000, seed=42):
    y = np.asarray(y, dtype=int)
    prob = np.asarray(prob, dtype=float)
    pred = (prob >= 0.5).astype(int)
    n = len(y)
    rng = np.random.default_rng(seed)
    accs, aucs = [], []
    for _ in range(n_boot):
        idx = rng.integers(0, n, size=n)
        yt, pt, pr = y[idx], pred[idx], prob[idx]
        if len(np.unique(yt)) < 2:
            continue
        accs.append(accuracy_score(yt, pt))
        aucs.append(roc_auc_score(yt, pr))
    def ci(v):
        return [round(float(np.percentile(v, 2.5)), 5), round(float(np.percentile(v, 97.5)), 5)]
    m_mask = y == 1
    f_mask = y == 0
    return {
        "n": int(n),
        "accuracy": round(float(accuracy_score(y, pred)), 5),
        "accuracy_ci95": ci(accs),
        "roc_auc": round(float(roc_auc_score(y, prob)), 5),
        "roc_auc_ci95": ci(aucs),
        "log_loss": round(float(log_loss(y, np.clip(prob, 1e-6, 1 - 1e-6))), 5),
        "errors": int(np.sum(pred != y)),
        "male_acc": round(float(accuracy_score(y[m_mask], pred[m_mask])), 5),
        "female_acc": round(float(accuracy_score(y[f_mask], pred[f_mask])), 5),
    }

def main():
    people = pd.read_csv(os.path.join(CLEAN, "clean_people.csv"))
    val_df = people[people["split"] == "val"].copy().reset_index(drop=True)
    test_df = people[people["split"] == "test"].copy().reset_index(drop=True)

    models_val = {}
    models_test = {}
    for pdir in OUT_GLOBS:
        if not os.path.isdir(pdir):
            continue
        for fp in sorted(glob.glob(os.path.join(pdir, "test_*.csv"))):
            mname = os.path.basename(fp)[len("test_"):-len(".csv")]
            vfp = os.path.join(pdir, f"val_{mname}.csv")
            if not os.path.exists(vfp):
                continue
            tdf = test_df[["slug", "y", "age_band", "region"]].merge(pd.read_csv(fp)[["slug", "prob"]], on="slug")
            vdf = val_df[["slug", "y"]].merge(pd.read_csv(vfp)[["slug", "prob"]], on="slug")
            if len(tdf) == len(test_df) and len(vdf) == len(val_df):
                models_test[mname] = tdf["prob"].to_numpy()
                models_val[mname] = vdf["prob"].to_numpy()

    y_val = val_df["y"].to_numpy()
    y_test = test_df["y"].to_numpy()

    report = {"n_people": int(len(people)), "n_val": int(len(val_df)), "n_test": int(len(test_df)), "models": {}, "ensembles": {}}

    # Baselines
    report["models"]["insightface_genderage"] = bootstrap_metrics(y_test, test_df["if_prob_m"].to_numpy())
    base_path = os.path.join(CLEAN, "baseline_test_preds.csv")
    if os.path.exists(base_path):
        bdf = test_df[["slug", "y"]].merge(pd.read_csv(base_path), on="slug")
        if "arcface_prob_m" in bdf.columns:
            report["models"]["frozen_arcface_logreg"] = bootstrap_metrics(bdf["y"].to_numpy(), bdf["arcface_prob_m"].to_numpy())

    # Frozen vision models
    val_nlls = {}
    for mname in sorted(models_test.keys()):
        val_nlls[mname] = float(log_loss(y_val, np.clip(models_val[mname], 1e-6, 1 - 1e-6)))
        mres = bootstrap_metrics(y_test, models_test[mname])
        mres["val_log_loss"] = round(val_nlls[mname], 5)
        mres["val_acc"] = round(float(accuracy_score(y_val, models_val[mname] >= 0.5)), 5)
        # Error slugs
        err_idx = np.where((models_test[mname] >= 0.5).astype(int) != y_test)[0]
        mres["error_slugs"] = [
            {"slug": str(test_df.iloc[i]["slug"]), "label": "M" if int(y_test[i]) == 1 else "F", "prob_m": round(float(models_test[mname][i]), 4)}
            for i in err_idx
        ]
        # Age band breakdown
        by_age = {}
        for ab, grp in test_df.groupby("age_band"):
            idx = grp.index.to_numpy()
            by_age[str(ab)] = {"n": int(len(idx)), "acc": round(float(accuracy_score(y_test[idx], models_test[mname][idx] >= 0.5)), 5)}
        mres["by_age_band"] = by_age
        report["models"][mname] = mres

    # Val-tuned pair ensembles among top-4 models by val log-loss
    ranked = sorted(val_nlls.keys(), key=lambda k: val_nlls[k])
    top4 = ranked[:4]
    for i in range(len(top4)):
        for j in range(i + 1, len(top4)):
            a, b = top4[i], top4[j]
            za_v, zb_v = logit(models_val[a]), logit(models_val[b])
            za_t, zb_t = logit(models_test[a]), logit(models_test[b])
            best_w, best_nll = 0.5, 1e9
            for w in np.linspace(0.0, 1.0, 101):
                p = sigmoid(w * za_v + (1.0 - w) * zb_v)
                nll = float(log_loss(y_val, np.clip(p, 1e-6, 1 - 1e-6)))
                if nll < best_nll:
                    best_nll, best_w = nll, float(w)
            p_test = sigmoid(best_w * za_t + (1.0 - best_w) * zb_t)
            eres = bootstrap_metrics(y_test, p_test)
            eres["weights"] = {a: round(best_w, 2), b: round(1.0 - best_w, 2)}
            eres["val_log_loss"] = round(best_nll, 5)
            report["ensembles"][f"{a} + {b}"] = eres

    # Val-tuned 3-way ensemble of top-3 models
    if len(ranked) >= 3:
        a, b, c = ranked[:3]
        za_v, zb_v, zc_v = logit(models_val[a]), logit(models_val[b]), logit(models_val[c])
        za_t, zb_t, zc_t = logit(models_test[a]), logit(models_test[b]), logit(models_test[c])
        best_ws, best_nll = (1/3, 1/3, 1/3), 1e9
        for wa in np.linspace(0.0, 1.0, 21):
            for wb in np.linspace(0.0, 1.0 - wa, int(round((1.0 - wa) * 20)) + 1):
                wc = max(0.0, 1.0 - wa - wb)
                p = sigmoid(wa * za_v + wb * zb_v + wc * zc_v)
                nll = float(log_loss(y_val, np.clip(p, 1e-6, 1 - 1e-6)))
                if nll < best_nll:
                    best_nll, best_ws = nll, (float(wa), float(wb), float(wc))
        p_test = sigmoid(best_ws[0] * za_t + best_ws[1] * zb_t + best_ws[2] * zc_t)
        eres = bootstrap_metrics(y_test, p_test)
        eres["weights"] = {a: round(best_ws[0], 2), b: round(best_ws[1], 2), c: round(best_ws[2], 2)}
        eres["val_log_loss"] = round(best_nll, 5)
        report["ensembles"][f"{a} + {b} + {c}"] = eres

    out_path = os.path.join(CLEAN, "eval_v3.json")
    with open(out_path, "w") as f:
        json.dump(report, f, indent=2)
    print(f"Saved {out_path}")
    for k, v in sorted(report["models"].items(), key=lambda kv: -kv[1]["accuracy"]):
        print(f"  MODEL {k:48s} acc={v['accuracy']*100:.2f}% {v['accuracy_ci95']} auc={v['roc_auc']:.4f} {v['roc_auc_ci95']} errs={v['errors']}")
    for k, v in sorted(report["ensembles"].items(), key=lambda kv: -kv[1]["accuracy"]):
        print(f"  ENS   {k:48s} acc={v['accuracy']*100:.2f}% {v['accuracy_ci95']} auc={v['roc_auc']:.4f} {v['roc_auc_ci95']} errs={v['errors']} w={v['weights']}")

if __name__ == "__main__":
    main()
