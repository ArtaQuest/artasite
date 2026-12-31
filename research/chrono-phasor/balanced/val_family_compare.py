#!/usr/bin/env python3
"""Validation-only comparison of phasor families with the same face head and the same balanced decoder.

Face head: class-balanced weighted ridge (alpha 100) on the fixed 384-d PCA features, fitted on train.
Decoder: Gaussian quota on the head's prediction (class densities from train out-of-fold head predictions),
position = prediction projected into the assigned class region. Validation only; no test access.
"""
import sys, json
import numpy as np, torch
from sklearn.model_selection import KFold
sys.path.insert(0, "/workspace/cp_work/balanced")
import joint_phasor as jp, decode_lib as dl, convex_gravity as cg, clean_subset as cs
from gravity_cp6 import REAL_MASS_REL, BODY_ORDER

R6_TB = 0.3448757916811889
F_tr, F_va, F_te = jp.build_feats()
tc = jp.TorchCP6()
ALPHA = 100.0

def tb_targets(params):
    P, beta, rsf, sso, pm = jp.params_from_dict(params)
    Y, geo = tc.targets(P, pm, beta, rsf, sso)
    return Y.numpy(), float(geo[2])

def grav_targets(p, M):
    gl = cg.GravityLinear()
    res = cg.assemble(gl, p, np.asarray(M, float), float(jp.TB["astro"]["phase_swing_deg"]), float(jp.TB["astro"]["dignity_strength"]), float(jp.TB["beta"]), float(jp.TB["radial_span_frac"]))
    y = res["y"]
    return np.column_stack([y.real, y.imag]), float(res["r6"])

def head_eval(Y, r6, keep_va=None):
    Ytr, Yva = Y[jp.tr_mask], Y[jp.va_mask]
    # train OOF predictions for class densities
    oof = np.zeros_like(Ytr)
    for a, b in KFold(5, shuffle=True, random_state=42).split(F_tr):
        fit = jp.wridge_fit(torch.as_tensor(F_tr[a]), torch.as_tensor(Ytr[a]), torch.as_tensor(jp.w_tr[a]), ALPHA)
        oof[b] = jp.wridge_pred(torch.as_tensor(F_tr[b]), fit).numpy()
    fit = jp.wridge_fit(torch.as_tensor(F_tr), torch.as_tensor(Ytr), torch.as_tensor(jp.w_tr), ALPHA)
    pv = jp.wridge_pred(torch.as_tensor(F_va), fit).numpy()
    lbl_tr = jp.lbl_tr
    D = np.load("/workspace/cp_work/cache/person_data.npz")
    va_ids = D["p_ids"].astype(str)[D["p_is_val"].astype(bool)]
    lbl_va = D["p_lbl"].astype(int)[D["p_is_val"].astype(bool)]
    means = np.stack([Ytr[lbl_tr == k].mean(0) for k in range(1, 10)])
    out = {}
    masks = {"full": np.ones(len(Yva), bool)}
    if keep_va is not None:
        masks["clean"] = keep_va
    for mn, m in masks.items():
        raw = dl.r2(Yva[m], pv[m])
        S = dl.gauss_scores(oof, lbl_tr, pv[m])
        pred = dl.quota_assign(S)
        pos = dl.map_to_positions(pred, "regress_projected", means, reg=pv[m], r6=r6)
        s = dl.summary(pred, pos, lbl_va[m], Yva[m], r6)
        s["raw_regression_r2"] = raw
        s["n"] = int(m.sum())
        out[mn] = s
    return out

_, _, kp, _ = cs.load_clean()
D = np.load("/workspace/cp_work/cache/person_data.npz")
va_ids = D["p_ids"].astype(str)[D["p_is_val"].astype(bool)]
keep_va = cs.person_keep_mask(va_ids, kp)

families = {}
Y, r6 = tb_targets(jp.TB)
families["trackB_fixed"] = (Y, r6)
import os
if os.path.exists(jp.OUT / "joint_phasor_results.json"):
    jr = json.load(open(jp.OUT / "joint_phasor_results.json"))
    families["joint_free_weight"] = tb_targets(jr["selected_joint"]["params"])
for p in (1.0, 2.0, 3.0):
    families[f"gravity_real_p{p:g}"] = grav_targets(p, 0.03 * REAL_MASS_REL)
if os.path.exists("/workspace/cp_work/balanced/convex_gravity_results_p1.json"):
    d = json.load(open("/workspace/cp_work/balanced/convex_gravity_results_p1.json"))
    for k, s in d["solutions"].items():
        families[f"gravity_convex_{k}"] = grav_targets(1.0, [s["M"][b] for b in BODY_ORDER])

res = {}
for name, (Y, r6) in families.items():
    res[name] = head_eval(Y, r6, keep_va)
    res[name]["r6"] = r6
    res[name]["rms"] = float(np.sqrt((Y ** 2).sum(1).mean()))
    for mn in ("full", "clean"):
        s = res[name][mn]
        print(f"{name:28s} {mn:5s} rawR2={s['raw_regression_r2']:+.5f} bal={s['balanced_accuracy']:.4f} f1={s['macro_f1']:.4f} decR2={s['decoded_r2']:+.4f} minshare={s['min_class_share']:.3f}", flush=True)
    print(f"   r6={r6:.4f} rms={res[name]['rms']:.4f}", flush=True)
json.dump(res, open("/workspace/cp_work/balanced/val_family_compare.json", "w"), indent=1)
