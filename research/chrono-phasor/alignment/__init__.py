"""CP-0 Astro-numerology alignment specification, birth-time resolver, and guardrail checker."""

from .astro_term import (
    CHALDEAN_BODIES,
    CHALDEAN_NUMBER_TO_BODY,
    CHALDEAN_PLANET_TO_NUMBER,
    DOMICILE_MIDPOINT_DEG,
    MODERN_SIGN_RULERS,
    TRADITIONAL_SIGN_RULERS,
    CandidateParams,
    compute_astro_upper_bound,
    compute_r_out_and_r6,
    evaluate_candidate,
    regression_metrics,
)
from .birth_time import (
    BirthTimeRecord,
    BirthTimeSummary,
    class_boundary_margin,
    compute_guaranteed_half_window,
    resolve_birth_time,
    resolve_birth_times_batch,
)
from .checker import AlignmentReport, check_alignment

__all__ = [
    "AlignmentReport",
    "BirthTimeRecord",
    "BirthTimeSummary",
    "CHALDEAN_BODIES",
    "CHALDEAN_NUMBER_TO_BODY",
    "CHALDEAN_PLANET_TO_NUMBER",
    "CandidateParams",
    "DOMICILE_MIDPOINT_DEG",
    "MODERN_SIGN_RULERS",
    "TRADITIONAL_SIGN_RULERS",
    "check_alignment",
    "class_boundary_margin",
    "compute_astro_upper_bound",
    "compute_guaranteed_half_window",
    "compute_r_out_and_r6",
    "evaluate_candidate",
    "regression_metrics",
    "resolve_birth_time",
    "resolve_birth_times_batch",
]
