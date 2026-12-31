#!/usr/bin/env python3
"""Gravity-based CP-6 phasor with learned body masses.

    w_b(t) = M_tilde_b / r_b(t)^p
with learned positive masses M_tilde_b (log-parameterized), initialized at the real mass M_b / M_sun times a
common scale, and real geocentric distances r_b(t) (AU) from the ephemeris at the 09:00 local birth time.
p in [1, 3]: p=1 potential (GM/r), p=2 Newtonian force, p=3 tidal. No compression exponent, no separate
global scale (absorbed by the masses), no per-body correction.
Directions unchanged: each outer body pulls toward the angle of the number it rules (Chaldean); Venus pulls
inward toward the centre disc. Dignity and phase swing keep the aligned-Chaldean form (bounded, Track B init).
"""
from __future__ import annotations
from pathlib import Path
import math, sys
import numpy as np
import torch

sys.path.insert(0, str(Path(__file__).resolve().parent))
from torch_cp6 import TorchCP6, DT, BODY_ORDER, PLUTO_IDX, cpe

_MASS = np.array([cpe.MASS_KG[b] for b in BODY_ORDER])
_MSUN = cpe.MASS_KG["Sun"]
_MIND = np.array([cpe.MIN_DIST_AU[b] for b in BODY_ORDER])
REAL_MASS_REL = _MASS / _MSUN  # Sun = 1


class GravityCP6(TorchCP6):
    def __init__(self, cache="/workspace/cp_work/phasor_tuning/ephemeris_cache.npz", extra=None,
                 dist_logs="/workspace/cp_work/balanced/dist_logs.npz"):
        super().__init__(cache=cache, extra=extra)
        L = np.load(dist_logs)
        self.live_log_r = torch.as_tensor(L["live"], dtype=DT)
        self.noon_log_r = torch.as_tensor(L["noon"], dtype=DT)
        self.cal_log_r = torch.as_tensor(L["cal"], dtype=DT)
        if extra is not None:
            self.test_live_log_r = torch.as_tensor(L["test_live"], dtype=DT)
            self.noon_log_r = torch.as_tensor(L["test_noon"], dtype=DT)

    def _weights(self, g, P, pluto_mode):
        p = P["p"]
        logr = getattr(self, f"{g}_log_r")
        m = P["log_mass"]
        if pluto_mode == "zero":
            mask = torch.ones(len(BODY_ORDER), dtype=DT); mask[PLUTO_IDX] = 0.0
        w = torch.exp(m[:, None] - p * logr)
        if pluto_mode == "zero":
            w = w * mask[:, None]
        dignity = 1.0 + P["dignity_strength"] * getattr(self, f"{g}_cos_d")
        w = w * dignity
        delta = (P["phase_swing_deg"] * math.pi / 180.0) * getattr(self, f"{g}_sin_d")
        return w, delta

    def geometry(self, P, pluto_mode):
        pf = float(P["p"].detach()) if torch.is_tensor(P["p"]) else float(P["p"])
        m = P["log_mass"].detach().numpy() if torch.is_tensor(P["log_mass"]) else np.asarray(P["log_mass"])
        dig = P["dignity_strength"]
        dig_max = 1.0 + float(dig.detach() if torch.is_tensor(dig) else dig)
        a_max = 0.0
        for i in range(len(BODY_ORDER)):
            if BODY_ORDER[i] == "Pluto" and pluto_mode == "zero":
                continue
            a_max += math.exp(float(m[i])) / _MIND[i] ** pf * dig_max
        r_out = 1.0 + a_max
        r6 = r_out / 3.0
        return a_max, r_out, r6


def gravity_params(d, requires_grad=False):
    """d: dict with p, log_mass (list or dict), phase_swing_deg, dignity_strength, venus_radial_eps."""
    lm = d["log_mass"]
    if isinstance(lm, dict):
        lm = [lm[b] for b in BODY_ORDER]
    tt = lambda v: torch.tensor(float(v), dtype=DT, requires_grad=requires_grad)
    return {"p": tt(d["p"]), "log_mass": torch.tensor(np.asarray(lm, float), dtype=DT, requires_grad=requires_grad),
            "phase_swing_deg": tt(d["phase_swing_deg"]), "dignity_strength": tt(d["dignity_strength"]),
            "venus_radial_eps": tt(d["venus_radial_eps"])}
