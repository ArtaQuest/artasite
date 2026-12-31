import time, numpy as np, os
os.environ.setdefault('HF_HOME','/workspace/cp_work/names/hf')
t=time.time()
from transformers import AutoTokenizer, AutoModel
import torch
torch.set_num_threads(4)
mn='sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2'
tok=AutoTokenizer.from_pretrained(mn); mod=AutoModel.from_pretrained(mn).eval()
P=np.load('person_table.npz')
names=sorted(set(P['name'].astype(str))|set(P['first_token'].astype(str)))
print(len(names), 'load s', time.time()-t, flush=True)
out=[]
with torch.no_grad():
    for i in range(0,len(names),128):
        b=tok(names[i:i+128],padding=True,truncation=True,return_tensors='pt')
        h=mod(**b).last_hidden_state
        m=b['attention_mask'][...,None].float()
        e=(h*m).sum(1)/m.sum(1)
        out.append(e.numpy())
E=np.concatenate(out).astype(np.float32)
E/=np.linalg.norm(E,axis=1,keepdims=True)
np.savez('name_text_emb.npz',names=np.array(names),emb=E,model=np.array([mn]))
print(E.shape, time.time()-t)
