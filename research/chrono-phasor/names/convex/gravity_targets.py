#!/usr/bin/env python3
"""Gravity phasor targets (learned masses, w_b = M_b / r_b^p) for train+val and for the held-out test grid.

Reuses the copied convex_gravity.assemble for train+val and mirrors it for the test grid
(test_ephemeris.npz + dist_logs test arrays). Read-only use of /workspace/cp_work/balanced assets.
"""
from __future__ import annotations
import sys
from pathlib import Path
import numpy as np
import torch

sys.path.insert(0, str(Path(__file__).resolve().parent))
import convex_gravity as cg
from gravity_cp6 import GravityCP6, BODY_ORDER
from torch_cp6 import _noon_carrier, DOMICILE_RAD, DT, vp
from torch_cp6_ext import make_with_test

SSO = cg.SSO


class GravityAll(cg.GravityLinear):
    def __init__(self):
        super().__init__()
        L = np.load("/workspace/cp_work/balanced/dist_logs.npz")
        E = dict(np.load("/workspace/cp_work/balanced/test_ephemeris.npz"))
        self.log_r["test_live"] = L["test_live"]
        self.log_r["test_noon"] = L["test_noon"]
        t = lambda a: torch.as_tensor(np.asarray(a), dtype=DT)
        self.g.test_live_cos_d = t(np.cos(E["test_live_lons"] - DOMICILE_RAD[:, None]))
        self.g.test_live_sin_d = t(np.sin(E["test_live_lons"] - DOMICILE_RAD[:, None]))
        self.g.test_noon_cos_d = t(np.cos(E["noon_lons"] - DOMICILE_RAD[:, None]))
        self.g.test_noon_sin_d = t(np.sin(E["noon_lons"] - DOMICILE_RAD[:, None]))
        zn = _noon_carrier(E["k_noons"]); r = np.abs(zn)
        self.g.test_noon_r, self.g.test_noon_ux, self.g.test_noon_uy = r, np.where(r > 1e-12, zn.real / np.maximum(r, 1e-12), 0.0), np.where(r > 1e-12, zn.imag / np.maximum(r, 1e-12), 0.0)
        self.test_k = torch.as_tensor(E["k_noons"].astype(np.int64))
        self.test_idx0 = E["idx0"].astype(np.int64); self.test_idx1 = E["idx1"].astype(np.int64)
        self.test_h = vp.rational_smoothstep(E["s_frac"], order=SSO)
        self.test_torch = make_with_test()

    def assemble_test(self, p, M, swing, dig, beta, rsf):
        a_max = float(np.sum([M[b] * self.astro_upper(p, dig)[b] for b in cg.ACTIVE]))
        r6 = (1 + a_max) / 3
        # calibration stats identical to train+val (same 1900-2030 noon calibration grid)
        Gc, vc, pc = self.coefs("cal", p, swing, dig)
        zc = (self.g.cal_r * (self.g.cal_ux + 1j * self.g.cal_uy)).numpy()
        ic = np.zeros(len(zc), complex)
        for b in cg.NONVEN:
            if b in cg.ACTIVE:
                ic += M[b] * Gc[b]
        vcal, _ = cg.venus_vec(vc, pc, M[cg.VEN], zc)
        ic += vcal
        stats = (ic.real.mean(), ic.imag.mean(), max(ic.real.std(), 1e-9), max(ic.imag.std(), 1e-9))
        Gn, vn, pn = self.coefs("test_noon", p, swing, dig)
        zn = self.g.test_noon_r * (self.g.test_noon_ux + 1j * self.g.test_noon_uy)
        inn = np.zeros(len(zn), complex)
        for b in cg.NONVEN:
            if b in cg.ACTIVE:
                inn += M[b] * Gn[b]
        vnoon, clip_noon = cg.venus_vec(vn, pn, M[cg.VEN], zn)
        inn += vnoon
        px, py = self.g.peaks(torch.as_tensor(inn.real), torch.as_tensor(inn.imag), self.test_k, a_max, r6, beta, rsf,
                              tuple(torch.tensor(float(s)) for s in stats))
        pk = px.numpy() + 1j * py.numpy()
        h = self.test_h
        z_num = (1 - h) * pk[self.test_idx0] + h * pk[self.test_idx1]
        Gl, vl, pl = self.coefs("test_live", p, swing, dig)
        za = np.zeros(len(z_num), complex)
        for b in cg.NONVEN:
            if b in cg.ACTIVE:
                za += M[b] * Gl[b]
        vl_vec, clip_live = cg.venus_vec(vl, pl, M[cg.VEN], z_num)
        za += vl_vec
        y = z_num + za
        return {"y": y, "z_num": z_num, "a_max": a_max, "r6": r6, "clip_live": clip_live, "clip_noon": clip_noon}

    def targets(self, p, M, swing, dig, beta, rsf):
        """Returns Y_trainval (29664, 2), Y_test (2385, 2), info."""
        r = cg.assemble(self, p, M, swing, dig, beta, rsf)
        rt = self.assemble_test(p, M, swing, dig, beta, rsf)
        Ytv = np.column_stack([r["y"].real, r["y"].imag])
        Yte = np.column_stack([rt["y"].real, rt["y"].imag])
        info = dict(a_max=r["a_max"], r6=r["r6"], clip_live=float(np.mean(np.r_[r["clip_live"], rt["clip_live"]])),
                    clip_noon=float(np.mean(np.r_[r["clip_noon"], rt["clip_noon"]])))
        return Ytv, Yte, info
