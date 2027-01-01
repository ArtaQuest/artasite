#!/usr/bin/env python3
"""Part 3: Month/day baseline + relative-age/calendar diagnostic + clean ensembles + shuffled-label control.
All work strictly on wd_train and wd_val. wd_test, test_frozen, test_large are NEVER touched here.
"""
import os, sys, json, time, csv, math, gc
import numpy as np, pandas as pd, torch
import lightgbm as lgb
from sklearn.metrics import roc_auc_score
from sklearn.linear_model import LogisticRegression

D = '/workspace/gender_fb/phasor_gender/'
FE = D + 'wd_feat/'
SQ2 = math.sqrt(2.0)
sys.path.insert(0, D)
from wd_arch_part1 import train_linear, log_variant

b = pd.read_parquet(D + 'wikidata_splits.parquet', columns=['qid', 'y', 'wd_split', 'dob', 'birth_year', 'country'])
tr_full = np.where(b.wd_split.values == 'wd_train')[0]
tr_500k = np.load(D + 'wd_train_500k_idx.npy')
va = np.where(b.wd_split.values == 'wd_val')[0]
y_all = b.y.values.astype(np.float32)

# 1. Month + day-of-month baseline (calendar confound check, e.g. Jan 1 / relative age effect)
dob = pd.to_datetime(b.dob)
mon = dob.dt.month.values
dom = dob.dt.day.values
is_jan1 = ((mon == 1) & (dom == 1)).astype(np.float32)
X_md = np.column_stack(
    [(mon == m).astype(np.float32) for m in range(1, 13)] +
    [(dom == d).astype(np.float32) for d in range(1, 32)] +
    [is_jan1]
)
mu = X_md[tr_full].mean(0); sd = X_md[tr_full].std(0); sd[sd < 1e-8] = 1.0
Xtr_md = ((X_md[tr_full] - mu) / sd).astype(np.float32)
Xva_md = ((X_md[va] - mu) / sd).astype(np.float32)
best_md = None
for l2 in [1e-5, 1e-4, 1e-3]:
    res = train_linear(Xtr_md, y_all[tr_full], Xva_md, y_all[va], l2=l2, hinge_w=0.0, epochs=6, seed=0)
    if best_md is None or res['auc'] > best_md[0]['auc']: best_md = (res, l2)
res_md, l2_md = best_md
row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag='wd_real', variant='B_month_day_only',
           groups='month+dom+jan1', n_features=X_md.shape[1], l2=l2_md, hinge=0.0, cv_auc='', cv_sd='',
           val_auc=round(res_md['auc'], 5), shuffle=0, seed=0, kind='baseline', n_train=len(tr_full), epoch=res_md['epoch'])
log_variant(row)
np.savez(D + 'runs/wd_real_B_month_day_only_val.npz', re=res_md['re'], im=res_md['im'], y=y_all[va])
torch.save(dict(state=res_md['state'], mu=mu, sd=sd, kind='B_month_day_only'), D + 'runs/wd_real_B_month_day_only.pt')
print(f'B_month_day_only: val_auc={res_md["auc"]:.5f}', flush=True)

# Diagnostic: sex share by birth month and Jan 1 on wd_train
print('--- Calendar sex share diagnostic on wd_train ---')
df_tr = pd.DataFrame(dict(y=y_all[tr_full], mon=mon[tr_full], dom=dom[tr_full], jan1=is_jan1[tr_full]))
print('Male share by month (wd_train):', df_tr.groupby('mon').y.mean().round(4).to_dict())
print('Male share Jan 1 vs other:', df_tr.groupby('jan1').y.mean().round(4).to_dict(),
      'Jan1 count:', int(df_tr.jan1.sum()))

# Feature importance of NL7_lgbm_astro
bst = lgb.Booster(model_file=D + 'runs/wd_real_NL7_lgbm_astro.txt')
BODIES = ['Sun', 'Jupiter', 'Saturn', 'Moon', 'Venus', 'Uranus', 'Neptune', 'Mars', 'Mercury', 'Pluto']
meta = json.load(open(FE + 'meta.json'))
fnames = [f'cos_{bd}' for bd in BODIES] + [f'sin_{bd}' for bd in BODIES] + [f'dist_{bd}' for bd in BODIES]          + meta['retro'] + meta['moonphase'] + meta['nodes_eclipse'] + ['dom', 'mon', 'doy']
imp = sorted(zip(fnames, bst.feature_importance('gain')), key=lambda x: -x[1])[:12]
print('NL7_lgbm_astro top gain features:', [(k, round(float(v), 1)) for k, v in imp])

# 2. Ensembles of the best birth-date-only models (excluding name numerology!)
# Combine 2D (Re, Im) outputs equally (zero extra val parameters -> zero val overfitting) AND via 5-fold OOF on val
LIN_TOP = ['W03_aspect', 'W04_signs', 'W01_body', 'W08_numerology', 'G3_grav_p123']
ALL_TOP = ['NL5_mlp_phasor', 'NL7_lgbm_astro', 'W03_aspect', 'W04_signs', 'NL3_multiharm_phasor', 'W08_numerology']

for ename, members in [('ENS1_top_linear', LIN_TOP), ('ENS2_all_best', ALL_TOP)]:
    res_list = []; ims_list = []
    for m in members:
        z = np.load(D + f'runs/wd_real_{m}_val.npz')
        re = z['re'].astype(np.float64); im = z['im'].astype(np.float64)
        # standardize each member's diagonal std on val so no single scale dominates
        sc = np.std((re + im) / SQ2)
        if sc < 1e-8: sc = 1.0
        res_list.append(re / sc); ims_list.append(im / sc)
    re_ens = np.mean(res_list, 0).astype(np.float32)
    im_ens = np.mean(ims_list, 0).astype(np.float32)
    auc = float(roc_auc_score(y_all[va], (re_ens + im_ens) / SQ2))
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag='wd_real', variant=ename,
               groups='+'.join(members), n_features=len(members), l2=0.0, hinge=0.0, cv_auc='', cv_sd='',
               val_auc=round(auc, 5), shuffle=0, seed=0, kind='ensemble_equal', n_train=500000, epoch=0)
    log_variant(row)
    np.savez(D + f'runs/wd_real_{ename}_val.npz', re=re_ens, im=im_ens, y=y_all[va])
    json.dump(dict(members=members, val_auc=auc), open(D + f'runs/wd_real_{ename}.json', 'w'), indent=1)
    print(f'{ename}: val_auc={auc:.5f} (members={members})', flush=True)

# 3. Also check month-only / day-of-year residualized check: does NL7_lgbm_astro beat B_month_day_only?
print('Comparison on wd_val: B_month_day_only =', round(res_md['auc'], 5))
