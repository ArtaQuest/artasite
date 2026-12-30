"""Chaldean/Cheiro-aligned astrological term, candidate parameter schema, and evaluator.

Implements the CP-0 first fix for astrological consistency:
  - Every outer-sector Chaldean planet (Sun=1, Moon=2, Jupiter=3, Uranus=4,
    Mercury=5, Neptune=7, Saturn=8, Mars=9) pulls strictly into its own
    45-degree Chaldean sector, with in-sector phase swing and zodiacal dignity
    driven solely by its real JPL-validated ephemeris longitude & distance.
  - Venus (6, center disc) pulls smoothly inward toward the origin whenever
    |Z_num| > 0 and vanishes at Z_num = 0 so it never pushes a 6-day outward.
  - Pluto (no Chaldean number) defaults to zero weight (`pluto_mode="zero"`)
    or optional Mars co-rulership (`pluto_mode="mars_co_ruler"`).
  - Also supports `astro_mode="legacy_base"` to reproduce `model/chrono_phasor_ennead.py`
    verbatim for auditing and comparison.
"""

from __future__ import annotations

import math
import sys
from dataclasses import dataclass, field
from pathlib import Path
from typing import Dict, Optional, Tuple

import numpy as np

_MODEL_DIR = str(Path(__file__).resolve().parent.parent / "model")
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)

import chrono_phasor_ennead as cpe  # noqa: E402

# Chaldean / Cheiro number-planet correspondences (fixed by CP-0)
CHALDEAN_NUMBER_TO_BODY: Dict[int, str] = {
    1: "Sun",
    2: "Moon",
    3: "Jupiter",
    4: "Uranus",
    5: "Mercury",
    6: "Venus",
    7: "Neptune",
    8: "Saturn",
    9: "Mars",
}
CHALDEAN_PLANET_TO_NUMBER: Dict[str, int] = {v: k for k, v in CHALDEAN_NUMBER_TO_BODY.items()}
CHALDEAN_BODIES = tuple(CHALDEAN_NUMBER_TO_BODY[k] for k in range(1, 10))
OUTER_CHALDEAN_BODIES = tuple(b for b in CHALDEAN_BODIES if b != "Venus")

# Fixed zodiac domicile midpoints (tropical ecliptic longitude in degrees):
#   Ari 15, Tau 45, Gem 75, Can 105, Leo 135, Vir 165,
#   Lib 195, Sco 225, Sag 255, Cap 285, Aqu 315, Pis 345
DOMICILE_MIDPOINT_DEG: Dict[str, float] = {
    "Sun": 135.0,      # Leo
    "Moon": 105.0,     # Cancer
    "Jupiter": 255.0,  # Sagittarius
    "Uranus": 315.0,   # Aquarius
    "Mercury": 165.0,  # Virgo
    "Venus": 195.0,    # Libra
    "Neptune": 345.0,  # Pisces
    "Saturn": 285.0,   # Capricorn
    "Mars": 15.0,      # Aries
    "Pluto": 225.0,    # Scorpio
}

# 12 tropical zodiac signs (index 0 = Aries [0..30 deg) .. index 11 = Pisces [330..360 deg))
TRADITIONAL_SIGN_RULERS: Tuple[str, ...] = (
    "Mars",     # 0 Aries
    "Venus",    # 1 Taurus
    "Mercury",  # 2 Gemini
    "Moon",     # 3 Cancer
    "Sun",      # 4 Leo
    "Mercury",  # 5 Virgo
    "Venus",    # 6 Libra
    "Mars",     # 7 Scorpio
    "Jupiter",  # 8 Sagittarius
    "Saturn",   # 9 Capricorn
    "Saturn",   # 10 Aquarius
    "Jupiter",  # 11 Pisces
)

# Modern rulerships mapped onto the 9 Chaldean bodies (Scorpio retains Mars=9 since Pluto has no Chaldean number)
MODERN_SIGN_RULERS: Tuple[str, ...] = (
    "Mars",     # 0 Aries
    "Venus",    # 1 Taurus
    "Mercury",  # 2 Gemini
    "Moon",     # 3 Cancer
    "Sun",      # 4 Leo
    "Mercury",  # 5 Virgo
    "Venus",    # 6 Libra
    "Mars",     # 7 Scorpio (Mars co-ruler; Pluto has no Chaldean number)
    "Jupiter",  # 8 Sagittarius
    "Saturn",   # 9 Capricorn
    "Uranus",   # 10 Aquarius
    "Neptune",  # 11 Pisces
)


def default_body_multipliers(pluto_mode: str = "zero") -> Dict[str, float]:
    """Return canonical unit multipliers for all 9 Chaldean bodies (and Pluto per `pluto_mode`)."""
    mults = {b: 1.0 for b in cpe.BODY_ORDER}
    if pluto_mode == "zero":
        mults["Pluto"] = 0.0
    return mults


@dataclass(frozen=True)
class CandidateParams:
    """Candidate parameter set for the Chrono Phasor Ennead."""

    astro_mode: str = "aligned_chaldean"  # "aligned_chaldean" or "legacy_base"
    A_astro: float = cpe.A_ASTRO
    gamma: float = cpe.GAMMA
    body_multipliers: Dict[str, float] = field(default_factory=lambda: default_body_multipliers("zero"))
    phase_swing_deg: float = 18.0
    dignity_strength: float = 0.25
    venus_radial_eps: float = 0.05
    pluto_mode: str = "zero"  # "zero", "mars_co_ruler", or "legacy"
    r6_mode: str = "equal_area"  # "equal_area" or "custom"
    r6_override: Optional[float] = None
    # Immutability guard fields (checker rejects any tampering)
    digit_root_rule: str = "day_of_month"
    use_real_ephemeris: bool = True
    longitude_offsets_deg: Optional[Dict[str, float]] = None
    target_angles_deg: Optional[Dict[int, float]] = None
    sector_to_p: Optional[Dict[int, int]] = None

    @classmethod
    def legacy_base(cls) -> "CandidateParams":
        """Exact reproduction of `model/chrono_phasor_ennead.py` (for audit comparison)."""
        return cls(
            astro_mode="legacy_base",
            A_astro=cpe.A_ASTRO,
            gamma=cpe.GAMMA,
            body_multipliers={b: 1.0 for b in cpe.BODY_ORDER},
            phase_swing_deg=0.0,
            dignity_strength=0.0,
            venus_radial_eps=0.05,
            pluto_mode="legacy",
            r6_mode="equal_area",
        )


def compute_sigma_0(gamma: float) -> float:
    """Timeless solar-normalized reference sum Sigma_0(gamma)."""
    return float(
        sum(
            ((cpe.MASS_KG[b] / (cpe.MEAN_DIST_AU[b] * cpe.AU_M)) / cpe.PHI_SUN_0) ** gamma
            for b in cpe.BODY_ORDER
        )
    )


def effective_body_multiplier(params: CandidateParams, body: str) -> float:
    """Effective non-negative multiplier for `body`, respecting `pluto_mode`."""
    if body == "Pluto" and params.pluto_mode == "zero":
        return 0.0
    return float(params.body_multipliers.get(body, 1.0))


def compute_astro_upper_bound(params: CandidateParams) -> float:
    """Rigorous analytic upper bound A_max >= sup_t |Z_astro(t)| for `params`."""
    sigma_0 = compute_sigma_0(params.gamma)
    dig_max = (1.0 + params.dignity_strength) if params.astro_mode == "aligned_chaldean" else 1.0
    total = 0.0
    for b in cpe.BODY_ORDER:
        m_b = effective_body_multiplier(params, b)
        if m_b <= 0.0:
            continue
        w_max_b = (params.A_astro / sigma_0) * (
            ((cpe.MASS_KG[b] / (cpe.MIN_DIST_AU[b] * cpe.AU_M)) / cpe.PHI_SUN_0) ** params.gamma
        )
        total += m_b * w_max_b * dig_max
    return float(total)


def compute_r_out_and_r6(params: CandidateParams) -> Tuple[float, float, float]:
    """Return `(astro_bound, r_out, r6)` for `params`."""
    a_max = compute_astro_upper_bound(params)
    r_out = 1.0 + a_max
    if params.r6_mode == "equal_area" or params.r6_override is None:
        r6 = r_out / 3.0
    else:
        r6 = float(params.r6_override)
    return a_max, r_out, r6


def evaluate_candidate(
    ut_jds: np.ndarray,
    lst_jds: np.ndarray,
    params: CandidateParams,
) -> Dict[str, object]:
    """Evaluate Chrono Phasor targets Z_tot = Z_num + Z_astro for arrays of UT and LST Julian Dates.

    Uses the exact ephemeris and Fejer-Hermite numerology carrier from
    `model/chrono_phasor_ennead.py`.
    """
    ut_arr = np.atleast_1d(np.asarray(ut_jds, dtype=np.float64))
    lst_arr = np.atleast_1d(np.asarray(lst_jds, dtype=np.float64))
    if ut_arr.shape != lst_arr.shape:
        raise ValueError(f"ut_jds shape {ut_arr.shape} != lst_jds shape {lst_arr.shape}")

    lons, dists_au, md_phys, _, _, num_vecs = cpe.evaluate_ephemeris_and_phasors(
        ut_arr, jd_epoch=0.0, ts_numerology=lst_arr
    )
    z_num = np.sum(num_vecs, axis=0)
    sigma_0 = compute_sigma_0(params.gamma)
    n = len(ut_arr)

    eff_weights: Dict[str, np.ndarray] = {}
    astro_vecs = np.zeros((len(cpe.BODY_ORDER), n), dtype=np.complex128)

    swing_rad = math.radians(params.phase_swing_deg)
    r_num = np.abs(z_num)
    eps = max(float(params.venus_radial_eps), 1e-9)
    inward_env = r_num / np.sqrt(r_num * r_num + eps * eps)
    unit_num = np.where(r_num > 1e-12, z_num / np.maximum(r_num, 1e-12), 0.0 + 0.0j)

    for idx, b in enumerate(cpe.BODY_ORDER):
        lon_b = lons[b]
        if params.longitude_offsets_deg and b in params.longitude_offsets_deg:
            lon_b = (lon_b + math.radians(float(params.longitude_offsets_deg[b]))) % (2.0 * np.pi)

        base_w = (params.A_astro / sigma_0) * ((md_phys[b] / cpe.PHI_SUN_0) ** params.gamma)
        m_b = effective_body_multiplier(params, b)

        if params.astro_mode == "legacy_base":
            w_eff = m_b * base_w
            eff_weights[b] = w_eff
            astro_vecs[idx] = w_eff * np.exp(1j * lon_b)
            continue

        # Aligned Chaldean formulation
        ref_rad = math.radians(DOMICILE_MIDPOINT_DEG[b])
        dignity = 1.0 + params.dignity_strength * np.cos(lon_b - ref_rad)
        w_eff = m_b * base_w * dignity
        eff_weights[b] = w_eff

        if m_b <= 0.0:
            astro_vecs[idx] = 0.0 + 0.0j
            continue

        delta = swing_rad * np.sin(lon_b - ref_rad)
        if b == "Venus":
            # Pull smoothly inward toward center disc 6 without overshooting the origin
            mag = np.minimum(w_eff * inward_env, r_num)
            astro_vecs[idx] = -mag * unit_num * np.exp(1j * delta)
        elif b == "Pluto":
            if params.pluto_mode == "mars_co_ruler":
                theta_rad = math.radians(cpe.TARGET_ANGLES_DEG[9])
                astro_vecs[idx] = w_eff * np.exp(1j * (theta_rad + delta))
            else:
                astro_vecs[idx] = w_eff * np.exp(1j * lon_b)
        else:
            num_b = CHALDEAN_PLANET_TO_NUMBER[b]
            theta_rad = math.radians(cpe.TARGET_ANGLES_DEG[num_b])
            astro_vecs[idx] = w_eff * np.exp(1j * (theta_rad + delta))

    z_astro = np.sum(astro_vecs, axis=0)
    z_tot = z_num + z_astro
    a_max, r_out, r6 = compute_r_out_and_r6(params)
    classes = np.array([cpe.classify_point(complex(z), r6) for z in z_tot], dtype=np.int64)

    return {
        "lons": lons,
        "dists_au": dists_au,
        "eff_weights": eff_weights,
        "astro_vecs": astro_vecs,
        "z_num": z_num,
        "z_astro": z_astro,
        "z_tot": z_tot,
        "xy": np.column_stack([z_tot.real, z_tot.imag]),
        "classes": classes,
        "astro_bound": a_max,
        "r_out": r_out,
        "r6": r6,
    }


def regression_metrics(
    y_true: np.ndarray,
    y_pred: np.ndarray,
    r6: float,
) -> Dict[str, float]:
    """Compute primary 2D regression metrics (R^2, normalized Euclidean error) and secondary 9-way accuracy."""
    yt = np.asarray(y_true, dtype=np.float64)
    yp = np.asarray(y_pred, dtype=np.float64)
    if yt.shape != yp.shape or yt.ndim != 2 or yt.shape[1] != 2:
        raise ValueError(f"Expected (N, 2) arrays, got {yt.shape} and {yp.shape}")

    diff = yt - yp
    ss_res = float(np.sum(diff * diff))
    y_mean = np.mean(yt, axis=0, keepdims=True)
    ss_tot = float(np.sum((yt - y_mean) ** 2))
    r2 = 1.0 - ss_res / ss_tot if ss_tot > 0.0 else float("nan")

    euclid = np.linalg.norm(diff, axis=1)
    mean_euclid = float(np.mean(euclid))
    rms_radius = float(np.sqrt(np.mean(np.sum(yt * yt, axis=1))))
    norm_euclid = mean_euclid / rms_radius if rms_radius > 0.0 else float("nan")

    true_cls = np.array([cpe.classify_point(complex(x, y), r6) for x, y in yt], dtype=np.int64)
    pred_cls = np.array([cpe.classify_point(complex(x, y), r6) for x, y in yp], dtype=np.int64)
    acc_9way = float(np.mean(true_cls == pred_cls))

    return {
        "r2": r2,
        "mean_euclidean_error": mean_euclid,
        "target_rms_radius": rms_radius,
        "normalized_euclidean_error": norm_euclid,
        "class_accuracy_9way": acc_9way,
    }
