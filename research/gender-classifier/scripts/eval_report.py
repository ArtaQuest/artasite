#!/usr/bin/env python3
"""Person-level test metrics with bootstrap 95% CIs for one dataset version.

Usage: python scripts/eval_report.py v1|v2
Reads kaggle/out_{siglip,convnext,frozen}_<ver>/ and the matching clean manifest; writes clean/eval_<ver>.json.
Ensemble weights are convex weights on logits, chosen on the validation split only by validation log-loss.
kaggle/out_frozen_<ver>/ holds frozen-probe probabilities for val and test, recomputed by scripts/frozen_val_kaggle.py;
the recomputed frozen SigLIP2 test probabilities match the original run (max abs diff < 3e-4).
"""
import json, os, sys
import numpy as np
import pandas as pd
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, balanced_accuracy_score, roc_auc_score

VER = sys.argv[1] if len(sys.argv) > 1 else "v1"
W = "/workspace/gender_fb"
CDIR = os.path.join(W, "clean_v1" if VER == "v1" else "clean")
SIG = os.path.join(W, "kaggle", f"out_siglip_{VER}")
CONV = os.path.join(W, "kaggle", f"out_convnext_{VER}")
FRZ = os.path.join(W, "kaggle", f"out_frozen_{VER}")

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

def sig(z): return 1 / (1 + np.exp(-z))

def nll(y, z):
    p = np.clip(sig(z), 1e-9, 1 - 1e-9); return -float(np.mean(y * np.log(p) + (1 - y) * np.log(1 - p)))

def tune_pair(yv, a_v, b_v, a_t, b_t):
    best = min(((nll(yv, w * a_v + (1 - w) * b_v), w) for w in np.linspace(0, 1, 101)), key=lambda t: t[0])
    w = float(best[1])
    return sig(w * a_t + (1 - w) * b_t), {"w_first": round(w, 2), "w_second": round(1 - w, 2), "val_nll": round(best[0], 5)}

people = pd.read_csv(os.path.join(CDIR, "clean_people.csv"))
test = people[people.split == "test"][["slug", "y", "if_prob_m"]]
sig_te = pd.read_csv(os.path.join(SIG, "test_person_preds.csv"))
te = test.merge(sig_te.drop(columns=["y", "if_prob_m"]), on="slug")
assert len(te) == len(test), (len(te), len(test))
models = {"insightface_genderage": te["if_prob_m"].to_numpy(),
          "frozen_siglip2_logreg": te["frozen_siglip2_prob"].to_numpy(),
          "finetuned_siglip2": te["siglip2_prob_cal"].to_numpy()}

# ArcFace frozen + logistic regression (same recipe as scripts/eval_baselines.py)
npz_path = os.path.join(W, "clean", "arcface_person_embs.npz")
if os.path.exists(npz_path):
    z = np.load(npz_path, allow_pickle=True)
    emb = pd.DataFrame(z["embs"].astype(np.float32)); emb["slug"] = list(z["slugs"])
    pp = people.merge(emb, on="slug", how="left")
    if pp.iloc[:, len(people.columns)].notna().all():
        cols = list(range(z["embs"].shape[1]))
        tr, va_, ts = [(pp.split == s).to_numpy() for s in ["train", "val", "test"]]
        best = (-1, None)
        for C in [0.1, 0.3, 1.0, 3.0, 10.0]:
            clf = LogisticRegression(C=C, class_weight="balanced", max_iter=1000).fit(pp.loc[tr, cols], pp.loc[tr, "y"])
            auc = roc_auc_score(pp.loc[va_, "y"], clf.predict_proba(pp.loc[va_, cols])[:, 1])
            if auc > best[0]: best = (auc, clf)
        arc = dict(zip(pp.loc[ts, "slug"], best[1].predict_proba(pp.loc[ts, cols])[:, 1]))
        models["frozen_arcface_logreg"] = te.slug.map(arc).to_numpy()

ens_info = {}
conv_path = os.path.join(CONV, "test_person_preds.csv")
if os.path.exists(conv_path):
    c = pd.read_csv(conv_path)
    te = te.merge(c[["slug", "convnextv2_logit", "convnextv2_prob_cal", "frozen_convnextv2_prob"]], on="slug")
    models["frozen_convnextv2_logreg"] = te["frozen_convnextv2_prob"].to_numpy()
    models["finetuned_convnextv2"] = te["convnextv2_prob_cal"].to_numpy()
    sv = pd.read_csv(os.path.join(SIG, "val_person_preds.csv")); cv = pd.read_csv(os.path.join(CONV, "val_person_preds.csv"))
    va = sv.merge(cv[["slug", "convnextv2_logit", "convnextv2_prob_cal"]], on="slug")
    fv_path = os.path.join(FRZ, "val_frozen_siglip2.csv")
    if os.path.exists(fv_path):
        va = va.merge(pd.read_csv(fv_path)[["slug", "frozen_siglip2_prob"]], on="slug")
        ft = pd.read_csv(os.path.join(FRZ, "test_frozen_siglip2.csv"))[["slug", "frozen_siglip2_prob"]]
        chk = te[["slug", "frozen_siglip2_prob"]].merge(ft, on="slug", suffixes=("_orig", "_re"))
        ens_info["frozen_siglip2_reproduction_max_abs_diff"] = round(float(np.abs(chk.frozen_siglip2_prob_orig - chk.frozen_siglip2_prob_re).max()), 6)
    yv = va["y"].to_numpy()
    cands = {"ensemble_siglip2_ft_plus_convnextv2_ft": (va["siglip2_logit"].to_numpy(float), va["convnextv2_logit"].to_numpy(float),
                                                      te["siglip2_logit"].to_numpy(float), te["convnextv2_logit"].to_numpy(float))}
    if "frozen_siglip2_prob" in va:
        fs_v, fs_t = logit(va["frozen_siglip2_prob"]), logit(te["frozen_siglip2_prob"])
        cands["ensemble_frozen_siglip2_plus_convnextv2_ft"] = (fs_v, logit(va["convnextv2_prob_cal"]), fs_t, logit(te["convnextv2_prob_cal"]))
        cands["ensemble_frozen_siglip2_plus_siglip2_ft"] = (fs_v, va["siglip2_logit"].to_numpy(float), fs_t, te["siglip2_logit"].to_numpy(float))
    for name, args in cands.items():
        models[name], ens_info[name] = tune_pair(yv, *args)
    # 3-way convex blend, weights on a 0.05 grid, by validation log-loss
    if "frozen_siglip2_prob" in va:
        parts_v = [logit(va["frozen_siglip2_prob"]), va["siglip2_logit"].to_numpy(float), va["convnextv2_logit"].to_numpy(float)]
        parts_t = [logit(te["frozen_siglip2_prob"]), te["siglip2_logit"].to_numpy(float), te["convnextv2_logit"].to_numpy(float)]
        best = None
        grid = np.linspace(0, 1, 21)
        for w1 in grid:
            for w2 in grid:
                if w1 + w2 > 1 + 1e-9: continue
                w3 = 1 - w1 - w2
                l = nll(yv, w1 * parts_v[0] + w2 * parts_v[1] + w3 * parts_v[2])
                if best is None or l < best[0]: best = (l, w1, w2, w3)
        l, w1, w2, w3 = best
        models["ensemble_frozen_siglip2_siglip2_ft_convnextv2_ft"] = sig(w1 * parts_t[0] + w2 * parts_t[1] + w3 * parts_t[2])
        ens_info["ensemble_frozen_siglip2_siglip2_ft_convnextv2_ft"] = {"w_frozen_siglip2": round(float(w1), 2), "w_siglip2_ft": round(float(w2), 2),
                                                                       "w_convnextv2_ft": round(float(w3), 2), "val_nll": round(float(l), 5)}
    ens_info["n_val"] = int(len(va))

y = te["y"].to_numpy()
rep = {"version": VER, "n_test": int(len(te)), "n_people": int(len(people)), "ensembles": ens_info,
       "models": {k: ci(y, v) for k, v in models.items()}}
json.dump(rep, open(os.path.join(W, "clean", f"eval_{VER}.json"), "w"), indent=2)
te_out = te.copy()
for k, v in models.items(): te_out[k] = v
te_out.to_csv(os.path.join(W, "clean", f"test_all_preds_{VER}.csv"), index=False)
print(VER, "n_test", len(te), json.dumps(ens_info))
for k, m in rep["models"].items():
    print(f"{k:50s} acc={m['accuracy']*100:.2f} {m['accuracy_ci95']} auc={m['roc_auc']:.4f} {m['roc_auc_ci95']} err={m['errors']}")
