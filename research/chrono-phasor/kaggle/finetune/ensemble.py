#!/usr/bin/env python3
"""CP-4 (#468): Person-level 2D regression metrics, bootstrap CIs, permutation test & ensemble."""

from __future__ import annotations

import argparse
import csv
import json
import math
import sys
from pathlib import Path
from typing import Any, Dict, List, Mapping, Optional, Sequence, Tuple

import numpy as np

_CP_ROOT = str(Path(__file__).resolve().parents[2])
if _CP_ROOT not in sys.path:
    sys.path.insert(0, _CP_ROOT)
_MODEL_DIR = str(Path(__file__).resolve().parents[2] / "model")
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)

import chrono_phasor_ennead as cpe  # noqa: E402


def aggregate_person_predictions(
    person_ids: Sequence[str],
    y_true: np.ndarray,
    y_pred: np.ndarray,
    true_labels: Optional[Sequence[int]] = None,
) -> Tuple[List[str], np.ndarray, np.ndarray, Optional[np.ndarray]]:
    """Average predicted (x, y) across all photos belonging to each person."""
    yt = np.asarray(y_true, dtype=np.float64)
    yp = np.asarray(y_pred, dtype=np.float64)
    if len(person_ids) != len(yt) or len(yt) != len(yp):
        raise ValueError("person_ids, y_true, and y_pred must have the same length")

    buckets: Dict[str, List[int]] = {}
    for i, pid in enumerate(person_ids):
        buckets.setdefault(str(pid), []).append(i)

    pids = sorted(buckets.keys())
    p_true = np.empty((len(pids), 2), dtype=np.float64)
    p_pred = np.empty((len(pids), 2), dtype=np.float64)
    p_lbl = np.empty(len(pids), dtype=np.int64) if true_labels is not None else None

    for j, pid in enumerate(pids):
        idxs = buckets[pid]
        p_true[j] = yt[idxs[0]]
        p_pred[j] = np.mean(yp[idxs], axis=0)
        if p_lbl is not None and true_labels is not None:
            p_lbl[j] = int(true_labels[idxs[0]])

    return pids, p_true, p_pred, p_lbl


def _binomial_p_value_ge(k: int, n: int, p0: float = 1.0 / 9.0) -> float:
    """Exact one-sided binomial p-value P(Bin(n, p0) >= k) using log-space summation."""
    if n <= 0:
        return 1.0
    if k <= 0:
        return 1.0
    if k > n:
        return 0.0
    log_p = math.log(p0)
    log_q = math.log(1.0 - p0)
    log_n_fact = math.lgamma(n + 1)
    log_terms = [
        log_n_fact - math.lgamma(i + 1) - math.lgamma(n - i + 1) + i * log_p + (n - i) * log_q
        for i in range(k, n + 1)
    ]
    m = max(log_terms)
    return float(min(1.0, math.exp(m) * sum(math.exp(t - m) for t in log_terms)))


def compute_2d_regression_and_class_metrics(
    y_true: np.ndarray,
    y_pred: np.ndarray,
    r6: float,
    *,
    true_labels: Optional[np.ndarray] = None,
    n_bootstrap: int = 1000,
    n_permutations: int = 500,
    seed: int = 42,
) -> Dict[str, Any]:
    """Compute primary 2D regression metrics (R^2, NEE) and secondary 9-way class metrics + 95% CIs."""
    yt = np.asarray(y_true, dtype=np.float64)
    yp = np.asarray(y_pred, dtype=np.float64)
    n = len(yt)
    if n == 0:
        raise ValueError("Empty evaluation array")

    diff = yt - yp
    ss_res = float(np.sum(diff * diff))
    y_bar = np.mean(yt, axis=0, keepdims=True)
    ss_tot = float(np.sum((yt - y_bar) ** 2))
    r2 = 1.0 - ss_res / ss_tot if ss_tot > 0.0 else float("nan")

    euclid = np.linalg.norm(diff, axis=1)
    mean_euclid = float(np.mean(euclid))
    rms_radius = float(np.sqrt(np.mean(np.sum(yt * yt, axis=1))))
    nee = mean_euclid / rms_radius if rms_radius > 0.0 else float("nan")

    if true_labels is not None:
        t_cls = np.asarray(true_labels, dtype=np.int64)
    else:
        t_cls = np.array([cpe.classify_point(complex(x, y), r6) for x, y in yt], dtype=np.int64)
    p_cls = np.array([cpe.classify_point(complex(x, y), r6) for x, y in yp], dtype=np.int64)

    correct = int(np.sum(t_cls == p_cls))
    acc = float(correct / n)

    cm = np.zeros((9, 9), dtype=np.int64)
    for tc, pc in zip(t_cls, p_cls):
        if 1 <= tc <= 9 and 1 <= pc <= 9:
            cm[tc - 1, pc - 1] += 1

    per_class: Dict[str, Dict[str, float]] = {}
    recalls: List[float] = []
    f1s: List[float] = []
    for c in range(1, 10):
        idx = c - 1
        tp = int(cm[idx, idx])
        fp = int(np.sum(cm[:, idx]) - tp)
        fn = int(np.sum(cm[idx, :]) - tp)
        prec = float(tp / (tp + fp)) if (tp + fp) > 0 else 0.0
        rec = float(tp / (tp + fn)) if (tp + fn) > 0 else 0.0
        f1 = float(2.0 * prec * rec / (prec + rec)) if (prec + rec) > 0 else 0.0
        per_class[str(c)] = {
            "precision": round(prec, 6),
            "recall": round(rec, 6),
            "f1": round(f1, 6),
            "support": int(tp + fn),
        }
        if (tp + fn) > 0:
            recalls.append(rec)
            f1s.append(f1)

    bal_acc = float(np.mean(recalls)) if recalls else 0.0
    macro_f1 = float(np.mean(f1s)) if f1s else 0.0
    binom_p = _binomial_p_value_ge(correct, n, p0=1.0 / 9.0)

    # Bootstrap 95% CIs over persons
    rng = np.random.default_rng(int(seed))
    boot_r2 = np.empty(n_bootstrap, dtype=np.float64)
    boot_acc = np.empty(n_bootstrap, dtype=np.float64)
    for b in range(n_bootstrap):
        bi = rng.integers(0, n, size=n)
        yb = yt[bi]
        pb = yp[bi]
        ssr = float(np.sum((yb - pb) ** 2))
        sst = float(np.sum((yb - np.mean(yb, axis=0, keepdims=True)) ** 2))
        boot_r2[b] = 1.0 - ssr / sst if sst > 0.0 else 0.0
        boot_acc[b] = float(np.mean(t_cls[bi] == p_cls[bi]))

    # Person-level target permutation test for R^2
    perm_r2 = np.empty(n_permutations, dtype=np.float64)
    for p_i in range(n_permutations):
        perm = rng.permutation(n)
        yt_p = yt[perm]
        ssr = float(np.sum((yt_p - yp) ** 2))
        perm_r2[p_i] = 1.0 - ssr / ss_tot if ss_tot > 0.0 else 0.0
    perm_p = float((1 + int(np.sum(perm_r2 >= r2))) / (n_permutations + 1))

    return {
        "n_persons": n,
        "r2_2d": float(r2),
        "r2_ci95": [float(np.percentile(boot_r2, 2.5)), float(np.percentile(boot_r2, 97.5))],
        "mean_euclidean_error": mean_euclid,
        "target_rms_radius": rms_radius,
        "norm_euclid_error": float(nee),
        "mean_baseline_r2": 0.0,
        "derived_class_acc": acc,
        "derived_class_acc_ci95": [float(np.percentile(boot_acc, 2.5)), float(np.percentile(boot_acc, 97.5))],
        "derived_balanced_acc": bal_acc,
        "derived_macro_f1": macro_f1,
        "binomial_p_vs_chance": binom_p,
        "permutation_null_mean_r2": float(np.mean(perm_r2)),
        "permutation_p_value": perm_p,
        "per_class": per_class,
        "confusion_matrix": cm.tolist(),
    }


def load_predictions_csv(path: Path) -> Tuple[List[str], np.ndarray, np.ndarray, np.ndarray]:
    """Load per-person predictions CSV: person_id,target_x,target_y,pred_x,pred_y,label."""
    pids: List[str] = []
    yt: List[List[float]] = []
    yp: List[List[float]] = []
    lbls: List[int] = []
    with open(path, newline="", encoding="utf-8") as f:
        for row in csv.DictReader(f):
            pids.append(row["person_id"])
            yt.append([float(row["target_x"]), float(row["target_y"])])
            yp.append([float(row["pred_x"]), float(row["pred_y"])])
            lbls.append(int(row["label"]))
    return pids, np.asarray(yt, dtype=np.float64), np.asarray(yp, dtype=np.float64), np.asarray(lbls, dtype=np.int64)


def ensemble_prediction_files(
    pred_files: Sequence[Path],
    r6: float,
    *,
    n_bootstrap: int = 1000,
    n_permutations: int = 500,
    seed: int = 42,
) -> Dict[str, Any]:
    """Average person-level (x, y) predictions across multiple jobs and compute ensemble metrics."""
    if not pred_files:
        raise ValueError("At least one prediction CSV is required")

    ref_pids: Optional[List[str]] = None
    ref_yt: Optional[np.ndarray] = None
    ref_lbls: Optional[np.ndarray] = None
    preds_stack: List[np.ndarray] = []
    per_job: Dict[str, Any] = {}

    for pf in pred_files:
        pids, yt, yp, lbls = load_predictions_csv(Path(pf))
        order = np.argsort(pids)
        pids_s = [pids[i] for i in order]
        yt_s = yt[order]
        yp_s = yp[order]
        lbls_s = lbls[order]

        if ref_pids is None:
            ref_pids, ref_yt, ref_lbls = pids_s, yt_s, lbls_s
        else:
            if pids_s != ref_pids:
                raise ValueError(f"Person ID mismatch in {pf}")
        preds_stack.append(yp_s)
        per_job[Path(pf).parent.name + "/" + Path(pf).name] = compute_2d_regression_and_class_metrics(
            yt_s, yp_s, r6, true_labels=lbls_s, n_bootstrap=n_bootstrap, n_permutations=n_permutations, seed=seed
        )

    assert ref_yt is not None and ref_lbls is not None
    ens_pred = np.mean(np.stack(preds_stack, axis=0), axis=0)
    ens_metrics = compute_2d_regression_and_class_metrics(
        ref_yt, ens_pred, r6, true_labels=ref_lbls, n_bootstrap=n_bootstrap, n_permutations=n_permutations, seed=seed
    )
    return {
        "n_jobs": len(pred_files),
        "r6": float(r6),
        "per_job": per_job,
        "ensemble": ens_metrics,
    }


def main(argv: Optional[Sequence[str]] = None) -> int:
    p = argparse.ArgumentParser(description="Ensemble CP-4 2D regression predictions across parallel jobs.")
    p.add_argument("--preds", nargs="+", required=True, help="Per-job person-level prediction CSV files.")
    p.add_argument("--r6", type=float, default=0.38112938330749174, help="Equal-area R6 threshold.")
    p.add_argument("--out-json", required=True, help="Output JSON report path.")
    p.add_argument("--include-alignment", action="store_true", help="Attach CP-0 alignment metrics of CP-6 model.")
    p.add_argument("--seed", type=int, default=42)
    args = p.parse_args(argv)

    report = ensemble_prediction_files([Path(x) for x in args.preds], r6=args.r6, seed=args.seed)
    if args.include_alignment:
        import variable_peaks as vp

        report["cp0_alignment"] = vp.check_cp6_alignment()

    out = Path(args.out_json)
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(report, indent=2), encoding="utf-8")
    print(json.dumps({"n_jobs": report["n_jobs"], "ensemble": {k: report["ensemble"][k] for k in ("n_persons", "r2_2d", "r2_ci95", "norm_euclid_error", "derived_class_acc", "derived_balanced_acc", "derived_macro_f1", "binomial_p_vs_chance", "permutation_p_value")}}, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
