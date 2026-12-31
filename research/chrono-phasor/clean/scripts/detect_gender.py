import sys, os, time, pickle, cv2, numpy as np, pandas as pd
from multiprocessing import Pool
cv2.setNumThreads(1)
D='/workspace/cp_work/clean/models/buffalo_l/'
R='/workspace/cp_work/clean/dl/x/turkish_female_famousbirthdays/'
OUT='/workspace/cp_work/clean/det_parts/'
_det=None; _ga=None
def init():
    global _det,_ga
    from insightface.model_zoo import get_model
    _det=get_model(D+'det_10g.onnx', providers=['CPUExecutionProvider']); _det.prepare(ctx_id=-1, input_size=[(128,128),(640,640)], det_thresh=0.5)
    _ga=get_model(D+'genderage.onnx', providers=['CPUExecutionProvider']); _ga.prepare(ctx_id=-1)
def glogits(img, bbox, kps):
    from insightface.utils import face_align
    g=_ga
    w,h=(bbox[2]-bbox[0]),(bbox[3]-bbox[1])
    c=((bbox[2]+bbox[0])/2,(bbox[3]+bbox[1])/2)
    scale=g.input_size[0]/(max(w,h)*1.5)
    aimg,_=face_align.transform(img,c,g.input_size[0],scale,0)
    blob=cv2.dnn.blobFromImage(aimg,1.0/g.input_std,tuple(aimg.shape[0:2][::-1]),(g.input_mean,g.input_mean,g.input_mean),swapRB=True)
    return g.session.run(g.output_names,{g.input_name:blob})[0][0]
def work(row):
    rel, fd, nf, bb, kp = row
    img=cv2.imread(R+rel)
    res={'rel_path':rel,'gl0':np.nan,'gl1':np.nan,'gl_age':np.nan,'boxes':None,'read_ok':img is not None}
    if img is None: return res
    if fd:
        p=glogits(img,bb,kp); res['gl0'],res['gl1'],res['gl_age']=float(p[0]),float(p[1]),float(p[2])
    if nf>=2 or not fd:
        b,k=_det.detect(img, max_num=0)
        boxes=[]
        if b is not None:
            for x,kk in zip(b,k):
                p=glogits(img,x[:4],kk)
                boxes.append([float(v) for v in x]+[float(p[0]),float(p[1])])
        res['boxes']=boxes
    return res
def chunk(args):
    ci, rows = args
    fn=OUT+f'part_{ci:04d}.pkl'
    if os.path.exists(fn): return ci
    out=[work(r) for r in rows]
    pickle.dump(out, open(fn+'.tmp','wb')); os.replace(fn+'.tmp', fn)
    return ci
if __name__=='__main__':
    os.makedirs(OUT, exist_ok=True)
    f=pd.read_pickle('/workspace/cp_work/clean/faces_meta.pkl')
    rows=[(r.rel_path,bool(r.face_detected),int(r.num_faces),[r.bbox_x1,r.bbox_y1,r.bbox_x2,r.bbox_y2],
           [[r.kps_0_x,r.kps_0_y],[r.kps_1_x,r.kps_1_y],[r.kps_2_x,r.kps_2_y],[r.kps_3_x,r.kps_3_y],[r.kps_4_x,r.kps_4_y]]) for r in f.itertuples()]
    if len(sys.argv)>1: rows=rows[:int(sys.argv[1])]
    CS=1000
    chunks=[(i//CS, rows[i:i+CS]) for i in range(0,len(rows),CS)]
    t=time.time()
    with Pool(int(os.environ.get("NW","2")), initializer=init) as pool:
        for ci in pool.imap_unordered(chunk, chunks):
            print('chunk', ci, round(time.time()-t), flush=True)
    print('done', len(rows), time.time()-t)
