#!/usr/bin/env python3
"""Person-level test metrics with bootstrap 95% CIs for one dataset version.

Usage: python scripts/eval_report.py v1|v2
Reads kaggle/out_{siglip,convnext}_<ver>/ and the matching clean manifest, writes clean/eval_<ver>.json.
Ensemble weights are chosen on the validation split only (grid over convex weights, by val log-loss).
"""
import json, os, sys
import numpy as np
import pandas as pd
from sklearn.metrics import accuracy_score, balanced_accuracy_score, roc_auc_score

VER = sys.argv[1] if len(sys.argv) > 1 else "v1"
W = "/workspace/gender_fb"
PEOPLE = os.path.join(W, "clean_v1" if VER == "v1" else "clean", "clean_people.csv")
SIG = os.path.join(W, "kaggle", f"out_siglip_{VER}")
CONV = os.path.join(W, "kaggle", f"out_convnext_{VER}")

def ci(y, p, n_boot=2000, seed=42):
    y = np.asarray(y); p = np.asarray(p, float); pred = (p >= 0.5).astype(int)
    rng = np.random.default_rng(seed); n = len(y); A, B, U = [], [], []
    for _ in range(n_boot):
        i = rng.integers(0, n, n)
        if len(np.unique(y[i])) < 2: continue
        A.append(accuracy_score(y[i], pred[i])); B.append(balanced_accuracy_score(y[i], pred[i])); U.append(roc_auc_score(y[i], p[i]))
    q = lambda v: [round(float(np.percentile(v, 2.5)), 5), round(float(np.percentile(v, 97.5)), 5)]
    return {"n": int(n), "accuracy": round(float(accuracy_score(y, pred)), 5), "accuracy_ci95": q(A),
            "balanced_accuracy": round(float(balanced_accuracy_score(y, pred)), 5), "balanced_accuracy_ci95": q(B),
            "roc_auc": round(float(roc_auc_score(y, p)), 5), "roc_auc_ci95": q(U),
            "errors": int((pred != y).sum()),
            "male_acc": round(float((pred[y == 1] == 1).mean()), 5), "female_acc": round(float((pred[y == 0] == 0).mean()), 5)}

def logit(p):
    p = np.clip(np.asarray(p, float), 1e-6, 1 - 1e-6); return np.log(p / (1 - p))

def nll(y, z):
    p = np.clip(1 / (1 + np.exp(-z)), 1e-9, 1 - 1e-9); return -float(np.mean(y * np.log(p) + (1 - y) * np.log(1 - p)))

people = pd.read_csv(PEOPLE)
test = people[people.split == "test"][["slug", "y", "if_prob_m"]]
sig_te = pd.read_csv(os.path.join(SIG, "test_person_preds.csv"))
te = test.merge(sig_te.drop(columns=["y", "if_prob_m"]), on="slug")
assert len(te) == len(test), (len(te), len(test))
models = {"insightface_genderage": te["if_prob_m"].to_numpy(),
          "frozen_siglip2_logreg": te["frozen_siglip2_prob"].to_numpy(),
          "finetuned_siglip2": te["siglip2_prob_cal"].to_numpy()}
arc = os.path.join(W, "clean_v1" if VER == "v1" else "clean", "baseline_test_preds.csv")
if os.path.exists(arc):
    b = pd.read_csv(arc)
    if "arcface_prob_m" in b:
        m = te[["slug"]].merge(b[["slug", "arcface_prob_m"]], on="slug", how="left")
        if m.arcface_prob_m.notna().all(): models["frozen_arcface_logreg"] = m.arcface_prob_m.to_numpy()
ens_info = {}
conv_path = os.path.join(CONV, "test_person_preds.csv")
if os.path.exists(conv_path):
    c = pd.read_csv(conv_path)
    te = te.merge(c[["slug", "convnextv2_logit", "convnextv2_prob_cal", "frozen_convnextv2_prob"]], on="slug")
    models["frozen_convnextv2_logreg"] = te["frozen_convnextv2_prob"].to_numpy()
    models["finetuned_convnextv2"] = te["convnextv2_prob_cal"].to_numpy()
    sv = pd.read_csv(os.path.join(SIG, "val_person_preds.csv")); cv = pd.read_csv(os.path.join(CONV, "val_person_preds.csv"))
    if "frozen_convnextv2_prob" not in cv: cv["frozen_convnextv2_prob"] = np.nan
    va = sv.merge(cv[["slug", "convnextv2_logit", "convnextv2_prob_cal", "frozen_convnextv2_prob"]], on="slug")
    yv = va["y"].to_numpy()
    cands = {
        "ensemble_siglip2_ft_convnextv2_ft_logit": (va["siglip2_logit"].to_numpy(float), va["convnextv2_logit"].to_numpy(float),
                                                    te["siglip2_logit"].to_numpy(float), te["convnextv2_logit"].to_numpy(float)),
        "ensemble_frozen_siglip2_plus_convnextv2_ft": (logit(va.get("frozen_siglip2_prob", pd.Series(np.nan, index=va.index))) if "frozen_siglip2_prob" in va else None,
                                                    logit(va["convnextv2_prob_cal"]),
                                                    logit(te["frozen_siglip2_prob"]), logit(te["convnextv2_prob_cal"])),
        "ensemble_frozen_siglip2_plus_frozen_convnextv2": (logit(va["frozen_siglip2_prob"]) if "frozen_siglip2_prob" in va else None,
                                                    logit(va["frozen_convnextv2_prob"]),
                                                    logit(te["frozen_siglip2_prob"]), logit(te["frozen_convnextv2_prob"])),
    }
    for name, (a_v, b_v, a_t, b_t) in cands.items():
        if a_v is None: continue
        best = min(((nll(yv, w * a_v + (1 - w) * b_v), w) for w in np.linspace(0, 1, 101)), key=lambda t: t[0])
        w = float(best[1])
        models[name] = 1 / (1 + np.exp(-(w * a_t + (1 - w) * b_t)))
        ens_info[name] = {"w_first": round(w, 2), "w_second": round(1 - w, 2), "val_nll": round(best[0], 5), "n_val": int(len(va))}
y = te["y"].to_numpy()
rep = {"version": VER, "n_test": int(len(te)), "n_people": int(len(people)), "ensembles": ens_info,
       "models": {k: ci(y, v) for k, v in models.items()}}
out = os.path.join(W, "clean", f"eval_{VER}.json")
json.dump(rep, open(out, "w"), indent=2)
te_out = te.copy()
for k, v in models.items(): te_out[k] = v
te_out.to_csv(os.path.join(W, "clean", f"test_all_preds_{VER}.csv"), index=False)
print(json.dumps(rep, indent=1))
