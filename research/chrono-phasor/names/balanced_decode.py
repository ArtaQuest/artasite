"""Memory-linear exact class-balanced decoding for the Chrono Phasor map."""
from __future__ import annotations
import ctypes, hashlib, os, subprocess, tempfile
from pathlib import Path
import numpy as np

ANGLES = {1: 90.0, 2: 45.0, 3: 135.0, 4: 0.0, 5: 180.0, 7: -45.0, 8: -135.0, 9: -90.0}
SECTORS = np.array([4, 2, 1, 3, 5, 8, 9, 7])
_lib = None


def _load():
    global _lib
    if _lib is None:
        src = Path(__file__).resolve().parent / "quota_assign.c"
        if not src.exists():
            src = Path(__file__).resolve().parent / "quota_assign.c"
        h = hashlib.sha1(src.read_bytes()).hexdigest()[:12]
        so = Path(tempfile.gettempdir()) / f"chrono_quota_{os.getuid()}_{h}.so"
        if not so.exists():
            tmp = so.with_suffix(f".{os.getpid()}.so")
            subprocess.run(["cc", "-O3", "-shared", "-fPIC", str(src), "-o", str(tmp), "-lm"], check=True)
            os.replace(tmp, so)
        lib = ctypes.CDLL(str(so))
        dp = ctypes.POINTER(ctypes.c_double)
        ip = ctypes.POINTER(ctypes.c_int)
        lib.quota_c.argtypes = [dp, ctypes.c_int, ctypes.c_int, ip, dp, ip]
        lib.quota_c.restype = None
        _lib = lib
    return _lib


def quotas(n, k=9):
    q = np.full(k, n // k, dtype=np.int32)
    q[: n % k] += 1
    return q


def quota_assign(S):
    """Maximize the sum of scores subject to equal class quotas (differing by at most one)."""
    S = np.ascontiguousarray(S, dtype=np.float64)
    n, k = S.shape
    if not np.all(np.isfinite(S)):
        raise ValueError("Non-finite classification scores")
    q = quotas(n, k)
    scale = float(np.std(S))
    if scale > 0:
        S = np.ascontiguousarray((S - S.mean()) / scale)
    # Any additive class bias leaves the fixed-quota optimum unchanged.
    # Annealed Sinkhorn supplies a bias that makes the starting assignment nearly balanced.
    b = np.zeros(k)
    for temp in (1.0, 0.5, 0.25, 0.12, 0.06, 0.03):
        v = b / temp
        for _ in range(12):
            L = S / temp + v
            L -= L.max(1, keepdims=True)
            P = np.exp(L)
            P /= P.sum(1, keepdims=True)
            v += np.log(np.maximum(q, 1e-12) / np.maximum(P.sum(0), 1e-12))
        b = v * temp
    d = np.empty(n, dtype=np.int32)
    dp = ctypes.POINTER(ctypes.c_double)
    ip = ctypes.POINTER(ctypes.c_int)
    _load().quota_c(S.ctypes.data_as(dp), n, k, q.ctypes.data_as(ip), b.ctypes.data_as(dp), d.ctypes.data_as(ip))
    if np.any(d < 0) or not np.array_equal(np.bincount(d, minlength=k), q):
        raise RuntimeError("Quota assignment failed")
    return d.astype(np.int64) + 1


def cls_of(Y, r6):
    Y = np.asarray(Y)
    sec = np.rint(np.arctan2(Y[:, 1], Y[:, 0]) / (np.pi / 4)).astype(int) % 8
    out = SECTORS[sec].copy()
    out[np.hypot(Y[:, 0], Y[:, 1]) <= r6] = 6
    return out


def project(reg, pred, r6, margin=1e-3):
    reg = np.asarray(reg, dtype=float)
    out = reg.copy()
    r = np.hypot(reg[:, 0], reg[:, 1])
    center = pred == 6
    out_c = center & (r > r6)
    out[out_c] *= ((r6 - margin) / r[out_c])[:, None]
    move = (~center) & (cls_of(reg, r6) != pred)
    if np.any(move):
        theta = np.array([0.0] + [np.radians(ANGLES.get(k, 0.0)) for k in range(1, 10)])[pred[move]]
        ang = np.arctan2(reg[move, 1], reg[move, 0])
        delta = (ang - theta + np.pi) % (2 * np.pi) - np.pi
        half = np.radians(22.5) - 0.01
        delta = np.clip(delta, -half, half)
        delta[r[move] < 1e-9] = 0
        rr = np.clip(r[move], r6 + margin, 1.0)
        out[move, 0] = rr * np.cos(theta + delta)
        out[move, 1] = rr * np.sin(theta + delta)
    # Rare rounding cases on a boundary: move to the sector centre.
    bad = cls_of(out, r6) != pred
    for i in np.flatnonzero(bad):
        if pred[i] == 6:
            out[i] = 0
        else:
            t = np.radians(ANGLES[int(pred[i])])
            out[i] = [(r6 + 1) / 2 * np.cos(t), (r6 + 1) / 2 * np.sin(t)]
    return out


def r2(yt, yp):
    return float(1 - np.sum((yt - yp) ** 2) / np.sum((yt - yt.mean(0)) ** 2))


def confusion(pred, y):
    return np.bincount((np.asarray(y) - 1) * 9 + (np.asarray(pred) - 1), minlength=81).reshape(9, 9)


def bal_acc(pred, y):
    C = confusion(pred, y)
    return float(np.mean(np.diag(C) / np.maximum(C.sum(1), 1)))


def macro_f1(pred, y):
    C = confusion(pred, y).astype(float)
    den = C.sum(0) + C.sum(1)
    return float(np.mean(np.divide(2 * np.diag(C), den, out=np.zeros(9), where=den > 0)))


def counts(pred):
    return {str(k): int(v) for k, v in enumerate(np.bincount(pred, minlength=10)[1:], 1)}
