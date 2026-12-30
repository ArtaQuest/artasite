"""CP-6: Astro-modulated variable daily peaks with C^4 rational smoothstep carrier.

For each calendar day d with Gregorian day-of-month digit root k in {1..9}:
  1. Compute the CP-0 Chaldean-aligned astrological interference I_d = Z_astro(noon_d)
     at Greenwich noon (UT = noon_jd(d), lon = 0).
     Birthplace-longitude justification:
       P_d is defined as a calendar-day peak at Greenwich noon so that each calendar
       date d has a single well-defined dwell anchor shared across the 1D LST carrier
       (and the interactive explorer) with zero longitude discontinuities across
       midnight. Birthplace longitude still enters the final target
       Z_tot = Z_num_var(LST) + Z_astro(UT) through both (a) the exact birth UT
       evaluated in the live planetary ephemeris Z_astro(UT) and (b) the civil-to-LST
       solar offset at 09:00 local civil time.
  2. Normalize I_d by its calibrated 1900-2030 empirical distribution (mu_x, mu_y,
     sigma_x, sigma_y) to whitened coordinates (z_x, z_y), and map smoothly (C^inf,
     zero branch cuts) and area-preservingly into class k's safe region with inset
     scale beta in (0, 1) and outer radial span fraction alpha_r in (0, 1]:
       - For k = 6 (equal-area center disc |Z| <= R6):
           r_{6,max} = beta * (R6 - A_max)
           P_d = r_{6,max} * sqrt((1 - exp(-(z_x^2 + z_y^2)/2)) / (z_x^2 + z_y^2)) * (z_x + i*z_y)
           (exact area-preserving Gaussian-to-disc map; smooth at 0 with limit sqrt(1/2)).
       - For outer k in {1,2,3,4,5,7,8,9} (45-deg annular wedge R6 < r <= R_out):
           Rotate (z_x, z_y) into sector frame (z_par, z_perp) along axis theta_k.
           Apply smooth CDF u_par = 0.5 * (1 + tanh(sqrt(2/pi) * z_par)) in (0, 1)
           and u_perp = tanh(sqrt(2/pi) * z_perp) in (-1, 1).
           Area-preserving annulus radius in [r_min, r_max] with r_max = 1.0 and
           r_min = 1.0 - alpha_r * (1.0 - (R6 + A_max)):
             r_d = sqrt(r_min^2 + u_par * (r_max^2 - r_min^2))
           Angular offset inside safe wedge:
             dtheta_max(r_d) = beta * (pi/8 - arcsin(A_max / r_d))
             delta_theta = dtheta_max(r_d) * u_perp
           P_d = r_d * exp(i * (theta_k + delta_theta)).
     Note: r_max = 1.0 requires no additional outer inset because |P_d| <= 1.0 already
     guarantees |Z_num_var| <= 1.0 (by convexity) and |Z_tot| <= 1.0 + A_max = R_out.
     Choosing alpha_r = 0.60 preserves CP-0's target RMS radius >= 0.80 guardrail
     while spanning ~60% of the usable radial annulus and ~85% of the angular wedge
     and class-6 disc.
  3. Between consecutive local solar noons (jd_0, P_0) and (jd_1 = jd_0 + 1, P_1),
     interpolate with the C^4 rational symmetric smoothstep of order p = 5:
       h_p(s) = s^p / (s^p + (1 - s)^p),   s in [0, 1]
       Z_num_var(t) = (1 - h_p(s)) * P_0 + h_p(s) * P_1
     which is C^inf on (0, 1) and C^{p-1} (= C^4 for p = 5, hence both C^1 and C^2)
     across every noon with h_p^(m)(0) = h_p^(m)(1) = 0 for 1 <= m <= p - 1,
     preserves |Z_num_var| <= 1 everywhere, and analytically proves the full
     [06:00, 18:00] LST guaranteed window (h* = 6.842 h > 6.0 h).
  4. Live CP-0 astrological term Z_astro(UT) is evaluated at exact birth UT with
     Venus's smooth inward pull recomputed directly against Z_num_var(LST).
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
    CHALDEAN_PLANET_TO_NUMBER,
    CandidateParams,
    compute_r_out_and_r6,
    evaluate_candidate,
)
from alignment.astro_term import DOMICILE_MIDPOINT_DEG, OUTER_CHALDEAN_BODIES  # noqa: E402
from alignment.birth_time import digit_root, noon_jd, resolve_birth_times_batch  # noqa: E402
from alignment.checker import (  # noqa: E402
    JPL_MAX_DIST_REL_ERR,
    JPL_MAX_LON_ERR_DEG,
    MIN_NOON_ANCHOR_ACCURACY,
    MIN_TARGET_RMS_RADIUS,
    SECTOR_COS_THRESHOLD,
    _default_benchmark_rows,
    _check_jpl_de441,
)

SECTOR_HALF_ANGLE_RAD = math.radians(22.5)
C_TANH = math.sqrt(2.0 / math.pi)

DEFAULT_PEAK_BETA = 0.85
DEFAULT_RADIAL_SPAN_FRAC = 0.60
DEFAULT_SMOOTHSTEP_ORDER = 5

# Calibrated 1900-2030 (47,847 days) empirical distribution of I_d = Z_astro(noon_d)
# for default CandidateParams() (Chaldean-aligned). Shared verbatim with explorer JS.
DEFAULT_I_MU_RE = -0.0035878510657342277
DEFAULT_I_MU_IM = 0.06354004386292588
DEFAULT_I_SD_RE = 0.015352175050120144
DEFAULT_I_SD_IM = 0.012594756176315072

# All 13 possible consecutive-day digit-root transitions in the Gregorian calendar:
# 9 within-month (1->2..9->1) + 4 month-end (31->1: 4->1, 30->1: 3->1, 29->1: 2->1, 28->1: 1->1).
GREGORIAN_TRANSITIONS: Tuple[Tuple[int, int], ...] = (
    (1, 2), (2, 3), (3, 4), (4, 5), (5, 6), (6, 7), (7, 8), (8, 9), (9, 1),
    (4, 1), (3, 1), (2, 1), (1, 1),
)


def digit_root_from_noon_jd(noon_jds: np.ndarray) -> np.ndarray:
    """Exact Gregorian day-of-month digit root (1..9) for integer noon Julian Dates."""
    jds = np.atleast_1d(np.asarray(noon_jds, dtype=np.int64))
    out = np.empty(len(jds), dtype=np.int64)
    for i, j in enumerate(jds):
        d = datetime.date.fromordinal(int(j) - 1721425)
        out[i] = ((d.day - 1) % 9) + 1
    return out


def rational_smoothstep(s: np.ndarray, order: int = DEFAULT_SMOOTHSTEP_ORDER) -> np.ndarray:
    """C^{p-1} rational symmetric smoothstep h_p(s) = s^p / (s^p + (1 - s)^p) on [0, 1]."""
    if order < 2:
        raise ValueError(f"smoothstep order must be >= 2 for stationary dwell, got {order}")
    s_arr = np.clip(np.asarray(s, dtype=np.float64), 0.0, 1.0)
    sp = np.power(s_arr, order)
    omp = np.power(1.0 - s_arr, order)
    return sp / (sp + omp)


def _is_default_params(cand: CandidateParams) -> bool:
    return cand == CandidateParams()


def calibrate_interference_stats(
    params: Optional[CandidateParams] = None,
    start_year: int = 1900,
    end_year: int = 2030,
) -> Tuple[float, float, float, float]:
    """Return (mu_re, mu_im, sd_re, sd_im) of I_d = Z_astro(noon_d) over start_year..end_year."""
    cand = CandidateParams() if params is None else params
    if start_year == 1900 and end_year == 2030 and _is_default_params(cand):
        return (DEFAULT_I_MU_RE, DEFAULT_I_MU_IM, DEFAULT_I_SD_RE, DEFAULT_I_SD_IM)
    start = datetime.date(start_year, 1, 1)
    end = datetime.date(end_year, 12, 31)
    n_days = (end - start).days + 1
    base_jd = start.toordinal() + 1721425
    noons = np.arange(base_jd, base_jd + n_days, dtype=np.float64)
    ev = evaluate_candidate(noons, noons, cand)
    i_arr = np.asarray(ev["z_astro"], dtype=np.complex128)
    mu_re = float(np.mean(i_arr.real))
    mu_im = float(np.mean(i_arr.imag))
    sd_re = max(float(np.std(i_arr.real)), 1e-9)
    sd_im = max(float(np.std(i_arr.imag)), 1e-9)
    return (mu_re, mu_im, sd_re, sd_im)


def map_interference_to_peak(
    interference: np.ndarray,
    digit_roots: np.ndarray,
    a_max: float,
    r6: float,
    beta: float = DEFAULT_PEAK_BETA,
    radial_span_frac: float = DEFAULT_RADIAL_SPAN_FRAC,
    stats: Optional[Tuple[float, float, float, float]] = None,
) -> np.ndarray:
    """Smooth C^inf area-preserving map Phi_k(I_d) into class k's safe region."""
    if not (0.0 <= beta < 1.0):
        raise ValueError(f"beta must be in [0, 1), got {beta}")
    if not (0.0 <= radial_span_frac <= 1.0):
        raise ValueError(f"radial_span_frac must be in [0, 1], got {radial_span_frac}")
    if a_max <= 0.0:
        raise ValueError(f"a_max must be positive, got {a_max}")
    if r6 <= a_max or (r6 + a_max) >= 1.0:
        raise ValueError(f"Incompatible geometry: need a_max < r6 and r6 + a_max < 1.0 (got a_max={a_max}, r6={r6})")

    mu_re, mu_im, sd_re, sd_im = (
        (DEFAULT_I_MU_RE, DEFAULT_I_MU_IM, DEFAULT_I_SD_RE, DEFAULT_I_SD_IM)
        if stats is None
        else stats
    )
    i_arr = np.atleast_1d(np.asarray(interference, dtype=np.complex128))
    k_arr = np.atleast_1d(np.asarray(digit_roots, dtype=np.int64))

    zx = (i_arr.real - mu_re) / max(sd_re, 1e-12)
    zy = (i_arr.imag - mu_im) / max(sd_im, 1e-12)

    r_inner = r6 + a_max
    r_max = 1.0
    r_min = r_max - radial_span_frac * (r_max - r_inner)
    r6_max = beta * (r6 - a_max)

    peaks = np.empty(len(i_arr), dtype=np.complex128)
    for idx in range(len(i_arr)):
        k = int(k_arr[idx])
        x = float(zx[idx])
        y = float(zy[idx])
        if k == 6:
            rr2 = x * x + y * y
            if rr2 < 1e-18:
                scale = math.sqrt(0.5)
            else:
                scale = math.sqrt((1.0 - math.exp(-0.5 * rr2)) / rr2)
            peaks[idx] = r6_max * scale * complex(x, y)
        else:
            theta_k = math.radians(cpe.TARGET_ANGLES_DEG[k])
            ct = math.cos(theta_k)
            st = math.sin(theta_k)
            z_par = x * ct + y * st
            z_perp = -x * st + y * ct
            u_par = 0.5 * (1.0 + math.tanh(C_TANH * z_par))
            u_perp = math.tanh(C_TANH * z_perp)
            r_d = math.sqrt(r_min * r_min + u_par * (r_max * r_max - r_min * r_min))
            safe_half_ang = SECTOR_HALF_ANGLE_RAD - math.asin(min(0.9999, a_max / r_d))
            dtheta = beta * max(0.0, safe_half_ang) * u_perp
            ang = theta_k + dtheta
            peaks[idx] = r_d * complex(math.cos(ang), math.sin(ang))
    return peaks


def _recompute_venus_against_carrier(
    ev_live: Dict[str, Any],
    z_num_var: np.ndarray,
    cand: CandidateParams,
) -> Tuple[np.ndarray, np.ndarray]:
    """Recompute Venus's smooth inward pull against z_num_var (preserving |Z_astro| <= A_max)."""
    astro_vecs = np.asarray(ev_live["astro_vecs"], dtype=np.complex128).copy()
    if cand.astro_mode != "legacy_base":
        venus_idx = cpe.BODY_ORDER.index("Venus")
        w_venus = np.asarray(ev_live["eff_weights"]["Venus"], dtype=np.float64)
        lon_venus = np.asarray(ev_live["lons"]["Venus"], dtype=np.float64)
        if cand.longitude_offsets_deg and "Venus" in cand.longitude_offsets_deg:
            lon_venus = (lon_venus + math.radians(float(cand.longitude_offsets_deg["Venus"]))) % (2.0 * np.pi)
        ref_venus = math.radians(DOMICILE_MIDPOINT_DEG["Venus"])
        delta_venus = math.radians(cand.phase_swing_deg) * np.sin(lon_venus - ref_venus)

        r_num = np.abs(z_num_var)
        eps = max(float(cand.venus_radial_eps), 1e-9)
        inward_env = r_num / np.sqrt(r_num * r_num + eps * eps)
        unit_num = np.where(r_num > 1e-12, z_num_var / np.maximum(r_num, 1e-12), 0.0 + 0.0j)
        mag = np.minimum(w_venus * inward_env, r_num)
        astro_vecs[venus_idx] = -mag * unit_num * np.exp(1j * delta_venus)

    z_astro = np.sum(astro_vecs, axis=0)
    return astro_vecs, z_astro


def evaluate_variable_peak_model(
    ut_jds: np.ndarray,
    lst_jds: np.ndarray,
    params: Optional[CandidateParams] = None,
    *,
    beta: float = DEFAULT_PEAK_BETA,
    radial_span_frac: float = DEFAULT_RADIAL_SPAN_FRAC,
    smoothstep_order: int = DEFAULT_SMOOTHSTEP_ORDER,
    _precomputed_peaks: Optional[Tuple[np.ndarray, np.ndarray]] = None,
) -> Dict[str, Any]:
    """Evaluate the CP-6 variable-peak Chrono Phasor model at arrays of (UT, LST) Julian Dates."""
    cand = CandidateParams() if params is None else params
    ut_arr = np.atleast_1d(np.asarray(ut_jds, dtype=np.float64))
    lst_arr = np.atleast_1d(np.asarray(lst_jds, dtype=np.float64))
    if ut_arr.shape != lst_arr.shape:
        raise ValueError(f"ut_jds shape {ut_arr.shape} != lst_jds shape {lst_arr.shape}")

    a_max, r_out, r6 = compute_r_out_and_r6(cand)
    stats = calibrate_interference_stats(cand)

    # Bracket each LST instant between consecutive integer noon Julian Dates [jd0, jd0 + 1]
    jd0 = np.floor(lst_arr).astype(np.int64)
    s = lst_arr - jd0.astype(np.float64)  # in [0, 1)
    h = rational_smoothstep(s, order=smoothstep_order)

    if _precomputed_peaks is not None:
        unique_noons, p_noons = _precomputed_peaks
    else:
        unique_noons = np.unique(np.concatenate([jd0, jd0 + 1]))
        noon_float = unique_noons.astype(np.float64)
        # Calendar-day peak I_d evaluated at Greenwich noon (lon = 0)
        ev_noons = evaluate_candidate(noon_float, noon_float, cand)
        i_noons = np.asarray(ev_noons["z_astro"], dtype=np.complex128)
        k_noons = digit_root_from_noon_jd(unique_noons)
        p_noons = map_interference_to_peak(
            i_noons,
            k_noons,
            a_max=a_max,
            r6=r6,
            beta=beta,
            radial_span_frac=radial_span_frac,
            stats=stats,
        )

    idx0 = np.searchsorted(unique_noons, jd0)
    idx1 = np.searchsorted(unique_noons, jd0 + 1)
    z_num_var = (1.0 - h) * p_noons[idx0] + h * p_noons[idx1]

    # Live CP-0 astrological term at exact birth UT, with Venus recomputed against z_num_var
    ev_live = evaluate_candidate(ut_arr, lst_arr, cand)
    astro_vecs, z_astro = _recompute_venus_against_carrier(ev_live, z_num_var, cand)
    z_tot = z_num_var + z_astro

    classes = np.array([cpe.classify_point(complex(z), r6) for z in z_tot], dtype=np.int64)
    return {
        "z_num": z_num_var,
        "z_astro": z_astro,
        "astro_vecs": astro_vecs,
        "eff_weights": ev_live["eff_weights"],
        "lons": ev_live["lons"],
        "dists_au": ev_live["dists_au"],
        "z_tot": z_tot,
        "xy": np.column_stack([z_tot.real, z_tot.imag]),
        "classes": classes,
        "astro_bound": a_max,
        "r_out": r_out,
        "r6": r6,
        "beta": float(beta),
        "radial_span_frac": float(radial_span_frac),
        "smoothstep_order": int(smoothstep_order),
    }


def compute_cp6_targets(
    ut_jds: np.ndarray,
    lst_jds: np.ndarray,
    params: Optional[CandidateParams] = None,
    *,
    beta: float = DEFAULT_PEAK_BETA,
    radial_span_frac: float = DEFAULT_RADIAL_SPAN_FRAC,
    smoothstep_order: int = DEFAULT_SMOOTHSTEP_ORDER,
) -> Dict[str, Any]:
    """Public target/label function for CP-1 (data prep) and CP-3 (parameter search)."""
    return evaluate_variable_peak_model(
        ut_jds,
        lst_jds,
        params=params,
        beta=beta,
        radial_span_frac=radial_span_frac,
        smoothstep_order=smoothstep_order,
    )


def derive_guaranteed_half_window_analytic(
    a_max: float,
    r6: float,
    beta: float = DEFAULT_PEAK_BETA,
    radial_span_frac: float = DEFAULT_RADIAL_SPAN_FRAC,
    smoothstep_order: int = DEFAULT_SMOOTHSTEP_ORDER,
    cap_hours: float = 6.0,
) -> Dict[str, Any]:
    """Rigorous analytic guaranteed LST half-window h* (hours around noon) for the CP-6 carrier.

    Uses the exact worst-case Euclidean distance D_max between neighbouring peaks
    across all 13 Gregorian calendar transitions (k_0 -> k_1) rather than the loose
    bound |P_{d+-1} - P_d| <= 2.0:
      - If k_0 == 6 or k_1 == 6:  |P_0 - P_1| <= r_max + r_{6,max}
      - If both k_0, k_1 are outer:
          |P_0 - P_1| <= 2 * r_max * sin(0.5 * min(pi, |theta_{k_1} - theta_{k_0}|_mod + 2 * dtheta_max(r_max)))

    At offset dt = h/24 days from noon, the C^{p-1} rational symmetric smoothstep
    h_p(s) = s^p / (s^p + (1 - s)^p) moves Z_num_var(t) from P_d by at most:
      |Z_num_var(t) - P_d| <= h_p(dt) * D_max.

    Every peak P_d has a guaranteed minimum distance m_peak to the complement of
    its own class region:
      - Class 6:      m_6       = R6 - beta * (R6 - A_max)
      - Outer radial: m_rad     = r_min - R6
      - Outer ray:    m_ray     = r_min * sin(pi/8 - beta * (pi/8 - arcsin(A_max / r_min)))
    Subtracting the worst-case astro perturbation |Z_astro| <= A_max gives
      m_net = min(m_6, m_rad, m_ray) - A_max > 0.
    The point is PROVABLY in class k whenever h_p(dt) * D_max < m_net, solved in
    closed form: s* = q / (1 + q) where q = (ratio / (1 - ratio))^(1/p), ratio = m_net / D_max.
    """
    r_inner = r6 + a_max
    r_max = 1.0
    r_min = r_max - radial_span_frac * (r_max - r_inner)
    r6_max = beta * (r6 - a_max)

    m6_net = (1.0 - beta) * (r6 - a_max)
    m_rad_net = r_min - r_inner
    ang_base_rmin = math.asin(min(0.9999, a_max / r_min))
    dtheta_max_rmin = beta * (SECTOR_HALF_ANGLE_RAD - ang_base_rmin)
    m_ray_net = r_min * math.sin(SECTOR_HALF_ANGLE_RAD - dtheta_max_rmin) - a_max
    m_net = min(m6_net, m_rad_net, m_ray_net)

    dtheta_max_rmax = beta * (SECTOR_HALF_ANGLE_RAD - math.asin(min(0.9999, a_max / r_max)))
    d_max = 0.0
    for k0, k1 in GREGORIAN_TRANSITIONS:
        if k0 == 6 or k1 == 6:
            d_pair = r_max + r6_max
        else:
            ang0 = math.radians(cpe.TARGET_ANGLES_DEG[k0])
            ang1 = math.radians(cpe.TARGET_ANGLES_DEG[k1])
            diff = abs(((ang1 - ang0 + math.pi) % (2.0 * math.pi)) - math.pi)
            max_diff = min(math.pi, diff + 2.0 * dtheta_max_rmax)
            d_pair = 2.0 * r_max * math.sin(0.5 * max_diff)
        if d_pair > d_max:
            d_max = d_pair

    if m_net <= 0.0 or d_max <= 0.0:
        raw_h = 0.0
    else:
        ratio = m_net / d_max
        if ratio >= 0.5:
            raw_h = 12.0
        else:
            q = (ratio / (1.0 - ratio)) ** (1.0 / float(smoothstep_order))
            s_star = q / (1.0 + q)
            raw_h = s_star * 24.0

    h_6h = 1.0 / (1.0 + 3.0 ** smoothstep_order)
    analytic_6h_net_margin = m_net - d_max * h_6h
    guaranteed_h = min(float(cap_hours), raw_h)
    return {
        "beta": float(beta),
        "radial_span_frac": float(radial_span_frac),
        "smoothstep_order": int(smoothstep_order),
        "r_min": float(r_min),
        "r_max": float(r_max),
        "r6_max": float(r6_max),
        "d_max_adjacent": float(d_max),
        "m6_net": float(m6_net),
        "m_rad_net": float(m_rad_net),
        "m_ray_net": float(m_ray_net),
        "min_net_margin": float(m_net),
        "analytic_6h_net_margin": float(analytic_6h_net_margin),
        "raw_half_window_hours": float(raw_h),
        "guaranteed_half_window_hours": float(guaranteed_h),
        "contains_0900_lst": bool(guaranteed_h >= 3.0),
        "covers_0600_1800_lst": bool(raw_h >= 6.0 and analytic_6h_net_margin > 0.0),
    }


def prove_1900_2030_fidelity(
    params: Optional[CandidateParams] = None,
    *,
    beta: float = DEFAULT_PEAK_BETA,
    radial_span_frac: float = DEFAULT_RADIAL_SPAN_FRAC,
    smoothstep_order: int = DEFAULT_SMOOTHSTEP_ORDER,
    test_hours_lst: Sequence[float] = (6.0, 6.5, 7.0, 8.0, 9.0, 10.5, 12.0, 13.5, 15.0, 16.0, 17.0, 17.5, 18.0),
    test_longitudes_deg: Sequence[float] = (-180.0, -120.0, -60.0, 0.0, 60.0, 120.0, 180.0),
) -> Dict[str, Any]:
    """Verify 100% numerology fidelity & |Z_tot| <= R_out across EVERY day 1900-01-01 .. 2030-12-31.

    Checks all window edges and a dense grid of off-noon LST hours at lon = 0, plus
    window edges and key hours across longitudes -180..+180 (UT = LST - lon/15).
    """
    cand = CandidateParams() if params is None else params
    start = datetime.date(1900, 1, 1)
    end = datetime.date(2030, 12, 31)
    n_days = (end - start).days + 1
    base_jd = start.toordinal() + 1721425
    noon_jds = np.arange(base_jd, base_jd + n_days, dtype=np.int64)
    true_k = digit_root_from_noon_jd(noon_jds)

    a_max, r_out, r6 = compute_r_out_and_r6(cand)
    stats = calibrate_interference_stats(cand)

    # Precompute daily peaks once for [base_jd - 1 .. base_jd + n_days]
    all_noons = np.arange(base_jd - 1, base_jd + n_days + 1, dtype=np.int64)
    ev_all_noons = evaluate_candidate(all_noons.astype(np.float64), all_noons.astype(np.float64), cand)
    i_all = np.asarray(ev_all_noons["z_astro"], dtype=np.complex128)
    k_all = digit_root_from_noon_jd(all_noons)
    p_all = map_interference_to_peak(
        i_all, k_all, a_max=a_max, r6=r6, beta=beta, radial_span_frac=radial_span_frac, stats=stats
    )
    precomp = (all_noons, p_all)

    max_r = 0.0
    worst_matches = n_days
    per_hour: Dict[str, float] = {}

    for hr in test_hours_lst:
        lst_jds = noon_jds.astype(np.float64) + (float(hr) - 12.0) / 24.0
        ev = evaluate_variable_peak_model(
            lst_jds,
            lst_jds,
            cand,
            beta=beta,
            radial_span_frac=radial_span_frac,
            smoothstep_order=smoothstep_order,
            _precomputed_peaks=precomp,
        )
        matches = int(np.sum(ev["classes"] == true_k))
        worst_matches = min(worst_matches, matches)
        max_r = max(max_r, float(np.max(np.abs(ev["z_tot"]))))
        per_hour[f"{hr:04.1f}h"] = float(matches / n_days)

    # Cross-longitude check across -180..+180 at window edges and key daytime hours
    lon_hours = sorted({float(min(test_hours_lst)), 9.0, 12.0, 15.0, float(max(test_hours_lst))})
    per_lon: Dict[str, float] = {}
    for lon in test_longitudes_deg:
        lon_worst = n_days
        for hr in lon_hours:
            lst_jds = noon_jds.astype(np.float64) + (hr - 12.0) / 24.0
            ut_jds = lst_jds - float(lon) / 360.0
            ev = evaluate_variable_peak_model(
                ut_jds,
                lst_jds,
                cand,
                beta=beta,
                radial_span_frac=radial_span_frac,
                smoothstep_order=smoothstep_order,
                _precomputed_peaks=precomp,
            )
            matches = int(np.sum(ev["classes"] == true_k))
            lon_worst = min(lon_worst, matches)
            worst_matches = min(worst_matches, matches)
            max_r = max(max_r, float(np.max(np.abs(ev["z_tot"]))))
        per_lon[f"{lon:+.0f}deg"] = float(lon_worst / n_days)

    return {
        "n_days": n_days,
        "beta": float(beta),
        "radial_span_frac": float(radial_span_frac),
        "smoothstep_order": int(smoothstep_order),
        "r_out": float(r_out),
        "r6": float(r6),
        "max_abs_z_tot": float(max_r),
        "within_r_out": bool(max_r <= r_out + 1e-12),
        "all_100pct_fidelity": bool(worst_matches == n_days),
        "fidelity_by_lst_hour": per_hour,
        "fidelity_by_longitude": per_lon,
    }


def check_cp6_alignment(
    params: Optional[CandidateParams] = None,
    *,
    beta: float = DEFAULT_PEAK_BETA,
    radial_span_frac: float = DEFAULT_RADIAL_SPAN_FRAC,
    smoothstep_order: int = DEFAULT_SMOOTHSTEP_ORDER,
) -> Dict[str, Any]:
    """Run all CP-0 alignment guardrails (a, b, c) directly on the CP-6 variable-peak output."""
    cand = CandidateParams() if params is None else params
    violations: List[str] = []

    jpl_lon_err, jpl_dist_err, jpl_violations = _check_jpl_de441(cand)
    violations.extend(jpl_violations)

    a_max, r_out, r6 = compute_r_out_and_r6(cand)
    win = derive_guaranteed_half_window_analytic(
        a_max, r6, beta=beta, radial_span_frac=radial_span_frac, smoothstep_order=smoothstep_order
    )
    active_h = float(win["guaranteed_half_window_hours"])

    rows = list(_default_benchmark_rows())
    records, _ = resolve_birth_times_batch(rows, half_window_hours=active_h)
    expected_drs = np.array([digit_root(r.dob.day) for r in records], dtype=np.int64)

    # 1. Noon anchor accuracy
    noon_jds = np.array([noon_jd(r.dob) for r in records], dtype=np.float64)
    noon_ut_jds = np.array([noon_jd(r.dob) - r.lon_deg / 360.0 for r in records], dtype=np.float64)
    ev_noon = evaluate_variable_peak_model(
        noon_ut_jds, noon_jds, cand, beta=beta, radial_span_frac=radial_span_frac, smoothstep_order=smoothstep_order
    )
    noon_acc = float(np.mean(ev_noon["classes"] == expected_drs))
    if noon_acc < MIN_NOON_ANCHOR_ACCURACY:
        violations.append(f"numerology: noon_anchor_accuracy {noon_acc:.4f} < {MIN_NOON_ANCHOR_ACCURACY:.4f}")

    # 2. Resolved 09:00 civil / clamped-LST fidelity
    ut_jds = np.array([r.ut_jd for r in records], dtype=np.float64)
    lst_jds = np.array([r.lst_jd for r in records], dtype=np.float64)
    ev = evaluate_variable_peak_model(
        ut_jds, lst_jds, cand, beta=beta, radial_span_frac=radial_span_frac, smoothstep_order=smoothstep_order
    )
    z_tot = np.asarray(ev["z_tot"], dtype=np.complex128)
    z_num = np.asarray(ev["z_num"], dtype=np.complex128)
    astro_vecs = np.asarray(ev["astro_vecs"], dtype=np.complex128)
    classes = np.asarray(ev["classes"], dtype=np.int64)

    bt_fidelity = float(np.mean(classes == expected_drs))
    if bt_fidelity < 1.0:
        violations.append(f"numerology: birth_time_fidelity {bt_fidelity:.6f} < 1.0")

    # 3. 2D target geometry non-degeneracy
    max_z_tot = float(np.max(np.abs(z_tot)))
    if max_z_tot > r_out + 1e-9:
        violations.append(f"geometry: max |Z_tot| ({max_z_tot:.6f}) exceeds R_out ({r_out:.6f})")
    rms_radius = float(np.sqrt(np.mean(np.abs(z_tot) ** 2)))
    if rms_radius < MIN_TARGET_RMS_RADIUS:
        violations.append(f"geometry: target RMS radius {rms_radius:.4f} < {MIN_TARGET_RMS_RADIUS:.4f}")
    class_counts = np.bincount(classes, minlength=10)[1:10]
    if np.any(class_counts == 0):
        violations.append("geometry: unpopulated classes")

    # 4. Chaldean per-planet own-region pull + Venus inward pull against z_num_var
    body_idx = {b: i for i, b in enumerate(cpe.BODY_ORDER)}
    own_region_share: Dict[str, float] = {}
    mean_cos_align: Dict[str, float] = {}
    for b in OUTER_CHALDEAN_BODIES:
        v = astro_vecs[body_idx[b]]
        mags = np.abs(v)
        num_b = CHALDEAN_PLANET_TO_NUMBER[b]
        theta_rad = math.radians(cpe.TARGET_ANGLES_DEG[num_b])
        diff = (np.angle(v) - theta_rad + np.pi) % (2.0 * np.pi) - np.pi
        share = float(np.mean((mags > 0.0) & (np.abs(diff) < SECTOR_HALF_ANGLE_RAD)))
        cos_mean = float(np.mean(np.where(mags > 0.0, np.cos(diff), 0.0)))
        own_region_share[b] = share
        mean_cos_align[b] = cos_mean
        if share < 1.0:
            violations.append(f"astro: {b} own-sector pull share {share:.4f} < 1.0")
        if cos_mean <= SECTOR_COS_THRESHOLD:
            violations.append(f"astro: {b} mean cosine {cos_mean:.4f} <= {SECTOR_COS_THRESHOLD:.4f}")

    v_venus = astro_vecs[body_idx["Venus"]]
    r_num = np.abs(z_num)
    non_center = r_num > 1e-9
    if np.any(non_center):
        radial_dot = np.real(v_venus[non_center] * np.conj(z_num[non_center]))
        inward_cos = -radial_dot / np.maximum(np.abs(v_venus[non_center]) * r_num[non_center], 1e-15)
        venus_inward_share = float(np.mean(inward_cos > SECTOR_COS_THRESHOLD))
    else:
        venus_inward_share = 1.0
    if venus_inward_share < 1.0:
        violations.append(f"astro: Venus inward pull share {venus_inward_share:.4f} < 1.0")

    return {
        "passed": len(violations) == 0,
        "violations": violations,
        "guaranteed_half_window_hours": active_h,
        "raw_half_window_hours": float(win["raw_half_window_hours"]),
        "analytic_6h_net_margin": float(win["analytic_6h_net_margin"]),
        "noon_anchor_accuracy": noon_acc,
        "birth_time_fidelity": bt_fidelity,
        "target_rms_radius": rms_radius,
        "max_z_tot": max_z_tot,
        "r_out": float(r_out),
        "r6": float(r6),
        "jpl_max_lon_err_deg": float(jpl_lon_err),
        "jpl_max_dist_rel_err": float(jpl_dist_err),
        "planet_own_region_share": own_region_share,
        "planet_mean_cos_alignment": mean_cos_align,
        "venus_inward_share": venus_inward_share,
    }


def compute_within_class_spread(
    ut_jds: np.ndarray,
    lst_jds: np.ndarray,
    params: Optional[CandidateParams] = None,
    *,
    beta: float = DEFAULT_PEAK_BETA,
    radial_span_frac: float = DEFAULT_RADIAL_SPAN_FRAC,
    smoothstep_order: int = DEFAULT_SMOOTHSTEP_ORDER,
) -> Dict[str, Any]:
    """Report within-class 2D target variance and class-only vs peak R^2 ceiling."""
    cand = CandidateParams() if params is None else params
    ev = evaluate_variable_peak_model(
        ut_jds, lst_jds, cand, beta=beta, radial_span_frac=radial_span_frac, smoothstep_order=smoothstep_order
    )
    xy = ev["xy"]
    cls = ev["classes"]

    total_var = float(np.mean(np.sum((xy - xy.mean(axis=0)) ** 2, axis=1)))
    rms_radius = float(np.sqrt(np.mean(np.sum(xy * xy, axis=1))))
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
        "radial_span_frac": float(radial_span_frac),
        "smoothstep_order": int(smoothstep_order),
        "n_points": int(len(xy)),
        "target_rms_radius": round(rms_radius, 6),
        "total_2d_variance": round(total_var, 6),
        "within_class_2d_variance": round(within_var, 6),
        "within_class_fraction": round(within_var / max(total_var, 1e-12), 6),
        "r2_ceiling_class_only": round(r2_ceiling_class_only, 6),
        "r2_ceiling_with_peaks": 1.0,
        "per_class_2d_variance": per_class_var,
    }
