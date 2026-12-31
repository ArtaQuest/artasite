#!/usr/bin/env python3
"""Convex (cvxpy) solve for the learned-mass gravity phasor weights, with sequential convex programming
over the nonlinear daily-peak / noon-interference mapping.

For fixed p and fixed angle terms, the live astro term is linear in the masses M_b >= 0:
    z_astro_i = sum_b M_b * g_ib,  g_ib = r_b(t_i)^-p * dignity_ib * exp(i * angle_ib)
(Venus: inward pull, linear while its clip is inactive). Targets y_i(M) = z_num_i + z_astro_i(M).
Objective: class-balanced cross-fitted unpredictable part sum_i w_i || y_i - P_fold(y)_i ||^2, with P the
ridge hat map of the frozen face features fitted on the other folds of train (a person's own target is
never used to predict itself). Plus a mild L2 prior on M toward the real-mass initialization.
Constraints: M >= 0; normalization sum_b M_b mean_i |g_ib| = c (rules out M = 0); linear CP-0 bound
sum_b M_b max_t |g_ib^upper| <= a_max_cap (a_max_cap = largest a_max with h* >= 6 h and the geometry valid);
Venus clip inactive: M_Venus * coef_i <= |z_num_i| for all i.
"""
from __future__ import annotations
from pathlib import Path
import json, math, sys, time
import numpy as np
import torch
import cvxpy as cp
from sklearn.model_selection import StratifiedKFold

sys.path.insert(0, str(Path(__file__).resolve().parent))
import joint_phasor as jp
from gravity_cp6 import GravityCP6, REAL_MASS_REL, BODY_ORDER, PLUTO_IDX
import variable_peaks as vp

DT = jp.DT
TB = jp.TB
PM = TB["astro"]["pluto_mode"]; SSO = int(TB["smoothstep_order"])
VEN = BODY_ORDER.index("Venus")
NONVEN = [i for i in range(len(BODY_ORDER)) if i != VEN]
ACTIVE = [i for i in range(len(BODY_ORDER)) if not (BODY_ORDER[i] == "Pluto" and PM == "zero")]


def a_max_cap(beta, rsf, sso=SSO, margin_min=0.002):
    lo, hi = 1e-5, 0.32
    for _ in range(60):
        mid = 0.5 * (lo + hi)
        r6 = (1.0 + mid) / 3.0
        win = vp.derive_guaranteed_half_window_analytic(mid, r6, beta=beta, radial_span_frac=rsf, smoothstep_order=sso)
        ok = win["guaranteed_half_window_hours"] >= 6.0 and win["analytic_6h_net_margin"] > margin_min and mid < r6 * 0.99 and r6 + mid < 0.99
        if ok:
            lo = mid
        else:
            hi = mid
    return lo


class GravityLinear:
    """Builds per-body linear coefficients of the gravity astro term."""

    def __init__(self):
        self.g = GravityCP6()
        self.C = self.g.C
        L = np.load("/workspace/cp_work/balanced/dist_logs.npz")
        self.log_r = {"live": L["live"], "noon": L["noon"], "cal": L["cal"]}
        self.tb = TB

    def coefs(self, grid, p, swing, dig):
        """Return (10, N) complex coefficients g_b for non-Venus bodies; Venus returned separately as magnitude coef."""
        logr = self.log_r[grid]
        cosd = getattr(self.g, f"{grid}_cos_d").numpy()
        sind = getattr(self.g, f"{grid}_sin_d").numpy()
        base = np.exp(-p * logr) * (1.0 + dig * cosd)
        delta = math.radians(swing) * sind
        from torch_cp6 import BODY_THETA_RAD
        ang = BODY_THETA_RAD[:, None] + delta
        G = base * np.exp(1j * ang)
        ven_mag = base[VEN]
        ven_phase = np.exp(1j * delta[VEN])
        return G, ven_mag, ven_phase

    def astro_upper(self, p, dig):
        from gravity_cp6 import _MIND
        return (1.0 + dig) / _MIND ** p


def venus_vec(ven_mag, ven_phase, M_v, z_num):
    r = np.abs(z_num)
    eps = VEN_EPS
    env = r / np.sqrt(r * r + eps * eps)
    mag = np.minimum(M_v * ven_mag * env, r)
    unit = np.where(r > 1e-12, z_num / np.maximum(r, 1e-12), 0)
    return -mag * unit * ven_phase, (M_v * ven_mag * env > r + 1e-15)


VEN_EPS = float(TB["astro"]["venus_radial_eps"])


def assemble(gl: GravityLinear, p, M, swing, dig, beta, rsf, znum_fixed=None):
    """Compute targets for train+val with masses M. Returns dict with y, z_num, clip flags, and per-body live coefficients."""
    a_max = float(np.sum([M[b] * gl.astro_upper(p, dig)[b] for b in ACTIVE]))
    r6 = (1 + a_max) / 3
    # calibration stats on 1900-2030 noons
    Gc, vc, pc = gl.coefs("cal", p, swing, dig)
    zc = (gl.g.cal_r * (gl.g.cal_ux + 1j * gl.g.cal_uy)).numpy()
    ic = np.zeros(len(zc), complex)
    for b in NONVEN:
        if b in ACTIVE:
            ic += M[b] * Gc[b]
    vcal, _ = venus_vec(vc, pc, M[VEN], zc)
    ic += vcal
    stats = (ic.real.mean(), ic.imag.mean(), max(ic.real.std(), 1e-9), max(ic.imag.std(), 1e-9))
    # noon peaks
    Gn, vn, pn = gl.coefs("noon", p, swing, dig)
    zn = (gl.g.noon_r * (gl.g.noon_ux + 1j * gl.g.noon_uy)).numpy()
    inn = np.zeros(len(zn), complex)
    for b in NONVEN:
        if b in ACTIVE:
            inn += M[b] * Gn[b]
    vnoon, clip_noon = venus_vec(vn, pn, M[VEN], zn)
    inn += vnoon
    px, py = gl.g.peaks(torch.as_tensor(inn.real), torch.as_tensor(inn.imag), gl.g.k_noons, a_max, r6, beta, rsf,
                        tuple(torch.tensor(float(s)) for s in stats))
    pk = px.numpy() + 1j * py.numpy()
    h = gl.g.h[SSO].numpy()
    z_num = (1 - h) * pk[gl.g.idx0] + h * pk[gl.g.idx1]
    # live
    Gl, vl, pl = gl.coefs("live", p, swing, dig)
    za = np.zeros(len(z_num), complex)
    for b in NONVEN:
        if b in ACTIVE:
            za += M[b] * Gl[b]
    vl_vec, clip_live = venus_vec(vl, pl, M[VEN], z_num)
    za += vl_vec
    y = z_num + za
    return {"y": y, "z_num": z_num, "a_max": a_max, "r6": r6, "clip_live": clip_live, "clip_noon": clip_noon,
            "Gl": Gl, "vl": vl, "pl": pl, "stats": stats}


def per_body_live(res):
    """Per-body live contribution coefficient (N,) complex, Venus linearized against current z_num (clip inactive)."""
    z = res["z_num"]
    r = np.abs(z)
    env = r / np.sqrt(r * r + VEN_EPS ** 2)
    unit = np.where(r > 1e-12, z / np.maximum(r, 1e-12), 0)
    out = np.zeros((len(BODY_ORDER), len(z)), complex)
    for b in NONVEN:
        out[b] = res["Gl"][b]
    out[VEN] = -res["vl"] * env * unit * res["pl"]
    return out
