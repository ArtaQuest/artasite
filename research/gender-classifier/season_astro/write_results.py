#!/usr/bin/env python3
"""Write RESULTS.md for the v4 joint model and sidereal-body baselines."""
import json, os, numpy as np, pandas as pd
OUT = os.path.dirname(os.path.abspath(__file__)) + '/'
def load(f): return json.load(open(OUT + f))
M = load('kout_v4/metrics_multihead.json')
X = load('multihead_extra_v4.json')
S = load('label_stats_bodies.json')
LS = load('label_stats.json')
LK = load('lookup_baselines.json')
F = {'new': load('frozen_new_v4.json'), 'old': load('frozen_old_v4.json')}

BODIES = ['moon','mercury','venus','mars','jupiter','saturn','uranus','neptune','pluto','rahu']
SLOW = ['sid_jupiter','sid_saturn','sid_uranus','sid_neptune','sid_pluto','sid_rahu']
HEADS = ['gender','season_hemi','season_north','daynum','sun_sid','lifepath','occupation'] + ['sid_'+b for b in BODIES]
NAMES = {'gender':'Gender (2)','season_hemi':'Season, hemisphere-aware (4)','season_north':'Season, no flip (4, secondary)',
 'daynum':'Day number (9)','sun_sid':'Sidereal Sun (12)','lifepath':'Life Path (9)','sid_rahu':'Sidereal Rahu, mean node (12)'}
for b in BODIES[:-1]: NAMES['sid_'+b] = f'Sidereal {b.capitalize()} (12)'
SIGNS = ['Ari','Tau','Gem','Can','Leo','Vir','Lib','Sco','Sag','Cap','Aqu','Pis']
NONFACE = ['Majority class','First name (top 500)','Birth year','Birth year + month','Birth year + month + day','Gender label']
LKNAME = {'year_lookup':'Birth year lookup','year_month_lookup':'Birth year + month lookup','date_lookup':'Full date lookup'}

def bh(ps):
    ps=np.asarray(ps,float); m=len(ps); q=np.ones(m); prev=1.0
    order=np.argsort(ps)
    for rank in range(m-1,-1,-1):
        i=order[rank]; prev=min(prev, ps[i]*m/(rank+1)); q[i]=prev
    return q.tolist()
def pct(x): return f'{100*x:.2f}%'
def pv(x): return '—' if x is None else f'{x:.4f}'
def ci(r): return f"[{100*r['ci95'][0]:.2f}, {100*r['ci95'][1]:.2f}]"

def entries(which,h):
    d=F[which]['heads'].get(h)
    out=[dict(p) for p in d['predictors']] if d else []
    for k,v in LK.get(which,{}).get(h,{}).items():
        r=dict(v); r['predictor']=LKNAME[k]; out.append(r)
    idx=[i for i,r in enumerate(out) if r['predictor']!='Majority class']
    for i,q in zip(idx,bh([out[i]['p_perm'] for i in idx])): out[i]['q_bh']=q
    for r in out: r['face']=r['predictor'] not in NONFACE and r['predictor'] not in LKNAME.values()
    return out

def nonface(which,h):
    return [r for r in entries(which,h) if not r['face'] and not (h=='gender' and r['predictor']=='Gender label')]
def best(rs): return max(rs,key=lambda r:r['balanced_accuracy']) if rs else None
def fmt(r): return 'pending' if r is None else f"{r['predictor']}: {pct(r['balanced_accuracy'])}"
def shortname(h):
    if h=='occupation':
        return f"Occupation ({len(M['occ_classes'])})"
    return NAMES[h]

# Paired stratified bootstrap: joint face model vs a reference predictor.
T=pd.read_csv(OUT+'kout_v4/test_preds_multihead.csv')
P=pd.read_csv(OUT+'snapshot_v4/clean_people.csv')
L=pd.read_csv(OUT+'labels_new_v4_bodies.csv')
D=P[['slug','split','label']].merge(L,on='slug',how='left')
ft=set(pd.read_csv(OUT+'snapshot_v4/frozen_test_ids.csv').slug.astype(str))
D['split']=np.where(D.slug.astype(str).isin(ft),'test',np.where(D.split=='test','train',D.split))
oix={c:i for i,c in enumerate(M['occ_classes'])}
D['occupation']=D.occupation.map(lambda o:oix.get(o,np.nan) if isinstance(o,str) else np.nan)

occ_match=F['new'].get('occupation_classes')==M['occ_classes']
def lookup_pred(h, key):
    if h=='occupation':
        # Gender and the other lookup heads use the frozen occupation encoding.
        if not occ_match: return None
    cols=['slug','split','birth_year','birth_month','dob',h]
    d=D[cols]
    if key=='Birth year lookup': k=d.birth_year.fillna(-1).astype(int).astype(str)
    elif key=='Birth year + month lookup': k=d.birth_year.fillna(-1).astype(int).astype(str)+'-'+d.birth_month.fillna(0).astype(int).astype(str)
    elif key=='Full date lookup': k=d.dob.fillna('').astype(str)
    else: return None
    y=d[h].values.astype(float); valid=~np.isnan(y)
    a=(d.split.values!='test')&valid
    z=pd.DataFrame({'k':k.values[a],'y':y[a].astype(int)})
    tab=z.groupby('k').y.agg(lambda s:s.value_counts().index[0])
    fb=int(np.bincount(y[a].astype(int)).argmax())
    return {str(s):int(tab.get(kk,fb)) for s,kk in zip(d.slug[d.split=='test'],k[d.split=='test'])}

fp=OUT+'frozen_new_v4_test_preds.npz'
FP=np.load(fp,allow_pickle=True) if os.path.exists(fp) and 'runtime_sec' in F['new'] else None

def reference_predictions(h,name):
    if name in LKNAME.values(): return lookup_pred(h,name)
    if FP is None or f'{h}|{name}' not in FP.files: return None
    if h=='occupation' and not occ_match: return None
    if h=='gender': return None
    valid=D[h].notna().values & (D.split.values=='test')
    pr=FP[f'{h}|{name}']
    sl=D.slug.values[valid]
    if len(sl)!=len(pr): return None
    return {str(s):int(p) for s,p in zip(sl,pr)}

def paired(h,name):
    jh='season' if h=='season_hemi' else h
    if jh not in M['test']: return '—'
    ref=reference_predictions(h,name)
    if ref is None: return '—'
    t=T[T[f'{jh}_true']>=0]
    yt=t[f'{jh}_true'].values.astype(int); yp=t[f'{jh}_pred'].values.astype(int)
    if not all(str(s) in ref for s in t.slug): return '—'
    yr=np.array([ref[str(s)] for s in t.slug])
    K=M['K'][jh]
    rng=np.random.default_rng(11)
    diff=0.; draws=np.zeros(2000); cls=[c for c in range(K) if (yt==c).any()]
    for c in cls:
        m=yt==c; n=int(m.sum())
        a=yp[m]==c; b=yr[m]==c
        # Multinomial over the four paired correctness outcomes.
        probs=np.array([np.mean(a&b),np.mean(a&~b),np.mean(~a&b),np.mean(~a&~b)])
        z=rng.multinomial(n,probs,size=2000)
        draws+=(z[:,1]-z[:,2])/n/len(cls)
        diff+=(a.mean()-b.mean())/len(cls)
    lo,hi=np.percentile(draws,[2.5,97.5])
    return f'{100*diff:+.2f} [{100*lo:+.2f}, {100*hi:+.2f}]'

def joint(h):
    if h=='season_north': return X['season_north']
    return M['test']['season' if h=='season_hemi' else h]

Q=X['q_bh_across_heads']
def jq(h):
    if h=='season_north': return None
    return Q['season' if h=='season_hemi' else h]

o=[]
w=o.append
w('# Astronomical season of birth and joint multi-head classifier — RESULTS\n')
w('Generated 2027-01-01 (Europe/Istanbul). Code: build_labels.py, build_bodies.py, frozen_eval.py, lookup_baselines.py, kernel_multihead/, write_results.py.\n')
w('**The Western (tropical) Sun sign head has been removed** from the labels, the joint kernel and the frozen baselines. The sidereal Sun sign is retained, and sidereal (Lahiri) sign heads were added for the Moon, Mercury, Venus, Mars, Jupiter, Saturn, Uranus, Neptune, Pluto and Rahu (mean lunar node). Ketu is omitted because it is always in the sign opposite Rahu.\n')
w('## Setup\n')
n,old=LS['new_v4'],LS['old_female']
w(f"- **Datasets:** new mixed-gender set, clean build **v4**: 11,792 people (5,896 M / 5,896 F), including 3,845 Turkish female people used only for training; 17,748 crops. Train 9,256 (4,628 M / 4,628 F), val 940, test 1,596. The test set is exactly the frozen test set clean/frozen_test_ids.csv (798 M / 798 F). 32 people have no birth date and are masked from date-derived heads. Old cleaned female set: 25,175 people, existing split train 21,528 / val 1,838 / test 1,809.")
w(f"- **Birth instant:** 09:00 local civil time at the birthplace, using the birthplace IANA time zone from the offline gazetteer of research/chrono-phasor/data/chrono_data.py; UTC if unresolved. v4: {n['tz_known']} resolved, {n['tz_utc_fallback']} UTC fallback. Old set: {old['tz_known']} resolved, {old['tz_utc_fallback']} UTC fallback.")
w(f"- **Astronomical seasons:** exact equinox/solstice instants (skyfield, JPL de421). Primary season label swaps spring↔autumn and summer↔winter for Southern-Hemisphere birthplaces ({n['south']} people in v4, {old['south']} in the old set). The no-flip result is secondary.")
w("- **Sidereal signs:** floor(((λ − Lahiri ayanamsa) mod 360°)/30°), where λ is the geocentric apparent ecliptic longitude of date from skyfield. Jupiter through Pluto use system barycenters. All birth dates (1916–2022) lie within de421 (1899–2053). Lahiri ayanamsa = 23.85709° at J2000 plus IAU 2006 general precession. Rahu is the mean ascending lunar node referred to the mean equinox of date (Meeus, Astronomical Algorithms ch. 47), minus the same ayanamsa.")
w("- **Other heads:** day number = 1 + ((day − 1) mod 9). Life Path reduces month, day and year digit sums separately, then their sum, to 1–9. Occupation classes are the top normalized professions with ≥100 people in train+val (max 20); other people are masked from that head. v4 has 14 occupation classes (8 in v3), so occupation scores are not directly comparable with the previous run.")
w("- **Joint model:** one SigLIP2 ViT-B/16 backbone fine-tuned end to end with 16 heads and a single Kendall uncertainty-weighted loss; 8 epochs, best epoch selected by mean validation balanced accuracy over the non-gender heads (epoch "+str(M['best_epoch'])+"). Each epoch uses one image per person and exactly 50/50 male/female images. Each class is balanced within every non-gender head by inverse-frequency cross-entropy weights recomputed each epoch. Weights are not stored in git.")
w("- **Evaluation:** balanced accuracy; 95% CIs from stratified bootstrap (2,000); permutation p with fixed predictions (2,000 permutations, minimum ≈0.0005). For the joint model, BH q is across its 16 heads. For baselines, BH q is across predictors within each head and dataset, excluding the majority baseline. Frozen probes: class-balanced multinomial logistic regression on standardized embeddings reduced to 256 PCA components, C chosen on validation, refit on train+val.")
w("- **Lookup baselines:** the majority class for each birth year, birth year+month, or full birth date in train+val, falling back to the global majority. These capture cyclic slow-planet signs better than the smooth birth-year logistic regression. Date-based baselines are calendar-derived and are reference points only; the full birth date nearly determines every astronomical label. For the gender head, the gender label itself is excluded.\n")

w('## 1. Joint 16-head model (v4)\n')
w('The best non-face baseline is the highest test balanced accuracy among majority, birth year, birth year + month, full birth date, first name and gender (including the lookup variants). The difference column is joint minus best non-face, in percentage points, with a paired bootstrap 95% CI where both predictions are available.\n')
w('| Head | Balanced acc. | 95% CI | Chance | Best non-face baseline | p | q | Joint − best non-face (pp) |')
w('|---|---:|---:|---:|---|---:|---:|---:|')
summary=[]
for h in HEADS:
    j=joint(h); b=best(nonface('new',h))
    k=4 if h=='season_north' else M['K']['season' if h=='season_hemi' else h]
    df=paired(h,b['predictor']) if b else '—'
    row=f"| {shortname(h)} | {pct(j['balanced_accuracy'])} | {ci(j)} | {pct(1/k)} | {fmt(b) + ('' if h in F['new']['heads'] else ' (lookups only; other baselines pending)')} | {pv(j['p_perm'])} | {pv(jq(h))} | {df} |"
    w(row); summary.append(row)
w('\nPermutation p and BH q test each head against chance, not against the birth-year baseline. Neptune and Pluto have fewer populated signs, so a majority classifier can score above 1/12.\n')

w('### Slow planets versus birth year, and Moon versus full date\n')
w('Slow planets are judged against birth year alone. The birth-year score below is the better of the birth-year logistic regression and the birth-year lookup.\n')
w('| Head | Joint | Reference baseline | Joint − reference (pp) | Verdict |')
w('|---|---:|---|---:|---|')
for h in SLOW+['sid_moon']:
    names=['Birth year','Birth year lookup'] if h in SLOW else ['Birth year + month + day','Full date lookup']
    b=best([r for r in nonface('new',h) if r['predictor'] in names])
    j=joint(h)
    verdict='not evaluated' if b is None else ('below reference' if j['balanced_accuracy']<b['balanced_accuracy'] else 'above reference')
    w(f"| {shortname(h)} | {pct(j['balanced_accuracy'])} | {fmt(b)} | {paired(h,b['predictor']) if b else '—'} | {verdict} |")

w('\n### Joint model by gender\n')
w('| Head | Male | Female | Accuracy | Macro-F1 |')
w('|---|---:|---:|---:|---:|')
for h in HEADS:
    if h=='season_north': continue
    j=joint(h); g=j.get('by_gender',{})
    if h == 'gender':
        g = {gl: {'balanced_accuracy': float((T.loc[T.gender_true == code, 'gender_pred'] == code).mean())} for gl, code in [('F', 0), ('M', 1)]}
    def gg(k): return pct(g[k]['balanced_accuracy']) if k in g else '—'
    w(f"| {shortname(h)} | {gg('M')} | {gg('F')} | {pct(j['accuracy']) if 'accuracy' in j else '—'} | {pct(j['macro_f1']) if 'macro_f1' in j else '—'} |")

w('\n## 2. Label sanity checks\n')
w('### Moon sensitivity to the assumed birth time\n')
w('The Moon moves about 13° per day, so the assumed 09:00 label is noisy when the true birth time differs.\n')
w('| Dataset | People with birth date | 00:00 differs from 09:00 | 23:59 differs from 09:00 | Either differs | Moon within 2° of a boundary |')
w('|---|---:|---:|---:|---:|---:|')
for key,name in [('new_v4','v4 mixed-gender'),('old_female','Old female')]:
 s=S[key]
 w(f"| {name} | {s['with_dob']} | {pct(s['moon_change_0000'])} | {pct(s['moon_change_2359'])} | {pct(s['moon_change_either'])} | {pct(s['moon_within_2deg_of_boundary'])} |")
w('\nThe two checks are asymmetric because 00:00 is 9 hours before 09:00 and 23:59 is 14 hours 59 minutes after it.\n')

w('### How much birth year alone predicts\n')
w('In-sample accuracy is the share of all labeled people whose sign equals the most common sign of their birth year (ordinary accuracy). Held-out columns are on the test split, with lookups fit on train+val only.\n')
w('| Body | v4 majority accuracy | v4 year→sign accuracy | v4 test year lookup, balanced acc. | Old majority accuracy | Old year→sign accuracy | Old test year lookup, balanced acc. |')
w('|---|---:|---:|---:|---:|---:|---:|')
sig=['sun_sid']+['sid_'+b for b in BODIES]
for h in sig:
 a,b=S['new_v4'],S['old_female']
 w(f"| {shortname(h)} | {pct(a[h+'_majority_class_acc'])} | {pct(a[h+'_year_majority_acc'])} | {pct(LK['new'][h]['year_lookup']['balanced_accuracy'])} | {pct(b[h+'_majority_class_acc'])} | {pct(b[h+'_year_majority_acc'])} | {pct(LK['old'][h]['year_lookup']['balanced_accuracy'])} |")

for key,name in [('new_v4','v4 mixed-gender'),('old_female','Old female')]:
 w(f'\n### Class distributions: {name}\n')
 w('| Body | '+' | '.join(SIGNS)+' |')
 w('|---|'+'---:|'*12)
 for h in sig: w(f"| {shortname(h)} | "+' | '.join(str(c) for c in S[key][h+'_counts'])+' |')
w(f"\nThe recomputed sidereal Sun signs agree with the previous labels for {pct(S['new_v4']['sun_sid_agreement_with_previous'])} of v4 and {pct(S['old_female']['sun_sid_agreement_with_previous'])} of the old set.\n")

for which,num,title in [('new',3,'New mixed-gender set (v4)'),('old',4,'Old cleaned female set')]:
 w(f'## {num}. {title}: baselines\n')
 missing=[h for h in HEADS if h not in F[which]['heads'] and not (which=='old' and h=='gender')]
 if missing:
   w('**Incomplete at the time of writing:** '+', '.join(shortname(h) for h in missing)+'.\n')
 if which=='old':
   w('All people in this dataset are female, so there is no gender head and no gender baseline.\n')
 preds=['Majority class','Birth year','Birth year lookup','Birth year + month','Birth year + month lookup','Birth year + month + day','Full date lookup','First name (top 500)','Gender label']
 faces=[]
 for h in F[which]['heads']:
   for r in entries(which,h):
     if r['face'] and r['predictor'] not in faces: faces.append(r['predictor'])
 if which=='old': preds.remove('Gender label')
 cols=faces+preds
 w('Balanced accuracy (%). † = BH q < 0.05 against chance.\n')
 w('| Head | '+' | '.join(cols)+' |')
 w('|---|'+'---:|'*len(cols))
 for h in HEADS:
   if h not in F[which]['heads']: continue
   e={r['predictor']:r for r in entries(which,h)}
   cells=[]
   for c in cols:
     r=e.get(c)
     if r is None or (h=='gender' and c=='Gender label'): cells.append('—')
     else: cells.append(f"{100*r['balanced_accuracy']:.2f}" + ('†' if r['predictor']!='Majority class' and r.get('q_bh',1)<.05 else ''))
   w(f'| {shortname(h) if not (h=="occupation") else "Occupation ("+str(F[which]["heads"][h]["K"])+")"} | '+' | '.join(cells)+' |')
 w('\nFrozen face probes, with CIs and significance:\n')
 w('| Head | Frozen probe | Balanced acc. | 95% CI | Chance | Best non-face baseline | p | q |')
 w('|---|---|---:|---:|---:|---|---:|---:|')
 chosen=faces if which=='new' else [c for c in faces if c in ('buffalo_l','SigLIP2 SO400M')]
 for h in HEADS:
   if h not in F[which]['heads']: continue
   d=F[which]['heads'][h]; b=best(nonface(which,h))
   for r in entries(which,h):
     if r['predictor'] in chosen:
       w(f"| {shortname(h) if h!='occupation' else 'Occupation ('+str(d['K'])+')'} | {r['predictor']} | {pct(r['balanced_accuracy'])} | {ci(r)} | {pct(d['chance'])} | {fmt(b)} | {pv(r['p_perm'])} | {pv(r.get('q_bh'))} |")
 w('')

w('## 6. Occupation confusion summary (joint model)\n'.replace('## 6.','## 5.'))
oc=X['occupation']; cm=np.array(oc['confusion'])
w(f"Occupation balanced accuracy {pct(M['test']['occupation']['balanced_accuracy'])}, macro-F1 {pct(M['test']['occupation']['macro_f1'])}, test n = {int(cm.sum())}.\n")
w('| True occupation | n | Recall | Most common wrong prediction |')
w('|---|---:|---:|---|')
for i,c in enumerate(oc['classes']):
 row=cm[i].copy(); row[i]=-1; j=int(np.argmax(row))
 wrong=f"{oc['classes'][j]} ({int(cm[i,j])})" if cm[i,j]>0 else '—'
 w(f"| {c} | {int(cm[i].sum())} | {pct(oc['per_class_recall'][c])} | {wrong} |")

w('\n## Takeaways\n')
gw=best(nonface('new','gender')); ow=best(nonface('new','occupation'))
w(f"- Gender reaches {pct(M['test']['gender']['balanced_accuracy'])} (best non-face: {fmt(gw)}). Occupation reaches {pct(M['test']['occupation']['balanced_accuracy'])} across 14 classes (best non-face: {fmt(ow)}).")
fast=['season_hemi','daynum','sun_sid','lifepath','sid_moon','sid_mercury','sid_venus','sid_mars']
sigf=[h for h in fast if jq(h)<.05 and joint(h)['balanced_accuracy']>joint(h).get('chance',0)]
w('- Fast-changing date-derived heads (hemisphere-aware season, day number, Sun, Life Path, Moon, Mercury, Venus, Mars): '+(
 ', '.join(f"{shortname(h)} {pct(joint(h)['balanced_accuracy'])} (q {pv(jq(h))})" for h in sigf)+' reached q < 0.05 in the joint model.' if sigf else 'none is significantly above chance in the joint model after BH correction.'))
below=[h for h in SLOW if (lambda b: b is not None and joint(h)['balanced_accuracy']<b['balanced_accuracy'])(best([r for r in nonface('new',h) if r['predictor'] in ('Birth year','Birth year lookup')]))]
w(f"- The joint model is above chance on several slow planets, consistent with age and era cues in the photos. For {len(below)} of {len(SLOW)} slow bodies (Jupiter, Saturn, Uranus, Neptune, Pluto, Rahu), it scores below birth year alone. Beating chance on these heads is therefore not evidence of an astronomical signal beyond age.")
for h in HEADS:
 b=best(nonface('new',h))
 if h not in ('gender','occupation') and b and joint(h)['balanced_accuracy']>b['balanced_accuracy']:
   w(f"- {shortname(h)}: the joint model ({pct(joint(h)['balanced_accuracy'])}) is above its best non-face baseline ({fmt(b)}).")
open(OUT+'RESULTS.md','w').write('\n'.join(o)+'\n')
print('\n'.join(summary))
