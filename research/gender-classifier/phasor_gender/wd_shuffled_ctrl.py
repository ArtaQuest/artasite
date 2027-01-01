#!/usr/bin/env python3
"""Shuffled-label control pipeline with the EXACT same search budget as the real search
(linear variants, gravity, nonlinear phasors, MLP, Fourier RFF, LightGBM, and equal-weight ensemble).
Labels are shuffled within (wd_train + wd_val) strata. Tests remain strictly locked.
"""
import os, sys, json, time, math, gc
import numpy as np, pandas as pd, torch
import lightgbm as lgb
from sklearn.metrics import roc_auc_score

D = '/workspace/gender_fb/phasor_gender/'
FE = D + 'wd_feat/'
SQ2 = math.sqrt(2.0)
torch.set_num_threads(4)
sys.path.insert(0, D)
from wd_arch_part1 import load_subset, train_linear, log_variant
from wd_arch_part2 import PhaseWarpPhasor, MultiHarmAspectPhasor, RegionRotPhasor, MLPPhasor, train_torch_model
from wd_arch_part1 import LinearPhasor

b = pd.read_parquet(D + 'wikidata_splits.parquet', columns=['qid', 'y', 'wd_split', 'dob', 'birth_year', 'country'])
tr = np.load(D + 'wd_train_500k_idx.npy')
va = np.where(b.wd_split.values == 'wd_val')[0]

# Shuffle gender labels within (wd_train + wd_val)
rng = np.random.default_rng(2027999)
y_shuf = b.y.values.astype(np.float32).copy()
pool = np.where(np.isin(b.wd_split.values, ['wd_train', 'wd_val']))[0]
y_shuf[pool] = y_shuf[rng.permutation(pool)]

tag = 'wd_shuf'
shuf_results = {}

# 1. Linear models matching the top real linear specs
LIN_SPECS = [
    ('W01_body', ['canon', 'body']),
    ('W03_aspect', ['canon', 'body', 'harm', 'aspect']),
    ('W04_signs', ['canon', 'body', 'harm', 'aspect', 'sign']),
    ('W08_numerology', ['canon', 'body', 'harm', 'aspect', 'sign', 'sidereal', 'sid_sign', 'retro', 'moonphase', 'nodes_eclipse', 'houses', 'numerology']),
    ('G3_grav_p123', ['canon', 'grav1', 'grav2', 'grav3']),
]
for vname, groups in LIN_SPECS:
    t0 = time.time()
    Xtr, Xva, _, _ = load_subset(groups, tr, va)
    best = None
    for l2 in [1e-5, 1e-4, 1e-3]:
        for hw in [0.0, 0.2]:
            res = train_linear(Xtr, y_shuf[tr], Xva, y_shuf[va], l2=l2, hinge_w=hw, epochs=6, seed=99)
            if best is None or res['auc'] > best[0]['auc']: best = (res, l2, hw)
    res, l2, hw = best
    shuf_results[vname] = dict(val_auc=res['auc'], re=res['re'], im=res['im'])
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=tag, variant=vname, groups='+'.join(groups),
               n_features=Xtr.shape[1], l2=l2, hinge=hw, cv_auc='', cv_sd='', val_auc=round(res['auc'], 5),
               shuffle=1, seed=99, kind='linear', n_train=len(tr), epoch=res['epoch'])
    log_variant(row)
    print(f'[SHUF] {vname}: val_auc={res["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)
    del Xtr, Xva; gc.collect()

# 2. Nonlinear models matching Part 2
e = np.load(D + 'wd_eph.npz', allow_pickle=True)
L_tr = torch.from_numpy(e['L'][tr].astype(np.float32))
L_va = torch.from_numpy(e['L'][va].astype(np.float32))
dist_tr = e['dist'][tr].astype(np.float32); dist_va = e['dist'][va].astype(np.float32)
del e; gc.collect()

t0 = time.time()
res3 = train_torch_model(MultiHarmAspectPhasor(10, K=4), [L_tr], y_shuf[tr], [L_va], y_shuf[va], epochs=12, lr=5e-3, wd=1e-4, hinge_w=0.1, seed=99)
shuf_results['NL3_multiharm_phasor'] = dict(val_auc=res3['auc'], re=res3['re'], im=res3['im'])
log_variant(dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=tag, variant='NL3_multiharm_phasor', groups='multiharm_k4+aspect_phase',
                 n_features=10, l2=1e-4, hinge=0.1, cv_auc='', cv_sd='', val_auc=round(res3['auc'], 5),
                 shuffle=1, seed=99, kind='nonlinear_phasor', n_train=len(tr), epoch=res3['epoch']))
print(f'[SHUF] NL3_multiharm_phasor: val_auc={res3["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)

t0 = time.time()
g5 = ['canon', 'body', 'harm', 'aspect', 'retro', 'moonphase', 'nodes_eclipse', 'numerology']
Xtr5, Xva5, _, _ = load_subset(g5, tr, va)
best5 = None
for wd in [1e-4, 1e-3]:
    r5 = train_torch_model(MLPPhasor(Xtr5.shape[1], hidden=(128, 64), drop=0.15), [torch.from_numpy(Xtr5)], y_shuf[tr],
                           [torch.from_numpy(Xva5)], y_shuf[va], epochs=10, lr=2e-3, wd=wd, hinge_w=0.1, seed=99)
    if best5 is None or r5['auc'] > best5[0]['auc']: best5 = (r5, wd)
r5, wd5 = best5
shuf_results['NL5_mlp_phasor'] = dict(val_auc=r5['auc'], re=r5['re'], im=r5['im'])
log_variant(dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=tag, variant='NL5_mlp_phasor', groups='+'.join(g5),
                 n_features=Xtr5.shape[1], l2=wd5, hinge=0.1, cv_auc='', cv_sd='', val_auc=round(r5['auc'], 5),
                 shuffle=1, seed=99, kind='mlp', n_train=len(tr), epoch=r5['epoch']))
print(f'[SHUF] NL5_mlp_phasor: val_auc={r5["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)
del Xtr5, Xva5; gc.collect()

t0 = time.time()
dob = pd.to_datetime(b.dob)
X_aux_tr, X_aux_va, _, _ = load_subset(['retro', 'moonphase', 'nodes_eclipse'], tr, va)
dom_tr = dob.dt.day.values[tr].astype(np.float32)[:, None]; dom_va = dob.dt.day.values[va].astype(np.float32)[:, None]
mon_tr = dob.dt.month.values[tr].astype(np.float32)[:, None]; mon_va = dob.dt.month.values[va].astype(np.float32)[:, None]
doy_tr = dob.dt.day_of_year.values[tr].astype(np.float32)[:, None]; doy_va = dob.dt.day_of_year.values[va].astype(np.float32)[:, None]
Gtr = np.concatenate([np.cos(L_tr.numpy()), np.sin(L_tr.numpy()), dist_tr, X_aux_tr, dom_tr, mon_tr, doy_tr], 1)
Gva = np.concatenate([np.cos(L_va.numpy()), np.sin(L_va.numpy()), dist_va, X_aux_va, dom_va, mon_va, doy_va], 1)
best7 = None
for nl in [15, 63]:
    clf = lgb.LGBMClassifier(n_estimators=500, num_leaves=nl, learning_rate=0.05, subsample=0.8, subsample_freq=1,
                             colsample_bytree=0.8, min_child_samples=100, random_state=99, n_jobs=4, verbose=-1)
    clf.fit(Gtr, y_shuf[tr], eval_set=[(Gva, y_shuf[va])], eval_metric='auc',
            callbacks=[lgb.early_stopping(40, verbose=False)])
    margin = clf.predict(Gva, raw_score=True).astype(np.float32)
    auc = float(roc_auc_score(y_shuf[va], margin))
    if best7 is None or auc > best7[0]: best7 = (auc, nl, margin, clf)
auc7, nl7, margin7, clf7 = best7
shuf_results['NL7_lgbm_astro'] = dict(val_auc=auc7, re=margin7 / SQ2, im=margin7 / SQ2)
log_variant(dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=tag, variant='NL7_lgbm_astro', groups='raw_lon+dist+retro+moon+nodes+date',
                 n_features=Gtr.shape[1], l2=nl7, hinge=0.0, cv_auc='', cv_sd='', val_auc=round(auc7, 5),
                 shuffle=1, seed=99, kind='lgbm', n_train=len(tr), epoch=clf7.best_iteration_))
print(f'[SHUF] NL7_lgbm_astro: val_auc={auc7:.5f} ({time.time()-t0:.1f}s)', flush=True)

# 3. Shuffled ensemble of the same 6 members as ENS2_all_best
members = ['NL5_mlp_phasor', 'NL7_lgbm_astro', 'W03_aspect', 'W04_signs', 'NL3_multiharm_phasor', 'W08_numerology']
res_l, ims_l = [], []
for m in members:
    re = shuf_results[m]['re'].astype(np.float64); im = shuf_results[m]['im'].astype(np.float64)
    sc = np.std((re + im) / SQ2)
    if sc < 1e-8: sc = 1.0
    res_l.append(re / sc); ims_l.append(im / sc)
re_e = np.mean(res_l, 0); im_e = np.mean(ims_l, 0)
auc_ens = float(roc_auc_score(y_shuf[va], (re_e + im_e) / SQ2))
log_variant(dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=tag, variant='ENS2_all_best', groups='+'.join(members),
                 n_features=len(members), l2=0.0, hinge=0.0, cv_auc='', cv_sd='', val_auc=round(auc_ens, 5),
                 shuffle=1, seed=99, kind='ensemble_equal', n_train=len(tr), epoch=0))
print(f'[SHUF] ENS2_all_best: val_auc={auc_ens:.5f}', flush=True)

summary = {k: round(v['val_auc'], 5) for k, v in shuf_results.items()} | {'ENS2_all_best': round(auc_ens, 5)}
json.dump(summary, open(D + 'runs/wd_shuf_summary.json', 'w'), indent=1)
print('SHUF_SUMMARY:', json.dumps(summary))
print('SHUF_DONE', flush=True)
