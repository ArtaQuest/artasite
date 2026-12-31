#!/usr/bin/env python3
"""Feasible gravity-mass search: maximise train cross-fitted R2 subject to RMS floor, a_max cap, M>=0.
Starts from real-mass gravity and from the convex residual solutions (rescaled). Also learned-p search."""
import sys, json, time
import numpy as np
from scipy.optimize import minimize
sys.path.insert(0, "/workspace/cp_work/balanced")
import solve_convex_gravity as sc
import convex_gravity as cg, joint_phasor as jp
from gravity_cp6 import REAL_MASS_REL, BODY_ORDER

t0 = time.time()
gl = sc.gl
tr_idx = sc.tr_idx
A_CAP = cg.a_max_cap(sc.BETA, sc.RSF)
RMS_FLOOR = 0.805

def crossfit_pred(Y):
    Pr = np.zeros_like(Y)
    for ti, vi, Hv, wt in sc.maps:
        my = (wt[:, None] * Y[ti]).sum(0) / wt.sum()
        Pr[vi] = my + Hv @ (Y[ti] - my)
    return Pr

def cv_r2(Y):
    Pr = crossfit_pred(Y)
    mu = np.average(Y, 0, weights=sc.w_tr)
    return float(1 - np.sum(sc.w_tr[:, None] * (Y - Pr) ** 2) / np.sum(sc.w_tr[:, None] * (Y - mu) ** 2))

def stats(p, M):
    Y, res = sc.targets_of(p, M)
    Ytr = Y[jp.tr_mask]
    return {"cv_r2": cv_r2(Ytr), "rms": float(np.sqrt((Y ** 2).sum(1).mean())), "a_max": float(res["a_max"]),
            "clip": float(res["clip_live"].mean())}

def feasible(p, M, tol=1e-6):
    s = stats(p, M)
    return s["rms"] >= RMS_FLOOR - tol and s["a_max"] <= A_CAP + 1e-9 and np.all(M >= -1e-15) and s["clip"] == 0.0, s

def optimize(p, M0, maxiter=60):
    scale = np.maximum(M0, 1e-6 * np.max(M0))
    def unpack(x): return np.maximum(x, 0) * scale
    def f(x): return -stats(p, unpack(x))["cv_r2"]
    cons = [
        {"type": "ineq", "fun": lambda x: stats(p, unpack(x))["rms"] - RMS_FLOOR},
        {"type": "ineq", "fun": lambda x: A_CAP - stats(p, unpack(x))["a_max"]},
    ]
    x0 = M0 / scale
    res = minimize(f, x0, method="COBYLA", constraints=cons, options={"maxiter": maxiter, "rhobeg": 0.3})
    return unpack(res.x), res

results = {"a_cap": A_CAP, "rms_floor": RMS_FLOOR, "candidates": {}}
starts = {}
for p in (1.0, 1.5, 2.0, 2.5, 3.0):
    starts[f"real_p{p:g}"] = (p, 0.03 * REAL_MASS_REL)
# convex residual solutions
for p in (1.0,):
    try:
        d = json.load(open("/workspace/cp_work/balanced/convex_gravity_results_p1.json"))
        for k, s in d["solutions"].items():
            starts[f"convex_{k}"] = (p, np.array([s["M"][b] for b in BODY_ORDER]))
    except Exception as e:
        print("no convex", e)

for name, (p, M0) in starts.items():
    ok0, s0 = feasible(p, M0)
    M, res = optimize(p, M0)
    ok, s = feasible(p, M)
    vr2, rms, _ = sc.val_r2_of(p, M)
    rec = {"p": p, "start": name, "start_feasible": bool(ok0), "start_stats": s0, "M": {b: float(M[i]) for i, b in enumerate(BODY_ORDER)},
           "M_over_sun": {b: float(M[i] / M[0]) if M[0] > 0 else None for i, b in enumerate(BODY_ORDER)},
           "feasible": bool(ok), "stats": s, "val_r2": vr2, "status": str(res.message)}
    results["candidates"][name] = rec
    print(f"{name}: start cv {s0['cv_r2']:+.5f} rms {s0['rms']:.4f} feas {ok0} -> cv {s['cv_r2']:+.5f} rms {s['rms']:.4f} a_max {s['a_max']:.4f} feas {ok} val {vr2:+.5f} ({time.time()-t0:.0f}s)", flush=True)
    print("   M/Sun", np.round(M / M[0], 3).tolist() if M[0] > 0 else M.tolist(), flush=True)
    json.dump(results, open("/workspace/cp_work/balanced/gravity_feasible_results.json", "w"), indent=1)
print("done")
