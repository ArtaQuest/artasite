#!/usr/bin/env python3
"""ONE-TIME final evaluation on the three locked test sets:
  1. wd_test (Wikidata, n=96,280, 50/50 within birth-year x birth-country strata)
  2. test_frozen (FamousBirthdays, n=1,596, 50/50)
  3. test_large (FamousBirthdays non-photo, n=1,264, 50/50)

Finalists (at most 3, selected strictly on wd_val, birth-date-only):
  1. ENS2_all_best (val AUC 0.50912)
  2. NL5_mlp_phasor (val AUC 0.50512)
  3. W03_aspect (val AUC 0.50464)
Plus references/controls: Canonical Track B, NL1_trackb_tuned, B_year_only, B_country_only,
B_year_country, B_month_day_only, Shuffled control, and Name numerology (reported SEPARATELY).
"""
import os, sys, json, math, time, gc, datetime, hashlib
import numpy as np, pandas as pd, torch
import lightgbm as lgb
from sklearn.metrics import roc_auc_score
from scipy.stats import norm
import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt

D = '/workspace/gender_fb/phasor_gender/'
FE = D + 'wd_feat/'
PLOTS = D + 'plots/'
os.makedirs(PLOTS, exist_ok=True)
SQ2 = math.sqrt(2.0)
torch.set_num_threads(4)
sys.path.insert(0, D)

from wd_arch_part1 import LinearPhasor
from wd_arch_part2 import MultiHarmAspectPhasor, MLPPhasor
from phasor_t import PhasorParams, astro_components, upper_bound, map_peak, noon_digit_roots, cp0_numerology, classify, BODIES, MASS, MIN_DIST, MEAN_DIST, DOMICILE, THETA_BODY
from wd_design import lahiri_ayanamsa, ascendant, dred, name_number, CHALDEAN, PYTH, canon_trackb

R6_CANON = 0.3448757916811889


def best_offset(s, y):
    order = np.argsort(s); ss = s[order]; yy = y[order]
    P = yy.sum(); N = len(yy) - P
    tp_below = np.concatenate([[0], np.cumsum(yy)])
    n_below = np.arange(len(yy) + 1)
    fp_below = n_below - tp_below
    bacc = 0.5 * ((P - tp_below) / max(P, 1) + 1.0 - (N - fp_below) / max(N, 1))
    valid = np.ones(len(yy) + 1, bool); valid[1:-1] = ss[1:] != ss[:-1]; bacc[~valid] = -1
    k = int(np.argmax(bacc))
    if k == 0: return float(ss[0] - 1e-9)
    if k == len(yy): return float(ss[-1] + 1e-9)
    return float(0.5 * (ss[k - 1] + ss[k]))


def eval_scores(re, im, y, offset, mon=None, B=1000, P=2000, seed=42):
    re = np.asarray(re, np.float64); im = np.asarray(im, np.float64); y = np.asarray(y, np.int64)
    s = (re + im) / SQ2
    auc = float(roc_auc_score(y, s))
    n1 = int(y.sum()); n0 = int(len(y) - n1)
    # Mann-Whitney normal approximation SE for exact tiny p-values on n=96k
    se_null = math.sqrt((n1 + n0 + 1.0) / (12.0 * n1 * n0))
    z_val = (auc - 0.5) / se_null
    p_asymp = float(1.0 - norm.cdf(z_val))  # one-sided greater

    rng = np.random.default_rng(seed)
    # Bootstrap 95% CI on AUC & bacc
    aucs = np.empty(B)
    n = len(y)
    for b_i in range(B):
        idx = rng.integers(0, n, n)
        if y[idx].min() == y[idx].max():
            aucs[b_i] = auc
        else:
            aucs[b_i] = roc_auc_score(y[idx], s[idx])
    ci = [float(np.percentile(aucs, 2.5)), float(np.percentile(aucs, 97.5))]

    # Permutation p-value (one-sided greater)
    # Fast vectorized rank-based permutation AUC: AUC = (sum(rank[y==1]) - n1*(n1+1)/2) / (n1*n0)
    from scipy.stats import rankdata
    ranks = rankdata(s)
    obs_sum = ranks[y == 1].sum()
    cnt = 0
    for _ in range(P):
        sel = rng.choice(n, size=n1, replace=False) if n <= 5000 else None
        if sel is not None:
            if ranks[sel].sum() >= obs_sum: cnt += 1
        else:
            # for n=96k, draw random permutation efficiently via boolean mask or argsort-free shuffle
            perm = rng.permutation(n)[:n1]
            if ranks[perm].sum() >= obs_sum: cnt += 1
    p_perm = float((cnt + 1) / (P + 1))

    pred0 = s > 0.0; predo = s > offset
    bacc0 = float(0.5 * (pred0[y == 1].mean() + (~pred0[y == 0]).mean()))
    bacco = float(0.5 * (predo[y == 1].mean() + (~predo[y == 0]).mean()))
    tr_q = (re > 0) & (im > 0); bl_q = (re < 0) & (im < 0)
    quad = dict(
        male_top_right=float(tr_q[y == 1].mean()),
        female_bottom_left=float(bl_q[y == 0].mean()),
        off_diagonal=float((~(tr_q | bl_q)).mean()),
        strict_balanced=float(0.5 * (tr_q[y == 1].mean() + bl_q[y == 0].mean())),
    )
    out = dict(
        n=n, auc=auc, effect=auc - 0.5, ci95=ci, p_perm=p_perm, p_asymp=p_asymp, z=float(z_val),
        bacc_thr0=bacc0, bacc_offset=bacco, offset=float(offset), quad=quad,
    )
    if mon is not None:
        m_aucs = [float(roc_auc_score(y[mon == m], s[mon == m])) for m in range(1, 13) if (mon == m).sum() > 20 and y[mon == m].min() != y[mon == m].max()]
        out['within_month_mean_auc'] = float(np.mean(m_aucs)) if m_aucs else None
    return out


def numerology_distortion(re, im, daynum, r6=R6_CANON):
    z = np.asarray(re, np.float64) + 1j * np.asarray(im, np.float64)
    cls_own = classify(z, r6)
    cls_can = classify(z, R6_CANON)
    dist = np.bincount(cls_can, minlength=10)[1:] / len(z)
    return dict(
        fidelity_own_r6=float(np.mean(cls_own == daynum)),
        fidelity_canon_r6=float(np.mean(cls_can == daynum)),
        max_class_share=float(dist.max()),
        min_class_share=float(dist.min()),
        rms_radius=float(np.sqrt(np.mean(re ** 2 + im ** 2))),
        r6=float(r6),
    )


def load_wd_group_matrix(groups, rows):
    arrs = [np.load(FE + g + '.npy', mmap_mode='r') for g in groups]
    return np.concatenate([np.asarray(a[rows], dtype=np.float32) for a in arrs], 1)


def predict_linear_pt(pt_path, X):
    ck = torch.load(pt_path, map_location='cpu', weights_only=False)
    Xs = ((X - ck['mu']) / ck['sd']).astype(np.float32)
    m = LinearPhasor(Xs.shape[1]); m.load_state_dict(ck['state']); m.eval()
    with torch.no_grad():
        re, im = m(torch.from_numpy(Xs))
    return re.numpy(), im.numpy()


def predict_mlp_pt(pt_path, X):
    ck = torch.load(pt_path, map_location='cpu', weights_only=False)
    Xs = ((X - ck['mu']) / ck['sd']).astype(np.float32)
    m = MLPPhasor(Xs.shape[1], hidden=ck['hidden']); m.load_state_dict(ck['state']); m.eval()
    with torch.no_grad():
        re, im = m(torch.from_numpy(Xs))
    return re.numpy(), im.numpy()


def predict_nl3_pt(pt_path, L):
    ck = torch.load(pt_path, map_location='cpu', weights_only=False)
    m = MultiHarmAspectPhasor(10, K=4); m.load_state_dict(ck['state']); m.eval()
    with torch.no_grad():
        re, im = m(torch.from_numpy(L.astype(np.float32)))
    return re.numpy(), im.numpy()


def predict_nl1_trackb(pt_path, e_dict, idx):
    """Evaluate tuned differentiable Track B on given indices."""
    ck = torch.load(pt_path, map_location='cpu', weights_only=False)
    p = PhasorParams(learn_offsets=True)
    p.load_state_dict(ck['state'])
    REPO = '/workspace/gender_fb/season_astro/ArtaCalender'
    if REPO not in sys.path: sys.path.insert(0, REPO)
    from src.chrono_phasor.model import ennead as cpe
    start = datetime.date(1900, 1, 1); end = datetime.date(2030, 12, 31)
    noons_cal = np.arange(start.toordinal() + 1721425, end.toordinal() + 1721425 + 1, dtype=np.float64)[::5]
    lons_c, dists_c, *_ = cpe.evaluate_ephemeris_and_phasors(noons_cal, jd_epoch=0.0, ts_numerology=noons_cal)
    L_cal = torch.tensor(np.stack([lons_c[bd] for bd in BODIES], 1), dtype=torch.float64)
    D_cal = torch.tensor(np.stack([dists_c[bd] for bd in BODIES], 1), dtype=torch.float64)
    zn_cal = torch.tensor(cp0_numerology(noons_cal), dtype=torch.complex128)

    class SD: pass
    sd = SD()
    sd.mass = torch.tensor(MASS, dtype=torch.float64); sd.min_dist = torch.tensor(MIN_DIST, dtype=torch.float64)
    sd.mean_dist = torch.tensor(MEAN_DIST, dtype=torch.float64); sd.dom = torch.tensor(DOMICILE, dtype=torch.float64)
    sd.theta_b = torch.tensor(THETA_BODY, dtype=torch.float64)
    v = p.values()
    with torch.no_grad():
        a_max = upper_bound(v, sd); r6 = (1.0 + a_max) / 3.0
        comp_cal, _ = astro_components(L_cal, D_cal, zn_cal, v, sd)
        I_cal = comp_cal.sum(1)
        stats = (I_cal.real.mean(), I_cal.imag.mean(),
                 torch.clamp(I_cal.real.std(unbiased=False), min=1e-9),
                 torch.clamp(I_cal.imag.std(unbiased=False), min=1e-9))
        re_out = np.empty(len(idx), np.float32); im_out = np.empty(len(idx), np.float32)
        for s0 in range(0, len(idx), 25_000):
            ii = idx[s0:s0 + 25_000]
            lst = torch.tensor(e_dict['lst'][ii], dtype=torch.float64)
            jd0 = e_dict['noon0'][ii]
            s_f = lst - torch.floor(lst)
            h = (s_f ** p.order) / (s_f ** p.order + (1.0 - s_f) ** p.order)
            peaks = []
            for key, jds in [('n0', jd0), ('n1', jd0 + 1)]:
                Lk = torch.tensor(e_dict['L' + key][ii], dtype=torch.float64)
                Dk = torch.tensor(e_dict['D' + key][ii], dtype=torch.float64)
                znk = torch.tensor(cp0_numerology(jds.astype(float)), dtype=torch.complex128)
                comp, _ = astro_components(Lk, Dk, znk, v, sd)
                peaks.append(map_peak(comp.sum(1), torch.tensor(noon_digit_roots(jds)), a_max, r6, v['beta'], v['span'], stats))
            z_num = (1.0 - h) * peaks[0] + h * peaks[1]
            comp_l, _ = astro_components(torch.tensor(e_dict['L'][ii], dtype=torch.float64),
                                         torch.tensor(e_dict['dist'][ii], dtype=torch.float64),
                                         None, v, sd, venus_against=z_num)
            z = z_num + comp_l.sum(1)
            re_out[s0:s0 + len(ii)] = z.real.numpy()
            im_out[s0:s0 + len(ii)] = z.imag.numpy()
    return re_out, im_out, float(r6)


def build_fb_features(df_fb, e_fb):
    """Build matching feature groups for FamousBirthdays test sets so Wikidata models can be scored on them."""
    n = len(df_fb)
    L = e_fb['L_live'].astype(np.float64); dist = e_fb['D_live'].astype(np.float64)
    ut = e_fb['ut']; lst = e_fb['lst']
    # compute UT +/- 0.5 for retrograde
    REPO = '/workspace/gender_fb/season_astro/ArtaCalender'
    if REPO not in sys.path: sys.path.insert(0, REPO)
    from src.chrono_phasor.model import ennead as cpe
    def lons_at(jds):
        lons, *_ = cpe.evaluate_ephemeris_and_phasors(jds, jd_epoch=0.0, ts_numerology=jds)
        return np.stack([lons[bd] for bd in BODIES], 1)
    motion = np.angle(np.exp(1j * (lons_at(ut + 0.5) - lons_at(ut - 0.5))))
    groups = {}
    groups['canon'] = df_fb[['canon_x', 'canon_y']].values.astype(np.float32)
    cols = []
    for j in range(10): cols += [np.cos(L[:, j]), np.sin(L[:, j])]
    groups['body'] = np.column_stack(cols).astype(np.float32)
    cols = []
    for k in (2, 3, 4):
        for j in range(10): cols += [np.cos(k * L[:, j]), np.sin(k * L[:, j])]
    groups['harm'] = np.column_stack(cols).astype(np.float32)
    cols = []
    for i in range(10):
        for j in range(i + 1, 10):
            d = L[:, i] - L[:, j]
            for k in (1, 2, 3): cols.append(np.cos(k * d))
    groups['aspect'] = np.column_stack(cols).astype(np.float32)
    ay = lahiri_ayanamsa(ut); Ls = (L - ay[:, None]) % (2 * np.pi)
    cols = []
    for k in (1, 2, 3):
        for j in range(10): cols += [np.cos(k * Ls[:, j]), np.sin(k * Ls[:, j])]
    groups['sidereal'] = np.column_stack(cols).astype(np.float32)
    cols = []
    for j in range(10):
        sgn = np.floor(L[:, j] / (np.pi / 6)).astype(int) % 12
        for s in range(12): cols.append((sgn == s).astype(float))
    groups['sign'] = np.column_stack(cols).astype(np.float32)
    cols = []
    for j in range(10):
        sgn = np.floor(Ls[:, j] / (np.pi / 6)).astype(int) % 12
        for s in range(12): cols.append((sgn == s).astype(float))
    groups['sid_sign'] = np.column_stack(cols).astype(np.float32)
    groups['retro'] = np.column_stack([(motion[:, j] < 0).astype(float) for j, bd in enumerate(BODIES) if bd not in ('Sun', 'Moon')]).astype(np.float32)
    si = BODIES.index('Sun'); mi = BODIES.index('Moon')
    elong = L[:, mi] - L[:, si]
    T = (ut - 2451545.0) / 36525.0
    node = np.radians((125.04452 - 1934.136261 * T) % 360.0)
    cols = []
    for k in (1, 2, 3, 4): cols += [np.cos(k * elong), np.sin(k * elong)]
    groups['moonphase'] = np.column_stack(cols).astype(np.float32)
    cols = []
    for k in (1, 2): cols += [np.cos(k * node), np.sin(k * node)]
    dsun = np.minimum(np.abs(np.angle(np.exp(1j * (L[:, si] - node)))), np.pi - np.abs(np.angle(np.exp(1j * (L[:, si] - node)))))
    dmoon = np.minimum(np.abs(np.angle(np.exp(1j * (L[:, mi] - node)))), np.pi - np.abs(np.angle(np.exp(1j * (L[:, mi] - node)))))
    pnew = np.abs(np.angle(np.exp(1j * elong))); pfull = np.abs(np.angle(np.exp(1j * (elong - np.pi))))
    cols += [np.exp(-0.5 * (dsun / np.radians(15)) ** 2) * np.exp(-0.5 * (pnew / np.radians(10)) ** 2),
             np.exp(-0.5 * (dsun / np.radians(12)) ** 2) * np.exp(-0.5 * (pfull / np.radians(6)) ** 2), dsun, dmoon]
    groups['nodes_eclipse'] = np.column_stack(cols).astype(np.float32)
    # houses: FB has no lat/lon -> no_birthplace_coords = 1, rest 0 (exact same encoding as Wikidata missing coords)
    h_arr = np.zeros((n, 133), np.float32); h_arr[:, -1] = 1.0
    groups['houses'] = h_arr
    dob = pd.to_datetime(df_fb.dob)
    day = dob.dt.day.values; month = dob.dt.month.values; year = dob.dt.year.values
    daynum = 1 + ((day - 1) % 9)
    monthnum = np.array([dred(m) for m in month])
    lp = np.array([dred(dred(m) + dred(dd) + dred(sum(int(c) for c in str(y)))) for m, dd, y in zip(month, day, year)])
    cols = [(daynum == k).astype(float) for k in range(1, 10)] + [(monthnum == k).astype(float) for k in range(1, 10)]            + [(lp == k).astype(float) for k in range(1, 10)] + [(day == k).astype(float) for k in range(1, 32)]
    groups['numerology'] = np.column_stack(cols).astype(np.float32)
    nm = df_fb.full_name.fillna('').values
    chal = np.array([name_number(s, CHALDEAN) for s in nm]); pyth = np.array([name_number(s, PYTH) for s in nm])
    groups['name_numerology'] = np.column_stack([(chal == k).astype(float) for k in range(10)] + [(pyth == k).astype(float) for k in range(10)]).astype(np.float32)
    # LGBM raw features
    doy = dob.dt.day_of_year.values.astype(np.float32)[:, None]
    groups['lgbm_raw'] = np.concatenate([np.cos(L), np.sin(L), dist, groups['retro'], groups['moonphase'], groups['nodes_eclipse'],
                                         day.astype(np.float32)[:, None], month.astype(np.float32)[:, None], doy], 1).astype(np.float32)
    groups['month_day'] = np.column_stack([(month == m).astype(np.float32) for m in range(1, 13)] +
                                          [(day == d).astype(np.float32) for d in range(1, 32)] +
                                          [((month == 1) & (day == 1)).astype(np.float32)])
    return groups, L, daynum, month


def main():
    t0 = time.time()
    print('=== LOCKED TEST EVALUATION (SINGLE PASS) ===', flush=True)
    b = pd.read_parquet(D + 'wikidata_splits.parquet', columns=['qid', 'y', 'wd_split', 'dob', 'birth_year', 'country'])
    te = np.where(b.wd_split.values == 'wd_test')[0]
    va = np.where(b.wd_split.values == 'wd_val')[0]
    y_te = b.y.values[te].astype(np.int64)
    y_va = b.y.values[va].astype(np.int64)
    dob_te = pd.to_datetime(b.dob.values[te])
    mon_te = dob_te.month.values
    daynum_te = 1 + ((dob_te.day.values - 1) % 9)

    e_wd = np.load(D + 'wd_eph.npz', allow_pickle=True)
    L_te = e_wd['L'][te].astype(np.float32)
    dist_te = e_wd['dist'][te].astype(np.float32)

    # Compute predictions on wd_test (and train-fitted offset from wd_val where train preds weren't saved; note: 1 scalar)
    # Better: compute offset on wd_val (never wd_test) so offset is strictly pre-test!
    wd_preds = {}
    wd_offsets = {}

    # Canonical Track B (untuned)
    X_can_va = load_wd_group_matrix(['canon'], va)
    X_can_te = load_wd_group_matrix(['canon'], te)
    wd_preds['Canonical_TrackB'] = (X_can_te[:, 0], X_can_te[:, 1])
    wd_offsets['Canonical_TrackB'] = best_offset((X_can_va[:, 0] + X_can_va[:, 1]) / SQ2, y_va)

    # Linear models
    LIN_LOAD = {
        'W03_aspect': ['canon', 'body', 'harm', 'aspect'],
        'W04_signs': ['canon', 'body', 'harm', 'aspect', 'sign'],
        'W08_numerology': ['canon', 'body', 'harm', 'aspect', 'sign', 'sidereal', 'sid_sign', 'retro', 'moonphase', 'nodes_eclipse', 'houses', 'numerology'],
        'B_year_only': ['year'],
        'B_country_only': ['country'],
        'B_year_country': ['year', 'country'],
        'N1_name_num_only_LEAK': ['name_numerology'],
        'W09_with_name_num_LEAK': ['canon', 'body', 'harm', 'aspect', 'sign', 'sidereal', 'sid_sign', 'retro', 'moonphase', 'nodes_eclipse', 'houses', 'numerology', 'name_numerology'],
    }
    for name, groups in LIN_LOAD.items():
        Xte = load_wd_group_matrix(groups, te)
        re, im = predict_linear_pt(D + f'runs/wd_real_{name}.pt', Xte)
        wd_preds[name] = (re, im)
        zv = np.load(D + f'runs/wd_real_{name}_val.npz')
        wd_offsets[name] = best_offset((zv['re'] + zv['im']) / SQ2, y_va)
        del Xte

    # B_month_day_only
    mon_all = pd.to_datetime(b.dob).dt.month.values; dom_all = pd.to_datetime(b.dob).dt.day.values
    X_md_te = np.column_stack([(mon_all[te] == m).astype(np.float32) for m in range(1, 13)] +
                              [(dom_all[te] == d).astype(np.float32) for d in range(1, 32)] +
                              [((mon_all[te] == 1) & (dom_all[te] == 1)).astype(np.float32)])
    re_md, im_md = predict_linear_pt(D + 'runs/wd_real_B_month_day_only.pt', X_md_te)
    wd_preds['B_month_day_only'] = (re_md, im_md)
    zv = np.load(D + 'runs/wd_real_B_month_day_only_val.npz')
    wd_offsets['B_month_day_only'] = best_offset((zv['re'] + zv['im']) / SQ2, y_va)

    # NL1_trackb_tuned
    re1, im1, r6_nl1 = predict_nl1_trackb(D + 'runs/wd_real_NL1_trackb_tuned.pt', e_wd, te)
    wd_preds['NL1_trackb_tuned'] = (re1, im1)
    zv = np.load(D + 'runs/wd_real_NL1_trackb_tuned_val.npz')
    wd_offsets['NL1_trackb_tuned'] = best_offset((zv['re'] + zv['im']) / SQ2, y_va)

    # NL3_multiharm_phasor
    re3, im3 = predict_nl3_pt(D + 'runs/wd_real_NL3_multiharm_phasor.pt', L_te)
    wd_preds['NL3_multiharm_phasor'] = (re3, im3)
    zv = np.load(D + 'runs/wd_real_NL3_multiharm_phasor_val.npz')
    wd_offsets['NL3_multiharm_phasor'] = best_offset((zv['re'] + zv['im']) / SQ2, y_va)

    # NL5_mlp_phasor
    g5 = ['canon', 'body', 'harm', 'aspect', 'retro', 'moonphase', 'nodes_eclipse', 'numerology']
    Xte5 = load_wd_group_matrix(g5, te)
    re5, im5 = predict_mlp_pt(D + 'runs/wd_real_NL5_mlp_phasor.pt', Xte5)
    wd_preds['NL5_mlp_phasor'] = (re5, im5)
    zv = np.load(D + 'runs/wd_real_NL5_mlp_phasor_val.npz')
    wd_offsets['NL5_mlp_phasor'] = best_offset((zv['re'] + zv['im']) / SQ2, y_va)
    del Xte5

    # NL7_lgbm_astro
    X_aux_te = load_wd_group_matrix(['retro', 'moonphase', 'nodes_eclipse'], te)
    X_aux_va = load_wd_group_matrix(['retro', 'moonphase', 'nodes_eclipse'], va)
    # Note: in Part 2 X_aux was standardized using tr_500k stats; reload exact stats from tr_500k
    tr5 = np.load(D + 'wd_train_500k_idx.npy')
    X_aux_tr = load_wd_group_matrix(['retro', 'moonphase', 'nodes_eclipse'], tr5)
    mu_a = X_aux_tr.mean(0); sd_a = X_aux_tr.std(0); sd_a[sd_a < 1e-8] = 1.0
    X_aux_te = ((X_aux_te - mu_a) / sd_a).astype(np.float32)
    del X_aux_tr, X_aux_va
    doy_te = dob_te.day_of_year.values.astype(np.float32)[:, None]
    Gte = np.concatenate([np.cos(L_te), np.sin(L_te), dist_te, X_aux_te,
                          dom_all[te].astype(np.float32)[:, None], mon_all[te].astype(np.float32)[:, None], doy_te], 1)
    bst7 = lgb.Booster(model_file=D + 'runs/wd_real_NL7_lgbm_astro.txt')
    m7 = bst7.predict(Gte, raw_score=True).astype(np.float32)
    wd_preds['NL7_lgbm_astro'] = (m7 / SQ2, m7 / SQ2)
    zv = np.load(D + 'runs/wd_real_NL7_lgbm_astro_val.npz')
    wd_offsets['NL7_lgbm_astro'] = best_offset((zv['re'] + zv['im']) / SQ2, y_va)

    # ENS2_all_best (equal-weight 2D average using val std scales from pre-test val!)
    members = ['NL5_mlp_phasor', 'NL7_lgbm_astro', 'W03_aspect', 'W04_signs', 'NL3_multiharm_phasor', 'W08_numerology']
    val_scales = {}
    re_l, im_l = [], []
    for m in members:
        zv = np.load(D + f'runs/wd_real_{m}_val.npz')
        sc = float(np.std((zv['re'].astype(np.float64) + zv['im'].astype(np.float64)) / SQ2))
        if sc < 1e-8: sc = 1.0
        val_scales[m] = sc
        re_l.append(wd_preds[m][0].astype(np.float64) / sc)
        im_l.append(wd_preds[m][1].astype(np.float64) / sc)
    wd_preds['ENS2_all_best'] = (np.mean(re_l, 0).astype(np.float32), np.mean(im_l, 0).astype(np.float32))
    zv = np.load(D + 'runs/wd_real_ENS2_all_best_val.npz')
    wd_offsets['ENS2_all_best'] = best_offset((zv['re'] + zv['im']) / SQ2, y_va)

    # Score all models on wd_test
    FINALISTS = ['ENS2_all_best', 'NL5_mlp_phasor', 'W03_aspect']
    REPORT_ORDER = ['Canonical_TrackB', 'NL1_trackb_tuned', 'ENS2_all_best', 'NL5_mlp_phasor', 'W03_aspect',
                    'B_year_only', 'B_country_only', 'B_year_country', 'B_month_day_only',
                    'N1_name_num_only_LEAK', 'W09_with_name_num_LEAK']
    wd_res = {}
    num_dist = {}
    for name in REPORT_ORDER:
        re, im = wd_preds[name]
        wd_res[name] = eval_scores(re, im, y_te, wd_offsets[name], mon=mon_te, B=1000, P=1000, seed=42)
        if name in ('Canonical_TrackB', 'NL1_trackb_tuned', 'ENS2_all_best', 'NL5_mlp_phasor', 'W03_aspect'):
            r6_use = r6_nl1 if name == 'NL1_trackb_tuned' else R6_CANON
            num_dist[name] = numerology_distortion(re, im, daynum_te, r6=r6_use)
        print(f'[wd_test] {name:24s} AUC={wd_res[name]["auc"]:.5f} (eff={wd_res[name]["effect"]:+.5f}) '
              f'CI=[{wd_res[name]["ci95"][0]:.5f},{wd_res[name]["ci95"][1]:.5f}] p_perm={wd_res[name]["p_perm"]:.4g} '
              f'w/in_mon={wd_res[name]["within_month_mean_auc"]:.5f}', flush=True)

    # Holm-Bonferroni correction across the 3 finalists
    p_list = sorted([(wd_res[m]['p_asymp'], m) for m in FINALISTS])
    holm = {}
    prev = 0.0
    for i, (p, m) in enumerate(p_list):
        adj = min(1.0, max(prev, p * (len(FINALISTS) - i)))
        holm[m] = adj; prev = adj
    for m in FINALISTS:
        wd_res[m]['p_holm_3finalists'] = holm[m]

    # ---- Evaluate on FamousBirthdays locked test_frozen (1,596) and test_large (1,264) ----
    df_fb = pd.read_csv(D + 'people_splits.csv')
    e_fb = np.load(D + 'eph_cache.npz', allow_pickle=True)
    fb_groups, L_fb, daynum_fb, mon_fb = build_fb_features(df_fb, e_fb)
    # align LGBM aux standardization using Wikidata tr5 stats (mu_a, sd_a)
    fb_aux = ((np.concatenate([fb_groups['retro'], fb_groups['moonphase'], fb_groups['nodes_eclipse']], 1) - mu_a) / sd_a).astype(np.float32)
    dob_fb = pd.to_datetime(df_fb.dob)
    fb_lgbm = np.concatenate([np.cos(L_fb), np.sin(L_fb), e_fb['D_live'], fb_aux,
                              dob_fb.dt.day.values.astype(np.float32)[:, None],
                              dob_fb.dt.month.values.astype(np.float32)[:, None],
                              dob_fb.dt.day_of_year.values.astype(np.float32)[:, None]], 1).astype(np.float32)

    fb_preds = {}
    fb_preds['Canonical_TrackB'] = (df_fb.canon_x.values.astype(np.float32), df_fb.canon_y.values.astype(np.float32))
    # NL1_trackb_tuned on FB
    e_fb_compat = dict(lst=e_fb['lst'], noon0=e_fb['jd0'], L=e_fb['L_live'], dist=e_fb['D_live'],
                       Ln0=e_fb['L_n0'], Dn0=e_fb['D_n0'], Ln1=e_fb['L_n1'], Dn1=e_fb['D_n1'])
    re1f, im1f, _ = predict_nl1_trackb(D + 'runs/wd_real_NL1_trackb_tuned.pt', e_fb_compat, np.arange(len(df_fb)))
    fb_preds['NL1_trackb_tuned'] = (re1f, im1f)
    for name in ['W03_aspect', 'W04_signs', 'W08_numerology', 'N1_name_num_only_LEAK', 'W09_with_name_num_LEAK']:
        Xfb = np.concatenate([fb_groups[g] for g in LIN_LOAD[name]], 1)
        fb_preds[name] = predict_linear_pt(D + f'runs/wd_real_{name}.pt', Xfb)
    fb_preds['B_month_day_only'] = predict_linear_pt(D + 'runs/wd_real_B_month_day_only.pt', fb_groups['month_day'])
    fb_preds['NL3_multiharm_phasor'] = predict_nl3_pt(D + 'runs/wd_real_NL3_multiharm_phasor.pt', L_fb)
    Xfb5 = np.concatenate([fb_groups[g] for g in g5], 1)
    fb_preds['NL5_mlp_phasor'] = predict_mlp_pt(D + 'runs/wd_real_NL5_mlp_phasor.pt', Xfb5)
    m7f = bst7.predict(fb_lgbm, raw_score=True).astype(np.float32)
    fb_preds['NL7_lgbm_astro'] = (m7f / SQ2, m7f / SQ2)
    fb_preds['ENS2_all_best'] = (
        np.mean([fb_preds[m][0].astype(np.float64) / val_scales[m] for m in members], 0).astype(np.float32),
        np.mean([fb_preds[m][1].astype(np.float64) / val_scales[m] for m in members], 0).astype(np.float32),
    )

    fb_res = {'test_frozen': {}, 'test_large': {}}
    FB_MODELS = ['Canonical_TrackB', 'NL1_trackb_tuned', 'ENS2_all_best', 'NL5_mlp_phasor', 'W03_aspect',
                 'B_month_day_only', 'N1_name_num_only_LEAK', 'W09_with_name_num_LEAK']
    for sname in ['test_frozen', 'test_large']:
        mask = (df_fb.split.values == sname)
        y_f = df_fb.y.values[mask].astype(np.int64)
        for name in FB_MODELS:
            re, im = fb_preds[name]
            fb_res[sname][name] = eval_scores(re[mask], im[mask], y_f, wd_offsets[name], mon=mon_fb[mask], B=2000, P=2000, seed=42)
            print(f'[{sname}] {name:24s} AUC={fb_res[sname][name]["auc"]:.5f} '
                  f'CI=[{fb_res[sname][name]["ci95"][0]:.4f},{fb_res[sname][name]["ci95"][1]:.4f}] '
                  f'p_perm={fb_res[sname][name]["p_perm"]:.4g}', flush=True)
        # Holm across 3 finalists on each FB test set
        pl = sorted([(fb_res[sname][m]['p_perm'], m) for m in FINALISTS])
        prev = 0.0
        for i, (p, m) in enumerate(pl):
            adj = min(1.0, max(prev, p * (len(FINALISTS) - i)))
            fb_res[sname][m]['p_holm_3finalists'] = adj; prev = adj

    # Save full locked test evaluation JSON
    full_out = dict(
        evaluated_at=time.strftime('%Y-%m-%dT%H:%M:%S%z'),
        finalists=FINALISTS,
        wd_test=wd_res,
        fb_tests=fb_res,
        numerology_distortion_wd_test=num_dist,
        shuffled_control_wd_val=json.load(open(D + 'runs/wd_shuf_summary.json')),
    )
    json.dump(full_out, open(D + 'final_locked_eval.json', 'w'), indent=1)

    # Save tuned Track B weights JSON with SHA-256 hash
    nl1_info = json.load(open(D + 'runs/wd_real_NL1_trackb_tuned.json'))
    raw_bytes = json.dumps(nl1_info['params'], sort_keys=True, indent=2).encode()
    nl1_info['config_sha256'] = hashlib.sha256(raw_bytes).hexdigest()
    json.dump(nl1_info, open(D + 'tuned_trackb_weights.json', 'w'), indent=2)

    # ---- PLOTS ----
    # Plot 1: 2D phasor scatter colored by gender on wd_test (6k subsample) for Canonical, NL1_trackb_tuned, ENS2_all_best
    rng_p = np.random.default_rng(7)
    sub = rng_p.choice(len(y_te), size=6000, replace=False)
    fig, axes = plt.subplots(1, 3, figsize=(15, 4.8), dpi=150)
    for ax, (title, key) in zip(axes, [
        ('Canonical Track B (untuned)', 'Canonical_TrackB'),
        ('Track B Tuned (NL1)', 'NL1_trackb_tuned'),
        ('Best Birth-Date Ensemble (ENS2)', 'ENS2_all_best'),
    ]):
        re, im = wd_preds[key]
        re_s = re[sub]; im_s = im[sub]; ys = y_te[sub]
        lim = max(np.percentile(np.abs(re_s), 99), np.percentile(np.abs(im_s), 99), 0.1) * 1.15
        # shade quadrants: top-right light blue (Male target), bottom-left light red (Female target)
        ax.axvspan(0, lim, ymin=0.5, ymax=1.0, color='#d9ecff', alpha=0.45, zorder=0)
        ax.axvspan(-lim, 0, ymin=0.0, ymax=0.5, color='#ffe0e0', alpha=0.45, zorder=0)
        ax.axhline(0, color='#666', lw=0.7, ls='--'); ax.axvline(0, color='#666', lw=0.7, ls='--')
        ax.plot([-lim, lim], [lim, -lim], color='#222', lw=1.0, ls=':', label='s = (Re+Im)/√2 = 0')
        ax.scatter(re_s[ys == 0], im_s[ys == 0], s=4, alpha=0.25, c='#d62728', label='Female (target BL)')
        ax.scatter(re_s[ys == 1], im_s[ys == 1], s=4, alpha=0.25, c='#1f77b4', label='Male (target TR)')
        ax.set_xlim(-lim, lim); ax.set_ylim(-lim, lim)
        ax.set_xlabel('Re(z)'); ax.set_ylabel('Im(z)')
        r_info = wd_res[key]
        ax.set_title(f'{title}\nwd_test AUC={r_info["auc"]:.4f} (TR M={r_info["quad"]["male_top_right"]*100:.1f}%, BL F={r_info["quad"]["female_bottom_left"]*100:.1f}%)', fontsize=9)
    axes[0].legend(loc='lower right', fontsize=7, markerscale=2.5)
    fig.suptitle('Locked Wikidata Test Set (n=96,280, 6k shown): 2D Phasor Output Colored by Gender', fontsize=11)
    fig.tight_layout()
    fig.savefig(PLOTS + 'phasor_2d_gender_test.png')
    plt.close(fig)

    # Plot 2: Learned body multipliers vs Canonical Track B
    canon_bm = PhasorParams().to_dict()['body_multipliers']
    tuned_bm = nl1_info['params']['body_multipliers']
    bodies = list(BODIES)
    y_pos = np.arange(len(bodies))
    fig, ax = plt.subplots(figsize=(8.5, 4.8), dpi=150)
    h = 0.36
    ax.barh(y_pos - h / 2, [canon_bm[bd] for bd in bodies], height=h, color='#4c78a8', label='Canonical Track B')
    ax.barh(y_pos + h / 2, [tuned_bm[bd] for bd in bodies], height=h, color='#f58518', label='Tuned Track B (NL1, diagonal gender)')
    ax.set_yticks(y_pos); ax.set_yticklabels(bodies)
    ax.set_xscale('log')
    ax.set_xlabel('Body multiplier m_b (log scale)')
    ax.set_title('Track B Body Multipliers: Canonical vs Tuned for Gender (Wikidata)')
    ax.legend()
    ax.grid(axis='x', alpha=0.3)
    fig.tight_layout()
    fig.savefig(PLOTS + 'body_multipliers_vs_canonical.png')
    plt.close(fig)

    print(f'ALL_LOCKED_EVAL_DONE ({time.time()-t0:.1f}s)', flush=True)


if __name__ == '__main__':
    main()
