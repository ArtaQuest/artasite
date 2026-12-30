"""Reference CP-0 astro-numerology alignment guardrail checker.

Verifies every candidate parameter set against:
  (a) Numerology fidelity (immutable digit-root rule, >=95% noon accuracy,
      100% fidelity under the guaranteed-LST 09:00 civil birth-time rule,
      and 2D target non-degeneracy);
  (b) Astronomical fidelity (real ephemeris only, JPL DE441 < 0.10 deg / < 0.2%);
  (c) Astrological consistency (Chaldean/Cheiro own-region pull for all 9
      bodies including Venus inward pull and valid Pluto handling) plus
      alignment metrics with exact chance levels.
"""

from __future__ import annotations

import datetime
import json
import math
import sys
from dataclasses import asdict, dataclass
from pathlib import Path
from typing import Dict, List, Optional, Sequence, Tuple

import numpy as np

_MODEL_DIR = str(Path(__file__).resolve().parent.parent / "model")
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)

import chrono_phasor_ennead as cpe  # noqa: E402

try:
    from .astro_term import (
        CHALDEAN_BODIES,
        CHALDEAN_PLANET_TO_NUMBER,
        MODERN_SIGN_RULERS,
        OUTER_CHALDEAN_BODIES,
        TRADITIONAL_SIGN_RULERS,
        CandidateParams,
        compute_r_out_and_r6,
        effective_body_multiplier,
        evaluate_candidate,
    )
    from .birth_time import (
        DEFAULT_CAP_HALF_WINDOW_HOURS,
        BirthTimeSummary,
        compute_guaranteed_half_window,
        digit_root,
        noon_jd,
        resolve_birth_times_batch,
    )
except ImportError:  # pragma: no cover - direct CLI execution fallback
    _ALIGN_DIR = str(Path(__file__).resolve().parent)
    if _ALIGN_DIR not in sys.path:
        sys.path.insert(0, _ALIGN_DIR)
    from astro_term import (  # type: ignore[no-redef]
        CHALDEAN_BODIES,
        CHALDEAN_PLANET_TO_NUMBER,
        MODERN_SIGN_RULERS,
        OUTER_CHALDEAN_BODIES,
        TRADITIONAL_SIGN_RULERS,
        CandidateParams,
        compute_r_out_and_r6,
        effective_body_multiplier,
        evaluate_candidate,
    )
    from birth_time import (  # type: ignore[no-redef]
        DEFAULT_CAP_HALF_WINDOW_HOURS,
        BirthTimeSummary,
        compute_guaranteed_half_window,
        digit_root,
        noon_jd,
        resolve_birth_times_batch,
    )

# NASA JPL Horizons DE441 reference checkpoints on 2027-01-15 12:00 UTC and 2027-07-01 12:00 UTC
JPL_DE441_CHECKPOINTS: Dict[str, Tuple[Tuple[float, float], Tuple[float, float]]] = {
    "Sun": ((295.1006, 0.983644), (99.4512, 1.016685)),
    "Moon": ((20.7462, 0.002568), (63.0297, 0.002461)),
    "Mercury": ((303.7748, 1.343884), (87.8979, 0.608158)),
    "Venus": ((248.6457, 0.763377), (88.0601, 1.689002)),
    "Mars": ((160.2703, 0.807537), (172.3593, 1.570031)),
    "Jupiter": ((145.2631, 4.466751), (145.2183, 6.044870)),
    "Saturn": ((9.0568, 9.626448), (26.5838, 9.601385)),
    "Uranus": ((61.9315, 18.816431), (67.7474, 20.248863)),
    "Neptune": ((1.9356, 30.248741), (6.6397, 29.804569)),
    "Pluto": ((304.7958, 36.650580), (306.5767, 34.895683)),
}

MIN_NOON_ANCHOR_ACCURACY = 0.95
MIN_TARGET_RMS_RADIUS = 0.80
JPL_MAX_LON_ERR_DEG = 0.10
JPL_MAX_DIST_REL_ERR = 0.002
SECTOR_COS_THRESHOLD = math.cos(math.radians(22.5))


@dataclass
class AlignmentReport:
    """Structured CP-0 alignment check result."""

    passed: bool
    violations: List[str]
    astro_bound: float
    r_out: float
    r6: float
    guaranteed_half_window_hours: float
    raw_max_half_window_hours: float
    min_window_net_margin: float
    noon_anchor_accuracy: float
    birth_time_fidelity: float
    birth_time_summary: Dict[str, object]
    target_rms_radius: float
    max_z_tot: float
    jpl_max_lon_err_deg: float
    jpl_max_dist_rel_err: float
    planet_own_region_share: Dict[str, float]
    planet_mean_cos_alignment: Dict[str, float]
    venus_inward_share: float
    alignment_metrics: Dict[str, Dict[str, float]]


def _default_benchmark_rows() -> List[Tuple[datetime.date, Optional[float], Optional[str]]]:
    """Deterministic multi-year, multi-timezone benchmark covering leap years, clamping & fallback."""
    places: List[Tuple[Optional[float], Optional[str]]] = [
        (28.9784, "Europe/Istanbul"),     # +3h vs +1.93h solar -> civil 09:00 ~ 07:56 LST (in window)
        (32.8597, "Europe/Istanbul"),     # Ankara
        (-73.5673, "America/Toronto"),    # Montreal
        (-0.1276, "Europe/London"),       # London
        (139.6917, "Asia/Tokyo"),         # Tokyo
        (87.6168, "Asia/Shanghai"),       # Urumqi (+8h civil vs +5.84h solar -> ~06:50 LST, near edge)
        (-9.1393, "Europe/Madrid"),       # Western Iberia on CET/CEST (can push near 06:00 LST)
        (None, None),                     # Ungeocodable fallback
    ]
    rows: List[Tuple[datetime.date, Optional[float], Optional[str]]] = []
    # Full leap year (2024: 366 days) + non-leap year (2027: 365 days) = 731 births
    start_dates = [datetime.date(2024, 1, 1), datetime.date(2027, 1, 1)]
    lengths = [366, 365]
    idx = 0
    for start, length in zip(start_dates, lengths):
        for offset in range(length):
            d = start + datetime.timedelta(days=offset)
            lon, tz = places[idx % len(places)]
            rows.append((d, lon, tz))
            idx += 1
    return rows


def _marginal_chance(a: np.ndarray, b: np.ndarray) -> float:
    """Exact marginal-product chance agreement sum_k P(a==k) * P(b==k) over classes 1..9."""
    pa = np.bincount(a, minlength=10)[1:10] / float(len(a))
    pb = np.bincount(b, minlength=10)[1:10] / float(len(b))
    return float(np.sum(pa * pb))


def _check_jpl_de441(params: CandidateParams) -> Tuple[float, float, List[str]]:
    """Verify ephemeris against NASA JPL DE441 checkpoints."""
    violations: List[str] = []
    if not params.use_real_ephemeris:
        violations.append("astronomical: use_real_ephemeris must be True")
    if params.longitude_offsets_deg:
        nonzero = {k: v for k, v in params.longitude_offsets_deg.items() if abs(float(v)) > 0.0}
        if nonzero:
            violations.append(f"astronomical: fitted/shifted longitude offsets forbidden: {nonzero}")

    ts = np.array([15.0, 182.0], dtype=np.float64)
    lons, dists, _, _, _, _ = cpe.evaluate_ephemeris_and_phasors(ts)
    max_lon_err = 0.0
    max_dist_err = 0.0
    for b, refs in JPL_DE441_CHECKPOINTS.items():
        offset_deg = 0.0
        if params.longitude_offsets_deg and b in params.longitude_offsets_deg:
            offset_deg = float(params.longitude_offsets_deg[b])
        for i, (ref_lon, ref_d) in enumerate(refs):
            lon_deg = (math.degrees(float(lons[b][i])) + offset_deg) % 360.0
            lon_err = abs(((lon_deg - ref_lon + 180.0) % 360.0) - 180.0)
            dist_rel_err = abs(float(dists[b][i]) - ref_d) / ref_d
            max_lon_err = max(max_lon_err, lon_err)
            max_dist_err = max(max_dist_err, dist_rel_err)
            if lon_err >= JPL_MAX_LON_ERR_DEG:
                violations.append(
                    f"astronomical: {b}[{i}] longitude error {lon_err:.4f} deg >= {JPL_MAX_LON_ERR_DEG}"
                )
            if dist_rel_err >= JPL_MAX_DIST_REL_ERR:
                violations.append(
                    f"astronomical: {b}[{i}] distance rel error {dist_rel_err:.4%} >= {JPL_MAX_DIST_REL_ERR:.2%}"
                )
    return float(max_lon_err), float(max_dist_err), violations


def check_alignment(
    params: CandidateParams,
    birth_rows: Optional[Sequence[Tuple[datetime.date | str, Optional[float], Optional[str]]]] = None,
    min_noon_accuracy: float = MIN_NOON_ANCHOR_ACCURACY,
    cap_half_window_hours: float = DEFAULT_CAP_HALF_WINDOW_HOURS,
) -> AlignmentReport:
    """Run all CP-0 alignment guardrails and metrics on `params`."""
    violations: List[str] = []

    # --- Structural & immutability checks ---
    if params.digit_root_rule != "day_of_month":
        violations.append(f"numerology: digit_root_rule must be 'day_of_month', got {params.digit_root_rule!r}")
    if params.target_angles_deg is not None and params.target_angles_deg != cpe.TARGET_ANGLES_DEG:
        violations.append("numerology: TARGET_ANGLES_DEG is fixed and cannot be modified")
    if params.sector_to_p is not None and params.sector_to_p != cpe.SECTOR_TO_P:
        violations.append("numerology: SECTOR_TO_P is fixed and cannot be modified")
    if not math.isfinite(params.A_astro) or params.A_astro <= 0.0:
        violations.append(f"params: A_astro must be finite and > 0, got {params.A_astro}")
    if not math.isfinite(params.gamma) or params.gamma < 0.0:
        violations.append(f"params: gamma must be finite and >= 0, got {params.gamma}")
    if not math.isfinite(params.venus_radial_eps) or not (0.0 < params.venus_radial_eps <= 0.25):
        violations.append(
            f"astro: venus_radial_eps must be finite and in (0.0, 0.25], got {params.venus_radial_eps}"
        )
    if params.r6_mode not in ("equal_area", "custom"):
        violations.append(
            f"geometry: r6_mode must be 'equal_area' or 'custom', got {params.r6_mode!r}"
        )
    elif params.r6_mode == "custom":
        if params.r6_override is None or not math.isfinite(float(params.r6_override)):
            violations.append(
                f"geometry: r6_mode='custom' requires a finite r6_override, got {params.r6_override!r}"
            )
    if params.astro_mode not in ("aligned_chaldean", "legacy_base"):
        violations.append(f"astro: unsupported astro_mode {params.astro_mode!r}")
    if params.astro_mode == "aligned_chaldean":
        if not math.isfinite(params.phase_swing_deg) or not (0.0 <= params.phase_swing_deg <= 22.0):
            violations.append(
                f"astro: phase_swing_deg must be finite and in [0.0, 22.0], got {params.phase_swing_deg}"
            )
        if not math.isfinite(params.dignity_strength) or not (0.0 <= params.dignity_strength <= 0.5):
            violations.append(
                f"astro: dignity_strength must be finite and in [0.0, 0.5], got {params.dignity_strength}"
            )
        if params.pluto_mode not in ("zero", "mars_co_ruler"):
            violations.append(
                f"astro: pluto_mode must be 'zero' or 'mars_co_ruler', got {params.pluto_mode!r}"
            )
        for b in CHALDEAN_BODIES:
            m_b = effective_body_multiplier(params, b)
            if not math.isfinite(m_b) or m_b <= 0.0:
                violations.append(f"astro: Chaldean body {b} multiplier must be finite and > 0")
        if params.pluto_mode == "mars_co_ruler":
            m_pluto = effective_body_multiplier(params, "Pluto")
            m_mars = effective_body_multiplier(params, "Mars")
            if not math.isfinite(m_pluto) or m_pluto < 0.0 or m_pluto > m_mars:
                violations.append(
                    f"astro: Pluto multiplier ({m_pluto}) must be finite and in [0, Mars multiplier ({m_mars})]"
                )
    else:
        violations.append("astro: legacy_base astro_mode is not Chaldean-aligned")

    # --- (b) Astronomical fidelity ---
    jpl_lon_err, jpl_dist_err, jpl_violations = _check_jpl_de441(params)
    violations.extend(jpl_violations)

    # --- Analytic bounds & guaranteed LST window ---
    finite_scalars = (
        math.isfinite(params.A_astro)
        and math.isfinite(params.gamma)
        and params.gamma >= 0.0
        and math.isfinite(params.phase_swing_deg)
        and math.isfinite(params.dignity_strength)
        and math.isfinite(params.venus_radial_eps)
    )
    if finite_scalars:
        a_max, r_out, r6 = compute_r_out_and_r6(params)
    else:
        a_max, r_out, r6 = float("nan"), float("nan"), float("nan")

    if not (math.isfinite(a_max) and a_max >= 0.0):
        violations.append(f"geometry: astro_bound ({a_max}) must be finite and >= 0")
    if not (math.isfinite(r6) and math.isfinite(r_out) and 0.0 < r6 < r_out):
        violations.append(f"geometry: r6 ({r6}) must be finite and strictly inside (0, r_out={r_out})")

    valid_bounds = (
        finite_scalars
        and math.isfinite(a_max)
        and a_max >= 0.0
        and math.isfinite(r_out)
        and math.isfinite(r6)
        and 0.0 < r6 < r_out
    )
    if not valid_bounds:
        return AlignmentReport(
            passed=False,
            violations=violations,
            astro_bound=a_max,
            r_out=r_out,
            r6=r6,
            guaranteed_half_window_hours=0.0,
            raw_max_half_window_hours=0.0,
            min_window_net_margin=float("nan"),
            noon_anchor_accuracy=0.0,
            birth_time_fidelity=0.0,
            birth_time_summary={},
            target_rms_radius=float("nan"),
            max_z_tot=float("nan"),
            jpl_max_lon_err_deg=jpl_lon_err,
            jpl_max_dist_rel_err=jpl_dist_err,
            planet_own_region_share={},
            planet_mean_cos_alignment={},
            venus_inward_share=0.0,
            alignment_metrics={},
        )

    active_h, raw_max_h, min_net_margin = compute_guaranteed_half_window(
        a_max, r6, cap_hours=cap_half_window_hours
    )

    # --- Evaluate on benchmark or supplied birth rows ---
    rows = list(_default_benchmark_rows() if birth_rows is None else birth_rows)
    records, bt_summary = resolve_birth_times_batch(rows, half_window_hours=active_h)

    # 1. Local solar noon evaluation (for noon-anchor accuracy)
    noon_jds = np.array([noon_jd(r.dob) for r in records], dtype=np.float64)
    noon_ut_jds = np.array([noon_jd(r.dob) - r.lon_deg / 360.0 for r in records], dtype=np.float64)
    expected_drs = np.array([digit_root(r.dob.day) for r in records], dtype=np.int64)
    eval_noon = evaluate_candidate(noon_ut_jds, noon_jds, params)
    noon_acc = float(np.mean(eval_noon["classes"] == expected_drs))  # type: ignore[index]
    if noon_acc < min_noon_accuracy:
        violations.append(
            f"numerology: noon_anchor_accuracy {noon_acc:.4f} < {min_noon_accuracy:.4f}"
        )

    # 2. Resolved 09:00 civil / clamped-LST evaluation
    ut_jds = np.array([r.ut_jd for r in records], dtype=np.float64)
    lst_jds = np.array([r.lst_jd for r in records], dtype=np.float64)
    ev = evaluate_candidate(ut_jds, lst_jds, params)
    z_tot: np.ndarray = ev["z_tot"]  # type: ignore[assignment]
    z_num: np.ndarray = ev["z_num"]  # type: ignore[assignment]
    z_astro: np.ndarray = ev["z_astro"]  # type: ignore[assignment]
    astro_vecs: np.ndarray = ev["astro_vecs"]  # type: ignore[assignment]
    eff_weights: Dict[str, np.ndarray] = ev["eff_weights"]  # type: ignore[assignment]
    lons: Dict[str, np.ndarray] = ev["lons"]  # type: ignore[assignment]
    classes: np.ndarray = ev["classes"]  # type: ignore[assignment]

    bt_fidelity = float(np.mean(classes == expected_drs))
    if active_h <= 0.0:
        violations.append(
            f"numerology: guaranteed LST half-window collapsed to 0 (astro_bound={a_max:.4f}, r6={r6:.4f})"
        )
    elif bt_fidelity < 1.0:
        violations.append(
            f"numerology: birth_time_fidelity {bt_fidelity:.6f} < 1.0 under guaranteed window ±{active_h:.2f}h"
        )

    # 3. 2D target geometry non-degeneracy
    max_z_tot = float(np.max(np.abs(z_tot)))
    if max_z_tot > r_out + 1e-9:
        violations.append(f"geometry: max |Z_tot| ({max_z_tot:.6f}) exceeds R_out ({r_out:.6f})")
    rms_radius = float(np.sqrt(np.mean(np.abs(z_tot) ** 2)))
    if rms_radius < MIN_TARGET_RMS_RADIUS:
        violations.append(
            f"geometry: target RMS radius {rms_radius:.4f} < {MIN_TARGET_RMS_RADIUS:.4f}"
        )
    class_counts = np.bincount(classes, minlength=10)[1:10]
    if np.any(class_counts == 0):
        missing = [k + 1 for k, c in enumerate(class_counts) if c == 0]
        violations.append(f"geometry: unpopulated classes {missing}")

    # --- (c) Astrological consistency: per-planet own-region pull ---
    body_idx = {b: i for i, b in enumerate(cpe.BODY_ORDER)}
    own_region_share: Dict[str, float] = {}
    mean_cos_align: Dict[str, float] = {}

    for b in OUTER_CHALDEAN_BODIES:
        v = astro_vecs[body_idx[b]]
        mags = np.abs(v)
        num_b = CHALDEAN_PLANET_TO_NUMBER[b]
        theta_rad = math.radians(cpe.TARGET_ANGLES_DEG[num_b])
        angles = np.angle(v)
        diff = (angles - theta_rad + np.pi) % (2.0 * np.pi) - np.pi
        in_sector = (mags > 0.0) & (np.abs(diff) < math.radians(22.5))
        share = float(np.mean(in_sector))
        cos_mean = float(np.mean(np.where(mags > 0.0, np.cos(diff), 0.0)))
        own_region_share[b] = share
        mean_cos_align[b] = cos_mean
        if share < 1.0:
            violations.append(f"astro: {b} (number {num_b}) own-sector pull share {share:.4f} < 1.0")
        if cos_mean <= SECTOR_COS_THRESHOLD:
            violations.append(
                f"astro: {b} mean cosine alignment {cos_mean:.4f} <= {SECTOR_COS_THRESHOLD:.4f}"
            )

    # Venus (6 = center disc): strictly inward pull within 22.5 deg cone when |Z_num| > 0, zero when Z_num == 0
    v_venus = astro_vecs[body_idx["Venus"]]
    r_num = np.abs(z_num)
    non_center = r_num > 1e-9
    if np.any(non_center):
        radial_dot = np.real(v_venus[non_center] * np.conj(z_num[non_center]))
        inward_cos = -radial_dot / np.maximum(np.abs(v_venus[non_center]) * r_num[non_center], 1e-15)
        inward_ok = (
            (np.abs(v_venus[non_center]) > 0.0)
            & (radial_dot < 0.0)
            & (inward_cos > SECTOR_COS_THRESHOLD)
            & (np.abs(z_num[non_center] + v_venus[non_center]) <= r_num[non_center] + 1e-12)
        )
        venus_inward_share = float(np.mean(inward_ok))
        venus_cos = float(np.mean(inward_cos))
    else:
        venus_inward_share = 1.0
        venus_cos = 1.0

    # Also check Venus on exact noon 6-days (Z_num == 0): must not push outward
    z_num_noon: np.ndarray = eval_noon["z_num"]  # type: ignore[assignment]
    v_venus_noon = eval_noon["astro_vecs"][body_idx["Venus"]]  # type: ignore[index]
    noon_center = np.abs(z_num_noon) < 1e-9
    if np.any(noon_center) and float(np.max(np.abs(v_venus_noon[noon_center]))) > 1e-9:
        violations.append("astro: Venus must vanish at Z_num == 0 (6-day noon) so it never pushes outward")

    own_region_share["Venus"] = venus_inward_share
    mean_cos_align["Venus"] = venus_cos
    if venus_inward_share < 1.0:
        violations.append(f"astro: Venus (6) inward pull share {venus_inward_share:.4f} < 1.0")
    if venus_cos <= SECTOR_COS_THRESHOLD:
        violations.append(
            f"astro: Venus inward cosine alignment {venus_cos:.4f} <= {SECTOR_COS_THRESHOLD:.4f}"
        )

    # --- Alignment metrics with exact chance levels ---
    # 1. Relative-dominant planet vs class
    rel_matrix = np.zeros((len(CHALDEAN_BODIES), len(records)), dtype=np.float64)
    for i, b in enumerate(CHALDEAN_BODIES):
        w_b = eff_weights[b]
        mean_w = float(np.mean(w_b))
        rel_matrix[i] = w_b / mean_w if mean_w > 0.0 else 0.0
    dom_idx = np.argmax(rel_matrix, axis=0)
    dom_nums = np.array([CHALDEAN_PLANET_TO_NUMBER[CHALDEAN_BODIES[i]] for i in dom_idx], dtype=np.int64)
    rel_dom_agree = float(np.mean(classes == dom_nums))
    rel_dom_chance = _marginal_chance(classes, dom_nums)

    # 2. Sun sign ruler (traditional & modern) vs class
    sun_sign_idx = (np.floor(np.degrees(lons["Sun"]) / 30.0).astype(int)) % 12
    sun_trad_nums = np.array(
        [CHALDEAN_PLANET_TO_NUMBER[TRADITIONAL_SIGN_RULERS[s]] for s in sun_sign_idx], dtype=np.int64
    )
    sun_mod_nums = np.array(
        [CHALDEAN_PLANET_TO_NUMBER[MODERN_SIGN_RULERS[s]] for s in sun_sign_idx], dtype=np.int64
    )

    # 3. Moon sign ruler (traditional & modern) vs class
    moon_sign_idx = (np.floor(np.degrees(lons["Moon"]) / 30.0).astype(int)) % 12
    moon_trad_nums = np.array(
        [CHALDEAN_PLANET_TO_NUMBER[TRADITIONAL_SIGN_RULERS[s]] for s in moon_sign_idx], dtype=np.int64
    )
    moon_mod_nums = np.array(
        [CHALDEAN_PLANET_TO_NUMBER[MODERN_SIGN_RULERS[s]] for s in moon_sign_idx], dtype=np.int64
    )

    # 4. Astro-residual alignment with relative-dominant outer planet's Chaldean direction
    outer_mask = dom_nums != 6
    if np.any(outer_mask):
        dom_angles = np.array(
            [math.radians(cpe.TARGET_ANGLES_DEG[int(k)]) for k in dom_nums[outer_mask]],
            dtype=np.float64,
        )
        proj = np.real(z_astro[outer_mask] * np.exp(-1j * dom_angles))
        astro_res_align = float(np.mean(proj > 0.0))
    else:
        astro_res_align = 0.0

    alignment_metrics = {
        "rel_dominant_planet_vs_class": {
            "agreement": rel_dom_agree,
            "chance_marginal": rel_dom_chance,
            "chance_uniform": 1.0 / 9.0,
        },
        "sun_sign_ruler_traditional_vs_class": {
            "agreement": float(np.mean(classes == sun_trad_nums)),
            "chance_marginal": _marginal_chance(classes, sun_trad_nums),
            "chance_uniform": 1.0 / 9.0,
        },
        "sun_sign_ruler_modern_vs_class": {
            "agreement": float(np.mean(classes == sun_mod_nums)),
            "chance_marginal": _marginal_chance(classes, sun_mod_nums),
            "chance_uniform": 1.0 / 9.0,
        },
        "moon_sign_ruler_traditional_vs_class": {
            "agreement": float(np.mean(classes == moon_trad_nums)),
            "chance_marginal": _marginal_chance(classes, moon_trad_nums),
            "chance_uniform": 1.0 / 9.0,
        },
        "moon_sign_ruler_modern_vs_class": {
            "agreement": float(np.mean(classes == moon_mod_nums)),
            "chance_marginal": _marginal_chance(classes, moon_mod_nums),
            "chance_uniform": 1.0 / 9.0,
        },
        "astro_residual_dom_positive_projection": {
            "agreement": astro_res_align,
            "chance_uniform": 0.5,
        },
    }

    return AlignmentReport(
        passed=(len(violations) == 0),
        violations=violations,
        astro_bound=a_max,
        r_out=r_out,
        r6=r6,
        guaranteed_half_window_hours=active_h,
        raw_max_half_window_hours=raw_max_h,
        min_window_net_margin=min_net_margin,
        noon_anchor_accuracy=noon_acc,
        birth_time_fidelity=bt_fidelity,
        birth_time_summary=asdict(bt_summary),
        target_rms_radius=rms_radius,
        max_z_tot=max_z_tot,
        jpl_max_lon_err_deg=jpl_lon_err,
        jpl_max_dist_rel_err=jpl_dist_err,
        planet_own_region_share=own_region_share,
        planet_mean_cos_alignment=mean_cos_align,
        venus_inward_share=venus_inward_share,
        alignment_metrics=alignment_metrics,
    )


def main() -> int:  # pragma: no cover - CLI entrypoint
    aligned = check_alignment(CandidateParams())
    legacy = check_alignment(CandidateParams.legacy_base())
    print(
        json.dumps(
            {
                "aligned_chaldean": asdict(aligned),
                "legacy_base": asdict(legacy),
            },
            indent=2,
        )
    )
    return 0 if aligned.passed else 1


if __name__ == "__main__":  # pragma: no cover
    raise SystemExit(main())
