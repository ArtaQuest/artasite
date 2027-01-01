"""Year-lookup baselines: predict the majority class of the birth year (train+val), fallback = global majority.
Also year+month lookup. Reports balanced accuracy on the test split, with bootstrap CI and permutation p."""
import json, numpy as np, pandas as pd
OUT = '/workspace/gender_fb/season_astro/'
BODIES = ['moon', 'mercury', 'venus', 'mars', 'jupiter', 'saturn', 'uranus', 'neptune', 'pluto', 'rahu']
HEADS = ['season_hemi', 'season_north', 'daynum', 'sun_sid', 'lifepath'] + ['sid_' + b for b in BODIES] + ['occupation']

def bacc(yt, yp, K):
    cm = np.bincount(K * yt + yp, minlength=K * K).reshape(K, K)
    pr = cm.sum(1) > 0
    return float(np.mean(np.diag(cm)[pr] / cm.sum(1)[pr]))

def lookup(train, key_tr, y_tr, key_te, fallback):
    tab = pd.DataFrame({'k': key_tr, 'y': y_tr}).groupby('k').y.agg(lambda s: s.value_counts().index[0])
    return np.array([tab.get(k, fallback) for k in key_te])

res = {}
for which in ['new', 'old']:
    if which == 'new':
        P = pd.read_csv(OUT + 'snapshot_v4/clean_people.csv')
        L = pd.read_csv(OUT + 'labels_new_v4_bodies.csv')
        df = P[['slug', 'split', 'label']].merge(L, on='slug', how='left')
        ft = pd.read_csv('/workspace/gender_fb/clean/frozen_test_ids.csv')
        ids = set(ft.slug.astype(str)); s = df.slug.astype(str)
        df['split'] = np.where(s.isin(ids), 'test', np.where(df.split == 'test', 'train', df.split))
    else:
        b = pd.read_pickle('/workspace/cp_work/clean/people_base.pkl').reset_index(drop=True)
        cp = pd.read_csv('/workspace/cp_work/clean/clean_people.csv'); cp = cp[cp.keep_final.astype(str) == 'True']
        df = b.merge(cp[['person_id', 'split']].rename(columns={'split': 'split_c'}), left_on='pid', right_on='person_id', how='inner').reset_index(drop=True)
        df['split'] = df.split_c
        L = pd.read_csv(OUT + 'labels_old_female_bodies.csv')
        assert (df.pid.values == L.pid.values).all()
        for c in L.columns:
            if c != 'pid': df[c] = L[c].values
    occ_classes = json.load(open(OUT + f'frozen_{which}_v4.json'))['occupation_classes']
    oix = {c: i for i, c in enumerate(occ_classes)}
    df['occupation'] = df.occupation.map(lambda o: oix.get(o, np.nan) if isinstance(o, str) else np.nan)
    trv = df.split.values != 'test'; te = df.split.values == 'test'
    rng = np.random.default_rng(1)
    res[which] = {}
    for h in HEADS:
        y = df[h].values.astype(float)
        valid = ~np.isnan(y)
        K = len(occ_classes) if h == 'occupation' else (4 if h.startswith('season') else (9 if h in ('daynum', 'lifepath') else 12))
        yi = np.where(valid, y, -1).astype(int)
        a = trv & valid; b_ = te & valid
        fb = int(np.bincount(yi[a], minlength=K).argmax())
        out = {}
        for nm, key in [('year_lookup', df.birth_year.fillna(-1).astype(int).astype(str)),
                        ('year_month_lookup', df.birth_year.fillna(-1).astype(int).astype(str) + '-' + df.birth_month.fillna(0).astype(int).astype(str)),
                        ('date_lookup', df.dob.fillna('').astype(str))]:
            key = key.values
            pred = lookup(None, key[a], yi[a], key[b_], fb)
            yt = yi[b_]
            bb = bacc(yt, pred, K)
            draws = np.zeros(2000)
            cls = [c for c in range(K) if (yt == c).any()]
            for c in cls:
                m = yt == c
                draws += rng.binomial(int(m.sum()), float((pred[m] == c).mean()), 2000) / m.sum()
            draws /= len(cls)
            ge = sum(bacc(rng.permutation(yt), pred, K) >= bb - 1e-12 for _ in range(2000))
            out[nm] = dict(balanced_accuracy=bb, ci95=[float(np.percentile(draws, 2.5)), float(np.percentile(draws, 97.5))],
                           accuracy=float((yt == pred).mean()), p_perm=(1 + ge) / 2001, n_test=int(b_.sum()))
        res[which][h] = out
        print(which, h, {k: round(v['balanced_accuracy'], 4) for k, v in out.items()})
json.dump(res, open(OUT + 'lookup_baselines.json', 'w'), indent=1)
