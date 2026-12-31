import os, hashlib, numpy as np, pandas as pd
from PIL import Image
from multiprocessing import Pool
from scipy.fftpack import dct
ROOT='/workspace/cp_work/clean/dl/x/turkish_female_famousbirthdays/'
f=pd.read_pickle('/workspace/cp_work/clean/faces_meta.pkl')
def phash(im):
    g=np.asarray(im.convert('L').resize((32,32),Image.LANCZOS),dtype=np.float64)
    d=dct(dct(g,axis=0,norm='ortho'),axis=1,norm='ortho')[:8,:8]
    med=np.median(d.flatten()[1:])
    bits=(d>med).flatten()
    return np.packbits(bits).tobytes()
def dhash(im):
    g=np.asarray(im.convert('L').resize((9,8),Image.LANCZOS),dtype=np.int16)
    bits=(g[:,1:]>g[:,:-1]).flatten()
    return np.packbits(bits).tobytes()
def work(rel):
    p=ROOT+rel
    try:
        raw=open(p,'rb').read()
        md5=hashlib.md5(raw).hexdigest()
        im=Image.open(p); im.load()
        w,h=im.size
        return rel, md5, phash(im).hex(), dhash(im).hex(), w, h, len(raw), ''
    except FileNotFoundError:
        return rel, '', '', '', 0, 0, 0, 'missing'
    except Exception as e:
        return rel, '', '', '', 0, 0, 0, type(e).__name__+': '+str(e)[:100]
if __name__=='__main__':
    with Pool(6) as pool:
        res=pool.map(work, f.rel_path.tolist(), chunksize=256)
    out=pd.DataFrame(res,columns=['rel_path','md5','phash','dhash','width','height','bytes','decode_error'])
    out.to_csv('/workspace/cp_work/clean/image_hashes.csv',index=False)
    print('done', len(out), (out.decode_error!='').sum())
