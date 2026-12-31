import pandas as pd, numpy as np
f=pd.read_pickle('faces_meta.pkl').sort_values('global_index').reset_index(drop=True)
E=np.load('img_buffalo_all.npy', mmap_mode='r')
det=np.where(f.face_detected.values)[0]
X=np.asarray(E[det],dtype=np.float32); X/=np.linalg.norm(X,axis=1,keepdims=True)
code=pd.factorize(f.slug.values[det])[0]
sl=f.slug.values[det]
out=[]
for a in range(0,len(X),4096):
    S=X[a:a+4096]@X.T
    ii,jj=np.where(S>0.6)
    gi=a+ii
    m=(gi<jj)&(code[gi]!=code[jj])
    for i,j in zip(gi[m],jj[m]): out.append((det[i],det[j],sl[i],sl[j],float(S[i-a,j])))
o=pd.DataFrame(out,columns=['gi','gj','slug_i','slug_j','cos'])
o.to_csv('img_cross_pairs_gt0.6.csv',index=False)
print(len(o))
for t in [0.6,0.7,0.8,0.9,0.95]:
    s=o[o.cos>t]; pp=set(zip(s.slug_i,s.slug_j)); print(t,'img pairs',len(s),'person pairs',len(pp),'persons',len(set(s.slug_i)|set(s.slug_j)))
