"""Unit & verification tests for CP-6 astro-modulated variable daily peaks."""

from __future__ import annotations

import datetime
import json
import math
import shutil
import subprocess
import sys
from pathlib import Path

import numpy as np
import pytest

_MODEL_DIR = Path(__file__).resolve().parent
if str(_MODEL_DIR) not in sys.path:
    sys.path.insert(0, str(_MODEL_DIR))

import chrono_phasor_ennead as cpe  # noqa: E402
import variable_peaks as vp  # noqa: E402
from alignment import CandidateParams, compute_r_out_and_r6  # noqa: E402


def test_analytic_guaranteed_window_covers_0600_1800_lst():
    cand = CandidateParams()
    a_max, _, r6 = compute_r_out_and_r6(cand)
    w = vp.derive_guaranteed_half_window_analytic(a_max, r6)
    assert w["min_net_margin"] > 0.0
    assert w["d_max_adjacent"] <= 2.0
    assert w["raw_half_window_hours"] > 6.0
    assert w["guaranteed_half_window_hours"] == 6.0
    assert w["analytic_6h_net_margin"] > 0.0
    assert w["contains_0900_lst"] is True
    assert w["covers_0600_1800_lst"] is True


def test_c4_stationary_dwell_continuity_and_full_region_spread():
    cand = CandidateParams()
    jd_a = float(datetime.date(2000, 1, 1).toordinal() + 1721425)
    jd_b = float(datetime.date(2000, 7, 1).toordinal() + 1721425)
    ev = vp.evaluate_variable_peak_model(np.array([jd_a, jd_b]), np.array([jd_a, jd_b]), cand)
    assert ev["classes"][0] == 1 and ev["classes"][1] == 1
    assert abs(ev["z_num"][0] - ev["z_num"][1]) > 0.05, "Same-class days must have substantial astro variation"

    # C4 stationary dwell at noon (left and right derivatives == 0)
    eps = 1e-4
    pts = np.array([jd_a - eps, jd_a, jd_a + eps])
    ev_d = vp.evaluate_variable_peak_model(pts, pts, cand)
    left_d = (ev_d["z_num"][1] - ev_d["z_num"][0]) / eps
    right_d = (ev_d["z_num"][2] - ev_d["z_num"][1]) / eps
    assert abs(left_d) < 1e-6 and abs(right_d) < 1e-6

    # Continuity across midnight
    mid_pts = np.array([jd_a + 0.5 - 1e-6, jd_a + 0.5 + 1e-6])
    ev_m = vp.evaluate_variable_peak_model(mid_pts, mid_pts, cand)
    assert abs(ev_m["z_num"][1] - ev_m["z_num"][0]) < 1e-4

    # Substantial spread across the usable region over a 20-year sample
    base = datetime.date(2000, 1, 1).toordinal() + 1721425
    sample_noons = np.arange(base, base + 7305, dtype=np.float64)
    ev_s = vp.evaluate_variable_peak_model(sample_noons, sample_noons, cand)
    k_s = vp.digit_root_from_noon_jd(sample_noons.astype(np.int64))
    p1 = ev_s["z_num"][k_s == 1]
    r1 = np.abs(p1)
    th1 = np.degrees(np.angle(p1 * np.exp(-1j * math.radians(cpe.TARGET_ANGLES_DEG[1]))))
    p6 = ev_s["z_num"][k_s == 6]
    assert float(r1.max() - r1.min()) > 0.20
    assert float(th1.max() - th1.min()) > 15.0
    assert float(np.max(np.abs(p6))) > 0.15
    spread = vp.compute_within_class_spread(sample_noons, sample_noons, cand)
    assert spread["within_class_fraction"] > 0.025


def test_venus_inward_pull_computed_against_z_num_var():
    cand = CandidateParams()
    # Pick a day with class 6 (base z_num == 0, while CP-6 z_num_var != 0!)
    jd = float(datetime.date(2000, 1, 15).toordinal() + 1721425)
    ev = vp.evaluate_variable_peak_model(np.array([jd]), np.array([jd]), cand)
    z_num_var = complex(ev["z_num"][0])
    v_idx = cpe.BODY_ORDER.index("Venus")
    v_vec = complex(ev["astro_vecs"][v_idx, 0])
    assert abs(z_num_var) > 1e-3
    assert abs(v_vec) > 0.0, "Venus must pull inward against non-zero CP-6 class-6 peak z_num_var"
    # Verify inward cone alignment (< 22.5 deg of -z_num_var)
    inward_cos = -(v_vec.real * z_num_var.real + v_vec.imag * z_num_var.imag) / (abs(v_vec) * abs(z_num_var))
    assert inward_cos > math.cos(math.radians(22.5))


def test_cp0_alignment_passes_on_cp6_output():
    report = vp.check_cp6_alignment()
    assert report["passed"] is True, f"CP-6 alignment violations: {report['violations']}"
    assert report["violations"] == []
    assert report["guaranteed_half_window_hours"] == 6.0
    assert report["noon_anchor_accuracy"] == 1.0
    assert report["birth_time_fidelity"] == 1.0
    assert report["target_rms_radius"] >= 0.80
    assert report["venus_inward_share"] == 1.0
    for share in report["planet_own_region_share"].values():
        assert share == 1.0


def test_public_compute_cp6_targets_entrypoint():
    jds = np.array([2461421.0, 2461438.0, 2461438.0 - 3.0 / 24.0])
    a = cpe.compute_cp6_targets(jds, jds)
    b = vp.evaluate_variable_peak_model(jds, jds)
    assert np.array_equal(a["classes"], b["classes"])
    assert np.allclose(a["xy"], b["xy"], atol=1e-15)


def test_model_parameters_json_contains_cp6():
    data = json.loads((_MODEL_DIR / "model_parameters.json").read_text(encoding="utf-8"))
    assert "cp6_variable_peaks" in data
    cp6 = data["cp6_variable_peaks"]
    assert cp6["beta"] == vp.DEFAULT_PEAK_BETA
    assert cp6["radial_span_frac"] == vp.DEFAULT_RADIAL_SPAN_FRAC
    assert cp6["smoothstep_order"] == vp.DEFAULT_SMOOTHSTEP_ORDER
    assert cp6["guaranteed_half_window_hours"] == 6.0
    assert cp6["covers_0600_1800_lst"] is True


def test_js_python_parity_zero_mismatches():
    node_bin = shutil.which("node")
    if node_bin is None:
        pytest.skip("node not installed")

    html = (_MODEL_DIR / "chrono_phasor_explorer.html").read_text(encoding="utf-8")
    start_marker = "// === CHRONO_PHASOR_MATH_START ==="
    end_marker = "// === CHRONO_PHASOR_MATH_END ==="
    assert start_marker in html and end_marker in html
    js_math = html.split(start_marker, 1)[1].split(end_marker, 1)[0]

    # Build a diverse grid of (ut_jd, lst_jd): 2027 months, month boundaries, leap year 2024,
    # historical 1950-2030 dates, off-noon hours, and non-zero longitudes
    pairs = []
    for y, m, d in [
        (1955, 3, 19), (1972, 11, 6), (1994, 2, 15), (2000, 1, 1), (2000, 7, 1),
        (2024, 2, 28), (2024, 2, 29), (2024, 3, 1),
        (2027, 1, 1), (2027, 1, 15), (2027, 1, 31), (2027, 2, 1),
        (2027, 4, 30), (2027, 5, 1), (2027, 6, 21), (2027, 12, 31),
    ]:
        noon = float(datetime.date(y, m, d).toordinal() + 1721425)
        for hr in (6.0, 9.0, 12.0, 15.0, 18.0, 23.5):
            lst_jd = noon + (hr - 12.0) / 24.0
            for lon in (-120.0, 0.0, 120.0):
                ut_jd = lst_jd - lon / 360.0
                pairs.append([ut_jd, lst_jd])

    runner = (
        js_math
        + "\nconst pairs = JSON.parse(process.argv[1]);\n"
        + "const out = pairs.map(([u, l]) => { const r = evalCP6(u, l); return [r.zTot[0], r.zTot[1], r.cls]; });\n"
        + "process.stdout.write(JSON.stringify(out));\n"
    )
    proc = subprocess.run(
        [node_bin, "-e", runner, json.dumps(pairs)],
        capture_output=True,
        text=True,
        check=True,
    )
    js_out = json.loads(proc.stdout)

    ut_arr = np.array([p[0] for p in pairs], dtype=np.float64)
    lst_arr = np.array([p[1] for p in pairs], dtype=np.float64)
    py_ev = vp.evaluate_variable_peak_model(ut_arr, lst_arr)

    mismatches = 0
    max_err = 0.0
    for i, (jx, jy, jcls) in enumerate(js_out):
        if int(jcls) != int(py_ev["classes"][i]):
            mismatches += 1
        err = math.hypot(float(jx) - float(py_ev["xy"][i, 0]), float(jy) - float(py_ev["xy"][i, 1]))
        if err > max_err:
            max_err = err

    assert mismatches == 0, f"JS-Python class mismatches: {mismatches}/{len(pairs)}"
    assert max_err < 1e-10, f"JS-Python max |Z_tot| diff {max_err:.3e} >= 1e-10"


def test_1900_to_2030_100pct_fidelity_hours_and_longitudes():
    cand = CandidateParams()
    proof = vp.prove_1900_2030_fidelity(cand)
    assert proof["n_days"] == 47847
    assert proof["all_100pct_fidelity"] is True
    assert proof["within_r_out"] is True
    for hr_key, rate in proof["fidelity_by_lst_hour"].items():
        assert rate == 1.0, f"Fidelity < 1.0 at LST {hr_key}: {rate}"
    for lon_key, rate in proof["fidelity_by_longitude"].items():
        assert rate == 1.0, f"Fidelity < 1.0 at longitude {lon_key}: {rate}"
