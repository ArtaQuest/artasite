# FamousBirthdays Binary Gender Classifier — Status

Updated: 2027-01-01T20:23:05+03:00 (Europe/Istanbul, UTC+3)

## Live Crawl & Face Detection Pipeline
- **World names checked:** 5,800 / 340,711 (rolling yield: 486.6 new profiles / 100 names)
- **Unique profiles discovered:** 96,180
- **Profiles scraped:** 30,325 ok, 2 errors (65,853 remaining of currently discovered)
- **Photos downloaded:** 33,084 ok across 21,674 unique people (33,086 manifest rows)
- **Face crops on disk (InsightFace):** 32,176
- **Block/403/429 events logged:** 0
- **Latest rates:** profiles 2.38/s; photos 2.39/s; combined about 1.14 scraped people/s (4,106/hour).
- **Rough ETA (interleaved profiles and photos for remaining 65,853 discovered profiles):** ~16.0h (2027-01-02 12:25 Istanbul, UTC+3), excluding future discovery.

## Active Pipeline PIDs
- supervisor=748855, discover=idle, profiles=771179, photos=idle, insightface=770469, lc_driver=748877, lc_supervisor=748863, status_loop=748866, face_loop=748867
- Logs: /workspace/gender_fb/crawl/supervisor.log, /workspace/gender_fb/clean/insightface_watch.log

## Crawl Priorities
- **Priority:** profiles → photos → face detection. Discovery is paused whenever there are 2,000 or more unscraped profiles or pending photos.
- **Interleaving:** scrape 300 profiles, then download up to 2 photos per labeled person. Existing photo backlog is cleared before the next profile chunk.
- **Discovery:** only below that backlog threshold, in chunks of 100 names. One network crawler runs at a time; a shared limiter caps all HTTP attempts, including retries, at 2.4 requests/s. Existing 403/429 backoff remains enabled.
- **Face detection:** automatic background watcher checks at least every 60 seconds and is notified after each photo chunk.
- **Integrated data:** earlier cleaned female dataset artaquest/turkish-female-names-famousbirthdays is included from v4 onward, after slug/URL and ArcFace deduplication.

## Next Learning-Curve Batch
- **Latest merged pool:** 39,799 people; training pool 7,885 M / 29,362 F.
- **Balanced 50/50 data:** train 15,770 (7,885 M / 7,885 F), including 5,793 Turkish HF people; validation 956 (478 M / 478 F). Female subsample seed=42; selections logged in clean/balance_logs/.
- **Next threshold (v7):** 18,770 balanced training people = previous 15,770 + min(50%, 3,000), with a minimum increment of 500. Checked every 5 minutes using actual cleaned and balanced counts.
- **v7 ETA:** approximately 1.0h (2027-01-01 21:21 Istanbul, UTC+3), excluding training time.

## Learning-Curve & Plateau Status
- Last completed batch: v6 (n_train=15770, frozen_test=1596)
- Head daynum: active | best=10.34% [8.83, 11.78] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head gender: PLATEAU reached | best=98.50% [97.87, 99.06] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head lifepath: active | best=11.84% [10.28, 13.53] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head occupation: active | best=55.10% [52.34, 57.85] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head season: active | best=25.81% [23.68, 27.95] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_jupiter: active | best=9.59% [8.14, 11.15] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_mars: active | best=9.52% [8.08, 11.09] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_mercury: active | best=7.83% [6.52, 9.21] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_moon: active | best=8.52% [7.20, 9.96] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_neptune: active | best=68.73% [66.35, 71.11] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_pluto: active | best=67.06% [64.68, 69.38] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_rahu: active | best=10.84% [9.34, 12.34] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_saturn: active | best=16.98% [15.10, 18.92] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_uranus: active | best=46.74% [44.24, 49.31] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_venus: active | best=8.83% [7.46, 10.28] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sun_sid: active | best=7.71% [6.52, 9.09] (multihead_vit_base_patch16_siglip_224.v2_webli)

## Model Results
- PR: https://github.com/ArtaQuest/artasite/pull/659 (branch `gender-classifier`)
- **Frozen test set**: `clean/frozen_test_ids.csv` — **1,596 people** (798 M / 798 F, age-band balanced). All future batches (v4+) add new people to train/val only and deduplicate against this frozen test set.
- **v3 (9,100 people / 13,956 photos; train 6,706 / val 798 / frozen test 1,596)**:
  - Frozen SigLIP2 Base-224 + LogReg: **98.87%** [98.31, 99.37], ROC AUC **0.9972** [0.9944, 0.9991], 18 errors (99.25% M / 98.50% F)
  - Frozen SigLIP2 Large-256 + LogReg: **98.87%** [98.37, 99.37], ROC AUC **0.9970** [0.9936, 0.9992], 18 errors (99.00% M / 98.75% F; val AUC 0.99974)
  - InsightFace genderage (off the shelf): **94.24%** [93.05, 95.36], ROC AUC **0.9863** [0.9816, 0.9905], 92 errors (91.98% M / 96.49% F)
  - Frozen ArcFace + LogReg: **75.13%**, ROC AUC **0.8489**
  - Running on Kaggle (auto-folded via `finish_v3_extra.sh`): `arash0ash/fb-gender-v3-siglip2-so400m-giant` (SO400M-224/384, GiantOpt-256) and `artafather/fb-gender-v3-dinov2-eva02-convnextv2` (DINOv2-L, EVA02-L-CLIP, ConvNeXt-V2-L).
- v2 best (3,118 people, test n=878): frozen SigLIP2 LogReg 99.54% [99.09, 99.89], AUC 0.9978 [0.9935, 1.0000].
