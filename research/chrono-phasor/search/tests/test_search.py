"""Offline CPU unit tests for CP-3 parameter search on frozen embeddings."""

from __future__ import annotations

import datetime
import sys
from pathlib import Path

import numpy as np
import pytest

_CP_ROOT = str(Path(__file__).resolve().parents[2])
if _CP_ROOT not in sys.path:
    sys.path.insert(0, _CP_ROOT)

from alignment import CandidateParams, evaluate_candidate  # noqa: E402
from search.search import run_parameter_search  # noqa: E402


def _make_synthetic_meta(n_train_per_class: int = 12, n_val_per_class: int = 4, photos_per_person: int = 2):
    """Build synthetic train/val metadata spanning all 9 day-of-month digit-root classes."""
    persons = {}
    train_images = []
    val_images = []
    for split, n_pc, img_list in (
        ("train", n_train_per_class, train_images),
        ("val", n_val_per_class, val_images),
    ):
        for c in range(1, 10):
            for k in range(n_pc):
                pid = f"{split}_c{c}_{k:02d}"
                month = 1 + ((k * 3 + c) % 12)
                year = 1985 + ((k + c) % 20)
                dob = datetime.date(year, month, c)
                jd = float(dob.toordinal() + 1721425) - 3.0 / 24.0
                persons[pid] = {
                    "person_id": pid,
                    "split": split,
                    "dob": dob.isoformat(),
                    "jd_utc": jd,
                    "jd_local": jd,
                }
                for m in range(photos_per_person):
                    img_list.append({"person_id": pid, "rel_path": f"photos/{pid}/{pid}_{m}.jpg", "split": split})
    return {"persons": persons, "train_images": train_images, "val_images": val_images}


def test_inadmissible_candidates_are_never_scored():
    meta = _make_synthetic_meta(n_train_per_class=4, n_val_per_class=2, photos_per_person=1)
    rng = np.random.default_rng(0)
    x_tr = rng.standard_normal((len(meta["train_images"]), 8)).astype(np.float32)
    x_va = rng.standard_normal((len(meta["val_images"]), 8)).astype(np.float32)

    bad_legacy = CandidateParams.legacy_base()
    bad_huge_astro = CandidateParams(A_astro=0.95)
    good_default = CandidateParams()

    res = run_parameter_search(
        {"dummy": x_tr},
        {"dummy": x_va},
        meta,
        candidates=[bad_legacy, bad_huge_astro, good_default],
        n_folds=3,
        n_permutations=10,
        run_mlp_on_best=False,
        seed=42,
    )
    assert res["n_trials_total"] == 3
    assert res["n_trials_rejected"] == 2
    assert res["n_trials_admissible"] == 1
    assert res["trials"][0]["admissible"] is False and res["trials"][0]["scores"] == {}
    assert res["trials"][1]["admissible"] is False and res["trials"][1]["scores"] == {}
    assert res["trials"][2]["admissible"] is True and "dummy" in res["trials"][2]["scores"]


def test_test_split_is_forbidden():
    meta = _make_synthetic_meta(n_train_per_class=2, n_val_per_class=1, photos_per_person=1)
    meta["persons"]["evil_test_person"] = {
        "person_id": "evil_test_person",
        "split": "test",
        "dob": "1995-01-01",
        "jd_utc": 2449718.875,
        "jd_local": 2449718.875,
    }
    rng = np.random.default_rng(1)
    x_tr = rng.standard_normal((len(meta["train_images"]), 4)).astype(np.float32)
    x_va = rng.standard_normal((len(meta["val_images"]), 4)).astype(np.float32)
    with pytest.raises(ValueError, match="test split"):
        run_parameter_search(
            {"dummy": x_tr},
            {"dummy": x_va},
            meta,
            candidates=[CandidateParams()],
            n_folds=2,
            n_permutations=5,
            run_mlp_on_best=False,
            seed=1,
        )


def test_planted_signal_vs_no_signal_and_determinism():
    meta = _make_synthetic_meta(n_train_per_class=12, n_val_per_class=4, photos_per_person=2)
    cand = CandidateParams()
    pids = sorted(meta["persons"].keys())
    jds = np.array([meta["persons"][p]["jd_utc"] for p in pids], dtype=np.float64)
    ev = evaluate_candidate(jds, jds, cand)
    pid_to_xy = {pid: ev["xy"][i] for i, pid in enumerate(pids)}

    rng = np.random.default_rng(7)
    x_tr_sig = rng.standard_normal((len(meta["train_images"]), 12)).astype(np.float32) * 0.2
    x_va_sig = rng.standard_normal((len(meta["val_images"]), 12)).astype(np.float32) * 0.2
    for i, r in enumerate(meta["train_images"]):
        x_tr_sig[i, :2] += pid_to_xy[r["person_id"]].astype(np.float32)
    for i, r in enumerate(meta["val_images"]):
        x_va_sig[i, :2] += pid_to_xy[r["person_id"]].astype(np.float32)

    x_tr_noise = rng.standard_normal((len(meta["train_images"]), 12)).astype(np.float32)
    x_va_noise = rng.standard_normal((len(meta["val_images"]), 12)).astype(np.float32)

    res1 = run_parameter_search(
        {"signal": x_tr_sig, "noise": x_tr_noise},
        {"signal": x_va_sig, "noise": x_va_noise},
        meta,
        candidates=[cand],
        n_folds=4,
        n_permutations=40,
        run_mlp_on_best=False,
        seed=42,
    )
    res2 = run_parameter_search(
        {"signal": x_tr_sig, "noise": x_tr_noise},
        {"signal": x_va_sig, "noise": x_va_noise},
        meta,
        candidates=[cand],
        n_folds=4,
        n_permutations=40,
        run_mlp_on_best=False,
        seed=42,
    )

    sig_info = res1["best_by_backbone"]["signal"]
    noise_info = res1["best_by_backbone"]["noise"]

    assert sig_info["ridge"]["val_metrics"]["r2_2d"] > 0.70
    assert sig_info["ridge"]["val_metrics"]["derived_class_acc"] > 0.70
    assert sig_info["permutation_test"]["p_value"] < 0.05

    assert noise_info["ridge"]["val_metrics"]["r2_2d"] < 0.15
    assert abs(noise_info["permutation_test"]["null_mean_r2_2d"]) < 0.15

    assert sig_info["ridge"]["val_metrics"]["r2_2d"] == res2["best_by_backbone"]["signal"]["ridge"]["val_metrics"]["r2_2d"]
    assert sig_info["permutation_test"]["p_value"] == res2["best_by_backbone"]["signal"]["permutation_test"]["p_value"]


def test_degenerate_underpopulated_val_rejected():
    meta = _make_synthetic_meta(n_train_per_class=2, n_val_per_class=1, photos_per_person=1)
    rng = np.random.default_rng(3)
    x_tr = rng.standard_normal((len(meta["train_images"]), 4)).astype(np.float32)
    x_va = rng.standard_normal((len(meta["val_images"]), 4)).astype(np.float32)
    res = run_parameter_search(
        {"dummy": x_tr},
        {"dummy": x_va},
        meta,
        candidates=[CandidateParams()],
        n_folds=2,
        n_permutations=5,
        min_val_per_class=5,
        run_mlp_on_best=False,
        seed=3,
    )
    assert res["n_trials_admissible"] == 0
    assert res["n_trials_rejected"] == 1
    assert any("degenerate" in v for v in res["trials"][0]["violations"])


def test_mlp_probe_runs_pure_numpy():
    meta = _make_synthetic_meta(n_train_per_class=6, n_val_per_class=2, photos_per_person=1)
    rng = np.random.default_rng(5)
    x_tr = rng.standard_normal((len(meta["train_images"]), 10)).astype(np.float32)
    x_va = rng.standard_normal((len(meta["val_images"]), 10)).astype(np.float32)
    res = run_parameter_search(
        {"dummy": x_tr},
        {"dummy": x_va},
        meta,
        candidates=[CandidateParams()],
        n_folds=3,
        n_permutations=5,
        run_mlp_on_best=True,
        seed=5,
    )
    mlp = res["best_by_backbone"]["dummy"]["mlp"]
    assert mlp["probe"] == "mlp"
    assert np.isfinite(mlp["val_metrics"]["r2_2d"])


def test_cp6_admissibility_enforces_0600_1800_window_and_rms():
    from search.param_space import CP6Candidate, is_cp6_admissible

    good = CP6Candidate(astro=CandidateParams(), beta=0.85, radial_span_frac=0.60, smoothstep_order=5)
    ok_g, rep_g = is_cp6_admissible(good)
    assert ok_g is True, rep_g
    assert rep_g["covers_0600_1800_lst"] is True
    assert rep_g["birth_time_fidelity"] == 1.0
    assert rep_g["target_rms_radius"] >= 0.80

    bad_win = CP6Candidate(astro=CandidateParams(), beta=0.85, radial_span_frac=0.60, smoothstep_order=3)
    ok_w, rep_w = is_cp6_admissible(bad_win)
    assert ok_w is False
    assert rep_w["covers_0600_1800_lst"] is False

    bad_rms = CP6Candidate(astro=CandidateParams(), beta=0.85, radial_span_frac=0.95, smoothstep_order=5)
    ok_r, rep_r = is_cp6_admissible(bad_rms)
    assert ok_r is False
    assert any("RMS" in v for v in rep_r["violations"])


def test_cp3b_cp6_targets_planted_signal_and_rejection():
    from search.param_space import CP6Candidate
    import chrono_phasor_ennead as cpe

    meta = _make_synthetic_meta(n_train_per_class=10, n_val_per_class=4, photos_per_person=2)
    good = CP6Candidate(astro=CandidateParams(), beta=0.85, radial_span_frac=0.60, smoothstep_order=5)
    bad = CP6Candidate(astro=CandidateParams(), beta=0.85, radial_span_frac=0.60, smoothstep_order=3)

    pids = sorted(meta["persons"].keys())
    jds = np.array([meta["persons"][p]["jd_utc"] for p in pids], dtype=np.float64)
    ev = cpe.compute_cp6_targets(
        jds, jds, good.astro, beta=good.beta, radial_span_frac=good.radial_span_frac, smoothstep_order=good.smoothstep_order
    )
    pid_to_xy = {pid: ev["xy"][i] for i, pid in enumerate(pids)}

    rng = np.random.default_rng(11)
    x_tr = rng.standard_normal((len(meta["train_images"]), 10)).astype(np.float32) * 0.2
    x_va = rng.standard_normal((len(meta["val_images"]), 10)).astype(np.float32) * 0.2
    for i, r in enumerate(meta["train_images"]):
        x_tr[i, :2] += pid_to_xy[r["person_id"]].astype(np.float32)
    for i, r in enumerate(meta["val_images"]):
        x_va[i, :2] += pid_to_xy[r["person_id"]].astype(np.float32)

    res = run_parameter_search(
        {"sig": x_tr},
        {"sig": x_va},
        meta,
        target_mode="cp6",
        candidates=[bad, good],
        n_folds=3,
        n_permutations=25,
        run_mlp_on_best=False,
        seed=42,
    )
    assert res["n_trials_rejected"] == 1
    assert res["n_trials_admissible"] == 1
    best = res["best_by_backbone"]["sig"]
    assert best["ridge"]["val_metrics"]["r2_2d"] > 0.70
    assert best["permutation_test"]["p_value"] < 0.05
