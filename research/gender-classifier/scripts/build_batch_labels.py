#!/usr/bin/env python3
"""Create cached multi-head labels for one packaged learning-curve dataset."""
import os,sys,json,hashlib
import numpy as np,pandas as pd

SA="/workspace/gender_fb/season_astro"
CACHE=os.path.join(SA,"labels_learning_curve.csv")
COLS=["slug","season_hemi","season_north","daynum","sun_sid","lifepath","occupation"]

def norm(v):
    return "" if pd.isna(v) else str(v)

def main():
    src,dst=sys.argv[1:3]
    people=pd.read_csv(src)
    # Build lookup tables keyed by slug and original metadata to avoid stale labels.
    cache={}
    def add_labels(labels,metadata):
        meta={str(r.slug):r for r in metadata.itertuples()}
        for rec in labels.to_dict("records"):
            s=str(rec["slug"])
            if s in meta:
                m=meta[s]
                key=(s,norm(m.dob)[:10],norm(m.place_of_birth),norm(m.profession))
                cache[key]=rec

    old=pd.read_csv(os.path.join(SA,"labels_old_female.csv"))
    tm=pd.read_csv("/workspace/gender_fb/turkish/people.csv")
    old=old.rename(columns={"pid":"person_id"}).merge(tm[["person_id","slug"]],on="person_id",how="inner")
    add_labels(old.drop(columns=["person_id"]),tm)

    prev=pd.read_csv(os.path.join(SA,"kernel_multihead/dataset_stage/labels.csv"))
    prevmeta=pd.read_csv(os.path.join(SA,"kernel_multihead/dataset_stage/clean_people.csv"))
    add_labels(prev,prevmeta)

    if os.path.exists(CACHE):
        c=pd.read_csv(CACHE,keep_default_na=False)
        for rec in c.to_dict("records"):
            key=json.loads(rec.pop("_cache_key"))
            cache[tuple(key)]={k:(np.nan if v=="" else v) for k,v in rec.items()}

    keys=[(str(r.slug),norm(r.dob)[:10],norm(r.place_of_birth),norm(r.profession)) for r in people.itertuples()]
    missing=[i for i,k in enumerate(keys) if k not in cache]
    if missing:
        sys.path.insert(0,SA)
        import build_labels
        import tempfile,shutil
        sub=people.iloc[missing].copy()
        valid=pd.to_datetime(sub.dob.astype(str).str[:10],format="%Y-%m-%d",errors="coerce").notna()
        good=sub[valid].copy()
        if len(good):
            with tempfile.TemporaryDirectory() as td:
                build_labels.OUT=td+"/"
                # The original builder expects a string or value usable by resolve_place.
                good.loc[:,"place_of_birth"]=good.place_of_birth.fillna("")
                build_labels.build(good,"slug","batch")
                new=pd.read_csv(os.path.join(td,"labels_batch.csv"))
            add_labels(new,good)
        for r in sub[~valid].itertuples():
            cache[(str(r.slug),norm(r.dob)[:10],norm(r.place_of_birth),norm(r.profession))]=dict(slug=str(r.slug),dob=norm(r.dob),profession_raw=r.profession,occupation=build_labels.norm_occ(r.profession))

    out=pd.DataFrame([cache[k] for k in keys])
    assert len(out)==len(people) and list(out.slug.astype(str))==list(people.slug.astype(str))
    import datetime as dt
    sys.path.insert(0, SA)
    import build_bodies as bb
    out = out.drop(columns=[f"sid_{b}" for b in list(bb.BODIES) + ["rahu"]], errors="ignore").copy()
    for b in list(bb.BODIES) + ["rahu"]:
        out[f"sid_{b}"] = np.full(len(out), np.nan, dtype=float)
    ok = out["birth_utc"].notna().to_numpy() if "birth_utc" in out else np.zeros(len(out), dtype=bool)
    if ok.any():
        t = bb.ts.from_datetimes([dt.datetime.fromisoformat(str(v)) for v in out.loc[ok, "birth_utc"]])
        ay = bb.lahiri(t.tt)
        for body, key in bb.BODIES.items():
            sid = (bb.lon_of(key, t) - ay) % 360.0
            out.loc[ok, f"sid_{body}"] = np.floor(sid / 30.0)
        out.loc[ok, "sid_rahu"] = np.floor(((bb.mean_node(t.tt) - ay) % 360.0) / 30.0)
    for body in list(bb.BODIES) + ["rahu"]:
        col = f"sid_{body}"
        if col not in out:
            out[col] = np.nan
        if col not in COLS:
            COLS.append(col)

    sys.path.insert(0, SA)
    import build_phasor
    out, phasor_stats = build_phasor.add(out, people, "slug")
    with open(os.path.join(os.path.dirname(os.path.abspath(dst)), "phasor_meta.json"), "w") as f:
        json.dump(dict(sha256=phasor_stats["sha256"], r6=phasor_stats["r6"]), f, indent=1)
    print(json.dumps(dict(phasor=phasor_stats)), flush=True)
    out = out.drop(columns=["sun_trop"], errors="ignore")
    out.to_csv(dst,index=False)

    stored=[]
    for k in dict.fromkeys(keys):
        rec=dict(cache[k]); rec["_cache_key"]=json.dumps(list(k),ensure_ascii=False)
        stored.append(rec)
    pd.DataFrame(stored).to_csv(CACHE+".tmp",index=False)
    os.replace(CACHE+".tmp",CACHE)
    print(json.dumps(dict(people=len(people),new_labels=len(missing),
                          missing={c:int(out[c].isna().sum()) for c in COLS[1:]})),flush=True)

if __name__=="__main__":
    main()
