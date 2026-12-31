#!/usr/bin/env python3
"""Verify that holiday-birth and zodiac associations are fixed by the birth date.

Also recomputes the summary power table with the correct contingency-table degrees
of freedom. Reuses the feature definitions in day_number_scan.py. Writes aggregates only.
"""
import contextlib, io, json, math, calendar, datetime
from pathlib import Path
import numpy as np, pandas as pd
from scipy.stats import chi2_contingency, ncx2, chi2, norm

OUT = Path(__file__).resolve().parent
src = (OUT / 'day_number_scan.py').read_text()
ns = {'__name__': 'day_number_features'}
with contextlib.redirect_stdout(io.StringIO()):
    exec(compile(src[:src.index('# ----------------------------------------------------------------- categorical probes, discovery')],
                 str(OUT / 'day_number_scan.py'), 'exec'), ns)
df = ns['df']
results = json.loads((OUT / 'results.json').read_text())
masks = {'train': (df.split == 'train').values, 'val_test': (df.split != 'train').values}

def table(a, y):
    T = pd.crosstab(pd.Series(np.asarray(a)), pd.Series(np.asarray(y)))
    chi, p, dof, _ = chi2_contingency(T.values, correction=False)
    n = int(T.values.sum()); r, c = T.shape
    phi2 = max(0.0, chi / n - (r - 1) * (c - 1) / (n - 1))
    rc = r - (r - 1) ** 2 / (n - 1); cc = c - (c - 1) ** 2 / (n - 1)
    kc = min(rc - 1, cc - 1)
    return dict(n=n, chi2=float(chi), dof=int(dof), p_asym=float(p),
                cramers_v=float(math.sqrt(chi / (n * min(r - 1, c - 1)))),
                cramers_v_bias_corrected=float(math.sqrt(phi2 / kc)) if kc > 0 else 0.0)

def corr(a, b):
    a = np.asarray(a, float).ravel(); b = np.asarray(b, float).ravel()
    return float(np.corrcoef(a, b)[0, 1])

out = {'class_definition': '1 + ((day_of_month - 1) mod 9)', 'splits': {}}
fixed = sorted(ns['FIXED_HOLIDAYS'])
out['fixed_holidays'] = [dict(month=m, day=d, day_class=1 + ((d - 1) % 9)) for m, d in fixed]
out['easter_definition'] = 'Easter Sunday and the days immediately before and after it (Easter Saturday to Easter Monday)'

# A synthetic calendar: one entry per valid date, independent of any person.
first = pd.Timestamp(int(df.year.min()), 1, 1); last = pd.Timestamp(int(df.year.max()), 12, 31)
cal = pd.DataFrame({'dob_dt': pd.date_range(first, last, freq='D')})
cal['year'] = cal.dob_dt.dt.year; cal['month'] = cal.dob_dt.dt.month; cal['day'] = cal.dob_dt.dt.day
cal['zodiac'] = [ns['zodiac'](m, d) for m, d in zip(cal.month, cal.day)]
cal['cls'] = 1 + ((cal.day - 1) % 9)
ech = {int(y): ns['easter'](int(y)) for y in cal.year.unique()}
fixed_set = set(fixed)
cal['hol'] = [int((m, d) in fixed_set or abs((t - ech[int(y)]).days) <= 1)
              for t, y, m, d in zip(cal.dob_dt, cal.year, cal.month, cal.day)]
out['synthetic_calendar'] = dict(start_year=int(df.year.min()), end_year=int(df.year.max()), n_dates=len(cal),
                                 holiday=table(cal.hol, cal.cls), zodiac=table(cal.zodiac, cal.cls))

# Each distinct full date must determine holiday, zodiac and class.
g = df.groupby('dob_dt')
out['determinism'] = dict(unique_dates=int(df.dob_dt.nunique()),
                          dates_with_conflicting_holiday=int((g.holiday.nunique() > 1).sum()),
                          dates_with_conflicting_zodiac=int((g.zodiac.nunique() > 1).sum()),
                          dates_with_conflicting_class=int((g.cls.nunique() > 1).sum()))

late_dec = (df.month == 12) & (df.day >= 22)
sun = np.load('/workspace/cp_work/day_number_scan_cache/sun_lon_0900.npy')
signs = ['Aries','Taurus','Gemini','Cancer','Leo','Virgo','Libra','Scorpio','Sagittarius','Capricorn','Aquarius','Pisces']
astro_sign = np.array(signs)[(sun // 30).astype(int) % 12]
out['zodiac_label_check'] = dict(
    agreement_with_sun_at_0900=float((astro_sign == df.zodiac.values).mean()),
    late_december_n=int(late_dec.sum()),
    late_december_labels={str(k): int(v) for k, v in df.loc[late_dec, 'zodiac'].value_counts().items()},
    corrected_agreement_with_sun=None)

# Fix variant: correct only the stray last entry, retaining all other boundaries.
Z = list(ns['ZODIAC'])
def zodiac_corrected(m, d):
    prev = 'Capricorn'
    for (mm, dd), name in Z[:-1]:
        if (m, d) < (mm, dd):
            return prev
        prev = name
    return prev
df['zodiac_corrected'] = [zodiac_corrected(m, d) for m, d in zip(df.month, df.day)]
out['zodiac_label_check']['corrected_agreement_with_sun'] = float((astro_sign == df.zodiac_corrected.values).mean())

rng = np.random.default_rng(20261231)
for split, m in masks.items():
    sub = df.loc[m].reset_index(drop=True)
    y = sub.cls.values.astype(int)
    h = (sub.holiday == 'holiday').values
    is_fixed = np.array([(a, b) in fixed_set for a, b in zip(sub.month, sub.day)])
    # Calendar table with the same distribution of birth years, but no person attributes.
    yc = sub.year.value_counts().to_dict()
    csub = cal[cal.year.isin(yc.keys())].copy()
    cw = csub.year.map(lambda yy: yc[yy] / (366 if calendar.isleap(int(yy)) else 365)).values

    def weighted(attr):
        levels = sorted(pd.unique(csub[attr]))
        T = np.zeros((len(levels), 9))
        mp = {v: i for i, v in enumerate(levels)}
        np.add.at(T, (csub[attr].map(mp).values, csub.cls.values - 1), cw)
        return T, levels

    def align(attr, levels):
        return pd.crosstab(pd.Series(np.asarray(attr)), pd.Series(y)).reindex(index=levels, columns=range(1, 10), fill_value=0).values.astype(float)

    csub['holiday_s'] = np.where(csub.hol == 1, 'holiday', 'not_holiday')
    comparisons = {}
    for name, actual, synthetic in [
        ('holiday_birth', sub.holiday.values, 'holiday_s'),
        ('zodiac_sign', sub.zodiac.values, 'zodiac')]:
        E, levels = weighted(synthetic)
        O = align(actual, levels)
        # Row-normalised distributions show whether each calendar group has the expected day classes.
        Er = E / np.maximum(E.sum(1, keepdims=True), 1e-12)
        Or = O / np.maximum(O.sum(1, keepdims=True), 1e-12)
        res = dict(actual=table(actual, y),
                   row_probability_correlation_with_synthetic_calendar=corr(Or - Or.mean(0), Er - Er.mean(0)))
        comparisons[name] = res

    H = weighted('holiday_s')
    E, levels = H
    holiday_row = int(np.flatnonzero(np.array(levels) == 'holiday')[0])
    comparisons['holiday_birth'].update(
        n_holiday=int(h.sum()),
        fixed_holiday_only=table(sub.holiday[is_fixed | ~h], y[is_fixed | ~h]),
        holiday_class_counts=np.bincount(y[h], minlength=10)[1:].astype(int).tolist(),
        holiday_class_share=(np.bincount(y[h], minlength=10)[1:] / h.sum()).round(5).tolist(),
        synthetic_holiday_class_share=(E[holiday_row] / E[holiday_row].sum()).round(5).tolist(),
        nonholiday_class_share=(np.bincount(y[~h], minlength=10)[1:] / (~h).sum()).round(5).tolist())

    # Negative control: replace each person's day by a uniformly random day within the same birth month/year.
    # The attributes and the new class are both recomputed from that same artificial date.
    dims = np.array([calendar.monthrange(int(a), int(b))[1] for a, b in zip(sub.year, sub.month)])
    sims = {'holiday_birth': [], 'zodiac_sign': []}
    for _ in range(30):
        nd = np.floor(rng.random(len(sub)) * dims).astype(int) + 1
        ny = 1 + ((nd - 1) % 9)
        nh = []
        for a, b, dd, orig in zip(sub.year.values, sub.month.values, nd, sub.dob_dt.values):
            dt = datetime.date(int(a), int(b), int(dd))
            e = ech.get(int(a))
            nh.append(int((int(b), int(dd)) in fixed_set or (e is not None and abs((dt - e.date()).days) <= 1)))
        nz = [ns['zodiac'](int(b), int(dd)) for b, dd in zip(sub.month.values, nd)]
        sims['holiday_birth'].append(table(nh, ny))
        sims['zodiac_sign'].append(table(nz, ny))
    for name, vals in sims.items():
        vs = [v['cramers_v'] for v in vals]
        comparisons[name]['simulated_dates'] = dict(
            n_simulations=len(vals), mean_cramers_v=float(np.mean(vs)), min_cramers_v=float(np.min(vs)),
            max_cramers_v=float(np.max(vs)),
            n_significant_005=int(sum(v['p_asym'] < .05 for v in vals)))

    comparisons['zodiac_corrected_december'] = table(sub.zodiac_corrected, y)
    comparisons['zodiac_from_sun_0900'] = table(astro_sign[m], y)

    comp_details = []
    for mo, da in fixed:
        comp_details.append(dict(month=mo, day=da, day_class=1 + ((da - 1) % 9),
                                 n=int(((sub.month == mo) & (sub.day == da)).sum())))
    comparisons['holiday_birth']['fixed_holiday_counts'] = comp_details
    comparisons['holiday_birth']['n_movable_easter_only'] = int((h & ~is_fixed).sum())

    # Within fixed (month, day), holiday, zodiac and day class are all constant: nothing remains to test.
    comparisons['month_day_check'] = dict(
        groups=int(sub.groupby(['month', 'day']).ngroups),
        groups_with_multiple_day_classes=int((sub.groupby(['month', 'day']).cls.nunique() > 1).sum()),
        groups_with_multiple_zodiac_signs=int((sub.groupby(['month', 'day']).zodiac.nunique() > 1).sum()),
        groups_with_multiple_holiday_values=int((sub.groupby(['month', 'day']).holiday.nunique() > 1).sum()))
    out['splits'][split] = comparisons

def power_row(n, r, alpha=0.05):
    dof = (r - 1) * 8
    crit = chi2.ppf(1 - alpha, dof)
    from scipy.optimize import brentq
    lam = brentq(lambda l: ncx2.sf(crit, dof, l) - .8, 1e-9, 1e5)
    return dict(categories=r, dof=dof, alpha=alpha, noncentrality=float(lam),
                mde_cramers_v=float(math.sqrt(lam / (n * min(r - 1, 8)))))

nprobes = len(results['discovery_train']['ranked'])
splits = results['dataset']['splits']
power = {'alpha': .05, 'power': .8, 'groups': {}, 'per_probe': {}}
for label, n in [('uncleaned_32049', 32049), ('cleaned_all', results['dataset']['n_clean']),
                 ('cleaned_train', splits['train']), ('cleaned_val_test', splits['val'] + splits['test'])]:
    power['groups'][label] = dict(n=int(n), binary=power_row(n, 2), nine_categories=power_row(n, 9),
                                  twelve_categories=power_row(n, 12),
                                  binary_bonferroni=power_row(n, 2, .05 / nprobes),
                                  nine_categories_bonferroni=power_row(n, 9, .05 / nprobes))
for p in results['discovery_train']['categorical']:
    power['per_probe'][p['probe']] = dict(
        train=power_row(splits['train'], p['n_categories']),
        val_test=power_row(splits['val'] + splits['test'], p['n_categories']))

def acc_power(n, K):
    se = math.sqrt((1 / K) * (1 - 1 / K) / n)
    return float(1 / K + (norm.ppf(.95) + norm.ppf(.8)) * se)
power['balanced_accuracy'] = {
    'day_number_val_test': dict(n=splits['val'] + splits['test'], mde=acc_power(splits['val'] + splits['test'], 9)),
    'day_number_train': dict(n=splits['train'], mde=acc_power(splits['train'], 9)),
    'season_test': dict(n=splits['test'], mde=acc_power(splits['test'], 4))}
out['corrected_power'] = power
print('computed calendar checks')

# Individual day heaping significance, two-sided.
heap = results['day_of_month_heaping']['all_clean']
ps = {str(i + 1): float(min(1, 31 * 2 * norm.sf(abs(z)))) for i, z in enumerate(heap['z'])}
out['heaping_bonferroni_two_sided'] = ps
tr = np.array(results['day_of_month_heaping']['train']['z'])
ho = np.array(results['day_of_month_heaping']['val_test']['z'])
out['heaping_train_vs_heldout_correlation'] = corr(tr, ho)

with open(OUT / 'calendar_verification.json', 'w') as f:
    json.dump(out, f, indent=1)
print('written calendar_verification.json')
