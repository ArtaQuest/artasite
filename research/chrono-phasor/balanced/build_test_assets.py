#!/usr/bin/env python3
"""Build held-out TEST assets: person-level frozen 6-backbone embeddings + ephemeris grids for the differentiable phasor.
Test is only used for the final frozen scoring; nothing here fits anything."""
import csv, hashlib, json, sys, datetime
from pathlib import Path
import numpy as np
import pandas as pd

REPO = Path("/workspace/artasite/research/chrono-phasor")
for p in (str(REPO), str(REPO / "model"), str(REPO / "data")):
    sys.path.insert(0, p)
import chrono_phasor_ennead as cpe
import chrono_data as cd
import variable_peaks as vp
from alignment import resolve_birth_times_batch

WORK = Path("/workspace/cp_work")
EMB = WORK / "embeddings"
OUT = WORK / "balanced"
T = np.load(WORK / "r3_outputs/test_trackB_targets.npz")
test_ids = T["person_ids"].astype(str)
tid = {s: i for i, s in enumerate(test_ids)}
n = len(test_ids)

GEN = ["siglip2-so400m", "dinov2-large-reg", "eva02-large", "convnextv2-large"]
sums = {}
cnt = np.zeros(n)
for bb in GEN:
    dim = None
    acc = None
    c = np.zeros(n)
    for sh in range(3):
        m = pd.read_csv(EMB / f"chrono-phasor-embed-shard-{sh}/embeddings/{bb}/shard-{sh}-of-3.manifest.csv")
        a = np.load(EMB / f"chrono-phasor-embed-shard-{sh}/embeddings/{bb}/shard-{sh}-of-3.npy")
        if acc is None:
            acc = np.zeros((n, a.shape[1]))
        idx = m.person_id.astype(str).map(tid)
        ok = idx.notna().to_numpy() & (m.status.astype(str) == "ok").to_numpy()
        X = a[ok].astype(np.float64)
        X /= np.maximum(np.linalg.norm(X, axis=1, keepdims=True), 1e-12)
        ii = idx[ok].astype(int).to_numpy()
        np.add.at(acc, ii, X)
        np.add.at(c, ii, 1)
    acc /= np.maximum(c[:, None], 1)
    acc /= np.maximum(np.linalg.norm(acc, axis=1, keepdims=True), 1e-12)
    sums[bb] = acc
    print(bb, "persons with images", int((c > 0).sum()))

face = {k: None for k in ("buffalo_l", "adaface_ir101")}
fc = {k: np.zeros(n) for k in face}
for sh in range(3):
    z = np.load(EMB / f"chrono-phasor-face-emb-shard-{sh}/face_shard_{sh}.npz", allow_pickle=False)
    df = pd.read_csv(EMB / f"chrono-phasor-face-emb-shard-{sh}/face_shard_{sh}.csv", usecols=["slug", "face_detected"])
    slug = df.slug.astype(str).map(tid)
    det = df.face_detected.astype(str).isin(["True", "true", "1"]).to_numpy()
    for k in face:
        X = z[k].astype(np.float64)
        nrm = np.linalg.norm(X, axis=1)
        ok = slug.notna().to_numpy() & det & (nrm > 1e-6)
        if face[k] is None:
            face[k] = np.zeros((n, X.shape[1]))
        Xn = X[ok] / nrm[ok][:, None]
        ii = slug[ok].astype(int).to_numpy()
        np.add.at(face[k], ii, Xn)
        np.add.at(fc[k], ii, 1)
for k in face:
    face[k] /= np.maximum(fc[k][:, None], 1)
    nz = np.linalg.norm(face[k], axis=1) > 0
    face[k][nz] /= np.linalg.norm(face[k][nz], axis=1, keepdims=True)
    print(k, "persons with faces", int(nz.sum()))

np.savez(OUT / "test_person_frozen_emb.npz", person_ids=test_ids,
         **{f"emb_{b}": sums[b].astype(np.float32) for b in GEN},
         **{f"emb_{k}": face[k].astype(np.float32) for k in face})

# ---- ephemeris for test persons ----
man = {}
with (REPO / "data/split_manifest.csv").open() as f:
    for row in csv.DictReader(f):
        man[row["person_id_sha1"]] = row["split"]
people = {}
geo = {}
with (WORK / "meta/turkish_female_famousbirthdays/people.csv").open(encoding="utf-8") as f:
    for row in csv.DictReader(f):
        slug = cd.extract_slug(row.get("profile_url", ""), row.get("photo_path", ""))
        if slug in tid:
            place = row.get("place_of_birth", "")
            if place not in geo:
                g = cd.geocode_place(place)
                geo[place] = (g[0], g[1]) if g is not None else (None, None)
            people[slug] = (row["dob"],) + geo[place]
assert len(people) == n
recs, summ = resolve_birth_times_batch([people[s] for s in test_ids], half_window_hours=6.0)
ut = np.array([r.ut_jd for r in recs]); lst = np.array([r.lst_jd for r in recs])
print("test birth times", summ)

def eph(jds):
    lons_d, _, md_d, _, _, _ = cpe.evaluate_ephemeris_and_phasors(jds, jd_epoch=0.0, ts_numerology=jds)
    return (np.stack([lons_d[b] for b in cpe.BODY_ORDER]), np.stack([md_d[b] / cpe.PHI_SUN_0 for b in cpe.BODY_ORDER]))

tl, tp = eph(ut)
jd0 = np.floor(lst).astype(np.int64)
s_frac = lst - jd0
C = np.load(WORK / "phasor_tuning/ephemeris_cache.npz")
# noon grid of train/val cache: reconstruct unique noons
# We recompute the unique noons list exactly as precompute did.
D = np.load(WORK / "cache/person_data.npz")
lst_tv = C["lst_jds"]
jd0_tv = np.floor(lst_tv).astype(np.int64)
unique_noons = np.unique(np.concatenate([jd0_tv, jd0_tv + 1]))
assert len(unique_noons) == len(C["k_noons"])
need = np.unique(np.concatenate([jd0, jd0 + 1]))
missing = np.setdiff1d(need, unique_noons)
print("test noons", len(need), "missing from cache grid", len(missing))
all_noons = np.union1d(unique_noons, need)
if len(missing):
    nl, npf = eph(all_noons.astype(np.float64))
else:
    nl, npf = C["noon_lons"], C["noon_phi"]
idx0 = np.searchsorted(all_noons, jd0); idx1 = np.searchsorted(all_noons, jd0 + 1)
k_noons = vp.digit_root_from_noon_jd(all_noons).astype(np.int8)
np.savez(OUT / "test_ephemeris.npz", test_live_lons=tl, test_live_phi=tp, noon_lons=nl, noon_phi=npf,
         k_noons=k_noons, idx0=idx0, idx1=idx1, s_frac=s_frac, ut_jds=ut, lst_jds=lst,
         noon_grid_extended=np.array([len(missing) > 0]))
# verify Track B targets
win = json.loads((WORK / "phasor_tuning/winning_phasor_params.json").read_text())["params"]
ap = win["astro"]
from alignment import CandidateParams
cand = CandidateParams(astro_mode="aligned_chaldean", A_astro=ap["A_astro"], gamma=ap["gamma"], body_multipliers=ap["body_multipliers"],
                       phase_swing_deg=ap["phase_swing_deg"], dignity_strength=ap["dignity_strength"], venus_radial_eps=ap["venus_radial_eps"],
                       pluto_mode=ap["pluto_mode"], r6_mode="equal_area", r6_override=None)
ev = vp.compute_cp6_targets(ut, lst, cand, beta=win["beta"], radial_span_frac=win["radial_span_frac"], smoothstep_order=win["smoothstep_order"])
print("test Track B target max diff", float(np.max(np.abs(ev["xy"] - np.column_stack([T["target_x"], T["target_y"]])))))
