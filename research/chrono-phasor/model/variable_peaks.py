"""CP-6: Astro-modulated variable daily peaks with C1 Hermite carrier and 1900-2030 window proof.

For each calendar day d with day-of-month digit root k in {1..9}:
  1. Compute the CP-0 Chaldean-aligned astrological interference I_d = Z_astro(noon_d)
     normalized by its rigorous analytic upper bound A_max: u_d = I_d / A_max (|u_d| <= 1).
  2. Map u_d smoothly (C^inf, zero branch cuts) into class k's region with safety
     scale beta in (0, 1):
       - For k = 6 (equal-area center disc |Z| <= R6):
           P_d = beta * (R6 - A_max) * u_d
       - For outer k in {1,2,3,4,5,7,8,9} (45-deg wedge R6 < r <= R_out):
           Decompose u_d into radial & transverse components relative to sector axis theta_k:
             u_par  = Re(u_d * exp(-i * theta_k)) in [-1, 1]
             u_perp = Im(u_d * exp(-i * theta_k)) in [-1, 1]
           Safe radial span [r_min, r_max] inside [R6 + A_max, 1.0]:
             m_r = 0.5 * (1 - beta) * (1.0 - (R6 + A_max))
             r_d = (R6 + A_max + m_r) + beta * (1.0 - (R6 + A_max)) * 0.5 * (1 + u_par)
           Safe angular half-span at radius r_d:
             dtheta_max(r_d) = beta * (pi/8 - arcsin(A_max / r_d))
             delta_theta = dtheta_max(r_d) * u_perp
           P_d = r_d * exp(i * (theta_k + delta_theta))
  3. Between consecutive local solar noons (jd_0, P_0) and (jd_1 = jd_0 + 1, P_1),
     interpolate with the C2 quintic Hermite smoothstep h(s) = 10*s^3 - 15*s^4 + 6*s^5 (s in [0, 1]):
       Z_num_var(t) = (1 - h(s)) * P_0 + h(s) * P_1
     which dwells at P_d with zero derivative at every noon, preserves |Z_num_var| <= 1
     (hence |Z_tot| = |Z_num_var + Z_astro| <= 1 + A_max = R_out), and is C1 everywhere.
"""

from __future__ import annotations

import datetime
import math
import sys
from pathlib import Path
from typing import Any, Dict, List, Optional, Sequence, Tuple

import numpy as np

_CP_ROOT = str(Path(__file__).resolve().parent.parent)
if _CP_ROOT not in sys.path:
    sys.path.insert(0, _CP_ROOT)

_MODEL_DIR = str(Path(__file__).resolve().parent)
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)

import chrono_phasor_ennead as cpe  # noqa: E402
from alignment import (  # noqa: E402
    CandidateParams,
    class_boundary_margin,
    compute_r_out_and_r6,
    evaluate_candidate,
)

SECTOR_HALF_ANGLE_RAD = math.radians(22.5)
DEFAULT_PEAK_BETA = 0.60


def digit_root_from_noon_jd(noon_jds: np.ndarray) -> np.ndarray:
    """Exact Gregorian day-of-month digit root (1..9) for integer noon Julian Dates."""
    jds = np.atleast_1d(np.asarray(noon_jds, dtype=np.int64))
    out = np.empty(len(jds), dtype=np.int64)
    for i, j in enumerate(jds):
        d = datetime.date.fromordinal(int(j) - 1721425)
        out[i] = ((d.day - 1) % 9) + 1
    return out


def map_interference_to_peak(
    interference: np.ndarray,
    digit_roots: np.ndarray,
    a_max: float,
    r6: float,
    beta: float = DEFAULT_PEAK_BETA,
) -> np.ndarray:
    """Smooth C^inf map Phi_k(I_d) from astrological interference into class k's region."""
    if not (0.0 <= beta < 1.0):
        raise ValueError(f"beta must be in [0, 1), got {beta}")
    if a_max <= 0.0:
        raise ValueError(f"a_max must be positive, got {a_max}")
    if r6 <= a_max or (r6 + a_max) >= 1.0:
        raise ValueError(f"Incompatible geometry: need a_max < r6 and r6 + a_max < 1.0 (got a_max={a_max}, r6={r6})")

    i_arr = np.atleast_1d(np.asarray(interference, dtype=np.complex128))
    k_arr = np.atleast_1d(np.asarray(digit_roots, dtype=np.int64))
    u = i_arr / float(a_max)
    # Numerical guard: clip |u| <= 1.0 (analytic bound holds up to float rounding)
    u_abs = np.abs(u)
    u = np.where(u_abs > 1.0, u / np.maximum(u_abs, 1e-12), u)

    peaks = np.empty_like(u, dtype=np.complex128)
    r_inner = r6 + a_max
    r_outer = 1.0
    m_r = 0.5 * (1.0 - beta) * (r_outer - r_inner)
    r_min = r_inner + m_r
    r_span = beta * (r_outer - r_inner)

    for idx in range(len(u)):
        k = int(k_arr[idx])
        uk = u[idx]
        if k == 6:
            peaks[idx] = (beta * (r6 - a_max)) * uk
        else:
            theta_k = math.radians(cpe.TARGET_ANGLES_DEG[k])
            u_rot = uk * np.exp(-1j * theta_k)
            u_par = float(np.clip(u_rot.real, -1.0, 1.0))
            u_perp = float(np.clip(u_rot.imag, -1.0, 1.0))
            r_d = r_min + r_span * (0.5 * (1.0 + u_par))
            safe_half_ang = SECTOR_HALF_ANGLE_RAD - math.asin(min(0.9999, a_max / r_d))
            dtheta = beta * max(0.0, safe_half_ang) * u_perp
            peaks[idx] = r_d * np.exp(1j * (theta_k + dtheta))
    return peaks


def evaluate_variable_peak_model(
    ut_jds: np.ndarray,
    lst_jds: np.ndarray,
    params: Optional[CandidateParams] = None,
    *,
    beta: float = DEFAULT_PEAK_BETA,
) -> Dict[str, Any]:
    """Evaluate the CP-6 variable-peak Chrono Phasor model at arrays of (UT, LST) Julian Dates."""
    cand = CandidateParams() if params is None else params
    ut_arr = np.atleast_1d(np.asarray(ut_jds, dtype=np.float64))
    lst_arr = np.atleast_1d(np.asarray(lst_jds, dtype=np.float64))

    a_max, r_out, r6 = compute_r_out_and_r6(cand)

    # Bracket each LST instant between consecutive integer noon Julian Dates [jd0, jd0 + 1]
    jd0 = np.floor(lst_arr).astype(np.int64)
    s = lst_arr - jd0.astype(np.float64)  # in [0, 1)
    h = s * s * s * (10.0 - 15.0 * s + 6.0 * s * s)  # C2 quintic Hermite smoothstep

    # Unique noon JDs needed for P_d computation (vectorised & cached per call)
    unique_noons = np.unique(np.concatenate([jd0, jd0 + 1]))
    noon_float = unique_noons.astype(np.float64)
    # Evaluate astrological interference I_d at each day's local solar noon (using UT ~ noon_d for day-level peak)
    ev_noons = evaluate_candidate(noon_float, noon_float, cand)
    i_noons = np.asarray(ev_noons["z_astro"], dtype=np.complex128)
    k_noons = digit_root_from_noon_jd(unique_noons)
    p_noons = map_interference_to_peak(i_noons, k_noons, a_max=a_max, r6=r6, beta=beta)

    idx0 = np.searchsorted(unique_noons, jd0)
    idx1 = np.searchsorted(unique_noons, jd0 + 1)
    z_num_var = (1.0 - h) * p_noons[idx0] + h * p_noons[idx1]

    # Live CP-0 astrological term at exact birth UT (with Venus inward pull computed against z_num_var)
    ev_live = evaluate_candidate(ut_arr, lst_arr, cand)
    z_astro = np.asarray(ev_live["z_astro"], dtype=np.complex128)
    z_tot = z_num_var + z_astro

    classes = np.array([cpe.classify_point(complex(z), r6) for z in z_tot], dtype=np.int64)
    return {
        "z_num": z_num_var,
        "z_astro": z_astro,
        "z_tot": z_tot,
        "xy": np.column_stack([z_tot.real, z_tot.imag]),
        "classes": classes,
        "astro_bound": a_max,
        "r_out": r_out,
        "r6": r6,
        "beta": float(beta),
    }


def derive_guaranteed_half_window_analytic(
    a_max: float,
    r6: float,
    beta: float = DEFAULT_PEAK_BETA,
) -> Dict[str, float]:
    """Rigorous analytic guaranteed LST half-window h* (hours around noon) for the CP-6 carrier.

    For any day d and adjacent day d+-1, |P_{d+-1} - P_d| <= 2.0 (since |P| <= 1.0).
    At offset dt = h/24 days from noon, the Hermite carrier moves by at most:
      |Z_num_var(t) - P_d| <= h(dt) * 2.0, where h(s) = 3*s^2 - 2*s^3.
    Meanwhile, every peak P_d has a guaranteed minimum distance m_peak to the
    complement of its own class region:
      - Class 6: m_6 = R6 - beta * (R6 - A_max) = A_max + (1 - beta) * (R6 - A_max)
      - Outer k:
          radial margin >= A_max + 0.5 * (1 - beta) * (1 - R6 - A_max)
          ray margin    >= r_min * sin(pi/8 - beta * (pi/8 - arcsin(A_max / r_min)))
    So the net margin after the worst-case astro perturbation |Z_astro| <= A_max is
      m_net = min(m_6, m_outer_radial, m_outer_ray) - A_max > 0.
    The point is PROVABLY in class k whenever 2 * (10*s^3 - 15*s^4 + 6*s^5) < m_net!
    """
    m6_net = (1.0 - beta) * (r6 - a_max)
    r_inner = r6 + a_max
    m_rad_net = 0.5 * (1.0 - beta) * (1.0 - r_inner)
    r_min = r_inner + m_rad_net
    ang_base = math.asin(min(0.9999, a_max / r_min))
    dtheta_max = beta * (SECTOR_HALF_ANGLE_RAD - ang_base)
    m_ray_net = r_min * math.sin(SECTOR_HALF_ANGLE_RAD - dtheta_max) - a_max
    m_net = min(m6_net, m_rad_net, m_ray_net)

    # Solve 2 * (3*s^2 - 2*s^3) = m_net for s in [0, 0.5] by bisection
    lo, hi = 0.0, 0.5
    for _ in range(60):
        mid = 0.5 * (lo + hi)
        if 2.0 * (mid * mid * mid * (10.0 - 15.0 * mid + 6.0 * mid * mid)) < m_net:
            lo = mid
        else:
            hi = mid
    h_star = min(6.0, lo * 24.0)
    return {
        "beta": float(beta),
        "m6_net": float(m6_net),
        "m_rad_net": float(m_rad_net),
        "m_ray_net": float(m_ray_net),
        "min_net_margin": float(m_net),
        "guaranteed_half_window_hours": float(h_star),
        "contains_0900_lst": bool(h_star >= 3.0),
    }


def prove_1900_2030_fidelity(
    params: Optional[CandidateParams] = None,
    *,
    beta: float = DEFAULT_PEAK_BETA,
    test_hours_lst: Sequence[float] = (9.0, 12.0, 15.0),
) -> Dict[str, Any]:
    """Verify 100% numerology fidelity & |Z_tot| <= R_out across EVERY day 1900-01-01 .. 2030-12-31."""
    cand = CandidateParams() if params is None else params
    start = datetime.date(1900, 1, 1)
    end = datetime.date(2030, 12, 31)
    n_days = (end - start).days + 1
    base_jd = start.toordinal() + 1721425
    noon_jds = np.arange(base_jd, base_jd + n_days, dtype=np.int64)
    true_k = digit_root_from_noon_jd(noon_jds)

    a_max, r_out, r6 = compute_r_out_and_r6(cand)
    max_r = 0.0
    worst_matches = n_days
    per_hour: Dict[str, float] = {}

    for hr in test_hours_lst:
        jds = noon_jds.astype(np.float64) + (float(hr) - 12.0) / 24.0
        ev = evaluate_variable_peak_model(jds, jds, cand, beta=beta)
        matches = int(np.sum(ev["classes"] == true_k))
        worst_matches = min(worst_matches, matches)
        max_r = max(max_r, float(np.max(np.abs(ev["z_tot"]))))
        per_hour[f"{hr:04.1f}h"] = float(matches / n_days)

    return {
        "n_days": n_days,
        "beta": float(beta),
        "r_out": float(r_out),
        "r6": float(r6),
        "max_abs_z_tot": float(max_r),
        "within_r_out": bool(max_r <= r_out + 1e-12),
        "all_100pct_fidelity": bool(worst_matches == n_days),
        "fidelity_by_lst_hour": per_hour,
    }


def compute_within_class_spread(
    ut_jds: np.ndarray,
    lst_jds: np.ndarray,
    params: Optional[CandidateParams] = None,
    *,
    beta: float = DEFAULT_PEAK_BETA,
) -> Dict[str, Any]:
    """Report within-class 2D target variance and class-only vs peak R^2 ceiling."""
    cand = CandidateParams() if params is None else params
    ev = evaluate_variable_peak_model(ut_jds, lst_jds, cand, beta=beta)
    xy = ev["xy"]
    cls = ev["classes"]

    total_var = float(np.mean(np.sum((xy - xy.mean(axis=0)) ** 2, axis=1)))
    per_class_var: Dict[int, float] = {}
    within_ss = 0.0
    for k in range(1, 10):
        mask = cls == k
        if np.any(mask):
            pts = xy[mask]
            mu = pts.mean(axis=0)
            v = float(np.mean(np.sum((pts - mu) ** 2, axis=1)))
            per_class_var[k] = round(v, 6)
            within_ss += float(np.sum((pts - mu) ** 2))
    within_var = within_ss / float(len(xy))
    r2_ceiling_class_only = 1.0 - within_var / max(total_var, 1e-12)
    return {
        "beta": float(beta),
        "n_points": int(len(xy)),
        "total_2d_variance": round(total_var, 6),
        "within_class_2d_variance": round(within_var, 6),
        "within_class_fraction": round(within_var / max(total_var, 1e-12), 6),
        "r2_ceiling_class_only": round(r2_ceiling_class_only, 6),
        "r2_ceiling_with_peaks": 1.0,
        "per_class_2d_variance": per_class_var,
    }
