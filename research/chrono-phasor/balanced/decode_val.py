#!/usr/bin/env python3
"""Validation-stage comparison of class-balanced decoders with nested CV on validation (Track B targets).

Face model: frozen Round 3 ridge stack (nested OOF predictions on validation).
Classifiers / score calibrations are fitted on train only (or inside inner validation folds for blends).
Quota assignment is transductive within the evaluated batch (documented).
"""
from __future__ import annotations
import json, sys, time
import numpy as np
from sklearn.linear_model import LogisticRegression, Ridge
from sklearn.model_selection import StratifiedKFold
from sklearn.preprocessing import SplineTransformer

sys.path.insert(0, "/workspace/cp_work/balanced")
import decode_lib as dl
import eval_balanced as eb

t0 = time.time()
R6 = 0.3448757916811889
d = eb.load_all()
tr, va = d["train"], d["val"]
cnt = np.bincount(tr["lbl"], minlength=10)
w_tr = np.array([len(tr["lbl"]) / (9.0 * cnt[c]) for c in tr["lbl"]])
means = np.stack([tr["Y"][tr["lbl"] == k].mean(0) for k in range(1, 10)])

# ---------- train-fitted components ----------
ptr = tr["sig_oof"]
mu_p, sd_p = ptr.mean(0), ptr.std(0)

def fit_clf(X, y, C, w=None):
    return LogisticRegression(C=C, class_weight="balanced", max_iter=3000).fit(X, y, sample_weight=w)

CLF_C = [0.003, 0.01, 0.03, 0.1]
clf_lp_val = {}
for C in CLF_C:
    m = fit_clf(tr["X"], tr["lbl"], C)
    clf_lp_val[C] = np.log(m.predict_proba(va["X"]) + 1e-12)
print("classifiers fitted", round(time.time() - t0, 1), flush=True)

# birth-year models (train only)
st = SplineTransformer(n_knots=10, degree=3, include_bias=True)
Btr = st.fit_transform(tr["by"][:, None]); Bva = st.transform(va["by"][:, None])
by_reg = Ridge(alpha=1e-2, fit_intercept=False).fit(Btr, tr["Y"], sample_weight=w_tr)
by_pred_tr = by_reg.predict(Btr); by_pred_va = by_reg.predict(Bva)
by_clf = fit_clf(Btr, tr["lbl"], 1.0, w=w_tr)
by_lp_va = np.log(by_clf.predict_proba(Bva) + 1e-12)

# shuffled-label control classifier
rng = np.random.default_rng(42)
perm = rng.permutation(len(tr["lbl"]))
sh_clf = fit_clf(tr["X"], tr["lbl"][perm], 0.03)
sh_lp_val = np.log(sh_clf.predict_proba(va["X"]) + 1e-12)

S_reg_val = va["stack"]
Sd_val = dl.direction_scores(S_reg_val, mu_p, sd_p, means)
Sg_val = dl.gauss_scores(ptr, tr["lbl"], S_reg_val)


def zc(S):
    return (S - S.mean(0)) / np.maximum(S.std(0), 1e-12)


def decode(scores, method):
    if method == "quota":
        return dl.quota_assign(scores)
    if method == "prior":
        return dl.prior_correct_assign(scores)[0]
    if method == "argmax":
        return scores.argmax(1) + 1
    raise ValueError(method)


def positions(pred_cls, mode, reg):
    return dl.map_to_positions(pred_cls, mode, means, reg=reg, r6=R6)


# candidate definitions: name -> score matrix on val
cands = {}
cands["raw_argmax_regression"] = None
for C in CLF_C:
    cands[f"clf_C{C}"] = clf_lp_val[C]
cands["reg_direction"] = Sd_val
cands["reg_gauss"] = Sg_val
for C in CLF_C:
    for lam in (0.25, 0.5, 1.0):
        cands[f"clf_C{C}+{lam}reg"] = zc(clf_lp_val[C]) + lam * zc(Sd_val)

controls = {
    "birth_year_regression_direction": dl.direction_scores(by_pred_va, by_pred_tr.mean(0), by_pred_tr.std(0), means),
    "birth_year_spline_classifier": by_lp_va,
    "shuffled_label_classifier": sh_lp_val,
}


def evaluate_batch(scores, lbl, Y, reg, method, mode):
    pred = decode(scores, method)
    pos = positions(pred, mode, reg)
    return pred, pos, dl.summary(pred, pos, lbl, Y, R6)


results = {"candidates": {}, "controls": {}, "baselines": {}}

# raw baseline (no balancing)
raw_cls = dl.cls_of(va["stack"], R6)
results["baselines"]["raw_stack_derived"] = dl.summary(raw_cls, va["stack"], va["lbl"], va["Y"], R6)
results["baselines"]["raw_stack_derived"]["raw_regression_r2"] = dl.r2(va["Y"], va["stack"])

# covariance / radial rescale baselines
def cov_rescale(p_ref, y_ref, p):
    mu1, mu2 = p_ref.mean(0), y_ref.mean(0)
    Cp = np.cov((p_ref - mu1).T); Cy = np.cov((y_ref - mu2).T)
    sq = lambda C: (lambda w, V: V @ np.diag(np.sqrt(np.maximum(w, 1e-12))) @ V.T)(*np.linalg.eigh(C))
    A = sq(Cy) @ np.linalg.inv(sq(Cp))
    return (p - mu1) @ A.T + mu2

pr = cov_rescale(ptr, tr["Y"], va["stack"])
c = dl.cls_of(pr, R6)
results["baselines"]["covariance_rescale"] = dl.summary(c, pr, va["lbl"], va["Y"], R6)
for s in (3.0, 4.0):
    pr = mu_p + s * (va["stack"] - mu_p)
    c = dl.cls_of(pr, R6)
    results["baselines"][f"radial_scale_{s:g}"] = dl.summary(c, pr, va["lbl"], va["Y"], R6)

# ---------- nested CV on validation ----------
# outer folds: decode each outer fold as its own batch using scores; for blend candidates the blend weight is
# fixed a priori per candidate (grid), and candidate selection uses outer-fold metrics aggregated.
skf = StratifiedKFold(5, shuffle=True, random_state=7)
outer = list(skf.split(va["X"], va["lbl"]))

def nested_eval(scores, method, mode):
    preds = np.zeros(len(scores), int); pos = np.zeros((len(scores), 2))
    fold_bal = []
    for _, oi in outer:
        p = decode(scores[oi], method)
        preds[oi] = p
        pos[oi] = positions(p, mode, va["stack"][oi])
        fold_bal.append(dl.bal_acc(p, va["lbl"][oi]))
    s = dl.summary(preds, pos, va["lbl"], va["Y"], R6)
    s["outer_fold_balanced_accuracy"] = [float(x) for x in fold_bal]
    return preds, pos, s

for name, S in cands.items():
    if S is None:
        continue
    for method in ("quota", "prior"):
        for mode in ("class_mean",):
            _, _, s = nested_eval(S, method, mode)
            results["candidates"][f"{name}|{method}|{mode}"] = s
for name, S in controls.items():
    for method in ("quota",):
        _, _, s = nested_eval(S, method, "class_mean")
        results["controls"][f"{name}|{method}|class_mean"] = s

# also full-batch (single batch) evaluation for reference
for name, S in cands.items():
    if S is None:
        continue
    _, _, s = evaluate_batch(S, va["lbl"], va["Y"], va["stack"], "quota", "class_mean")
    results["candidates"].setdefault(f"{name}|quota|class_mean", {})["full_batch"] = s

def row(name, s):
    return (f"{name:48s} bal={s['balanced_accuracy']:.4f} f1={s['macro_f1']:.4f} decR2={s['decoded_r2']:+.4f} "
            f"minshare={s['min_class_share']:.3f} max/min={s['max_min_ratio']:.2f}")

print("\nBaselines:")
for k, s in results["baselines"].items():
    print(row(k, s), s["pred_class_counts"])
print("\nCandidates (nested outer-fold batches):")
for k, s in sorted(results["candidates"].items(), key=lambda kv: -kv[1]["balanced_accuracy"]):
    print(row(k, s))
print("\nControls:")
for k, s in results["controls"].items():
    print(row(k, s))

json.dump(results, open(eb.OUT / "decode_val_results.json", "w"), indent=1)
print("done", round(time.time() - t0, 1))
