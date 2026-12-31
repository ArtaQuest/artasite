#!/usr/bin/env python3
"""Evaluate local baselines (InsightFace genderage & Frozen ArcFace LogReg) on the held-out test set."""
import json
import os
import numpy as np
import pandas as pd
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, balanced_accuracy_score, roc_auc_score, brier_score_loss, log_loss

CLEAN_DIR = "/workspace/gender_fb/clean"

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
            acc = y_true[mask].mean()
            conf = y_prob[mask].mean()
            ece += (mask.sum() / n) * abs(acc - conf)
    return float(ece)

def eval_preds(df_test, probs):
    y = df_test["y"].to_numpy()
    p = np.clip(np.asarray(probs, dtype=np.float64), 1e-6, 1 - 1e-6)
    pred = (p >= 0.5).astype(int)
    out = {
        "n_test": int(len(y)),
        "accuracy": round(float(accuracy_score(y, pred)), 5),
        "balanced_accuracy": round(float(balanced_accuracy_score(y, pred)), 5),
        "roc_auc": round(float(roc_auc_score(y, p)), 5),
        "brier": round(float(brier_score_loss(y, p)), 5),
        "log_loss": round(float(log_loss(y, p)), 5),
        "ece_10bin": round(compute_ece(y, p, 10), 5),
        "male_acc": round(float((pred[y == 1] == 1).mean()), 5),
        "female_acc": round(float((pred[y == 0] == 0).mean()), 5),
        "by_age_band": {},
        "by_region": {},
    }
    for ab, g in df_test.groupby("age_band"):
        idx = g.index.to_numpy()
        loc = df_test.index.get_indexer(idx)
        yt, pt, pr = y[loc], p[loc], pred[loc]
        out["by_age_band"][ab] = {
            "n": int(len(yt)),
            "accuracy": round(float(accuracy_score(yt, pr)), 5),
            "balanced_accuracy": round(float(balanced_accuracy_score(yt, pr)), 5) if len(np.unique(yt)) == 2 else None,
        }
    for reg, g in df_test.groupby("region"):
        if len(g) < 10:
            continue
        idx = g.index.to_numpy()
        loc = df_test.index.get_indexer(idx)
        yt, pt, pr = y[loc], p[loc], pred[loc]
        out["by_region"][reg] = {
            "n": int(len(yt)),
            "accuracy": round(float(accuracy_score(yt, pr)), 5),
            "balanced_accuracy": round(float(balanced_accuracy_score(yt, pr)), 5) if len(np.unique(yt)) == 2 else None,
        }
    return out

def main():
    df = pd.read_csv(os.path.join(CLEAN_DIR, "clean_people.csv"))
    npz = np.load(os.path.join(CLEAN_DIR, "arcface_person_embs.npz"), allow_pickle=True)
    embs = npz["embs"].astype(np.float32)
    assert list(npz["slugs"]) == list(df["slug"]), "Slug alignment mismatch!"

    tr = df["split"].to_numpy() == "train"
    va = df["split"].to_numpy() == "val"
    te = df["split"].to_numpy() == "test"

    df_test = df[te].reset_index(drop=True)
    y_tr, y_va, y_te = df.loc[tr, "y"].to_numpy(), df.loc[va, "y"].to_numpy(), df_test["y"].to_numpy()

    # 1. InsightFace built-in genderage model on test set
    if_eval = eval_preds(df_test, df_test["if_prob_m"].to_numpy())

    # 2. Frozen ArcFace 512d Logistic Regression (tune C on val)
    best_c, best_auc, best_clf = None, -1.0, None
    for C in [0.1, 0.3, 1.0, 3.0, 10.0]:
        clf = LogisticRegression(C=C, class_weight="balanced", max_iter=1000)
        clf.fit(embs[tr], y_tr)
        p_va = clf.predict_proba(embs[va])[:, 1]
        auc = roc_auc_score(y_va, p_va)
        if auc > best_auc:
            best_auc, best_c, best_clf = auc, C, clf
    p_te = best_clf.predict_proba(embs[te])[:, 1]
    arc_eval = eval_preds(df_test, p_te)
    arc_eval["best_C"] = best_c
    arc_eval["val_roc_auc"] = round(float(best_auc), 5)

    res = {
        "insightface_genderage": if_eval,
        "frozen_arcface_logreg": arc_eval,
    }
    with open(os.path.join(CLEAN_DIR, "baselines_eval.json"), "w") as f:
        json.dump(res, f, indent=2)
    print(json.dumps(res, indent=2))

if __name__ == "__main__":
    main()
