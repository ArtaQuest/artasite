#!/usr/bin/env python3
"""Memory-safe (<3.5 GB RSS) Wikidata architecture search — Part 2: Nonlinear phasor architectures.
1. NL1_trackb_tuned: Differentiable canonical Track B phasor with tuned body weights + phase offsets.
2. NL2_body_phasewarp: Per-body complex weights with learned nonlinear phase warps (sin(L-a), sin(2L-b)).
3. NL3_multiharm_phasor: Multi-harmonic phasor sum (k=1..4) + learned pairwise aspect phase modulations.
4. NL4_region_rotations: Per-day-number-class (1..9) & per-Sun-sign (1..12) learned 2D rotations/scales.
5. NL5_mlp_phasor: Small MLP [128, 64] -> 2D (Re, Im) over birth-date phasor components.
6. NL6_fourier_rff: Random Fourier Features (512-d RBF GP layer over ecliptic longitudes) -> 2D (Re, Im).
7. NL7_lgbm_astro: LightGBM histogram GBDT on raw longitudes, distances, retro, Moon phase, nodes, date num.
8. NL8_lgbm_astro_year_cty: LightGBM adding birth year + country (interaction check).

Strict lock: wd_test is NEVER loaded or evaluated here. Readout: s = (Re + Im)/sqrt(2).
"""
import os, sys, json, time, csv, math, gc, datetime
import numpy as np, pandas as pd, torch
import lightgbm as lgb
from sklearn.metrics import roc_auc_score

D = '/workspace/gender_fb/phasor_gender/'
FE = D + 'wd_feat/'
SQ2 = math.sqrt(2.0)
torch.set_num_threads(4)
torch.set_default_dtype(torch.float32)

sys.path.insert(0, D)
from wd_arch_part1 import load_subset, loss_fn, log_variant
from phasor_t import PhasorParams, astro_components, upper_bound, map_peak, noon_digit_roots, cp0_numerology, BODIES, MASS, MIN_DIST, MEAN_DIST, DOMICILE, THETA_BODY


def run_nl1_trackb_tuned(b, tr_idx, va_idx, y_all, tag, shuffle=0, seed=0):
    """Differentiable canonical Track B tuned on 80k stratified train subsample (keep RAM < 2 GB)."""
    t0 = time.time()
    rng = np.random.default_rng(seed + 101)
    ytr_full = y_all[tr_idx]
    m_i = tr_idx[ytr_full == 1]; f_i = tr_idx[ytr_full == 0]
    sub_tr = np.sort(np.concatenate([rng.choice(m_i, min(40_000, len(m_i)), replace=False),
                                     rng.choice(f_i, min(40_000, len(f_i)), replace=False)]))
    e = np.load(D + 'wd_eph.npz', allow_pickle=True)

    # build compact calibration noons (1900-2030)
    REPO = '/workspace/gender_fb/season_astro/ArtaCalender'
    if REPO not in sys.path: sys.path.insert(0, REPO)
    from src.chrono_phasor.model import ennead as cpe
    start = datetime.date(1900, 1, 1); end = datetime.date(2030, 12, 31)
    noons = np.arange(start.toordinal() + 1721425, end.toordinal() + 1721425 + 1, dtype=np.float64)
    # subsample every 5 days for fast differentiable calibration (~9,570 days -> exact stats to 1e-3)
    noons_cal = noons[::5]
    lons_c, dists_c, *_ = cpe.evaluate_ephemeris_and_phasors(noons_cal, jd_epoch=0.0, ts_numerology=noons_cal)
    L_cal = torch.tensor(np.stack([lons_c[bd] for bd in BODIES], 1), dtype=torch.float64)
    D_cal = torch.tensor(np.stack([dists_c[bd] for bd in BODIES], 1), dtype=torch.float64)
    zn_cal = torch.tensor(cp0_numerology(noons_cal), dtype=torch.complex128)

    class SubData:
        def __init__(self, idx):
            self.lst = torch.tensor(e['lst'][idx], dtype=torch.float64)
            jd0 = e['noon0'][idx]
            self.L = dict(live=torch.tensor(e['L'][idx], dtype=torch.float64),
                          n0=torch.tensor(e['Ln0'][idx], dtype=torch.float64),
                          n1=torch.tensor(e['Ln1'][idx], dtype=torch.float64), cal=L_cal)
            self.Dd = dict(live=torch.tensor(e['dist'][idx], dtype=torch.float64),
                           n0=torch.tensor(e['Dn0'][idx], dtype=torch.float64),
                           n1=torch.tensor(e['Dn1'][idx], dtype=torch.float64), cal=D_cal)
            self.k0 = torch.tensor(noon_digit_roots(jd0))
            self.k1 = torch.tensor(noon_digit_roots(jd0 + 1))
            self.zn = dict(n0=torch.tensor(cp0_numerology(jd0.astype(float)), dtype=torch.complex128),
                           n1=torch.tensor(cp0_numerology(jd0.astype(float) + 1), dtype=torch.complex128),
                           cal=zn_cal)
            self.mass = torch.tensor(MASS, dtype=torch.float64)
            self.min_dist = torch.tensor(MIN_DIST, dtype=torch.float64)
            self.mean_dist = torch.tensor(MEAN_DIST, dtype=torch.float64)
            self.dom = torch.tensor(DOMICILE, dtype=torch.float64)
            self.theta_b = torch.tensor(THETA_BODY, dtype=torch.float64)

    def fwd_sub(params, sd, sl=None):
        v = params.values()
        a_max = upper_bound(v, sd)
        r6 = (1.0 + a_max) / 3.0
        comp_cal, _ = astro_components(sd.L['cal'], sd.Dd['cal'], sd.zn['cal'], v, sd)
        I_cal = comp_cal.sum(1)
        stats = (I_cal.real.mean(), I_cal.imag.mean(),
                 torch.clamp(I_cal.real.std(unbiased=False), min=1e-9),
                 torch.clamp(I_cal.imag.std(unbiased=False), min=1e-9))
        s_idx = slice(None) if sl is None else sl
        lst = sd.lst[s_idx]
        s = lst - torch.floor(lst)
        p_ord = params.order
        h = (s ** p_ord) / (s ** p_ord + (1.0 - s) ** p_ord)
        peaks = []
        for key, kk in [('n0', sd.k0), ('n1', sd.k1)]:
            comp, _ = astro_components(sd.L[key][s_idx], sd.Dd[key][s_idx], sd.zn[key][s_idx], v, sd)
            peaks.append(map_peak(comp.sum(1), kk[s_idx], a_max, r6, v['beta'], v['span'], stats))
        z_num = (1.0 - h) * peaks[0] + h * peaks[1]
        comp_live, _ = astro_components(sd.L['live'][s_idx], sd.Dd['live'][s_idx], None, v, sd, venus_against=z_num)
        return z_num + comp_live.sum(1), r6

    sd_tr = SubData(sub_tr)
    sd_va = SubData(va_idx)
    yt = torch.tensor(y_all[sub_tr], dtype=torch.float64)
    yva = y_all[va_idx]

    torch.manual_seed(seed)
    p = PhasorParams(learn_offsets=True)
    logscale = torch.nn.Parameter(torch.tensor(2.0, dtype=torch.float64))
    off = torch.nn.Parameter(torch.tensor(0.0, dtype=torch.float64))
    opt = torch.optim.Adam([{'params': list(p.parameters()), 'lr': 0.03},
                            {'params': [logscale, off], 'lr': 0.05}])
    best = dict(auc=-1.0)
    bs = 10_000
    for ep in range(10):
        perm = torch.randperm(len(sub_tr))
        for s0 in range(0, len(sub_tr), bs):
            idx = perm[s0:s0 + bs]
            opt.zero_grad()
            z, _ = fwd_sub(p, sd_tr, idx)
            s = (z.real + z.imag) / SQ2
            loss = torch.nn.functional.binary_cross_entropy_with_logits(torch.exp(logscale) * (s - off), yt[idx])
            loss.backward(); opt.step()
        with torch.no_grad():
            zv, r6 = fwd_sub(p, sd_va)
        re = zv.real.numpy().astype(np.float32); im = zv.imag.numpy().astype(np.float32)
        auc = float(roc_auc_score(yva, (re + im) / SQ2))
        if auc > best['auc']:
            best = dict(auc=auc, epoch=ep, re=re, im=im, params=p.to_dict(), r6=float(r6),
                        state={k: v.detach().clone() for k, v in p.state_dict().items()})
    vname = 'NL1_trackb_tuned'
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=tag, variant=vname,
               groups='trackB_differentiable_weights+offsets', n_features=27, l2=0.0, hinge=0.0,
               cv_auc='', cv_sd='', val_auc=round(best['auc'], 5), shuffle=shuffle, seed=seed,
               kind='nonlinear_trackb', n_train=len(sub_tr), epoch=best['epoch'])
    log_variant(row)
    np.savez(D + f'runs/{tag}_{vname}_val.npz', re=best['re'], im=best['im'], y=yva)
    json.dump(dict(params=best['params'], r6=best['r6'], val_auc=best['auc']),
              open(D + f'runs/{tag}_{vname}.json', 'w'), indent=1)
    torch.save(dict(state=best['state'], params=best['params'], r6=best['r6']), D + f'runs/{tag}_{vname}.pt')
    print(f'{vname}: val_auc={best["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)
    del sd_tr, sd_va, e; gc.collect()


class PhaseWarpPhasor(torch.nn.Module):
    """Per-body complex weights with learned nonlinear phase warps:
    z = sum_b softplus(m_b) * exp(i * (phi_b + a1_b * sin(L_b - al1_b) + a2_b * sin(2*L_b - al2_b) + w_b * L_b)) + z0
    """
    def __init__(self, nb=10):
        super().__init__()
        self.m_raw = torch.nn.Parameter(torch.zeros(nb))
        self.phi = torch.nn.Parameter(torch.linspace(0, 2 * math.pi, nb + 1)[:-1])
        self.a1 = torch.nn.Parameter(torch.full((nb,), 0.3))
        self.al1 = torch.nn.Parameter(torch.zeros(nb))
        self.a2 = torch.nn.Parameter(torch.zeros(nb))
        self.al2 = torch.nn.Parameter(torch.zeros(nb))
        self.k_lin = torch.nn.Parameter(torch.ones(nb))
        self.z0 = torch.nn.Parameter(torch.zeros(2))

    def forward(self, L):
        m = torch.nn.functional.softplus(self.m_raw)[None, :]
        ang = self.phi[None, :] + self.k_lin[None, :] * L + self.a1[None, :] * torch.sin(L - self.al1[None, :])               + self.a2[None, :] * torch.sin(2.0 * L - self.al2[None, :])
        re = (m * torch.cos(ang)).sum(1) + self.z0[0]
        im = (m * torch.sin(ang)).sum(1) + self.z0[1]
        return re, im


class MultiHarmAspectPhasor(torch.nn.Module):
    """Multi-harmonic phasor sum (k=1..4) with learned amplitudes/phases + pairwise aspect phase modulations."""
    def __init__(self, nb=10, K=4):
        super().__init__()
        self.K = K
        self.amp = torch.nn.Parameter(torch.randn(K, nb) * 0.05)
        self.ph = torch.nn.Parameter(torch.zeros(K, nb))
        # pairwise aspect modulation: 45 pairs
        self.pairs = [(i, j) for i in range(nb) for j in range(i + 1, nb)]
        self.asp_re = torch.nn.Parameter(torch.zeros(len(self.pairs)))
        self.asp_im = torch.nn.Parameter(torch.zeros(len(self.pairs)))
        self.asp_ph = torch.nn.Parameter(torch.zeros(len(self.pairs)))
        self.z0 = torch.nn.Parameter(torch.zeros(2))

    def forward(self, L):
        re = self.z0[0].expand(L.shape[0]).clone()
        im = self.z0[1].expand(L.shape[0]).clone()
        for k in range(1, self.K + 1):
            ang = k * L + self.ph[k - 1][None, :]
            re = re + (self.amp[k - 1][None, :] * torch.cos(ang)).sum(1)
            im = im + (self.amp[k - 1][None, :] * torch.sin(ang)).sum(1)
        diffs = torch.stack([L[:, i] - L[:, j] for i, j in self.pairs], 1)
        ang_a = diffs + self.asp_ph[None, :]
        re = re + (self.asp_re[None, :] * torch.cos(ang_a)).sum(1)
        im = im + (self.asp_im[None, :] * torch.sin(ang_a)).sum(1)
        return re, im


class RegionRotPhasor(torch.nn.Module):
    """Per-day-number-class (1..9) & per-Sun-sign (1..12) learned 2D rotations & scales over body phasor sum."""
    def __init__(self, d_in):
        super().__init__()
        self.lin = torch.nn.Linear(d_in, 2)
        self.day_ang = torch.nn.Parameter(torch.zeros(9))
        self.day_scl = torch.nn.Parameter(torch.ones(9))
        self.day_bias = torch.nn.Parameter(torch.zeros(9, 2))
        self.sun_ang = torch.nn.Parameter(torch.zeros(12))
        self.sun_scl = torch.nn.Parameter(torch.ones(12))
        self.sun_bias = torch.nn.Parameter(torch.zeros(12, 2))

    def forward(self, x, day_idx, sun_idx):
        z = self.lin(x)
        ang = self.day_ang[day_idx] + self.sun_ang[sun_idx]
        scl = self.day_scl[day_idx] * self.sun_scl[sun_idx]
        c = torch.cos(ang); s = torch.sin(ang)
        re = scl * (c * z[:, 0] - s * z[:, 1]) + self.day_bias[day_idx, 0] + self.sun_bias[sun_idx, 0]
        im = scl * (s * z[:, 0] + c * z[:, 1]) + self.day_bias[day_idx, 1] + self.sun_bias[sun_idx, 1]
        return re, im


class MLPPhasor(torch.nn.Module):
    def __init__(self, d, hidden=(128, 64), drop=0.15):
        super().__init__()
        layers = []; prev = d
        for h in hidden:
            layers += [torch.nn.Linear(prev, h), torch.nn.GELU(), torch.nn.Dropout(drop)]
            prev = h
        layers += [torch.nn.Linear(prev, 2)]
        self.net = torch.nn.Sequential(*layers)

    def forward(self, x):
        o = self.net(x)
        return o[:, 0], o[:, 1]


def train_torch_model(model, Xtr_args, ytr, Xva_args, yva, epochs=10, bs=8192, lr=3e-3, wd=1e-4, hinge_w=0.1, seed=0):
    torch.manual_seed(seed)
    logscale = torch.nn.Parameter(torch.tensor(0.0)); off = torch.nn.Parameter(torch.tensor(0.0))
    opt = torch.optim.AdamW(list(model.parameters()) + [logscale, off], lr=lr, weight_decay=wd)
    yt = torch.tensor(ytr, dtype=torch.float32)
    n = len(yt)
    best = dict(auc=-1.0)
    for ep in range(epochs):
        model.train()
        perm = torch.randperm(n)
        for s0 in range(0, n, bs):
            idx = perm[s0:s0 + bs]
            opt.zero_grad()
            re, im = model(*[a[idx] for a in Xtr_args])
            loss = loss_fn(re, im, yt[idx], logscale, off, hinge_w)
            loss.backward(); opt.step()
        model.eval()
        with torch.no_grad():
            re, im = model(*Xva_args)
        s = ((re + im) / SQ2).numpy()
        auc = float(roc_auc_score(yva, s))
        if auc > best['auc']:
            best = dict(auc=auc, epoch=ep, re=re.numpy(), im=im.numpy(), s=s,
                        state={k: v.detach().clone() for k, v in model.state_dict().items()})
    return best


def main():
    import argparse
    ap = argparse.ArgumentParser()
    ap.add_argument('--tag', default='wd_real')
    ap.add_argument('--shuffle', type=int, default=0)
    ap.add_argument('--seed', type=int, default=0)
    ap.add_argument('--skip-nl1', type=int, default=0)
    a = ap.parse_args()

    b = pd.read_parquet(D + 'wikidata_splits.parquet', columns=['qid', 'y', 'wd_split', 'dob', 'birth_year', 'country'])
    tr = np.load(D + 'wd_train_500k_idx.npy')
    va = np.where(b.wd_split.values == 'wd_val')[0]
    y_all = b.y.values.astype(np.float32)
    if a.shuffle:
        rng = np.random.default_rng(a.seed)
        pool = np.where(np.isin(b.wd_split.values, ['wd_train', 'wd_val']))[0]
        y_all = y_all.copy(); y_all[pool] = y_all[rng.permutation(pool)]

    # 1. NL1: Differentiable canonical Track B
    if not a.skip_nl1:
        run_nl1_trackb_tuned(b, tr, va, y_all, a.tag, shuffle=a.shuffle, seed=a.seed)

    # Load raw longitudes (500k x 10 float32 = 20 MB!)
    e = np.load(D + 'wd_eph.npz', allow_pickle=True)
    L_tr = torch.from_numpy(e['L'][tr].astype(np.float32))
    L_va = torch.from_numpy(e['L'][va].astype(np.float32))
    dist_tr = e['dist'][tr].astype(np.float32); dist_va = e['dist'][va].astype(np.float32)
    del e; gc.collect()

    # 2. NL2: Per-body complex weights with nonlinear phase warps
    t0 = time.time()
    m2 = PhaseWarpPhasor(10)
    res2 = train_torch_model(m2, [L_tr], y_all[tr], [L_va], y_all[va], epochs=12, lr=5e-3, wd=1e-4, hinge_w=0.1, seed=a.seed)
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=a.tag, variant='NL2_body_phasewarp',
               groups='raw_longitudes_phasewarp', n_features=10, l2=1e-4, hinge=0.1, cv_auc='', cv_sd='',
               val_auc=round(res2['auc'], 5), shuffle=a.shuffle, seed=a.seed, kind='nonlinear_phasor', n_train=len(tr), epoch=res2['epoch'])
    log_variant(row)
    np.savez(D + f'runs/{a.tag}_NL2_body_phasewarp_val.npz', re=res2['re'], im=res2['im'], y=y_all[va])
    torch.save(dict(state=res2['state'], kind='NL2_body_phasewarp'), D + f'runs/{a.tag}_NL2_body_phasewarp.pt')
    print(f'NL2_body_phasewarp: val_auc={res2["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)

    # 3. NL3: Multi-harmonic phasor sum (k=1..4) + pairwise aspect phase modulations
    t0 = time.time()
    m3 = MultiHarmAspectPhasor(10, K=4)
    res3 = train_torch_model(m3, [L_tr], y_all[tr], [L_va], y_all[va], epochs=12, lr=5e-3, wd=1e-4, hinge_w=0.1, seed=a.seed)
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=a.tag, variant='NL3_multiharm_phasor',
               groups='multiharm_k4+aspect_phase', n_features=10, l2=1e-4, hinge=0.1, cv_auc='', cv_sd='',
               val_auc=round(res3['auc'], 5), shuffle=a.shuffle, seed=a.seed, kind='nonlinear_phasor', n_train=len(tr), epoch=res3['epoch'])
    log_variant(row)
    np.savez(D + f'runs/{a.tag}_NL3_multiharm_phasor_val.npz', re=res3['re'], im=res3['im'], y=y_all[va])
    torch.save(dict(state=res3['state'], kind='NL3_multiharm_phasor'), D + f'runs/{a.tag}_NL3_multiharm_phasor.pt')
    print(f'NL3_multiharm_phasor: val_auc={res3["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)

    # 4. NL4: Per-day-number & per-Sun-sign learned 2D rotations
    t0 = time.time()
    dob = pd.to_datetime(b.dob)
    day_idx_all = ((dob.dt.day.values - 1) % 9).astype(np.int64)
    sun_idx_tr = (np.floor(L_tr.numpy()[:, 0] / (np.pi / 6)).astype(np.int64) % 12)
    sun_idx_va = (np.floor(L_va.numpy()[:, 0] / (np.pi / 6)).astype(np.int64) % 12)
    Xtr4, Xva4, mu4, sd4 = load_subset(['canon', 'body', 'harm', 'aspect'], tr, va)
    m4 = RegionRotPhasor(Xtr4.shape[1])
    res4 = train_torch_model(m4, [torch.from_numpy(Xtr4), torch.tensor(day_idx_all[tr]), torch.tensor(sun_idx_tr)],
                             y_all[tr],
                             [torch.from_numpy(Xva4), torch.tensor(day_idx_all[va]), torch.tensor(sun_idx_va)],
                             y_all[va], epochs=10, lr=3e-3, wd=1e-4, hinge_w=0.1, seed=a.seed)
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=a.tag, variant='NL4_region_rotations',
               groups='canon+body+harm+aspect+day_sun_rot', n_features=Xtr4.shape[1], l2=1e-4, hinge=0.1, cv_auc='', cv_sd='',
               val_auc=round(res4['auc'], 5), shuffle=a.shuffle, seed=a.seed, kind='region_rot', n_train=len(tr), epoch=res4['epoch'])
    log_variant(row)
    np.savez(D + f'runs/{a.tag}_NL4_region_rotations_val.npz', re=res4['re'], im=res4['im'], y=y_all[va])
    torch.save(dict(state=res4['state'], mu=mu4, sd=sd4, groups=['canon', 'body', 'harm', 'aspect'], kind='NL4_region_rotations'),
               D + f'runs/{a.tag}_NL4_region_rotations.pt')
    print(f'NL4_region_rotations: val_auc={res4["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)
    del Xtr4, Xva4; gc.collect()

    # 5. NL5: Small MLP over phasor components -> 2D (Re, Im)
    t0 = time.time()
    g5 = ['canon', 'body', 'harm', 'aspect', 'retro', 'moonphase', 'nodes_eclipse', 'numerology']
    Xtr5, Xva5, mu5, sd5 = load_subset(g5, tr, va)
    best5 = None
    for wd in [1e-4, 1e-3]:
        m5 = MLPPhasor(Xtr5.shape[1], hidden=(128, 64), drop=0.15)
        r5 = train_torch_model(m5, [torch.from_numpy(Xtr5)], y_all[tr], [torch.from_numpy(Xva5)], y_all[va],
                               epochs=10, lr=2e-3, wd=wd, hinge_w=0.1, seed=a.seed)
        if best5 is None or r5['auc'] > best5[0]['auc']: best5 = (r5, wd)
    r5, wd5 = best5
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=a.tag, variant='NL5_mlp_phasor',
               groups='+'.join(g5), n_features=Xtr5.shape[1], l2=wd5, hinge=0.1, cv_auc='', cv_sd='',
               val_auc=round(r5['auc'], 5), shuffle=a.shuffle, seed=a.seed, kind='mlp', n_train=len(tr), epoch=r5['epoch'])
    log_variant(row)
    np.savez(D + f'runs/{a.tag}_NL5_mlp_phasor_val.npz', re=r5['re'], im=r5['im'], y=y_all[va])
    torch.save(dict(state=r5['state'], mu=mu5, sd=sd5, groups=g5, hidden=(128, 64), kind='NL5_mlp_phasor'),
               D + f'runs/{a.tag}_NL5_mlp_phasor.pt')
    print(f'NL5_mlp_phasor: val_auc={r5["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)
    del Xtr5, Xva5; gc.collect()

    # 6. NL6: Random Fourier Features (GP / RBF kernel approximation over ecliptic longitudes) -> 2D (Re, Im)
    t0 = time.time()
    rng_rff = np.random.default_rng(12345)
    Etr = np.concatenate([np.cos(L_tr.numpy()), np.sin(L_tr.numpy())], 1)
    Eva = np.concatenate([np.cos(L_va.numpy()), np.sin(L_va.numpy())], 1)
    n_rff = 512
    # multiscale RBF bandwidths
    W_rff = np.concatenate([rng_rff.normal(0, s, size=(20, n_rff // 4)) for s in [0.25, 0.5, 1.0, 2.0]], 1).astype(np.float32)
    b_rff = rng_rff.uniform(0, 2 * np.pi, size=(n_rff,)).astype(np.float32)
    Rtr = (math.sqrt(2.0 / n_rff) * np.cos(Etr @ W_rff + b_rff)).astype(np.float32)
    Rva = (math.sqrt(2.0 / n_rff) * np.cos(Eva @ W_rff + b_rff)).astype(np.float32)
    from wd_arch_part1 import LinearPhasor
    m6 = LinearPhasor(n_rff)
    res6 = train_torch_model(m6, [torch.from_numpy(Rtr)], y_all[tr], [torch.from_numpy(Rva)], y_all[va],
                             epochs=8, lr=3e-3, wd=1e-4, hinge_w=0.1, seed=a.seed)
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=a.tag, variant='NL6_fourier_rff',
               groups='rff_512_ecliptic_longitudes', n_features=n_rff, l2=1e-4, hinge=0.1, cv_auc='', cv_sd='',
               val_auc=round(res6['auc'], 5), shuffle=a.shuffle, seed=a.seed, kind='rff_gp', n_train=len(tr), epoch=res6['epoch'])
    log_variant(row)
    np.savez(D + f'runs/{a.tag}_NL6_fourier_rff_val.npz', re=res6['re'], im=res6['im'], y=y_all[va])
    torch.save(dict(state=res6['state'], W_rff=W_rff, b_rff=b_rff, kind='NL6_fourier_rff'), D + f'runs/{a.tag}_NL6_fourier_rff.pt')
    print(f'NL6_fourier_rff: val_auc={res6["auc"]:.5f} ({time.time()-t0:.1f}s)', flush=True)
    del Etr, Eva, Rtr, Rva; gc.collect()

    # 7. NL7: LightGBM on raw longitudes + distances + retro + moonphase + nodes + day/month (birth-date-only GBDT)
    t0 = time.time()
    X_aux_tr, X_aux_va, _, _ = load_subset(['retro', 'moonphase', 'nodes_eclipse'], tr, va)
    dom_tr = dob.dt.day.values[tr].astype(np.float32)[:, None]; dom_va = dob.dt.day.values[va].astype(np.float32)[:, None]
    mon_tr = dob.dt.month.values[tr].astype(np.float32)[:, None]; mon_va = dob.dt.month.values[va].astype(np.float32)[:, None]
    doy_tr = dob.dt.dayofyear.values[tr].astype(np.float32)[:, None]; doy_va = dob.dt.dayofyear.values[va].astype(np.float32)[:, None]
    Gtr = np.concatenate([np.cos(L_tr.numpy()), np.sin(L_tr.numpy()), dist_tr, X_aux_tr, dom_tr, mon_tr, doy_tr], 1)
    Gva = np.concatenate([np.cos(L_va.numpy()), np.sin(L_va.numpy()), dist_va, X_aux_va, dom_va, mon_va, doy_va], 1)
    best7 = None
    for nl in [15, 63]:
        clf = lgb.LGBMClassifier(n_estimators=500, num_leaves=nl, learning_rate=0.05, subsample=0.8, subsample_freq=1,
                                 colsample_bytree=0.8, min_child_samples=100, random_state=a.seed, n_jobs=4, verbose=-1)
        clf.fit(Gtr, y_all[tr], eval_set=[(Gva, y_all[va])], eval_metric='auc',
                callbacks=[lgb.early_stopping(40, verbose=False)])
        margin = clf.predict(Gva, raw_score=True).astype(np.float32)
        auc = float(roc_auc_score(y_all[va], margin))
        if best7 is None or auc > best7[0]: best7 = (auc, nl, margin, clf)
    auc7, nl7, margin7, clf7 = best7
    re7 = margin7 / SQ2; im7 = margin7 / SQ2
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=a.tag, variant='NL7_lgbm_astro',
               groups='raw_lon+dist+retro+moon+nodes+date', n_features=Gtr.shape[1], l2=nl7, hinge=0.0, cv_auc='', cv_sd='',
               val_auc=round(auc7, 5), shuffle=a.shuffle, seed=a.seed, kind='lgbm', n_train=len(tr), epoch=clf7.best_iteration_)
    log_variant(row)
    np.savez(D + f'runs/{a.tag}_NL7_lgbm_astro_val.npz', re=re7, im=im7, y=y_all[va])
    clf7.booster_.save_model(D + f'runs/{a.tag}_NL7_lgbm_astro.txt')
    print(f'NL7_lgbm_astro: val_auc={auc7:.5f} (nl={nl7}, iter={clf7.best_iteration_}, {time.time()-t0:.1f}s)', flush=True)

    # 8. NL8: LightGBM adding birth year + country code (interaction check)
    t0 = time.time()
    yr_tr = b.birth_year.values[tr].astype(np.float32)[:, None]; yr_va = b.birth_year.values[va].astype(np.float32)[:, None]
    cty_cat = pd.Categorical(b.country.values).codes.astype(np.float32)
    Gtr8 = np.concatenate([Gtr, yr_tr, cty_cat[tr][:, None]], 1)
    Gva8 = np.concatenate([Gva, yr_va, cty_cat[va][:, None]], 1)
    clf8 = lgb.LGBMClassifier(n_estimators=500, num_leaves=63, learning_rate=0.05, subsample=0.8, subsample_freq=1,
                              colsample_bytree=0.8, min_child_samples=100, random_state=a.seed, n_jobs=4, verbose=-1)
    clf8.fit(Gtr8, y_all[tr], eval_set=[(Gva8, y_all[va])], eval_metric='auc',
             callbacks=[lgb.early_stopping(40, verbose=False)])
    margin8 = clf8.predict(Gva8, raw_score=True).astype(np.float32)
    auc8 = float(roc_auc_score(y_all[va], margin8))
    row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=a.tag, variant='NL8_lgbm_astro_year_cty',
               groups='raw_lon+dist+retro+moon+nodes+date+year+cty', n_features=Gtr8.shape[1], l2=63, hinge=0.0, cv_auc='', cv_sd='',
               val_auc=round(auc8, 5), shuffle=a.shuffle, seed=a.seed, kind='lgbm', n_train=len(tr), epoch=clf8.best_iteration_)
    log_variant(row)
    np.savez(D + f'runs/{a.tag}_NL8_lgbm_astro_year_cty_val.npz', re=margin8 / SQ2, im=margin8 / SQ2, y=y_all[va])
    clf8.booster_.save_model(D + f'runs/{a.tag}_NL8_lgbm_astro_year_cty.txt')
    print(f'NL8_lgbm_astro_year_cty: val_auc={auc8:.5f} (iter={clf8.best_iteration_}, {time.time()-t0:.1f}s)', flush=True)
    print('PART2_DONE', flush=True)


if __name__ == '__main__':
    main()
