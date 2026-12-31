import pandas as pd, numpy as np, unicodedata
def fold(s):
    s=str(s).replace('İ','I').replace('ı','i')
    return ''.join(c for c in unicodedata.normalize('NFKD',s) if not unicodedata.combining(c)).lower().strip()
L='namelists/'
def rd(fn):
    out=[]
    for line in open(fn,encoding='utf-8'):
        p=line.strip().split(',')
        if len(p)>=2 and p[-1].isdigit(): out.append((p[-2],int(p[-1])))
    return out
er=rd(L+'erkek.csv'); ka=rd(L+'kadin.csv')
print(len(er), len(ka))
tr={}
for n,c in er: tr.setdefault(fold(n),[0,0])[0]+=int(c)
for n,c in ka: tr.setdefault(fold(n),[0,0])[1]+=int(c)
ta={}
for line in open(L+'tarik.txt',encoding='utf-16'):
    p=line.strip().split(',')
    if len(p)==2: ta[fold(p[0])]=p[1]
print(len(tr), len(ta), pd.Series(list(ta.values())).value_counts().to_dict())
ssa=pd.read_csv('/workspace/cp_work/names/ssa/hackerb9_alldata.txt',header=None,names=['name','sex','n','year'])
ssa['a']=ssa.name.map(fold)
ss=ssa.groupby(['a','sex']).n.sum().unstack(fill_value=0)
print(ss.shape)
b=pd.read_pickle('people_base.pkl')
f=pd.read_pickle('faces_meta.pkl')
f['male']=(f.gender_label=='M').astype(int)
g=f[f.face_detected].groupby('slug').male.mean()
b['fm']=b.slug.map(g)
b['a']=b.matched_ascii_names.map(fold)
rows=[]
for a,s in b.groupby('a'):
    tm,tf=tr.get(a,[0,0]); tt=tm+tf
    sm=ss.loc[a,'M'] if a in ss.index and 'M' in ss.columns else 0
    sf=ss.loc[a,'F'] if a in ss.index and 'F' in ss.columns else 0
    rows.append(dict(a=a,name=s.matched_ascii_names.iloc[0],n=len(s),fmale=s.fm.mean(),tr_m=tm,tr_f=tf,tr_share=tm/tt if tt else np.nan,tarik=ta.get(a,''),ssa_m=sm,ssa_f=sf,ssa_share=sm/(sm+sf) if sm+sf else np.nan))
N=pd.DataFrame(rows)
N.to_csv('name_gender_sources.csv',index=False)
print(len(N), 'no source', (N.tr_share.isna()&N.ssa_share.isna()&(N.tarik=='')).sum())
N['src_share']=np.where(N.ssa_m+N.ssa_f>=50, N.ssa_share, N.tr_share)
ok=N[(N.n>=5)&N.fmale.notna()]
print(pd.crosstab(pd.cut(ok.src_share,[-.01,.2,.5,.8,1.01]), pd.cut(ok.fmale,[-.01,.2,.5,.8,1.01])))
print(N[N.tarik!=''].groupby('tarik').fmale.agg(['mean','count']))
