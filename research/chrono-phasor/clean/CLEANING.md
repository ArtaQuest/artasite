# Chrono Phasor: cleaned dataset manifest

One shared set of people for the name model and the face model. keep_final = true means the person passes every person check and has at least one clean image.

Rules applied (latest user instruction): clean the data in general; use the intersection of the name checks and the face checks; remove males only. Names are not required to be Turkish, so no name is dropped for being English, Korean or anything else. Jessica, Kim and Lee stay as names; only the individual people whose faces are male are removed.

Local outputs, not committed because they list every person: /workspace/cp_work/clean/clean_people.csv and clean_images.csv.
Committed: the scripts, this report and removed_names.csv (name-level counts only).

person_id = first 16 hex chars of sha1(profile slug), the same ID as data/split_manifest.csv. The split is unchanged: train 27,279, validation 2,385, test 2,385. Class = 1 + ((day of month - 1) mod 9).

## Inputs checked

- people.csv: 32,049 people. The photo_path values point to /workspace/turkish-names/famousbirthdays/photos/..., which no longer exists locally. The photos were taken from the private Kaggle dataset chrono-phasor-faces-z, already downloaded and extracted to /workspace/cp_work/clean/dl/x/. All 114,536 images are present and every one decodes.
- Per-image InsightFace buffalo_l detections (boxes, gender, age, number of faces) and ArcFace embeddings were reused from the face-embedding shards. The buffalo_l genderage and detector models were rerun on CPU only to get the gender probabilities and the boxes of secondary faces, which the stored metadata does not include. The rerun gender labels match the stored ones for 99.94% of images.
- The earlier partial cleaning run left people_base.pkl, faces_meta.pkl, name_stats.csv and the Turkish name lists in clean/. These were checked and reused. Its name filtering dropped non-Turkish names, so that part was not reused.

## Person checks

A person can have more than one reason.

| reason | people |
|---|---:|
| male_name | 3254 |
| male_face | 5806 |
| male (name or face) | 6106 |
| bad_dob_missing_or_unparseable | 0 |
| bad_dob_future | 0 |
| bad_dob_age_under_5 | 5 |
| bad_dob_age_over_110 | 1225 |
| bad_dob_placeholder | 0 |
| duplicate_person | 71 |
| non_person_group_or_animal | 12 |
| non_person_no_face | 63 |
| no_clean_image | 345 |

**male_name.** The first name (matched_ascii_names) is mainly male in the US SSA baby-name data (GitHub mirror hackerb9/ssa-baby-names) or in the Turkish name lists (erkek/kadin counts and a Turkish name-gender list). A source counts as male when its male share is at least 0.85.
- If the sources disagree across languages, the faces of the people with that name decide. Eli, for example, is male in the US but female in Turkish; 76% of its bearers have male faces, so it is treated as male.
- If a name is male by the lists but at least 3 people have it and most of them have female faces, the name is not removed as a whole. Each person is then judged by their own faces. This applies to Han, Son, Nam and Merel.
- Male-leaning names with a male share from 0.60 to 0.85 are treated as male only if at least 5 people have the name and at least 80% of them have male faces (Terry, Rene, Ilya). Otherwise they count as unisex.
- Unisex names such as Lee, Kim, Deniz, Andrea and Jean are kept as names. Only the people whose own faces are male are removed.

**male_face.** InsightFace predicts male on most (more than half) of the person's detected photos. A photo counts as male when p(male) > 0.5, which is the model's male label. With a stricter cut of p(male) >= 0.9, 4,542 people would be flagged instead of 5806. The 0.5 cut was chosen because many real male faces get p(male) between 0.5 and 0.9. Among the people kept, 11 have mostly male-labelled faces, and those are ties (exactly half).

**bad_dob.** No date is missing, unparseable or in the future. Age is the age on 2026-12-31.
- Under 5: 5 people.
- Over 110: 1225 people. These are historical figures whose birth dates are real; the recorded age field is simply empty for deceased people. They are removed because the rule says age over 110.
- Placeholders: none found. The most common month-day has 121 people against a mean of 87.6 (z = 3.6). Jan 1 has 112, and no full date has more than 11 people.

**duplicate_person.** No profile_url is repeated. 8 pairs share full_name + dob. Face identity uses the person-level ArcFace centroid (cosine > 0.7) or a near-identical face image across two people (cosine > 0.95). One person is kept from each group, preferring someone already in train, then the person with more photos. 71 people are removed as duplicates.
- Exception: 21 face-similar pairs look like twins or siblings, meaning the same birth date, the same surname and different first names (for example the Origliasso, Merrell and Bawar pairs). Both people are kept.

**non_person.** 12 duos, groups or animals: names containing "&", "and", "Twins" or "Sisters", plus profession Dog or Cat. Christine and the Queens is one performer and is kept. 63 people have no detected face in any photo.

**no_clean_image.** 345 people have no image left after the image checks. For 158 of them this is the only reason for removal.

## Image checks

| reason | images |
|---|---:|
| no_face | 161 |
| tiny_face | 47 |
| multiple_large_faces | 545 |
| corrupt | 0 |
| near_duplicate_within_person | 87 |
| duplicate_across_people | 46 |
| embedding_outlier | 654 |
| kept images | 113023 of 114536 |

- tiny_face: the face box is under 40 px on its longer side.
- multiple_large_faces: a second face of at least 50 px and at least half the size of the chosen face. The stored metadata only gives the number of faces, so all faces were detected again for the 1,848 images with more than one face or with no face. Small background faces are not counted.
- near_duplicate_within_person: pHash distance of 6 or less. The copy with the lower detection score is dropped.
- duplicate_across_people: identical file bytes, or pHash distance of 4 or less together with an ArcFace cosine above 0.7. pHash alone gives many false matches across people. One copy is kept, preferring a person who passes the person checks and is in train. The copies belonging to the other people are dropped.
- embedding_outlier: for people with at least 3 detected faces, the median ArcFace cosine to the person's other faces is below 0.25. This catches photos of a different person, heavy occlusion, paintings and cartoons.

## keep_final by split

| split | people | keep_final | removed | kept % |
|---|---:|---:|---:|---:|
| train | 27279 | 21528 | 5751 | 78.9% |
| val | 2385 | 1838 | 547 | 77.1% |
| test | 2385 | 1809 | 576 | 75.8% |
| all | 32049 | 25175 | 6874 | 78.6% |

## keep_final by split and class

| class | train before | train kept | val before | val kept | test before | test kept |
|---|---:|---:|---:|---:|---:|---:|
| 1 | 3866 | 3105 | 265 | 210 | 265 | 183 |
| 2 | 3466 | 2785 | 265 | 213 | 265 | 198 |
| 3 | 3613 | 2815 | 265 | 195 | 265 | 199 |
| 4 | 3084 | 2397 | 265 | 196 | 265 | 206 |
| 5 | 2699 | 2161 | 265 | 198 | 265 | 201 |
| 6 | 2640 | 2043 | 265 | 207 | 265 | 202 |
| 7 | 2577 | 2018 | 265 | 209 | 265 | 204 |
| 8 | 2637 | 2080 | 265 | 198 | 265 | 209 |
| 9 | 2697 | 2124 | 265 | 212 | 265 | 207 |

## Class balance after cleaning

- val: before, 265 per class. After, 1:210, 2:213, 3:195, 4:196, 5:198, 6:207, 7:209, 8:198, 9:212. Min 195, max 213, ratio max/min 1.092. Largest share 11.59%, smallest 10.61% (balanced = 11.11%). Chi-square against uniform = 2.11 (df 8, 5% critical value 15.51).
- test: before, 265 per class. After, 1:183, 2:198, 3:199, 4:206, 5:201, 6:202, 7:204, 8:209, 9:207. Min 183, max 209, ratio max/min 1.142. Largest share 11.55%, smallest 10.12% (balanced = 11.11%). Chi-square against uniform = 2.35 (df 8, 5% critical value 15.51).

The removals are spread fairly evenly over the classes, so validation and test stay close to balanced. They are no longer exactly 265 per class, so any class-balanced scoring should use the cleaned counts.

If the 1225 people aged over 110 were kept, keep_final would be 25665 instead of 25175.

## Removed male names

removed_names.csv lists 913 names with at least one person removed as male. removal = male_name means the whole name was removed as mainly male. removal = male_face_only means the name was kept and only the people with male faces were removed.

| name | people | removed as male | removal |
|---|---:|---:|---|
| Ben | 386 | 386 | male_name |
| Lee | 342 | 234 | male_face_only |
| Luis | 212 | 212 | male_name |
| Alan | 204 | 204 | male_name |
| Evan | 151 | 151 | male_name |
| Ivan | 145 | 145 | male_name |
| Kim | 348 | 118 | male_face_only |
| Devin | 95 | 95 | male_name |
| Terry | 95 | 95 | male_name |
| Erik | 94 | 94 | male_name |
| Al | 89 | 89 | male_name |
| Jean | 125 | 88 | male_face_only |
| Pete | 82 | 82 | male_name |
| Jan | 96 | 79 | male_face_only |
| Kurt | 63 | 63 | male_name |
| Mohamed | 62 | 62 | male_name |
| Eli | 61 | 61 | male_name |
| Andrea | 247 | 51 | male_face_only |
| Rene | 51 | 51 | male_name |
| Denis | 45 | 45 | male_name |
| Levi | 45 | 45 | male_name |
| Nigel | 44 | 44 | male_name |
| Jalen | 43 | 43 | male_name |
| Mary | 223 | 42 | male_face_only |
| Ari | 40 | 40 | male_name |

## Reproduce

~~~bash
cd /workspace/cp_work/clean
../venv/bin/python scripts/hash_images.py        # md5/pHash/dHash
venv_det/bin/python scripts/detect_gender.py     # gender logits + multi-face boxes (insightface, CPU)
../venv/bin/python scripts/name_sources.py       # SSA + Turkish name-gender sources per name
../venv/bin/python scripts/clean_dataset.py      # writes clean_people.csv, clean_images.csv, removed_names.csv
../venv/bin/python scripts/write_report.py       # writes CLEANING.md
~~~
