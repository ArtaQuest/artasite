# FamousBirthdays Binary Gender Dataset

Binary gender labels (male / female) for famousbirthdays.com profiles, predicted from face crops alone.
Built 2026-12-31 / 2027-01-01. Images and face crops are **not** committed here; only code, docs and manifests.

## Sources
- **World name list** (`scripts/build_world_names.py`): 340,711 unique ASCII given names from five public name/gender sources
  (201,409 female-prior, 110,084 male-prior, 29,218 unisex). Used only to pick seed names and as a label cross-check.
- **Discovery**: ordered by priority (common names first, interleaved M/F/U). v1–v3 cover the first 2,500 name pages (69,547 discovered profiles, 16,000 scraped). A detached resumable pipeline supervisor (`scripts/pipeline_supervisor.sh`) is continuing discovery across the remaining world names until rolling yield drops below 5 new profiles / 100 names, then scraping all discovered profiles and photos at ~2.4 req/s.
- **Photos**: up to 2 photos per labeled person during the main pass (prioritizing breadth of unique people), with a 3rd photo pass afterward where available.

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
- cross-person duplicates (same face under two profiles, ArcFace cosine ≥ 0.60) collapsed to one profile (prioritizing frozen test IDs so no duplicate of a test person enters train/val);
- crops are tight face crops with border-replicate padding.

**InsightFace gender is used only as an audit, never as a filter or label.**

## Split & Frozen Test Set
Person-level (no person, and no duplicate identity, in two splits). Test and validation are 50/50 male/female and
balanced by age band (<20, 20–29, 30–44, 45+), seed 42.

Starting at **v3**, the test set of **1,596 people** (798 M / 798 F; per gender: <20: 48, 20–29: 250, 30–44: 250, 45+: 250) is **frozen** in `manifests/v3/frozen_test_ids.csv` (and `/workspace/gender_fb/clean/frozen_test_ids.csv`). All future batches (v4+) add new people to train and validation only, and cross-person ArcFace deduplication runs against the frozen test set too, enabling clean learning-curve tracking.

## Versions
| | v1 | v2 | v3 (frozen test) |
|---|---|---|---|
| People | 1,999 (1,023 M / 976 F) | 3,118 (1,585 M / 1,533 F) | **9,100 (4,638 M / 4,462 F)** |
| Photos | 2,463 | 4,962 | **13,956** |
| Train (M/F) | 1,179 (613 / 566) | 1,802 (927 / 875) | **6,706 (3,441 / 3,265)** |
| Val (M/F) | 272 (136 / 136) | 438 (219 / 219) | **798 (399 / 399)** |
| Test (M/F) | 548 (274 / 274) | 878 (439 / 439) | **1,596 (798 / 798)** |
| InsightFace audit disagreement | 102 / 1,999 = 5.10% | 149 / 3,118 = 4.78% | **444 / 9,100 = 4.88%** |

v3 regions: North America 5,664; Europe 2,160; Latin America 470; MENA/Turkey 291; Asia 227; Oceania 188; Africa 73; Other 27.

## Files
- `scripts/`: crawl, cleaning, baselines, Kaggle training, evaluation, pipeline supervisor, and automated learning-curve driver.
- `manifests/v1/`, `manifests/v2/`, `manifests/v3/`: `clean_people.csv`, `clean_photos.csv`, `cleaning_stats.json`, and `v3/frozen_test_ids.csv`.
