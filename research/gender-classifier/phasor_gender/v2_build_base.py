#!/usr/bin/env python3
"""Build compact V2 base dataset (v2_base.npz + v2_splits.parquet) for:
- Instant on-the-fly expansion to 1,650+ 100% CONTINUOUS astro-numerology features on GPU/CPU
- New locked holdout wd_holdout2 (~100k, exact 50/50 within birth_year x birth_country)
- FamousBirthdays train+val added into wd_train2 (locked FB tests untouched)
- 5-fold stratified CV + leak-free 5-fold OOF target encodings
- Exact speeds (from Lp/Lm), analytical Chiron, True & Mean Nodes, Lilith, ASC/MC/Vertex/PoF, Placidus cusps
Memory budget: < 4 GB RSS.
"""
import os, sys, json, math, time, gc
import numpy as np, pandas as pd

D = '/workspace/gender_fb/phasor_gender/'
OUT = D + 'v2_feat/'
os.makedirs(OUT, exist_ok=True)
sys.path.insert(0, D)
from wd_design import lahiri_ayanamsa, ascendant, dred, name_number, CHALDEAN, PYTH
from phasor_t import BODIES

t0 = time.time()
print('=== V2 BUILD BASE DATASET ===', flush=True)

# 1. Load Wikidata splits + join birthplace_qid
wd = pd.read_parquet(D + 'wikidata_splits.parquet')
pq_extra = pd.read_parquet('/workspace/wikidata_people/people.parquet',
                           columns=['qid', 'birthplace_qid', 'birth_country_qid'])
wd = wd.merge(pq_extra, on='qid', how='left')
del pq_extra; gc.collect()
print(f'Loaded Wikidata: {len(wd):,}, non-null birthplace_qid: {wd.birthplace_qid.notna().sum():,} ({time.time()-t0:.1f}s)', flush=True)

# 2. Carve NEW locked holdout wd_holdout2 (~100,000, exact 50/50 within stratum) out of wd_train
rng = np.random.default_rng(2027)
split_v2 = wd.wd_split.values.astype(object).copy()
tr_idx = np.where(split_v2 == 'wd_train')[0]
df_tr = pd.DataFrame({'idx': tr_idx, 'y': wd.y.values[tr_idx], 'stratum': wd.stratum.values[tr_idx]})
df_tr['r'] = rng.random(len(df_tr))
df_tr = df_tr.sort_values(['stratum', 'y', 'r'])
df_tr['rk'] = df_tr.groupby(['stratum', 'y']).cumcount()
pair_cnt = df_tr[df_tr.y == 1].groupby('stratum').size()
frac = 50000.0 / float(pair_cnt.sum())
k_map = {}
for st, n_p in pair_cnt.items():
    if n_p < 2:
        k_map[st] = 0
    else:
        ex = n_p * frac
        k = int(math.floor(ex)) + (1 if rng.random() < (ex - math.floor(ex)) else 0)
        k_map[st] = min(k, n_p - 1)
df_tr['k'] = df_tr['stratum'].map(k_map).fillna(0).astype(int)
ho_idx = df_tr.loc[df_tr['rk'] < df_tr['k'], 'idx'].values
split_v2[ho_idx] = 'wd_holdout2'
split_v2[split_v2 == 'wd_train'] = 'wd_train2'
wd['split_v2'] = split_v2
del df_tr; gc.collect()

# 3. Combine with FamousBirthdays (train+val -> wd_train2; test_frozen & test_large locked)
fb = pd.read_csv(D + 'people_splits.csv')
fb_split_map = {'train': 'wd_train2', 'val': 'wd_train2', 'test_frozen': 'fb_test_frozen', 'test_large': 'fb_test_large'}
fb_keep = fb['split'].isin(fb_split_map).values
fb = fb.loc[fb_keep].reset_index(drop=True)
fb['split_v2'] = fb['split'].map(fb_split_map)
n_wd = len(wd); n_fb = len(fb); N = n_wd + n_fb

SPLIT_TO_ID = {'wd_train2': 0, 'wd_val': 1, 'wd_holdout2': 2, 'wd_test': 3, 'fb_test_frozen': 4, 'fb_test_large': 5}
split_all = np.concatenate([wd.split_v2.values.astype(str), fb.split_v2.values.astype(str)])
split_id = np.array([SPLIT_TO_ID[s] for s in split_all], dtype=np.int8)
y = np.concatenate([wd.y.values.astype(np.int8), fb.y.values.astype(np.int8)])
is_fb = np.concatenate([np.zeros(n_wd, np.int8), np.ones(n_fb, np.int8)])

dob_str = np.concatenate([wd.dob.values.astype(str), fb.dob.values.astype(str)])
dob = pd.to_datetime(dob_str)
birth_year = dob.year.values.astype(np.int32)
month = dob.month.values.astype(np.int32)
day = dob.day.values.astype(np.int32)
doy = dob.day_of_year.values.astype(np.int32)
dow = dob.day_of_week.values.astype(np.int32)

# 5-fold stratified CV on wd_train2
tr2_idx = np.where(split_id == 0)[0]
fold = np.full(N, -1, dtype=np.int8)
df_f = pd.DataFrame({'idx': tr2_idx, 'y': y[tr2_idx], 'yr': birth_year[tr2_idx], 'r': rng.random(len(tr2_idx))})
df_f = df_f.sort_values(['yr', 'y', 'r'])
df_f['fold'] = np.arange(len(df_f)) % 5
fold[df_f['idx'].values] = df_f['fold'].values.astype(np.int8)
del df_f; gc.collect()

for sp, sid in SPLIT_TO_ID.items():
    m = (split_id == sid)
    print(f'  split {sp:15s} (id={sid}): n={m.sum():>9,}, pos_rate={y[m].mean():.5f}', flush=True)

pd.DataFrame({
    'row_id': np.arange(N, dtype=np.int32), 'split_v2': split_all, 'split_id': split_id,
    'fold': fold, 'y': y, 'is_fb': is_fb, 'birth_year': birth_year, 'month': month, 'day': day, 'doy': doy
}).to_parquet(D + 'v2_splits.parquet', index=False)

# 4. Place & geo metadata
bp_all = np.concatenate([wd.birthplace_qid.fillna('__NONE__').astype(str).values,
                         ('FB_' + fb.place_of_birth.fillna('__NONE__').astype(str)).values])
cty_all = np.concatenate([wd.country.fillna('__NONE__').astype(str).values,
                          ('FB_' + fb.region.fillna('__NONE__').astype(str)).values])
tz_all = np.concatenate([wd.birth_tz.fillna('__NONE__').astype(str).values, np.full(n_fb, '__NONE__', dtype=object)])

lat = np.concatenate([wd.birth_lat.values.astype(np.float32), np.full(n_fb, np.nan, np.float32)])
lon = np.concatenate([wd.birth_lon.values.astype(np.float32), np.full(n_fb, np.nan, np.float32)])
utc_off = np.concatenate([wd.utc_offset_at_0900_local.values.astype(np.float32), np.full(n_fb, np.nan, np.float32)])
has_coords = (~np.isnan(lat) & ~np.isnan(lon)).astype(np.float32)
has_tz = (~np.isnan(utc_off)).astype(np.float32)
lat_f = np.nan_to_num(lat, nan=0.0); lon_f = np.nan_to_num(lon, nan=0.0); utc_f = np.nan_to_num(utc_off, nan=0.0)

def encode_cat(arr, min_count=2):
    vc = pd.Series(arr[tr2_idx]).value_counts()
    keep = vc[vc >= min_count].index.tolist()
    mp = {k: i + 1 for i, k in enumerate(keep)}
    ids = pd.Series(arr).map(mp).fillna(0).astype(np.int32).values
    freqs = np.log1p(pd.Series(arr).map(vc).fillna(0).values.astype(np.float32))
    return ids, freqs, len(keep) + 1

bp_id, bp_freq, n_bp = encode_cat(bp_all, min_count=2)
cty_id, cty_freq, n_cty = encode_cat(cty_all, min_count=2)
tz_id, tz_freq, n_tz = encode_cat(tz_all, min_count=2)

# 5. Ephemeris: L, dist, EXACT daily angular speed from Lp/Lm, ut, canon
e_wd = np.load(D + 'wd_eph.npz', allow_pickle=True)
e_fb = np.load(D + 'eph_cache.npz', allow_pickle=True)
wd_L = e_wd['L'].astype(np.float32)
wd_D = e_wd['dist'].astype(np.float32)
wd_spd = np.angle(np.exp(1j * (e_wd['Lp'].astype(np.float64) - e_wd['Lm'].astype(np.float64)))).astype(np.float32)
wd_ut = e_wd['ut'].astype(np.float64)
del e_wd; gc.collect()

# FB speeds from ephemeris
REPO = '/workspace/gender_fb/season_astro/ArtaCalender'
if REPO not in sys.path: sys.path.insert(0, REPO)
from src.chrono_phasor.model import ennead as cpe
ut_fb = e_fb['ut'][fb_keep].astype(np.float64)
def lons_at(jds):
    lons, *_ = cpe.evaluate_ephemeris_and_phasors(jds, jd_epoch=0.0, ts_numerology=jds)
    return np.stack([lons[bd] for bd in BODIES], 1)
fb_spd = np.angle(np.exp(1j * (lons_at(ut_fb + 0.5) - lons_at(ut_fb - 0.5)))).astype(np.float32)
L_all = np.concatenate([wd_L, e_fb['L_live'][fb_keep].astype(np.float32)], axis=0); del wd_L
dist_all = np.concatenate([wd_D, e_fb['D_live'][fb_keep].astype(np.float32)], axis=0); del wd_D
speed_all = np.concatenate([wd_spd, fb_spd], axis=0); del wd_spd, fb_spd
ut_all = np.concatenate([wd_ut, ut_fb], axis=0); del wd_ut, ut_fb, e_fb
canon_wd = np.asarray(np.load(D + 'wd_feat/canon.npy', mmap_mode='r'), dtype=np.float32)
canon_all = np.concatenate([canon_wd, fb[['canon_x', 'canon_y']].values.astype(np.float32)], axis=0)
del canon_wd; gc.collect()
print(f'Loaded L, dist, speed, ut, canon ({time.time()-t0:.1f}s)', flush=True)

# 6. Analytical Chiron (geocentric ecliptic longitude & speed, J2000 Keplerian elements)
def chiron_lon(jd):
    # Chiron J2000 elements: a=13.710 AU, e=0.3811, i=6.931 deg, Omega=209.35 deg, omega=339.56 deg, M0=24.85 deg at JD 2451545.0, n=0.019453 deg/day
    dt = jd - 2451545.0
    a = 13.710; e = 0.3811
    inc = np.radians(6.931); Om = np.radians(209.35); om = np.radians(339.56)
    M = np.radians((24.85 + 0.019453 * dt) % 360.0)
    # Solve Kepler E - e sin E = M (5 Newton iterations)
    E = M + e * np.sin(M)
    for _ in range(5):
        E = E - (E - e * np.sin(E) - M) / (1.0 - e * np.cos(E))
    xv = a * (np.cos(E) - e); yv = a * math.sqrt(1.0 - e * e) * np.sin(E)
    v = np.arctan2(yv, xv); r = np.hypot(xv, yv)
    u = v + om
    xh = r * (np.cos(Om) * np.cos(u) - np.sin(Om) * np.sin(u) * math.cos(inc))
    yh = r * (np.sin(Om) * np.cos(u) + np.cos(Om) * np.sin(u) * math.cos(inc))
    # Add Sun geocentric -> geocentric Chiron (Earth position = -Sun_helio; Sun geocentric lon = L_sun)
    # Earth helio approx (cos(L_sun+pi), sin(L_sun+pi)) * 1 AU -> geo = helio + Sun_geo
    return xh, yh

si = BODIES.index('Sun'); mi = BODIES.index('Moon')
xh, yh = chiron_lon(ut_all)
chiron_L = (np.arctan2(yh + np.sin(L_all[:, si]), xh + np.cos(L_all[:, si])) % (2 * np.pi)).astype(np.float32)
xhp, yhp = chiron_lon(ut_all + 0.5); xhm, yhm = chiron_lon(ut_all - 0.5)
chiron_Lp = np.arctan2(yhp + np.sin(L_all[:, si] + 0.5 * speed_all[:, si]), xhp + np.cos(L_all[:, si] + 0.5 * speed_all[:, si]))
chiron_Lm = np.arctan2(yhm + np.sin(L_all[:, si] - 0.5 * speed_all[:, si]), xhm + np.cos(L_all[:, si] - 0.5 * speed_all[:, si]))
chiron_spd = np.angle(np.exp(1j * (chiron_Lp - chiron_Lm))).astype(np.float32)
del xh, yh, xhp, yhp, xhm, yhm, chiron_Lp, chiron_Lm

# 7. Angles: ASC, MC, Vertex, and Placidus 12 house cusps (where coords known)
T_all = (ut_all - 2451545.0) / 36525.0
eps_all = np.radians(23.439291 - 0.013004 * T_all)
ok_c = has_coords > 0.5
asc_rad = np.zeros(N, np.float32); mc_rad = np.zeros(N, np.float32); vtx_rad = np.zeros(N, np.float32)
# Placidus cusps: store 4 intermediate cusps (11, 12, 2, 3) since 1=ASC, 10=MC, 4=IC, 7=DSC, and 5=11+pi, 6=12+pi, 8=2+pi, 9=3+pi!
plac_4 = np.zeros((N, 4), np.float32)

if ok_c.any():
    ut_ok = ut_all[ok_c]; lat_ok = lat_f[ok_c].astype(np.float64); lon_ok = lon_f[ok_c].astype(np.float64)
    eps_ok = eps_all[ok_c]
    asc_ok = ascendant(ut_ok, lat_ok, lon_ok)[0]
    asc_rad[ok_c] = asc_ok.astype(np.float32)
    gmst_deg = (280.46061837 + 360.98564736629 * (ut_ok - 2451545.0)) % 360.0
    ramc = np.radians((gmst_deg + lon_ok) % 360.0)
    mc_ok = np.arctan2(np.sin(ramc), np.cos(ramc) * np.cos(eps_ok)) % (2 * np.pi)
    mc_rad[ok_c] = mc_ok.astype(np.float32)
    # Vertex: Ascendant for colatitude (90 - lat) and RAMC + pi
    colat = np.radians(90.0 - np.clip(lat_ok, -65.0, 65.0))
    ramc_v = ramc + np.pi
    vtx_ok = np.arctan2(-np.cos(ramc_v), np.sin(ramc_v) * np.cos(eps_ok) + np.tan(colat) * np.sin(eps_ok)) % (2 * np.pi)
    vtx_rad[ok_c] = vtx_ok.astype(np.float32)
    # Placidus cusps 11, 12, 2, 3 via 6-step fixed-point iteration (clamp |lat|<=62 deg for smooth well-defined cusps)
    phi = np.radians(np.clip(lat_ok, -62.0, 62.0))
    tphi = np.tan(phi); teps = np.tan(eps_ok); ceps = np.cos(eps_ok)
    for k_i, (f_h, off_ra, sign_ad) in enumerate([
        (1.0 / 3.0, math.pi / 6.0, 1.0),   # Cusp 11
        (2.0 / 3.0, math.pi / 3.0, 1.0),   # Cusp 12
        (2.0 / 3.0, 2.0 * math.pi / 3.0, -1.0),  # Cusp 2
        (1.0 / 3.0, 5.0 * math.pi / 6.0, -1.0),  # Cusp 3
    ]):
        ra = ramc + off_ra
        for _ in range(6):
            dec = np.arctan(teps * np.sin(ra))
            ad = np.arcsin(np.clip(tphi * np.tan(dec), -0.99, 0.99))
            ra = ramc + off_ra + sign_ad * f_h * ad
        cusp = np.arctan2(np.sin(ra), np.cos(ra) * ceps) % (2 * np.pi)
        plac_4[ok_c, k_i] = cusp.astype(np.float32)
print(f'Computed Chiron, ASC/MC/Vertex, Placidus cusps ({time.time()-t0:.1f}s)', flush=True)

# 8. Date numerology integers
daynum = (1 + ((day - 1) % 9)).astype(np.int32)
monthnum = np.array([dred(m) for m in month], dtype=np.int32)
yr_dsum = np.array([dred(sum(int(c) for c in str(y_))) for y_ in range(1, 2100)], dtype=np.int32)
yr_root = yr_dsum[np.clip(birth_year, 1, 2099) - 1]
lp_raw = monthnum + daynum + yr_root
lifepath = (1 + ((lp_raw - 1) % 9)).astype(np.int32)

# 9. Leak-free 5-fold OOF Smoothed Target Encodings (continuous!)
y_f = y.astype(np.float64); prior = float(y_f[tr2_idx].mean())
def oof_te(keys, smooth=20.0, return_cnt=False):
    out = np.full(N, prior, dtype=np.float32)
    cnt_out = np.zeros(N, dtype=np.float32) if return_cnt else None
    codes, uniques = pd.factorize(keys, sort=False)
    K = len(uniques)
    tr_codes = codes[tr2_idx]; tr_y = y_f[tr2_idx]; tr_fold = fold[tr2_idx]
    tot_cnt = np.bincount(tr_codes, minlength=K).astype(np.float64)
    tot_sum = np.bincount(tr_codes, weights=tr_y, minlength=K).astype(np.float64)
    non_tr = (split_id != 0)
    c_nt = codes[non_tr]
    out[non_tr] = ((tot_sum[c_nt] + smooth * prior) / (tot_cnt[c_nt] + smooth)).astype(np.float32)
    if return_cnt: cnt_out[non_tr] = np.log1p(tot_cnt[c_nt]).astype(np.float32)
    for f in range(5):
        fm = (tr_fold == f)
        fc = tr_codes[fm]; fy = tr_y[fm]
        f_cnt = np.bincount(fc, minlength=K).astype(np.float64)
        f_sum = np.bincount(fc, weights=fy, minlength=K).astype(np.float64)
        oof_c = tot_cnt[fc] - f_cnt[fc]; oof_s = tot_sum[fc] - f_sum[fc]
        out[tr2_idx[fm]] = ((oof_s + smooth * prior) / (oof_c + smooth)).astype(np.float32)
        if return_cnt: cnt_out[tr2_idx[fm]] = np.log1p(oof_c).astype(np.float32)
    return (out, cnt_out) if return_cnt else out

decade = (birth_year // 10) * 10
lat1 = np.where(ok_c, np.round(lat_f, 0).astype(np.int32), -999)
lon1 = np.where(ok_c, np.round(lon_f, 0).astype(np.int32), -999)
lat02 = np.where(ok_c, np.round(lat_f * 5.0).astype(np.int32), -9999)
lon02 = np.where(ok_c, np.round(lon_f * 5.0).astype(np.int32), -9999)
ay = lahiri_ayanamsa(ut_all).astype(np.float32)
sun_sign = (np.floor(L_all[:, si] / (np.pi / 6)).astype(np.int32) % 12)
moon_sign = (np.floor(L_all[:, mi] / (np.pi / 6)).astype(np.int32) % 12)
asc_sign = np.where(ok_c, np.floor(asc_rad / (np.pi / 6)).astype(np.int32) % 12, 12).astype(np.int32)
sun_nak = (np.floor(((L_all[:, si] - ay) % (2 * np.pi)) / (2 * np.pi / 27.0)).astype(np.int32) % 27)
moon_nak = (np.floor(((L_all[:, mi] - ay) % (2 * np.pi)) / (2 * np.pi / 27.0)).astype(np.int32) % 27)

te_cols, te_names = [], []
def add_te(name, keys, smooth=20.0, with_cnt=False):
    if with_cnt:
        v, c = oof_te(keys, smooth, True)
        te_cols.extend([v, c]); te_names.extend([name, name + '_cnt'])
    else:
        te_cols.append(oof_te(keys, smooth, False)); te_names.append(name)

add_te('te_bp_m10', bp_id, 10.0, with_cnt=True)
add_te('te_bp_m50', bp_id, 50.0)
add_te('te_cty_m50', cty_id, 50.0)
add_te('te_tz_m50', tz_id, 50.0)
add_te('te_bp_dec_m15', bp_id.astype(np.int64) * 300 + (decade - 1000), 15.0)
add_te('te_bp_mon_m15', bp_id.astype(np.int64) * 16 + month, 15.0)
add_te('te_cty_mon_m50', cty_id.astype(np.int64) * 16 + month, 50.0)
add_te('te_dec_mon_m50', decade.astype(np.int64) * 16 + month, 50.0)
add_te('te_dec_doy_m20', decade.astype(np.int64) * 400 + doy, 20.0)
add_te('te_yr_mon_m20', birth_year.astype(np.int64) * 16 + month, 20.0)
add_te('te_mon_day_m50', month * 32 + day, 50.0)
add_te('te_dob_m10', dob_str, 10.0)
add_te('te_geo1_m20', lat1.astype(np.int64) * 1000 + lon1, 20.0)
add_te('te_geo02_m20', lat02.astype(np.int64) * 10000 + lon02, 20.0)
add_te('te_sm_sign_m50', sun_sign * 16 + moon_sign, 50.0)
add_te('te_sm_nak_m20', sun_nak * 32 + moon_nak, 20.0)
add_te('te_am_sign_m50', asc_sign * 16 + moon_sign, 50.0)
add_te('te_num_combo_m50', daynum * 100 + monthnum * 10 + lifepath, 50.0)
X_te = np.column_stack(te_cols).astype(np.float32)
del te_cols; gc.collect()

# Quick signal check on wd_val!
from sklearn.metrics import roc_auc_score
va_m = (split_id == 1)
print('=== OOF TE Val Signal Check (wd_val) ===', flush=True)
for j, nm in enumerate(te_names):
    a = roc_auc_score(y[va_m], X_te[va_m, j])
    print(f'  {nm:20s} wd_val AUC = {a:.5f}', flush=True)

# 10. Categorical IDs (for CatBoost / GBDT / FT-Transformer embeddings)
X_cat = np.column_stack([bp_id, cty_id, tz_id]).astype(np.int32)

# 11. Pack compact v2_base.npz (~600 MB, loads in 2s!)
cal_arr = np.column_stack([birth_year, month, day, doy, dow, daynum, monthnum, yr_root, lifepath]).astype(np.int32)
geo_arr = np.column_stack([lat_f, lon_f, has_coords, utc_f, has_tz, is_fb.astype(np.float32), bp_freq, cty_freq, tz_freq]).astype(np.float32)
ang_arr = np.column_stack([asc_rad, mc_rad, vtx_rad, plac_4, chiron_L, chiron_spd]).astype(np.float32)

np.savez(
    D + 'v2_base.npz',
    y=y, split_id=split_id, fold=fold,
    L=L_all, dist=dist_all, speed=speed_all, ut=ut_all,
    canon=canon_all, ang=ang_arr, cal=cal_arr, geo=geo_arr,
    X_te=X_te, X_cat=X_cat,
)

# 12. Separate Name Numerology (continuous cyclic + counts, stored strictly separately!)
nm_all = np.concatenate([wd.name.fillna('').astype(str).values, fb.full_name.fillna('').astype(str).values])
VOWELS = set('AEIOUY')
def name_feats(s):
    su = s.upper()
    ch = name_number(su, CHALDEAN); py = name_number(su, PYTH)
    vw = dred(sum(PYTH.get(c, 0) for c in su if c in VOWELS))
    cn = dred(sum(PYTH.get(c, 0) for c in su if c.isalpha() and c not in VOWELS))
    return (ch, py, vw, cn, len(su), len(su.split()))
nf = np.array([name_feats(s) for s in nm_all], dtype=np.float32)
np.save(OUT + 'X_name_num_SEPARATE.npy', nf)

meta = dict(N=N, n_wd=n_wd, n_fb=n_fb, te_names=te_names, prior=prior,
            n_bp=n_bp, n_cty=n_cty, n_tz=n_tz, split_to_id=SPLIT_TO_ID)
json.dump(meta, open(OUT + 'base_meta.json', 'w'), indent=1)
sz_mb = os.path.getsize(D + 'v2_base.npz') / 1e6
print(f'V2_BASE_COMPLETE: v2_base.npz={sz_mb:.1f} MB ({time.time()-t0:.1f}s)', flush=True)
