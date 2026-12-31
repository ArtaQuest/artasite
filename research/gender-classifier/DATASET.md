# FamousBirthdays Binary Gender Dataset

Binary gender labels (male / female) for famousbirthdays.com profiles, predicted from face crops alone.
Built 2026-12-31 / 2027-01-01. Images and face crops are **not** committed here; only code, docs and manifests.

## Sources
- **World name list** (`scripts/build_world_names.py`): 340,711 unique ASCII given names from five public name/gender sources
  (201,409 female-prior, 110,084 male-prior, 29,218 unisex). Used only to pick seed names and as a label cross-check.
- **Discovery**: the 2,500 most common male and female names were looked up on famousbirthdays.com name pages
  (2,275 had pages), giving about 69,500 unique profile slugs covering both genders.
- **Profiles**: the first 16,000 discovered profiles were fetched (polite crawl, about 1.5–2.5 requests/s).
- **Photos**: up to 2 photos per labeled person.

## Labeling
The label comes from the profile's **own pronouns** in its bio text:
- at least 2 pronoun mentions, and at least 85% of them he/him/his → **M**; at least 85% she/her/hers → **F**;
- mixed pronouns are dropped.
Cross-checks (a profile is dropped if it fails):
- the given name's gender prior from the world name list must agree with the pronoun label, or the name must be unisex
  (177 pronoun-vs-name conflicts quarantined in `manifests/quarantine_name_pronoun_disagreements.csv`);
- a gendered profession that contradicts the pronouns (e.g. "actress" with he/him) is dropped;
- bands, duos, groups and families are dropped;
- historical figures / implausible ages (born before 1916, age > 110 or < 3) are dropped.

Of 16,000 profiles, 14,706 kept a clean pronoun label (7,310 M, 7,396 F). Drops: 626 historical/bad age,
333 groups/bands, 177 name-pronoun conflicts, 136 mixed pronouns, 20 too few pronouns, 2 profession conflicts.

## Photo and face cleaning (InsightFace buffalo_l)
- exactly one detected face; detection score ≥ 0.60; face min side ≥ 48 px and ≥ 2% of image area;
- near-duplicate photos removed by 64-bit dHash (Hamming ≤ 4);
- secondary photos of a person must match the primary photo's ArcFace embedding (cosine ≥ 0.35);
- cross-person duplicates (same face under two profiles, ArcFace cosine ≥ 0.60) collapsed to one profile;
- crops are tight face crops with border-replicate padding.

**InsightFace gender is used only as an audit, never as a filter or label.**

## Split
Person-level (no person, and no duplicate identity, in two splits). Test and validation are 50/50 male/female and
balanced by age band (<20, 20–29, 30–44, 45+), seed 42. Per (gender, age band): test gets min(250, 30% of the smaller
gender count), validation min(125, 15%).

## Versions
| | v1 | v2 |
|---|---|---|
| People | 1,999 (1,023 M / 976 F) | 3,118 (1,585 M / 1,533 F) |
| Photos | 2,463 | 4,962 |
| Train (M/F) | 1,179 (613 / 566) | 1,802 (927 / 875) |
| Val (M/F) | 272 (136 / 136) | 438 (219 / 219) |
| Test (M/F) | 548 (274 / 274) | 878 (439 / 439) |
| Test photos | 688 | 1,417 |
| InsightFace audit disagreement | 102 / 1,999 = 5.10% | 149 / 3,118 = 4.78% |

v2 is a rebuild after more photos were downloaded and face-detected, so its person-level split was redrawn:
only 141 of the 548 v1 test people are in the v2 test set. Compare models within a version, not across versions.

v2 test by age band (per gender): <20: 20, 20–29: 131, 30–44: 144, 45+: 144.
v2 regions: North America 2,018; Europe 690; Latin America 139; MENA/Turkey 102; Asia 70; Oceania 61; Africa 30; Other 8.

Photo download and face detection were still running when v2 was built, so a larger v3 is possible later.

## Files
- `scripts/`: crawl, cleaning, baselines, Kaggle training and evaluation code.
- `manifests/v1/`, `manifests/v2/`: `clean_people.csv` (one row per person: label, split, age band, region, InsightFace audit
  columns) and `clean_photos.csv` (one row per kept crop), plus `cleaning_stats.json`.
