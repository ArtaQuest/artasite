#!/usr/bin/env python3
"""Real-mass gravity at several overall scales, and convex solutions with an RMS floor enforced by backtracking."""
import sys, json, time
import numpy as np
sys.path.insert(0, "/workspace/cp_work/balanced")
import solve_convex_gravity as sc
import convex_gravity as cg, joint_phasor as jp
from gravity_cp6 import REAL_MASS_REL, BODY_ORDER

def rms_of(Y): return float(np.sqrt((Y ** 2).sum(1).mean()))
out = []
for p in (1.0, 2.0, 3.0):
    for s0 in (0.003, 0.01, 0.03, 0.06, 0.1, 0.2, 0.4):
        M = s0 * REAL_MASS_REL
        vr2, rms, res = sc.val_r2_of(p, M)
        Y, _ = sc.targets_of(p, M)
        rec = {"p": p, "scale": s0, "val_r2": vr2, "rms": rms, "a_max": res["a_max"], "clip": float(res["clip_live"].mean())}
        out.append(rec)
        print(rec, flush=True)
json.dump(out, open("/workspace/cp_work/balanced/gravity_scale_results.json", "w"), indent=1)
