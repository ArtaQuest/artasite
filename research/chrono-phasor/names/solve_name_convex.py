#!/usr/bin/env python3
"""Convex solve of the gravity body masses against NAME features (cleaned shared dataset, train only).

Model: w_b = M_b / r_b(t)^p, M_b >= 0, so the live astro term is linear in M (Venus clip kept inactive).
Objective: class-balanced cross-fitted part of the 2D target that the name features cannot predict,
    sum_i w_i || y_i(M) - P_fold(y(M))_i ||^2,
where P is the ridge hat map of the name features (OOF class target-encoding of the name + char n-grams),
fitted on the other folds of train. Plus an L2 prior lam * ||M - M_real||^2 toward the real masses.
Constraints: M >= 0; normalization sum_b M_b mean_i |g_ib| = c (rules out M = 0);
linear CP-0 cap sum_b M_b upper_b <= a_max_cap (largest a_max with h* >= 6 h and valid geometry);
Venus clip inactive. Damped sequential convex programming over the nonlinear daily peaks.
Solved for p = 1, 2, 3 and a learned-p grid; prior strength lam_rel chosen on validation later.
"""
from __future__ import annotations
from pathlib import Path
import json, sys, time
import numpy as np
import cvxpy as cp
from sklearn.model_selection import StratifiedKFold

sys.path.insert(0, str(Path(__file__).resolve().parent / 'convex'))
sys.path.insert(0, str(Path(__file__).resolve().parent))
import convex_gravity as cg
from gravity_cp6 import REAL_MASS_REL, BODY_ORDER
import name_convex_data as nd

OUT = "/workspace/cp_work/names"
t0 = time.time()
TB = cg.TB; ap = TB["astro"]
SW, DIG = float(ap["phase_swing_deg"]), float(ap["dignity_strength"])
BETA, RSF = float(TB["beta"]), float(TB["radial_span_frac"])
ALPHA = 100.0

people = nd.load_people()
tr_p = people["split"] == "train"
# train rows of the train+val grid
tr_grid = people["grid_idx"][tr_p]
lbl_tr = people["label"][tr_p]
w_tr = nd.class_weights(lbl_tr)
nf = nd.NameFeatures(people["name"][tr_p], lbl_tr)
F_tr = nf.train()
print("train", len(lbl_tr), "features", F_tr.shape, flush=True)

gl = cg.GravityLinear()
folds = list(StratifiedKFold(5, shuffle=True, random_state=42).split(F_tr, lbl_tr))
maps = []
for ti, vi in folds:
    Zt, Zv = F_tr[ti], F_tr[vi]
    wt = w_tr[ti]
    mx = (wt[:, None] * Zt).sum(0) / wt.sum()
    Ztc = Zt - mx
    A = Ztc.T @ (wt[:, None] * Ztc) + ALPHA * np.eye(Zt.shape[1])
    K = np.linalg.solve(A, Ztc.T * wt[None, :])
    Hv = (Zv - mx) @ K
    maps.append((ti, vi, Hv, wt))
del F_tr


def crossfit_resid(Y):
    R = np.zeros_like(Y)
    for ti, vi, Hv, wt in maps:
        my = (wt[:, None] * Y[ti]).sum(0) / wt.sum()
        R[vi] = Y[vi] - my - Hv @ (Y[ti] - my)
    return R


def objective_value(Y):
    R = crossfit_resid(Y)
    return float(np.sum(w_tr[:, None] * R ** 2) / w_tr.sum())


def solve_qp(p, res, c_norm, a_cap, lam, M_ref):
    B = cg.per_body_live(res)[:, tr_grid]
    z = res["z_num"][tr_grid]
    nb = len(BODY_ORDER)
    cols = []
    for b in range(nb):
        Yb = np.column_stack([B[b].real, B[b].imag])
        cols.append(crossfit_resid(Yb) if b in cg.ACTIVE else np.zeros_like(Yb))
    Rz = crossfit_resid(np.column_stack([z.real, z.imag]))
    A_ = np.stack([np.concatenate([c[:, 0], c[:, 1]]) for c in cols], 1)
    r0 = np.concatenate([Rz[:, 0], Rz[:, 1]])
    sw = np.sqrt(np.concatenate([w_tr, w_tr]) / w_tr.sum())
    M = cp.Variable(nb, nonneg=True)
    obj = cp.sum_squares(cp.multiply(sw, A_ @ M + r0)) + lam * cp.sum_squares(M - M_ref)
    cons = []
    mean_abs = np.array([np.mean(np.abs(B[b])) if b in cg.ACTIVE else 0.0 for b in range(nb)])
    cons.append(mean_abs @ M == c_norm)
    upper = gl.astro_upper(p, DIG)
    up = np.array([upper[b] if b in cg.ACTIVE else 0.0 for b in range(nb)])
    cons.append(up @ M <= a_cap)
    if cg.PM == "zero":
        cons.append(M[cg.PLUTO_IDX] == 0)
    z_all = res["z_num"]; r_ = np.abs(z_all)
    env = r_ / np.sqrt(r_ * r_ + cg.VEN_EPS ** 2)
    coef = res["vl"] * env
    nz = r_ > 1e-9
    vmax = float(np.min(r_[nz] / np.maximum(coef[nz], 1e-300)))
    cons.append(M[cg.VEN] <= 0.999 * vmax)
    prob = cp.Problem(cp.Minimize(obj), cons)
    prob.solve(solver=cp.CLARABEL)
    return M.value, prob.status, float(prob.value) if prob.value is not None else None, vmax


def scp(p, M_init, c_norm, a_cap, lam, M_ref, iters=24, tol=1e-4, damp=0.3):
    M = M_init.copy(); hist = []
    for it in range(iters):
        res = cg.assemble(gl, p, M, SW, DIG, BETA, RSF)
        Mv, status, val, vmax = solve_qp(p, res, c_norm, a_cap, lam, M_ref)
        if Mv is None:
            hist.append({"iter": it, "status": status}); break
        Mv = np.maximum(Mv, 0)
        change = float(np.max(np.abs(Mv - M)) / max(np.max(M), 1e-12))
        M = (1 - damp) * M + damp * Mv
        hist.append({"iter": it, "status": status, "qp_obj": val, "rel_change": change})
        if change < tol:
            break
    res = cg.assemble(gl, p, M, SW, DIG, BETA, RSF)
    y = res["y"]
    Y = np.column_stack([y.real, y.imag])[tr_grid]
    return M, hist, res, objective_value(Y)


if __name__ == "__main__":
    ps = [float(x) for x in sys.argv[1].split(",")] if len(sys.argv) > 1 else [1.0, 2.0, 3.0]
    lams = [float(x) for x in sys.argv[2].split(",")] if len(sys.argv) > 2 else [0.0, 0.1, 1.0, 10.0]
    tag = sys.argv[3] if len(sys.argv) > 3 else "main"
    a_cap = cg.a_max_cap(BETA, RSF)
    print("a_max cap", a_cap, flush=True)
    fn = f"{OUT}/name_convex_solutions_{tag}.json"
    try:
        out = json.load(open(fn))
    except Exception:
        out = {"a_max_cap": a_cap, "alpha_ridge": ALPHA, "swing": SW, "dignity": DIG, "beta": BETA, "radial_span_frac": RSF,
               "n_train": int(len(lbl_tr)), "solutions": {}}
    for p in ps:
        M0 = 0.03 * REAL_MASS_REL
        res0 = cg.assemble(gl, p, M0, SW, DIG, BETA, RSF)
        B0 = cg.per_body_live(res0)[:, tr_grid]
        c_norm = float(np.sum([M0[b] * np.mean(np.abs(B0[b])) for b in cg.ACTIVE]))
        for lam_rel in lams:
            lam = lam_rel * c_norm ** 2 / max(np.sum(M0 ** 2), 1e-30) * 1e-3
            M, hist, res, obj = scp(p, M0, c_norm, a_cap, lam, M0)
            key = f"p{p:g}_lam{lam_rel:g}"
            out["solutions"][key] = {"p": p, "lam_rel": lam_rel, "lam": lam, "c_norm": c_norm,
                                     "M": {b: float(M[i]) for i, b in enumerate(BODY_ORDER)},
                                     "scp_hist": hist, "objective": obj, "a_max": res["a_max"], "r6": res["r6"],
                                     "clip_live_frac": float(res["clip_live"].mean()), "clip_noon_frac": float(res["clip_noon"].mean())}
            ms = M / M[0] if M[0] > 0 else M
            print(f"p={p:g} lam_rel={lam_rel:g}: status={hist[-1]['status']} iters={len(hist)} last_change={hist[-1].get('rel_change', float('nan')):.2e} "
                  f"obj={obj:.6f} a_max={res['a_max']:.4f} M/Msun={np.round(ms, 4).tolist()} ({time.time()-t0:.0f}s)", flush=True)
            json.dump(out, open(fn, "w"), indent=1)
