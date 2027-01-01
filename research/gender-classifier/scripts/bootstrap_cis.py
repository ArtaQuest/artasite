#!/usr/bin/env python3
"""Bootstrap 95% CIs for person-level binary gender metrics."""
import json
import os
import numpy as np
import pandas as pd
from sklearn.metrics import accuracy_score, balanced_accuracy_score, roc_auc_score

def bootstrap_ci(y, prob, n_boot=1000, seed=42):
    y = np.asarray(y)
    prob = np.asarray(prob, dtype=float)
    pred = (prob >= 0.5).astype(int)
    rng = np.random.default_rng(seed)
    n = len(y)
    accs, baccs, aucs = [], [], []
    for _ in range(n_boot):
        idx = rng.integers(0, n, n)
        yt, pt, pr = y[idx], pred[idx], prob[idx]
        if len(np.unique(yt)) < 2:
            continue
        accs.append(accuracy_score(yt, pt))
        baccs.append(balanced_accuracy_score(yt, pt))
        aucs.append(roc_auc_score(yt, pr))
    def ci(v):
        return [round(float(np.percentile(v, 2.5)), 5), round(float(np.percentile(v, 97.5)), 5)]
    return {
        "accuracy": round(float(accuracy_score(y, pred)), 5),
        "accuracy_ci95": ci(accs),
        "balanced_accuracy": round(float(balanced_accuracy_score(y, pred)), 5),
        "balanced_accuracy_ci95": ci(baccs),
        "roc_auc": round(float(roc_auc_score(y, prob)), 5),
        "roc_auc_ci95": ci(aucs),
        "n": int(n),
    }

def main():
    clean = "/workspace/gender_fb/clean"
    people = pd.read_csv(os.path.join(clean, "clean_people.csv"))
    test = people[people["split"] == "test"].copy()
    out = {}
    out["insightface_genderage"] = bootstrap_ci(test["y"], test["if_prob_m"])
    base_path = os.path.join(clean, "baseline_test_preds.csv")
    if os.path.exists(base_path):
        b = pd.read_csv(base_path)
        m = test.merge(b, on="slug", suffixes=("", "_b"))
        if "arcface_prob_m" in m.columns:
            out["frozen_arcface_logreg"] = bootstrap_ci(m["y"], m["arcface_prob_m"])
    kpred = os.path.join(clean, "test_person_preds.csv")
    if os.path.exists(kpred):
        k = pd.read_csv(kpred)
        m = test.merge(k, on="slug", suffixes=("", "_k"))
        if "convnextv2_prob_cal" in m.columns:
            out["finetuned_convnextv2_calibrated"] = bootstrap_ci(m["y"], m["convnextv2_prob_cal"])
        if "convnextv2_prob_raw" in m.columns:
            out["finetuned_convnextv2_raw"] = bootstrap_ci(m["y"], m["convnextv2_prob_raw"])
        if "frozen_convnextv2_prob" in m.columns:
            out["frozen_convnextv2_logreg"] = bootstrap_ci(m["y"], m["frozen_convnextv2_prob"])
    with open(os.path.join(clean, "bootstrap_cis.json"), "w") as f:
        json.dump(out, f, indent=2)
    print(json.dumps(out, indent=2))

if __name__ == "__main__":
    main()
