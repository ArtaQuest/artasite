#!/usr/bin/env python3
"""Frozen-embedding multinomial logistic regression baselines for all heads, both datasets.

Usage: frozen_eval_present.py {new|old}
Every head keeps only classes with >= 30 training people and >= 10 test people; other labels are masked.
Predictors: embeddings (PCA-256 fit on train), first name (top-500 one-hot), birth year (spline),
birth year + month, gender label (occupation leakage check), majority class.
Heads: gender (new only), season_hemi (primary), season_north (no flip), daynum, sun_sid, sid_moon ... sid_pluto, sid_rahu,
lifepath, occupation (top normalized occupations with >= ~100 people; others masked).
C chosen on the validation split by balanced accuracy; refit on train+val; scored on test.
Permutation p: test labels permuted, predictions fixed (2000 permutations).
Bootstrap 95% CI: stratified by true class, 2000 resamples. BH q across predictors within each head.
"""
import sys, json, time, os, unicodedata, warnings
warnings.filterwarnings('ignore')
import numpy as np, pandas as pd
from sklearn.linear_model import LogisticRegression
from sklearn.preprocessing import StandardScaler, SplineTransformer
from sklearn.decomposition import PCA
from sklearn.metrics import f1_score

WHICH = sys.argv[1]
OUT = '/workspace/gender_fb/season_astro/'
SEED = 20270101
C_GRID = [0.0003, 0.001, 0.003, 0.01, 0.03, 0.1, 0.3]
NPERM = 2000
NBOOT = 2000
PCA_DIM = 256
THREADS_NOTE = ''
t0 = time.time()
def log(*a): print(f'[{time.time()-t0:7.1f}s]', *a, flush=True)

def fold(s):
    s = str(s).replace('\u0130', 'I').replace('\u0131', 'i')
    return ''.join(c for c in unicodedata.normalize('NFKD', s) if not unicodedata.combining(c)).lower().strip()

# ---------------- data ----------------
if WHICH == 'new':
    P = pd.read_csv(OUT + 'snapshot_present/clean_people.csv')
    L = pd.read_csv(OUT + 'labels_present_bodies.csv')
    df = P.merge(L, on='slug', how='left', suffixes=('', '_l'))
    df['pid'] = df.slug
    df['name'] = df.given_name.map(fold)
    frozen = '/workspace/gender_fb/clean/frozen_test_ids.csv'
    split_note = 'v3 person-level split from clean_people.csv (balanced by gender and age band)'
    if os.path.exists(frozen):
        ft = pd.read_csv(frozen)
        col = 'slug' if 'slug' in ft.columns else ft.columns[0]
        ids = set(ft[col].astype(str))
        # frozen test ids become the test set; people previously in test but not frozen go to train
        df['split'] = np.where(df.slug.astype(str).isin(ids), 'test', np.where(df.split == 'test', 'train', df.split))
        split_note = f'frozen test ids from {frozen} ({len(ids)} ids)'
    embs = {}
    z = np.load(OUT + 'snapshot_present/arcface_person_embs.npz', allow_pickle=True)
    m = {str(s): i for i, s in enumerate(z['slugs'])}
    embs['ArcFace (buffalo_l)'] = z['embs'][[m[s] for s in df.slug]]
    sp = OUT + 'emb_new/siglip2_person_embs_present.npz'
    if os.path.exists(sp):
        z = np.load(sp, allow_pickle=True)
        m = {str(s): i for i, s in enumerate(z['slugs'])}
        ok = df.slug.map(lambda s: s in m).values
        X = np.zeros((len(df), z['embs'].shape[1]), np.float32)
        X[ok] = z['embs'][[m[s] for s in df.slug[ok]]]
        embs['SigLIP2 ViT-B/16'] = X
        log('siglip coverage', ok.mean())
    cp = OUT + 'emb_new/convnextv2_person_embs_present.npz'
    if os.path.exists(cp):
        z = np.load(cp, allow_pickle=True)
        m = {str(s): i for i, s in enumerate(z['slugs'])}
        X = np.stack([z['embs'][m[s]] if s in m else np.zeros(z['embs'].shape[1], np.float32) for s in df.slug])
        embs['ConvNeXt-V2'] = X
else:
    b = pd.read_pickle('/workspace/cp_work/clean/people_base.pkl').reset_index(drop=True)
    cpo = pd.read_csv('/workspace/cp_work/clean/clean_people.csv')
    cpo = cpo[cpo.keep_final.astype(str) == 'True']
    df = b.merge(cpo[['person_id', 'split']].rename(columns={'split': 'split_c'}), left_on='pid', right_on='person_id', how='inner').reset_index(drop=True)
    df['split'] = df.split_c
    L = pd.read_csv(OUT + 'labels_old_female_bodies.csv')
    assert (df.pid.values == L.pid.values).all()
    for c in L.columns:
        if c != 'pid':
            df[c] = L[c].values
    df['name'] = df.matched_ascii_names.fillna('').map(fold)
    df['label'] = 'F'
    split_note = 'existing person-level train/val/test split of the cleaned female set'
    C = '/workspace/cp_work/day_number_scan_cache/'
    embs = {'buffalo_l': np.load(C + 'face_buffalo_l.npy'), 'SigLIP2 SO400M': np.load(C + 'image_siglip2-so400m.npy')}

split = df.split.values
tr, va, te = split == 'train', split == 'val', split == 'test'
tv = tr | va
has_dob = df.season_north.notna().values
log(WHICH, len(df), 'train/val/test', tr.sum(), va.sum(), te.sum(), 'missing dob', (~has_dob).sum(), split_note)

# ---------------- features ----------------
def pca_feats(X):
    sc = StandardScaler().fit(X[tr])
    A = sc.transform(X[tr]).astype(np.float32)
    p = PCA(n_components=min(PCA_DIM, A.shape[1], A.shape[0] - 1), svd_solver='randomized', random_state=SEED).fit(A)
    return p.transform(sc.transform(X)).astype(np.float64)

feats = {k: pca_feats(v) for k, v in embs.items()}
log('pca done')
counts = df.name[tr].value_counts()
top = list(counts.index[:500]); nix = {n: i for i, n in enumerate(top)}
Xn = np.zeros((len(df), len(top) + 1))
for i, n in enumerate(df.name):
    Xn[i, nix.get(n, len(top))] = 1.0
year = df.birth_year.fillna(df.birth_year[tr].median()).values.astype(float)
mu, sd = year[tr].mean(), year[tr].std()
spl = SplineTransformer(n_knots=6, degree=3).fit(((year[tr] - mu) / sd)[:, None])
Xy = spl.transform(((year - mu) / sd)[:, None])
mon = df.birth_month.fillna(0).values.astype(int)
Xm = np.zeros((len(df), 13)); Xm[np.arange(len(df)), np.where(mon == 0, 12, mon - 1)] = 1.0
feats['First name (top 500)'] = Xn
feats['Birth year'] = Xy
feats['Birth year + month'] = np.hstack([Xy, Xm])
day = df.birth_day.fillna(0).values.astype(int)
Xd = np.zeros((len(df), 32)); Xd[np.arange(len(df)), day] = 1.0
feats['Birth year + month + day'] = np.hstack([Xy, Xm, Xd])
if WHICH == 'new':
    g = (df.label.values == 'M').astype(int)
    feats['Gender label'] = np.stack([g, 1 - g], 1).astype(float)

# ---------------- heads ----------------
HEADS = {}
if WHICH == 'new':
    HEADS['gender'] = ((df.label.values == 'M').astype(float), 2, np.ones(len(df), bool))
for h, K in [('season_hemi', 4), ('season_north', 4), ('daynum', 9), ('sun_sid', 12), ('lifepath', 9)] + [(f'sid_{b}', 12) for b in ['moon', 'mercury', 'venus', 'mars', 'jupiter', 'saturn', 'uranus', 'neptune', 'pluto', 'rahu']]:
    HEADS[h] = (df[h].values.astype(float), K, has_dob)
occ = df.occupation.fillna('').values
oc_counts = pd.Series(occ[tv & (occ != '')]).value_counts()
occ_classes = [c for c in oc_counts.index if oc_counts[c] >= 100][:20]
if len(occ_classes) < 5:
    occ_classes = list(oc_counts.index[:10])
oix = {c: i for i, c in enumerate(occ_classes)}
yo = np.array([oix.get(o, -1) for o in occ], float)
HEADS['occupation'] = (yo, len(occ_classes), yo >= 0)
log('occupation classes', occ_classes, 'coverage', float((yo >= 0).mean()))

def bacc(yt, yp, K):
    cm = np.bincount(K * yt + yp, minlength=K * K).reshape(K, K)
    present = cm.sum(1) > 0
    return float(np.mean(np.diag(cm)[present] / cm.sum(1)[present]))

def fit(X, y, C):
    return LogisticRegression(C=C, class_weight='balanced', solver='lbfgs', max_iter=2000).fit(X, y)

SIGNS = ['Aries','Taurus','Gemini','Cancer','Leo','Virgo','Libra','Scorpio','Sagittarius','Capricorn','Aquarius','Pisces']
def class_name(h, c):
    if h == 'gender': return ['F','M'][c]
    if h.startswith('season'): return ['spring','summer','autumn','winter'][c]
    if h in ('daynum','lifepath'): return str(c + 1)
    if h == 'occupation': return str(occ_classes[c])
    return SIGNS[c]

class_maps = {}
for h, (y, K, valid) in list(HEADS.items()):
    valid = np.asarray(valid, bool) & ~np.isnan(y) & (np.nan_to_num(y, nan=-1) >= 0)
    original = np.where(valid, y, -1).astype(int)
    counts = {sp: np.bincount(original[valid & (split == sp)], minlength=K) for sp in ['train','val','test']}
    keep = [c for c in range(K) if counts['train'][c] >= 30 and counts['test'][c] >= 10]
    mapped = np.full(len(y), -1.0)
    for j, c in enumerate(keep):
        mapped[valid & (original == c)] = j
    newvalid = mapped >= 0
    class_maps[h] = dict(original_K=int(K), K_present=len(keep), original_ids=keep,
                         names=[class_name(h,c) for c in keep],
                         counts={sp:[int(counts[sp][c]) for c in keep] for sp in counts},
                         dropped=[dict(id=int(c),name=class_name(h,c),train=int(counts['train'][c]),
                                       val=int(counts['val'][c]),test=int(counts['test'][c]))
                                  for c in range(K) if c not in keep],
                         masked={sp:int((valid & ~newvalid & (split == sp)).sum()) for sp in counts})
    HEADS[h] = (mapped, len(keep), newvalid)

def score(yt, pred, K, rng):
    b = bacc(yt, pred, K)
    draws = np.zeros(NBOOT)
    classes = [c for c in range(K) if (yt == c).any()]
    for c in classes:
        msk = yt == c
        draws += rng.binomial(int(msk.sum()), float((pred[msk] == c).mean()), NBOOT) / msk.sum()
    draws /= len(classes)
    # Vectorized permutation test, in chunks.
    ge = 0
    cls = np.array(classes)
    counts = np.array([(yt == c).sum() for c in classes], dtype=float)
    for start in range(0, NPERM, 100):
        n = min(100, NPERM - start)
        vals = np.zeros((n, len(cls)))
        for j in range(n):
            yp = rng.permutation(yt)
            correct = yp == pred
            hit = np.bincount(yp[correct], minlength=K)
            vals[j] = hit[cls] / counts
        ge += int((vals.mean(1) >= b - 1e-12).sum())
    return dict(balanced_accuracy=b, ci95=[float(np.percentile(draws, 2.5)), float(np.percentile(draws, 97.5))],
                macro_f1=float(f1_score(yt, pred, average='macro')), accuracy=float((yt == pred).mean()),
                p_perm=(1 + ge) / (1 + NPERM),
                confusion=np.bincount(K * yt + pred, minlength=K * K).reshape(K, K).tolist(),
                pred_share=[float((pred == c).mean()) for c in range(K)])

results = dict(dataset=WHICH, split_note=split_note, n=int(len(df)),
               splits=dict(train=int(tr.sum()), val=int(va.sum()), test=int(te.sum())),
               occupation_classes=occ_classes, heads={})
rng = np.random.default_rng(SEED)
preds_store = {}
for h, (y, K, valid) in HEADS.items():
    yv = np.where(valid, y, 0).astype(int)
    res = []
    trh, vah, teh = tr & valid, va & valid, te & valid
    tvh = trh | vah
    maj = int(np.bincount(yv[trh], minlength=K).argmax())
    r = score(yv[teh], np.full(teh.sum(), maj), K, rng)
    r.update(predictor='Majority class', C=None)
    res.append(r)
    for pname, X in feats.items():
        if os.environ.get('MH_EVAL_PREDICTORS') and pname not in os.environ['MH_EVAL_PREDICTORS'].split('|'):
            continue
        best = None
        for C in C_GRID:
            mdl = fit(X[trh], yv[trh], C)
            s = bacc(yv[vah], mdl.predict(X[vah]), K)
            if best is None or s > best[1]:
                best = (C, s)
        mdl = fit(X[tvh], yv[tvh], best[0])
        pred = mdl.predict(X[teh]).astype(int)
        r = score(yv[teh], pred, K, rng)
        r.update(predictor=pname, C=best[0], val_balanced_accuracy=best[1])
        if WHICH == 'new' and h != 'gender':
            r['by_gender'] = {}
            for gl in ['M', 'F']:
                gm = (df.label.values[teh] == gl)
                if gm.sum() > 0:
                    r['by_gender'][gl] = dict(n=int(gm.sum()), balanced_accuracy=bacc(yv[teh][gm], pred[gm], K))
        res.append(r)
        preds_store[f'{h}|{pname}'] = pred
        log(h, pname, 'C', best[0], 'bacc %.4f' % r['balanced_accuracy'], 'p %.4f' % r['p_perm'])
    yr = df.birth_year.fillna(-1).astype(int).astype(str)
    keys = [('Birth year lookup', yr),
            ('Birth year + month lookup', yr + '-' + df.birth_month.fillna(0).astype(int).astype(str)),
            ('Full date lookup', df.dob.fillna('').astype(str))]
    for pname, key in keys:
        kv = key.values
        tab = pd.DataFrame({'k': kv[tvh], 'y': yv[tvh]}).groupby('k').y.agg(lambda z: z.value_counts().index[0])
        fallback = int(np.bincount(yv[tvh], minlength=K).argmax())
        pred = pd.Series(kv[teh]).map(tab).fillna(fallback).astype(int).values
        r = score(yv[teh], pred, K, rng)
        r.update(predictor=pname, C=None)
        res.append(r)
        preds_store[f'{h}|{pname}'] = pred
    # BH across predictors (excluding majority)
    idx = [i for i, r in enumerate(res) if r['predictor'] != 'Majority class']
    ps = np.array([res[i]['p_perm'] for i in idx]); order = np.argsort(ps); m = len(ps)
    q = np.empty(m); prev = 1.0
    for rank in range(m - 1, -1, -1):
        i = order[rank]
        prev = min(prev, ps[i] * m / (rank + 1)); q[i] = prev
    for j, i in enumerate(idx):
        res[i]['q_bh'] = float(q[j])
    results['heads'][h] = dict(K=K, chance=1.0 / K, n_test=int(teh.sum()),
                               test_class_counts=np.bincount(yv[teh], minlength=K).tolist(), predictors=res, class_map=class_maps[h])
    with open(OUT + f'frozen_{WHICH}_present.json', 'w') as f:
        json.dump(results, f, indent=1, default=float)
results['runtime_sec'] = round(time.time() - t0, 1)
with open(OUT + f'frozen_{WHICH}_present.json', 'w') as f:
    json.dump(results, f, indent=1, default=float)
np.savez(OUT + f'frozen_{WHICH}_present_test_preds.npz', **preds_store)
log('done')
