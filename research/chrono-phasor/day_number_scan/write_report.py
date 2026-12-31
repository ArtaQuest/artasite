#!/usr/bin/env python3
"""Generate REPORT.md from the aggregate result files."""
import json
from pathlib import Path
import numpy as np

D = Path(__file__).resolve().parent
def load(name): return json.loads((D / name).read_text())
r = load('results.json'); v = load('calendar_verification.json'); s = load('season_results.json')
L = []
def add(x=''): L.append(x)
def pct(x): return f'{100*x:.1f}%'
def ci(p,c): return f'{pct(p)} [{pct(c[0])}, {pct(c[1])}]'
def pv(x): return f'{x:.1e}' if x < .0001 else f'{x:.5f}'.rstrip('0') if abs(x-.00025)<1e-10 else f'{x:.4f}'
def bh(ps):
    p=np.asarray(ps,float); m=len(p); q=np.empty(m); prev=1.
    order=np.argsort(p)
    for rank in range(m,0,-1):
        i=order[rank-1]; prev=min(prev,p[i]*m/rank); q[i]=prev
    return q.tolist()
labels={
 'face_buffalo_l':'Face: buffalo_l','face_adaface_ir101':'Face: AdaFace IR101',
 'image_siglip2-so400m':'Image: SigLIP2 SO400M','image_dinov2-large-reg':'Image: DINOv2-large',
 'image_eva02-large':'Image: EVA02-large','image_convnextv2-large':'Image: ConvNeXt-V2-large',
 'name_top500':'First name (top 500)','name_plus_birth_year':'Name + birth year','birth_year':'Birth year alone'}
def label(x):
    if x.startswith('embedding_'): return labels.get(x[10:],x)
    return labels.get(x,x.replace('_',' '))

ds=r['dataset']; sp=ds['splits']
add('# Day-number scan and season of birth'); add()
add(f"Both analyses use the same cleaned dataset of **{ds['n_clean']:,} people**: {sp['train']:,} train, {sp['val']:,} validation and {sp['test']:,} test. Photo features are per-person centroids over the 98,302 retained images. Only aggregate results are stored here."); add()
add('## 1. Day-number scan'); add()
add("Target: class = 1 + ((day of month − 1) mod 9), nine classes. Chance balanced accuracy is 11.1%. Discovery used the training split; held-out evaluation combined validation and test (3,647 people)."); add()
add('### Ranked probes'); add()
add("Probes are ranked by training permutation p-value. BH q covers all 23 discovery probes. Categories with fewer than 30 training people were pooled into \"other\". Plain Cramér's V is inflated when a probe has many categories, especially in the smaller held-out set, so the bias-corrected value is also shown."); add()
add("| Rank | Probe | Train Cramér's V | Train V, bias-corrected | Train p | Train BH q | Held-out V | Held-out V, bias-corrected | Held-out p |")
add('|---:|---|---:|---:|---:|---:|---:|---:|---:|')
cat={x['probe']:x for x in r['discovery_train']['categorical']}
emb={x['probe']:x for x in r['discovery_train']['embeddings']}
held={x['probe']:x for x in r['heldout_all_categorical']}
conf={x['probe']:x for x in r['confirmation_val_test']['results']}
for x in r['discovery_train']['ranked']:
 p=x['probe']
 if p in cat:
  a=cat[p]; h=held[p]; hp=conf[p]['p_perm'] if p in conf else h['p_perm']
  add(f"| {x['rank']} | {label(p)} | {a['cramers_v']:.4f} | {a['cramers_v_bias_corrected']:.4f} | {pv(a['p_perm'])} | {pv(x['q_bh'])} | {h['cramers_v']:.4f} | {h['cramers_v_bias_corrected']:.4f} | {pv(hp)} |")
 else:
  a=emb[p]; hp=pv(conf[p]['p_perm']) if p in conf else '—'
  add(f"| {x['rank']} | {label(p)} | {a['train_cv_cramers_v']:.4f} | {a['train_cv_cramers_v_bias_corrected']:.4f} | {pv(a['p_perm'])} | {pv(x['q_bh'])} | {a['heldout_cramers_v']:.4f} | — | {hp} |")
add()
add("Categorical tests use 2,000 permutations, or 4,000 for held-out confirmation of the top categorical probes. Embedding discovery uses 200 permutations. The smallest attainable permutation p-values are therefore 0.0005, 0.00025 and 0.0050 respectively. Asymptotic training p-values are "+pv(cat['holiday_birth']['p_asym'])+" for holiday birth and "+pv(cat['zodiac_sign']['p_asym'])+" for zodiac sign. For embeddings, V compares predicted and true classes."); add()

add('### Confirmation of the top five'); add()
add('| Probe | Held-out p | BH q among the five | Result |'); add('|---|---:|---:|---|')
for p,c in conf.items():
 q=c['q_bh_within_confirmed']
 status='Confirmed, but circular (calendar-derived)' if p in ['holiday_birth','zodiac_sign'] else 'Confirmed' if q<.05 else 'Did not replicate'
 add(f"| {label(p)} | {pv(c['p_perm'])} | {pv(q)} | {status} |")
add()
add(f"Birth country and birth month were significant on train (BH q = 0.026 for both) but did not replicate on held-out people (p = {pv(conf['birth_country']['p_perm'])} and {pv(conf['birth_month']['p_perm'])}). Country's held-out bias-corrected V is zero. Among all 17 categorical probes tested on held-out data, only holiday birth and zodiac sign have BH q < 0.05."); add()

add('### Face and image embeddings'); add()
add("Each embedding was standardized and reduced to 128 principal components fitted on the training portion of each split, followed by class-balanced ridge regression. The ridge penalty was chosen by training cross-validation. Intervals are stratified bootstrap 95% confidence intervals from 2,000 resamples."); add()
add('| Embedding | Train CV balanced accuracy [95% CI] | Permuted-label mean | Train p | Train BH q | Held-out balanced accuracy [95% CI] |')
add('|---|---:|---:|---:|---:|---:|')
qs={x['probe']:x['q_bh'] for x in r['discovery_train']['ranked']}
for p,a in emb.items():
 add(f"| {label(p)} | {ci(a['train_cv_balanced_accuracy'],a['train_cv_ci95'])} | {pct(a['train_perm_null_mean'])} | {pv(a['p_perm'])} | {pv(qs[p])} | {ci(a['heldout_balanced_accuracy'],a['heldout_ci95'])} |")
add()
lo=min(a['heldout_balanced_accuracy'] for a in emb.values()); hi=max(a['heldout_balanced_accuracy'] for a in emb.values())
e=conf['embedding_image_dinov2-large-reg']
add(f"All six held-out scores are between {pct(lo)} and {pct(hi)}, and every held-out confidence interval includes 11.1%. DINOv2, the embedding selected for confirmation, has held-out permutation p = {pv(e['p_perm'])}. DINOv2 and EVA02 have training bootstrap intervals slightly above 11.1%, but neither is significant by the training permutation test, and neither shows a held-out signal."); add()

add('### Why holiday birth and zodiac sign are circular'); add()
tr=v['splits']['train']; ho=v['splits']['val_test']; syn=v['synthetic_calendar']
add(f"The day-number class, holiday flag and zodiac sign are all computed from the same birth date. Across the {v['determinism']['unique_dates']:,} distinct birth dates in the data, no date has conflicting values for any of these quantities. The month and day alone fix both the day-number class and the zodiac sign; the only holiday variation within a month and day comes from Easter."); add()
add("- **Holidays.** The flag covers twelve fixed dates plus Easter Saturday, Easter Sunday and Easter Monday. Each fixed holiday always falls in one day-number class: 1 January is class 1, 25 December is class 7, and 4 July, 31 October and 31 December are class 4. No fixed holiday is class 3 or class 9.")
add(f"- **Zodiac.** Each sign runs from roughly the 20th of one month to around the 20th of the next. Because the boundaries differ and the day-number classes cover unequal numbers of days, the day-number distribution differs slightly between signs. The scan uses fixed conventional zodiac boundaries, which agree with the Sun's position at 09:00 for {pct(v['zodiac_label_check']['agreement_with_sun_at_0900'])} of people."); add()
add(f"The same tests were run on dates unrelated to individual people: every date from {syn['start_year']} to {syn['end_year']}, and 30 artificial datasets per split in which each birthday was replaced by a random day in the same month and year. Both the attribute and the class were recomputed from each artificial date."); add()
add('| Probe | Actual train V | Actual held-out V | Synthetic calendar V | Simulated train V, mean [range] | Simulated held-out V, mean [range] |')
add('|---|---:|---:|---:|---:|---:|')
for p,k in [('holiday_birth','holiday'),('zodiac_sign','zodiac')]:
 a=tr[p]; b=ho[p]; sa=a['simulated_dates']; sb=b['simulated_dates']
 add(f"| {label(p)} | {a['actual']['cramers_v']:.4f} | {b['actual']['cramers_v']:.4f} | {syn[k]['cramers_v']:.4f} | {sa['mean_cramers_v']:.4f} [{sa['min_cramers_v']:.4f}, {sa['max_cramers_v']:.4f}] | {sb['mean_cramers_v']:.4f} [{sb['min_cramers_v']:.4f}, {sb['max_cramers_v']:.4f}] |")
add()
add('| Day-number class | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 |')
add('|---|'+'---:|'*9)
for title,arr in [('Holiday births, train',tr['holiday_birth']['holiday_class_share']),('Holiday births, held-out',ho['holiday_birth']['holiday_class_share']),('Holiday dates, synthetic calendar',tr['holiday_birth']['synthetic_holiday_class_share']),('Non-holiday births, train',tr['holiday_birth']['nonholiday_class_share'])]:
 add('| '+title+' | '+' | '.join(pct(x) for x in arr)+' |')
add()
ntrain=sum(tr[p]['simulated_dates']['n_significant_005'] for p in ['holiday_birth','zodiac_sign'])
nheld=sum(ho[p]['simulated_dates']['n_significant_005'] for p in ['holiday_birth','zodiac_sign'])
add(f"Artificial dates reproduce associations of a similar size: {ntrain} of 60 simulated training tests and {nheld} of 60 simulated held-out tests were significant at p < 0.05. Zodiac is the weaker association, and the smaller held-out sample detects it in {ho['zodiac_sign']['simulated_dates']['n_significant_005']} of 30 simulations. Computing zodiac from the actual solar longitude preserves the association (train V = {tr['zodiac_from_sun_0900']['cramers_v']:.4f}; held-out V = {ho['zodiac_from_sun_0900']['cramers_v']:.4f}, p = {pv(ho['zodiac_from_sun_0900']['p_asym'])}). These confirmed results are properties of the calendar and say nothing independent about the people."); add()

add('### Power'); add()
add("Minimum detectable Cramér's V at 80% power and α = 0.05, calculated with the non-central chi-square distribution. A binary attribute against nine classes has 8 degrees of freedom; a nine-category attribute has 64. The original summary power values used 1 and 8 degrees of freedom and were over-optimistic. They are corrected in ~~results.json~~ and ~~day_number_scan.py~~; the per-probe values were already correct.".replace('~~','~CODE~')); add()
pw=v['corrected_power']
add('| Dataset | n | Binary attribute | 9-category attribute | 12-category attribute | 9-category attribute, α = 0.05/23 |')
add('|---|---:|---:|---:|---:|---:|')
for k,title in [('uncleaned_32049','Original dataset'),('cleaned_all','Cleaned, all'),('cleaned_train','Cleaned train'),('cleaned_val_test','Cleaned validation + test')]:
 g=pw['groups'][k]
 add(f"| {title} | {g['n']:,} | {g['binary']['mde_cramers_v']:.4f} | {g['nine_categories']['mde_cramers_v']:.4f} | {g['twelve_categories']['mde_cramers_v']:.4f} | {g['nine_categories_bonferroni']['mde_cramers_v']:.4f} |")
add()
per=pw['per_probe']
add(f"Across individual categorical probes, the minimum detectable V ranges from {min(x['train']['mde_cramers_v'] for x in per.values()):.4f} to {max(x['train']['mde_cramers_v'] for x in per.values()):.4f} on train and from {min(x['val_test']['mde_cramers_v'] for x in per.values()):.4f} to {max(x['val_test']['mde_cramers_v'] for x in per.values()):.4f} on held-out data. A normal approximation puts the smallest detectable balanced accuracy at about {pct(pw['balanced_accuracy']['day_number_val_test']['mde'])} for day number on held-out data and {pct(pw['balanced_accuracy']['season_test']['mde'])} for four-way season on test data (one-sided α = 0.05, 80% power). Very weak associations are detectable, but effects below these thresholds cannot be ruled out."); add()

add('### Day-of-month heaping'); add()
h=r['day_of_month_heaping']; ha=h['all_clean']
add("Expected counts assume a uniform day within each person's birth month and year. The table shows the four most over-represented days and the two most under-represented days."); add()
add('| Day | Day-number class | Observed | Expected | Observed / expected | z, all cleaned | z, train | z, held-out |')
add('|---:|---:|---:|---:|---:|---:|---:|---:|')
for x in h['most_overrepresented_days'][:4]+h['most_underrepresented_days'][:2]:
 i=x['day']-1
 add(f"| {x['day']} | {x['cls']} | {ha['observed'][i]} | {ha['expected'][i]:.1f} | {ha['ratio'][i]:.3f} | {ha['z'][i]:+.2f} | {h['train']['z'][i]:+.2f} | {h['val_test']['z'][i]:+.2f} |")
add()
add("Days 19, 18 and 10 are about 8–9% above expectation (z ≈ 2.4–2.5); day 14 is weaker (z = 1.91). No individual day remains significant after Bonferroni correction across 31 days."); add()
add('| Dataset | n | χ² (30 df) | p |'); add('|---|---:|---:|---:|')
for k,title in [('all_clean','Cleaned, all'),('train','Cleaned train'),('val_test','Cleaned validation + test'),('uncleaned_all_32049','Original dataset')]:
 a=h[k]; add(f"| {title} | {a['n']:,} | {a['chi2_gof']:.2f} | {pv(a['p_gof'])} |")
add()
rd=h['round_day_preference_all_clean']; cd=h['class_distribution_vs_calendar_expectation']; tc=ds['class_counts']['train']
add(f"Overall day counts differ from a uniform calendar, but the particular days do not agree between splits: the correlation between training and held-out day z-scores is {v['heaping_train_vs_heldout_correlation']:.2f}. There is little evidence of a preference for round dates: day 1 has z = {rd['day_1']['z']:+.2f}, day 15 has z = {rd['day_15']['z']:+.2f}, and days 5, 10, 15, 20, 25 and 30 combined have z = {rd['days_ending_in_0_or_5']['z']:+.2f}."); add()
add(f"The nine day-number classes also differ from calendar expectation (χ² = {cd['chi2']:.2f}, 8 df, p = {pv(cd['p'])}). The splits have different class distributions: training class 1 has {tc['1']:,} people ({pct(tc['1']/sp['train'])}), versus {100*min(tc.values())/sp['train']:.1f}% for the smallest training class, while validation and test classes are each close to 11%. The existing splits were retained."); add()

add('## 2. Season of birth (astrological)'); add()
de=s['definition']
add("The primary season comes from the Sun's tropical ecliptic longitude at 09:00 local civil time on the birth date, using the phasor ephemeris. The boundaries are each year's equinoxes and solstices. There is no hemisphere flip."); add()
add('| Season | Sun longitude | Signs | People | Test people |'); add('|---|---|---|---:|---:|')
for name,deg,sg in [('spring','0°–90°','Aries–Gemini'),('summer','90°–180°','Cancer–Virgo'),('autumn','180°–270°','Libra–Sagittarius'),('winter','270°–360°','Capricorn–Pisces')]:
 add(f"| {name.capitalize()} | {deg} | {sg} | {de['counts']['astrological'][name]:,} | {de['counts']['astrological_by_split']['test'][name]:,} |")
add()
bt=de['birth_time']
add(f"{bt['n_civil_0900']:,} people used 09:00 civil time; the {bt['n_fallback_ungeocoded']:,} whose birthplace could not be geocoded used fallback time 09:00 at longitude 0. Meteorological seasons (December–February winter, March–May spring, June–August summer, September–November autumn), also without a hemisphere flip, agree with astrological seasons for {pct(de['agreement_astro_vs_meteorological'])} of people."); add()
add('### Fitting methods'); add()
add(f"All models are class-balanced multinomial logistic regressions, refitted on train + validation after selecting C, and evaluated on the {sp['test']:,} test people. Chance is 25%. Names use the 500 most frequent first names in train plus an other-names column; birth year uses a cubic spline. Confidence intervals are 2,000-resample stratified bootstrap intervals. Permutation tests shuffle test labels while keeping predictions fixed."); add()
add("- **buffalo_l and AdaFace (original method):** 128 PCA components fitted on train; C selected from 0.001, 0.01, 0.1, 1 and 10 by five-fold training cross-validation; lbfgs with up to 5,000 iterations; 2,000 permutations. The shuffled-label control repeated the full pipeline 20 times. These are the results retained from the initial run. Because that run saved its detailed output only at the end, each selected final model was refitted once to recover the confidence interval, macro-F1 and confusion matrix. Both refits exactly reproduced the logged test accuracy.")
add("- **All remaining predictors and the meteorological comparison (lighter method):** the initial run was stopped during SigLIP2, after more than 40 minutes on that predictor. Image embeddings were reduced to 256 PCA components fitted on train only. C was selected from 0.001, 0.01, 0.1 and 1 using the single train/validation split, without cross-validation. lbfgs was limited to 300 iterations, and each test used 1,000 permutations. One shuffled-label control per predictor repeated the same lighter pipeline, including C selection, with labels permuted within each split.")
add()
nf=sum(x['fit_summary']['n_fits'] for x in s['predictors_astrological']+s['predictors_meteorological'])
nc=sum(x['fit_summary']['n_not_converged'] for x in s['predictors_astrological']+s['predictors_meteorological'])
add(f"Of the {nf} fits in this completion run, {nc} reached the iteration limit without converging. Scores from the two methods are not strictly identical in setup and should be compared with that in mind."); add()

A=s['predictors_astrological']; qsA=bh([x['p_perm'] for x in A])
M=next(x for x in s['predictors_meteorological'] if x['predictor']==s['meteorological_comparison_predictor'])
add('| Target | Predictor | Method | C | Test balanced accuracy [95% CI] | Macro-F1 | Permutation p | BH q | Shuffled control |')
add('|---|---|---|---:|---:|---:|---:|---:|---:|')
def srow(target,x,q):
 method='Original CV' if x['method']=='original_5fold_cv' else 'Lighter'
 add(f"| {target} | {label(x['predictor'])} | {method} | {x['C']:g} | {ci(x['test_balanced_accuracy'],x['ci95'])} | {x['test_macro_f1']:.3f} | {pv(x['p_perm'])} | {pv(q) if q is not None else '—'} | {pct(x['shuffled_control']['mean_test_balanced_accuracy'])} |")
for x,q in zip(A,qsA): srow('Astrological',x,q)
srow('Meteorological (comparison)',M,None)
add()
add(f"BH q adjusts across the {len(A)} astrological predictors. The meteorological comparison uses {label(M['predictor'])}, {s['meteorological_comparison_rule']}. Its C was then selected separately for the meteorological target using validation data."); add()

add('### Confusion matrices'); add()
add("Rows are true seasons and columns are predicted seasons."); add()
for target,x in [('Astrological',x) for x in A]+[('Meteorological',M)]:
 add(f"**{target}: {label(x['predictor'])}**"); add()
 add('| True \\ predicted | Spring | Summer | Autumn | Winter |')
 add('|---|---:|---:|---:|---:|')
 for name,row in zip(de['season_order'],x['confusion_matrix']):
  add(f"| {name.capitalize()} | "+' | '.join(str(int(z)) for z in row)+' |')
 add()

add('### Season and metadata'); add()
add("Chi-square tests of astrological season against profession, birth country and birth decade. Categories with fewer than 30 training people were pooled. BH q covers the nine tests below."); add()
meta=[x for x in s['metadata_chi2'] if x['target']=='astrological']; mq=bh([x['p_perm'] for x in meta])
add("| Attribute | Split | n | Categories | χ² | df | Cramér's V | Permutation p | BH q |")
add('|---|---|---:|---:|---:|---:|---:|---:|---:|')
scope={'all_clean':'All cleaned','train':'Train','val_test':'Validation + test'}
for x,q in zip(meta,mq):
 add(f"| {label(x['attribute'])} | {scope[x['scope']]} | {x['n']:,} | {x['categories']} | {x['chi2']:.1f} | {x['dof']} | {x['cramers_v']:.4f} | {pv(x['p_perm'])} | {pv(q)} |")
add()

add('## Conclusion'); add()
add(f"**Day number.** No tested attribute independent of the calendar predicts the day-number class on held-out people. The six face and image embeddings score {pct(lo)}–{pct(hi)} against 11.1% chance. Holiday birth and zodiac sign replicate only because they are derived from the same birth date as the target. The training associations with birth country and month did not replicate."); add()
raw=[(x,q) for x,q in zip(A,qsA) if x['p_perm']<.05]
adj=[(x,q) for x,q in zip(A,qsA) if q<.05]
alo=min(x['test_balanced_accuracy'] for x in A); ahi=max(x['test_balanced_accuracy'] for x in A)
best=max(A,key=lambda x:x['test_balanced_accuracy'])
text=f"**Season of birth.** Astrological four-way test accuracy ranges from {pct(alo)} to {pct(ahi)}, against 25% chance. The highest is {label(best['predictor'])} at {ci(best['test_balanced_accuracy'],best['ci95'])} (p = {pv(best['p_perm'])}). "
if adj:
 text+="After correction for multiple predictors, the above-chance results are "+", ".join(f"{label(x['predictor'])} ({pct(x['test_balanced_accuracy'])}, q = {pv(q)})" for x,q in adj)+". "
elif raw:
 text+="Uncorrected p-values below 0.05 occur for "+", ".join(f"{label(x['predictor'])} (p = {pv(x['p_perm'])}, q = {pv(q)})" for x,q in raw)+". None survives correction across predictors, so this is not reliable evidence of a predictive signal. "
else:
 text+="No predictor is significantly above chance at p < 0.05. "
text+=f"The meteorological comparison ({label(M['predictor'])}) scores {ci(M['test_balanced_accuracy'],M['ci95'])}, p = {pv(M['p_perm'])}. "
ms=[x for x,q in zip(meta,mq) if q<.05]
if ms:
 text+="Metadata associations with astrological season that remain significant after correction: "+", ".join(f"{label(x['attribute'])} ({scope[x['scope']].lower()}, V = {x['cramers_v']:.3f})" for x in ms)+". "
else:
 text+="None of the metadata associations with astrological season is significant after correction."
add(text); add()
if adj and ahi<.30:
 add("Any season predictor that exceeds chance is still close to 25%, and is not useful for determining an individual's birth season."); add()
add("The test split had already been used in earlier experiments on this project, so these are not results from a completely untouched evaluation."); add()
add('## Files'); add()
for a,b in [('day_number_scan.py','results.json: day-number scan'),('verify_calendar_circularity.py','calendar_verification.json: calendar circularity checks and detailed power calculations'),('season_of_birth.py','season_results.json: season-of-birth analysis, including all confusion matrices'),('write_report.py','REPORT.md')]:
 add(f'- ~CODE~{a}~CODE~ → ~CODE~{b.split(": ")[0]}~CODE~' + (': '+b.split(': ',1)[1] if ': ' in b else ''))
add()
add("The scripts read local data from ~CODE~/workspace/cp_work/~CODE~; that data and the cached embeddings are not part of the repository.")
(D/'REPORT.md').write_text(('\n'.join(L)+'\n').replace('~CODE~',chr(96)))
print('written',D/'REPORT.md')
