#!/usr/bin/env python3
"""Joint gradient training of the CP-6 phasor parameters together with the face embedding head
and a class-balanced 9-way classifier, strictly on train (5-fold CV), with CP-0 guardrails.

Face side (per fold, train-fold only): per-backbone PCA (64 comps) of the 6 frozen backbones,
then a shared linear neck 384 -> 128 (the embedding) with
  - a 2D regression head (exact weighted ridge refit at every step, differentiable in the targets), and
  - a class-balanced 9-way linear classifier (balanced softmax / logit adjustment), trained by gradient descent.
Phasor side: body multipliers (10), A_astro, gamma, phase swing, dignity, Venus eps, beta, radial span,
bounded around Track B by smooth box maps, with an L2 prior toward Track B, a target-RMS floor (>= 0.805),
and differentiable penalties for the analytic CP-0 guardrails (h* >= 6 h, margins).
Objective on inner-fold held-out train persons:  CV 2D R^2  +  lambda_cls * (balanced accuracy - 1/9).
The classifier labels are fixed by day-of-month numerology, so the phasor gradient flows through the 2D term.
"""
from __future__ import annotations
import json, math, sys, time
from pathlib import Path
import numpy as np
import torch
from sklearn.decomposition import PCA
from sklearn.model_selection import StratifiedKFold

sys.path.insert(0, str(Path(__file__).resolve().parent))
sys.path.insert(0, "/workspace/cp_work/phasor_tuning")
from torch_cp6 import TorchCP6, params_from_dict, BODY_ORDER, DT
import variable_peaks as vp

torch.set_num_threads(8)
W = Path("/workspace/cp_work")
OUT = W / "balanced"
D = np.load(W / "cache/person_data.npz")
va_mask = D["p_is_val"].astype(bool); tr_mask = ~va_mask
BB = ["siglip2-so400m", "dinov2-large-reg", "eva02-large", "convnextv2-large", "buffalo_l", "adaface_ir101"]
lbl_tr = D["p_lbl"][tr_mask].astype(int)
cnt = np.bincount(lbl_tr, minlength=10)
w_tr = np.array([len(lbl_tr) / (9.0 * cnt[c]) for c in lbl_tr])
TB = json.loads((W / "phasor_tuning/winning_phasor_params.json").read_text())["params"]

# ---------------- bounds (smooth box maps) ----------------
tb_mult = np.array([TB["astro"]["body_multipliers"][b] for b in BODY_ORDER])
SPEC = {  # name: (lo, hi, trackB value)
    "A_astro": (0.02, 0.25, TB["astro"]["A_astro"]),
    "gamma": (0.02, 0.60, TB["astro"]["gamma"]),
    "phase_swing_deg": (0.0, 22.0, TB["astro"]["phase_swing_deg"]),
    "dignity_strength": (0.0, 0.90, TB["astro"]["dignity_strength"]),
    "venus_radial_eps": (0.01, 0.25, TB["astro"]["venus_radial_eps"]),
    "beta": (0.05, 0.90, TB["beta"]),
    "radial_span_frac": (0.05, 0.95, TB["radial_span_frac"]),
}
M_LO, M_HI = 0.05, 8.0
PM = TB["astro"]["pluto_mode"]; SSO = int(TB["smoothstep_order"])

def inv_sig(u):
    u = min(max(u, 1e-4), 1 - 1e-4); return math.log(u / (1 - u))

class PhasorTheta(torch.nn.Module):
    def __init__(self):
        super().__init__()
        self.raw_m = torch.nn.Parameter(torch.tensor([inv_sig((m - M_LO) / (M_HI - M_LO)) for m in tb_mult], dtype=DT))
        self.raw = torch.nn.ParameterDict({k: torch.nn.Parameter(torch.tensor(inv_sig((v - lo) / (hi - lo)), dtype=DT)) for k, (lo, hi, v) in SPEC.items()})
        self.m0 = torch.tensor([inv_sig((m - M_LO) / (M_HI - M_LO)) for m in tb_mult], dtype=DT)
        self.r0 = {k: inv_sig((v - lo) / (hi - lo)) for k, (lo, hi, v) in SPEC.items()}

    def values(self):
        mults = M_LO + (M_HI - M_LO) * torch.sigmoid(self.raw_m)
        P = {k: SPEC[k][0] + (SPEC[k][1] - SPEC[k][0]) * torch.sigmoid(self.raw[k]) for k in SPEC}
        P["mults"] = mults
        return P

    def prior(self):
        s = torch.sum((self.raw_m - self.m0) ** 2)
        for k in SPEC:
            s = s + (self.raw[k] - self.r0[k]) ** 2
        return s

    def to_params_dict(self):
        P = self.values()
        ap = dict(TB["astro"])
        ap["body_multipliers"] = {b: float(P["mults"][i].detach()) for i, b in enumerate(BODY_ORDER)}
        for k in ("A_astro", "gamma", "phase_swing_deg", "dignity_strength", "venus_radial_eps"):
            ap[k] = float(P[k].detach())
        return {"astro": ap, "beta": float(P["beta"].detach()), "radial_span_frac": float(P["radial_span_frac"].detach()), "smoothstep_order": SSO}


def guard_penalty(tc, P):
    a_max, r_out, r6 = tc.geometry(P, PM)
    beta = P["beta"]; rsf = P["radial_span_frac"]
    r_inner = r6 + a_max
    r_min = 1.0 - rsf * (1.0 - r_inner)
    m6 = (1.0 - beta) * (r6 - a_max)
    mrad = r_min - r_inner
    ang = torch.asin(torch.clamp(a_max / r_min, max=0.9999))
    dth = beta * (vp.SECTOR_HALF_ANGLE_RAD - ang)
    mray = r_min * torch.sin(vp.SECTOR_HALF_ANGLE_RAD - dth) - a_max
    m_net = torch.min(torch.min(m6, mrad), mray)
    dth2 = beta * (vp.SECTOR_HALF_ANGLE_RAD - torch.asin(torch.clamp(a_max, max=0.9999)))
    d_max = torch.zeros((), dtype=DT)
    r6_max = beta * (r6 - a_max)
    for k0, k1 in vp.GREGORIAN_TRANSITIONS:
        if k0 == 6 or k1 == 6:
            dp = 1.0 + r6_max
        else:
            a0 = math.radians(vp.cpe.TARGET_ANGLES_DEG[k0]); a1 = math.radians(vp.cpe.TARGET_ANGLES_DEG[k1])
            diff = abs(((a1 - a0 + math.pi) % (2 * math.pi)) - math.pi)
            dp = 2.0 * torch.sin(0.5 * torch.clamp(diff + 2.0 * dth2, max=math.pi))
        d_max = torch.maximum(d_max, dp)
    h6 = 1.0 / (1.0 + 3.0 ** SSO)
    margin = m_net - d_max * h6
    pen = torch.relu(0.002 - margin) ** 2 * 1e3 + torch.relu(a_max - 0.98 * r6) ** 2 * 1e3 + torch.relu(r_inner - 0.98) ** 2 * 1e3
    return pen, margin, a_max, r6


# ---------------- face features: per-backbone PCA fit on train only ----------------
def build_feats(n_comp=64):
    f = OUT / f"feats_pca{n_comp}.npz"
    if f.exists():
        z = np.load(f); return z["F_tr"], z["F_va"], z["F_te"]
    T = np.load(OUT / "test_person_frozen_emb.npz")
    Ftr, Fva, Fte = [], [], []
    for b in BB:
        X = np.nan_to_num(D[f"emb_{b}"].astype(np.float64))
        p = PCA(n_components=n_comp, random_state=0).fit(X[tr_mask])
        Ftr.append(p.transform(X[tr_mask])); Fva.append(p.transform(X[va_mask]))
        Fte.append(p.transform(np.nan_to_num(T[f"emb_{b}"].astype(np.float64))))
    Ftr, Fva, Fte = np.concatenate(Ftr, 1), np.concatenate(Fva, 1), np.concatenate(Fte, 1)
    np.savez(f, F_tr=Ftr, F_va=Fva, F_te=Fte)
    return Ftr, Fva, Fte


# ---------------- face model: fixed PCA embedding + ridge head + balanced linear classifier ----------------
class FaceModel(torch.nn.Module):
    """Embedding = fixed per-backbone PCA features (train-fitted). Heads: exact weighted ridge (2D) and
    a class-balanced linear 9-way classifier trained by gradient descent."""

    def __init__(self, d_in=384):
        super().__init__()
        self.cls = torch.nn.Linear(d_in, 9, dtype=DT)

    def embed(self, F):
        return F


def wridge_fit(Z, Y, w, alpha):
    sw = torch.sqrt(w)
    W1 = w.sum()
    mx = (w[:, None] * Z).sum(0) / W1
    my = (w[:, None] * Y).sum(0) / W1
    Zc = sw[:, None] * (Z - mx)
    Yc = sw[:, None] * (Y - my)
    A = Zc.T @ Zc + alpha * torch.eye(Z.shape[1], dtype=DT)
    Wm = torch.linalg.solve(A, Zc.T @ Yc)
    return mx, my, Wm


def wridge_pred(Z, fit):
    mx, my, Wm = fit
    return (Z - mx) @ Wm + my


def r2_t(Y, P, w=None):
    if w is None:
        w = torch.ones(len(Y), dtype=DT)
    mu = (w[:, None] * Y).sum(0) / w.sum()
    return 1.0 - (w[:, None] * (Y - P) ** 2).sum() / torch.clamp((w[:, None] * (Y - mu) ** 2).sum(), min=1e-12)


def balanced_softmax_loss(logits, y, prior):
    return torch.nn.functional.cross_entropy(logits + torch.log(prior)[None, :], y)


def balanced_acc_t(logits, y):
    p = logits.argmax(1)
    return torch.stack([(p[y == k] == k).double().mean() for k in range(9)]).mean()


class JointTrainer:
    """Inner CV inside train. Classifier trained by GD on inner-train folds; ridge head refit exactly;
    phasor parameters updated by gradient ascent on inner held-out weighted 2D R^2 with guard penalties."""

    def __init__(self, F, lbl, w, folds, alpha=100.0, seed=0):
        self.F = torch.as_tensor(F, dtype=DT)
        self.lbl = torch.as_tensor(lbl - 1, dtype=torch.long)
        self.w = torch.as_tensor(w, dtype=DT)
        self.folds = folds
        self.alpha = alpha
        self.seed = seed
        self.tr_idx = torch.as_tensor(np.where(tr_mask)[0])

    def targets_train(self, tc, theta):
        P = theta.values()
        Y_all, geo = tc.targets(P, PM, P["beta"], P["radial_span_frac"], SSO)
        return Y_all[self.tr_idx], P

    def inner_r2(self, tc, theta):
        Y, P = self.targets_train(tc, theta)
        r2s = []
        for ti, vi in self.folds:
            fit = wridge_fit(self.F[ti], Y[ti], self.w[ti], self.alpha)
            r2s.append(r2_t(Y[vi], wridge_pred(self.F[vi], fit), self.w[vi]))
        return torch.stack(r2s).mean(), Y, P

    def run(self, theta, tc, steps=60, lr_cls=5e-3, lr_phasor=3e-2, prior_w=0.01, train_phasor=True, log=False):
        torch.manual_seed(self.seed)
        models = [FaceModel(self.F.shape[1]) for _ in self.folds]
        opt_cls = torch.optim.Adam([p for m in models for p in m.parameters()], lr=lr_cls, weight_decay=1e-3)
        opt_ph = torch.optim.Adam(theta.parameters(), lr=lr_phasor)
        prior = torch.as_tensor(cnt[1:] / cnt[1:].sum(), dtype=DT)
        hist = []
        best = {"score": -1e9, "state": None, "step": -1}
        for st in range(steps + 1):
            with torch.no_grad():
                r2cv, Y, P = self.inner_r2(tc, theta)
                bacc = float(torch.stack([balanced_acc_t(models[fi].cls(self.F[vi]), self.lbl[vi]) for fi, (ti, vi) in enumerate(self.folds)]).mean())
                rms = float(torch.sqrt((Y ** 2).sum(1).mean()))
            hist.append({"step": st, "inner_cv_r2": float(r2cv), "inner_cv_bal_acc": bacc, "rms": rms})
            if float(r2cv) > best["score"]:
                best = {"score": float(r2cv), "state": {k: v.detach().clone() for k, v in theta.state_dict().items()}, "step": st,
                        "cls": [{k: v.detach().clone() for k, v in m.state_dict().items()} for m in models]}
            if log and (st % 10 == 0 or st == steps):
                print(f"  step{st:03d} inner CV R2={float(r2cv):+.5f} inner bal-acc={bacc:.4f} rms={rms:.4f}", flush=True)
            if st == steps:
                break
            # classifier gradient step (balanced softmax)
            opt_cls.zero_grad()
            ce = sum(balanced_softmax_loss(models[fi].cls(self.F[ti]), self.lbl[ti], prior) for fi, (ti, vi) in enumerate(self.folds)) / len(self.folds)
            ce.backward()
            opt_cls.step()
            # phasor gradient step
            if train_phasor:
                opt_ph.zero_grad()
                r2cv, Y, P = self.inner_r2(tc, theta)
                rms_t = torch.sqrt((Y ** 2).sum(1).mean())
                pen, margin, a_max, r6 = guard_penalty(tc, P)
                loss = -r2cv + 5.0e4 * torch.relu(0.805 - rms_t) ** 2 + pen + prior_w * theta.prior()
                loss.backward()
                opt_ph.step()
        return models, hist, best
