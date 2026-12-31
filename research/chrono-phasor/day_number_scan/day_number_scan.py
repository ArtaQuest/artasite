#!/usr/bin/env python3
"""Day-number scan on the cleaned Chrono Phasor dataset.

Question: does any attribute of a person (profession, birthplace, calendar features,
name features, face or image embeddings) predict the numerology day-number class
    class = 1 + ((day_of_month - 1) mod 9)      (9 classes, chance 11.1%)?

Design
  * Discovery on the cleaned train split; confirmation of the top hits on cleaned val+test.
  * Categorical probes: Pearson chi-square, Cramer's V (plain and bias-corrected),
    permutation p-values (labels permuted within the split), BH correction across probes.
  * Embedding probes: person centroid = mean of L2-normalised per-image embeddings over the
    person's kept (clean) images. Standardise + PCA (fit on train folds only), class-balanced
    ridge regression. Discovery = 5-fold stratified CV balanced accuracy on train;
    confirmation = fit on train, balanced accuracy on val+test, bootstrap CI.
  * Day-of-month heaping: observed vs expected day counts, expectation conditional on each
    person's birth month and year (uniform over the valid days of that month).
  * Power: minimum detectable Cramer's V at 80% power, alpha 0.05 (non-central chi-square).

Only aggregates are written. No names, person ids or per-person rows are saved.
"""
import json, math, calendar, unicodedata, time, sys
import numpy as np, pandas as pd
from scipy.stats import chi2_contingency, ncx2, chi2 as chi2dist
from scipy.optimize import brentq
from sklearn.decomposition import PCA
from sklearn.linear_model import LogisticRegression
from sklearn.model_selection import StratifiedKFold
from sklearn.metrics import balanced_accuracy_score
from sklearn.preprocessing import StandardScaler

W = '/workspace/cp_work/'
OUT = '/workspace/artasite/research/chrono-phasor/day_number_scan/'
SEED = 20261231
NPERM = 2000
NPERM_EMB = 200
NBOOT = 2000
MIN_COUNT = 30          # categories with fewer train people are pooled into "other"
TOP_K_CONFIRM = 5       # confirm the top-K discovery probes on val+test

t_start = time.time()
rng = np.random.default_rng(SEED)

def log(*a):
    print(f"[{time.time()-t_start:7.1f}s]", *a, flush=True)

# ----------------------------------------------------------------- data
base = pd.read_pickle(W + 'clean/people_base.pkl').reset_index(drop=True)
cp = pd.read_csv(W + 'clean/clean_people.csv')
cp = cp[cp.keep_final.astype(str) == 'True']
df = base.merge(cp[['person_id', 'split', 'class']].rename(columns={'split': 'split_c', 'class': 'class_c'}),
                left_on='pid', right_on='person_id', how='inner').reset_index(drop=True)
assert len(df) == 25175, len(df)
df['dob_dt'] = pd.to_datetime(df.dob)
df['day'] = df.dob_dt.dt.day
df['month'] = df.dob_dt.dt.month
df['year'] = df.dob_dt.dt.year
df['cls'] = 1 + ((df.day - 1) % 9)
assert (df.cls == df.class_c).all()
df['split'] = df.split_c
assert (df.split == df['split']).all()
split_counts = df.split.value_counts().to_dict()
log('people', len(df), split_counts)

def fold(s):
    s = str(s).replace('\u0130', 'I').replace('\u0131', 'i')
    return ''.join(c for c in unicodedata.normalize('NFKD', s) if not unicodedata.combining(c)).lower().strip()

# ----------------------------------------------------------------- features
US_STATES = set('''AL AK AZ AR CA CO CT DE FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY DC PR
Alabama Alaska Arizona Arkansas California Colorado Connecticut Delaware Florida Hawaii Idaho Illinois Indiana Iowa Kansas Kentucky Louisiana Maine Maryland Massachusetts Michigan Minnesota Mississippi Missouri Montana Nebraska Nevada Ohio Oklahoma Oregon Pennsylvania Tennessee Texas Utah Vermont Virginia Washington Wisconsin Wyoming
New Hampshire New Jersey New Mexico New York North Carolina North Dakota Rhode Island South Carolina South Dakota West Virginia'''.split('\n')[0].split() ) | {
 'Alabama','Alaska','Arizona','Arkansas','California','Colorado','Connecticut','Delaware','Florida','Hawaii','Idaho','Illinois','Indiana','Iowa','Kansas','Kentucky','Louisiana','Maine','Maryland','Massachusetts','Michigan','Minnesota','Mississippi','Missouri','Montana','Nebraska','Nevada','Ohio','Oklahoma','Oregon','Pennsylvania','Tennessee','Texas','Utah','Vermont','Virginia','Washington','Wisconsin','Wyoming',
 'New Hampshire','New Jersey','New Mexico','New York','North Carolina','North Dakota','Rhode Island','South Carolina','South Dakota','West Virginia'}
UK = {'England', 'Scotland', 'Wales', 'Northern Ireland', 'Guernsey', 'Isle Of Man'}

def country_of(p):
    p = str(p).strip()
    tok = p.split(',')[-1].strip()
    if tok in US_STATES or tok in ('United States', 'Puerto Rico', 'Guam', 'Virgin Islands', 'VI'):
        return 'United States'
    if tok in UK:
        return 'United Kingdom'
    if tok == 'Georgia':
        return 'Georgia (country)'
    if tok == 'birthplace.West Germany':
        return 'Germany'
    if tok == 'Cadiz':
        return 'Spain'
    return tok

df['country'] = df.place_of_birth.map(country_of)
df['decade'] = (df.year // 10 * 10).astype(str) + 's'
df.loc[df.year < 1920, 'decade'] = '<1920'
df['weekday'] = df.dob_dt.dt.dayofweek  # Mon=0
df['weekend'] = np.where(df.weekday >= 5, 'weekend', 'weekday')
df['weekday_name'] = df.dob_dt.dt.day_name()

FIXED_HOLIDAYS = {(1, 1), (2, 14), (3, 8), (4, 23), (5, 1), (7, 4), (10, 29), (10, 31), (12, 24), (12, 25), (12, 26), (12, 31)}

def easter(y):
    # Anonymous Gregorian algorithm
    a = y % 19; b = y // 100; c = y % 100; d = b // 4; e = b % 4
    f = (b + 8) // 25; g = (b - f + 1) // 3; h = (19 * a + b - d - g + 15) % 30
    i = c // 4; k = c % 4; l = (32 + 2 * e + 2 * i - h - k) % 7; m = (a + 11 * h + 22 * l) // 451
    month = (h + l - 7 * m + 114) // 31; day = ((h + l - 7 * m + 114) % 31) + 1
    return pd.Timestamp(year=y, month=month, day=day)

_easter = {y: easter(int(y)) for y in df.year.unique() if y >= 1583}
def is_holiday(r):
    if (r.month, r.day) in FIXED_HOLIDAYS:
        return True
    e = _easter.get(r.year)
    if e is not None and abs((r.dob_dt - e).days) <= 1:   # Easter Saturday to Easter Monday
        return True
    return False
df['holiday'] = np.where(df.apply(is_holiday, axis=1), 'holiday', 'not_holiday')

ZODIAC = [((1, 20), 'Aquarius'), ((2, 19), 'Pisces'), ((3, 21), 'Aries'), ((4, 20), 'Taurus'), ((5, 21), 'Gemini'),
          ((6, 21), 'Cancer'), ((7, 23), 'Leo'), ((8, 23), 'Virgo'), ((9, 23), 'Libra'), ((10, 23), 'Scorpio'),
          ((11, 22), 'Sagittarius'), ((12, 22), 'Capricorn'), ((12, 32), 'Sagittarius')]
def zodiac(m, d):
    prev = 'Capricorn'
    for (mm, dd), name in ZODIAC:
        if (m, d) < (mm, dd):
            return prev
        prev = name
    return 'Capricorn'
df['zodiac'] = [zodiac(m, d) for m, d in zip(df.month, df.day)]

def julian_day(ts):
    # noon UT on the birth date
    y, m, d = ts.year, ts.month, ts.day
    a = (14 - m) // 12; y2 = y + 4800 - a; m2 = m + 12 * a - 3
    jdn = d + (153 * m2 + 2) // 5 + 365 * y2 + y2 // 4 - y2 // 100 + y2 // 400 - 32045
    return jdn  # JDN at noon
def moon_age(ts):
    # Meeus, Astronomical Algorithms ch. 49 (low precision), evaluated at 12:00 UT
    jd = julian_day(ts)
    T = (jd - 2451545.0) / 36525.0
    D = 297.8501921 + 445267.1114034 * T - 0.0018819 * T**2 + T**3 / 545868 - T**4 / 113065000
    M = 357.5291092 + 35999.0502909 * T - 0.0001536 * T**2 + T**3 / 24490000
    Mp = 134.9633964 + 477198.8675055 * T + 0.0087414 * T**2 + T**3 / 69699 - T**4 / 14712000
    r = math.radians
    elong = (D - 6.289 * math.sin(r(Mp)) + 2.100 * math.sin(r(M)) - 1.274 * math.sin(r(2 * D - Mp))
             - 0.658 * math.sin(r(2 * D)) - 0.214 * math.sin(r(2 * Mp)) - 0.110 * math.sin(r(D)))
    return elong % 360.0
PHASES = ['new', 'waxing crescent', 'first quarter', 'waxing gibbous', 'full', 'waning gibbous', 'last quarter', 'waning crescent']
df['moon_elong'] = [moon_age(t) for t in df.dob_dt]
df['moon_phase'] = [PHASES[int(((e + 22.5) % 360) // 45)] for e in df.moon_elong]

# name features
nm = df.matched_ascii_names.fillna('').map(fold).str.replace(r'[^a-z]', '', regex=True)
df['name'] = nm
df['name_initial'] = nm.str[:1].mask(nm.str.len() == 0, '?')
df['name_len'] = nm.str.len().clip(upper=10).astype(str)
df['name_last'] = nm.str[-1:].mask(nm.str.len() == 0, '?')
VOW = set('aeiou')
df['name_vowels'] = nm.map(lambda s: str(min(sum(c in VOW for c in s), 5)))
PYTH = {c: (i % 9) + 1 for i, c in enumerate('abcdefghijklmnopqrstuvwxyz')}
def name_number(s):
    t = sum(PYTH.get(c, 0) for c in s)
    while t > 9:
        t = sum(int(x) for x in str(t))
    return str(t) if s else '?'
df['name_numerology'] = nm.map(name_number)
name_counts = df.name.value_counts()
df['name_freq_bin'] = df.name.map(lambda s: 'top50' if s in set(name_counts.index[:50]) else ('top51-500' if s in set(name_counts.index[:500]) else 'rarer'))
top500 = set(name_counts.index[:500])
df['name_top500'] = df.name.where(df.name.isin(top500), 'other_names')

# profession family
def prof_family(p):
    p = str(p).lower()
    rules = [('social media', ['tiktok', 'instagram', 'youtube', 'blogger', 'influencer', 'viner', 'twitch', 'streamer']),
             ('acting', ['actor', 'actress']), ('music', ['singer', 'musician', 'rapper', 'composer', 'dj', 'band']),
             ('modelling', ['model']), ('sport', ['player', 'athlete', 'swimmer', 'gymnast', 'skater', 'boxer', 'racer', 'cyclist', 'golfer', 'tennis', 'fighter', 'wrestler', 'runner']),
             ('tv presenting', ['host', 'presenter', 'anchor']), ('politics', ['politician', 'minister', 'president']),
             ('writing', ['novelist', 'writer', 'author', 'poet', 'journalist']), ('reality/family', ['reality', 'family member']),
             ('comedy', ['comedian']), ('dance', ['dancer', 'choreographer'])]
    for fam, keys in rules:
        if any(k in p for k in keys):
            return fam
    return 'other'
df['profession_family'] = df.profession.map(prof_family)
df['birth_year_bin'] = df.decade

PROBES = [
    ('profession', 'profession'), ('profession_family', 'profession_family'),
    ('birth_country', 'country'), ('birth_decade', 'decade'), ('birth_month', 'month'),
    ('weekday', 'weekday_name'), ('weekend_vs_weekday', 'weekend'), ('holiday_birth', 'holiday'),
    ('zodiac_sign', 'zodiac'), ('moon_phase', 'moon_phase'),
    ('name_initial', 'name_initial'), ('name_length', 'name_len'), ('name_last_letter', 'name_last'),
    ('name_vowel_count', 'name_vowels'), ('name_numerology', 'name_numerology'),
    ('name_frequency_bin', 'name_freq_bin'), ('first_name_top500', 'name_top500'),
]

# ----------------------------------------------------------------- statistics
def pool_rare(series, train_mask, min_count=MIN_COUNT):
    vc = series[train_mask].astype(str).value_counts()
    keep = set(vc[vc >= min_count].index)
    return series.astype(str).where(series.astype(str).isin(keep), 'other').values

def contingency(a, y, cats):
    ai = pd.Categorical(a, categories=cats).codes
    T = np.zeros((len(cats), 9), dtype=np.int64)
    np.add.at(T, (ai, y - 1), 1)
    return T

def chi2_from_T(T):
    T = T[T.sum(1) > 0]
    n = T.sum()
    E = np.outer(T.sum(1), T.sum(0)) / n
    return float(((T - E) ** 2 / E).sum()), T.shape[0]

def cramers(chi, n, r):
    k = min(r - 1, 8)
    if k <= 0:
        return 0.0, 0.0
    v = math.sqrt(chi / (n * k))
    phi2 = max(0.0, chi / n - (r - 1) * 8 / (n - 1))
    rc = r - (r - 1) ** 2 / (n - 1); cc = 9 - 64 / (n - 1)
    kc = min(rc - 1, cc - 1)
    vc = math.sqrt(phi2 / kc) if kc > 0 else 0.0
    return v, vc

def assoc_test(a, y, nperm, rng):
    cats = sorted(pd.unique(a))
    T = contingency(a, y, cats)
    chi, r = chi2_from_T(T)
    n = len(y)
    v, vc = cramers(chi, n, r)
    ge = 0
    for _ in range(nperm):
        yp = rng.permutation(y)
        Tp = contingency(a, yp, cats)
        cp_, _ = chi2_from_T(Tp)
        ge += cp_ >= chi - 1e-9
    dof = (r - 1) * 8
    p_asym = float(chi2dist.sf(chi, dof)) if dof > 0 else 1.0
    return dict(n=int(n), n_categories=int(r), chi2=chi, dof=int(dof), cramers_v=v, cramers_v_bias_corrected=vc,
                p_perm=(1 + ge) / (1 + nperm), p_asym=p_asym, n_perm=nperm)

def bh(p):
    p = np.asarray(p, float); m = len(p)
    order = np.argsort(p); q = np.empty(m)
    prev = 1.0
    for rank, idx in zip(range(m, 0, -1), order[::-1]):
        prev = min(prev, p[idx] * m / rank); q[idx] = prev
    return q

train = (df.split == 'train').values
held = ~train
y = df.cls.values.astype(int)

results = dict(dataset=dict(n_clean=int(len(df)), splits={k: int(v) for k, v in split_counts.items()},
                            class_counts={s: {int(c): int(((df.split == s) & (df.cls == c)).sum()) for c in range(1, 10)} for s in ['train', 'val', 'test']}),
               settings=dict(seed=SEED, n_perm_categorical=NPERM, n_perm_embedding=NPERM_EMB, n_boot=NBOOT,
                             min_category_count_train=MIN_COUNT, top_k_confirm=TOP_K_CONFIRM,
                             class_definition='1 + ((day_of_month - 1) mod 9)'))

# ----------------------------------------------------------------- categorical probes, discovery
disc = []
pooled = {}
for pname, col in PROBES:
    a = pool_rare(df[col], train)
    pooled[pname] = a
    res = assoc_test(a[train], y[train], NPERM, rng)
    res['probe'] = pname
    disc.append(res)
    log('probe', pname, 'cats', res['n_categories'], 'V %.4f' % res['cramers_v'], 'p %.4f' % res['p_perm'])

# ----------------------------------------------------------------- embeddings
ci = pd.read_csv(W + 'clean/clean_images.csv')
fmap = pd.read_pickle(W + 'clean/faces_meta.pkl').sort_values('global_index').reset_index(drop=True)
assert (ci.image_path.values == fmap.rel_path.values).all()
pid_by_slug = dict(zip(base.slug, base.pid))
img_pid = fmap.slug.map(pid_by_slug).values
keep_img = (ci.keep.astype(str) == 'True').values
person_index = {p: i for i, p in enumerate(df.pid.values)}
img_person = np.array([person_index.get(p, -1) for p in img_pid])
use = keep_img & (img_person >= 0)
log('images used', int(use.sum()), 'people with images', len(np.unique(img_person[use])))
assert len(np.unique(img_person[use])) == len(df)

def person_centroids(E_img):
    E = np.asarray(E_img[use], dtype=np.float32)
    E = E / np.maximum(np.linalg.norm(E, axis=1, keepdims=True), 1e-8)
    P = np.zeros((len(df), E.shape[1]), dtype=np.float64)
    np.add.at(P, img_person[use], E)
    P /= np.maximum(np.linalg.norm(P, axis=1, keepdims=True), 1e-8)
    return P.astype(np.float32)

emb_sources = {}
emb_sources['face_buffalo_l'] = person_centroids(np.load(W + 'clean/img_buffalo_all.npy', mmap_mode='r'))
emb_sources['face_adaface_ir101'] = person_centroids(np.load(W + 'clean/img_adaface_all.npy', mmap_mode='r'))
# sanity: buffalo centroid vs stored person_centroid (built from detected images)
csl = pd.read_csv(W + 'clean/person_centroid_slugs.csv').iloc[:, 0].tolist()
cen = np.load(W + 'clean/person_centroid.npy')
cen_of = {s: i for i, s in enumerate(csl)}
ii = [i for i, s in enumerate(df.slug.values) if s in cen_of]
C0 = cen[[cen_of[df.slug.values[i]] for i in ii]].astype(np.float64)
C0 /= np.maximum(np.linalg.norm(C0, axis=1, keepdims=True), 1e-8)
cos = (C0 * emb_sources['face_buffalo_l'][ii]).sum(1)
results['embedding_sanity_buffalo_vs_stored_centroid'] = dict(n=len(ii), median_cosine=float(np.median(cos)), frac_above_0_9=float((cos > 0.9).mean()))
log('centroid sanity', results['embedding_sanity_buffalo_vs_stored_centroid'])
del cen, C0

CACHE = '/workspace/cp_work/day_number_scan_cache/'
import os
os.makedirs(CACHE, exist_ok=True)
for k_, v_ in emb_sources.items():
    np.save(CACHE + k_ + '.npy', v_)
for bb in ['siglip2-so400m', 'dinov2-large-reg', 'eva02-large', 'convnextv2-large']:
    full = np.zeros((len(fmap), None or 1), dtype=np.float32)[:0]
    parts = []
    gi_all = np.empty(0, dtype=np.int64)
    for s in range(3):
        d = f'{W}embeddings/chrono-phasor-embed-shard-{s}/embeddings/{bb}/shard-{s}-of-3'
        man = pd.read_csv(d + '.manifest.csv')
        arr = np.load(d + '.npy')
        assert len(man) == len(arr)
        parts.append((man.global_index.values, arr))
    dim = parts[0][1].shape[1]
    E = np.zeros((len(fmap), dim), dtype=np.float32)
    gpos = pd.Series(np.arange(len(fmap)), index=fmap.global_index.values)
    for gi, arr in parts:
        E[gpos.loc[gi].values] = arr.astype(np.float32)
    del parts
    emb_sources['image_' + bb] = person_centroids(E)
    del E
    np.save(CACHE + 'image_' + bb + '.npy', emb_sources['image_' + bb])
    log('loaded', bb)

PCA_DIM = 128
RIDGE_ALPHAS = [1.0, 10.0, 100.0, 1000.0, 10000.0]

def _prep(Xtr, Xte, pca_dim=PCA_DIM):
    sc = StandardScaler().fit(Xtr)
    A, B = sc.transform(Xtr), sc.transform(Xte)
    if pca_dim and pca_dim < A.shape[1]:
        p = PCA(n_components=pca_dim, svd_solver='randomized', random_state=SEED).fit(A)
        A, B = p.transform(A), p.transform(B)
    return np.asarray(A, np.float64), np.asarray(B, np.float64)

def _ridge_scores(A, ytr, B, alpha, K=9):
    """Class-balanced ridge regression onto one-hot targets (closed form)."""
    n = len(ytr)
    cnt = np.bincount(ytr - 1, minlength=K).astype(float)
    w = n / (K * cnt[ytr - 1])
    Y = np.eye(K)[ytr - 1]
    mu = np.average(A, axis=0, weights=w)
    ybar = np.average(Y, axis=0, weights=w)
    Ac = A - mu
    G = (Ac * w[:, None]).T @ Ac + alpha * np.eye(A.shape[1])
    Wm = np.linalg.solve(G, (Ac * w[:, None]).T @ (Y - ybar))
    return (B - mu) @ Wm + ybar

class Prepared:
    """Standardised PCA features for a fixed train/test split (unsupervised, so reusable across label permutations)."""
    def __init__(self, Xtr, Xte, pca_dim=PCA_DIM):
        self.A, self.B = _prep(Xtr, Xte, pca_dim)

def fit_probe(Xtr, ytr, Xte, alpha):
    P = Prepared(Xtr, Xte)
    return _ridge_scores(P.A, ytr, P.B, alpha).argmax(1) + 1, None

def cv_folds(X, yy, seed=SEED):
    return [Prepared(X[tr], X[te]) for tr, te in StratifiedKFold(5, shuffle=True, random_state=seed).split(X, yy)],            [te for tr, te in StratifiedKFold(5, shuffle=True, random_state=seed).split(X, yy)]

def cv_predict(folds, tes, yy, alpha):
    """Out-of-fold predictions; alpha may be a list, then the alpha with the best CV balanced accuracy is used."""
    alphas = list(alpha) if isinstance(alpha, (list, tuple)) else [alpha]
    preds = {a: np.zeros(len(yy), dtype=int) for a in alphas}
    for P, te in zip(folds, tes):
        for a in alphas:
            preds[a][te] = _ridge_scores(P.A, yy[tr_of(te, len(yy))], P.B, a).argmax(1) + 1
    best = max(alphas, key=lambda a: balanced_accuracy_score(yy, preds[a]))
    return preds[best], best

def tr_of(te, n):
    m = np.ones(n, bool); m[te] = False
    return np.where(m)[0]

def boot_ci(yt, yp, nboot=NBOOT, rng=rng):
    vals = []
    idx_by_c = [np.where(yt == c)[0] for c in range(1, 10)]
    for _ in range(nboot):
        ii = np.concatenate([rng.choice(ix, len(ix)) for ix in idx_by_c])
        vals.append(balanced_accuracy_score(yt[ii], yp[ii]))
    return [float(np.percentile(vals, 2.5)), float(np.percentile(vals, 97.5))]

emb_results = []
emb_cv_pred = {}
for ename, X in emb_sources.items():
    Xtr, ytr = X[train], y[train]
    folds, tes = cv_folds(Xtr, ytr)
    pred, alpha = cv_predict(folds, tes, ytr, RIDGE_ALPHAS)
    bacc = balanced_accuracy_score(ytr, pred)
    ge = 0; null = []
    prng = np.random.default_rng(SEED + 1)
    for _ in range(NPERM_EMB):
        yp = prng.permutation(ytr)
        pp, _ = cv_predict(folds, tes, yp, RIDGE_ALPHAS)
        b = balanced_accuracy_score(yp, pp)
        null.append(b); ge += b >= bacc - 1e-12
    # association of out-of-fold predictions with the true class
    cats = sorted(pd.unique(pred))
    T = contingency(pred.astype(str), ytr, [str(c) for c in cats])
    chi, r = chi2_from_T(T)
    v, vc = cramers(chi, len(ytr), r)
    # confirmation: fit on train, evaluate on val+test
    ph, _ = fit_probe(Xtr, ytr, X[held], alpha)
    bh_acc = balanced_accuracy_score(y[held], ph)
    Th = contingency(ph.astype(str), y[held], [str(c) for c in range(1, 10)])
    chih, rh = chi2_from_T(Th)
    vh, vch = cramers(chih, int(held.sum()), rh)
    er = dict(probe='embedding_' + ename, dim=int(X.shape[1]), pca_dim=PCA_DIM, ridge_alpha=float(alpha), probe_type='class-balanced ridge on standardised PCA features',
              train_cv_balanced_accuracy=float(bacc), train_cv_ci95=boot_ci(ytr, pred),
              train_perm_null_mean=float(np.mean(null)), train_perm_null_sd=float(np.std(null)),
              p_perm=(1 + ge) / (1 + NPERM_EMB), n_perm=NPERM_EMB,
              train_cv_cramers_v=v, train_cv_cramers_v_bias_corrected=vc,
              heldout_balanced_accuracy=float(bh_acc), heldout_ci95=boot_ci(y[held], ph),
              heldout_cramers_v=vh, heldout_n=int(held.sum()),
              heldout_pred_share={int(c): float((ph == c).mean()) for c in range(1, 10)},
              train_cv_pred_share={int(c): float((pred == c).mean()) for c in range(1, 10)})
    emb_results.append(er)
    log('embedding', ename, 'cv bacc %.4f' % bacc, 'p %.3f' % er['p_perm'], 'heldout %.4f' % bh_acc)

# ----------------------------------------------------------------- multiple testing on discovery
all_disc = [dict(probe=d['probe'], kind='categorical', effect=d['cramers_v'], effect_name='cramers_v', p=d['p_perm']) for d in disc]
all_disc += [dict(probe=e['probe'], kind='embedding', effect=e['train_cv_balanced_accuracy'], effect_name='cv_balanced_accuracy', p=e['p_perm']) for e in emb_results]
qs = bh([d['p'] for d in all_disc])
for d, q in zip(all_disc, qs):
    d['q_bh'] = float(q)
all_disc.sort(key=lambda d: (d['p'], -d['effect']))
for i, d in enumerate(all_disc):
    d['rank'] = i + 1
results['discovery_train'] = dict(categorical=disc, embeddings=emb_results, ranked=all_disc)

# ----------------------------------------------------------------- confirmation on val+test
top = [d['probe'] for d in all_disc[:TOP_K_CONFIRM]]
conf = []
cat_names = {p for p, _ in PROBES}
for pname in top:
    if pname in cat_names:
        a = pooled[pname]
        res = assoc_test(a[held], y[held], NPERM * 2, rng)
        res.update(probe=pname, kind='categorical')
    else:
        e = next(e for e in emb_results if e['probe'] == pname)
        # permutation p for held-out balanced accuracy: permute held-out labels, predictions fixed
        X = emb_sources[pname.replace('embedding_', '')]
        ph, _ = fit_probe(X[train], y[train], X[held], e['ridge_alpha'])
        obs = balanced_accuracy_score(y[held], ph)
        prng = np.random.default_rng(SEED + 2); ge = 0
        for _ in range(NPERM_EMB * 5):
            yp = prng.permutation(y[held]); ge += balanced_accuracy_score(yp, ph) >= obs - 1e-12
        res = dict(probe=pname, kind='embedding', n=int(held.sum()), balanced_accuracy=float(obs), ci95=e['heldout_ci95'],
                   cramers_v=e['heldout_cramers_v'], p_perm=(1 + ge) / (1 + NPERM_EMB * 5), n_perm=NPERM_EMB * 5)
    conf.append(res)
    log('confirm', pname, res)
cq = bh([c['p_perm'] for c in conf])
for c, q in zip(conf, cq):
    c['q_bh_within_confirmed'] = float(q)
results['confirmation_val_test'] = dict(selected=top, rule=f'top {TOP_K_CONFIRM} discovery probes by train permutation p', results=conf)

# also confirm every categorical probe on held-out (aggregates only) for completeness
allconf = []
for pname, col in PROBES:
    a = pooled[pname]
    res = assoc_test(a[held], y[held], NPERM, rng)
    res['probe'] = pname
    allconf.append(res)
qa = bh([c['p_perm'] for c in allconf])
for c, q in zip(allconf, qa):
    c['q_bh'] = float(q)
results['heldout_all_categorical'] = allconf

# ----------------------------------------------------------------- heaping
def expected_day_counts(sub):
    exp = np.zeros(32)
    for m, yr in zip(sub.month.values, sub.year.values):
        dim = calendar.monthrange(int(yr), int(m))[1]
        exp[1:dim + 1] += 1.0 / dim
    return exp[1:]

heap = {}
for label, mask in [('all_clean', np.ones(len(df), bool)), ('train', train), ('val_test', held)]:
    sub = df[mask]
    obs = np.bincount(sub.day.values, minlength=32)[1:].astype(float)
    exp = expected_day_counts(sub)
    z = (obs - exp) / np.sqrt(exp)
    g = float(((obs - exp) ** 2 / exp).sum())
    heap[label] = dict(n=int(mask.sum()), days=list(range(1, 32)), observed=obs.astype(int).tolist(),
                       expected=[round(float(e), 1) for e in exp], ratio=[round(float(o / e), 3) for o, e in zip(obs, exp)],
                       z=[round(float(v), 2) for v in z], chi2_gof=g, dof=30, p_gof=float(chi2dist.sf(g, 30)))
# round-day preference
sub = df
obs = np.bincount(sub.day.values, minlength=32)[1:].astype(float)
exp = expected_day_counts(sub)
groups = {'day_1': [1], 'day_15': [15], 'multiples_of_5 (5,10,15,20,25,30)': [5, 10, 15, 20, 25, 30],
          'days_ending_in_0_or_5': [5, 10, 15, 20, 25, 30], 'day_31': [31]}
pref = {}
for gname, days in groups.items():
    o = sum(obs[d - 1] for d in days); e = sum(exp[d - 1] for d in days)
    pref[gname] = dict(observed=int(o), expected=round(float(e), 1), ratio=round(float(o / e), 3), z=round(float((o - e) / math.sqrt(e)), 2))
heap['round_day_preference_all_clean'] = pref
top_days = sorted(range(1, 32), key=lambda d: -heap['all_clean']['z'][d - 1])[:5]
low_days = sorted(range(1, 32), key=lambda d: heap['all_clean']['z'][d - 1])[:5]
heap['most_overrepresented_days'] = [dict(day=d, z=heap['all_clean']['z'][d - 1], ratio=heap['all_clean']['ratio'][d - 1], cls=1 + ((d - 1) % 9)) for d in top_days]
heap['most_underrepresented_days'] = [dict(day=d, z=heap['all_clean']['z'][d - 1], ratio=heap['all_clean']['ratio'][d - 1], cls=1 + ((d - 1) % 9)) for d in low_days]
# class distribution vs expectation from calendar (heaping propagates into classes)
cls_obs = np.bincount(df.cls.values, minlength=10)[1:].astype(float)
cls_exp = np.zeros(9)
for d in range(1, 32):
    cls_exp[(d - 1) % 9] += exp[d - 1]
chi_c = float(((cls_obs - cls_exp) ** 2 / cls_exp).sum())
heap['class_distribution_vs_calendar_expectation'] = dict(observed=cls_obs.astype(int).tolist(), expected=[round(float(e), 1) for e in cls_exp],
                                                          chi2=chi_c, dof=8, p=float(chi2dist.sf(chi_c, 8)))
# compare with the uncleaned 32,049 to see whether cleaning changed heaping
full = base.copy()
fd = pd.to_datetime(full.dob)
full['day'] = fd.dt.day; full['month'] = fd.dt.month; full['year'] = fd.dt.year
obsf = np.bincount(full.day.values, minlength=32)[1:].astype(float)
expf = expected_day_counts(full)
gf = float(((obsf - expf) ** 2 / expf).sum())
heap['uncleaned_all_32049'] = dict(n=int(len(full)), ratio=[round(float(o / e), 3) for o, e in zip(obsf, expf)],
                                   z=[round(float(v), 2) for v in (obsf - expf) / np.sqrt(expf)], chi2_gof=gf, dof=30, p_gof=float(chi2dist.sf(gf, 30)))
results['day_of_month_heaping'] = heap
log('heaping done', 'top', heap['most_overrepresented_days'])

# ----------------------------------------------------------------- power
power = {}
for label, n in [('uncleaned_32049', 32049), ('cleaned_all', len(df)), ('cleaned_train', int(train.sum())), ('cleaned_val_test', int(held.sum()))]:
    power[label] = dict(n=int(n))
    # k = min(attribute categories - 1, 8); the chi-square test has k * 8 degrees of freedom.
    for k in [1, 8]:
        dof = k * 8
        crit = chi2dist.ppf(0.95, dof)
        lam = brentq(lambda l: ncx2.sf(crit, dof, l) - 0.8, 1e-9, 1e5)
        power[label][f'mde_cramers_v_df{k}'] = math.sqrt(lam / (n * k))
    power[label]['noncentrality_df8'] = lam
# per-probe MDE using each probe's df on train
for d in disc:
    if d['dof'] > 0:
        k = min(d['n_categories'] - 1, 8)
        crit = chi2dist.ppf(0.95, d['dof'])
        lam = brentq(lambda l: ncx2.sf(crit, d['dof'], l) - 0.8, 1e-9, 1e4)
        d['mde_cramers_v_train'] = math.sqrt(lam / (d['n'] * k))
power['note'] = ('Minimum detectable Cramer V at 80% power, alpha 0.05, from the non-central chi-square. '
                 'df8 = attribute with at least 9 categories (df = 8 x 8 = 64); df1 = binary attribute (df = 8). '
                 'V = sqrt(chi2 / (n * min(r-1, 8))).')
results['power'] = power

results['runtime_sec'] = round(time.time() - t_start, 1)
with open(OUT + 'results.json', 'w') as f:
    json.dump(results, f, indent=1, default=float)
log('written results.json')
