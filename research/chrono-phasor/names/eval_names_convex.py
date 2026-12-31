"""Sparse, memory-efficient evaluation of name -> Chrono Phasor prediction.

Exact weighted ridge is solved in an orthonormal basis of the training feature span.
The two heads are tuned independently on validation: 2D ridge by raw R² and the
one-hot ridge classifier by class-balanced accuracy.
"""
from __future__ import annotations
import gc, json, os, sys, time
from pathlib import Path
os.environ.setdefault("OMP_NUM_THREADS", "4")
os.environ.setdefault("OPENBLAS_NUM_THREADS", "4")
os.environ.setdefault("MKL_NUM_THREADS", "4")
import numpy as np
import scipy.sparse as sp
from scipy.linalg import eigh
from sklearn.feature_extraction.text import CountVectorizer
from sklearn.model_selection import StratifiedKFold
from sklearn.preprocessing import SplineTransformer

HERE = Path(__file__).resolve().parent
for p in (HERE, HERE / "convex", HERE.parent / "balanced"):
    if p.exists() and str(p) not in sys.path:
        sys.path.append(str(p))
sys.path.insert(0, str(HERE))
if (HERE / "convex").exists():
    sys.path.insert(0, str(HERE / "convex"))

import name_convex_data as nd
import balanced_decode as dec

WORK = Path("/workspace/cp_work/names")
OUT = Path(os.environ.get("CHRONO_NAMES_OUT", str(WORK)))
ALPHAS = [10.0, 100.0, 1000.0, 10000.0, 100000.0]
CS = [10.0, 100.0, 1000.0, 10000.0, 100000.0]
FAMILIES = ("name", "year", "name+year")


def onehot(y):
    o = np.zeros((len(y), 9))
    o[np.arange(len(y)), np.asarray(y) - 1] = 1
    return o


def dump(obj, path):
    path = Path(path)
    tmp = path.with_suffix(path.suffix + ".tmp")
    with tmp.open("w") as f:
        json.dump(obj, f, indent=1, ensure_ascii=False, default=lambda x: x.item() if hasattr(x, "item") else str(x))
    os.replace(tmp, path)


class Features:
    def __init__(self, pp, top):
        self.pp = pp
        self.masks = {s: pp["split"] == s for s in ("train", "val", "test")}
        names, self.ids_all = np.unique(pp["name"], return_inverse=True)
        self.names = names
        self.lookup = {n: i for i, n in enumerate(names)}
        self.ids = {s: self.ids_all[m] for s, m in self.masks.items()}
        self.ids["names"] = np.array([self.lookup[n] for n in top], dtype=int)
        tr = self.masks["train"]
        vec = CountVectorizer(analyzer="char_wb", ngram_range=(2, 4), min_df=2, dtype=np.float64)
        vec.fit([nd.fold_ascii(n) for n in names[np.unique(self.ids["train"])]])
        C = vec.transform([nd.fold_ascii(n) for n in names]).tocsr()
        sums = np.asarray(C.sum(1)).ravel()
        self.char = sp.diags(1.0 / np.maximum(sums, 1)) @ C
        self.char = self.char.tocsr()
        self.folds = list(StratifiedKFold(5, shuffle=True, random_state=42).split(
            np.zeros(tr.sum()), pp["label"][tr]))
        yr = pp["year"]
        mu, sd = yr[tr].mean(), yr[tr].std()
        spl = SplineTransformer(n_knots=6, degree=3).fit(((yr[tr] - mu) / sd)[:, None])
        self.year = {s: spl.transform(((yr[m] - mu) / sd)[:, None]) for s, m in self.masks.items()}

        # Orthonormal basis for character features seen in training.
        H = self.char[np.unique(self.ids["train"])]
        G = (H @ H.T).toarray()
        ev, U = eigh(G)
        keep = ev > max(float(ev.max()), 1.0) * 1e-12
        self.Q = np.asarray(H.T @ (U[:, keep] / np.sqrt(ev[keep])))
        self.Q = np.ascontiguousarray(self.Q)
        self.char_z = np.asarray(self.char @ self.Q)
        del G, U, H
        gc.collect()
        self.base = {}

    def encode(self, y, alpha=10.0):
        """Out-of-fold training encodings; full training table for held-out rows."""
        ids = self.ids["train"]
        U = len(self.names)

        def table(ix):
            yy = y[ix]
            w = nd.class_weights(yy)
            T = np.zeros((U, 9))
            np.add.at(T, (ids[ix], yy - 1), w)
            present = T.sum(1) > 0
            T = (T + alpha / 9) / (T.sum(1, keepdims=True) + alpha)
            T[~present] = 1 / 9
            return T

        out = {"train": np.empty((len(y), 9))}
        for a, b in self.folds:
            out["train"][b] = table(a)[ids[b]]
        full = table(np.arange(len(y)))
        for s in ("val", "test", "names"):
            out[s] = full[self.ids[s]]
        return out

    def reduced(self, family, s, te):
        ids = self.ids[s]
        parts = []
        if family in ("name", "name+year"):
            parts.extend([te[s], self.char_z[ids]])
        if family in ("year", "name+year"):
            parts.append(self.year[s])
        return np.hstack(parts)

    def original(self, family, s, te):
        """Original sparse feature matrix, used to verify the reduced solver."""
        ids = self.ids[s]
        parts = []
        if family in ("name", "name+year"):
            parts.extend([sp.csr_matrix(te[s]), self.char[ids]])
        if family in ("year", "name+year"):
            parts.append(sp.csr_matrix(self.year[s]))
        return sp.hstack(parts, format="csr")


class RidgeSpace:
    """Weighted ridge with intercept. Reduced coordinates are orthonormal, so the
    L2 penalty is identical to ridge in the original feature coordinates."""

    def __init__(self, F, family, te, y, splits=("val", "names")):
        self.F, self.family = F, family
        self.w = nd.class_weights(y)
        w = self.w
        Z = F.reduced(family, "train", te)
        n, d = Z.shape
        self.mx = (w @ Z) / w.sum()
        A = np.zeros((d, d))
        for start in range(0, n, 2048):
            z = Z[start:start + 2048]
            z -= self.mx
            wz = z * w[start:start + 2048, None]
            A += z.T @ wz
        self.Z = Z  # now centered
        ev, V = eigh(A, overwrite_a=True, check_finite=False)
        del A
        ev = np.maximum(ev, 0)
        self.ev, self.V = ev, V
        self.E = {}
        for s in splits:
            if s in F.ids and (family != "year" or s != "names"):
                self.E[s] = (F.reduced(family, s, te) - self.mx) @ V
        self.te = te

    def fit_many(self, Y, alphas):
        Y = np.asarray(Y, dtype=float)
        w = self.w
        my = (w @ Y) / w.sum()
        B = self.V.T @ (self.Z.T @ ((Y - my) * w[:, None]))
        out = {}
        for a in alphas:
            coef = B / (self.ev[:, None] + a)
            out[a] = {s: E @ coef + my for s, E in self.E.items()}
        return out

    def add_split(self, s):
        self.E[s] = (self.F.reduced(self.family, s, self.te) - self.mx) @ self.V


def bootstrap(pred, y, pos_raw, Y, n_boot=2000, seed=0):
    rng = np.random.default_rng(seed)
    n = len(y)
    ba, rr = [], []
    for start in range(0, n_boot, 200):
        b = min(200, n_boot - start)
        ix = rng.integers(0, n, size=(b, n))
        codes = (y[ix] - 1) * 9 + (pred[ix] - 1)
        off = np.arange(b)[:, None] * 81
        C = np.bincount((codes + off).ravel(), minlength=b * 81).reshape(b, 9, 9)
        diag = np.diagonal(C, axis1=1, axis2=2)
        ba.extend(np.mean(diag / np.maximum(C.sum(2), 1), axis=1))
        yt = Y[ix]
        yp = pos_raw[ix]
        sse = ((yt - yp) ** 2).sum((1, 2))
        sst = ((yt - yt.mean(1, keepdims=True)) ** 2).sum((1, 2))
        rr.extend(1 - sse / sst)
    ci = lambda v: [float(np.percentile(v, 2.5)), float(np.percentile(v, 97.5))]
    return ci(ba), ci(rr)


def metrics(raw, scores, Y, y, r6, detail=True):
    d = dec.quota_assign(scores)
    pos = dec.project(raw, d, r6)
    m = dict(
        n=int(len(y)),
        balanced_accuracy=dec.bal_acc(d, y),
        macro_f1=dec.macro_f1(d, y),
        accuracy=float(np.mean(d == y)),
        r2_raw=dec.r2(Y, raw),
        r2_decoded=dec.r2(Y, pos),
        pred_class_counts=dec.counts(d),
        raw_geometric_class_counts=dec.counts(dec.cls_of(raw, r6)),
        decoded_point_class_matches=float(np.mean(dec.cls_of(pos, r6) == d)),
    )
    if detail:
        m["balanced_accuracy_ci95"], m["r2_raw_ci95"] = bootstrap(d, y, raw, Y)
    return m, d, pos


def paired_ci(d1, d2, p1, p2, y1, y2, Y1, Y2, n_boot=2000, seed=11):
    """Paired bootstrap CI for model 1 minus model 2 on the same people."""
    rng = np.random.default_rng(seed)
    n = len(y1)
    ba, rr = [], []
    for start in range(0, n_boot, 200):
        ix = rng.integers(0, n, size=(min(200, n_boot-start), n))
        b = len(ix)
        acc = []
        errs = []
        for d, p, y, Y in ((d1, p1, y1, Y1), (d2, p2, y2, Y2)):
            codes = (y[ix]-1)*9 + d[ix]-1 + np.arange(b)[:, None]*81
            C = np.bincount(codes.ravel(), minlength=b*81).reshape(b, 9, 9)
            acc.append(np.mean(np.diagonal(C, axis1=1, axis2=2) / np.maximum(C.sum(2), 1), axis=1))
            yt = Y[ix]
            errs.append(1 - ((yt-p[ix])**2).sum((1, 2)) / ((yt-yt.mean(1, keepdims=True))**2).sum((1, 2)))
        ba.extend(acc[0]-acc[1])
        rr.extend(errs[0]-errs[1])
    return {
        "balanced_accuracy_difference": float(dec.bal_acc(d1, y1)-dec.bal_acc(d2, y2)),
        "balanced_accuracy_ci95": [float(x) for x in np.percentile(ba, [2.5, 97.5])],
        "r2_raw_difference": float(dec.r2(Y1, p1)-dec.r2(Y2, p2)),
        "r2_raw_ci95": [float(x) for x in np.percentile(rr, [2.5, 97.5])],
    }
