#!/usr/bin/env python3
"""Select the joint model on validation and write RESULTS.md for present-class heads."""
import json, os
import numpy as np, pandas as pd

OUT=os.path.dirname(os.path.abspath(__file__))+'/'
def load(f): return json.load(open(OUT+f))
RUNS={
 'base8':('present/out_artafather/base8','SigLIP2 Base, 224 px, 8 epochs (reference)'),
 'base12':('present/out_artafather/base12','SigLIP2 Base, 224 px, 12 epochs'),
 'highres320':('present/out_arash0ash/highres320','SigLIP2 Base, 320 px, 8 epochs'),
 'so400m':('present/out_arash0ash/so400m','SigLIP2 SO400M, 224 px, 5 epochs'),
}
RUNS.update({
 'phasor_base8':('present/out_ashranet/base8','SigLIP2 Base, 224 px, 8 epochs + Track B phasor'),
 'phasor_base12':('present/out_ashranet/base12','SigLIP2 Base, 224 px, 12 epochs + Track B phasor'),
 'phasor_highres320':('present/out_final/highres320','SigLIP2 Base, 320 px, 8 epochs + Track B phasor'),
 'phasor_so400m':('present/out_final/so400m','SigLIP2 SO400M, 224 px, 5 epochs + Track B phasor'),
})
R={k:load(d+'/metrics_multihead.json') for k,(d,_) in RUNS.items() if os.path.exists(OUT+d+'/metrics_multihead.json')}
if not R: raise SystemExit('No completed joint runs')

def selected_val(m): return m['inference']['validation'][m['inference']['selected']]
ref=R.get('base8')
choice='base8' if ref is not None else next(iter(R))
decisions={}
for k,m in R.items():
 if k=='base8' or ref is None:
  decisions[k]='reference'; continue
 a=selected_val(ref); b=selected_val(m)
 safe=all(b['balanced_accuracy'][h]>=a['balanced_accuracy'][h]-0.005 for h in ('gender','occupation'))
 if safe and b['score']>a['score']:
  decisions[k]='validation improvement'
  if selected_val(R[choice])['score']<b['score']: choice=k
 else: decisions[k]='not kept'

ph_runs=[k for k in R if R[k].get('phasor')]
if ph_runs:
 original_choice=choice
 refp='phasor_base8' if 'phasor_base8' in R else ph_runs[0]
 choice=refp
 for k in ph_runs:
  if k==refp:
   decisions[k]='reference with phasor';continue
  a=selected_val(R[refp]);b=selected_val(R[k])
  safe=all(b['balanced_accuracy'][h]>=a['balanced_accuracy'][h]-0.005 for h in ('gender','occupation'))
  if safe and b['score']>a['score']:
   decisions[k]='validation improvement'
   if selected_val(R[choice])['score']<b['score']:choice=k
  else:decisions[k]='not kept'
 for k in R:
  if k not in ph_runs:decisions[k]='ablation without phasor'

M=R[choice]
F={'new':load('frozen_new_present.json'),'old':load('frozen_old_present.json')}
P=pd.read_csv(OUT+'snapshot_present/clean_people.csv')
PH=pd.read_csv(OUT+'snapshot_present/clean_photos.csv',usecols=['slug','crop_rel'])
T=pd.read_csv(OUT+RUNS[choice][0]+'/test_preds_multihead.csv')
ft=set(pd.read_csv(OUT+'snapshot_present/frozen_test_ids.csv').slug.astype(str))
assert set(T.slug.astype(str))==ft

BODIES=['moon','mercury','venus','mars','jupiter','saturn','uranus','neptune','pluto','rahu']
HEADS=['gender','season_hemi','season_north','daynum','sun_sid','lifepath','occupation']+['sid_'+b for b in BODIES]
NAMES={'gender':'Gender','season_hemi':'Season, hemisphere-aware','season_north':'Season, no flip (secondary)',
 'daynum':'Day number','sun_sid':'Sidereal Sun','lifepath':'Life Path','occupation':'Occupation','sid_rahu':'Sidereal Rahu'}
for b in BODIES[:-1]: NAMES['sid_'+b]='Sidereal '+b.capitalize()
NONFACE={'Majority class','First name (top 500)','Birth year','Birth year + month','Birth year + month + day',
 'Gender label','Birth year lookup','Birth year + month lookup','Full date lookup'}
def pct(x):return f'{100*x:.2f}%'
def ci(r):return f"[{100*r['ci95'][0]:.2f}, {100*r['ci95'][1]:.2f}]"
def pv(x):return '—' if x is None else f'{x:.4f}'
def bh(ps):
 m=len(ps);q=np.ones(m);prev=1.
 order=np.argsort(ps)
 for rank in range(m-1,-1,-1):
  i=order[rank];prev=min(prev,ps[i]*m/(rank+1));q[i]=prev
 return list(q)
Q=dict(zip(M['test'],bh([M['test'][h]['p_perm'] for h in M['test']])))
def get(which,h,name):
 d=F[which]['heads'].get(h)
 return next((r for r in d['predictors'] if r['predictor']==name),None) if d else None
def value(which,h,name):
 r=get(which,h,name)
 return '—' if r is None else pct(r['balanced_accuracy'])
def best_nonface(which,h):
 d=F[which]['heads'].get(h)
 if not d:return None
 rs=[r for r in d['predictors'] if r['predictor'] in NONFACE and not(h=='gender' and r['predictor']=='Gender label')]
 return max(rs,key=lambda r:r['balanced_accuracy'])
def fmt(r):return 'pending' if r is None else f"{r['predictor']}: {pct(r['balanced_accuracy'])}"
def bacc(y,p,k):
 cm=np.bincount(k*y+p,minlength=k*k).reshape(k,k);ok=cm.sum(1)>0
 return float(np.mean(np.diag(cm)[ok]/cm.sum(1)[ok]))

L=pd.read_csv(OUT+'labels_present_bodies.csv')
north=None
d=T.merge(L[['slug','season_north','south']],on='slug',how='left')
cm=F['new']['heads']['season_north']['class_map']
ids=np.array(M['class_map']['season']['original_ids'])
pred=ids[d.season_pred.values.astype(int)]
mapped=np.where(d.south.fillna(0).values.astype(int)==1,(pred+2)%4,pred)
lut={c:i for i,c in enumerate(cm['original_ids'])}
yy=[];pp=[]
for i in range(len(d)):
 if d.season_true.values[i]>=0 and pd.notna(d.season_north.values[i]):
  y=int(d.season_north.values[i]);p=int(mapped[i])
  if y in lut and p in lut: yy.append(lut[y]);pp.append(lut[p])
y=np.array(yy);p=np.array(pp);k=cm['K_present'];b=bacc(y,p,k)
rng=np.random.default_rng(7)
cls=[c for c in range(k) if (y==c).any()]
draws=sum(rng.binomial(int((y==c).sum()),float((p[y==c]==c).mean()),2000)/int((y==c).sum()) for c in cls)/len(cls)
ge=sum(bacc(rng.permutation(y),p,k)>=b-1e-12 for _ in range(2000))
north=dict(n=len(y),balanced_accuracy=b,ci95=[float(np.percentile(draws,2.5)),float(np.percentile(draws,97.5))],p_perm=(1+ge)/2001)

o=[]
def w(s=''):o.append(s)
def table(headers,rows):
 w('| '+' | '.join(headers)+' |')
 w('|'+'---|'*len(headers))
 for r in rows:w('| '+' | '.join(str(x) for x in r)+' |')
 w('')

w('# Astronomical season of birth and joint multi-head classifier — RESULTS\n')

o[-1]=o[-1].rstrip()
w()
w('The Western (tropical) Sun sign head remains removed. All zodiac heads use sidereal (Lahiri) signs.')
w()
tr=P[P.split=='train']
w('## Setup');w()
w(f"- **Data:** no official v5 build had been published. A fresh snapshot was built with the same cleaning, deduplication and 50/50 balancing pipeline to include newly crawled people: **{len(P):,} people**, {len(PH):,} crops. Train {len(tr):,} ({int((tr.label=='M').sum()):,} M / {int((tr.label=='F').sum()):,} F; {int((tr.source=='turkish_hf').sum()):,} Turkish female), validation {int((P.split=='val').sum()):,}, test {int((P.split=='test').sum()):,}. The test set is exactly clean/frozen_test_ids.csv. Previous v4 had 9,256 training people. The old cleaned female set has 25,175 people and keeps its existing split.")
w("- **Class sets:** every head keeps only classes with at least 30 training people and at least 10 test people. People in dropped classes are masked from that head's training loss and from validation and test evaluation. Each output layer has K_present contiguous outputs; the checkpoint stores the mapping to the original labels. The kernel recomputes the class sets for every new batch.")
w("- **Labels:** 09:00 local time at the birthplace (UTC fallback). Skyfield and JPL de421 give geocentric apparent ecliptic longitudes of date, from which the Lahiri ayanamsa is subtracted. Rahu is the mean lunar node. Seasons use exact equinoxes and solstices and are hemisphere-aware.")
w("- **Training:** one shared backbone and 16 jointly trained classification heads plus one 2D Track B regression head, Kendall uncertainty weighting, warmup and cosine learning-rate decay. Every epoch and batch is exactly 50/50 male/female. Non-gender heads use inverse-frequency class weights.")
w(f"- **Selected model:** {RUNS[choice][1]}; best epoch {M['best_epoch']}; inference: **{M['inference']['selected']}**. Selected on validation only.")
w("- **Metrics:** balanced accuracy, stratified bootstrap 95% CI (2,000), permutation p (2,000; minimum about 0.0005). Joint-model BH q is across the 16 trained heads; baseline BH q is across predictors within each head. Test-set counts are used only to define which classes exist, as specified.")
w()
w('## 1. Joint model on the frozen test set');w()
summary=[]
for h in HEADS:
 if h=='season_north':
  j=north;k=F['new']['heads'][h]['K'];q=None
 else:
  jh='season' if h=='season_hemi' else h
  j=M['test'][jh];k=M['K'][jh];q=Q[jh]
 summary.append([NAMES[h],k,pct(j['balanced_accuracy']),ci(j),pct(1/k),fmt(best_nonface('new',h)),pv(j['p_perm']),pv(q)])
headcols=['Head','K_present','Balanced acc.','95% CI','Chance','Best non-face baseline','p','q']
table(headcols,summary)
w('p and q compare against chance. Slow bodies should be compared with birth year.');w()

w('## 2. Retained classes and baselines on the same restricted set');w()
for which,title in [('new','New mixed-gender set'),('old','Old cleaned female set')]:
 w('### '+title);w()
 w('Counts are training / test people. Lookups predict the most common retained class for each birth year, or birth year and month, in train+val.');w()
 rows=[]
 for h in HEADS:
  dd=F[which]['heads'].get(h)
  if dd is None:continue
  c=dd['class_map']
  classes=', '.join(f"{n.replace(' (day-number class)','')} ({c['counts']['train'][i]} / {c['counts']['test'][i]})" for i,n in enumerate(c['names']))
  dropped=', '.join(x['name'].replace(' (day-number class)','') for x in c['dropped']) or 'none'
  ms=c['masked']
  rows.append([NAMES[h],c['K_present'],pct(1/c['K_present']),classes,dropped,f"{ms['train']} / {ms['val']} / {ms['test']}",
   value(which,h,'Majority class'),value(which,h,'Birth year lookup'),value(which,h,'Birth year + month lookup')])
 table(['Head','K_present','Chance','Retained classes (train / test)','Dropped classes','Masked people (train / val / test)','Majority','Birth year lookup','Birth year + month lookup'],rows)

missing={which:[h for h in HEADS if h not in F[which]['heads'] and not(which=='old' and h=='gender')] for which in F}
for which in F:
 if missing[which]:
  w(f"**Incomplete baselines ({which}):** "+', '.join(NAMES[h] for h in missing[which]));w()
for jh,c in M['class_map'].items():
 h='season_hemi' if jh=='season' else jh
 dd=F['new']['heads'].get(h)
 if dd:
  assert [n.replace(' (day-number class)','') for n in c['names']]==dd['class_map']['names'],h
w('The joint model and the new-set baselines use identical class sets.');w()

w('## 3. Model selection on validation');w()
w('The selection score is the mean of gender and occupation balanced accuracy on validation. A candidate replaces the reference only if this score improves and neither head drops by more than 0.5 percentage points. All runs use warmup followed by cosine decay.');w()
rows=[]
for k,(directory,title) in RUNS.items():
 if k not in R:
  rows.append([title,'—','run did not complete','','','','','','']);continue
 m=R[k];inf=m['inference'];cells=[]
 for mode in ['multi','multi_flip','single','single_flip']:
  v=inf['validation'][mode]['balanced_accuracy']
  cells.append(f"{pct(v['gender'])} / {pct(v['occupation'])}")
 rows.append([title,f"{m['best_epoch']}/{m['epochs']}"]+cells+[inf['selected'],pct(selected_val(m)['score']),'**selected**' if k==choice else decisions[k],f"{m['runtime_sec']/60:.1f} min"])
table(['Run','Best epoch','Multi-photo, no flip: gender / occupation','Multi-photo + flip','Single photo, no flip','Single photo + flip','Selected inference','Selection score','Decision','Runtime'],rows)
w('Stored face crops are 224x224, so the 320 px run upsamples them. Multi-photo inference averages logits over all photos of a person; single-photo inference uses the first photo. Flip augmentation averages each photo with its horizontal flip.')
if 'so400m' in R and R['so400m'].get('freeze_fraction',0)>0:
 w(f"The SO400M run froze the first {100*R['so400m']['freeze_fraction']:.0f}% of transformer blocks and fine-tuned the rest, using gradient checkpointing and microbatches of {R['so400m']['micro_batch']}.")
w()

w('## 4. Frozen logistic regression and other baselines');w()
for which,title in [('new','New mixed-gender set'),('old','Old cleaned female set')]:
 w('### '+title);w()
 faces=[]
 for dd in F[which]['heads'].values():
  for r in dd['predictors']:
   if r['predictor'] not in NONFACE and r['predictor'] not in faces:faces.append(r['predictor'])
 rows=[]
 for h in HEADS:
  dd=F[which]['heads'].get(h)
  if not dd:continue
  for name in faces:
   r=get(which,h,name)
   if r:
    rows.append([NAMES[h],dd['K'],name,pct(r['balanced_accuracy']),ci(r),pct(dd['chance']),fmt(best_nonface(which,h)),pv(r['p_perm']),pv(r.get('q_bh'))])
 table(['Head','K_present','Frozen probe','Balanced acc.','95% CI','Chance','Best non-face baseline','p','q'],rows)
 cols=['First name (top 500)','Birth year','Birth year + month','Birth year + month + day','Full date lookup']
 if which=='new':cols.append('Gender label')
 rows=[]
 for h in HEADS:
  if h not in F[which]['heads']:continue
  rows.append([NAMES[h]]+[('—' if h=='gender' and c=='Gender label' else value(which,h,c)) for c in cols])
 table(['Head']+cols,rows)

w('## 5. Selected joint model by gender');w()
rows=[]
for h in M['heads']:
 j=M['test'][h]
 if h=='gender':
  vals=[float((T.loc[T.gender_true==c,'gender_pred']==c).mean()) for c in [1,0]]
 else:
  vals=[j.get('by_gender',{}).get(g,{}).get('balanced_accuracy',float('nan')) for g in ['M','F']]
 rows.append([NAMES['season_hemi' if h=='season' else h],pct(vals[0]),pct(vals[1]),pct(j['accuracy']),pct(j['macro_f1'])])
table(['Head','Male','Female','Accuracy','Macro-F1'],rows)
conf=np.array(M['test']['occupation']['confusion'])
names=M['class_map']['occupation']['names']
rows=[]
for i,n in enumerate(names):
 row=conf[i].copy();row[i]=-1;j=int(row.argmax())
 rows.append([n,int(conf[i].sum()),pct(conf[i,i]/max(1,conf[i].sum())),f'{names[j]} ({int(conf[i,j])})' if conf[i,j]>0 else '—'])
table(['Occupation','Test n','Recall','Most common wrong prediction'],rows)

w('## 6. Moon sensitivity to birth time');w()
ok=L.sid_moon.notna()
a=L.loc[ok,'sid_moon_0000']!=L.loc[ok,'sid_moon'];b=L.loc[ok,'sid_moon_2359']!=L.loc[ok,'sid_moon']
old=load('label_stats_bodies.json')['old_female']
table(['Dataset','00:00 differs from 09:00','23:59 differs from 09:00','Either differs'],[
 ['New mixed-gender set',pct(a.mean()),pct(b.mean()),pct((a|b).mean())],
 ['Old cleaned female set',pct(old['moon_change_0000']),pct(old['moon_change_2359']),pct(old['moon_change_either'])]])

w('## 7. Track B numero-astrological phasor (2D regression)');w()
if ph_runs:
 import subprocess,sys
 json.dump(dict(selected=choice,directory=RUNS[choice][0],decisions=decisions),open(OUT+'present/selection.json','w'),indent=1)
 json.dump({k:RUNS[k][0] for k in ph_runs},open(OUT+'present/phasor_runs.json','w'),indent=1)
 subprocess.run([sys.executable,'-W','ignore',OUT+'phasor_eval.py','final'],check=True,stdout=subprocess.DEVNULL)
 JE=load('phasor_joint_eval.json')['runs']
 LS=load('phasor_label_stats.json')
 meta=load('ArtaCalender/src/chrono_phasor/params/winning_phasor_params.json')
 import hashlib
 digest=hashlib.sha256(open(OUT+'ArtaCalender/src/chrono_phasor/params/winning_phasor_params.json','rb').read()).hexdigest()
 assert digest==M['phasor']['config_sha256']=='ca946636efa2402ff3a37dc20c42cc7ca8388f8c0c9d70015f96bd3dce9c26a1'
 pm=M['phasor']
 w(f"Targets were computed with the canonical `src.chrono_phasor.targets.compute_targets_for_births`. The verified SHA-256 of `winning_phasor_params.json` is `{digest}`. Parameters: aligned Chaldean, A_astro 0.03, gamma 0.14976, phase swing 22°, dignity 0.5397, Venus radial epsilon 0.0545, Pluto mars_co_ruler, equal-area r6 0.344876, beta 0.9, radial span 0.4822, smoothstep order 5. Birth time is 09:00 local; numerology uses the day of month; 6 is the central disc.")
 w()
 w(f"New set: {LS['new']['with_target']:,} of {LS['new']['n']:,} people have targets; {LS['new']['missing_dob']} lack a birth date and are masked. Old female set: {LS['old']['with_target']:,} of {LS['old']['n']:,}. Unknown birthplaces ({LS['new']['unknown_birthplace']} new, {LS['old']['unknown_birthplace']} old) use the canonical fallback, 09:00 local solar time at longitude 0. Recomputed old test targets exactly match the previously saved Track B targets.")
 w()
 w(f"A linear two-output head minimizes MSE on coordinates standardized with training means ({pm['train_mean'][0]:.4f}, {pm['train_mean'][1]:.4f}) and standard deviations ({pm['train_std'][0]:.4f}, {pm['train_std'][1]:.4f}). It is included in Kendall uncertainty weighting; its final loss weight is {pm['loss_weight']:.4f}. Predictions are converted back to original coordinates for evaluation.")
 w()
 w("2D R² = 1 − summed squared error / summed squared deviation from the test mean, over both coordinates. R² intervals use 2,000 bootstrap resamples; permutation p permutes test target pairs 2,000 times with predictions fixed. Decoded accuracy reuses `decode_lib.gauss_scores` and `quota_assign`: Gaussian class scores are fitted on validation predictions, then the whole test batch is assigned to classes 1–9 with equal quotas. Decoded chance is 11.11%; its p and interval use 1,000 resamples.")
 w()
 w("Ridge baselines use standardized embeddings and PCA-256 fitted on training people. Alpha, and whether to use the earlier protocol's inverse-frequency numerology weights, are chosen on validation; the final ridge is refit on train+val. The birth-year baseline is a cubic spline with 10 knots. Shuffled-label controls retrain ridge five times on permuted training targets.")
 w()

 def rci(r):
  return f"[{r['ci95'][0]:+.4f}, {r['ci95'][1]:+.4f}]"
 def phrow(name,r):
  return [name,r['n'],f"{r['r2']:+.4f}",rci(r),pv(r['p_perm']),pct(r['decoded_balanced_accuracy']),
          f"[{100*r['decoded_ci95'][0]:.2f}, {100*r['decoded_ci95'][1]:.2f}]",pv(r['decoded_p_perm'])]
 phcols=['Model','Test n','2D R²','95% CI','p','Decoded balanced acc.','Decoded 95% CI','Decoded p']
 for which,title in [('new','New mixed-gender set'),('old','Old cleaned female set')]:
  w('### '+title);w()
  B=load(f'phasor_{which}_baselines.json')
  rows=[]
  if which=='new':
   order=[choice]+[k for k in ph_runs if k!=choice]
   for k in order:rows.append(phrow(('**Selected: **' if k==choice else '')+RUNS[k][1],JE[k]))
  for name,r in B['predictors'].items():
   rows.append(phrow(name+(' (class-balanced fit)' if r.get('class_balanced_weights') else ''),r))
  for name,r in B['shuffled'].items():
   rows.append([name+f" (mean of 5; R² range {r['r2_range'][0]:+.4f} to {r['r2_range'][1]:+.4f})",B['n_test'],f"{r['r2']:+.4f}",'—','—',pct(r['decoded_balanced_accuracy']),'—','—'])
  table(phcols,rows)
 j=JE[choice];B=load('phasor_new_baselines.json');O=load('phasor_old_baselines.json')
 w('### Comparison with the earlier female-set result');w()
 w(f"Earlier full female test set (2,385 people): frozen Round 3 ridge stack R² +0.0230 [+0.0139, +0.0316]; birth-year-only spline +0.0254. On the cleaned subset used here (1,809 people), the earlier stack scored +0.0189 and its balanced decoder scored 12.02%. The earlier raw decoder predicted one class for every raw photo prediction; balanced decoding did not give a reliable improvement over chance.")
 w()
 w(f"Selected joint model on the new frozen test set: R² **{j['r2']:+.4f}** {rci(j)}, p={pv(j['p_perm'])}; decoded balanced accuracy **{pct(j['decoded_balanced_accuracy'])}** (p={pv(j['decoded_p_perm'])}). Its R² is {j['r2']-0.02295:+.4f} relative to the earlier stack and {j['r2']-0.02538:+.4f} relative to the earlier birth-year baseline; the datasets differ, so this is descriptive.")
 w()
 by=B['predictors']['Birth-year spline ridge']
 w(f"On the same new test set, birth-year spline R² is {by['r2']:+.4f}; the joint model {'exceeds' if j['r2']>by['r2'] else 'does not exceed'} it.")
 w()
else:
 w('Phasor training results are pending.');w()

w('## Takeaways');w()
w(f"- Gender: {pct(M['test']['gender']['balanced_accuracy'])}; occupation: {pct(M['test']['occupation']['balanced_accuracy'])} across {M['K']['occupation']} classes.")
slow=['sid_'+x for x in ['jupiter','saturn','uranus','neptune','pluto','rahu']]
below=0
for h in slow:
 ys=[get('new',h,n) for n in ['Birth year','Birth year lookup']]
 ys=[r['balanced_accuracy'] for r in ys if r]
 if ys and M['test'][h]['balanced_accuracy']<max(ys):below+=1
w(f"- For {below} of {len(slow)} slow bodies (Jupiter, Saturn, Uranus, Neptune, Pluto, Rahu), the joint model scores below birth year alone.")
others=[h for h in HEADS if h not in ('gender','occupation','season_north')]
above=[h for h in others if best_nonface('new',h) and M['test']['season' if h=='season_hemi' else h]['balanced_accuracy']>best_nonface('new',h)['balanced_accuracy']]
w('- Date-derived heads where the joint model beats every non-face baseline: '+(', '.join(NAMES[h] for h in above) if above else 'none')+'.')
w('- Scores are not directly comparable with earlier runs where the retained classes differ.')
open(OUT+'RESULTS.md','w').write(chr(10).join(o)+chr(10))
json.dump(dict(selected=choice,directory=RUNS[choice][0],decisions=decisions),open(OUT+'present/selection.json','w'),indent=1)
print('selected',choice)
for r in [headcols]+summary:print('| '+' | '.join(map(str,r))+' |')
