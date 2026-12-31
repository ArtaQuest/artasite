#!/usr/bin/env python3
"""Season of birth (SoB) analysis on the cleaned Chrono Phasor dataset.

Primary target: astrological seasons from the Sun's tropical ecliptic longitude at 09:00 local
civil birth time, computed with the phasor's own ephemeris (model/chrono_phasor_ennead.py) and
birth-time resolution (alignment/birth_time.py, data/chrono_data.geocode_place):
    0-90 deg   Aries-Gemini       spring
    90-180     Cancer-Virgo       summer
    180-270    Libra-Sagittarius  autumn
    270-360    Capricorn-Pisces   winter
The boundaries are the exact equinoxes and solstices of each year. No hemisphere flip.
Comparison target: meteorological seasons (Dec-Feb winter, Mar-May spring, Jun-Aug summer, Sep-Nov autumn).

Predictors: six embeddings (person centroids over kept images, cached by day_number_scan.py),
first name (top 500), name + birth year, birth year alone, and a shuffled-label control.
Models: class-balanced multinomial logistic regression.
The initial run completed buffalo_l and AdaFace with 128 PCA components and 5-fold train CV.
Those logged results are retained; their final models are refitted only to recover the
confidence intervals, macro-F1 and confusion matrices that the initial run did not save.
The remaining predictors and the single meteorological comparison use a lighter fit:
256 PCA components for embeddings (fitted on train only), C selected on one validation split,
lbfgs with at most 300 iterations, and 1,000 test-label permutations.
Each selected C is refit on train+val and scored on test.
Reports balanced accuracy with a stratified bootstrap 95% CI, macro-F1, a permutation p-value
(test labels permuted, predictions fixed) and the confusion matrix.
Metadata: chi-square of season against profession, country and decade.

Only aggregates are written.
"""
import sys, json, time, unicodedata, os, warnings, gc, argparse
warnings.filterwarnings('ignore', category=FutureWarning, message="'C' was deprecated")
import numpy as np, pandas as pd
from scipy.stats import chi2_contingency
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import balanced_accuracy_score, f1_score, confusion_matrix
from sklearn.preprocessing import StandardScaler, SplineTransformer
from sklearn.decomposition import PCA
from sklearn.exceptions import ConvergenceWarning

REPO = '/workspace/artasite/research/chrono-phasor'
sys.path[:0] = [REPO, REPO + '/model', REPO + '/data', REPO + '/alignment']
import chrono_data as cd
from alignment.birth_time import resolve_birth_times_batch
import chrono_phasor_ennead as cpe

W = '/workspace/cp_work/'
CACHE = W + 'day_number_scan_cache/'
OUT = REPO + '/day_number_scan/'
SEED = 20261231
C_GRID = [0.001, 0.01, 0.1, 1.0]
NPERM = 1000
NSHUF = 1
NBOOT = 2000
PCA_DIM = 256
MAX_ITER = 300

# Retained from the interrupted initial run. Only these three metrics were logged.
ORIGINAL_FACE = {
    'face_buffalo_l': dict(C=0.001, test_balanced_accuracy=0.2595, p_perm=0.1624, shuffled=0.2477),
    'face_adaface_ir101': dict(C=0.1, test_balanced_accuracy=0.2639, p_perm=0.0730, shuffled=0.2508),
}
SEASONS = ['spring', 'summer', 'autumn', 'winter']
t0 = time.time()
def log(*a): print(f"[{time.time()-t0:7.1f}s]", *a, flush=True)

def fold(s):
    s = str(s).replace('\u0130', 'I').replace('\u0131', 'i')
    return ''.join(c for c in unicodedata.normalize('NFKD', s) if not unicodedata.combining(c)).lower().strip()

# ------------------------------------------------------------------ data (same order as day_number_scan.py)
base = pd.read_pickle(W + 'clean/people_base.pkl').reset_index(drop=True)
cp = pd.read_csv(W + 'clean/clean_people.csv')
cp = cp[cp.keep_final.astype(str) == 'True']
df = base.merge(cp[['person_id', 'split', 'class']].rename(columns={'split': 'split_c'}),
                left_on='pid', right_on='person_id', how='inner').reset_index(drop=True)
assert len(df) == 25175
df['split'] = df.split_c
df['dob_dt'] = pd.to_datetime(df.dob)
split = df.split.values
tr, va, te = split == 'train', split == 'val', split == 'test'

# ------------------------------------------------------------------ targets
sun_path = CACHE + 'sun_lon_0900.npy'
geo = {}
rows = []
for dob, pl in zip(df.dob, df.place_of_birth):
    if pl not in geo:
        g = cd.geocode_place(pl)
        geo[pl] = (g[0], g[1]) if g is not None else (None, None)
    rows.append((dob,) + geo[pl])
recs, bt_summary = resolve_birth_times_batch(rows, half_window_hours=6.0)
ut = np.array([r.ut_jd for r in recs])
lons, *_ = cpe.evaluate_ephemeris_and_phasors(ut - cpe.JD_2027_EPOCH)
sun = np.degrees(lons['Sun']) % 360.0
np.save(sun_path, sun)
y_astro = (sun // 90).astype(int)            # 0 spring, 1 summer, 2 autumn, 3 winter
mon = df.dob_dt.dt.month.values
met_map = {12: 3, 1: 3, 2: 3, 3: 0, 4: 0, 5: 0, 6: 1, 7: 1, 8: 1, 9: 2, 10: 2, 11: 2}
y_met = np.array([met_map[m] for m in mon])
log('birth time summary', bt_summary)
log('astro season counts', np.bincount(y_astro), 'met', np.bincount(y_met), 'agreement', float((y_astro == y_met).mean()))

# ------------------------------------------------------------------ features
def load_emb(name):
    return np.load(CACHE + name + '.npy')

nm = df.matched_ascii_names.fillna('').map(fold)
train_counts = nm[tr].value_counts()
top500 = list(train_counts.index[:500])
name_ix = {n: i for i, n in enumerate(top500)}
Xn = np.zeros((len(df), len(top500) + 1), dtype=np.float32)
for i, n in enumerate(nm):
    Xn[i, name_ix.get(n, len(top500))] = 1.0
year = df.dob_dt.dt.year.values.astype(float)
mu, sd = year[tr].mean(), year[tr].std()
spl = SplineTransformer(n_knots=6, degree=3).fit(((year[tr] - mu) / sd)[:, None])
Xy = spl.transform(((year - mu) / sd)[:, None]).astype(np.float32)

EMB = ['face_buffalo_l', 'face_adaface_ir101', 'image_siglip2-so400m', 'image_dinov2-large-reg', 'image_eva02-large', 'image_convnextv2-large']

def features(kind, dim=PCA_DIM):
    if kind in EMB:
        X = load_emb(kind)
        sc = StandardScaler().fit(X[tr])
        p = PCA(n_components=dim, svd_solver='randomized', random_state=SEED)
        if kind in ORIGINAL_FACE and dim == 128:
            # Exact preprocessing of the initial face run.
            p.fit(sc.transform(X[tr]))
        else:
            A = sc.transform(X[tr]).astype(np.float32)
            p.fit(A)
            del A
        Z = np.empty((len(X), dim), dtype=np.float64)
        for i in range(0, len(X), 4096):
            Z[i:i + 4096] = p.transform(sc.transform(X[i:i + 4096]))
        del X, p, sc
        gc.collect()
        return Z
    if kind == 'name_top500':
        return Xn.astype(np.float64)
    if kind == 'birth_year':
        return Xy.astype(np.float64)
    if kind == 'name_plus_birth_year':
        return np.hstack([Xn, Xy]).astype(np.float64)
    raise ValueError(kind)

convergence = []
def fit_lr(X, y, C, original=False):
    with warnings.catch_warnings(record=True) as ws:
        warnings.simplefilter('always', ConvergenceWarning)
        with warnings.catch_warnings():
            warnings.filterwarnings('ignore', category=FutureWarning)
            m = LogisticRegression(C=C, class_weight='balanced', solver='lbfgs',
                                   max_iter=5000 if original else MAX_ITER).fit(X, y)
        converged = not any(issubclass(w.category, ConvergenceWarning) for w in ws)
    convergence.append(dict(C=float(C), iterations=int(np.max(m.n_iter_)), converged=bool(converged)))
    return m

def fast_bacc(yt, yp, K=4):
    cm = np.bincount(K * np.asarray(yt, dtype=int) + np.asarray(yp, dtype=int), minlength=K * K).reshape(K, K)
    return float(np.mean(np.diag(cm) / cm.sum(1)))

def boot_ci(yt, yp, rng, K=4):
    draws = np.zeros(NBOOT)
    for c in range(K):
        mask = yt == c
        n = int(mask.sum())
        draws += rng.binomial(n, float((yp[mask] == c).mean()), NBOOT) / n
    draws /= K
    return [float(np.percentile(draws, 2.5)), float(np.percentile(draws, 97.5))]

def select_C(X, y):
    table = []
    for C in C_GRID:
        m = fit_lr(X[tr], y[tr], C)
        table.append(dict(C=C, val_balanced_accuracy=fast_bacc(y[va], m.predict(X[va]))))
    return max(table, key=lambda r: r['val_balanced_accuracy'])['C'], table

def evaluate(X, y, C, original=False):
    tv = tr | va
    m = fit_lr(X[tv], y[tv], C, original=original)
    pred = m.predict(X[te])
    yt = y[te]
    rng = np.random.default_rng(SEED + 7)
    bacc = float(balanced_accuracy_score(yt, pred))
    ge = sum(fast_bacc(rng.permutation(yt), pred) >= bacc - 1e-12 for _ in range(NPERM))
    return dict(test_balanced_accuracy=bacc, ci95=boot_ci(yt, pred, rng),
                test_macro_f1=float(f1_score(yt, pred, average='macro')),
                p_perm=(1 + ge) / (1 + NPERM), n_perm=NPERM,
                confusion_matrix=confusion_matrix(yt, pred, labels=[0, 1, 2, 3]).tolist(),
                test_pred_share={SEASONS[c]: float((pred == c).mean()) for c in range(4)},
                test_n=int(te.sum()))

results = dict(definition=dict(
    primary='astrological seasons from the Sun tropical ecliptic longitude at 09:00 local civil birth time (phasor ephemeris)',
    boundaries='0/90/180/270 deg = exact equinoxes and solstices of each year; no hemisphere flip',
    season_order=SEASONS,
    comparison='meteorological seasons: Dec-Feb winter, Mar-May spring, Jun-Aug summer, Sep-Nov autumn',
    birth_time=dict(n_total=int(bt_summary.n_total), n_civil_0900=int(bt_summary.n_civil), n_fallback_ungeocoded=int(bt_summary.n_fallback)),
    counts=dict(astrological={SEASONS[c]: int((y_astro == c).sum()) for c in range(4)},
                meteorological={SEASONS[c]: int((y_met == c).sum()) for c in range(4)},
                astrological_by_split={s: {SEASONS[c]: int(((split == s) & (y_astro == c)).sum()) for c in range(4)} for s in ['train', 'val', 'test']}),
    agreement_astro_vs_meteorological=float((y_astro == y_met).mean()),
    crosstab_astro_rows_met_cols=pd.crosstab(pd.Series(y_astro).map(dict(enumerate(SEASONS))), pd.Series(y_met).map(dict(enumerate(SEASONS)))).reindex(index=SEASONS, columns=SEASONS).values.tolist()),
    settings=dict(seed=SEED, n_boot=NBOOT,
                  original_face=dict(pca_dim=128, C_grid=[0.001, 0.01, 0.1, 1.0, 10.0], n_perm=2000, n_shuffles=20,
                                     solver='lbfgs', max_iter=5000,
                                     selection='C with best 5-fold train CV balanced accuracy; ties broken by validation'),
                  light=dict(C_grid=C_GRID, n_perm=NPERM, n_shuffles=NSHUF, pca_dim_embeddings=PCA_DIM,
                             solver='lbfgs', max_iter=MAX_ITER,
                             selection='C with best balanced accuracy on the single validation split'),
                  final_fit='refit on train+val; evaluate on test',
                  name_features='one-hot of the 500 most frequent first names in train, plus one column for all other names',
                  year_features='cubic spline basis, 6 knots, fitted on train birth years',
                  chance=0.25))

parser = argparse.ArgumentParser()
parser.add_argument('--resume', action='store_true', help='reuse completed predictors from the local checkpoint')
args = parser.parse_args()
CHECKPOINT = CACHE + 'season_light_checkpoint.json'
checkpoint = {}
if args.resume and os.path.exists(CHECKPOINT):
    with open(CHECKPOINT) as f:
        checkpoint = json.load(f)

def run_predictor(target_name, y, kind):
    key = target_name + '/' + kind
    if key in checkpoint:
        log(target_name, kind, 'restored from checkpoint')
        return checkpoint[key]
    convergence.clear()
    started = time.time()
    tv = tr | va
    if target_name == 'astrological' and kind in ORIGINAL_FACE:
        old = ORIGINAL_FACE[kind]
        X = features(kind, dim=128)
        res = evaluate(X, y, old['C'], original=True)
        if abs(res['test_balanced_accuracy'] - old['test_balanced_accuracy']) > 0.00005:
            raise RuntimeError(f'{kind}: refit accuracy {res["test_balanced_accuracy"]} does not match logged {old["test_balanced_accuracy"]}')
        res['recovery_permutation_p1000'] = res['p_perm']
        res['p_perm'] = old['p_perm']
        res['n_perm'] = 2000
        res.update(predictor=kind, C=old['C'], method='original_5fold_cv', pca_dim=128)
        res['shuffled_control'] = dict(mean_test_balanced_accuracy=old['shuffled'], n_shuffles=20)
    else:
        X = features(kind)
        C, table = select_C(X, y)
        res = evaluate(X, y, C)
        res.update(predictor=kind, C=C, method='light_single_validation',
                   pca_dim=PCA_DIM if kind in EMB else None, selection_table=table)
        sh, sh_f1 = [], []
        srng = np.random.default_rng(SEED + 99)
        for _ in range(NSHUF):
            ys = y.copy()
            for msk in [tr, va, te]:
                ys[msk] = srng.permutation(ys[msk])
            Cs, _ = select_C(X, ys)
            m = fit_lr(X[tv], ys[tv], Cs)
            ps = m.predict(X[te])
            sh.append(float(balanced_accuracy_score(ys[te], ps)))
            sh_f1.append(float(f1_score(ys[te], ps, average='macro')))
        res['shuffled_control'] = dict(mean_test_balanced_accuracy=float(np.mean(sh)),
                                       mean_test_macro_f1=float(np.mean(sh_f1)), n_shuffles=NSHUF, C=Cs)
    res['fit_summary'] = dict(n_fits=len(convergence),
                              n_not_converged=sum(not c['converged'] for c in convergence),
                              max_iterations=max(c['iterations'] for c in convergence))
    res['runtime_sec'] = round(time.time() - started, 1)
    del X
    gc.collect()
    checkpoint[key] = res
    with open(CHECKPOINT + '.tmp', 'w') as f:
        json.dump(checkpoint, f, default=float)
    os.replace(CHECKPOINT + '.tmp', CHECKPOINT)
    log(target_name, kind, 'C', res['C'], 'test bacc %.4f' % res['test_balanced_accuracy'],
        'p %.4f' % res['p_perm'], 'shuffled %.4f' % res['shuffled_control']['mean_test_balanced_accuracy'],
        'fits', res['fit_summary'])
    return res

predictors = EMB + ['name_top500', 'name_plus_birth_year', 'birth_year']
results['predictors_astrological'] = [run_predictor('astrological', y_astro, k) for k in predictors]

# Single meteorological comparison: choose among the lighter astrological fits by validation accuracy only.
light = [r for r in results['predictors_astrological'] if r['method'] == 'light_single_validation']
chosen = max(light, key=lambda r: max(t['val_balanced_accuracy'] for t in r['selection_table']))['predictor']
results['meteorological_comparison_predictor'] = chosen
results['meteorological_comparison_rule'] = 'selected because it had the highest validation balanced accuracy among the lighter astrological fits'
results['predictors_meteorological'] = [run_predictor('meteorological', y_met, chosen)]
results['chance'] = 0.25

# ------------------------------------------------------------------ metadata chi-square
sys.path.insert(0, OUT)
# reuse the country mapping from the day-number scan
src = open(OUT + 'day_number_scan.py').read()
ns = {}
start = src.index('US_STATES = set(')
end = src.index("df['country'] = df.place_of_birth.map(country_of)")
exec(src[start:end], ns)
country = df.place_of_birth.map(ns['country_of'])
decade = (df.dob_dt.dt.year // 10 * 10).astype(str) + 's'
decade[df.dob_dt.dt.year < 1920] = '<1920'

def cramers_v(chi, n, r, c):
    return float(np.sqrt(chi / (n * min(r - 1, c - 1))))

meta = []
for target_name, y in [('astrological', y_astro), ('meteorological', y_met)]:
    for attr_name, a in [('profession', df.profession.astype(str)), ('birth_country', country.astype(str)), ('birth_decade', decade.astype(str))]:
        a = a.values
        vc = pd.Series(a[tr]).value_counts()
        keep = set(vc[vc >= 30].index)
        a = np.where(np.isin(a, list(keep)), a, 'other')
        for scope, msk in [('all_clean', np.ones(len(df), bool)), ('train', tr), ('val_test', va | te)]:
            T = pd.crosstab(pd.Series(a[msk]), pd.Series(y[msk]))
            chi, p, dof, _ = chi2_contingency(T.values, correction=False)
            n = int(msk.sum())
            ge = 0
            prng = np.random.default_rng(SEED + 5)
            yy = y[msk]
            ac = pd.factorize(pd.Series(a[msk]), sort=True)[0]
            R = int(ac.max()) + 1
            for _ in range(1000):
                Tp = np.bincount(ac * 4 + prng.permutation(yy), minlength=R * 4).reshape(R, 4)
                present = Tp.sum(0) > 0
                Tq = Tp[:, present]
                E = np.outer(Tq.sum(1), Tq.sum(0)) / n
                ge += float(((Tq - E) ** 2 / E).sum()) >= chi - 1e-9
            meta.append(dict(target=target_name, attribute=attr_name, scope=scope, n=n, categories=int(T.shape[0]),
                             chi2=float(chi), dof=int(dof), cramers_v=cramers_v(chi, n, T.shape[0], T.shape[1]),
                             p_asym=float(p), p_perm=(1 + ge) / 1001, n_perm=1000))
            log('meta', target_name, attr_name, scope, 'V %.4f' % meta[-1]['cramers_v'], 'p %.4f' % meta[-1]['p_perm'])
results['metadata_chi2'] = meta
results['runtime_sec'] = round(time.time() - t0, 1)
with open(OUT + 'season_results.json', 'w') as f:
    json.dump(results, f, indent=1, default=float)
log('written season_results.json')
