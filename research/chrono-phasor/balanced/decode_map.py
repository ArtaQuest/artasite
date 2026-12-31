#!/usr/bin/env python3
"""Compare position mappings for the balanced decoded class on validation (nested outer-fold batches)."""
import json, sys
import numpy as np
from sklearn.model_selection import StratifiedKFold
sys.path.insert(0, "/workspace/cp_work/balanced")
import decode_lib as dl, eval_balanced as eb
R6 = 0.3448757916811889
d = eb.load_all(); tr, va = d["train"], d["val"]
means = np.stack([tr["Y"][tr["lbl"] == k].mean(0) for k in range(1, 10)])
ptr = tr["sig_oof"]
Sg = dl.gauss_scores(ptr, tr["lbl"], va["stack"])
outer = list(StratifiedKFold(5, shuffle=True, random_state=7).split(va["X"], va["lbl"]))
pred = np.zeros(len(Sg), int)
for _, oi in outer:
    pred[oi] = dl.quota_assign(Sg[oi])

def shrink(reg, a):
    return a * reg + (1 - a) * tr["Y"].mean(0)

out = {}
for mode in ("class_mean", "regress_projected"):
    pos = dl.map_to_positions(pred, mode, means, reg=va["stack"], r6=R6)
    out[mode] = dl.summary(pred, pos, va["lbl"], va["Y"], R6)
# blend: move from regression toward class mean by fraction t, then project into region
for t in (0.0, 0.1, 0.25, 0.5, 0.75):
    pos = (1 - t) * va["stack"] + t * means[pred - 1]
    pos = np.stack([dl.project_into_region(pos[i], int(pred[i]), R6) for i in range(len(pos))])
    out[f"blend_t{t}_projected"] = dl.summary(pred, pos, va["lbl"], va["Y"], R6)
# radial placement at class-conditional median radius along sector centre
for t in (0.0, 0.25, 0.5):
    pass
for k, s in out.items():
    print(f"{k:28s} decR2={s['decoded_r2']:+.4f} bal={s['balanced_accuracy']:.4f} derived_match={s['derived_class_matches_decoded']:.3f} minshare={s['min_class_share']:.3f}")
json.dump(out, open(eb.OUT / "decode_map_results.json", "w"), indent=1)
