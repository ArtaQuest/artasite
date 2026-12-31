#!/usr/bin/env python3
"""Solve the convex gravity-mass QP (SCP over peaks) for p = 1, 2, 3 and a 1-D search over learned p. Train only."""
from __future__ import annotations
import json, sys, time
import numpy as np
import torch
import cvxpy as cp
from sklearn.model_selection import StratifiedKFold

sys.path.insert(0, "/workspace/cp_work/balanced")
import convex_gravity as cg
import joint_phasor as jp
from gravity_cp6 import REAL_MASS_REL, BODY_ORDER

t0 = time.time()
TB = cg.TB; ap = TB["astro"]
SW, DIG = float(ap["phase_swing_deg"]), float(ap["dignity_strength"])
BETA, RSF = float(TB["beta"]), float(TB["radial_span_frac"])
gl = cg.GravityLinear()
F_tr, F_va, F_te = jp.build_feats()
lbl_tr = jp.lbl_tr
w_tr = jp.w_tr
ALPHA = 100.0
skf = StratifiedKFold(5, shuffle=True, random_state=42)
folds = list(skf.split(F_tr, lbl_tr))
tr_idx = np.where(jp.tr_mask)[0]

# cross-fitted ridge residual operator on train: for each fold, residual_v = y_v - Z_v (Z_t^T W Z_t + aI)^-1 Z_t^T W y_t
# (with weighted centering). Precompute the linear maps.
maps = []
for ti, vi in folds:
    Zt, Zv = F_tr[ti], F_tr[vi]
    wt = w_tr[ti]
    mx = (wt[:, None] * Zt).sum(0) / wt.sum()
    Ztc = Zt - mx
    A = Ztc.T @ (wt[:, None] * Ztc) + ALPHA * np.eye(Zt.shape[1])
    K = np.linalg.solve(A, Ztc.T * wt[None, :])  # (d, n_t)
    Hv = (Zv - mx) @ K  # (n_v, n_t): pred_v = mu_y + Hv (y_t - mu_y)
    maps.append((ti, vi, Hv, wt))


def crossfit_resid(Y):
    """Y: (n_tr, 2). Returns cross-fitted residuals."""
    R = np.zeros_like(Y)
    for ti, vi, Hv, wt in maps:
        my = (wt[:, None] * Y[ti]).sum(0) / wt.sum()
        R[vi] = Y[vi] - my - Hv @ (Y[ti] - my)
    return R


def objective_value(Y):
    R = crossfit_resid(Y)
    return float(np.sum(w_tr[:, None] * R ** 2) / w_tr.sum())


def solve_qp(p, res, c_norm, a_cap, lam, M_ref):
    B = cg.per_body_live(res)[:, tr_idx]  # (10, n_tr) complex
    z = res["z_num"][tr_idx]
    nb = len(BODY_ORDER)
    # residualized columns
    cols = []
    for b in range(nb):
        Yb = np.column_stack([B[b].real, B[b].imag])
        cols.append(crossfit_resid(Yb) if b in cg.ACTIVE else np.zeros_like(Yb))
    Rz = crossfit_resid(np.column_stack([z.real, z.imag]))
    A_ = np.stack([np.concatenate([c[:, 0], c[:, 1]]) for c in cols], 1)  # (2n, 10)
    r0 = np.concatenate([Rz[:, 0], Rz[:, 1]])
    sw = np.sqrt(np.concatenate([w_tr, w_tr]) / w_tr.sum())
    M = cp.Variable(nb, nonneg=True)
    obj = cp.sum_squares(cp.multiply(sw, A_ @ M + r0))
    # prior toward real-mass init (normalized to the same scale as M_ref)
    obj = obj + lam * cp.sum_squares(M - M_ref)
    cons = []
    mean_abs = np.array([np.mean(np.abs(B[b])) if b in cg.ACTIVE else 0.0 for b in range(nb)])
    cons.append(mean_abs @ M == c_norm)
    upper = cg and gl.astro_upper(p, DIG)
    up = np.array([upper[b] if b in cg.ACTIVE else 0.0 for b in range(nb)])
    cons.append(up @ M <= a_cap)
    if PM_ZERO := (cg.PM == "zero"):
        cons.append(M[cg.PLUTO_IDX] == 0)
    # Venus clip inactive on live points (against current z_num) and on noon points
    z_all = res["z_num"]
    r_ = np.abs(z_all)
    env = r_ / np.sqrt(r_ * r_ + cg.VEN_EPS ** 2)
    coef = res["vl"] * env
    nz = r_ > 1e-9
    vmax = float(np.min(r_[nz] / np.maximum(coef[nz], 1e-300)))
    cons.append(M[cg.VEN] <= 0.999 * vmax)
    prob = cp.Problem(cp.Minimize(obj), cons)
    prob.solve(solver=cp.CLARABEL)
    return M.value, prob.status, float(prob.value), vmax


def scp(p, M_init, c_norm, a_cap, lam, M_ref, iters=10, tol=1e-5, damp=0.5):
    """Damped SCP: M <- (1-damp) M + damp M_qp. Convergence measured on the undamped QP step,
    relative to the mass scale (max M)."""
    M = M_init.copy()
    hist = []
    for it in range(iters):
        res = cg.assemble(gl, p, M, SW, DIG, BETA, RSF)
        Mv, status, val, vmax = solve_qp(p, res, c_norm, a_cap, lam, M_ref)
        if Mv is None:
            hist.append({"iter": it, "status": status})
            break
        Mv = np.maximum(Mv, 0)
        change = float(np.max(np.abs(Mv - M)) / max(np.max(M), 1e-12))
        M = (1 - damp) * M + damp * Mv
        hist.append({"iter": it, "status": status, "qp_obj": val, "rel_change": change})
        if change < tol:
            break
    res = cg.assemble(gl, p, M, SW, DIG, BETA, RSF)
    y = res["y"]
    Y = np.column_stack([y.real, y.imag])[tr_idx]
    return M, hist, res, objective_value(Y)


def targets_of(p, M):
    res = cg.assemble(gl, p, M, SW, DIG, BETA, RSF)
    y = res["y"]
    return np.column_stack([y.real, y.imag]), res


def val_r2_of(p, M, alpha=ALPHA):
    Y, res = targets_of(p, M)
    Ytr, Yva = Y[jp.tr_mask], Y[jp.va_mask]
    fit = jp.wridge_fit(torch.as_tensor(F_tr), torch.as_tensor(Ytr), torch.as_tensor(w_tr), alpha)
    pv = jp.wridge_pred(torch.as_tensor(F_va), fit).numpy()
    r2 = 1 - np.sum((Yva - pv) ** 2) / np.sum((Yva - Yva.mean(0)) ** 2)
    return float(r2), float(np.sqrt((Y ** 2).sum(1).mean())), res


if __name__ == "__main__":
    a_cap = cg.a_max_cap(BETA, RSF)
    print("a_max cap", a_cap, flush=True)
    out = {"a_max_cap": a_cap, "alpha_ridge": ALPHA, "swing": SW, "dignity": DIG, "beta": BETA, "radial_span_frac": RSF, "solutions": {}}
    # normalization constant c: use the real-mass init at scale s0
    for p in [float(x) for x in sys.argv[1:]] or [1.0, 2.0, 3.0]:
        for s0 in (0.03,):
            M0 = s0 * REAL_MASS_REL
            res0 = cg.assemble(gl, p, M0, SW, DIG, BETA, RSF)
            B0 = cg.per_body_live(res0)[:, tr_idx]
            c_norm = float(np.sum([M0[b] * np.mean(np.abs(B0[b])) for b in cg.ACTIVE]))
            for lam_rel in (0.0, 1e-2, 1e-1, 1.0, 10.0):
                # prior in units of relative deviation: lam * sum_b ((M_b - M0_b)/M0_b)^2 * scale
                lam = lam_rel * c_norm ** 2 / max(np.sum(M0 ** 2), 1e-30) * 1e-3
                M, hist, res, obj = scp(p, M0, c_norm, a_cap, lam, M0)
                vr2, rms, _ = val_r2_of(p, M)
                key = f"p{p:g}_lam{lam_rel:g}"
                out["solutions"][key] = {"p": p, "lam_rel": lam_rel, "lam": lam, "c_norm": c_norm, "M": {b: float(M[i]) for i, b in enumerate(BODY_ORDER)},
                                         "scp_hist": hist, "objective": obj, "val_r2": vr2, "rms": rms, "a_max": res["a_max"],
                                         "clip_live_frac": float(res["clip_live"].mean()), "clip_noon_frac": float(res["clip_noon"].mean())}
                ms = M / M[0] if M[0] > 0 else M
                print(f"p={p:g} lam_rel={lam_rel:g}: status={hist[-1]['status']} iters={len(hist)} last_change={hist[-1].get('rel_change', float('nan')):.2e} obj={obj:.6f} val_r2={vr2:+.5f} rms={rms:.4f} a_max={res['a_max']:.4f} "
                      f"M/Msun={np.round(ms, 4).tolist()} ({time.time()-t0:.0f}s)", flush=True)
                json.dump(out, open(jp.OUT / f"convex_gravity_results_p{p:g}.json", "w"), indent=1)
