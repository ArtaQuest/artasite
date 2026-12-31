#!/usr/bin/env python3
"""Class-balanced decoding evaluation for the Chrono Phasor face model.

Stage 'val': build candidate decoders, evaluate them on validation with nested CV, choose one.
Stage 'test': score the frozen choice once on the held-out test split.
Optional keep-lists restrict evaluation to cleaned subsets (keep_final == true in clean_people.csv).
"""
from __future__ import annotations
import argparse, json, sys, time
from pathlib import Path
import numpy as np, pandas as pd
from sklearn.linear_model import LogisticRegression, Ridge
from sklearn.model_selection import StratifiedKFold, KFold
from sklearn.preprocessing import SplineTransformer

sys.path.insert(0, "/workspace/cp_work/balanced")
import decode_lib as dl

W = Path("/workspace/cp_work")
OUT = W / "balanced"
BB = ["siglip2-so400m", "dinov2-large-reg", "eva02-large", "convnextv2-large", "buffalo_l", "adaface_ir101"]


def load_all():
    D = np.load(W / "cache/person_data.npz")
    ids = D["p_ids"].astype(str)
    va = D["p_is_val"].astype(bool)
    E = np.load(W / "learned_embedding/embeddings_128d_v2_multitask_trackB.npz")
    T = np.load(W / "r3_outputs/test_trackB_targets.npz")
    TE = np.load(OUT / "test_person_frozen_emb.npz")
    assert (TE["person_ids"].astype(str) == T["person_ids"].astype(str)).all()
    data = {
        "train": {"ids": ids[~va], "Y": E["Y_tr"].astype(float), "lbl": D["p_lbl"][~va].astype(int),
                  "by": D["p_birth_year"][~va].astype(float),
                  "X": np.nan_to_num(np.concatenate([D[f"emb_{b}"][~va].astype(np.float32) for b in BB], 1))},
        "val": {"ids": ids[va], "Y": E["Y_va"].astype(float), "lbl": D["p_lbl"][va].astype(int),
                "by": D["p_birth_year"][va].astype(float),
                "X": np.nan_to_num(np.concatenate([D[f"emb_{b}"][va].astype(np.float32) for b in BB], 1))},
        "test": {"ids": T["person_ids"].astype(str), "Y": np.column_stack([T["target_x"], T["target_y"]]).astype(float),
                 "lbl": T["label"].astype(int), "by": T["birth_year"].astype(float),
                 "X": np.nan_to_num(np.concatenate([TE[f"emb_{b}"].astype(np.float32) for b in BB], 1))},
    }
    fz = json.loads((W / "r3_outputs/frozen_model_config.json").read_text())
    coef = np.array(fz["coef"]); ic = np.array(fz["intercept"])
    def rd(path):
        d = pd.read_csv(path); return d[["pred_x", "pred_y"]].to_numpy(float), d.person_id.astype(str).to_numpy()
    parts_va, parts_te = [], []
    for b in ("siglip2", "dinov2", "convnextv2"):
        p, pid = rd(W / f"r3_outputs/{b}/r3_{b}_tuned_emb/val_predictions.csv"); assert (pid == data["val"]["ids"]).all(); parts_va.append(p)
        p, pid = rd(W / f"r3_outputs/test_infer/{b}/test_predictions.csv"); assert (pid == data["test"]["ids"]).all(); parts_te.append(p)
    Xva = np.concatenate(parts_va, 1); Xte = np.concatenate(parts_te, 1)
    oof = np.zeros_like(data["val"]["Y"])
    for a, b in KFold(5, shuffle=True, random_state=42).split(Xva):
        oof[b] = Ridge(alpha=1.0).fit(Xva[a], data["val"]["Y"][a]).predict(Xva[b])
    data["val"]["stack"] = oof
    data["val"]["stack_full"] = Xva @ coef.T + ic
    data["test"]["stack"] = Xte @ coef.T + ic
    sig = np.load(W / "r3_outputs/frozen_siglip2_ridge_preds.npz")
    data["train"]["sig_oof"] = sig["oof_train"].astype(float)
    return data


def keep_mask(ids, clean_people):
    if not clean_people:
        return np.ones(len(ids), bool)
    cp = pd.read_csv(clean_people)
    if "keep_final" not in cp.columns:
        raise ValueError(f"clean people file lacks keep_final: {cp.columns.tolist()}")
    idc = [c for c in cp.columns if c.lower() in ("person_id", "slug", "id")]
    if not idc:
        raise ValueError(f"clean people file lacks person id column: {cp.columns.tolist()}")
    k = cp["keep_final"].astype(str).str.lower().isin(["1", "true", "yes"])
    keep = set(cp.loc[k, idc[0]].astype(str))
    return np.array([s in keep for s in ids])
