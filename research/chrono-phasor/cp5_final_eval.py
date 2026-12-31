#!/usr/bin/env python3
"""CP-5 validation summary and single frozen held-out test evaluation."""
from __future__ import annotations

import hashlib
import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd
from sklearn.linear_model import Ridge
from sklearn.model_selection import KFold
from sklearn.preprocessing import SplineTransformer

REPO = Path("/workspace/artasite/research/chrono-phasor")
sys.path.insert(0, str(REPO))
sys.path.insert(0, str(REPO / "model"))
import chrono_phasor_ennead as cpe

WORK = Path("/workspace/cp_work")
OUT = WORK / "r3_outputs"
R6 = 0.3448757916811889

D = np.load(WORK / "cache/person_data.npz", allow_pickle=True)
va = D["p_is_val"].astype(bool)
tr = ~va
E = np.load(WORK / "learned_embedding/embeddings_128d_v2_multitask_trackB.npz")
Ytr = E["Y_tr"].astype(np.float64)
Yva = E["Y_va"].astype(np.float64)
lbl_tr = D["p_lbl"][tr].astype(int)
lbl_va = D["p_lbl"][va].astype(int)
counts = np.bincount(lbl_tr, minlength=10)
w_tr = np.array([len(lbl_tr) / (9.0 * counts[c]) for c in lbl_tr])

by_tr = D["p_birth_year"][tr].astype(float)
by_va = D["p_birth_year"][va].astype(float)
ea_med = float(np.nanmedian(D["p_est_age"][tr]))
ea_tr = np.nan_to_num(D["p_est_age"][tr].astype(float), nan=ea_med)
ea_va = np.nan_to_num(D["p_est_age"][va].astype(float), nan=ea_med)

def r2(yt, yp):
    mu = yt.mean(0, keepdims=True)
    return float(1 - np.sum((yt - yp) ** 2) / max(np.sum((yt - mu) ** 2), 1e-12))

def boot(yt, yp, n=2000, seed=42):
    rng = np.random.default_rng(seed)
    b = np.empty(n)
    for i in range(n):
        idx = rng.integers(0, len(yt), len(yt))
        b[i] = r2(yt[idx], yp[idx])
    return [float(np.percentile(b, 2.5)), float(np.percentile(b, 97.5))]

def spline_fit(xtr, ytr, w):
    st = SplineTransformer(n_knots=10, degree=3, include_bias=True)
    Btr = st.fit_transform(xtr[:, None])
    m = Ridge(alpha=1e-2, fit_intercept=False).fit(Btr, ytr, sample_weight=w)
    return st, m, Btr

def derived(yp, lbl):
    pred = np.array([cpe.classify_point(complex(x, y), R6) for x, y in yp], dtype=int)
    acc = float(np.mean(pred == lbl))
    bal = float(np.mean([np.mean(pred[lbl == k] == k) for k in range(1, 10)]))
    return acc, bal, int(len(np.unique(pred))), {int(k): int(v) for k, v in zip(*np.unique(pred, return_counts=True))}

def load_pred(path, ids=None):
    df = pd.read_csv(path)
    if ids is not None:
        df = df.set_index(df.person_id.astype(str)).loc[list(ids)].reset_index(drop=True)
    return df.person_id.astype(str).to_numpy(), df[["pred_x", "pred_y"]].to_numpy(float)

# covariate residualizers, train only
st_by, m_by, Bby_tr = spline_fit(by_tr, Ytr, w_tr)
st_ea, m_ea, Bea_tr = spline_fit(ea_tr, Ytr, w_tr)
Bby_va = st_by.transform(by_va[:, None])
Bea_va = st_ea.transform(ea_va[:, None])
Yva_by = Yva - m_by.predict(Bby_va)
Yva_ea = Yva - m_ea.predict(Bea_va)
pred_by_va = m_by.predict(Bby_va)
pred_ea_va = m_ea.predict(Bea_va)

def resid_pred_cv(pred, B):
    out = np.zeros_like(pred)
    for ti, vi in KFold(5, shuffle=True, random_state=42).split(pred):
        g = Ridge(alpha=10.0).fit(B[ti], pred[ti])
        out[vi] = pred[vi] - g.predict(B[vi])
    return out

def resid_pred_apply(pred_fit, B_fit, pred_score, B_score):
    g = Ridge(alpha=10.0).fit(B_fit, pred_fit)
    return pred_score - g.predict(B_score)

def pack_val(name, yp, by_pred_resid=None, ea_pred_resid=None):
    acc, bal, nu, dist = derived(yp, lbl_va)
    if by_pred_resid is None:
        by_pred_resid = resid_pred_cv(yp, Bby_va)
    if ea_pred_resid is None:
        ea_pred_resid = resid_pred_cv(yp, Bea_va)
    return {
        "model": name,
        "n": int(len(yp)),
        "val_r2": r2(Yva, yp),
        "ci95": boot(Yva, yp),
        "by_resid_val_r2": r2(Yva_by, by_pred_resid),
        "ea_resid_val_r2": r2(Yva_ea, ea_pred_resid),
        "acc_9way": acc,
        "bal_acc_9way": bal,
        "unique_pred_classes": nu,
        "pred_class_counts": dist,
        "pred_std": [float(yp[:, 0].std()), float(yp[:, 1].std())],
    }

va_ids = D["p_ids"][va].astype(str)
_, r3s = load_pred(OUT / "siglip2/r3_siglip2_tuned_emb/val_predictions.csv")
_, r3d = load_pred(OUT / "dinov2/r3_dinov2_tuned_emb/val_predictions.csv")
_, r3c = load_pred(OUT / "convnextv2/r3_convnextv2_tuned_emb/val_predictions.csv")
sig = np.load(OUT / "frozen_siglip2_ridge_preds.npz")["val"].astype(float)
direct = E["val_pred"].astype(float)

frozen = json.loads((OUT / "frozen_model_config.json").read_text())
coef = np.asarray(frozen["coef"], dtype=float)
intercept = np.asarray(frozen["intercept"], dtype=float)

def apply_stack(s, d, c):
    X = np.concatenate([s, d, c], axis=1)
    return X @ coef.T + intercept

stack_va = apply_stack(r3s, r3d, r3c)

# nested OOF stack for honest validation residualization of the selected ensemble
def nested_ridge_oof(parts, y, alpha=1.0):
    X = np.concatenate(parts, axis=1)
    oof = np.zeros_like(y)
    for tri, tei in KFold(5, shuffle=True, random_state=42).split(X):
        m = Ridge(alpha=alpha).fit(X[tri], y[tri])
        oof[tei] = m.predict(X[tei])
    return oof

stack_oof = nested_ridge_oof([r3s, r3d, r3c], Yva, alpha=1.0)

val_rows = []
for name, yp in [
    ("Track B class-balanced SigLIP2 Ridge", sig),
    ("Track B 6-backbone LearnedPhasorEmbedder direct head", direct),
    ("Round 3 SigLIP2 end-to-end 128-d", r3s),
    ("Round 3 DINOv2 end-to-end 128-d", r3d),
    ("Round 3 ConvNeXt-V2 end-to-end 128-d", r3c),
    ("Frozen ridge stack of Round 3 trio (full-val refit)", stack_va),
    ("Frozen ridge stack of Round 3 trio (nested OOF)", stack_oof),
]:
    val_rows.append(pack_val(name, yp))

# birth-year ceiling on val
acc, bal, nu, dist = derived(pred_by_va, lbl_va)
val_rows.append({
    "model": "Birth-year ceiling (spline, train-fit)",
    "val_r2": r2(Yva, pred_by_va),
    "ci95": boot(Yva, pred_by_va),
    "acc_9way": acc,
    "bal_acc_9way": bal,
    "unique_pred_classes": nu,
})

# ---------- test ----------
T = np.load(OUT / "test_trackB_targets.npz", allow_pickle=True)
test_ids = T["person_ids"].astype(str)
Yte = np.column_stack([T["target_x"], T["target_y"]]).astype(np.float64)
lbl_te = T["label"].astype(int)
by_te = T["birth_year"].astype(float)

# estimated age for test persons from face shards, mean over detected faces
slug_age_sum = {}
slug_age_cnt = {}
for sh in range(3):
    df = pd.read_csv(
        WORK / f"embeddings/chrono-phasor-face-emb-shard-{sh}/face_shard_{sh}.csv",
        usecols=["slug", "face_detected", "age"],
    )
    df = df[df.face_detected.astype(str).isin(["True", "true", "1"])]
    for slug, age in zip(df.slug.astype(str), pd.to_numeric(df.age, errors="coerce")):
        if not np.isfinite(age):
            continue
        slug_age_sum[slug] = slug_age_sum.get(slug, 0.0) + float(age)
        slug_age_cnt[slug] = slug_age_cnt.get(slug, 0) + 1

ea_te = np.array([
    (slug_age_sum[s] / slug_age_cnt[s]) if slug_age_cnt.get(s, 0) else np.nan
    for s in test_ids
], dtype=float)
ea_te_missing = int(np.isnan(ea_te).sum())
ea_te = np.nan_to_num(ea_te, nan=ea_med)

# sanity: reconstructed val estimated age vs cache
ea_va_recon = np.array([
    (slug_age_sum[s] / slug_age_cnt[s]) if slug_age_cnt.get(s, 0) else np.nan
    for s in va_ids
], dtype=float)
ea_va_recon = np.nan_to_num(ea_va_recon, nan=ea_med)
ea_val_recon_mae = float(np.mean(np.abs(ea_va_recon - ea_va)))

_, te_s = load_pred(OUT / "test_infer/siglip2/test_predictions.csv", test_ids)
_, te_d = load_pred(OUT / "test_infer/dinov2/test_predictions.csv", test_ids)
_, te_c = load_pred(OUT / "test_infer/convnextv2/test_predictions.csv", test_ids)
stack_te = apply_stack(te_s, te_d, te_c)

Bby_te = st_by.transform(by_te[:, None])
Bea_te = st_ea.transform(ea_te[:, None])
Yte_by = Yte - m_by.predict(Bby_te)
Yte_ea = Yte - m_ea.predict(Bea_te)
pred_by_te = m_by.predict(Bby_te)

def pack_test(name, yp, pred_fit_for_resid, by_resid_pred=None, ea_resid_pred=None):
    acc, bal, nu, dist = derived(yp, lbl_te)
    if by_resid_pred is None:
        by_resid_pred = resid_pred_apply(pred_fit_for_resid, Bby_va, yp, Bby_te)
    if ea_resid_pred is None:
        ea_resid_pred = resid_pred_apply(pred_fit_for_resid, Bea_va, yp, Bea_te)
    return {
        "model": name,
        "n": int(len(yp)),
        "test_r2": r2(Yte, yp),
        "ci95": boot(Yte, yp),
        "by_resid_test_r2": r2(Yte_by, by_resid_pred),
        "ea_resid_test_r2": r2(Yte_ea, ea_resid_pred),
        "acc_9way": acc,
        "bal_acc_9way": bal,
        "unique_pred_classes": nu,
        "pred_class_counts": dist,
        "pred_std": [float(yp[:, 0].std()), float(yp[:, 1].std())],
        "label_counts": np.bincount(lbl_te, minlength=10).tolist(),
    }

# winner residualization: projection fit on validation full-refit stack predictions
winner_test = pack_test(
    "Frozen ridge stack of Round 3 SigLIP2 + DINOv2 + ConvNeXt-V2 128-d predictions",
    stack_te,
    stack_va,
)

# birth-year ceiling: predictions are the covariate fit itself, so residualized prediction is ~0
by_ceiling = pack_test(
    "Birth-year-only ceiling (spline, train-fit)",
    pred_by_te,
    pred_by_va,
    by_resid_pred=np.zeros_like(pred_by_te),
    ea_resid_pred=resid_pred_apply(pred_by_va, Bea_va, pred_by_te, Bea_te),
)

rng = np.random.default_rng(42)
perm = rng.permutation(len(Yte))
Ysh = Yte[perm]
lbl_sh = lbl_te[perm]
# shuffled targets also residualized with the same person covariates? Control shuffles the pairing of targets to people,
# so residualized targets must be shuffled with the same permutation.
Ysh_by = Yte_by[perm]
Ysh_ea = Yte_ea[perm]
acc, bal, nu, dist = derived(stack_te, lbl_sh)
shuf = {
    "model": "Shuffled-label control (winner predictions vs permuted test targets, seed 42)",
    "n": int(len(Yte)),
    "test_r2": r2(Ysh, stack_te),
    "ci95": boot(Ysh, stack_te),
    "by_resid_test_r2": r2(Ysh_by, resid_pred_apply(stack_va, Bby_va, stack_te, Bby_te)),
    "ea_resid_test_r2": r2(Ysh_ea, resid_pred_apply(stack_va, Bea_va, stack_te, Bea_te)),
    "acc_9way": acc,
    "bal_acc_9way": bal,
    "unique_pred_classes": nu,
    "pred_class_counts": dist,
}
# permutation distribution of raw R2
perm_scores = []
rng2 = np.random.default_rng(123)
for _ in range(2000):
    p = rng2.permutation(len(Yte))
    perm_scores.append(r2(Yte[p], stack_te))
perm_scores = np.asarray(perm_scores)
shuf["permutation_null_mean_r2"] = float(perm_scores.mean())
shuf["permutation_null_ci95"] = [float(np.percentile(perm_scores, 2.5)), float(np.percentile(perm_scores, 97.5))]
shuf["permutation_p_value"] = float((np.sum(perm_scores >= winner_test["test_r2"]) + 1) / (len(perm_scores) + 1))

# component test scores for transparency, not used for selection
components = {}
for name, yp, fitp in [
    ("r3_siglip2", te_s, r3s),
    ("r3_dinov2", te_d, r3d),
    ("r3_convnextv2", te_c, r3c),
]:
    components[name] = pack_test(name, yp, fitp)

result = {
    "protocol": {
        "selection_split": "val",
        "frozen_winner": frozen["winner"],
        "frozen_at": frozen["frozen_at"],
        "winning_phasor_params_sha256": frozen["winning_phasor_params_sha256"],
        "test_people": int(len(test_ids)),
        "test_label_counts": np.bincount(lbl_te, minlength=10).tolist(),
        "residualization": "Targets residualized by class-balanced cubic spline (10 knots) fit on train only. Prediction covariate component removed by Ridge(alpha=10) projection: validation uses 5-fold CV within validation; test projection is fit on validation predictions and applied to test. This is the prediction-residualization used for end-to-end models that have no train OOF predictions. It is not the refit-on-residual-targets procedure used for the frozen Ridge models in the Track B tuning report.",
        "estimated_age_test_missing_before_impute": ea_te_missing,
        "estimated_age_val_reconstruction_mae": ea_val_recon_mae,
        "stack_val_full_refit_r2": r2(Yva, stack_va),
        "stack_val_nested_oof_r2": r2(Yva, stack_oof),
    },
    "validation": val_rows,
    "test": {
        "winner": winner_test,
        "birth_year_ceiling": by_ceiling,
        "shuffled_label_control": shuf,
        "components_not_used_for_selection": components,
    },
}
outp = OUT / "cp5_final_eval.json"
outp.write_text(json.dumps(result, indent=2))
print(json.dumps(result, indent=2))
