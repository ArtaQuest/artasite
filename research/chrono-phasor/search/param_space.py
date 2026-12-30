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
