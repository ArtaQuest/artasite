#!/usr/bin/env python3
"""Add completed restricted-class and Track B baseline results to the previous v4 report."""
import json, hashlib
from pathlib import Path

S=Path('/workspace/gender_fb/season_astro')
load=lambda f:json.loads((S/f).read_text())
prev=(S/'present/results_before_partial.md')
if not prev.exists():prev.write_text((S/'RESULTS.md').read_text())
o=[]
def w(s=''):o.append(s)
def table(h,rows):
 w('| '+' | '.join(h)+' |');w('|'+'---|'*len(h))
 for r in rows:w('| '+' | '.join(str(x) for x in r)+' |')
 w()
def pct(x):return f'{100*x:.2f}%'
def ci(r):return f"[{100*r['ci95'][0]:.2f}, {100*r['ci95'][1]:.2f}]"

F={'new':load('present/frozen_new_base.json'),'old':load('frozen_old_present.json')}
names={'gender':'Gender','season_hemi':'Season, hemisphere-aware','season_north':'Season, no flip (secondary)',
 'daynum':'Day number','sun_sid':'Sidereal Sun','lifepath':'Life Path','occupation':'Occupation'}
def name(h):return names.get(h,'Sidereal '+h[4:].capitalize())
nonface={'Majority class','First name (top 500)','Birth year','Birth year + month','Birth year + month + day',
 'Gender label','Birth year lookup','Birth year + month lookup','Full date lookup'}

title,rest=prev.read_text().split('\n',1)
w('# Astronomical season of birth and joint multi-head classifier — RESULTS');w()
w('## Present-class evaluation — completed baselines');w()
w("Work was wrapped up on 2027-01-01 at about 18:05 (UTC+3) to prioritize a separate phasor-tuning project. "
  "The restricted-class joint training runs had not finished. The previously completed v4 joint-model results are retained below and use the earlier class sets.");w()
w("The fresh snapshot contains 14,428 people: train 11,882 (5,941 M / 5,941 F), validation 950, frozen test 1,596. "
  "Official v5 became available afterward; its successful retry has 12,594 balanced training people. "
  "The v5 joint model is the current training run and includes the present-class rules and the Track B regression head.");w()
w("Each classification head keeps classes with at least 30 training people and at least 10 test people. "
  "Other labels are masked for that head. Chance = 1/K_present. Best non-face baseline is the highest test balanced accuracy "
  "among majority, first-name, birth-year, birth-date and gender baselines on the same restricted set; it excludes the gender label for predicting gender. "
  "p is the permutation p-value of the listed frozen face model.");w()

for which,title2 in [('new','New mixed-gender snapshot'),('old','Old cleaned female set')]:
 w('### '+title2);w()
 rows=[]
 for h,d in F[which]['heads'].items():
  rs=d['predictors']
  nf=[r for r in rs if r['predictor'] in nonface and not(h=='gender' and r['predictor']=='Gender label')]
  best=max(nf,key=lambda r:r['balanced_accuracy'])
  for r in rs:
   if r['predictor'] not in nonface:
    rows.append([name(h),d['K'],r['predictor'],pct(r['balanced_accuracy']),ci(r),pct(d['chance']),
                 best['predictor']+': '+pct(best['balanced_accuracy']),f"{r['p_perm']:.4f}",f"{r.get('q_bh',1):.4f}"])
 table(['Head','K_present','Frozen face probe','Balanced acc.','95% CI','Chance','Best non-face baseline','p','q'],rows)
 w('Retained classes, with training / test counts:');w()
 rows=[]
 for h,d in F[which]['heads'].items():
  c=d['class_map'];get={r['predictor']:r for r in d['predictors']}
  classes=', '.join(f"{n.replace(' (day-number class)','')} ({c['counts']['train'][i]} / {c['counts']['test'][i]})" for i,n in enumerate(c['names']))
  dropped=', '.join(x['name'].replace(' (day-number class)','') for x in c['dropped']) or 'none'
  ms=c['masked']
  val=lambda k:pct(get[k]['balanced_accuracy'])
  rows.append([name(h),d['K'],pct(d['chance']),classes,dropped,f"{ms['train']} / {ms['val']} / {ms['test']}",
               val('Majority class'),val('Birth year lookup'),val('Birth year + month lookup')])
 table(['Head','K_present','Chance','Retained classes (train / test)','Dropped','Masked (train / val / test)','Majority','Birth year lookup','Birth year + month lookup'],rows)

w('The new snapshot’s frozen SigLIP2 classification baseline had not been evaluated at wrap-up.');w()
w('## Track B numero-astrological phasor (2D regression)');w()
digest=hashlib.sha256((S/'ArtaCalender/src/chrono_phasor/params/winning_phasor_params.json').read_bytes()).hexdigest()
assert digest=='ca946636efa2402ff3a37dc20c42cc7ca8388f8c0c9d70015f96bd3dce9c26a1'
L=load('phasor_label_stats.json')
w(f"Targets use the canonical `src.chrono_phasor.targets.compute_targets_for_births`. Verified configuration SHA-256: `{digest}`. "
  "Parameters: aligned Chaldean, A_astro 0.03, gamma 0.14976, phase swing 22°, dignity 0.5397, Venus radial epsilon 0.0545, "
  "Pluto mars_co_ruler, equal-area r6 0.344876, beta 0.9, radial span 0.4822, smoothstep order 5. "
  "Birth time is 09:00 local, numerology uses day of month, and 6 is the central disc.");w()
w(f"Computed targets: {L['new']['with_target']:,}/{L['new']['n']:,} new-snapshot people and {L['old']['with_target']:,}/{L['old']['n']:,} old female-set people. "
  f"{L['new']['missing_dob']} new people have no birth date and are masked. The v5 pool also has phasor targets. "
  "Unknown birthplaces use the canonical fallback (09:00 local solar time at longitude 0). "
  "Old female test targets exactly match the previously saved canonical targets.");w()
w("The reusable joint kernel has a linear two-output head, trained with MSE on coordinates standardized on the training split, "
  "and includes this loss in Kendall uncertainty weighting. The learning-curve driver generates these targets for every batch.");w()
w("The joint model's phasor test evaluation was not available at wrap-up. Completed frozen baselines on the old cleaned female test set:");w()
B=load('phasor_old_baselines.json')
rows=[]
for n,r in B['predictors'].items():
 rows.append([n+(' (class-balanced fit)' if r.get('class_balanced_weights') else ''),r['n'],f"{r['r2']:+.4f}",
  f"[{r['ci95'][0]:+.4f}, {r['ci95'][1]:+.4f}]",f"{r['p_perm']:.4f}",pct(r['decoded_balanced_accuracy']),
  f"[{100*r['decoded_ci95'][0]:.2f}, {100*r['decoded_ci95'][1]:.2f}]",f"{r['decoded_p_perm']:.4f}"])
for n,r in B['shuffled'].items():
 rows.append([n+" (mean of 5)",B['n_test'],f"{r['r2']:+.4f}",'—','—',pct(r['decoded_balanced_accuracy']),'—','—'])
table(['Model','Test n','2D R²','95% CI','p','Decoded balanced acc.','Decoded 95% CI','Decoded p'],rows)
w("Ridge settings were selected on validation and refit on train+val. Face embeddings use PCA-256 fitted on training data. "
  "The decoder uses the existing Gaussian class scores, fitted on validation predictions, and equal quotas across classes 1–9. Decoded chance is 11.11%.");w()
w("Earlier female-set results: frozen Round 3 ridge stack R² +0.023 [+0.014, +0.032]; birth year alone +0.025, on the full 2,385-person test set. "
  "On the cleaned 1,809-person subset used above, the earlier stack scored +0.0189. The rerun single-embedding frozen baselines are below the earlier stack; "
  "birth year remains the strongest predictor, and decoded accuracies are close to chance.");w()
w('## Previous completed results: v4 joint model');w()
previous=rest.lstrip('\n')
(S/'RESULTS.md').write_text('\n'.join(o)+'\n'+previous)
print('wrote RESULTS.md')
