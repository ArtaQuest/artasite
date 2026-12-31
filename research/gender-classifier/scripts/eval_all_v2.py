#!/usr/bin/env python3
"""Evaluate all models + val-tuned ensemble on the held-out test set with 2,000-resample bootstrap 95% CIs."""
import json
import os
import sys
import numpy as np
import pandas as pd
from scipy.optimize import minimize
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, balanced_accuracy_score, roc_auc_score, brier_score_loss, log_loss, confusion_matrix

VER = sys.argv[1] if len(sys.argv) > 1 else "v2"
WORK = "/workspace/gender_fb"
CLEAN_DIR = os.path.join(WORK, "clean")
OUT_CONV = os.path.join(WORK, "kaggle", f"out_convnext_{VER}")
OUT_SIG = os.path.join(WORK, "kaggle", f"out_siglip_{VER}")

def compute_ece(y_true, y_prob, n_bins=10):
    y_true = np.asarray(y_true, dtype=np.float64)
    y_prob = np.asarray(y_prob, dtype=np.float64)
    bins = np.linspace(0.0, 1.0, n_bins + 1)
    ece = 0.0
    n = len(y_true)
    for i in range(n_bins):
        lo, hi = bins[i], bins[i + 1]
        mask = (y_prob >= lo) & (y_prob <= hi if i == n_bins - 1 else y_prob < hi)
        if mask.sum() > 0:
            ece += (mask.sum() / n) * abs(y_true[mask].mean() - y_prob[mask].mean())
    return float(ece)

def bootstrap_metrics(y, probs, n_boot=2000, seed=42):
    rng = np.random.default_rng(seed)
    y = np.asarray(y, dtype=np.int64)
    p = np.clip(np.asarray(probs, dtype=np.float64), 1e-6, 1 - 1e-6)
    pred = (p >= 0.5).astype(int)
    n = len(y)
    accs, baccs, aucs, maccs, faccs = [], [], [], [], []
    for _ in range(n_boot):
        idx = rng.integers(0, n, size=n)
        yb, pb, prb = y[idx], p[idx], pred[idx]
        if len(np.unique(yb)) < 2:
            continue
        accs.append(accuracy_score(yb, prb))
        baccs.append(balanced_accuracy_score(yb, prb))
        aucs.append(roc_auc_score(yb, pb))
        maccs.append((prb[yb == 1] == 1).mean())
        faccs.append((prb[yb == 0] == 0).mean())
    ci = lambda arr: [round(float(np.percentile(arr, 2.5)), 5), round(float(np.percentile(arr, 97.5)), 5)]
    return {
        "n_test": int(n),
        "accuracy": round(float(accuracy_score(y, pred)), 5),
        "accuracy_ci95": ci(accs),
        "balanced_accuracy": round(float(balanced_accuracy_score(y, pred)), 5),
        "balanced_accuracy_ci95": ci(baccs),
        "roc_auc": round(float(roc_auc_score(y, p)), 5),
        "roc_auc_ci95": ci(aucs),
        "male_acc": round(float((pred[y == 1] == 1).mean()), 5),
        "male_acc_ci95": ci(maccs),
        "female_acc": round(float((pred[y == 0] == 0).mean()), 5),
        "female_acc_ci95": ci(faccs),
        "brier": round(float(brier_score_loss(y, p)), 5),
        "log_loss": round(float(log_loss(y, p)), 5),
        "ece_10bin": round(compute_ece(y, p, 10), 5),
        "confusion_matrix": confusion_matrix(y, pred).tolist(),
    }

def main():
    df_people = pd.read_csv(os.path.join(CLEAN_DIR, "clean_people.csv"))
    npz = np.load(os.path.join(CLEAN_DIR, "arcface_person_embs.npz"), allow_pickle=True)
    embs = npz["embs"].astype(np.float32)
    assert list(npz["slugs"]) == list(df_people["slug"])

    tr = df_people["split"].to_numpy() == "train"
    va = df_people["split"].to_numpy() == "val"
    te = df_people["split"].to_numpy() == "test"

    # Re-run ArcFace LogReg to get test probabilities aligned with df_te
    best_c, best_auc, best_clf = None, -1.0, None
    for C in [0.1, 0.3, 1.0, 3.0, 10.0]:
        clf = LogisticRegression(C=C, class_weight="balanced", max_iter=1000)
        clf.fit(embs[tr], df_people.loc[tr, "y"].to_numpy())
        auc = roc_auc_score(df_people.loc[va, "y"].to_numpy(), clf.predict_proba(embs[va])[:, 1])
        if auc > best_auc:
            best_auc, best_c, best_clf = auc, C, clf
    arc_te_prob = best_clf.predict_proba(embs[te])[:, 1]
    arc_by_slug = dict(zip(df_people.loc[te, "slug"].tolist(), arc_te_prob.tolist()))

    df_conv_te = pd.read_csv(os.path.join(OUT_CONV, "test_person_preds.csv"))
    df_sig_te = pd.read_csv(os.path.join(OUT_SIG, "test_person_preds.csv"))
    df_conv_va = pd.read_csv(os.path.join(OUT_CONV, "val_person_preds.csv"))
    df_sig_va = pd.read_csv(os.path.join(OUT_SIG, "val_person_preds.csv"))

    # Merge on slug
    df_te = df_conv_te.merge(
        df_sig_te[["slug", "siglip2_logit", "siglip2_prob_raw", "siglip2_prob_cal", "frozen_siglip2_prob"]],
        on="slug",
        how="inner",
    )
    df_va = df_conv_va.merge(
        df_sig_va[["slug", "siglip2_logit", "siglip2_prob_cal"]],
        on="slug",
        how="inner",
    )
    assert len(df_te) == int(te.sum()), f"Mismatch test len {len(df_te)} vs {int(te.sum())}"

    df_te["arcface_prob"] = df_te["slug"].map(arc_by_slug)
    y_te = df_te["y"].to_numpy()
    y_va = df_va["y"].to_numpy()

    # Tune ensemble weight w in [0, 1] on val NLL: logit_ens = w * sig_logit + (1-w) * conv_logit, with temp T
    lc_va = df_va["convnextv2_logit"].to_numpy(dtype=np.float64)
    ls_va = df_va["siglip2_logit"].to_numpy(dtype=np.float64)
    def ens_nll(params):
        w, temp = params
        z = (w * ls_va + (1.0 - w) * lc_va) / temp
        p = 1.0 / (1.0 + np.exp(-z))
        p = np.clip(p, 1e-6, 1 - 1e-6)
        return -float(np.mean(y_va * np.log(p) + (1 - y_va) * np.log(1 - p)))

    opt = minimize(ens_nll, x0=[0.5, 1.0], bounds=[(0.0, 1.0), (0.2, 5.0)], method="L-BFGS-B")
    w_opt, t_opt = float(opt.x[0]), float(opt.x[1])
    ens_te_logit = w_opt * df_te["siglip2_logit"].to_numpy() + (1.0 - w_opt) * df_te["convnextv2_logit"].to_numpy()
    ens_te_prob = 1.0 / (1.0 + np.exp(-ens_te_logit / t_opt))
    df_te["ensemble_ft_prob"] = ens_te_prob

    # Also simple 50/50 probability blend of Fine-tuned ConvNeXt-V2 + Frozen SigLIP2 LogReg (for diagnostic reference)
    df_te["blend_conv_frozensig_prob"] = 0.5 * df_te["convnextv2_prob_cal"] + 0.5 * df_te["frozen_siglip2_prob"]

    models = {
        "insightface_genderage": df_te["if_prob_m"].to_numpy(),
        "frozen_arcface_logreg": df_te["arcface_prob"].to_numpy(),
        "frozen_convnextv2_logreg": df_te["frozen_convnextv2_prob"].to_numpy(),
        "finetuned_convnextv2_cal": df_te["convnextv2_prob_cal"].to_numpy(),
        "frozen_siglip2_logreg": df_te["frozen_siglip2_prob"].to_numpy(),
        "finetuned_siglip2_cal": df_te["siglip2_prob_cal"].to_numpy(),
        "ensemble_convnextv2_siglip2_ft": ens_te_prob,
        "ensemble_convnextv2_ft_plus_frozen_siglip2": df_te["blend_conv_frozensig_prob"].to_numpy(),
    }

    report = {
        "version": VER,
        "n_test": int(len(df_te)),
        "ensemble_val_tuned_params": {"w_siglip2": round(w_opt, 4), "w_convnextv2": round(1.0 - w_opt, 4), "temperature": round(t_opt, 4)},
        "models": {},
    }
    for name, probs in models.items():
        m = bootstrap_metrics(y_te, probs, n_boot=2000, seed=42)
        # Add age_band and region breakdown
        pred = (probs >= 0.5).astype(int)
        m["by_age_band"] = {}
        for ab, g in df_te.groupby("age_band"):
            loc = df_te.index.get_indexer(g.index)
            yt, pr = y_te[loc], pred[loc]
            m["by_age_band"][ab] = {"n": int(len(yt)), "accuracy": round(float(accuracy_score(yt, pr)), 5)}
        m["by_region"] = {}
        for reg, g in df_te.groupby("region"):
            if len(g) < 10:
                continue
            loc = df_te.index.get_indexer(g.index)
            yt, pr = y_te[loc], pred[loc]
            m["by_region"][reg] = {"n": int(len(yt)), "accuracy": round(float(accuracy_score(yt, pr)), 5)}
        report["models"][name] = m

    # List test errors of the best model (ensemble_convnextv2_siglip2_ft and frozen_siglip2_logreg)
    best_name = max(report["models"].keys(), key=lambda k: (report["models"][k]["accuracy"], report["models"][k]["roc_auc"]))
    best_probs = models[best_name]
    err_mask = ((best_probs >= 0.5).astype(int) != y_te)
    errs = df_te.loc[err_mask, ["slug", "full_name", "label", "age", "age_band", "region", "if_prob_m", "convnextv2_prob_cal", "siglip2_prob_cal", "frozen_siglip2_prob", "ensemble_ft_prob"]].to_dict(orient="records")
    report["best_model"] = best_name
    report["best_model_errors"] = errs

    out_json = os.path.join(CLEAN_DIR, f"final_eval_{VER}.json")
    with open(out_json, "w") as f:
        json.dump(report, f, indent=2)
    df_te.to_csv(os.path.join(CLEAN_DIR, f"test_all_preds_{VER}.csv"), index=False)

    print(f"=== FINAL EVALUATION ({VER}, n_test={len(df_te)}) ===")
    for name, m in report["models"].items():
        print(f"{name:42s} | acc={m['accuracy']*100:5.2f}% [{m['accuracy_ci95'][0]*100:5.2f}, {m['accuracy_ci95'][1]*100:5.2f}] | auc={m['roc_auc']:.5f} [{m['roc_auc_ci95'][0]:.5f}, {m['roc_auc_ci95'][1]:.5f}] | M={m['male_acc']*100:5.2f}% F={m['female_acc']*100:5.2f}% | ece={m['ece_10bin']:.4f}")
    print(f"Best model: {best_name} ({len(errs)} errors)")
    for e in errs:
        print("  ERR:", e["slug"], "label=", e["label"], "age=", e["age"], "conv=", round(e["convnextv2_prob_cal"],3), "sig_ft=", round(e["siglip2_prob_cal"],3), "sig_frz=", round(e["frozen_siglip2_prob"],3), "if=", round(e["if_prob_m"],3))

if __name__ == "__main__":
    main()
