"""Unit tests and 1900-2030 proof for CP-6 astro-modulated variable peaks."""

from __future__ import annotations

import datetime
import sys
from pathlib import Path

import numpy as np

_MODEL_DIR = str(Path(__file__).resolve().parent)
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)

import variable_peaks as vp  # noqa: E402
from alignment import CandidateParams, compute_r_out_and_r6  # noqa: E402


def test_analytic_guaranteed_window_contains_0900_lst():
    cand = CandidateParams()
    a_max, _, r6 = compute_r_out_and_r6(cand)
    w = vp.derive_guaranteed_half_window_analytic(a_max, r6, beta=vp.DEFAULT_PEAK_BETA)
    assert w["min_net_margin"] > 0.0
    assert w["guaranteed_half_window_hours"] >= 3.0
    assert w["contains_0900_lst"] is True


def test_c1_stationary_dwell_and_day_to_day_astro_variation():
    cand = CandidateParams()
    # Two different days with the same digit root (day 1 of Jan vs Jul 2000) must have distinct peaks
    jd_a = float(datetime.date(2000, 1, 1).toordinal() + 1721425)
    jd_b = float(datetime.date(2000, 7, 1).toordinal() + 1721425)
    ev = vp.evaluate_variable_peak_model(np.array([jd_a, jd_b]), np.array([jd_a, jd_b]), cand)
    assert ev["classes"][0] == 1 and ev["classes"][1] == 1
    assert abs(ev["z_num"][0] - ev["z_num"][1]) > 1e-3, "Same-class days must have distinct astro-modulated peaks"

    # C1 stationary dwell at noon (left and right derivatives == 0)
    eps = 1e-4
    pts = np.array([jd_a - eps, jd_a, jd_a + eps])
    ev_d = vp.evaluate_variable_peak_model(pts, pts, cand)
    left_d = (ev_d["z_num"][1] - ev_d["z_num"][0]) / eps
    right_d = (ev_d["z_num"][2] - ev_d["z_num"][1]) / eps
    assert abs(left_d) < 1e-3 and abs(right_d) < 1e-3


def test_1900_to_2030_100pct_fidelity_and_radius_bound():
    cand = CandidateParams()
    proof = vp.prove_1900_2030_fidelity(cand, beta=vp.DEFAULT_PEAK_BETA, test_hours_lst=(9.0, 12.0, 15.0))
    assert proof["n_days"] == 47847
    assert proof["all_100pct_fidelity"] is True
    assert proof["within_r_out"] is True
