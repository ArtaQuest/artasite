#!/usr/bin/env python3
"""Joint phasor + face-head + balanced-classifier training on train, selection on validation."""
import json, sys, time
import numpy as np, torch
sys.path.insert(0, "/workspace/cp_work/balanced")
import joint_phasor as jp

t0 = time.time()
F_tr, F_va, F_te = jp.build_feats()
skf = jp.StratifiedKFold(5, shuffle=True, random_state=42)
folds = [(a, b) for a, b in skf.split(F_tr, jp.lbl_tr)]
tc = jp.TorchCP6()
E = np.load(jp.W / "learned_embedding/embeddings_128d_v2_multitask_trackB.npz")
Yva_tb = E["Y_va"].astype(float)
w_va = np.ones(len(Yva_tb))

def val_eval(params, alpha=100.0):
    """Fit ridge + balanced classifier on all train with given phasor targets; score validation."""
    P, beta, rsf, sso, pm = jp.params_from_dict(params)
    Y_all, geo = tc.targets(P, pm, beta, rsf, sso)
    Y = Y_all.numpy()
    Ytr, Yva = Y[jp.tr_mask], Y[jp.va_mask]
    Z = torch.as_tensor(F_tr); Zv = torch.as_tensor(F_va)
    fit = jp.wridge_fit(Z, torch.as_tensor(Ytr), torch.as_tensor(jp.w_tr), alpha)
    pv = jp.wridge_pred(Zv, fit).numpy()
    def r2(yt, yp): return 1 - np.sum((yt - yp) ** 2) / np.sum((yt - yt.mean(0)) ** 2)
    return {"val_r2": float(r2(Yva, pv)), "r6": float(geo[2]), "rms": float(np.sqrt((Y ** 2).sum(1).mean()))}, pv, Ytr, Yva

base, *_ = val_eval(jp.TB)
print("Track B fixed: val", base, flush=True)

results = {"trackB_fixed_val": base, "runs": []}
best = None
for lr in (3e-3, 1e-2):
    for pw in (0.002, 0.02):
        th = jp.PhasorTheta()
        jt = jp.JointTrainer(F_tr, jp.lbl_tr, jp.w_tr, folds, alpha=100.0)
        models, hist, b = jt.run(th, tc, steps=80, train_phasor=True, prior_w=pw, lr_phasor=lr)
        th.load_state_dict(b["state"])
        pd_ = th.to_params_dict()
        v, *_ = val_eval(pd_)
        rec = {"lr_phasor": lr, "prior_w": pw, "best_step": b["step"], "inner_cv_r2": b["score"],
               "inner_cv_r2_step0": hist[0]["inner_cv_r2"], "val": v, "params": pd_, "hist": hist}
        results["runs"].append(rec)
        json.dump(results, open(jp.OUT / "joint_phasor_results_partial.json", "w"), indent=1)
        print(f"lr={lr} prior={pw} best_step={b['step']} inner {hist[0]['inner_cv_r2']:+.5f}->{b['score']:+.5f} val R2={v['val_r2']:+.5f} rms={v['rms']:.4f} ({time.time()-t0:.0f}s)", flush=True)
        if best is None or v["val_r2"] > best["val"]["val_r2"]:
            best = rec
results["selected_joint"] = {k: best[k] for k in ("lr_phasor", "prior_w", "best_step", "inner_cv_r2", "val", "params")}
json.dump(results, open(jp.OUT / "joint_phasor_results.json", "w"), indent=1)
print("selected", results["selected_joint"]["val"])
