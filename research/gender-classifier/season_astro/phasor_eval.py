#!/usr/bin/env python3
"""Evaluate the Track B 2D phasor: joint model, frozen ridge, birth-year spline, shuffled labels.
Usage: phasor_eval.py baselines {new|old}
       phasor_eval.py final
"""
import os, sys, json, warnings, time
warnings.filterwarnings('ignore')
import numpy as np, pandas as pd
from sklearn.preprocessing import StandardScaler, SplineTransformer
from sklearn.decomposition import PCA
from sklearn.linear_model import Ridge

OUT='/workspace/gender_fb/season_astro/'
sys.path.insert(0,os.environ.get('CHRONO_PHASOR_REPO','/workspace/gender_fb/season_astro/ArtaCalender'))
from src.chrono_phasor.balanced import decode_lib as dl

T0=time.time()
def log(*a): print(f'[{time.time()-T0:7.1f}s]',*a,flush=True)

def data(which):
 if which=='new':
  P=pd.read_csv(OUT+'snapshot_present/clean_people.csv')
  L=pd.read_csv(OUT+'labels_present_bodies.csv')
  d=P[['slug','split']].merge(L,on='slug',how='left',validate='one_to_one')
  ft=set(pd.read_csv(OUT+'snapshot_present/frozen_test_ids.csv').slug.astype(str))
  s=d.slug.astype(str)
  d['split']=np.where(s.isin(ft),'test',np.where(d.split=='test','train',d.split))
  d['id']=s
  E={}
  for name,path in [('ArcFace (buffalo_l) ridge',OUT+'snapshot_present/arcface_person_embs.npz'),
                    ('SigLIP2 ViT-B/16 ridge',OUT+'emb_new/siglip2_person_embs_present.npz')]:
   if os.path.exists(path):
    z=np.load(path,allow_pickle=True);m={str(k):i for i,k in enumerate(z['slugs'])}
    E[name]=z['embs'][[m[k] for k in s]]
 else:
  b=pd.read_pickle('/workspace/cp_work/clean/people_base.pkl').reset_index(drop=True)
  c=pd.read_csv('/workspace/cp_work/clean/clean_people.csv')
  c=c[c.keep_final.astype(str)=='True']
  d=b.merge(c[['person_id','split']].rename(columns={'split':'split_c'}),left_on='pid',right_on='person_id',how='inner').reset_index(drop=True)
  d['split']=d.split_c
  L=pd.read_csv(OUT+'labels_old_female_phasor.csv')
  assert (d.pid.values==L.pid.values).all()
  for col in ['phasor_x','phasor_y','phasor_class','birth_year']:d[col]=L[col].values
  d['id']=d.pid.astype(str)
  C='/workspace/cp_work/day_number_scan_cache/'
  E={'buffalo_l ridge':np.load(C+'face_buffalo_l.npy'),'SigLIP2 SO400M ridge':np.load(C+'image_siglip2-so400m.npy')}
 return d,E

def score(yt,yp,labels,reference_pred=None,reference_labels=None,seed=42):
 yt=np.asarray(yt,float);yp=np.asarray(yp,float);labels=np.asarray(labels,int)
 r=dl.r2(yt,yp)
 rng=np.random.default_rng(seed)
 n=len(yt);boots=[]
 for _ in range(2000):
  ix=rng.integers(0,n,n)
  boots.append(dl.r2(yt[ix],yp[ix]))
 # Permute test targets as paired 2D points, keeping predictions fixed.
 yc=yt-yt.mean(0)
 denom=np.sum(yc**2)
 # ||y-p||^2 = ||y||^2+||p||^2-2 y.p
 const=np.sum(yt**2)+np.sum(yp**2)
 null=np.empty(2000)
 for i in range(2000):
  null[i]=1-(const-2*np.sum(yt[rng.permutation(n)]*yp))/denom
 decoded=dl.quota_assign(dl.gauss_scores(reference_pred,reference_labels,yp))
 db=[]
 groups=[np.flatnonzero(labels==k) for k in range(1,10)]
 hit=decoded==labels
 for _ in range(1000):
  db.append(np.mean([hit[rng.choice(g,len(g),replace=True)].mean() for g in groups if len(g)]))
 dn=[]
 for _ in range(1000):
  shuffled=labels[rng.permutation(n)]
  dn.append(dl.bal_acc(decoded,shuffled))
 ba=dl.bal_acc(decoded,labels)
 return dict(n=int(n),r2=r,ci95=[float(np.percentile(boots,2.5)),float(np.percentile(boots,97.5))],
             p_perm=float((1+np.sum(null>=r-1e-12))/2001),
             decoded_balanced_accuracy=ba,
             decoded_ci95=[float(np.percentile(db,2.5)),float(np.percentile(db,97.5))],
             decoded_p_perm=float((1+np.sum(np.asarray(dn)>=ba-1e-12))/1001),
             decoded_counts=np.bincount(decoded,minlength=10)[1:].tolist())

ALPHAS=[1.,3.,10.,30.,100.,300.,1000.,3000.,10000.]

def weights(mask,labels):
 c=np.bincount(labels[mask],minlength=10)
 return mask.sum()/(9*c[labels[mask]])

def fit_ridge(X,Z,tr,va,te,labels=None):
 grid=[0.0001,0.001,0.01,0.1]+ALPHAS
 best=None
 wt=weights(tr,labels) if labels is not None else None
 for a in grid:
  m=Ridge(alpha=a).fit(X[tr],Z[tr],sample_weight=wt)
  v=dl.r2(Z[va],m.predict(X[va]))
  if best is None or v>best[0]:best=(v,a,m.predict(X[va]))
 v,a,vp=best
 m=Ridge(alpha=a).fit(X[tr|va],Z[tr|va],sample_weight=weights(tr|va,labels) if labels is not None else None)
 return vp,m.predict(X[te]),a,v

def baselines(which):
 d,E=data(which)
 Y=d[['phasor_x','phasor_y']].to_numpy(float)
 valid=np.isfinite(Y).all(1)
 sp=d.split.values
 tr=(sp=='train')&valid;va=(sp=='val')&valid;te=(sp=='test')&valid
 mu=Y[tr].mean(0);sd=Y[tr].std(0)
 Z=(Y-mu)/sd
 year=d.birth_year.fillna(d.birth_year[tr].median()).to_numpy(float)
 ym=year[tr].mean();ys=year[tr].std()
 spl=SplineTransformer(n_knots=10,degree=3,extrapolation='linear').fit(((year[tr]-ym)/ys)[:,None])
 F={'Birth-year spline ridge':spl.transform(((year-ym)/ys)[:,None])}
 for name,X in F_items(E):
  sc=StandardScaler().fit(X[tr])
  A=sc.transform(X).astype(np.float32)
  pca=PCA(n_components=min(256,A.shape[1],int(tr.sum())-1),svd_solver='randomized',random_state=20270101).fit(A[tr])
  F[name]=pca.transform(A)
  log('pca',name)
 labels=np.nan_to_num(d.phasor_class.to_numpy(float),nan=-1).astype(int)+1
 res={};saved=dict(id=d.id.to_numpy(str),test_mask=te,val_mask=va)
 if len(E)==2:
  F['Combined SigLIP2 + ArcFace ridge']=np.concatenate([F[k] for k in E],axis=1)
 balanced={}
 for name,X in F.items():
  candidates={}
  for weighted in [False,True]:
   vp,tp,a,v=fit_ridge(X,Z,tr,va,te,labels if weighted else None)
   candidates[weighted]=(vp*sd+mu,tp*sd+mu,a,v)
  # The previous Track B protocol used inverse-frequency weights over the nine numerology classes.
  # Choose between unweighted and class-balanced fitting on validation only.
  weighted=candidates[True][3]>candidates[False][3]
  vp,tp,a,v=candidates[weighted]
  r=score(Y[te],tp,labels[te],vp,labels[va]);r.update(alpha=a,val_r2=v,class_balanced_weights=bool(weighted))
  r['validation_candidates']={('class_balanced' if k else 'unweighted'):dict(val_r2=float(c[3]),alpha=c[2]) for k,c in candidates.items()}
  res[name]=r;balanced[name]=weighted
  saved[name+'|val']=vp;saved[name+'|test']=tp
  log(which,name,round(r['r2'],4),r['ci95'],round(r['decoded_balanced_accuracy'],4),'balanced',weighted)

 # Shuffled-label control: train ridge on each face embedding with randomly permuted training targets.
 rng=np.random.default_rng(123)
 shuffled={}
 for name,X in F.items():
  if name.startswith('Birth-year'):continue
  vals=[]
  for rep in range(5):
   zp=Z.copy();lp=labels.copy()
   tv=np.flatnonzero(tr|va)
   perm=rng.permutation(tv)
   zp[tv]=Z[perm];lp[tv]=labels[perm]
   a=res[name]['alpha']
   wt=weights(tr,lp) if balanced[name] else None
   m=Ridge(alpha=a).fit(X[tr],zp[tr],sample_weight=wt)
   vp=m.predict(X[va])*sd+mu
   wt=weights(tr|va,lp) if balanced[name] else None
   m=Ridge(alpha=a).fit(X[tr|va],zp[tr|va],sample_weight=wt)
   tp=m.predict(X[te])*sd+mu
   # Fit the decoder to the same shuffled label association.
   dec=dl.quota_assign(dl.gauss_scores(vp,lp[va],tp))
   vals.append(dict(r2=dl.r2(Y[te],tp),decoded_balanced_accuracy=dl.bal_acc(dec,labels[te])))
  shuffled['Shuffled training labels: '+name]=dict(repeats=vals,r2=float(np.mean([v['r2'] for v in vals])),
      r2_range=[float(min(v['r2'] for v in vals)),float(max(v['r2'] for v in vals))],
      decoded_balanced_accuracy=float(np.mean([v['decoded_balanced_accuracy'] for v in vals])))
  log(which,'shuffled',name,shuffled['Shuffled training labels: '+name]['r2'])
 out=dict(dataset=which,n_test=int(te.sum()),predictors=res,shuffled=shuffled)
 json.dump(out,open(OUT+f'phasor_{which}_baselines.json','w'),indent=1)
 np.savez(OUT+f'phasor_{which}_baselines_preds.npz',**saved)

def F_items(E):return list(E.items())

def final():
 sel=json.load(open(OUT+'present/selection.json'))
 out={}
 runs={}
 # Report every completed phasor run; the primary one is selected on classification validation.
 for k,directory in json.load(open(OUT+'present/phasor_runs.json')).items():
  if os.path.exists(OUT+directory+'/metrics_multihead.json'):runs[k]=directory
 d,_=data('new');idx={str(s):i for i,s in enumerate(d.id)}
 for k,directory in runs.items():
  V=pd.read_csv(OUT+directory+'/val_preds_multihead.csv')
  T=pd.read_csv(OUT+directory+'/test_preds_multihead.csv')
  V=V[np.isfinite(V.phasor_true_x)&np.isfinite(V.phasor_true_y)]
  T=T[np.isfinite(T.phasor_true_x)&np.isfinite(T.phasor_true_y)]
  iv=[idx[str(s)] for s in V.slug];it=[idx[str(s)] for s in T.slug]
  yt=T[['phasor_true_x','phasor_true_y']].to_numpy()
  assert np.allclose(yt,d.iloc[it][['phasor_x','phasor_y']].to_numpy())
  lv=d.iloc[iv].phasor_class.to_numpy(int)+1;lt=d.iloc[it].phasor_class.to_numpy(int)+1
  out[k]=score(yt,T[['phasor_pred_x','phasor_pred_y']].to_numpy(),lt,V[['phasor_pred_x','phasor_pred_y']].to_numpy(),lv)
  log('joint',k,out[k])
 json.dump(dict(selected=sel['selected'],runs=out),open(OUT+'phasor_joint_eval.json','w'),indent=1)

if __name__=='__main__':
 if sys.argv[1]=='baselines':baselines(sys.argv[2])
 else:final()
