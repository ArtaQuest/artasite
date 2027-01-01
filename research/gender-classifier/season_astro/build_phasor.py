#!/usr/bin/env python3
"""Add canonical Track B numero-astrological phasor targets to label files."""
import os, sys, json, argparse
import numpy as np, pandas as pd

OUT='/workspace/gender_fb/season_astro/'
REPO=os.environ.get('CHRONO_PHASOR_REPO','/workspace/gender_fb/season_astro/ArtaCalender')
sys.path.insert(0,REPO)
from src.chrono_phasor import targets
from src.chrono_phasor.data import chrono_data

def load_verified():
    model=targets.load_track_b()
    if model.sha256 != targets.TRACK_B_SHA256:
        raise RuntimeError(f'Track B config SHA-256 mismatch: {model.sha256}')
    return model

def compute(people, model=None):
    model=load_verified() if model is None else model
    xy=np.full((len(people),2),np.nan,dtype=np.float64)
    cls=np.full(len(people),np.nan)
    births=[]; idx=[]; fallback=0; clamped=0
    cache={}
    for i,(dob,place) in enumerate(zip(people.dob,people.place_of_birth)):
        d=pd.to_datetime(str(dob)[:10],format='%Y-%m-%d',errors='coerce') if pd.notna(dob) else pd.NaT
        if pd.isna(d): continue
        p='' if pd.isna(place) else str(place).strip()
        if p not in cache:
            cache[p]=chrono_data.geocode_place(p) if p else None
        g=cache[p]
        row=dict(dob=d.date(),lon_deg=None if g is None else float(g[0]),tz_name=None if g is None else str(g[1]))
        births.append(row);idx.append(i)
        fallback += g is None
    for start in range(0,len(births),3000):
        part=births[start:start+3000]
        ev=targets.compute_targets_for_births(part,model=model)
        ix=np.array(idx[start:start+3000])
        xy[ix]=ev['xy'];cls[ix]=ev['classes']-1
        if not np.array_equal(ev['classes'],ev['expected_classes']):
            raise RuntimeError('Track B numerology mismatch')
    if idx:
        assert np.isfinite(xy[idx]).all()
    return xy,cls,dict(n=len(people),with_target=len(idx),missing_dob=len(people)-len(idx),
                       unknown_birthplace=int(fallback),sha256=model.sha256,r6=model.r6)

def add(labels, people, idcol, model=None):
    if not labels[idcol].is_unique or not people[idcol].is_unique:
        raise ValueError('duplicate person IDs')
    p=people.set_index(idcol).loc[labels[idcol]].reset_index()
    # Use the birth date stored in the label file to avoid labeling a stale date.
    p['dob']=labels['dob'].values
    xy,cls,stats=compute(p,model)
    out=labels.copy()
    out['phasor_x']=xy[:,0];out['phasor_y']=xy[:,1];out['phasor_class']=cls
    return out,stats

if __name__=='__main__':
    ap=argparse.ArgumentParser()
    ap.add_argument('--people');ap.add_argument('--labels');ap.add_argument('--out')
    ap.add_argument('--id',default='slug')
    a=ap.parse_args()
    model=load_verified()
    if a.people:
        L=pd.read_csv(a.labels);P=pd.read_csv(a.people)
        L,st=add(L,P,a.id,model)
        L.to_csv(a.out or a.labels,index=False)
        print(json.dumps(st))
    else:
        P=pd.read_csv(OUT+'snapshot_present/clean_people.csv')
        L=pd.read_csv(OUT+'labels_present_bodies.csv')
        L,sn=add(L,P,'slug',model)
        L.to_csv(OUT+'labels_present_bodies.csv',index=False)
        b=pd.read_pickle('/workspace/cp_work/clean/people_base.pkl').reset_index(drop=True)
        O=pd.read_csv(OUT+'labels_old_female_bodies.csv')
        b=b[b.pid.isin(set(O.pid))].copy()
        O,so=add(O,b,'pid',model)
        O.to_csv(OUT+'labels_old_female_phasor.csv',index=False)
        json.dump(dict(new=sn,old=so),open(OUT+'phasor_label_stats.json','w'),indent=1)
        print(json.dumps(dict(new=sn,old=so)))
