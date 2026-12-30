"""Tunable Chrono Phasor parameter space constrained by CP-0 alignment guardrails."""

from __future__ import annotations

import sys
from dataclasses import asdict
from pathlib import Path
from typing import Any, Dict, List, Mapping, Optional, Tuple

import numpy as np

_CP_ROOT = str(Path(__file__).resolve().parent.parent)
if _CP_ROOT not in sys.path:
    sys.path.insert(0, _CP_ROOT)

from alignment import (  # noqa: E402
    CHALDEAN_BODIES,
    AlignmentReport,
    CandidateParams,
    check_alignment,
)

# Tunable parameter bounds within CP-0 guardrails.
# Fixed (never tunable): day-of-month digit root, real JPL ephemeris, 09:00 civil birth time, Chaldean sectors.
DEFAULT_SEARCH_BOUNDS: Dict[str, Tuple[float, float]] = {
    "A_astro": (0.02, 0.25),
    "gamma": (0.0, 0.60),
    "phase_swing_deg": (0.0, 22.0),
    "dignity_strength": (0.0, 0.70),
    "venus_radial_eps": (0.01, 0.20),
    # Structured body-group multipliers (keeps all 9 Chaldean bodies positive)
    "mult_luminaries": (0.25, 2.50),  # Sun, Moon
    "mult_personal": (0.25, 2.50),    # Mercury, Venus, Mars
    "mult_social": (0.25, 2.50),      # Jupiter, Saturn
    "mult_outer": (0.25, 2.50),       # Uranus, Neptune
}

PLUTO_MODES: Tuple[str, ...] = ("zero", "mars_co_ruler")

BODY_GROUPS: Dict[str, Tuple[str, ...]] = {
    "mult_luminaries": ("Sun", "Moon"),
    "mult_personal": ("Mercury", "Venus", "Mars"),
    "mult_social": ("Jupiter", "Saturn"),
    "mult_outer": ("Uranus", "Neptune"),
}


def candidate_from_dict(cfg: Mapping[str, Any]) -> CandidateParams:
    """Build a CP-0 CandidateParams from a flat parameter dict."""
    pluto_mode = str(cfg.get("pluto_mode", "zero"))
    body_mults: Dict[str, float] = {b: 1.0 for b in CHALDEAN_BODIES}
    body_mults["Pluto"] = 0.0 if pluto_mode == "zero" else float(cfg.get("mult_outer", 1.0))

    for gname, bodies in BODY_GROUPS.items():
        if gname in cfg:
            val = float(cfg[gname])
            for b in bodies:
                body_mults[b] = val

    if isinstance(cfg.get("body_multipliers"), Mapping):
        for b, v in cfg["body_multipliers"].items():
            body_mults[str(b)] = float(v)

    return CandidateParams(
        astro_mode=str(cfg.get("astro_mode", "aligned_chaldean")),
        A_astro=float(cfg.get("A_astro", 1.0 / 9.0)),
        gamma=float(cfg.get("gamma", 0.2)),
        body_multipliers=body_mults,
        phase_swing_deg=float(cfg.get("phase_swing_deg", 18.0)),
        dignity_strength=float(cfg.get("dignity_strength", 0.25)),
        venus_radial_eps=float(cfg.get("venus_radial_eps", 0.05)),
        pluto_mode=pluto_mode,
        r6_mode=str(cfg.get("r6_mode", "equal_area")),
        r6_override=cfg.get("r6_override"),
    )


def candidate_to_dict(cand: CandidateParams) -> Dict[str, Any]:
    """Serialize CandidateParams into a JSON-friendly dictionary."""
    return asdict(cand)


def is_admissible(params: CandidateParams) -> Tuple[bool, AlignmentReport]:
    """Hard CP-0 alignment check. Inadmissible candidates must never be scored."""
    report = check_alignment(params)
    return bool(report.passed), report


def sample_candidates(
    n_candidates: int,
    seed: int = 42,
    bounds: Mapping[str, Tuple[float, float]] = DEFAULT_SEARCH_BOUNDS,
    center: Optional[CandidateParams] = None,
    radius_frac: float = 1.0,
) -> List[CandidateParams]:
    """Generate deterministic candidate parameter sets (includes CP-0 default when center is None)."""
    rng = np.random.default_rng(int(seed))
    out: List[CandidateParams] = []
    if center is None:
        out.append(CandidateParams())
        anchors = [
            {"A_astro": 0.05, "gamma": 0.2, "phase_swing_deg": 18.0, "dignity_strength": 0.25},
            {"A_astro": 0.18, "gamma": 0.2, "phase_swing_deg": 18.0, "dignity_strength": 0.25},
            {"A_astro": 1.0 / 9.0, "gamma": 0.0, "phase_swing_deg": 0.0, "dignity_strength": 0.0},
            {"A_astro": 1.0 / 9.0, "gamma": 0.2, "phase_swing_deg": 18.0, "dignity_strength": 0.5, "pluto_mode": "mars_co_ruler"},
        ]
        for a in anchors:
            if len(out) < n_candidates:
                out.append(candidate_from_dict(a))

    keys = list(bounds.keys())
    while len(out) < n_candidates:
        cfg: Dict[str, Any] = {}
        for k in keys:
            lo, hi = bounds[k]
            if center is not None:
                if k in BODY_GROUPS:
                    cval = float(np.mean([center.body_multipliers.get(b, 1.0) for b in BODY_GROUPS[k]]))
                else:
                    cval = float(getattr(center, k))
                half = 0.5 * radius_frac * (hi - lo)
                a_lo = max(lo, cval - half)
                a_hi = min(hi, cval + half)
                cfg[k] = float(rng.uniform(a_lo, a_hi))
            else:
                cfg[k] = float(rng.uniform(lo, hi))
        if center is not None and rng.random() < 0.7:
            cfg["pluto_mode"] = center.pluto_mode
        else:
            cfg["pluto_mode"] = str(PLUTO_MODES[int(rng.integers(0, len(PLUTO_MODES)))])
        out.append(candidate_from_dict(cfg))
    return out[:n_candidates]


# --- CP-3b: CP-6 variable-peak candidate space ---
from dataclasses import dataclass as _dataclass  # noqa: E402

_MODEL_DIR = str(Path(__file__).resolve().parent.parent / "model")
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)

import variable_peaks as _vp  # noqa: E402
from alignment import compute_r_out_and_r6 as _compute_r_out_and_r6  # noqa: E402

DEFAULT_CP6_SEARCH_BOUNDS: Dict[str, Tuple[float, float]] = {
    **DEFAULT_SEARCH_BOUNDS,
    "A_astro": (0.04, 0.20),
    "beta": (0.50, 0.90),
    "radial_span_frac": (0.30, 0.70),
}

CP6_SMOOTHSTEP_ORDERS: Tuple[int, ...] = (5, 6)


@_dataclass(frozen=True)
class CP6Candidate:
    """Combined CP-0 astrological + CP-6 variable-peak parameter set."""

    astro: CandidateParams
    beta: float = _vp.DEFAULT_PEAK_BETA
    radial_span_frac: float = _vp.DEFAULT_RADIAL_SPAN_FRAC
    smoothstep_order: int = _vp.DEFAULT_SMOOTHSTEP_ORDER


def cp6_candidate_from_dict(cfg: Mapping[str, Any]) -> CP6Candidate:
    """Build a CP6Candidate from a flat or nested parameter dict."""
    astro_cfg = cfg["astro"] if isinstance(cfg.get("astro"), Mapping) else cfg
    return CP6Candidate(
        astro=candidate_from_dict(astro_cfg),
        beta=float(cfg.get("beta", _vp.DEFAULT_PEAK_BETA)),
        radial_span_frac=float(cfg.get("radial_span_frac", _vp.DEFAULT_RADIAL_SPAN_FRAC)),
        smoothstep_order=int(cfg.get("smoothstep_order", _vp.DEFAULT_SMOOTHSTEP_ORDER)),
    )


def cp6_candidate_to_dict(cand: CP6Candidate) -> Dict[str, Any]:
    """Serialize CP6Candidate into a JSON-friendly dictionary."""
    return {
        "astro": candidate_to_dict(cand.astro),
        "beta": float(cand.beta),
        "radial_span_frac": float(cand.radial_span_frac),
        "smoothstep_order": int(cand.smoothstep_order),
    }


def is_cp6_admissible(cand: CP6Candidate) -> Tuple[bool, Dict[str, Any]]:
    """Hard CP-0 alignment + CP-6 proven [06:00, 18:00] window & 100% fidelity check."""
    a_max, r_out, r6 = _compute_r_out_and_r6(cand.astro)
    if a_max <= 0.0 or r6 <= a_max or (r6 + a_max) >= 1.0:
        return False, {
            "passed": False,
            "violations": [f"geometry: incompatible a_max={a_max:.4f}, r6={r6:.4f}"],
            "guaranteed_half_window_hours": 0.0,
            "raw_half_window_hours": 0.0,
            "analytic_6h_net_margin": -1.0,
            "covers_0600_1800_lst": False,
            "r_out": float(r_out),
            "r6": float(r6),
        }

    win = _vp.derive_guaranteed_half_window_analytic(
        a_max,
        r6,
        beta=cand.beta,
        radial_span_frac=cand.radial_span_frac,
        smoothstep_order=cand.smoothstep_order,
    )
    if not win["covers_0600_1800_lst"]:
        return False, {
            "passed": False,
            "violations": [
                f"window: raw half-window {win['raw_half_window_hours']:.3f}h < 6.0h or 6h margin {win['analytic_6h_net_margin']:.5f} <= 0"
            ],
            "guaranteed_half_window_hours": float(win["guaranteed_half_window_hours"]),
            "raw_half_window_hours": float(win["raw_half_window_hours"]),
            "analytic_6h_net_margin": float(win["analytic_6h_net_margin"]),
            "covers_0600_1800_lst": False,
            "r_out": float(r_out),
            "r6": float(r6),
        }

    report = _vp.check_cp6_alignment(
        cand.astro,
        beta=cand.beta,
        radial_span_frac=cand.radial_span_frac,
        smoothstep_order=cand.smoothstep_order,
    )
    report["covers_0600_1800_lst"] = bool(win["covers_0600_1800_lst"])
    ok = bool(report["passed"]) and bool(win["covers_0600_1800_lst"]) and float(report["birth_time_fidelity"]) == 1.0
    return ok, report


def sample_cp6_candidates(
    n_candidates: int,
    seed: int = 42,
    bounds: Mapping[str, Tuple[float, float]] = DEFAULT_CP6_SEARCH_BOUNDS,
    center: Optional[CP6Candidate] = None,
    radius_frac: float = 1.0,
) -> List[CP6Candidate]:
    """Generate deterministic CP-6 candidates (includes default CP-6 when center is None)."""
    rng = np.random.default_rng(int(seed))
    out: List[CP6Candidate] = []
    if center is None:
        out.append(CP6Candidate(astro=CandidateParams()))
        anchors = [
            {"beta": 0.70, "radial_span_frac": 0.55, "smoothstep_order": 5},
            {"beta": 0.80, "radial_span_frac": 0.60, "smoothstep_order": 5},
            {"beta": 0.88, "radial_span_frac": 0.55, "smoothstep_order": 6},
            {"A_astro": 0.06, "beta": 0.85, "radial_span_frac": 0.55, "smoothstep_order": 5},
            {"A_astro": 0.14, "beta": 0.80, "radial_span_frac": 0.55, "smoothstep_order": 6, "pluto_mode": "mars_co_ruler"},
        ]
        for a in anchors:
            if len(out) < n_candidates:
                out.append(cp6_candidate_from_dict(a))

    keys = list(bounds.keys())
    while len(out) < n_candidates:
        cfg: Dict[str, Any] = {}
        for k in keys:
            lo, hi = bounds[k]
            if center is not None:
                if k in ("beta", "radial_span_frac"):
                    cval = float(getattr(center, k))
                elif k in BODY_GROUPS:
                    cval = float(np.mean([center.astro.body_multipliers.get(b, 1.0) for b in BODY_GROUPS[k]]))
                else:
                    cval = float(getattr(center.astro, k))
                half = 0.5 * radius_frac * (hi - lo)
                cfg[k] = float(rng.uniform(max(lo, cval - half), min(hi, cval + half)))
            else:
                cfg[k] = float(rng.uniform(lo, hi))
        if center is not None and rng.random() < 0.7:
            cfg["pluto_mode"] = center.astro.pluto_mode
            cfg["smoothstep_order"] = center.smoothstep_order
        else:
            cfg["pluto_mode"] = str(PLUTO_MODES[int(rng.integers(0, len(PLUTO_MODES)))])
            cfg["smoothstep_order"] = int(CP6_SMOOTHSTEP_ORDERS[int(rng.integers(0, len(CP6_SMOOTHSTEP_ORDERS)))])
        out.append(cp6_candidate_from_dict(cfg))
    return out[:n_candidates]
