#!/usr/bin/env python3
"""Differentiable (torch, float64) CP-6 variable-peak phasor with precomputed real-ephemeris inputs.

Mirrors fast_cp6.FastCP6Evaluator exactly (verified < 1e-10). Trainable parameters:
body multipliers (10), A_astro, gamma, phase_swing_deg, dignity_strength, venus_radial_eps,
beta, radial_span_frac. Discrete: pluto_mode, smoothstep_order (fixed per candidate).
Fixed by CP-0: day-of-month digit root, real ephemeris, 09:00 civil birth time, Chaldean rulers,
equal-area R6 = R_out / 3.
"""
from __future__ import annotations
import math, sys
from pathlib import Path
import numpy as np
import torch

REPO = Path("/workspace/artasite/research/chrono-phasor")
for p in (str(REPO), str(REPO / "model"), "/workspace/cp_work/phasor_tuning"):
    if p not in sys.path:
        sys.path.insert(0, p)
import chrono_phasor_ennead as cpe
import variable_peaks as vp
from alignment.astro_term import DOMICILE_MIDPOINT_DEG, CHALDEAN_PLANET_TO_NUMBER

DT = torch.float64
BODY_ORDER = list(cpe.BODY_ORDER)
VENUS_IDX = BODY_ORDER.index("Venus")
PLUTO_IDX = BODY_ORDER.index("Pluto")
NON_VENUS_IDX = [i for i in range(len(BODY_ORDER)) if i != VENUS_IDX]
TARGET_ANGLES_RAD = np.array([math.radians(cpe.TARGET_ANGLES_DEG.get(k, 0.0)) for k in range(10)])
DOMICILE_RAD = np.array([math.radians(DOMICILE_MIDPOINT_DEG[b]) for b in BODY_ORDER])
BODY_THETA_RAD = np.array([
    math.radians(cpe.TARGET_ANGLES_DEG[CHALDEAN_PLANET_TO_NUMBER[b]])
    if b in CHALDEAN_PLANET_TO_NUMBER and b != "Venus"
    else (math.radians(cpe.TARGET_ANGLES_DEG[9]) if b == "Pluto" else 0.0)
    for b in BODY_ORDER
])
C_TANH = math.sqrt(2.0 / math.pi)
SECTOR_HALF = math.radians(22.5)
_MASS = np.array([cpe.MASS_KG[b] for b in BODY_ORDER])
_MEAN = np.array([cpe.MEAN_DIST_AU[b] for b in BODY_ORDER])
_MIN = np.array([cpe.MIN_DIST_AU[b] for b in BODY_ORDER])
_PHI0 = cpe.PHI_SUN_0
_AU = cpe.AU_M


def _noon_carrier(k):
    z = np.zeros(len(k), dtype=np.complex128)
    o = k != 6
    z[o] = np.exp(1j * TARGET_ANGLES_RAD[k[o]])
    return z


class TorchCP6:
    def __init__(self, cache="/workspace/cp_work/phasor_tuning/ephemeris_cache.npz", extra=None):
        C = dict(np.load(cache, allow_pickle=False))
        self.C = C
        t = lambda a: torch.as_tensor(np.asarray(a), dtype=DT)
        self.idx0 = torch.as_tensor(C["idx0"].astype(np.int64))
        self.idx1 = torch.as_tensor(C["idx1"].astype(np.int64))
        self.k_noons = torch.as_tensor(C["k_noons"].astype(np.int64))
        self.cal_k = torch.as_tensor(C["cal_k"].astype(np.int64))
        for g in ("live", "noon", "cal"):
            lons = C[f"{g}_lons"]
            setattr(self, f"{g}_cos_d", t(np.cos(lons - DOMICILE_RAD[:, None])))
            setattr(self, f"{g}_sin_d", t(np.sin(lons - DOMICILE_RAD[:, None])))
            setattr(self, f"{g}_log_phi", t(np.log(C[f"{g}_phi"])))
        zn = _noon_carrier(C["k_noons"]); zc = _noon_carrier(C["cal_k"])
        self.noon_r = t(np.abs(zn)); self.noon_ux = t(np.where(np.abs(zn) > 1e-12, zn.real / np.maximum(np.abs(zn), 1e-12), 0.0)); self.noon_uy = t(np.where(np.abs(zn) > 1e-12, zn.imag / np.maximum(np.abs(zn), 1e-12), 0.0))
        self.cal_r = t(np.abs(zc)); self.cal_ux = t(np.where(np.abs(zc) > 1e-12, zc.real / np.maximum(np.abs(zc), 1e-12), 0.0)); self.cal_uy = t(np.where(np.abs(zc) > 1e-12, zc.imag / np.maximum(np.abs(zc), 1e-12), 0.0))
        self.h = {p: t(vp.rational_smoothstep(C["s_frac"], order=p)) for p in range(2, 11)}
        self.theta_nv = t(BODY_THETA_RAD[NON_VENUS_IDX])
        self.extra = extra  # optional dict with test-person grids
        if extra is not None:
            self.test_live_cos_d = t(np.cos(extra["test_live_lons"] - DOMICILE_RAD[:, None]))
            self.test_live_sin_d = t(np.sin(extra["test_live_lons"] - DOMICILE_RAD[:, None]))
            self.test_live_log_phi = t(np.log(extra["test_live_phi"]))

    # ---- astro term ----
    def _weights(self, g, P, pluto_mode):
        gamma = P["gamma"]
        sigma0 = torch.sum(torch.as_tensor(((_MASS / (_MEAN * _AU)) / _PHI0), dtype=DT) ** gamma)
        mults = P["mults"]
        if pluto_mode == "zero":
            mask = torch.ones(len(BODY_ORDER), dtype=DT); mask[PLUTO_IDX] = 0.0
            mults = mults * mask
        base = (P["A_astro"] / sigma0) * torch.exp(gamma * getattr(self, f"{g}_log_phi"))
        dignity = 1.0 + P["dignity_strength"] * getattr(self, f"{g}_cos_d")
        w = mults[:, None] * base * dignity
        delta = (P["phase_swing_deg"] * math.pi / 180.0) * getattr(self, f"{g}_sin_d")
        return w, delta

    def astro(self, g, P, pluto_mode, carrier=None):
        """carrier: (r, ux, uy) or None. Returns (zx, zy) of z_astro (with Venus vs carrier if given)."""
        w, delta = self._weights(g, P, pluto_mode)
        ang = self.theta_nv[:, None] + delta[NON_VENUS_IDX]
        wnv = w[NON_VENUS_IDX]
        zx = torch.sum(wnv * torch.cos(ang), 0)
        zy = torch.sum(wnv * torch.sin(ang), 0)
        if carrier is not None:
            r, ux, uy = carrier
            eps = torch.clamp(P["venus_radial_eps"], min=1e-9)
            env = r / torch.sqrt(r * r + eps * eps)
            mag = torch.minimum(w[VENUS_IDX] * env, r)
            dv = delta[VENUS_IDX]
            # -mag * unit * exp(i dv)
            cx, sx = torch.cos(dv), torch.sin(dv)
            vx = -(ux * cx - uy * sx)
            vy = -(ux * sx + uy * cx)
            zx = zx + mag * vx
            zy = zy + mag * vy
        return zx, zy

    def geometry(self, P, pluto_mode):
        gamma = P["gamma"]
        if not torch.is_tensor(gamma):
            gamma = torch.tensor(float(gamma), dtype=DT)
        mass = torch.as_tensor(_MASS, dtype=DT)
        mean_phi = torch.as_tensor((_MASS / (_MEAN * _AU)) / _PHI0, dtype=DT)
        min_phi = torch.as_tensor((_MASS / (_MIN * _AU)) / _PHI0, dtype=DT)
        sigma0 = torch.sum(mean_phi ** gamma)
        mults = P["mults"]
        if pluto_mode == "zero":
            mask = torch.ones(len(BODY_ORDER), dtype=DT); mask[PLUTO_IDX] = 0.0
            mults = mults * mask
        dig_max = 1.0 + P["dignity_strength"]
        w_max = (P["A_astro"] / sigma0) * (min_phi ** gamma)
        active = (mults > 0).to(DT)
        a_max = torch.sum(active * mults * w_max * dig_max)
        r_out = 1.0 + a_max
        r6 = r_out / 3.0
        return a_max, r_out, r6

    def peaks(self, ix, iy, k, a_max, r6, beta, rsf, stats):
        mu_re, mu_im, sd_re, sd_im = stats
        zx = (ix - mu_re) / max(sd_re, 1e-12)
        zy = (iy - mu_im) / max(sd_im, 1e-12)
        r_inner = r6 + a_max
        r_min = 1.0 - rsf * (1.0 - r_inner)
        r6_max = beta * (r6 - a_max)
        # class 6
        rr2 = zx * zx + zy * zy
        safe = torch.clamp(rr2, min=1e-18)
        scale = torch.where(rr2 < 1e-18, torch.full_like(rr2, math.sqrt(0.5)), torch.sqrt((1.0 - torch.exp(-0.5 * safe)) / safe))
        px6 = r6_max * scale * zx
        py6 = r6_max * scale * zy
        th = torch.as_tensor(TARGET_ANGLES_RAD, dtype=DT)[k]
        ct, st = torch.cos(th), torch.sin(th)
        z_par = zx * ct + zy * st
        z_perp = -zx * st + zy * ct
        u_par = 0.5 * (1.0 + torch.tanh(C_TANH * z_par))
        u_perp = torch.tanh(C_TANH * z_perp)
        r_d = torch.sqrt(r_min * r_min + u_par * (1.0 - r_min * r_min))
        safe_half = SECTOR_HALF - torch.asin(torch.clamp(a_max / r_d, max=0.9999))
        dtheta = beta * torch.clamp(safe_half, min=0.0) * u_perp
        ang = th + dtheta
        pxo = r_d * torch.cos(ang)
        pyo = r_d * torch.sin(ang)
        is6 = k == 6
        return torch.where(is6, px6, pxo), torch.where(is6, py6, pyo)

    def targets(self, P, pluto_mode, beta, rsf, sso, grid="trainval"):
        """Return (N, 2) torch tensor of targets for train+val persons (grid='trainval') or extra test grid."""
        a_max, r_out, r6 = self.geometry(P, pluto_mode)
        cx, cy = self.astro("cal", P, pluto_mode, (self.cal_r, self.cal_ux, self.cal_uy))
        stats = (torch.mean(cx), torch.mean(cy), torch.clamp(torch.std(cx, unbiased=False), min=1e-9), torch.clamp(torch.std(cy, unbiased=False), min=1e-9))
        nx, ny = self.astro("noon", P, pluto_mode, (self.noon_r, self.noon_ux, self.noon_uy))
        px, py = self.peaks(nx, ny, self.k_noons, a_max, r6, beta, rsf, stats)
        if grid == "trainval":
            h = self.h[int(sso)]
            i0, i1 = self.idx0, self.idx1
            live = "live"
        else:
            E = self.extra
            h = E["h"][int(sso)]
            i0, i1 = E["idx0"], E["idx1"]
            live = "test_live"
        zx = (1.0 - h) * px[i0] + h * px[i1]
        zy = (1.0 - h) * py[i0] + h * py[i1]
        r = torch.sqrt(zx * zx + zy * zy)
        ux = torch.where(r > 1e-12, zx / torch.clamp(r, min=1e-12), torch.zeros_like(r))
        uy = torch.where(r > 1e-12, zy / torch.clamp(r, min=1e-12), torch.zeros_like(r))
        ax, ay = self.astro(live, P, pluto_mode, (r, ux, uy))
        return torch.stack([zx + ax, zy + ay], 1), (a_max, r_out, r6)


def params_from_dict(p, requires_grad=False):
    ap = p["astro"]
    P = {
        "mults": torch.tensor([float(ap["body_multipliers"][b]) for b in BODY_ORDER], dtype=DT, requires_grad=requires_grad),
        "A_astro": torch.tensor(float(ap["A_astro"]), dtype=DT, requires_grad=requires_grad),
        "gamma": torch.tensor(float(ap["gamma"]), dtype=DT, requires_grad=requires_grad),
        "phase_swing_deg": torch.tensor(float(ap["phase_swing_deg"]), dtype=DT, requires_grad=requires_grad),
        "dignity_strength": torch.tensor(float(ap["dignity_strength"]), dtype=DT, requires_grad=requires_grad),
        "venus_radial_eps": torch.tensor(float(ap["venus_radial_eps"]), dtype=DT, requires_grad=requires_grad),
    }
    return P, float(p["beta"]), float(p["radial_span_frac"]), int(p["smoothstep_order"]), str(ap["pluto_mode"])


if __name__ == "__main__":
    import json, time
    from fast_cp6 import FastCP6Evaluator
    from alignment import CandidateParams
    ev = FastCP6Evaluator()
    tc = TorchCP6()
    win = json.loads(Path("/workspace/cp_work/phasor_tuning/winning_phasor_params.json").read_text())["params"]
    for name, p in [("trackB", win)] + [(n, json.loads(Path(f"/workspace/cp_work/phasor_tuning/best_{n}_params.json").read_text())["params"]) for n in ("trackA", "round2")]:
        P, beta, rsf, sso, pm = params_from_dict(p, requires_grad=True)
        beta_t = torch.tensor(beta, dtype=DT, requires_grad=True)
        rsf_t = torch.tensor(rsf, dtype=DT, requires_grad=True)
        t0 = time.time()
        xy, geo = tc.targets(P, pm, beta_t, rsf_t, sso)
        dt = time.time() - t0
        ap = p["astro"]
        cand = CandidateParams(astro_mode="aligned_chaldean", A_astro=ap["A_astro"], gamma=ap["gamma"],
                               body_multipliers=ap["body_multipliers"], phase_swing_deg=ap["phase_swing_deg"],
                               dignity_strength=ap["dignity_strength"], venus_radial_eps=ap["venus_radial_eps"],
                               pluto_mode=ap["pluto_mode"], r6_mode="equal_area", r6_override=None)
        ref, rms, info = ev.compute_targets(cand, beta, rsf, sso)
        err = float(np.max(np.abs(xy.detach().numpy() - ref)))
        loss = xy.pow(2).sum()
        loss.backward()
        g = P["mults"].grad
        print(f"{name}: max_err={err:.2e} r6={geo[2]:.6f} fwd={dt*1000:.0f}ms mult_grad_finite={bool(torch.isfinite(g).all())} |g|={float(g.norm()):.3e}")
