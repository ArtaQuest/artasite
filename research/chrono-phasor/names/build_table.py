#!/usr/bin/env python3
"""Build the person table for the name study: slug, split, names, dob, birth year, Track B targets, class."""
import csv, hashlib, json, sys
from pathlib import Path
import numpy as np

REPO = Path("/workspace/artasite/research/chrono-phasor")
for p in (str(REPO), str(REPO / "model"), str(REPO / "data"), "/workspace/cp_work/phasor_tuning"):
    sys.path.insert(0, p)
import chrono_data as cd
from fast_cp6 import FastCP6Evaluator, BODY_ORDER
from alignment import CandidateParams

WORK = Path("/workspace/cp_work")
OUT = WORK / "names"
man = {r["person_id_sha1"]: r["split"] for r in csv.DictReader((REPO / "data/split_manifest.csv").open())}
rows = []
with (WORK / "meta/turkish_female_famousbirthdays/people.csv").open(encoding="utf-8") as f:
    for r in csv.DictReader(f):
        slug = cd.extract_slug(r.get("profile_url", ""), r.get("photo_path", ""))
        sp = man[hashlib.sha1(slug.encode()).hexdigest()[:16]]
        ft = r["full_name"].strip().split()[0] if r["full_name"].strip() else ""
        rows.append((slug, sp, r["matched_ascii_names"].strip(), ft, r["dob"].strip()))
by_slug = {r[0]: r for r in rows}

# train/val Track B targets via fast_cp6 (same as the face models)
win = json.loads((WORK / "phasor_tuning/winning_phasor_params.json").read_text())["params"]
ap = win["astro"]
cand = CandidateParams(astro_mode=ap["astro_mode"], A_astro=ap["A_astro"], gamma=ap["gamma"],
    body_multipliers={k: float(ap["body_multipliers"][k]) for k in BODY_ORDER},
    phase_swing_deg=ap["phase_swing_deg"], dignity_strength=ap["dignity_strength"],
    venus_radial_eps=ap["venus_radial_eps"], pluto_mode=ap["pluto_mode"], r6_mode="equal_area", r6_override=None)
ev = FastCP6Evaluator()
Y, rms, info = ev.compute_targets(cand, win["beta"], win["radial_span_frac"], win["smoothstep_order"])
r6 = float(info["r6"])
D = np.load(WORK / "cache/person_data.npz")
ids = D["p_ids"].astype(str); isval = D["p_is_val"]
T = np.load(WORK / "r3_outputs/test_trackB_targets.npz")

slug_l, split_l, name_l, ft_l, dob_l, Y_l, lab_l = [], [], [], [], [], [], []
for s, v, yy in zip(ids, isval, Y):
    r = by_slug[s]
    assert r[1] == ("val" if v else "train")
    slug_l.append(s); split_l.append(r[1]); name_l.append(r[2]); ft_l.append(r[3]); dob_l.append(r[4])
    Y_l.append(yy); lab_l.append(int(D["p_lbl"][len(slug_l) - 1]))
for i, s in enumerate(T["person_ids"].astype(str)):
    r = by_slug[s]
    assert r[1] == "test"
    slug_l.append(s); split_l.append("test"); name_l.append(r[2]); ft_l.append(r[3]); dob_l.append(r[4])
    Y_l.append([T["target_x"][i], T["target_y"][i]]); lab_l.append(int(T["label"][i]))

slug_l = np.array(slug_l); split_l = np.array(split_l)
Y_l = np.array(Y_l, dtype=np.float64); lab_l = np.array(lab_l)
# label check: day-of-month digital root
day = np.array([int(d[8:10]) for d in dob_l])
dr = 1 + ((day - 1) % 9)
print("label == digital root:", float(np.mean(dr == lab_l)))
import chrono_phasor_ennead as cpe
geo = np.array([cpe.classify_point(complex(x, y), r6) for x, y in Y_l])
print("geometric class == label:", float(np.mean(geo == lab_l)), "r6", r6)
yr = np.array([int(d[:4]) for d in dob_l])
print("n", len(slug_l), {s: int((split_l == s).sum()) for s in ("train", "val", "test")})
print("year range", yr.min(), yr.max(), "years < 1900:", int((yr < 1900).sum()))
np.savez(OUT / "person_table.npz", slug=slug_l, split=split_l, name=np.array(name_l), first_token=np.array(ft_l),
         dob=np.array(dob_l), year=yr, day=day, Y=Y_l, label=lab_l, r6=np.array([r6]))
