#!/usr/bin/env python3
"""Class-balanced decoding utilities for the Chrono Phasor 2D map."""
from __future__ import annotations
import sys
import numpy as np
from scipy.optimize import linear_sum_assignment
from sklearn.metrics import f1_score

sys.path.insert(0, "/workspace/artasite/research/chrono-phasor/model")
import chrono_phasor_ennead as cpe


def cls_of(yp, r6):
    return np.array([cpe.classify_point(complex(x, y), r6) for x, y in yp], dtype=int)


def r2(yt, yp):
    return float(1 - np.sum((yt - yp) ** 2) / np.sum((yt - yt.mean(0)) ** 2))


def bal_acc(pred, y):
    return float(np.mean([np.mean(pred[y == k] == k) for k in range(1, 10)]))


def macro_f1(pred, y):
    return float(f1_score(y, pred, average="macro", labels=list(range(1, 10))))


def quotas(n, k=9):
    q = [n // k] * k
    for i in range(n % k):
        q[i] += 1
    return q


def quota_assign(S):
    """Assign classes 1..9 to rows to maximise sum of scores S (n, 9) with equal quotas."""
    n = len(S)
    q = quotas(n)
    cols = np.concatenate([np.full(q[k], k) for k in range(9)])
    ri, ci = linear_sum_assignment(-S[:, cols])
    out = np.empty(n, int)
    out[ri] = cols[ci] + 1
    return out


def prior_correct_assign(logp, iters=300, lr=0.5):
    """Independent per-person decoding: add class biases so the mean predicted distribution is uniform."""
    b = np.zeros(logp.shape[1])
    for _ in range(iters):
        p = logp + b
        p = p - p.max(1, keepdims=True)
        p = np.exp(p); p /= p.sum(1, keepdims=True)
        b -= lr * np.log(np.maximum(p.mean(0), 1e-12) * 9)
    return (logp + b).argmax(1) + 1, b


def gauss_scores(p_ref, lbl_ref, p):
    S = np.zeros((len(p), 9))
    for k in range(1, 10):
        m = lbl_ref == k
        mu = p_ref[m].mean(0)
        C = np.cov(p_ref[m].T) + 1e-9 * np.eye(2)
        Ci = np.linalg.inv(C)
        d = p - mu
        S[:, k - 1] = -0.5 * np.einsum("ij,jk,ik->i", d, Ci, d) - 0.5 * np.log(np.linalg.det(C))
    return S


def direction_scores(p, mu, sd, means):
    z = (p - mu) / sd
    u = means - means.mean(0)
    u = u / np.maximum(np.linalg.norm(u, axis=1, keepdims=True), 1e-9)
    return z @ u.T


def zscore_cols(S):
    return (S - S.mean(0)) / np.maximum(S.std(0), 1e-12)


def project_into_region(pos, k, r6, margin=1e-3):
    """Move a 2D point to the nearest point inside class k's region (used only if it fell outside)."""
    x, y = float(pos[0]), float(pos[1])
    r = math_hypot(x, y)
    if k == 6:
        if r <= r6:
            return np.array([x, y])
        s = (r6 - margin) / r
        return np.array([x * s, y * s])
    if cpe.classify_point(complex(x, y), r6) == k:
        return np.array([x, y])
    theta = np.radians(cpe.TARGET_ANGLES_DEG[k])
    half = np.radians(22.5) - 0.5
    if r < 1e-9:
        ang = theta
    else:
        ang = np.arctan2(y, x)
        d = (ang - theta + np.pi) % (2 * np.pi) - np.pi
        ang = theta + np.clip(d, -half, half)
    rr = max(r, r6 + margin)
    rr = min(rr, 1.0)
    return np.array([rr * np.cos(ang), rr * np.sin(ang)])


def math_hypot(x, y):
    return float(np.hypot(x, y))


def map_to_positions(pred_cls, mode, means, reg=None, r6=None):
    if mode == "class_mean":
        return means[pred_cls - 1].copy()
    if mode == "regress_projected":
        out = reg.copy()
        for i, k in enumerate(pred_cls):
            out[i] = project_into_region(reg[i], int(k), r6)
        return out
    raise ValueError(mode)


def counts(pred):
    c = np.bincount(pred, minlength=10)[1:]
    return c


def summary(pred_cls, pos, y, Y, r6):
    c = counts(pred_cls)
    derived = cls_of(pos, r6)
    return {
        "balanced_accuracy": bal_acc(pred_cls, y),
        "macro_f1": macro_f1(pred_cls, y),
        "accuracy": float(np.mean(pred_cls == y)),
        "decoded_r2": r2(Y, pos),
        "pred_class_counts": {str(k): int(c[k - 1]) for k in range(1, 10)},
        "min_class_share": float(c.min() / c.sum()),
        "max_min_ratio": float(c.max() / max(c.min(), 1)),
        "derived_class_matches_decoded": float(np.mean(derived == pred_cls)),
    }


def confusion(y, pred):
    M = np.zeros((9, 9), int)
    for t, p in zip(y, pred):
        M[t - 1, p - 1] += 1
    return M.tolist()


def boot_ci(fn, n, n_boot=1000, seed=0):
    rng = np.random.default_rng(seed)
    vals = [fn(rng.integers(0, n, n)) for _ in range(n_boot)]
    return [float(np.percentile(vals, 2.5)), float(np.percentile(vals, 97.5))]
