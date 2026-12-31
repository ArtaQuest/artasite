#!/usr/bin/env python3
"""Frozen class-balanced decoding: validation selection summary and one held-out test pass.

Decoder (chosen on validation nested CV, see decode_val_results.json / decode_map_results.json):
  scores = Gaussian class-conditional log-density of the frozen Round 3 ridge-stack prediction,
           fitted on train out-of-fold SigLIP2 ridge predictions;
  assignment = equal-quota assignment (Hungarian) within the evaluated batch;
  position = the stack regression projected to the nearest point inside the assigned class region.
Reported on the full split and on the cleaned subset (keep_final == true, and image keep flags
where per-image predictions exist).
"""
from __future__ import annotations
import json, sys
import numpy as np, pandas as pd
from sklearn.linear_model import LogisticRegression, Ridge
from sklearn.preprocessing import SplineTransformer

sys.path.insert(0, "/workspace/cp_work/balanced")
import decode_lib as dl, eval_balanced as eb, clean_subset as cs

R6 = 0.3448757916811889
d = eb.load_all()
tr, va, te = d["train"], d["val"], d["test"]
p_clean, im_clean, keep_people, img_keep = cs.load_clean()


def reaggregate_val():
    """Validation stack inputs recomputed from per-image Round 3 predictions, dropping images with keep == false."""
    idx = pd.read_csv("/workspace/cp_work/r3_outputs/eval_image_index.csv")
    v = idx[idx.split == "val"].sort_values("person_id", kind="stable").reset_index(drop=True)
    keep_img = np.array([img_keep.get(rp, True) for rp in v.rel_path.astype(str)])
    parts_all, parts_clean = [], []
    for b in ("siglip2", "dinov2", "convnextv2"):
        ip = pd.read_csv(f"/workspace/cp_work/r3_outputs/{b}/r3_{b}_tuned_emb/val_image_predictions.csv")
        assert (ip.person_id.astype(str).values == v.person_id.astype(str).values).all()
        df = pd.DataFrame({"pid": v.person_id.astype(str), "x": ip.pred_x, "y": ip.pred_y, "k": keep_img})
        g_all = df.groupby("pid")[["x", "y"]].mean()
        g_cl = df[df.k].groupby("pid")[["x", "y"]].mean()
        ids = va["ids"]
        parts_all.append(g_all.loc[ids].values)
        parts_clean.append(g_cl.reindex(ids).values)
    fz = json.loads(open("/workspace/cp_work/r3_outputs/frozen_model_config.json").read())
    coef = np.array(fz["coef"]); ic = np.array(fz["intercept"])
    return np.concatenate(parts_all, 1) @ coef.T + ic, np.concatenate(parts_clean, 1) @ coef.T + ic


val_all_re, val_clean_re = reaggregate_val()
print("val reaggregation reproduces frozen stack:", float(np.max(np.abs(val_all_re - va["stack_full"]))))

# ---------- train-fitted decoder components ----------
ptr = tr["sig_oof"]
means = np.stack([tr["Y"][tr["lbl"] == k].mean(0) for k in range(1, 10)])
cnt = np.bincount(tr["lbl"], minlength=10)
w_tr = np.array([len(tr["lbl"]) / (9.0 * cnt[c]) for c in tr["lbl"]])

st = SplineTransformer(n_knots=10, degree=3, include_bias=True)
Btr = st.fit_transform(tr["by"][:, None])
by_reg = Ridge(alpha=1e-2, fit_intercept=False).fit(Btr, tr["Y"], sample_weight=w_tr)
by_clf = LogisticRegression(C=1.0, class_weight="balanced", max_iter=3000).fit(Btr, tr["lbl"], sample_weight=w_tr)
rng = np.random.default_rng(42)
perm = rng.permutation(len(tr["lbl"]))
sh_clf = LogisticRegression(C=0.03, class_weight="balanced", max_iter=3000).fit(tr["X"], tr["lbl"][perm])
face_clf = LogisticRegression(C=0.03, class_weight="balanced", max_iter=3000).fit(tr["X"], tr["lbl"])


def decode_gauss(reg_train_ref, lbl_ref, reg):
    S = dl.gauss_scores(reg_train_ref, lbl_ref, reg)
    pred = dl.quota_assign(S)
    pos = dl.map_to_positions(pred, "regress_projected", means, reg=reg, r6=R6)
    return pred, pos


def decode_scores(S, reg):
    pred = dl.quota_assign(S)
    pos = dl.map_to_positions(pred, "regress_projected", means, reg=reg, r6=R6)
    return pred, pos


def evaluate(pred, pos, lbl, Y, raw_reg):
    s = dl.summary(pred, pos, lbl, Y, R6)
    n = len(lbl)
    s["balanced_accuracy_ci95"] = dl.boot_ci(lambda ii: dl.bal_acc(pred[ii], lbl[ii]), n, 1000, 0)
    s["macro_f1_ci95"] = dl.boot_ci(lambda ii: dl.macro_f1(pred[ii], lbl[ii]), n, 500, 1)
    s["decoded_r2_ci95"] = dl.boot_ci(lambda ii: dl.r2(Y[ii], pos[ii]), n, 1000, 2)
    s["raw_regression_r2"] = dl.r2(Y, raw_reg)
    s["raw_regression_r2_ci95"] = dl.boot_ci(lambda ii: dl.r2(Y[ii], raw_reg[ii]), n, 1000, 3)
    s["raw_derived_class_counts"] = {str(k): int(v) for k, v in zip(range(1, 10), np.bincount(dl.cls_of(raw_reg, R6), minlength=10)[1:])}
    s["confusion_true_rows_pred_cols"] = dl.confusion(lbl, pred)
    s["n"] = int(n)
    s["true_class_counts"] = {str(k): int(v) for k, v in zip(range(1, 10), np.bincount(lbl, minlength=10)[1:])}
    return s


results = {"decoder": {
    "scores": "Gaussian class-conditional log density of the frozen Round 3 ridge-stack 2D prediction; class means/covariances from train out-of-fold SigLIP2 ridge predictions",
    "assignment": "equal-quota assignment (Hungarian) within the evaluated batch",
    "position": "stack regression projected to the nearest point inside the assigned class region",
    "selected_by": "validation nested CV (5 stratified outer folds, each fold decoded as its own batch)",
}, "splits": {}}

# validation predictions: nested OOF stack for full val (as used in selection)
splits = {
    "val_full": (va["stack"], va["lbl"], va["Y"], va["by"], va["X"], np.ones(len(va["ids"]), bool)),
    "val_clean": (val_clean_re, va["lbl"], va["Y"], va["by"], va["X"], cs.person_keep_mask(va["ids"], keep_people)),
    "test_full": (te["stack"], te["lbl"], te["Y"], te["by"], te["X"], np.ones(len(te["ids"]), bool)),
    "test_clean": (te["stack"], te["lbl"], te["Y"], te["by"], te["X"], cs.person_keep_mask(te["ids"], keep_people)),
}

for name, (reg, lbl, Y, by, X, mask) in splits.items():
    reg_m, lbl_m, Y_m, by_m, X_m = reg[mask], lbl[mask], Y[mask], by[mask], X[mask]
    out = {}
    pred, pos = decode_gauss(ptr, tr["lbl"], reg_m)
    out["balanced_gauss_quota_projected"] = evaluate(pred, pos, lbl_m, Y_m, reg_m)
    raw_cls = dl.cls_of(reg_m, R6)
    out["raw_stack_unbalanced"] = {"balanced_accuracy": dl.bal_acc(raw_cls, lbl_m), "macro_f1": dl.macro_f1(raw_cls, lbl_m),
                                   "r2": dl.r2(Y_m, reg_m),
                                   "pred_class_counts": {str(k): int(v) for k, v in zip(range(1, 10), np.bincount(raw_cls, minlength=10)[1:])}}
    # controls
    B = st.transform(by_m[:, None])
    S_by = np.log(by_clf.predict_proba(B) + 1e-12)
    pred, pos = decode_scores(S_by, by_reg.predict(B))
    out["control_birth_year_spline_classifier_quota"] = evaluate(pred, pos, lbl_m, Y_m, by_reg.predict(B))
    by_pred = by_reg.predict(B)
    S_byd = dl.direction_scores(by_pred, by_reg.predict(Btr).mean(0), by_reg.predict(Btr).std(0), means)
    pred = dl.quota_assign(S_byd)
    pos = dl.map_to_positions(pred, "regress_projected", means, reg=by_pred, r6=R6)
    out["control_birth_year_regression_direction_quota"] = evaluate(pred, pos, lbl_m, Y_m, by_pred)
    S_sh = np.log(sh_clf.predict_proba(X_m) + 1e-12)
    pred, pos = decode_scores(S_sh, reg_m)
    out["control_shuffled_label_classifier_quota"] = evaluate(pred, pos, lbl_m, Y_m, reg_m)
    S_fc = np.log(face_clf.predict_proba(X_m) + 1e-12)
    pred, pos = decode_scores(S_fc, reg_m)
    out["face_classifier_C0.03_quota"] = evaluate(pred, pos, lbl_m, Y_m, reg_m)
    results["splits"][name] = out

results["clean_subset"] = {
    "definition": "keep_final == true in clean_people.csv; validation stack inputs re-averaged over images with keep == true in clean_images.csv",
    "val_kept_persons": int(splits["val_clean"][5].sum()),
    "test_kept_persons": int(splits["test_clean"][5].sum()),
    "test_image_note": "Per-image Round 3 predictions were saved for validation only, so test person predictions are the stored means over all of each kept person's images.",
}
json.dump(results, open("/workspace/cp_work/balanced/final_balanced_eval.json", "w"), indent=1)

for name, out in results["splits"].items():
    print("\n==", name)
    for k, s in out.items():
        c = s["pred_class_counts"]
        mn = min(c.values()) / sum(c.values())
        print(f"{k:48s} bal={s['balanced_accuracy']:.4f} f1={s['macro_f1']:.4f} "
              f"decR2={s.get('decoded_r2', s.get('r2')):+.4f} rawR2={s.get('raw_regression_r2', s.get('r2')):+.4f} "
              f"minshare={mn:.3f} n={s.get('n')} counts={list(c.values())}")
