import datetime
import json
import math
import os
import numpy as np
import pytest

import chrono_phasor_ennead as m


def _noon_jd(year: int, month: int, day: int) -> float:
    return float(datetime.date(year, month, day).toordinal() + 1721425)


def test_fejer_hermite_exact_properties():
    # Zero DC offset
    assert abs(np.sum(m._Tk)) < 1e-14
    assert 0 not in m.CMS

    # Exact interpolation & stationary dwell at k = 1..9
    for k in range(1, 10):
        z = sum(m.CMS[h] * np.exp(1j * 2.0 * np.pi * h * k / 9.0) for h in m.HARMONICS)
        dz = sum(m.CMS[h] * (1j * 2.0 * np.pi * h / 9.0) * np.exp(1j * 2.0 * np.pi * h * k / 9.0) for h in m.HARMONICS)
        expected = 0j if k == 6 else np.exp(1j * math.radians(m.TARGET_ANGLES_DEG[k]))
        assert abs(z - expected) < 1e-13
        assert abs(dz) < 1e-13

    # Zero overshoot |Z_num(t)| <= 1 everywhere and 9-day periodicity
    t = np.linspace(0.0, 9.0, 9001)
    z_num = sum(m.CMS[h] * np.exp(1j * 2.0 * np.pi * h * t / 9.0) for h in m.HARMONICS)
    assert np.max(np.abs(z_num)) <= 1.0 + 1e-12
    z_shift = sum(m.CMS[h] * np.exp(1j * 2.0 * np.pi * h * (t + 9.0) / 9.0) for h in m.HARMONICS)
    assert np.max(np.abs(z_num - z_shift)) < 1e-12


def test_equal_area_r6_and_classification_geometry():
    # R6 == R_OUT / 3 exactly, giving equal area pi*R_OUT^2/9 to all 9 regions in the R_OUT disc
    r_out = m.R_OUT
    r6 = m.R6_EQUAL_AREA
    assert r_out > 1.0
    assert abs(r6 - r_out / 3.0) < 1e-15
    total_area = math.pi * (r_out ** 2)
    area_center_6 = math.pi * (r6 ** 2)
    area_each_outer = (total_area - area_center_6) / 8.0
    assert abs(area_center_6 - total_area / 9.0) < 1e-15
    assert abs(area_each_outer - total_area / 9.0) < 1e-15
    assert abs(area_center_6 - area_each_outer) < 1e-15

    # Monte Carlo uniform-disc check over |z| <= R_OUT
    rng = np.random.default_rng(2027)
    n_mc = 90000
    radii = r_out * np.sqrt(rng.random(n_mc))
    angles = rng.uniform(-np.pi, np.pi, n_mc)
    xs = radii * np.cos(angles)
    ys = radii * np.sin(angles)
    counts = np.zeros(10, dtype=np.int64)
    for x, y in zip(xs, ys):
        counts[m.classify_point(complex(float(x), float(y)), r6)] += 1
    shares = counts[1:10] / float(n_mc)
    for k in range(9):
        assert abs(shares[k] - 1.0 / 9.0) < 0.005, f"Class {k+1} MC share {shares[k]:.5f} != 1/9"

    # Center 6 disk
    assert m.classify_point(0j, r6) == 6
    assert m.classify_point(complex(r6, 0.0), r6) == 6
    assert m.classify_point(complex(0.0, -r6 * 0.99), r6) == 6
    assert m.classify_point(complex(r6 * 1.01, 0.0), r6) == 4

    # Equal 45-deg sectors for outer 8 archetypes
    for p, deg in m.TARGET_ANGLES_DEG.items():
        for offset in (-22.0, -10.0, 0.0, 10.0, 22.0):
            rad = math.radians(deg + offset)
            z = complex(0.8 * math.cos(rad), 0.8 * math.sin(rad))
            assert m.classify_point(z, r6) == p


def test_digit_sum_chain_and_day_numerology():
    cases = {
        1: ("1", 1),
        6: ("6", 6),
        9: ("9", 9),
        10: ("10 -> 1+0=1", 1),
        15: ("15 -> 1+5=6", 6),
        19: ("19 -> 1+9=10 -> 1+0=1", 1),
        28: ("28 -> 2+8=10 -> 1+0=1", 1),
        29: ("29 -> 2+9=11 -> 1+1=2", 2),
        30: ("30 -> 3+0=3", 3),
        31: ("31 -> 3+1=4", 4),
    }
    for n, (expected_chain, expected_dr) in cases.items():
        assert m.digit_sum_chain(n) == expected_chain
        assert ((n - 1) % 9) + 1 == expected_dr


def test_month_boundary_continuity_dwell_and_unit_disc():
    # Test all 4 month-end transitions + year boundary:
    # 31->1 (Jan 31 -> Feb 1), 28->1 (2027 Feb 28 -> Mar 1),
    # 29->1 (2024 Feb 29 -> Mar 1), 30->1 (Apr 30 -> May 1), 31->1 (Dec 31 -> Jan 1)
    boundaries = [
        ((2027, 1, 31), (2027, 2, 1), 4, 1),
        ((2027, 2, 28), (2027, 3, 1), 1, 1),
        ((2024, 2, 29), (2024, 3, 1), 2, 1),
        ((2027, 4, 30), (2027, 5, 1), 3, 1),
        ((2027, 12, 31), (2028, 1, 1), 4, 1),
    ]
    eps = 1e-6
    for d0_ymd, d1_ymd, dr0, dr1 in boundaries:
        jd0 = _noon_jd(*d0_ymd)
        jd1 = _noon_jd(*d1_ymd)
        assert jd1 == jd0 + 1.0

        # Dense sample across [jd0 - 0.5, jd1 + 0.5]
        grid = np.linspace(jd0 - 0.5, jd1 + 0.5, 401)
        z_grid = np.sum(m.evaluate_numerology_phasors(grid), axis=0)
        # Strict unit-disc bound |Z_num| <= 1
        assert np.max(np.abs(z_grid)) <= 1.0 + 1e-12

        # Exact noon anchors at both ends
        z_ends = np.sum(m.evaluate_numerology_phasors(np.array([jd0, jd1])), axis=0)
        exp0 = np.exp(1j * math.radians(m.TARGET_ANGLES_DEG[dr0]))
        exp1 = np.exp(1j * math.radians(m.TARGET_ANGLES_DEG[dr1]))
        assert abs(z_ends[0] - exp0) < 1e-13
        assert abs(z_ends[1] - exp1) < 1e-13

        # C1 continuity & stationary dwell (left and right derivatives == 0 at both noons)
        for j_noon in (jd0, jd1):
            pts = np.array([j_noon - eps, j_noon, j_noon + eps])
            zs = np.sum(m.evaluate_numerology_phasors(pts), axis=0)
            left_deriv = (zs[1] - zs[0]) / eps
            right_deriv = (zs[2] - zs[1]) / eps
            assert abs(left_deriv) < 1e-4, f"non-zero left deriv at {d0_ymd}->{d1_ymd}: {left_deriv}"
            assert abs(right_deriv) < 1e-4, f"non-zero right deriv at {d0_ymd}->{d1_ymd}: {right_deriv}"

    # Special check: non-leap Feb 28 -> Mar 1 stays identically on T_1 = +i
    jd_feb28 = _noon_jd(2027, 2, 28)
    z_feb28_mar1 = np.sum(m.evaluate_numerology_phasors(np.linspace(jd_feb28, jd_feb28 + 1.0, 49)), axis=0)
    assert np.max(np.abs(z_feb28_mar1 - 1j)) < 1e-13

    # Full 2027 year unit-disc check
    ts_full = 0.5 + np.linspace(0.0, 365.0, 35041)
    z_full = np.sum(m.evaluate_numerology_phasors(m.JD_2027_EPOCH + ts_full), axis=0)
    assert np.max(np.abs(z_full)) <= 1.0 + 1e-12


def test_ephemeris_against_jpl_de441():
    # NASA JPL Horizons DE441 tropical ecliptic-of-date longitudes (deg) and distances (AU)
    # on 2027-01-15 12:00 UTC (Day 15) and 2027-07-01 12:00 UTC (Day 182)
    jpl = {
        "Sun":     [(295.1006, 0.983644), (99.4512, 1.016685)],
        "Moon":    [(20.7462,  0.002568), (63.0297, 0.002461)],
        "Mercury": [(303.7748, 1.343884), (87.8979, 0.608158)],
        "Venus":   [(248.6457, 0.763377), (88.0601, 1.689002)],
        "Mars":    [(160.2703, 0.807537), (172.3593, 1.570031)],
        "Jupiter": [(145.2631, 4.466751), (145.2183, 6.044870)],
        "Saturn":  [(9.0568,   9.626448), (26.5838, 9.601385)],
        "Uranus":  [(61.9315,  18.816431), (67.7474, 20.248863)],
        "Neptune": [(1.9356,   30.248741), (6.6397, 29.804569)],
        "Pluto":   [(304.7958, 36.650580), (306.5767, 34.895683)],
    }
    lons, dists, _, weights, _, _ = m.evaluate_ephemeris_and_phasors(np.array([15.0, 182.0]))
    for b, refs in jpl.items():
        for i, (ref_lon, ref_d) in enumerate(refs):
            lon_deg = math.degrees(float(lons[b][i])) % 360.0
            lon_err = abs(((lon_deg - ref_lon + 180.0) % 360.0) - 180.0)
            dist_rel_err = abs(float(dists[b][i]) - ref_d) / ref_d
            assert lon_err < 0.10, f"{b}[{i}] lon error {lon_err:.4f} deg"
            assert dist_rel_err < 0.002, f"{b}[{i}] dist rel error {dist_rel_err:.4%}"
            assert weights[b][i] > 0.0 and math.isfinite(weights[b][i])


def test_equal_area_audit_and_diagnostic_entropy():
    H_max = math.log2(9.0)
    H_eq, probs_eq = m.evaluate_entropy_at_r6(m.R6_EQUAL_AREA)
    assert abs(sum(probs_eq) - 1.0) < 1e-12
    assert all(p > 0.05 for p in probs_eq)  # all 9 classes well-populated & reachable
    assert H_eq <= H_max
    assert H_eq / H_max > 0.985

    # Diagnostic max-entropy R6*
    r6_star, H_star, probs_star = m.solve_max_entropy_r6()
    assert 0.20 < r6_star < 0.28
    assert H_star >= H_eq - 1e-9
    assert abs(sum(probs_star) - 1.0) < 1e-12

    # Every 2027 sample strictly within analytic outer boundary R_OUT
    ts_hr = 0.5 + np.arange(8760, dtype=np.float64) / 24.0
    _, _, _, weights_hr, av_hr, nv_hr = m.evaluate_ephemeris_and_phasors(ts_hr)
    Z_hr = np.sum(av_hr, axis=0) + np.sum(nv_hr, axis=0)
    sum_w_hr = sum(weights_hr[b] for b in m.BODY_ORDER)
    assert float(np.max(np.abs(Z_hr))) <= m.R_OUT
    assert float(np.max(sum_w_hr)) <= m.ASTRO_AMP_UPPER_BOUND

    # 365/365 noon accuracy against calendar day-of-month digit root at R6 = R_OUT/3
    noon_days = np.arange(1, 366, dtype=np.float64)
    _, _, _, _, av, nv = m.evaluate_ephemeris_and_phasors(noon_days)
    Z_noon = np.sum(av, axis=0) + np.sum(nv, axis=0)
    cls_noon = np.array([m.classify_point(complex(z), m.R6_EQUAL_AREA) for z in Z_noon])
    base = datetime.date(2026, 12, 31)
    expected_dr = np.array([((base + datetime.timedelta(days=d)).day - 1) % 9 + 1 for d in range(1, 366)])
    assert int(np.sum(cls_noon == expected_dr)) == 365


def test_single_birth_day_of_month_and_edge_cases():
    r6 = m.R6_EQUAL_AREA

    # Feb 1 -> Day 1 -> personality 1 (Sovereign Mogul)
    r_feb1 = m.evaluate_single_birth("2027-02-01 12:00:00", 0.0, r6)
    assert r_feb1["day_of_month"] == 1
    assert r_feb1["digit_root"] == 1
    assert r_feb1["personality"] == 1
    assert abs(r_feb1["z_num"] - 1j) < 1e-13

    # Jan 31 -> Day 31 -> 3+1=4 -> personality 4 (Institutional Architect)
    r_jan31 = m.evaluate_single_birth("2027-01-31 12:00:00", 0.0, r6)
    assert r_jan31["day_of_month"] == 31
    assert r_jan31["digit_root"] == 4
    assert r_jan31["personality"] == 4
    assert abs(r_jan31["z_num"] - 1.0) < 1e-13

    # Jan 15 -> Day 15 -> 1+5=6 -> personality 6 (Harmonic Fulcrum)
    r_jan15 = m.evaluate_single_birth("2027-01-15 12:00:00", 0.0, r6)
    assert r_jan15["day_of_month"] == 15
    assert r_jan15["digit_root"] == 6
    assert r_jan15["personality"] == 6
    assert abs(r_jan15["z_num"]) < 1e-13

    # Dec 28 -> Day 28 -> 2+8=10 -> 1 -> personality 1
    r_dec28 = m.evaluate_single_birth("2027-12-28 12:00:00", 0.0, r6)
    assert r_dec28["day_of_month"] == 28
    assert r_dec28["digit_root"] == 1
    assert r_dec28["personality"] == 1

    # Leap year Feb 29 -> Day 29 -> 2+9=11 -> 2 -> personality 2
    r_leap29 = m.evaluate_single_birth("2024-02-29 12:00:00", 0.0, r6)
    assert r_leap29["day_of_month"] == 29
    assert r_leap29["digit_root"] == 2
    assert r_leap29["personality"] == 2

    # Leap year Dec 31 -> Day 31 -> 3+1=4 -> personality 4
    r_leap31 = m.evaluate_single_birth("2024-12-31 12:00:00", 0.0, r6)
    assert r_leap31["day_of_month"] == 31
    assert r_leap31["digit_root"] == 4
    assert r_leap31["personality"] == 4

    # Timezone offset equivalence: 15:00+03:00 == 12:00Z == 12:00 naive UTC
    r_tz = m.evaluate_single_birth("2027-01-15 15:00:00+03:00", 0.0, r6)
    r_z = m.evaluate_single_birth("2027-01-15T12:00:00Z", 0.0, r6)
    assert abs(r_jan15["z"] - r_tz["z"]) < 1e-12
    assert abs(r_jan15["z"] - r_z["z"]) < 1e-12

    # Local Solar Time crosses New Year forward (2026-12-31 23:30 UTC at +15°E -> 2027-01-01 00:30)
    r_ny_fwd = m.evaluate_single_birth("2026-12-31 23:30:00", 15.0, r6)
    assert r_ny_fwd["local_date"] == "2027-01-01"
    assert r_ny_fwd["day_of_month"] == 1

    # Local Solar Time crosses New Year backward (2027-01-01 00:30 UTC at -15°W -> 2026-12-31 23:30)
    r_ny_bwd = m.evaluate_single_birth("2027-01-01 00:30:00", -15.0, r6)
    assert r_ny_bwd["local_date"] == "2026-12-31"
    assert r_ny_bwd["day_of_month"] == 31

    # Year-boundary continuity: Dec 31 23:59:59 vs Jan 1 00:00:01 at lon 0
    r_pre_ny = m.evaluate_single_birth("2027-12-31 23:59:59", 0.0, r6)
    r_post_ny = m.evaluate_single_birth("2028-01-01 00:00:01", 0.0, r6)
    assert abs(r_pre_ny["z_num"] - r_post_ny["z_num"]) < 1e-4

    # Invalid longitude rejected
    with pytest.raises(ValueError):
        m.evaluate_single_birth("2027-01-15 12:00:00", 181.0, r6)
    with pytest.raises(ValueError):
        m.evaluate_single_birth("2027-01-15 12:00:00", float("nan"), r6)


def test_exported_json_matches_model():
    json_path = os.path.join(os.path.dirname(__file__), "model_parameters.json")
    with open(json_path, "r", encoding="utf-8") as f:
        data = json.load(f)
    H_eq, _ = m.evaluate_entropy_at_r6(m.R6_EQUAL_AREA)
    r6_star, H_star, _ = m.solve_max_entropy_r6()
    assert abs(data["r_out"] - m.R_OUT) < 1e-7
    assert abs(data["r6_threshold"] - m.R_OUT / 3.0) < 1e-7
    assert data["r_out_empirical_2027_max_z_tot"] <= data["r_out"]
    assert abs(data["shannon_entropy_bits"] - H_eq) < 1e-5
    assert abs(data["diagnostic_max_entropy"]["r6_star"] - r6_star) < 1e-6
    assert abs(data["diagnostic_max_entropy"]["shannon_entropy_bits"] - H_star) < 1e-5
    assert data["noon_accuracy_365"] == "365/365"
    assert len(data["fejer_hermite_phasors_cm"]) == 16
    assert len(data["astrological_bodies"]) == 10
