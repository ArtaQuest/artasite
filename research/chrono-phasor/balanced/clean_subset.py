#!/usr/bin/env python3
"""Cleaned-subset masks: keep_final == true in clean_people.csv, intersected with image keep flags in clean_images.csv."""
from __future__ import annotations
import hashlib
import numpy as np, pandas as pd

CLEAN = "/workspace/cp_work/clean"


def pid_of(slug: str) -> str:
    return hashlib.sha1(str(slug).encode()).hexdigest()[:16]


def load_clean():
    p = pd.read_csv(f"{CLEAN}/clean_people.csv")
    im = pd.read_csv(f"{CLEAN}/clean_images.csv")
    p["person_id"] = p["person_id"].astype(str)
    im["person_id"] = im["person_id"].astype(str)
    keep_people = set(p.loc[p["keep_final"].astype(str).str.lower().isin(["true", "1"]), "person_id"])
    img_keep = dict(zip(im["image_path"].astype(str), im["keep"].astype(str).str.lower().isin(["true", "1"])))
    return p, im, keep_people, img_keep


def person_keep_mask(slugs, keep_people):
    return np.array([pid_of(s) in keep_people for s in slugs])
