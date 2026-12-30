"""Fast 2D regression probes (Ridge with person-grouped CV, MLP) and permutation tests."""

from __future__ import annotations

import math
import sys
from pathlib import Path
from typing import Any, Dict, List, Mapping, Optional, Sequence, Tuple

import numpy as np

_CP_ROOT = str(Path(__file__).resolve().parent.parent)
if _CP_ROOT not in sys.path:
    sys.path.insert(0, _CP_ROOT)

from alignment import regression_metrics  # noqa: E402

_MODEL_DIR = str(Path(__file__).resolve().parent.parent / "model")
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)

import chrono_phasor_ennead as cpe  # noqa: E402

DEFAULT_RIDGE_ALPHAS: Tuple[float, ...] = (1.0, 10.0, 100.0, 1000.0, 10000.0, 100000.0)


def resample_uniform(
    pool: Sequence[str],
    labels: Mapping[str, int] | Sequence[int] | np.ndarray,
    per_class: Optional[int],
    seed: int,
) -> List[str]:
    """Deterministically sample per_class persons from each of classes 1..9."""
    pool_list = list(pool)
    if len(pool_list) != len(set(pool_list)):
        raise ValueError("pool must contain unique person IDs")

    if isinstance(labels, Mapping):
        label_map = {pid: int(labels[pid]) for pid in pool_list}
    else:
        lbl_arr = list(labels)
        if len(lbl_arr) != len(pool_list):
            raise ValueError(f"labels length ({len(lbl_arr)}) != pool length ({len(pool_list)})")
        label_map = {pid: int(lbl) for pid, lbl in zip(pool_list, lbl_arr)}

    by_class: Dict[int, List[str]] = {c: [] for c in range(1, 10)}
    for pid in pool_list:
        c = label_map[pid]
        if c not in by_class:
            raise ValueError(f"Invalid class label {c!r} for person {pid!r}; expected 1..9")
        by_class[c].append(pid)

    min_avail = min(len(by_class[c]) for c in range(1, 10))
    target = min_avail if per_class is None else int(per_class)
    if target <= 0:
        raise ValueError(f"per_class must be positive (min available across 9 classes is {min_avail})")
    if target > min_avail:
        counts = {c: len(by_class[c]) for c in range(1, 10)}
        raise ValueError(f"Requested per_class={target} exceeds smallest class count {min_avail}: {counts}")

    rng = np.random.default_rng(int(seed))
    selected: List[str] = []
    for c in range(1, 10):
        cands = sorted(by_class[c])
        idx = rng.choice(len(cands), size=target, replace=False)
        selected.extend(cands[int(i)] for i in sorted(idx))
    return selected


def label_entropy_bits(labels: np.ndarray) -> float:
    """Normalized Shannon entropy (0..1) of 9-class distribution."""
    counts = np.bincount(np.asarray(labels, dtype=np.int64), minlength=10)[1:10]
    total = counts.sum()
    if total <= 0:
        return 0.0
    p = counts[counts > 0] / float(total)
    return float(-np.sum(p * np.log2(p)) / math.log2(9.0))


def evaluate_predictions(
    y_true: np.ndarray,
    y_pred: np.ndarray,
    r6: float,
    person_ids: Optional[Sequence[str]] = None,
) -> Dict[str, float]:
    """Compute image-level and (optional) person-averaged 2D regression + derived class metrics."""
    m_img = regression_metrics(y_true, y_pred, r6)

    yt = np.asarray(y_true, dtype=np.float64)
    yp = np.asarray(y_pred, dtype=np.float64)
    c_true = np.array([cpe.classify_point(complex(x, y), r6) for x, y in yt], dtype=np.int64)
    c_pred = np.array([cpe.classify_point(complex(x, y), r6) for x, y in yp], dtype=np.int64)
    recalls = []
    for c in range(1, 10):
        mask = c_true == c
        if np.any(mask):
            recalls.append(float(np.mean(c_pred[mask] == c)))
    bal_acc = float(np.mean(recalls)) if recalls else 0.0

    out: Dict[str, float] = {
        "r2_2d": float(m_img["r2"]),
        "norm_euclid_error": float(m_img["normalized_euclidean_error"]),
        "mean_euclid_error": float(m_img["mean_euclidean_error"]),
        "target_rms_radius": float(m_img["target_rms_radius"]),
        "derived_class_acc": float(m_img["class_accuracy_9way"]),
        "derived_balanced_acc": bal_acc,
    }

    if person_ids is not None:
        pid_to_idx: Dict[str, List[int]] = {}
        for i, pid in enumerate(person_ids):
            pid_to_idx.setdefault(str(pid), []).append(i)
        n_p = len(pid_to_idx)
        yp_p = np.empty((n_p, 2), dtype=np.float64)
        yt_p = np.empty((n_p, 2), dtype=np.float64)
        for j, idxs in enumerate(pid_to_idx.values()):
            yp_p[j] = yp[idxs].mean(axis=0)
            yt_p[j] = yt[idxs[0]]
        mp = regression_metrics(yt_p, yp_p, r6)
        cp_true = np.array([cpe.classify_point(complex(x, y), r6) for x, y in yt_p], dtype=np.int64)
        cp_pred = np.array([cpe.classify_point(complex(x, y), r6) for x, y in yp_p], dtype=np.int64)
        p_recalls = [float(np.mean(cp_pred[cp_true == c] == c)) for c in range(1, 10) if np.any(cp_true == c)]
        out["person_r2_2d"] = float(mp["r2"])
        out["person_norm_euclid_error"] = float(mp["normalized_euclidean_error"])
        out["person_derived_class_acc"] = float(mp["class_accuracy_9way"])
        out["person_derived_balanced_acc"] = float(np.mean(p_recalls)) if p_recalls else 0.0

    return out


def _balanced_train_mean(y_train: np.ndarray, r6: float) -> np.ndarray:
    """Class-balanced mean of training targets across classes 1..9 (train-only, zero val leakage).

    Compensates for the Gregorian calendar having more births on days 1..3 (31-day months)
    when evaluating on a uniform 9-class validation split.
    """
    y = np.asarray(y_train, dtype=np.float64)
    cls = np.array([cpe.classify_point(complex(x, yy), r6) for x, yy in y], dtype=np.int64)
    means = [y[cls == c].mean(axis=0) for c in range(1, 10) if np.any(cls == c)]
    if not means:
        return y.mean(axis=0)
    return np.mean(means, axis=0)


class FastRidge2D:
    """Precomputed eigendecomposition Ridge solver for fast multi-candidate 2D regression."""

    def __init__(
        self,
        x_train: np.ndarray,
        person_ids_train: Sequence[str],
        n_folds: int = 5,
        seed: int = 42,
    ) -> None:
        self.x_mean = x_train.mean(axis=0, dtype=np.float64)
        self.x_tr_c = x_train.astype(np.float32, copy=False) - self.x_mean.astype(np.float32)
        self.n_samples, self.n_features = self.x_tr_c.shape

        g_full = (self.x_tr_c.T @ self.x_tr_c).astype(np.float64)
        evals, evecs = np.linalg.eigh(g_full)
        self.evals = np.maximum(evals, 0.0)
        self.evecs = evecs

        unique_pids = sorted(set(str(p) for p in person_ids_train))
        rng = np.random.default_rng(int(seed))
        perm = rng.permutation(len(unique_pids))
        pid_to_fold = {unique_pids[int(idx)]: int(rank % n_folds) for rank, idx in enumerate(perm)}
        self.fold_of_row = np.array([pid_to_fold[str(p)] for p in person_ids_train], dtype=np.int32)
        self.n_folds = int(n_folds)

        self._fold_eigs: List[Tuple[np.ndarray, np.ndarray, np.ndarray]] = []
        for f in range(self.n_folds):
            val_idx = np.flatnonzero(self.fold_of_row == f)
            x_f = self.x_tr_c[val_idx]
            g_f = (x_f.T @ x_f).astype(np.float64)
            ev_f, ec_f = np.linalg.eigh(g_full - g_f)
            self._fold_eigs.append((np.maximum(ev_f, 0.0), ec_f, val_idx))

    def select_alpha_cv(
        self,
        y_train: np.ndarray,
        alphas: Sequence[float] = DEFAULT_RIDGE_ALPHAS,
    ) -> Tuple[float, float]:
        """Select optimal Ridge alpha by person-grouped K-fold CV on R^2."""
        y = np.asarray(y_train, dtype=np.float64)
        y_mean = y.mean(axis=0)
        y_c = y - y_mean
        xty_full = (self.x_tr_c.T @ y_c.astype(np.float32)).astype(np.float64)

        ss_res = np.zeros(len(alphas), dtype=np.float64)
        ss_tot = float(np.sum(y_c * y_c))

        for ev_f, ec_f, val_idx in self._fold_eigs:
            x_val_f = self.x_tr_c[val_idx]
            y_val_f = y[val_idx]
            n_tr_f = self.n_samples - len(val_idx)
            y_mean_tr = (y.sum(axis=0) - y_val_f.sum(axis=0)) / float(max(n_tr_f, 1))
            xty_f = xty_full - (x_val_f.T @ (y_val_f - y_mean).astype(np.float32)).astype(np.float64)
            proj = ec_f.T @ xty_f
            for ai, alpha in enumerate(alphas):
                w = ec_f @ (proj / (ev_f + float(alpha))[:, None])
                pred = (x_val_f @ w.astype(np.float32)).astype(np.float64) + y_mean_tr
                diff = y_val_f - pred
                ss_res[ai] += float(np.sum(diff * diff))

        r2s = 1.0 - ss_res / max(ss_tot, 1e-12)
        best_i = int(np.argmax(r2s))
        return float(alphas[best_i]), float(r2s[best_i])

    def fit_predict(
        self,
        y_train: np.ndarray,
        x_eval: np.ndarray,
        alpha: float,
        intercept: Optional[np.ndarray] = None,
    ) -> np.ndarray:
        """Fit full-train Ridge at alpha and predict 2D targets on x_eval."""
        y = np.asarray(y_train, dtype=np.float64)
        y_mean = y.mean(axis=0)
        y_c = y - y_mean
        xty = (self.x_tr_c.T @ y_c.astype(np.float32)).astype(np.float64)
        proj = self.evecs.T @ xty
        w = self.evecs @ (proj / (self.evals + float(alpha))[:, None])
        x_ev_c = x_eval.astype(np.float32, copy=False) - self.x_mean.astype(np.float32)
        b = y_mean if intercept is None else np.asarray(intercept, dtype=np.float64)
        return (x_ev_c @ w.astype(np.float32)).astype(np.float64) + b


def fit_and_eval_ridge(
    solver: FastRidge2D,
    y_train: np.ndarray,
    x_val: np.ndarray,
    y_val: np.ndarray,
    r6: float,
    val_person_ids: Optional[Sequence[str]] = None,
    alphas: Sequence[float] = DEFAULT_RIDGE_ALPHAS,
) -> Dict[str, Any]:
    """Select alpha by person-grouped CV on train, then score on uniform val."""
    best_alpha, cv_r2 = solver.select_alpha_cv(y_train, alphas=alphas)
    y_bal_mean = _balanced_train_mean(y_train, r6)
    y_pred = solver.fit_predict(y_train, x_val, alpha=best_alpha, intercept=y_bal_mean)
    metrics = evaluate_predictions(y_val, y_pred, r6, person_ids=val_person_ids)
    mean_pred = np.tile(y_bal_mean, (len(y_val), 1))
    baseline = evaluate_predictions(y_val, mean_pred, r6, person_ids=val_person_ids)
    return {
        "probe": "ridge",
        "best_alpha": best_alpha,
        "cv_r2_2d": cv_r2,
        "val_metrics": metrics,
        "mean_baseline": baseline,
    }


def _pca_project(
    x_train: np.ndarray,
    x_val: np.ndarray,
    n_components: int,
) -> Tuple[np.ndarray, np.ndarray]:
    """Exact pure-NumPy PCA projection via covariance eigendecomposition."""
    x_tr = np.asarray(x_train, dtype=np.float32)
    x_va = np.asarray(x_val, dtype=np.float32)
    mean = x_tr.mean(axis=0, dtype=np.float64).astype(np.float32)
    xc_tr = x_tr - mean
    xc_va = x_va - mean
    k = min(int(n_components), xc_tr.shape[0], xc_tr.shape[1])
    cov = (xc_tr.T @ xc_tr).astype(np.float64) / float(max(len(xc_tr) - 1, 1))
    _, evecs = np.linalg.eigh(cov)
    proj = evecs[:, -k:][:, ::-1].astype(np.float32)
    return xc_tr @ proj, xc_va @ proj


def fit_and_eval_mlp(
    x_train: np.ndarray,
    y_train: np.ndarray,
    x_val: np.ndarray,
    y_val: np.ndarray,
    r6: float,
    val_person_ids: Optional[Sequence[str]] = None,
    seed: int = 42,
    hidden_layer_sizes: Tuple[int, ...] = (128, 32),
    pca_dim: Optional[int] = 128,
    max_iter: int = 40,
) -> Dict[str, Any]:
    """Fit a small L2-regularized 2D ReLU MLP regressor (pure NumPy + Adam + early stopping)."""
    rng = np.random.default_rng(int(seed))
    x_tr = np.asarray(x_train, dtype=np.float32)
    x_va = np.asarray(x_val, dtype=np.float32)
    if pca_dim is not None and pca_dim < min(x_tr.shape[0], x_tr.shape[1]):
        x_tr_p, x_va_p = _pca_project(x_tr, x_va, int(pca_dim))
    else:
        x_tr_p, x_va_p = x_tr, x_va

    # Standardize features for stable Adam training
    mu = x_tr_p.mean(axis=0, keepdims=True)
    sd = x_tr_p.std(axis=0, keepdims=True) + 1e-6
    x_tr_p = (x_tr_p - mu) / sd
    x_va_p = (x_va_p - mu) / sd

    y_tr_all = np.asarray(y_train, dtype=np.float32)
    # 90/10 internal early-stopping split
    n = len(x_tr_p)
    perm = rng.permutation(n)
    n_es = max(1, int(0.1 * n))
    es_idx, tr_idx = perm[:n_es], perm[n_es:]
    x_fit, y_fit = x_tr_p[tr_idx], y_tr_all[tr_idx]
    x_es, y_es = x_tr_p[es_idx], y_tr_all[es_idx]

    dims = [x_tr_p.shape[1], *hidden_layer_sizes, 2]
    weights = [
        (rng.standard_normal((dims[i], dims[i + 1])).astype(np.float32) * np.sqrt(2.0 / dims[i]))
        for i in range(len(dims) - 1)
    ]
    biases = [np.zeros((1, dims[i + 1]), dtype=np.float32) for i in range(len(dims) - 1)]

    mw = [np.zeros_like(w) for w in weights]
    vw = [np.zeros_like(w) for w in weights]
    mb = [np.zeros_like(b) for b in biases]
    vb = [np.zeros_like(b) for b in biases]

    lr = 1e-3
    wd = 1e-2
    beta1, beta2, eps = 0.9, 0.999, 1e-8
    batch_size = min(512, max(16, len(x_fit) // 20))
    best_es = float("inf")
    best_state = ([w.copy() for w in weights], [b.copy() for b in biases])
    no_imp = 0
    step = 0
    epochs_run = 0

    def _forward(x: np.ndarray) -> Tuple[List[np.ndarray], List[np.ndarray]]:
        acts = [x]
        pre = []
        h = x
        for li in range(len(weights) - 1):
            z = h @ weights[li] + biases[li]
            pre.append(z)
            h = np.maximum(z, 0.0)
            acts.append(h)
        out = h @ weights[-1] + biases[-1]
        pre.append(out)
        acts.append(out)
        return acts, pre

    for epoch in range(int(max_iter)):
        epochs_run = epoch + 1
        order = rng.permutation(len(x_fit))
        for start in range(0, len(x_fit), batch_size):
            b_idx = order[start : start + batch_size]
            xb, yb = x_fit[b_idx], y_fit[b_idx]
            acts, pre = _forward(xb)
            grad = 2.0 * (acts[-1] - yb) / float(len(xb))
            step += 1
            for li in range(len(weights) - 1, -1, -1):
                gw = acts[li].T @ grad + wd * weights[li]
                gb = grad.sum(axis=0, keepdims=True)
                if li > 0:
                    grad = (grad @ weights[li].T) * (pre[li - 1] > 0.0)
                mw[li] = beta1 * mw[li] + (1.0 - beta1) * gw
                vw[li] = beta2 * vw[li] + (1.0 - beta2) * (gw * gw)
                mb[li] = beta1 * mb[li] + (1.0 - beta1) * gb
                vb[li] = beta2 * vb[li] + (1.0 - beta2) * (gb * gb)
                mwh = mw[li] / (1.0 - beta1 ** step)
                vwh = vw[li] / (1.0 - beta2 ** step)
                mbh = mb[li] / (1.0 - beta1 ** step)
                vbh = vb[li] / (1.0 - beta2 ** step)
                weights[li] -= lr * mwh / (np.sqrt(vwh) + eps)
                biases[li] -= lr * mbh / (np.sqrt(vbh) + eps)

        es_pred = _forward(x_es)[0][-1]
        es_loss = float(np.mean((es_pred - y_es) ** 2))
        if es_loss + 1e-6 < best_es:
            best_es = es_loss
            best_state = ([w.copy() for w in weights], [b.copy() for b in biases])
            no_imp = 0
        else:
            no_imp += 1
            if no_imp >= 6:
                break

    weights, biases = best_state
    y_pred = _forward(x_va_p)[0][-1].astype(np.float64)
    metrics = evaluate_predictions(y_val, y_pred, r6, person_ids=val_person_ids)
    return {
        "probe": "mlp",
        "hidden_layer_sizes": list(hidden_layer_sizes),
        "pca_dim": pca_dim,
        "n_iter": epochs_run,
        "val_metrics": metrics,
    }


def permutation_test_ridge(
    solver: FastRidge2D,
    y_train: np.ndarray,
    train_person_ids: Sequence[str],
    x_val: np.ndarray,
    y_val: np.ndarray,
    r6: float,
    alpha: float,
    observed_r2: float,
    n_permutations: int = 100,
    seed: int = 42,
) -> Dict[str, Any]:
    """Person-level target permutation test for 2D Ridge regression R^2."""
    rng = np.random.default_rng(int(seed))
    y_tr = np.asarray(y_train, dtype=np.float64)
    y_va = np.asarray(y_val, dtype=np.float64)

    unique_pids = sorted(set(str(p) for p in train_person_ids))
    pid_to_u = {p: i for i, p in enumerate(unique_pids)}
    row_to_u = np.array([pid_to_u[str(p)] for p in train_person_ids], dtype=np.int32)
    person_targets = np.empty((len(unique_pids), 2), dtype=np.float64)
    for row_i, u_i in enumerate(row_to_u):
        person_targets[u_i] = y_tr[row_i]

    null_r2s = np.empty(int(n_permutations), dtype=np.float64)
    x_ev_c = x_val.astype(np.float32, copy=False) - solver.x_mean.astype(np.float32)
    denom = (solver.evals + float(alpha))[:, None]
    y_va_c = y_va - y_va.mean(axis=0)
    ss_tot = float(np.sum(y_va_c * y_va_c))

    y_bal_mean = _balanced_train_mean(y_tr, r6)
    for k in range(int(n_permutations)):
        perm_targets = person_targets[rng.permutation(len(unique_pids))]
        y_perm = perm_targets[row_to_u]
        y_mean = y_perm.mean(axis=0)
        xty = (solver.x_tr_c.T @ (y_perm - y_mean).astype(np.float32)).astype(np.float64)
        w = solver.evecs @ ((solver.evecs.T @ xty) / denom)
        pred = (x_ev_c @ w.astype(np.float32)).astype(np.float64) + y_bal_mean
        diff = y_va - pred
        null_r2s[k] = 1.0 - float(np.sum(diff * diff)) / max(ss_tot, 1e-12)

    p_value = float((np.sum(null_r2s >= observed_r2) + 1) / (len(null_r2s) + 1))
    return {
        "n_permutations": int(n_permutations),
        "observed_r2_2d": float(observed_r2),
        "null_mean_r2_2d": float(np.mean(null_r2s)),
        "null_std_r2_2d": float(np.std(null_r2s)),
        "null_max_r2_2d": float(np.max(null_r2s)),
        "p_value": p_value,
    }
