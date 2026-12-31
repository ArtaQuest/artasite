#!/usr/bin/env python3
"""CP-0 guardrail audit for phasor variants on the 29,664 train+val persons.

For free-weight (aligned Chaldean) candidates the official check_cp6_alignment is run.
For gravity candidates the same criteria are evaluated on the gravity model's own outputs:
guaranteed half window >= 6 h, 100% numerology fidelity (derived class == day digit root),
target RMS radius >= 0.80, every class populated, each outer Chaldean body pulls inside its own
sector, Venus pulls inward, equal-area R6 = R_out / 3.
"""
from __future__ import annotations
import math, sys
import numpy as np
sys.path.insert(0, "/workspace/cp_work/balanced")
import convex_gravity as cg
import joint_phasor as jp
import decode_lib as dl
from gravity_cp6 import BODY_ORDER

VEN = BODY_ORDER.index("Venus")
OUTER = [b for b in BODY_ORDER if b not in ("Venus",)]


def _sector_checks(vecs, z_num, lbl_unused=None):
    from alignment.astro_term import CHALDEAN_PLANET_TO_NUMBER
    import chrono_phasor_ennead as cpe
    own, cosang = {}, {}
    viol = []
    for b in OUTER:
        i = BODY_ORDER.index(b)
        v = vecs[i]
        if b == "Pluto" and cg.PM == "zero":
            continue
        if b == "Pluto":
            num_b = 9
        else:
            num_b = CHALDEAN_PLANET_TO_NUMBER[b]
        mags = np.abs(v)
        theta = math.radians(cpe.TARGET_ANGLES_DEG[num_b])
        diff = (np.angle(v) - theta + np.pi) % (2 * np.pi) - np.pi
        share = float(np.mean((mags > 0) & (np.abs(diff) < math.radians(22.5))))
        cm = float(np.mean(np.where(mags > 0, np.cos(diff), 0.0)))
        own[b] = share; cosang[b] = cm
        if share < 1.0:
            viol.append(f"astro: {b} own-sector pull share {share:.4f} < 1.0")
    v = vecs[VEN]
    r = np.abs(z_num)
    nc = r > 1e-9
    inward = -np.real(v[nc] * np.conj(z_num[nc])) / np.maximum(np.abs(v[nc]) * r[nc], 1e-15)
    vin = float(np.mean(inward > 0)) if np.any(nc) else 1.0
    if vin < 1.0:
        viol.append(f"astro: Venus inward pull share {vin:.4f} < 1.0")
    return own, cosang, vin, viol


def audit_gravity(p, M, gl=None):
    import variable_peaks as vp
    gl = gl or cg.GravityLinear()
    M = np.asarray(M, float)
    res = cg.assemble(gl, p, M, cg_swing(), cg_dig(), cg_beta(), cg_rsf())
    y = res["y"]
    D = np.load("/workspace/cp_work/cache/person_data.npz")
    lbl = D["p_lbl"].astype(int)
    Y = np.column_stack([y.real, y.imag])
    a_max = res["a_max"]; r6 = res["r6"]; r_out = 1 + a_max
    win = vp.derive_guaranteed_half_window_analytic(a_max, r6, beta=cg_beta(), radial_span_frac=cg_rsf(), smoothstep_order=int(jp.TB["smoothstep_order"]))
    h = float(win["guaranteed_half_window_hours"])
    cls = dl.cls_of(Y, r6)
    fid = float(np.mean(cls == lbl))
    rms = float(np.sqrt((np.abs(y) ** 2).mean()))
    counts = np.bincount(cls, minlength=10)[1:]
    viol = []
    if h < 6.0:
        viol.append(f"window {h:.3f} < 6")
    if fid < 1.0:
        viol.append(f"fidelity {fid:.6f} < 1")
    if rms < 0.80:
        viol.append(f"rms {rms:.4f} < 0.80")
    if np.any(counts == 0):
        viol.append("unpopulated classes")
    if abs(r6 - r_out / 3) > 1e-12:
        viol.append("r6 not equal area")
    if np.max(np.abs(y)) > r_out + 1e-9:
        viol.append("max |z| exceeds r_out")
    # per-body vectors on live points
    B = cg.per_body_live(res)
    vecs = np.array([M[b] * B[b] for b in range(len(BODY_ORDER))])
    own, cosang, vin, v2 = _sector_checks(vecs, res["z_num"])
    viol += v2
    return {"passed": len(viol) == 0, "violations": viol, "p": float(p), "a_max": float(a_max), "r6": float(r6),
            "guaranteed_half_window_hours": h, "numerology_fidelity": fid, "mismatches": int(np.sum(cls != lbl)),
            "target_rms_radius": rms, "class_counts": counts.tolist(), "own_sector_share": own,
            "venus_inward_share": vin, "venus_clip_live_frac": float(res["clip_live"].mean())}


def cg_swing(): return float(jp.TB["astro"]["phase_swing_deg"])
def cg_dig(): return float(jp.TB["astro"]["dignity_strength"])
def cg_beta(): return float(jp.TB["beta"])
def cg_rsf(): return float(jp.TB["radial_span_frac"])


def audit_free(params):
    import variable_peaks as vp
    from fast_cp6 import candidate_from_dict
    ap = params["astro"]
    cand = candidate_from_dict(params)
    return vp.check_cp6_alignment(cand, beta=float(params["beta"]), radial_span_frac=float(params["radial_span_frac"]),
                                  smoothstep_order=int(params["smoothstep_order"]))
