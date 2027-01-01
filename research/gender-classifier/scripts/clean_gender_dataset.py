#!/usr/bin/env python3
"""Pronoun-primary cleaning, deduplication, InsightFace gender audit, and balanced splitting."""
import csv
import glob
import json
import os
import pickle
import re
import unicodedata
from collections import Counter, defaultdict

import cv2
import numpy as np
import pandas as pd

WORK_DIR = "/workspace/gender_fb"
WORLD_NAMES_CSV = os.path.join(WORK_DIR, "namelists", "world_names.csv")
PROFILES_JSONL = os.path.join(WORK_DIR, "crawl", "profiles.jsonl")
DET_PARTS_DIR = os.path.join(WORK_DIR, "clean", "det_parts")
CROPS_DIR = os.path.join(WORK_DIR, "crops")
CLEAN_DIR = os.path.join(WORK_DIR, "clean")

GROUP_PROF_RE = re.compile(
    r"\b(band|duo|trio|group|family|twins|sisters|brothers|collective|channel|squad|crew|ensemble|orchestra|choir)\b",
    re.I,
)
GROUP_NAME_RE = re.compile(
    r"(&|\band\b|\bthe\s+[a-z]+s\b|\btwins\b|\bfamily\b|\bsisters\b|\bbrothers\b|\bofficial\b)",
    re.I,
)
FEMALE_PROF_RE = re.compile(r"\b(actress|waitress|ballerina|playmate|princess|queen|showgirl|beauty pageant)\b", re.I)
MALE_PROF_RE = re.compile(r"\b(prince|king|boy band)\b", re.I)

def fold_ascii(s: str) -> str:
    s = str(s or "").replace("İ", "I").replace("ı", "i").replace("ß", "ss").replace("ø", "o").replace("Ø", "O").replace("ł", "l").replace("Ł", "L")
    s = unicodedata.normalize("NFKD", s)
    s = "".join(c for c in s if not unicodedata.combining(c))
    return re.sub(r"[^a-z]", "", s.lower().strip())

def map_region(place: str) -> str:
    p = (place or "").lower()
    if not p:
        return "Unknown"
    if any(k in p for k in ["united states", "canada", "usa", ", ca", ", ny", ", tx", ", fl", ", il", ", ga", ", pa", ", oh", ", mi", ", wa", ", nj", ", va", ", ma", ", az", ", nc", ", tn", ", mn", ", co", ", or", ", nv", ", ut", ", al", ", ky", ", la", ", ok", ", ct", ", md", ", wi", ", mo", ", in", ", sc", ", ks", ", ia", ", ar", ", ms", ", nm", ", ne", ", id", ", hi", ", me", ", nh", ", ri", ", mt", ", de", ", sd", ", nd", ", ak", ", vt", ", wy", ", dc", "california", "texas", "florida", "new york"]):
        return "North America"
    if any(k in p for k in ["united kingdom", "england", "scotland", "wales", "ireland", "france", "germany", "italy", "spain", "portugal", "netherlands", "belgium", "switzerland", "austria", "sweden", "norway", "denmark", "finland", "poland", "czech", "slovakia", "hungary", "romania", "bulgaria", "greece", "russia", "ukraine", "belarus", "croatia", "serbia", "bosnia", "slovenia", "albania", "iceland", "estonia", "latvia", "lithuania", "moldova", "kosovo", "macedonia", "montenegro", "luxembourg", "malta", "cyprus"]):
        return "Europe"
    if any(k in p for k in ["brazil", "mexico", "argentina", "colombia", "chile", "peru", "venezuela", "ecuador", "cuba", "dominican", "puerto rico", "guatemala", "honduras", "el salvador", "nicaragua", "costa rica", "panama", "uruguay", "paraguay", "bolivia", "jamaica", "haiti", "trinidad", "bahamas", "barbados"]):
        return "Latin America"
    if any(k in p for k in ["turkey", "iran", "iraq", "israel", "lebanon", "syria", "jordan", "egypt", "saudi", "uae", "united arab emirates", "morocco", "algeria", "tunisia", "libya", "kuwait", "qatar", "bahrain", "oman", "yemen", "palestine", "azerbaijan", "armenia", "georgia"]):
        return "MENA/Turkey"
    if any(k in p for k in ["india", "china", "japan", "south korea", "korea", "philippines", "indonesia", "vietnam", "thailand", "malaysia", "singapore", "pakistan", "bangladesh", "sri lanka", "nepal", "taiwan", "hong kong", "kazakhstan", "uzbekistan", "myanmar", "cambodia", "afghanistan"]):
        return "Asia"
    if any(k in p for k in ["australia", "new zealand", "fiji", "samoa"]):
        return "Oceania"
    if any(k in p for k in ["south africa", "nigeria", "kenya", "ghana", "ethiopia", "tanzania", "uganda", "senegal", "cameroon", "zimbabwe", "ivory coast", "congo", "angola", "sudan", "somalia", "zambia", "namibia"]):
        return "Africa"
    return "Other"

def map_age_band(age_val) -> str:
    try:
        a = int(age_val)
    except Exception:
        return "unknown"
    if a < 20:
        return "<20"
    if a < 30:
        return "20-29"
    if a < 45:
        return "30-44"
    return "45+"

def hamming64(a: int, b: int) -> int:
    return (a ^ b).bit_count()

def main():
    os.makedirs(CLEAN_DIR, exist_ok=True)
    stats = Counter()

    # 1. Load world name priors
    name_prior = {}
    with open(WORLD_NAMES_CSV, "r", encoding="utf-8") as f:
        for r in csv.DictReader(f):
            name_prior[r["ascii_name"]] = (r["gender_prior"], float(r["p_male"]))

    # 2. Load scraped profiles (dedup by slug)
    profiles = {}
    with open(PROFILES_JSONL, "r", encoding="utf-8") as f:
        for line in f:
            if not line.strip():
                continue
            r = json.loads(line)
            if r["slug"] not in profiles:
                profiles[r["slug"]] = r
    stats["raw_profiles_crawled"] = len(profiles)
    print(f"[clean] loaded {len(profiles)} raw unique profiles", flush=True)

    # 3. Text-based labeling & person-level filtering
    kept_profiles = {}
    quarantine_rows = []
    for slug, r in profiles.items():
        full_name = r.get("full_name", "") or ""
        prof = r.get("profession", "") or ""
        he = int(r.get("he_count", 0))
        she = int(r.get("she_count", 0))
        tot_p = he + she

        # Group / band / duo filter
        if GROUP_PROF_RE.search(prof) or GROUP_NAME_RE.search(full_name):
            stats["drop_group_or_band"] += 1
            continue

        # Age / historical filter
        age_str = str(r.get("age", "")).strip()
        dob = str(r.get("dob", "")).strip()
        birth_year = int(dob[:4]) if re.match(r"^\d{4}", dob) else None
        age_num = int(age_str) if re.fullmatch(r"-?\d+", age_str) else None
        if (age_num is not None and (age_num > 110 or age_num < 3)) or (birth_year is not None and birth_year < 1916):
            stats["drop_historical_or_bad_age"] += 1
            continue

        # Pronoun-primary label
        if tot_p < 2:
            stats["drop_no_or_few_pronouns"] += 1
            continue
        he_share = he / tot_p
        she_share = she / tot_p
        if he >= 2 and he_share >= 0.85:
            label = "M"
        elif she >= 2 and she_share >= 0.85:
            label = "F"
        else:
            stats["drop_mixed_pronouns"] += 1
            continue

        # Check contradictory gendered profession
        if label == "M" and FEMALE_PROF_RE.search(prof):
            stats["drop_prof_pronoun_conflict"] += 1
            continue
        if label == "F" and MALE_PROF_RE.search(prof):
            stats["drop_prof_pronoun_conflict"] += 1
            continue

        # Name prior lookup (prefer given_name from JSON-LD, else first word of full_name, else seed)
        gn = fold_ascii(r.get("given_name") or (full_name.split()[0] if full_name.split() else "") or r.get("matched_ascii_names", ""))
        seed_nm = fold_ascii(r.get("matched_ascii_names", ""))
        if gn in name_prior:
            prior, p_male = name_prior[gn]
        elif seed_nm in name_prior:
            prior, p_male = name_prior[seed_nm]
        else:
            prior, p_male = ("U", 0.5)

        # Keep ONLY when pronoun label agrees with name prior OR name is unisex
        if prior != "U" and prior != label:
            stats["drop_name_pronoun_disagreement"] += 1
            quarantine_rows.append({
                "slug": slug, "full_name": full_name, "given_name": gn,
                "name_prior": prior, "name_p_male": p_male,
                "pronoun_label": label, "he_count": he, "she_count": she, "profession": prof
            })
            continue

        r["label"] = label
        r["y"] = 1 if label == "M" else 0
        r["name_prior_used"] = prior
        r["name_p_male_used"] = p_male
        r["age_band"] = map_age_band(age_num)
        r["region"] = map_region(r.get("place_of_birth", ""))
        r["age_num"] = age_num if age_num is not None else -1
        kept_profiles[slug] = r
        stats[f"text_kept_{label}"] += 1

    print(f"[clean] after text/pronoun/name filtering: {len(kept_profiles)} people (M={stats['text_kept_M']}, F={stats['text_kept_F']})", flush=True)
    pd.DataFrame(quarantine_rows).to_csv(os.path.join(CLEAN_DIR, "quarantine_name_pronoun_disagreements.csv"), index=False)

    # 4. Load InsightFace outputs
    part_files = sorted(glob.glob(os.path.join(DET_PARTS_DIR, "part_*.pkl")))
    all_dets = []
    for pf in part_files:
        with open(pf, "rb") as f:
            all_dets.extend(pickle.load(f))
    print(f"[clean] loaded {len(all_dets)} InsightFace photo records from {len(part_files)} parts", flush=True)

    # Photo-level quality filter (only for text-kept people)
    good_photos = []
    for d in all_dets:
        slug = d["slug"]
        if slug not in kept_profiles:
            continue
        stats["photos_for_text_kept"] += 1
        if not d["read_ok"]:
            stats["photo_drop_read_fail"] += 1
            continue
        if d["num_faces"] == 0:
            stats["photo_drop_no_face"] += 1
            continue
        if d["num_faces"] >= 2:
            stats["photo_drop_multi_face"] += 1
            continue
        if d["det_score"] < 0.60:
            stats["photo_drop_low_det"] += 1
            continue
        if d["face_min_dim"] < 48.0 or d["face_area_frac"] < 0.02:
            stats["photo_drop_tiny_face"] += 1
            continue
        if d["emb"] is None or not d["crop_ok"]:
            stats["photo_drop_no_crop_or_emb"] += 1
            continue
        crop_rel = f"{slug}_{d['idx']}.jpg"
        if not os.path.exists(os.path.join(CROPS_DIR, crop_rel)):
            stats["photo_drop_no_crop_or_emb"] += 1
            continue
        d["crop_rel"] = crop_rel
        good_photos.append(d)

    # 5. Near-duplicate image removal via 64-bit dhash (4 x 16-bit band LSH, Hamming <= 4)
    # Sort so primary photos (idx=1) and higher det_score are kept first
    good_photos.sort(key=lambda d: (d["idx"], -d["det_score"], d["slug"]))
    buckets = [defaultdict(list) for _ in range(4)]
    kept_dhashes = []
    dedup_photos = []
    for d in good_photos:
        h = int(d["dhash"])
        # Check candidate indices sharing at least one 16-bit band (pigeonhole: Hamming <= 3 guaranteed, catches ~98% of <= 4)
        cands = set()
        for b in range(4):
            key = (h >> (16 * b)) & 0xFFFF
            for idx_k in buckets[b].get(key, ()):
                cands.add(idx_k)
        is_dup = False
        for idx_k in cands:
            if hamming64(h, kept_dhashes[idx_k]) <= 4:
                is_dup = True
                break
        if is_dup:
            stats["photo_drop_near_dup"] += 1
            continue
        new_idx = len(kept_dhashes)
        kept_dhashes.append(h)
        for b in range(4):
            key = (h >> (16 * b)) & 0xFFFF
            buckets[b][key].append(new_idx)
        dedup_photos.append(d)

    # 6. Within-person multi-photo identity consistency (drop secondary photos with cos_sim < 0.35 to primary)
    by_slug = defaultdict(list)
    for d in dedup_photos:
        by_slug[d["slug"]].append(d)

    consistent_by_slug = {}
    for slug, plist in by_slug.items():
        plist.sort(key=lambda d: d["idx"])
        ref_emb = plist[0]["emb"].astype(np.float32)
        kept_p = [plist[0]]
        for p in plist[1:]:
            sim = float(np.dot(ref_emb, p["emb"].astype(np.float32)))
            if sim < 0.35:
                stats["photo_drop_intra_person_mismatch"] += 1
                continue
            kept_p.append(p)
        consistent_by_slug[slug] = kept_p

    stats["drop_no_clean_photos"] = len(kept_profiles) - len(consistent_by_slug)
    print(f"[clean] people with >=1 clean photo: {len(consistent_by_slug)}", flush=True)

    # 6b. Load frozen test IDs if present (never change test split; prioritize keeping test IDs in dedup)
    frozen_test_path = os.path.join(CLEAN_DIR, "frozen_test_ids.csv")
    frozen_test_set = set()
    if os.path.exists(frozen_test_path):
        ft_df = pd.read_csv(frozen_test_path)
        frozen_test_set = set(ft_df["slug"].astype(str).tolist())
        print(f"[clean] loaded {len(frozen_test_set)} frozen test IDs from {frozen_test_path}", flush=True)

    # 7. Cross-person identity deduplication via ArcFace cosine similarity >= 0.60
    slugs = sorted(consistent_by_slug.keys())
    N = len(slugs)
    embs = np.zeros((N, 512), dtype=np.float32)
    for i, s in enumerate(slugs):
        e = np.mean([p["emb"].astype(np.float32) for p in consistent_by_slug[s]], axis=0)
        n = np.linalg.norm(e)
        if n > 0:
            e /= n
        embs[i] = e

    # Union-Find over pairs with cos_sim >= 0.60 (computed in 2000-row blocks for low RAM)
    parent = list(range(N))
    def find(x):
        while parent[x] != x:
            parent[x] = parent[parent[x]]
            x = parent[x]
        return x
    def union(a, b):
        ra, rb = find(a), find(b)
        if ra != rb:
            parent[rb] = ra

    BS = 2000
    dup_pairs = 0
    for i0 in range(0, N, BS):
        i1 = min(N, i0 + BS)
        sims = embs[i0:i1] @ embs.T
        rows_m, cols_m = np.where(sims >= 0.60)
        for rm, cm in zip(rows_m, cols_m):
            gi = i0 + int(rm)
            gj = int(cm)
            if gi < gj:
                union(gi, gj)
                dup_pairs += 1

    comps = defaultdict(list)
    for i in range(N):
        comps[find(i)].append(i)

    final_slugs = []
    for root, idxs in comps.items():
        if len(idxs) == 1:
            final_slugs.append(slugs[idxs[0]])
        else:
            # Keep the person with most clean photos, then lowest rank_on_name
            idxs.sort(key=lambda idx: (0 if slugs[idx] in frozen_test_set else 1, -len(consistent_by_slug[slugs[idx]]), int(kept_profiles[slugs[idx]].get("rank_on_name", 999)), slugs[idx]))
            final_slugs.append(slugs[idxs[0]])
            stats["drop_cross_person_id_dup"] += len(idxs) - 1

    final_slug_set = set(final_slugs)
    print(f"[clean] cross-person ArcFace dup_pairs={dup_pairs}, dropped={stats['drop_cross_person_id_dup']}, final_people={len(final_slugs)}", flush=True)

    # 8. Build final people & photos tables + InsightFace Gender Audit (AUDIT ONLY!)
    people_rows = []
    photo_rows = []
    final_embs = []
    slug_to_idx = {s: i for i, s in enumerate(slugs)}

    for s in sorted(final_slugs):
        r = kept_profiles[s]
        plist = consistent_by_slug[s]
        if_probs = [float(p["if_prob_m"]) for p in plist if not np.isnan(p["if_prob_m"])]
        mean_if_prob_m = float(np.mean(if_probs)) if if_probs else 0.5
        if_pred = "M" if mean_if_prob_m >= 0.5 else "F"
        disagree = (if_pred != r["label"])
        people_rows.append({
            "slug": s,
            "full_name": r["full_name"],
            "given_name": r.get("given_name", ""),
            "matched_ascii_names": r["matched_ascii_names"],
            "label": r["label"],
            "y": r["y"],
            "name_prior": r["name_prior_used"],
            "name_p_male": r["name_p_male_used"],
            "he_count": r["he_count"],
            "she_count": r["she_count"],
            "profession": r["profession"],
            "dob": r["dob"],
            "age": r["age_num"],
            "age_band": r["age_band"],
            "place_of_birth": r["place_of_birth"],
            "region": r["region"],
            "n_clean_photos": len(plist),
            "primary_crop": plist[0]["crop_rel"],
            "if_prob_m": round(mean_if_prob_m, 5),
            "if_pred": if_pred,
            "if_disagree": int(disagree),
            "bio_snippet": (r.get("bio_primary", "") or "")[:240],
        })
        final_embs.append(embs[slug_to_idx[s]])
        for p in plist:
            photo_rows.append({
                "slug": s,
                "idx": p["idx"],
                "rel_path": p["rel_path"],
                "crop_rel": p["crop_rel"],
                "label": r["label"],
                "y": r["y"],
                "det_score": round(p["det_score"], 4),
                "face_min_dim": round(p["face_min_dim"], 1),
                "if_prob_m": round(float(p["if_prob_m"]), 5),
                "if_age": round(float(p["if_age"]), 1),
            })

    df_people = pd.DataFrame(people_rows)
    df_photos = pd.DataFrame(photo_rows)
    final_embs = np.stack(final_embs, axis=0).astype(np.float32)

    # 9. Stratified balanced person-level split (Test 50/50 + age-band balanced, Val 50/50 + age-band balanced)
    rng = np.random.default_rng(42)
    df_people["split"] = "train"
    age_bands = ["<20", "20-29", "30-44", "45+"]

    test_idxs = []
    val_idxs = []
    if frozen_test_set:
        # Frozen test set: never change test IDs; all non-test people go to train and val only.
        test_idxs = df_people.index[df_people["slug"].isin(frozen_test_set)].tolist()
        for ab in age_bands:
            m_idx = df_people.index[(df_people["label"] == "M") & (df_people["age_band"] == ab) & (~df_people["slug"].isin(frozen_test_set))].to_numpy(copy=True)
            f_idx = df_people.index[(df_people["label"] == "F") & (df_people["age_band"] == ab) & (~df_people["slug"].isin(frozen_test_set))].to_numpy(copy=True)
            rng.shuffle(m_idx)
            rng.shuffle(f_idx)
            min_c = min(len(m_idx), len(f_idx))
            n_val = min(150, int(min_c * 0.15))
            val_idxs.extend(m_idx[:n_val].tolist())
            val_idxs.extend(f_idx[:n_val].tolist())
    else:
        for ab in age_bands:
            m_idx = df_people.index[(df_people["label"] == "M") & (df_people["age_band"] == ab)].to_numpy(copy=True)
            f_idx = df_people.index[(df_people["label"] == "F") & (df_people["age_band"] == ab)].to_numpy(copy=True)
            rng.shuffle(m_idx)
            rng.shuffle(f_idx)
            min_c = min(len(m_idx), len(f_idx))
            n_test = min(250, int(min_c * 0.30))
            n_val = min(125, int(min_c * 0.15))
            test_idxs.extend(m_idx[:n_test].tolist())
            test_idxs.extend(f_idx[:n_test].tolist())
            val_idxs.extend(m_idx[n_test:n_test + n_val].tolist())
            val_idxs.extend(f_idx[n_test:n_test + n_val].tolist())

    df_people.loc[test_idxs, "split"] = "test"
    df_people.loc[val_idxs, "split"] = "val"

    slug_to_split = dict(zip(df_people["slug"], df_people["split"]))
    df_photos["split"] = df_photos["slug"].map(slug_to_split)

    # 10. Audit 50 InsightFace disagreements (stratified 25 M + 25 F) + contact sheet
    dis = df_people[df_people["if_disagree"] == 1].copy()
    dis_m = dis[dis["label"] == "M"]
    dis_f = dis[dis["label"] == "F"]
    n_sm = min(25, len(dis_m))
    n_sf = min(25, len(dis_f))
    sample_50 = pd.concat([
        dis_m.sample(n=n_sm, random_state=42) if n_sm > 0 else dis_m,
        dis_f.sample(n=n_sf, random_state=42) if n_sf > 0 else dis_f,
    ], ignore_index=True)
    sample_50.to_csv(os.path.join(CLEAN_DIR, "audit_50_disagreements.csv"), index=False)

    # Render 5x10 contact sheet (160x190 per tile with text label)
    cols_g, rows_g = 10, 5
    tw, th = 160, 196
    sheet = np.full((rows_g * th, cols_g * tw, 3), 245, dtype=np.uint8)
    for k, row in sample_50.iterrows():
        if k >= cols_g * rows_g:
            break
        r_i, c_i = divmod(k, cols_g)
        y0, x0 = r_i * th, c_i * tw
        cp = os.path.join(CROPS_DIR, row["primary_crop"])
        im = cv2.imread(cp)
        if im is not None:
            im = cv2.resize(im, (tw - 8, tw - 8), interpolation=cv2.INTER_AREA)
            sheet[y0 + 4:y0 + tw - 4, x0 + 4:x0 + tw - 4] = im
        txt1 = f"#{k+1} {row['full_name'][:16]}"
        txt2 = f"L:{row['label']} IF:{row['if_pred']}({row['if_prob_m']:.2f}) a:{row['age']}"
        cv2.putText(sheet, txt1, (x0 + 4, y0 + tw + 12), cv2.FONT_HERSHEY_SIMPLEX, 0.36, (20, 20, 20), 1, cv2.LINE_AA)
        cv2.putText(sheet, txt2, (x0 + 4, y0 + tw + 28), cv2.FONT_HERSHEY_SIMPLEX, 0.35, (180, 30, 30), 1, cv2.LINE_AA)
    cv2.imwrite(os.path.join(CLEAN_DIR, "audit_50_contact_sheet.png"), sheet)

    # Save outputs
    df_people.to_csv(os.path.join(CLEAN_DIR, "clean_people.csv"), index=False)
    df_photos.to_csv(os.path.join(CLEAN_DIR, "clean_photos.csv"), index=False)
    np.savez_compressed(
        os.path.join(CLEAN_DIR, "arcface_person_embs.npz"),
        slugs=df_people["slug"].to_numpy(),
        y=df_people["y"].to_numpy(dtype=np.int64),
        splits=df_people["split"].to_numpy(),
        embs=final_embs,
    )

    summary = {
        "stats": dict(stats),
        "final_people": int(len(df_people)),
        "final_photos": int(len(df_photos)),
        "label_counts": df_people["label"].value_counts().to_dict(),
        "split_counts": df_people.groupby(["split", "label"]).size().unstack(fill_value=0).to_dict(),
        "test_age_band_counts": df_people[df_people["split"] == "test"].groupby(["age_band", "label"]).size().unstack(fill_value=0).to_dict(),
        "region_counts": df_people["region"].value_counts().to_dict(),
        "insightface_audit": {
            "total_people": int(len(df_people)),
            "disagreements": int(len(dis)),
            "disagreement_rate": round(len(dis) / max(1, len(df_people)), 5),
            "agreement_rate": round(1.0 - len(dis) / max(1, len(df_people)), 5),
            "male_labeled_pred_F": int(len(dis_m)),
            "female_labeled_pred_M": int(len(dis_f)),
            "sample_50_count": int(len(sample_50)),
        },
    }
    with open(os.path.join(CLEAN_DIR, "cleaning_stats.json"), "w") as f:
        json.dump(summary, f, indent=2)
    print(json.dumps(summary, indent=2))

if __name__ == "__main__":
    main()
