#!/usr/bin/env python3
"""Memory-safe (<3 GB RSS) Wikidata architecture search — Part 1:
Date numerology (W08), Name numerology (SEPARATE), Baselines, Gravity (p=1, p=2, p=1..3, convex nonneg).
All models use diagonal readout s = (Re + Im)/sqrt(2), male top-right, female bottom-left.
Strict lock: wd_test is NEVER loaded or evaluated here.
"""
import os, sys, json, time, csv, math, gc
import numpy as np, pandas as pd, torch
from scipy.optimize import minimize
from sklearn.metrics import roc_auc_score

D = '/workspace/gender_fb/phasor_gender/'
FE = D + 'wd_feat/'
SQ2 = math.sqrt(2.0)
torch.set_num_threads(4)
torch.set_default_dtype(torch.float32)


def get_indices(b, max_train=500_000, seed=42):
    """Return stratified 50/50 train indices (up to max_train) and full val indices. Never touches wd_test."""
    split = b.wd_split.values
    tr = np.where(split == 'wd_train')[0]
    va = np.where(split == 'wd_val')[0]
    if max_train and len(tr) > max_train:
        rng = np.random.default_rng(seed)
        y = b.y.values
        m_idx = tr[y[tr] == 1]
        f_idx = tr[y[tr] == 0]
        half = min(max_train // 2, len(m_idx), len(f_idx))
        tr = np.sort(np.concatenate([rng.choice(m_idx, half, replace=False), rng.choice(f_idx, half, replace=False)]))
    return tr, va


def load_subset(groups, tr, va):
    """Load only tr and va rows from mmap'd float32 files; standardize in-place using tr stats."""
    arrs = [np.load(FE + g + '.npy', mmap_mode='r') for g in groups]
    d = sum(a.shape[1] for a in arrs)
    Xtr = np.empty((len(tr), d), np.float32)
    Xva = np.empty((len(va), d), np.float32)
    c = 0
    for a in arrs:
        w = a.shape[1]
        # chunked copy to keep peak RAM tiny
        for s0 in range(0, len(tr), 100_000):
            Xtr[s0:s0 + 100_000, c:c + w] = a[tr[s0:s0 + 100_000]]
        Xva[:, c:c + w] = a[va]
        c += w
    del arrs
    sm = np.zeros(d, np.float64); sm2 = np.zeros(d, np.float64)
    for s0 in range(0, len(tr), 100_000):
        blk = Xtr[s0:s0 + 100_000].astype(np.float64)
        sm += blk.sum(0); sm2 += (blk * blk).sum(0)
    mu = (sm / len(tr)).astype(np.float32)
    sd = np.sqrt(np.maximum(sm2 / len(tr) - (sm / len(tr)) ** 2, 0.0)).astype(np.float32)
    sd[sd < 1e-8] = 1.0
    Xtr -= mu; Xtr /= sd
    Xva -= mu; Xva /= sd
    return Xtr, Xva, mu, sd


class LinearPhasor(torch.nn.Module):
    def __init__(self, d):
        super().__init__()
        self.a = torch.nn.Linear(d, 1); self.b = torch.nn.Linear(d, 1)
    def forward(self, x):
        return self.a(x)[:, 0], self.b(x)[:, 0]


def loss_fn(re, im, y, logscale, off, hinge_w, margin=0.05):
    s = (re + im) / SQ2
    loss = torch.nn.functional.binary_cross_entropy_with_logits(torch.exp(logscale) * (s - off), y)
    if hinge_w > 0:
        sgn = 2.0 * y - 1.0
        loss = loss + hinge_w * (torch.relu(margin - sgn * re) + torch.relu(margin - sgn * im)).mean()
    return loss


def train_linear(Xtr, ytr, Xva, yva, l2=1e-5, hinge_w=0.0, epochs=6, bs=8192, lr=3e-3, seed=0):
    torch.manual_seed(seed)
    d = Xtr.shape[1]
    model = LinearPhasor(d)
    logscale = torch.nn.Parameter(torch.tensor(0.0)); off = torch.nn.Parameter(torch.tensor(0.0))
    opt = torch.optim.AdamW(list(model.parameters()) + [logscale, off], lr=lr, weight_decay=0.0)
    Xt = torch.from_numpy(Xtr); yt = torch.tensor(ytr, dtype=torch.float32)
    Xv = torch.from_numpy(Xva)
    n = len(yt)
    best = dict(auc=-1.0)
    for ep in range(epochs):
        model.train()
        perm = torch.randperm(n)
        for s0 in range(0, n, bs):
            idx = perm[s0:s0 + bs]
            opt.zero_grad()
            re, im = model(Xt[idx])
            loss = loss_fn(re, im, yt[idx], logscale, off, hinge_w)
            loss = loss + l2 * (model.a.weight.pow(2).sum() + model.b.weight.pow(2).sum())
            loss.backward(); opt.step()
        model.eval()
        with torch.no_grad():
            re, im = model(Xv)
        s = ((re + im) / SQ2).numpy()
        auc = float(roc_auc_score(yva, s))
        if auc > best['auc']:
            best = dict(auc=auc, epoch=ep, re=re.numpy(), im=im.numpy(), s=s,
                        state={k: v.clone() for k, v in model.state_dict().items()})
    return best


def run_convex_gravity(tr, va, ytr, yva, tag, shuffle=0, seed=0):
    """Convex logistic regression with non-negative learned body masses m_b >= 0 on p=1 and p=2 gravity phasors.
    Diagonal projection of gravity vector b: g_b * (cos L_b + sin L_b)/sqrt(2).
    """
    results = []
    for p_pow, gname in [(1, 'grav1'), (2, 'grav2')]:
        G = np.load(FE + gname + '.npy', mmap_mode='r')
        Gtr = G[tr].astype(np.float64); Gva = G[va].astype(np.float64)
        # G has [cos, sin] interleaved for 10 bodies -> diagonal projection per body = (cos + sin)/sqrt(2)
        Dtr = (Gtr[:, 0::2] + Gtr[:, 1::2]) / SQ2
        Dva = (Gva[:, 0::2] + Gva[:, 1::2]) / SQ2
        # standardize scale per body for numerical stability (positive scale preserves m_b >= 0)
        sd = Dtr.std(0); sd[sd < 1e-8] = 1.0
        Dtr_s = Dtr / sd; Dva_s = Dva / sd
        s_y = 2.0 * ytr - 1.0
        best = None
        for l2 in [1e-2, 1.0, 100.0, 1e4]:
            def obj(w):
                m = w[:-1]; b0 = w[-1]
                eta = s_y * (Dtr_s @ m + b0)
                loss = np.mean(np.logaddexp(0.0, -eta)) + 0.5 * (l2 / len(ytr)) * np.sum(m * m)
                g_eta = (-s_y / (1.0 + np.exp(np.clip(eta, -40, 40)))) / len(ytr)
                gm = Dtr_s.T @ g_eta + (l2 / len(ytr)) * m
                gb = g_eta.sum()
                return loss, np.concatenate([gm, [gb]])
            bounds = [(0.0, None)] * 10 + [(None, None)]
            r = minimize(obj, np.zeros(11), jac=True, method='L-BFGS-B', bounds=bounds)
            m_fit = r.x[:-1] / sd; b_fit = r.x[-1]
            re_va = Gva[:, 0::2] @ m_fit + b_fit / SQ2
            im_va = Gva[:, 1::2] @ m_fit + b_fit / SQ2
            sc = (re_va + im_va) / SQ2
            auc = float(roc_auc_score(yva, sc))
            if best is None or auc > best[0]:
                best = (auc, l2, m_fit, float(b_fit), re_va.astype(np.float32), im_va.astype(np.float32))
        auc, l2, m_fit, b_fit, re_va, im_va = best
        vname = f'G4_grav_p{p_pow}_convex_nonneg'
        row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=tag, variant=vname, groups=gname,
                   n_features=10, l2=l2, hinge=0.0, cv_auc='', cv_sd='', val_auc=round(auc, 5),
                   shuffle=shuffle, seed=seed, kind='convex_nonneg', n_train=len(tr), epoch=0)
        log_variant(row)
        np.savez(D + f'runs/{tag}_{vname}_val.npz', re=re_va, im=im_va, y=yva)
        json.dump(dict(masses=m_fit.tolist(), intercept=b_fit, l2=l2, val_auc=auc),
                  open(D + f'runs/{tag}_{vname}.json', 'w'), indent=1)
        print(json.dumps(row), flush=True)
        results.append(row)
    return results


def log_variant(row):
    path = D + 'variants_log.csv'
    # match existing header if present; append new columns cleanly
    new = not os.path.exists(path)
    fields = ['time', 'tag', 'variant', 'groups', 'n_features', 'l2', 'hinge', 'cv_auc', 'cv_sd',
              'val_auc', 'shuffle', 'seed', 'kind', 'n_train', 'epoch']
    with open(path, 'a', newline='') as fh:
        w = csv.DictWriter(fh, fieldnames=fields, extrasaction='ignore')
        if new: w.writeheader()
        w.writerow(row)


def main():
    import argparse
    ap = argparse.ArgumentParser()
    ap.add_argument('--tag', default='wd_real')
    ap.add_argument('--shuffle', type=int, default=0)
    ap.add_argument('--seed', type=int, default=0)
    ap.add_argument('--max-train', type=int, default=500_000)
    a = ap.parse_args()

    b = pd.read_parquet(D + 'wikidata_splits.parquet', columns=['qid', 'y', 'wd_split', 'birth_year'])
    tr_full = np.where(b.wd_split.values == 'wd_train')[0]
    va = np.where(b.wd_split.values == 'wd_val')[0]
    tr_500k, _ = get_indices(b, max_train=a.max_train, seed=42)
    np.save(D + 'wd_train_500k_idx.npy', tr_500k)

    y_all = b.y.values.astype(np.float32)
    if a.shuffle:
        rng = np.random.default_rng(a.seed)
        pool = np.where(np.isin(b.wd_split.values, ['wd_train', 'wd_val']))[0]
        y_all = y_all.copy(); y_all[pool] = y_all[rng.permutation(pool)]

    # Variants: (name, groups, use_full_2M)
    SPECS = [
        # Date numerology (full astro + houses + date num, and date num alone)
        ('W08_numerology', ['canon', 'body', 'harm', 'aspect', 'sign', 'sidereal', 'sid_sign', 'retro', 'moonphase', 'nodes_eclipse', 'houses', 'numerology'], False),
        ('W08b_date_num_only', ['numerology'], True),
        # Baselines / controls
        ('B_year_only', ['year'], True),
        ('B_country_only', ['country'], True),
        ('B_year_country', ['year', 'country'], True),
        ('W10_all_plus_year', ['canon', 'body', 'harm', 'aspect', 'sign', 'sidereal', 'sid_sign', 'retro', 'moonphase', 'nodes_eclipse', 'houses', 'numerology', 'year'], False),
        # Gravity models (learned complex weights)
        ('G1_grav_p1', ['grav1'], True),
        ('G2_grav_p2', ['grav2'], True),
        ('G3_grav_p123', ['canon', 'grav1', 'grav2', 'grav3'], True),
        # Name numerology (SEPARATE — names leak gender!)
        ('N1_name_num_only_LEAK', ['name_numerology'], True),
        ('W09_with_name_num_LEAK', ['canon', 'body', 'harm', 'aspect', 'sign', 'sidereal', 'sid_sign', 'retro', 'moonphase', 'nodes_eclipse', 'houses', 'numerology', 'name_numerology'], False),
    ]

    for vname, groups, use_full in SPECS:
        t0 = time.time()
        tr = tr_full if use_full else tr_500k
        Xtr, Xva, mu, sd = load_subset(groups, tr, va)
        best = None
        for l2 in [1e-5, 1e-4, 1e-3]:
            for hw in [0.0, 0.2]:
                res = train_linear(Xtr, y_all[tr], Xva, y_all[va], l2=l2, hinge_w=hw, epochs=6, seed=a.seed)
                if best is None or res['auc'] > best[0]['auc']:
                    best = (res, l2, hw)
        res, l2, hw = best
        row = dict(time=time.strftime('%Y-%m-%dT%H:%M:%S'), tag=a.tag, variant=vname, groups='+'.join(groups),
                   n_features=Xtr.shape[1], l2=l2, hinge=hw, cv_auc='', cv_sd='', val_auc=round(res['auc'], 5),
                   shuffle=a.shuffle, seed=a.seed, kind='linear', n_train=len(tr), epoch=res['epoch'])
        log_variant(row)
        np.savez(D + f'runs/{a.tag}_{vname}_val.npz', re=res['re'], im=res['im'], y=y_all[va])
        torch.save(dict(state=res['state'], mu=mu, sd=sd, groups=groups, kind='linear'),
                   D + f'runs/{a.tag}_{vname}.pt')
        print(f'{vname}: val_auc={res["auc"]:.5f} (d={Xtr.shape[1]}, n={len(tr)}, {time.time()-t0:.1f}s)', flush=True)
        del Xtr, Xva; gc.collect()

    # Convex non-negative gravity models on 500k
    run_convex_gravity(tr_500k, va, y_all[tr_500k], y_all[va], a.tag, shuffle=a.shuffle, seed=a.seed)
    print('PART1_DONE', flush=True)


if __name__ == '__main__':
    main()
