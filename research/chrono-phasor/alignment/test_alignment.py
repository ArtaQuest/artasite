"""Unit tests for CP-0 astro-numerology alignment guardrails and birth-time rules."""

from __future__ import annotations

import datetime
import math
import sys
from pathlib import Path

import numpy as np
import pytest

_LANE_ROOT = str(Path(__file__).resolve().parent.parent)
if _LANE_ROOT not in sys.path:
    sys.path.insert(0, _LANE_ROOT)

from alignment import (  # noqa: E402
    CHALDEAN_BODIES,
    CandidateParams,
    check_alignment,
    compute_astro_upper_bound,
    compute_guaranteed_half_window,
    compute_r_out_and_r6,
    evaluate_candidate,
    regression_metrics,
    resolve_birth_time,
    resolve_birth_times_batch,
)
from alignment.birth_time import digit_root, noon_jd  # noqa: E402


def test_default_aligned_chaldean_passes_all_guardrails():
    report = check_alignment(CandidateParams())
    assert report.passed, f"Unexpected violations: {report.violations}"
    assert report.violations == []
    assert report.noon_anchor_accuracy == 1.0
    assert report.birth_time_fidelity == 1.0
    assert report.guaranteed_half_window_hours == 6.0
    assert report.min_window_net_margin > 0.0
    assert report.jpl_max_lon_err_deg < 0.10
    assert report.jpl_max_dist_rel_err < 0.002
    assert report.venus_inward_share == 1.0
    for b in CHALDEAN_BODIES:
        assert report.planet_own_region_share[b] == 1.0
        assert report.planet_mean_cos_alignment[b] > math.cos(math.radians(22.5))
    # Verify all required alignment metrics and chance levels are reported
    for key in (
        "rel_dominant_planet_vs_class",
        "sun_sign_ruler_traditional_vs_class",
        "sun_sign_ruler_modern_vs_class",
        "moon_sign_ruler_traditional_vs_class",
        "moon_sign_ruler_modern_vs_class",
        "astro_residual_dom_positive_projection",
    ):
        assert key in report.alignment_metrics
        assert 0.0 <= report.alignment_metrics[key]["agreement"] <= 1.0
        assert 0.0 <= report.alignment_metrics[key]["chance_uniform"] <= 1.0


def test_legacy_base_model_fails_astrological_consistency():
    report = check_alignment(CandidateParams.legacy_base())
    assert not report.passed
    assert any("legacy_base" in v or "own-sector" in v for v in report.violations)
    # Base model still passes numerology & JPL astronomical accuracy
    assert report.noon_anchor_accuracy == 1.0
    assert report.birth_time_fidelity == 1.0
    assert report.jpl_max_lon_err_deg < 0.10
    assert report.jpl_max_dist_rel_err < 0.002
    # Base model guaranteed window at ±6 h: carrier boundary margin is ~0.1785,
    # so net margin after worst-case astro bound (~0.11547) is ~0.1785 - astro_bound (~0.0631).
    assert report.guaranteed_half_window_hours == 6.0
    expected_net_margin = 0.1785 - report.astro_bound
    assert abs(report.min_window_net_margin - expected_net_margin) < 0.005
    assert report.min_window_net_margin > 0.05


def test_date_line_and_clamping_birth_time_resolution():
    """Verify Date Line zones resolve to exact civil UTC & LST, and genuine low/high clamps work."""
    # Pacific/Kiritimati (UTC+14 in 2000) at lon -157.3:
    # solar_offset = ((-157.3/15 - 14 + 12) % 24) - 12 = -0.48667 h -> raw_lst ~ 08:31 (civil_0900)
    # 2000-01-01 09:00 UTC+14 == 1999-12-31 19:00 UTC == noon_jd(2000-01-01) - 17/24
    dob = datetime.date(2000, 1, 1)
    rec_kiri = resolve_birth_time(dob, lon_deg=-157.3, tz_name="Pacific/Kiritimati")
    assert rec_kiri.status == "civil_0900"
    assert abs(rec_kiri.raw_lst_hours - (9.0 - 0.4866666666666667)) < 1e-3
    assert abs(rec_kiri.lst_hours - rec_kiri.raw_lst_hours) < 1e-12
    expected_ut_kiri = noon_jd(dob) + (9.0 - 14.0 - 12.0) / 24.0
    assert abs(rec_kiri.ut_jd - expected_ut_kiri) < 1e-12

    # Genuine low-clamp: Western Xinjiang (lon 73.5, Asia/Shanghai UTC+8) -> raw_lst = 5.90 h -> clamped to 6.0 h
    rec_low = resolve_birth_time(dob, lon_deg=73.5, tz_name="Asia/Shanghai")
    assert rec_low.status == "clamped"
    assert abs(rec_low.raw_lst_hours - 5.90) < 1e-9
    assert abs(rec_low.lst_hours - 6.0) < 1e-12
    expected_ut_low = noon_jd(dob) + (9.0 - 8.0 - 12.0) / 24.0 + (6.0 - 5.90) / 24.0
    assert abs(rec_low.ut_jd - expected_ut_low) < 1e-12

    # Genuine high-clamp: synthetic lon 15.0 in Pacific/Honolulu (UTC-10) -> raw_lst = 20.0 h -> clamped to 18.0 h
    rec_high = resolve_birth_time(dob, lon_deg=15.0, tz_name="Pacific/Honolulu")
    assert rec_high.status == "clamped"
    assert abs(rec_high.raw_lst_hours - 20.0) < 1e-9
    assert abs(rec_high.lst_hours - 18.0) < 1e-12
    expected_ut_high = noon_jd(dob) + (9.0 - (-10.0) - 12.0) / 24.0 + (18.0 - 20.0) / 24.0
    assert abs(rec_high.ut_jd - expected_ut_high) < 1e-12


def test_100_percent_numerology_fidelity_under_birth_time_rule_across_decades():
    """Proves 100% numerology fidelity under the 09:00 civil / clamped-LST rule.

    Tests normal civil 09:00, Date Line zones, extreme timezone/longitude offsets
    that force both lower (06:00) and upper (18:00) LST clamping, and ungeocodable
    fallback across leap and non-leap years, including all month-end transitions.
    """
    params = CandidateParams()
    a_max, _, r6 = compute_r_out_and_r6(params)
    active_h, _, min_net = compute_guaranteed_half_window(a_max, r6)
    assert active_h == 6.0
    assert min_net > 0.0

    # Construct diverse & extreme cases:
    # - Europe/Istanbul (+3h) at lon 29E -> raw LST ~ 07:56 (civil_0900)
    # - Asia/Shanghai (+8h) at lon 73.5E (Western Xinjiang) -> raw LST 05:54 (clamped low to 06:00)
    # - Pacific/Kiritimati (+14h / -10h) at lon -157.3 -> Date Line wrap -> raw LST ~ 08:31 (civil_0900)
    # - Pacific/Honolulu (-10h) at lon 15.0 (synthetic extreme) -> raw LST 20:00 (clamped high to 18:00)
    # - None / None -> fallback (09:00 LST at lon 0)
    cases = [
        (28.9784, "Europe/Istanbul"),
        (73.5, "Asia/Shanghai"),
        (-157.3, "Pacific/Kiritimati"),
        (15.0, "Pacific/Honolulu"),
        (None, None),
    ]
    rows = []
    # Sample every single day of 1950 (non-leap), 1980 (leap), 2000 (century leap), 2010 (non-leap)
    for year in (1950, 1980, 2000, 2010):
        d = datetime.date(year, 1, 1)
        end = datetime.date(year, 12, 31)
        idx = 0
        while d <= end:
            lon, tz = cases[idx % len(cases)]
            rows.append((d, lon, tz))
            d += datetime.timedelta(days=1)
            idx += 1

    records, summary = resolve_birth_times_batch(rows, half_window_hours=active_h)
    assert summary.n_total == len(rows)
    assert summary.n_civil > 0
    assert summary.n_clamped > 0
    assert summary.n_fallback > 0
    assert abs(summary.clamp_rate - summary.n_clamped / summary.n_total) < 1e-12
    assert abs(summary.fallback_rate - summary.n_fallback / summary.n_total) < 1e-12

    # Every resolved LST must lie inside [12 - active_h, 12 + active_h]
    for r in records:
        assert 12.0 - active_h - 1e-9 <= r.lst_hours <= 12.0 + active_h + 1e-9

    ut_jds = np.array([r.ut_jd for r in records], dtype=np.float64)
    lst_jds = np.array([r.lst_jd for r in records], dtype=np.float64)
    ev = evaluate_candidate(ut_jds, lst_jds, params)
    expected = np.array([digit_root(r.dob.day) for r in records], dtype=np.int64)
    assert np.all(ev["classes"] == expected), "Birth-time rule must guarantee 100% numerology fidelity"


def test_guaranteed_window_rederives_when_astro_bound_increases():
    """Increasing A_astro shrinks the guaranteed LST window while keeping 100% fidelity."""
    base_params = CandidateParams(A_astro=1.0 / 9.0, dignity_strength=0.25)
    strong_params = CandidateParams(A_astro=0.22, dignity_strength=0.25)

    a_base, _, r6_base = compute_r_out_and_r6(base_params)
    a_strong, _, r6_strong = compute_r_out_and_r6(strong_params)
    assert a_strong > a_base

    _, raw_h_base, _ = compute_guaranteed_half_window(a_base, r6_base)
    active_h_strong, raw_h_strong, min_net_strong = compute_guaranteed_half_window(
        a_strong, r6_strong
    )
    assert raw_h_strong < raw_h_base
    assert active_h_strong > 0.0
    assert min_net_strong > 0.0

    report = check_alignment(strong_params)
    assert report.passed, f"Strong-astro candidate should still pass with narrowed window: {report.violations}"
    assert report.birth_time_fidelity == 1.0


def test_guardrails_reject_tampered_rules_and_ephemeris():
    # Tampered digit-root rule
    r_dr = check_alignment(CandidateParams(digit_root_rule="day_of_year"))
    assert not r_dr.passed
    assert any("digit_root_rule" in v for v in r_dr.violations)

    # Fitted / shifted planet longitude offset
    r_lon = check_alignment(CandidateParams(longitude_offsets_deg={"Sun": 5.0}))
    assert not r_lon.passed
    assert any("longitude" in v for v in r_lon.violations)

    # Excessive phase swing (> 22.0 deg per SPEC.md)
    r_swing_222 = check_alignment(CandidateParams(phase_swing_deg=22.2))
    assert not r_swing_222.passed
    assert any("phase_swing_deg" in v for v in r_swing_222.violations)

    r_swing = check_alignment(CandidateParams(phase_swing_deg=30.0))
    assert not r_swing.passed
    assert any("phase_swing_deg" in v for v in r_swing.violations)

    # Invalid Pluto mode
    r_pluto = check_alignment(CandidateParams(pluto_mode="free_rotation"))
    assert not r_pluto.passed
    assert any("pluto_mode" in v for v in r_pluto.violations)


def test_guardrails_reject_invalid_numeric_params_without_raising():
    """Invalid A_astro, r6_override, r6_mode, or venus_radial_eps return passed=False, never raise."""
    for bad_a in (0.0, -0.1, float("nan")):
        rep = check_alignment(CandidateParams(A_astro=bad_a))
        assert not rep.passed
        assert any("A_astro" in v for v in rep.violations)

    for bad_r6 in (-0.1, 0.0, None, 5.0, float("nan")):
        rep = check_alignment(CandidateParams(r6_mode="custom", r6_override=bad_r6))
        assert not rep.passed
        assert any("r6" in v for v in rep.violations)

    rep_mode = check_alignment(CandidateParams(r6_mode="invalid_mode"))
    assert not rep_mode.passed
    assert any("r6_mode" in v for v in rep_mode.violations)

    for bad_eps in (0.0, -0.05, 0.30, float("nan")):
        rep = check_alignment(CandidateParams(venus_radial_eps=bad_eps))
        assert not rep.passed
        assert any("venus_radial_eps" in v for v in rep.violations)


def test_pluto_mars_co_ruler_mode_passes():
    mults = {b: 1.0 for b in CHALDEAN_BODIES}
    mults["Pluto"] = 0.5
    params = CandidateParams(body_multipliers=mults, pluto_mode="mars_co_ruler")
    report = check_alignment(params)
    assert report.passed, f"mars_co_ruler should pass: {report.violations}"


def test_venus_vanishes_at_day6_noon_and_pulls_inward_elsewhere():
    params = CandidateParams()
    # 2027-01-15 is Day 15 (dr=6); 2027-02-01 is Day 1 (dr=1)
    j_day6 = noon_jd(datetime.date(2027, 1, 15))
    j_day1 = noon_jd(datetime.date(2027, 2, 1))
    ev = evaluate_candidate(np.array([j_day6, j_day1]), np.array([j_day6, j_day1]), params)
    venus_idx = 4  # BODY_ORDER index of Venus
    v_venus = ev["astro_vecs"][venus_idx]
    z_num = ev["z_num"]
    assert abs(z_num[0]) < 1e-12
    assert abs(v_venus[0]) < 1e-12  # No outward push on day-6 noon
    assert np.real(v_venus[1] * np.conj(z_num[1])) < 0.0  # Strictly inward on day-1 noon


def test_regression_metrics_scale_invariance_and_baselines():
    rng = np.random.default_rng(42)
    y_true = rng.normal(size=(200, 2))
    r6 = 0.37182244

    # Predict-the-mean baseline has R^2 == 0
    y_mean = np.repeat(np.mean(y_true, axis=0, keepdims=True), len(y_true), axis=0)
    m_mean = regression_metrics(y_true, y_mean, r6)
    assert abs(m_mean["r2"]) < 1e-12

    # Perfect prediction has R^2 == 1, NEE == 0, accuracy == 1
    m_perf = regression_metrics(y_true, y_true, r6)
    assert abs(m_perf["r2"] - 1.0) < 1e-12
    assert abs(m_perf["normalized_euclidean_error"]) < 1e-12
    assert m_perf["class_accuracy_9way"] == 1.0

    # Uniform target shrinking cannot change R^2 or NEE
    y_pred = 0.5 * y_true + 0.1 * rng.normal(size=(200, 2))
    m1 = regression_metrics(y_true, y_pred, r6)
    m2 = regression_metrics(0.1 * y_true, 0.1 * y_pred, r6)
    assert abs(m1["r2"] - m2["r2"]) < 1e-12
    assert abs(m1["normalized_euclidean_error"] - m2["normalized_euclidean_error"]) < 1e-12
