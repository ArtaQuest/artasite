"""Offline CPU unit tests for CP-4 fine-tune kernel and ensemble (no network, no downloads)."""

from __future__ import annotations

import csv
import sys
from pathlib import Path

import numpy as np
import pytest
from PIL import Image

_FT_DIR = str(Path(__file__).resolve().parents[1])
if _FT_DIR not in sys.path:
    sys.path.insert(0, _FT_DIR)

import ensemble as ens  # noqa: E402
import finetune as ft  # noqa: E402


def _make_synthetic_dataset(root: Path, n_per_class: int = 2, photos_per_person: int = 2):
    """Create tiny synthetic RGB face images + targets CSV spanning train, val, and uniform test."""
    photos_root = root / "photos"
    photos_root.mkdir(parents=True, exist_ok=True)
    csv_path = root / "targets.csv"
    rng = np.random.default_rng(123)

    angles = {1: 90, 2: 45, 3: 135, 4: 0, 5: 180, 7: -45, 8: -135, 9: -90}
    with open(csv_path, "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["person_id", "split", "target_x", "target_y", "label"])
        for split in ("train", "val", "test"):
            for c in range(1, 10):
                for k in range(n_per_class):
                    pid = f"{split}_c{c}_{k}"
                    if c == 6:
                        tx, ty = 0.05, -0.04
                    else:
                        rad = np.radians(angles[c])
                        tx, ty = float(0.85 * np.cos(rad)), float(0.85 * np.sin(rad))
                    w.writerow([pid, split, f"{tx:.6f}", f"{ty:.6f}", c])
                    pdir = photos_root / pid
                    pdir.mkdir(parents=True, exist_ok=True)
                    for m in range(photos_per_person):
                        arr = rng.integers(0, 255, size=(32, 32, 3), dtype=np.uint8)
                        Image.fromarray(arr).save(pdir / f"{pid}_{m}.jpg")
    return root, csv_path


def test_person_level_aggregation_groups_correctly():
    pids = ["p2", "p1", "p2", "p1"]
    yt = np.array([[1.0, 0.0], [0.0, 1.0], [1.0, 0.0], [0.0, 1.0]])
    yp = np.array([[0.8, 0.2], [0.2, 0.8], [1.2, -0.2], [-0.2, 1.2]])
    lbls = [4, 1, 4, 1]
    out_pids, p_true, p_pred, p_lbl = ens.aggregate_person_predictions(pids, yt, yp, lbls)
    assert out_pids == ["p1", "p2"]
    assert np.allclose(p_pred[0], [0.0, 1.0])
    assert np.allclose(p_pred[1], [1.0, 0.0])
    assert list(p_lbl) == [1, 4]


def test_test_split_firewall_and_uniform_check(tmp_path):
    data_root, csv_path = _make_synthetic_dataset(tmp_path, n_per_class=2, photos_per_person=1)

    # Requesting test without allow_test=True must raise
    with pytest.raises(ValueError, match="Forbidden: test split"):
        ft.load_person_targets(csv_path, allowed_splits=("test",), allow_test=False)

    # Train/val load must exclude all test persons
    tv = ft.load_person_targets(csv_path, allowed_splits=("train", "val"), allow_test=False)
    assert all(v["split"] in ("train", "val") for v in tv.values())
    assert len(tv) == 2 * 9 * 2

    # Test load with allow_test=True succeeds and passes uniformity check
    te = ft.load_person_targets(csv_path, allowed_splits=("test",), allow_test=True)
    te_recs = ft.build_sample_records(data_root, te)
    counts = ft.verify_uniform_classes(te_recs, split_name="test")
    assert all(v == 2 for v in counts.values())

    # Dropping one test record breaks uniformity
    with pytest.raises(ValueError, match="not uniform"):
        ft.verify_uniform_classes(te_recs[1:], split_name="test")


def test_metrics_and_bootstrap_ci_on_known_fixture():
    # Perfect predictions => R^2 == 1.0, acc == 1.0, NEE == 0.0, binomial p << 0.01
    angles = {1: 90, 2: 45, 3: 135, 4: 0, 5: 180, 7: -45, 8: -135, 9: -90}
    yt, lbls = [], []
    for c in range(1, 10):
        for _ in range(3):
            if c == 6:
                yt.append([0.0, 0.0])
            else:
                rad = np.radians(angles[c])
                yt.append([0.85 * np.cos(rad), 0.85 * np.sin(rad)])
            lbls.append(c)
    yt_arr = np.asarray(yt, dtype=np.float64)
    lbl_arr = np.asarray(lbls, dtype=np.int64)
    m = ens.compute_2d_regression_and_class_metrics(
        yt_arr, yt_arr, r6=ft.DEFAULT_CP6_R6, true_labels=lbl_arr, n_bootstrap=100, n_permutations=50, seed=42
    )
    assert abs(m["r2_2d"] - 1.0) < 1e-12
    assert abs(m["norm_euclid_error"]) < 1e-12
    assert m["derived_class_acc"] == 1.0
    assert m["derived_balanced_acc"] == 1.0
    assert m["derived_macro_f1"] == 1.0
    assert m["binomial_p_vs_chance"] < 1e-10
    assert m["r2_ci95"][0] == pytest.approx(1.0) and m["r2_ci95"][1] == pytest.approx(1.0)


def test_finetune_cpu_end_to_end_perm_test_eval_and_ensemble(tmp_path):
    data_root, csv_path = _make_synthetic_dataset(tmp_path / "data", n_per_class=2, photos_per_person=2)
    out0 = tmp_path / "job0"
    out1 = tmp_path / "job1"
    out_perm = tmp_path / "perm"

    # Job 0 & Job 1 train/val only
    for out_d, sd in ((out0, 42), (out1, 137)):
        rc = ft.main([
            "--data-root", str(data_root),
            "--targets-csv", str(csv_path),
            "--output-dir", str(out_d),
            "--backbone", "tiny",
            "--seed", str(sd),
            "--epochs", "1",
            "--batch-size", "8",
            "--num-workers", "0",
            "--n-bootstrap", "20",
            "--n-permutations", "10",
            "--cpu",
        ])
        assert rc == 0
        assert (out_d / "best_checkpoint.npz").is_file()
        assert (out_d / "val_predictions.csv").is_file()
        assert not (out_d / "test_metrics.json").exists()

    # Permuted-label baseline path
    rc_p = ft.main([
        "--data-root", str(data_root),
        "--targets-csv", str(csv_path),
        "--output-dir", str(out_perm),
        "--backbone", "tiny",
        "--seed", "42",
        "--epochs", "1",
        "--batch-size", "8",
        "--num-workers", "0",
        "--n-bootstrap", "20",
        "--n-permutations", "10",
        "--permute-labels",
        "--cpu",
    ])
    assert rc_p == 0
    assert (out_perm / "perm_val_predictions.csv").is_file()

    # Ensemble averages predictions across jobs
    ens_res = ens.ensemble_prediction_files(
        [out0 / "val_predictions.csv", out1 / "val_predictions.csv"],
        r6=ft.DEFAULT_CP6_R6,
        n_bootstrap=20,
        n_permutations=10,
        seed=42,
    )
    assert ens_res["n_jobs"] == 2
    assert ens_res["ensemble"]["n_persons"] == 18

    # Separate final --eval-test-only path
    out_te = tmp_path / "test_eval"
    rc_te = ft.main([
        "--data-root", str(data_root),
        "--targets-csv", str(csv_path),
        "--output-dir", str(out_te),
        "--backbone", "tiny",
        "--eval-test-only",
        "--checkpoint", str(out0 / "best_checkpoint.npz"),
        "--batch-size", "8",
        "--num-workers", "0",
        "--n-bootstrap", "20",
        "--n-permutations", "10",
        "--cpu",
    ])
    assert rc_te == 0
    assert (out_te / "test_metrics.json").is_file()
    assert (out_te / "test_predictions.csv").is_file()
