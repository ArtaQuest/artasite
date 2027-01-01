#!/usr/bin/env python3
"""Full-2.014M 5-fold GBDT Suite (LightGBM x2, XGBoost hist, CatBoost with native categoricals).
Memory-safe (< 4.5 GB RSS), trains on FULL wd_train2 (2,014,682 rows), evaluates ONLY on wd_val
for selection, saves 5-fold OOF + all-split predictions to v2_runs/ for stacking & locked eval.
"""
import os, sys, json, math, time, gc
import numpy as np
import lightgbm as lgb
import xgboost as xgb
from catboost import CatBoostClassifier, Pool
from sklearn.metrics import roc_auc_score

D = '/workspace/gender_fb/phasor_gender/'
RUNS = D + 'v2_runs/'
os.makedirs(RUNS, exist_ok=True)
t0 = time.time()

print('=== V2 FULL-2.014M GBDT SUITE ===', flush=True)
d = np.load(D + 'v2_base.npz')
y = d['y'].astype(np.int8)
split_id = d['split_id']
fold = d['fold']
L = d['L']; dist = d['dist']; spd = d['speed']; ut = d['ut']
canon = d['canon']; ang = d['ang']; cal = d['cal']; geo = d['geo']
X_te = d['X_te']; X_cat = d['X_cat']
N = len(y)

# Build compact ~128-feature continuous tabular matrix (float32, ~1.18 GB total!)
T = ((ut - 2451545.0) / 36525.0).astype(np.float32)
eps = np.radians(23.439291 - 0.013004 * T).astype(np.float32)
se = np.sin(eps)[:, None]
dec = np.arcsin(np.clip(np.sin(L) * se, -0.9999, 0.9999)).astype(np.float32)

TWO_PI = 2.0 * math.pi
yr = cal[:, 0].astype(np.float32); mo = cal[:, 1].astype(np.float32)
da = cal[:, 2].astype(np.float32); doy = cal[:, 3].astype(np.float32); dow = cal[:, 4].astype(np.float32)
jd_n = ((ut - 2433282.5) / 36525.0).astype(np.float32)
y_fr = yr + doy / 365.25
ang_doy = TWO_PI * doy / 365.25
ang_day = TWO_PI * da / 31.0

lat_r = np.radians(geo[:, 0]); lon_r = np.radians(geo[:, 1]); hc = geo[:, 2]
# Nodes, Lilith, Moon elongation
mean_node = np.radians((125.04452 - 1934.136261 * T) % 360.0).astype(np.float32)
true_node = (mean_node - np.radians(1.4979) * np.sin(2.0 * (L[:, 0] - mean_node))).astype(np.float32)
lilith = np.radians((83.353243 + 4069.013711 * T) % 360.0).astype(np.float32)
el = L[:, 1] - L[:, 0]
pof = (ang[:, 0] + el) % TWO_PI

cols = [
    # 19 OOF TEs
    X_te,
    # Calendar & numerology (20)
    np.column_stack([
        yr, mo, da, doy, dow, jd_n, y_fr,
        cal[:, 5].astype(np.float32), cal[:, 6].astype(np.float32), cal[:, 7].astype(np.float32), cal[:, 8].astype(np.float32),
        np.cos(ang_doy), np.sin(ang_doy), np.cos(2 * ang_doy), np.sin(2 * ang_doy),
        np.cos(ang_day), np.sin(ang_day),
        ((mo == 1) & (da == 1)).astype(np.float32), (da == 1).astype(np.float32), (da == 15).astype(np.float32),
    ]),
    # Birthplace geometry & frequencies (13)
    np.column_stack([
        geo[:, 0], geo[:, 1], hc,
        np.cos(lat_r) * np.cos(lon_r) * hc, np.cos(lat_r) * np.sin(lon_r) * hc, np.sin(lat_r) * hc,
        np.abs(geo[:, 0]), geo[:, 3], geo[:, 4], geo[:, 5], geo[:, 6], geo[:, 7], geo[:, 8],
    ]),
    # Canonical Track B (4)
    np.column_stack([canon[:, 0], canon[:, 1], np.hypot(canon[:, 0], canon[:, 1]), np.arctan2(canon[:, 1], canon[:, 0])]),
    # 10 bodies: cos, sin, dist, speed, dec (50)
    np.cos(L), np.sin(L), dist, spd, dec,
    # Nodes, Lilith, Chiron, ASC, MC, Vertex, PoF, Moon phase (21)
    np.column_stack([
        np.cos(true_node), np.sin(true_node), np.cos(lilith), np.sin(lilith),
        np.cos(ang[:, 7]), np.sin(ang[:, 7]), ang[:, 8],
        np.cos(ang[:, 0]) * hc, np.sin(ang[:, 0]) * hc,
        np.cos(ang[:, 1]) * hc, np.sin(ang[:, 1]) * hc,
        np.cos(ang[:, 2]) * hc, np.sin(ang[:, 2]) * hc,
        np.cos(pof) * hc, np.sin(pof) * hc,
        np.cos(el), np.sin(el), np.cos(2 * el), np.sin(2 * el),
        0.5 * (1.0 - np.cos(el)),
        np.sin(L[:, 0] - ang[:, 0]) * hc,
    ]),
]
X = np.concatenate(cols, axis=1).astype(np.float32)
del cols, L, dist, spd, ut, canon, ang, cal, geo, X_te, dec, T, eps, se, d
gc.collect()
print(f'Built X shape={X.shape} ({X.nbytes/1e9:.2f} GB) in {time.time()-t0:.1f}s', flush=True)

tr_idx = np.where(split_id == 0)[0]
va_idx = np.where(split_id == 1)[0]
ho_idx = np.where(split_id == 2)[0]
te_idx = np.where(split_id == 3)[0]
fbf_idx = np.where(split_id == 4)[0]
fbl_idx = np.where(split_id == 5)[0]
y_va = y[va_idx].astype(np.int64)
fold_tr = fold[tr_idx]

def best_offset(s, y_t):
    order = np.argsort(s); ss = s[order]; yy = y_t[order]
    P = yy.sum(); Nn = len(yy) - P
    tp_b = np.concatenate([[0], np.cumsum(yy)])
    n_b = np.arange(len(yy) + 1); fp_b = n_b - tp_b
    bacc = 0.5 * ((P - tp_b) / max(P, 1) + 1.0 - (Nn - fp_b) / max(Nn, 1))
    valid = np.ones(len(yy) + 1, bool); valid[1:-1] = ss[1:] != ss[:-1]; bacc[~valid] = -1
    k = int(np.argmax(bacc))
    if k == 0: return float(ss[0] - 1e-9)
    if k == len(yy): return float(ss[-1] + 1e-9)
    return float(0.5 * (ss[k - 1] + ss[k]))

def bacc_at(s, y_t, thr):
    p = s > thr
    return float(0.5 * (p[y_t == 1].mean() + (~p[y_t == 0]).mean()))

def save_run(name, oof, pv, pho, pte, pfbf, pfbl, elapsed):
    oof_auc = float(roc_auc_score(y[tr_idx], oof))
    va_auc = float(roc_auc_score(y_va, pv))
    off = best_offset(oof[:200000], y[tr_idx[:200000]].astype(np.int64))
    b0 = bacc_at(pv, y_va, 0.0); bo = bacc_at(pv, y_va, off)
    np.savez_compressed(RUNS + f'{name}.npz', oof=oof.astype(np.float32), val=pv.astype(np.float32),
                        ho2=pho.astype(np.float32), test=pte.astype(np.float32),
                        fbf=pfbf.astype(np.float32), fbl=pfbl.astype(np.float32))
    info = dict(name=name, oof_auc=oof_auc, val_auc=va_auc, val_bacc0=b0, val_bacc_off=bo, offset=off, elapsed_s=round(elapsed, 1))
    json.dump(info, open(RUNS + f'{name}.json', 'w'), indent=1)
    print(f'>>> [{name}] OOF AUC={oof_auc:.5f} | wd_val AUC={va_auc:.5f} | BAcc(0/off)={b0:.5f}/{bo:.5f} ({elapsed:.1f}s)', flush=True)
    return info

# --- 1. LightGBM G1 (5-fold full 2.014M, num_leaves=127) ---
if not os.path.exists(RUNS + 'G1_lgbm_127.json'):
    t1 = time.time()
    oof = np.zeros(len(tr_idx), np.float32)
    pv = np.zeros(len(va_idx), np.float64); pho = np.zeros(len(ho_idx), np.float64)
    pte = np.zeros(len(te_idx), np.float64); pfbf = np.zeros(len(fbf_idx), np.float64); pfbl = np.zeros(len(fbl_idx), np.float64)
    params = dict(objective='binary', metric='auc', learning_rate=0.05, num_leaves=127,
                  min_child_samples=100, subsample=0.8, subsample_freq=1, colsample_bytree=0.7,
                  reg_alpha=1.0, reg_lambda=5.0, n_jobs=7, verbose=-1, max_bin=255)
    for f in range(5):
        tf = tr_idx[fold_tr != f]; vf = tr_idx[fold_tr == f]
        dtr = lgb.Dataset(X[tf], label=y[tf], free_raw_data=True)
        dva = lgb.Dataset(X[vf], label=y[vf], reference=dtr, free_raw_data=True)
        bst = lgb.train(params, dtr, num_boost_round=1200, valid_sets=[dva],
                        callbacks=[lgb.early_stopping(50, verbose=False)])
        oof[fold_tr == f] = bst.predict(X[vf], raw_score=True)
        pv += bst.predict(X[va_idx], raw_score=True) / 5.0
        pho += bst.predict(X[ho_idx], raw_score=True) / 5.0
        pte += bst.predict(X[te_idx], raw_score=True) / 5.0
        pfbf += bst.predict(X[fbf_idx], raw_score=True) / 5.0
        pfbl += bst.predict(X[fbl_idx], raw_score=True) / 5.0
        print(f'  G1 fold {f} best_iter={bst.best_iteration} oof_f={roc_auc_score(y[vf], oof[fold_tr==f]):.5f}', flush=True)
        del dtr, dva, bst; gc.collect()
    save_run('G1_lgbm_127', oof, pv, pho, pte, pfbf, pfbl, time.time() - t1)

# --- 2. LightGBM G2 (5-fold full 2.014M, deeper/regularized num_leaves=255, extra_trees=True) ---
if not os.path.exists(RUNS + 'G2_lgbm_255_et.json'):
    t1 = time.time()
    oof = np.zeros(len(tr_idx), np.float32)
    pv = np.zeros(len(va_idx), np.float64); pho = np.zeros(len(ho_idx), np.float64)
    pte = np.zeros(len(te_idx), np.float64); pfbf = np.zeros(len(fbf_idx), np.float64); pfbl = np.zeros(len(fbl_idx), np.float64)
    params = dict(objective='binary', metric='auc', learning_rate=0.04, num_leaves=255,
                  min_child_samples=150, subsample=0.8, subsample_freq=1, colsample_bytree=0.6,
                  extra_trees=True, reg_alpha=3.0, reg_lambda=15.0, n_jobs=7, verbose=-1, max_bin=255)
    for f in range(5):
        tf = tr_idx[fold_tr != f]; vf = tr_idx[fold_tr == f]
        dtr = lgb.Dataset(X[tf], label=y[tf], free_raw_data=True)
        dva = lgb.Dataset(X[vf], label=y[vf], reference=dtr, free_raw_data=True)
        bst = lgb.train(params, dtr, num_boost_round=1500, valid_sets=[dva],
                        callbacks=[lgb.early_stopping(60, verbose=False)])
        oof[fold_tr == f] = bst.predict(X[vf], raw_score=True)
        pv += bst.predict(X[va_idx], raw_score=True) / 5.0
        pho += bst.predict(X[ho_idx], raw_score=True) / 5.0
        pte += bst.predict(X[te_idx], raw_score=True) / 5.0
        pfbf += bst.predict(X[fbf_idx], raw_score=True) / 5.0
        pfbl += bst.predict(X[fbl_idx], raw_score=True) / 5.0
        print(f'  G2 fold {f} best_iter={bst.best_iteration} oof_f={roc_auc_score(y[vf], oof[fold_tr==f]):.5f}', flush=True)
        del dtr, dva, bst; gc.collect()
    save_run('G2_lgbm_255_et', oof, pv, pho, pte, pfbf, pfbl, time.time() - t1)

# --- 3. XGBoost G3 (5-fold full 2.014M, hist, max_depth=8) ---
if not os.path.exists(RUNS + 'G3_xgb_d8.json'):
    t1 = time.time()
    oof = np.zeros(len(tr_idx), np.float32)
    pv = np.zeros(len(va_idx), np.float64); pho = np.zeros(len(ho_idx), np.float64)
    pte = np.zeros(len(te_idx), np.float64); pfbf = np.zeros(len(fbf_idx), np.float64); pfbl = np.zeros(len(fbl_idx), np.float64)
    params = dict(objective='binary:logistic', eval_metric='auc', tree_method='hist',
                  learning_rate=0.04, max_depth=8, min_child_weight=100,
                  subsample=0.8, colsample_bytree=0.7, reg_alpha=2.0, reg_lambda=10.0,
                  nthread=7, max_bin=256)
    for f in range(5):
        tf = tr_idx[fold_tr != f]; vf = tr_idx[fold_tr == f]
        dtr = xgb.QuantileDMatrix(X[tf], label=y[tf], max_bin=256)
        dva = xgb.QuantileDMatrix(X[vf], label=y[vf], ref=dtr, max_bin=256)
        bst = xgb.train(params, dtr, num_boost_round=1200, evals=[(dva, 'v')],
                        early_stopping_rounds=50, verbose_eval=False)
        oof[fold_tr == f] = bst.predict(xgb.DMatrix(X[vf]), output_margin=True)
        pv += bst.predict(xgb.DMatrix(X[va_idx]), output_margin=True) / 5.0
        pho += bst.predict(xgb.DMatrix(X[ho_idx]), output_margin=True) / 5.0
        pte += bst.predict(xgb.DMatrix(X[te_idx]), output_margin=True) / 5.0
        pfbf += bst.predict(xgb.DMatrix(X[fbf_idx]), output_margin=True) / 5.0
        pfbl += bst.predict(xgb.DMatrix(X[fbl_idx]), output_margin=True) / 5.0
        print(f'  G3 fold {f} best_iter={bst.best_iteration} oof_f={roc_auc_score(y[vf], oof[fold_tr==f]):.5f}', flush=True)
        del dtr, dva, bst; gc.collect()
    save_run('G3_xgb_d8', oof, pv, pho, pte, pfbf, pfbl, time.time() - t1)

print('GBDT_SUITE_1_3_DONE', flush=True)
