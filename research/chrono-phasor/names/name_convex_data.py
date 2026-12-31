#!/usr/bin/env python3
"""Cleaned shared dataset for the name study + name features + phasor target variants.

People: keep_final == true in clean_people.csv (25,175). No further name filtering (males already removed).
Join: person_id = sha1(slug)[:16], slug from person_table.npz (built by build_table.py).
"""
from __future__ import annotations
from pathlib import Path
import hashlib, json, sys, unicodedata
import numpy as np
import pandas as pd
from sklearn.feature_extraction.text import CountVectorizer
from sklearn.model_selection import StratifiedKFold

sys.path.insert(0, str(Path(__file__).resolve().parent / 'convex'))
W = "/workspace/cp_work"


def pid_of(slug):
    return hashlib.sha1(str(slug).encode()).hexdigest()[:16]


def fold_ascii(s):
    s = unicodedata.normalize("NFKD", s)
    return "".join(ch for ch in s if not unicodedata.combining(ch)).lower()


def load_people():
    P = np.load(f"{W}/names/person_table.npz")
    slug = P["slug"].astype(str)
    pid = np.array([pid_of(s) for s in slug])
    c = pd.read_csv(f"{W}/clean/clean_people.csv", dtype={"person_id": str})
    keep = set(c.loc[c["keep_final"].astype(str).str.lower().isin(["true", "1"]), "person_id"])
    m = np.array([p in keep for p in pid])
    D = np.load(f"{W}/cache/person_data.npz")
    tv_ids = D["p_ids"].astype(str)
    T = np.load(f"{W}/r3_outputs/test_trackB_targets.npz")
    te_ids = T["person_ids"].astype(str)
    tv_pos = {s: i for i, s in enumerate(tv_ids)}
    te_pos = {s: i for i, s in enumerate(te_ids)}
    idx = np.where(m)[0]
    split = P["split"].astype(str)[idx]
    grid_idx = np.array([tv_pos[slug[i]] if slug[i] in tv_pos else te_pos[slug[i]] for i in idx])
    out = dict(slug=slug[idx], pid=pid[idx], split=split, name=P["name"].astype(str)[idx], dob=P["dob"].astype(str)[idx],
               year=P["year"].astype(float)[idx], label=P["label"].astype(int)[idx], grid_idx=grid_idx,
               Y_trackB=P["Y"][idx].astype(float))
    # sanity: labels of grids
    lab_tv = D["p_lbl"].astype(int); lab_te = T["label"].astype(int)
    gl = np.array([lab_tv[g] if s != "test" else lab_te[g] for s, g in zip(split, grid_idx)])
    assert np.all(gl == out["label"])
    return out


def trackB_variant(uranus_one=False):
    """Track B targets for all grids; optionally Uranus multiplier set to 1. Returns (Y_tv, Y_te, r6)."""
    import torch
    from torch_cp6 import TorchCP6, params_from_dict
    from torch_cp6_ext import make_with_test
    win = json.loads(open(f"{W}/phasor_tuning/winning_phasor_params.json").read())["params"]
    win = json.loads(json.dumps(win))
    if uranus_one:
        win["astro"]["body_multipliers"]["Uranus"] = 1.0
    P, beta, rsf, sso, pm = params_from_dict(win)
    tc = TorchCP6()
    ytv, (_, _, r6) = tc.targets(P, pm, beta, rsf, sso)
    tt = make_with_test()
    yte, _ = tt.targets(P, pm, beta, rsf, sso, grid="test")
    return ytv.numpy(), yte.numpy(), float(r6)


def gather(people, Ytv, Yte):
    return np.array([Ytv[g] if s != "test" else Yte[g] for s, g in zip(people["split"], people["grid_idx"])])


def class_weights(y):
    c = np.bincount(y, minlength=10).astype(float)
    w = np.zeros(len(y))
    for k in range(1, 10):
        if c[k] > 0:
            w[y == k] = len(y) / (9.0 * c[k])
    return w


class NameFeatures:
    """Name features: out-of-fold smoothed class target-encoding of the name identity (depends on the fixed
    numerology labels only, never on the 2D target) + char_wb 2-4-gram counts (row-normalised)."""

    def __init__(self, names_tr, y_tr, alpha_te=10.0, min_df=2):
        self.alpha = alpha_te
        self.vec = CountVectorizer(analyzer="char_wb", ngram_range=(2, 4), min_df=min_df)
        A = self.vec.fit_transform([fold_ascii(n) for n in names_tr]).toarray().astype(float)
        self.ng_tr = A / np.maximum(A.sum(1, keepdims=True), 1)
        self.names_tr = np.asarray(names_tr); self.y_tr = np.asarray(y_tr)
        # OOF encoding for train
        te = np.zeros((len(names_tr), 9))
        for a, b in StratifiedKFold(5, shuffle=True, random_state=42).split(np.zeros(len(y_tr)), y_tr):
            te[b] = self._encode(self.names_tr[a], self.y_tr[a], self.names_tr[b])
        self.te_tr = te
        self.full = self._table(self.names_tr, self.y_tr)

    def _table(self, nm, y):
        w = class_weights(y)
        tab = {}
        for n in set(nm):
            m = nm == n
            wk = np.array([w[m & (y == k)].sum() for k in range(1, 10)])
            tab[n] = (wk + self.alpha / 9) / (wk.sum() + self.alpha)
        return tab

    def _encode(self, nm_fit, y_fit, nm_ap):
        tab = self._table(np.asarray(nm_fit), np.asarray(y_fit))
        return np.array([tab.get(n, np.full(9, 1 / 9)) for n in nm_ap])

    def train(self):
        return np.hstack([self.te_tr, self.ng_tr])

    def apply(self, names):
        names = np.asarray(names)
        A = self.vec.transform([fold_ascii(n) for n in names]).toarray().astype(float)
        A = A / np.maximum(A.sum(1, keepdims=True), 1)
        te = np.array([self.full.get(n, np.full(9, 1 / 9)) for n in names])
        return np.hstack([te, A])
