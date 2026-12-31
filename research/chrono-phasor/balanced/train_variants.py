#!/usr/bin/env python3
"""Joint gradient training of phasor parameters with the face ridge head and balanced classifier (train only),
for the free-weight phasor and the gravity phasor. Hyperparameters chosen on validation."""
from __future__ import annotations
import json, math, sys, time
import numpy as np
import torch

sys.path.insert(0, "/workspace/cp_work/balanced")
import joint_phasor as jp
from gravity_cp6 import GravityCP6, gravity_params, BODY_ORDER, PLUTO_IDX
import variable_peaks as vp

DT = jp.DT
TB = jp.TB
PM = TB["astro"]["pluto_mode"]; SSO = int(TB["smoothstep_order"])


def inv_sig(u):
    u = min(max(u, 1e-4), 1 - 1e-4); return math.log(u / (1 - u))


def box(raw, lo, hi):
    return lo + (hi - lo) * torch.sigmoid(raw)


class FreeTheta(jp.PhasorTheta):
    kind = "free"


class GravityTheta(torch.nn.Module):
    """Learned-mass gravity phasor: w_b = exp(log_mass_b) / r_b^p."""
    kind = "gravity"
    SPEC = {  # name: (lo, hi, init)
        "p": (1.0, 3.0, 2.0),
        "phase_swing_deg": (0.0, 22.0, TB["astro"]["phase_swing_deg"]),
        "dignity_strength": (0.0, 0.90, TB["astro"]["dignity_strength"]),
        "venus_radial_eps": (0.01, 0.25, TB["astro"]["venus_radial_eps"]),
        "beta": (0.05, 0.90, TB["beta"]),
        "radial_span_frac": (0.05, 0.95, TB["radial_span_frac"]),
    }

    def __init__(self, init=None, fixed_p=None, scale=0.03):
        super().__init__()
        self.fixed_p = fixed_p
        spec = dict(self.SPEC)
        if init:
            for k, v in init.items():
                if k in spec:
                    lo, hi, _ = spec[k]; spec[k] = (lo, hi, v)
        self.spec = spec
        self.raw = torch.nn.ParameterDict({k: torch.nn.Parameter(torch.tensor(inv_sig((v - lo) / (hi - lo)), dtype=DT)) for k, (lo, hi, v) in spec.items()})
        from gravity_cp6 import REAL_MASS_REL
        lm0 = np.log(scale * REAL_MASS_REL)
        if init and "log_mass" in init:
            lm = init["log_mass"]
            lm0 = np.array([lm[b] for b in BODY_ORDER]) if isinstance(lm, dict) else np.asarray(lm, float)
        self.log_mass = torch.nn.Parameter(torch.tensor(lm0, dtype=DT))
        self.log_mass0 = torch.tensor(lm0, dtype=DT)
        self.init_raw = {k: v.detach().clone() for k, v in self.raw.items()}

    def values(self):
        P = {k: box(self.raw[k], self.spec[k][0], self.spec[k][1]) for k in self.spec}
        if self.fixed_p is not None:
            P["p"] = torch.tensor(float(self.fixed_p), dtype=DT)
        P["log_mass"] = self.log_mass
        return P

    def prior(self):
        # mild L2 on log-mass toward the real-mass initialization; weak pull on shape params
        s = torch.sum((self.log_mass - self.log_mass0) ** 2)
        for k in self.spec:
            s = s + 0.1 * (self.raw[k] - self.init_raw[k]) ** 2
        return s

    def to_params_dict(self):
        P = self.values()
        d = {k: float(P[k].detach()) for k in self.spec}
        d["p"] = float(P["p"].detach())
        d["log_mass"] = {b: float(self.log_mass.detach()[i]) for i, b in enumerate(BODY_ORDER)}
        d["pluto_mode"] = PM; d["smoothstep_order"] = SSO
        d["fixed_p"] = self.fixed_p
        return d


def guard_penalty_generic(tc, P, pluto_mode, sso):
    a_max, r_out, r6 = tc.geometry(P, pluto_mode)
    beta = P["beta"]; rsf = P["radial_span_frac"]
    a_max = torch.as_tensor(a_max, dtype=DT); r6 = torch.as_tensor(r6, dtype=DT)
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
    h6 = 1.0 / (1.0 + 3.0 ** sso)
    margin = m_net - d_max * h6
    pen = torch.relu(0.002 - margin) ** 2 * 1e3 + torch.relu(a_max - 0.98 * r6) ** 2 * 1e3 + torch.relu(r_inner - 0.98) ** 2 * 1e3
    return pen, margin


class Trainer:
    def __init__(self, F, lbl, w, folds, tc, alpha=100.0, seed=0):
        self.F = torch.as_tensor(F, dtype=DT)
        self.lbl = torch.as_tensor(lbl - 1, dtype=torch.long)
        self.w = torch.as_tensor(w, dtype=DT)
        self.folds = folds; self.tc = tc; self.alpha = alpha; self.seed = seed
        self.tr_idx = torch.as_tensor(np.where(jp.tr_mask)[0])

    def inner_r2(self, theta):
        P = theta.values()
        Y_all, _ = self.tc.targets(P, PM, P["beta"], P["radial_span_frac"], SSO)
        Y = Y_all[self.tr_idx]
        r2s = []
        for ti, vi in self.folds:
            fit = jp.wridge_fit(self.F[ti], Y[ti], self.w[ti], self.alpha)
            r2s.append(jp.r2_t(Y[vi], jp.wridge_pred(self.F[vi], fit), self.w[vi]))
        return torch.stack(r2s).mean(), Y, P

    def run(self, theta, steps=80, lr_cls=5e-3, lr_phasor=1e-2, prior_w=0.002, log=False):
        torch.manual_seed(self.seed)
        models = [jp.FaceModel(self.F.shape[1]) for _ in self.folds]
        opt_cls = torch.optim.Adam([p for m in models for p in m.parameters()], lr=lr_cls, weight_decay=1e-3)
        opt_ph = torch.optim.Adam(theta.parameters(), lr=lr_phasor)
        prior = torch.as_tensor(jp.cnt[1:] / jp.cnt[1:].sum(), dtype=DT)
        hist = []; best = {"score": -1e9}
        for st in range(steps + 1):
            with torch.no_grad():
                r2cv, Y, P = self.inner_r2(theta)
                bacc = float(torch.stack([jp.balanced_acc_t(models[fi].cls(self.F[vi]), self.lbl[vi]) for fi, (ti, vi) in enumerate(self.folds)]).mean())
                rms = float(torch.sqrt((Y ** 2).sum(1).mean()))
            hist.append({"step": st, "inner_cv_r2": float(r2cv), "inner_cv_bal_acc": bacc, "rms": rms})
            if float(r2cv) > best["score"]:
                best = {"score": float(r2cv), "state": {k: v.detach().clone() for k, v in theta.state_dict().items()}, "step": st,
                        "cls": [{k: v.detach().clone() for k, v in m.state_dict().items()} for m in models], "bal_acc": bacc}
            if log and (st % 10 == 0 or st == steps):
                print(f"    step{st:03d} inner CV R2={float(r2cv):+.5f} inner bal-acc={bacc:.4f} rms={rms:.4f}", flush=True)
            if st == steps:
                break
            opt_cls.zero_grad()
            ce = sum(jp.balanced_softmax_loss(models[fi].cls(self.F[ti]), self.lbl[ti], prior) for fi, (ti, vi) in enumerate(self.folds)) / len(self.folds)
            ce.backward(); opt_cls.step()
            opt_ph.zero_grad()
            r2cv, Y, P = self.inner_r2(theta)
            rms_t = torch.sqrt((Y ** 2).sum(1).mean())
            pen, margin = guard_penalty_generic(self.tc, P, PM, SSO)
            loss = -r2cv + 5.0e4 * torch.relu(0.805 - rms_t) ** 2 + pen + prior_w * theta.prior()
            loss.backward(); opt_ph.step()
        return models, hist, best
