# FamousBirthdays Binary Gender Classifier — Status

Updated: 2027-01-01T18:34:00+03:00 (Europe/Istanbul, UTC+3)

## Live Crawl & Face Detection Pipeline
- **World names checked:** 5,800 / 340,711 (rolling yield: 486.6 new profiles / 100 names)
- **Unique profiles discovered:** 96,180
- **Profiles scraped:** 24,998 ok, 2 errors (71,180 remaining of currently discovered)
- **Photos downloaded:** 28,131 ok across 18,283 unique people (28,132 manifest rows)
- **Face crops on disk (InsightFace):** 27,348
- **Block/403/429 events logged:** 0
- **Latest rates:** profiles 2.34/s; photos 2.40/s; combined about 1.12 scraped people/s (4,017/hour).
- **Rough ETA (interleaved profiles and photos for remaining 71,180 discovered profiles):** ~17.7h (2027-01-02 12:17 Istanbul, UTC+3), excluding future discovery.

## Active Pipeline PIDs
- supervisor=599563, discover=idle, profiles=idle, photos=697153, insightface=695757, lc_driver=608885, lc_supervisor=608883, status_loop=599568, face_loop=599569
- Logs: /workspace/gender_fb/crawl/supervisor.log, /workspace/gender_fb/clean/insightface_watch.log

## Crawl Priorities
- **Priority:** profiles → photos → face detection. Discovery is paused whenever there are 2,000 or more unscraped profiles or pending photos.
- **Interleaving:** scrape 300 profiles, then download up to 2 photos per labeled person. Existing photo backlog is cleared before the next profile chunk.
- **Discovery:** only below that backlog threshold, in chunks of 100 names. One network crawler runs at a time; a shared limiter caps all HTTP attempts, including retries, at 2.4 requests/s. Existing 403/429 backoff remains enabled.
- **Face detection:** automatic background watcher checks at least every 60 seconds and is notified after each photo chunk.
- **Integrated data:** earlier cleaned female dataset artaquest/turkish-female-names-famousbirthdays is included from v4 onward, after slug/URL and ArcFace deduplication.

## Next Learning-Curve Batch
- **Latest merged pool:** 36,906 people; training pool 6,297 M / 28,063 F.
- **Balanced 50/50 data:** train 12,594 (6,297 M / 6,297 F), including 4,939 Turkish HF people; validation 950 (475 M / 475 F). Female subsample seed=42; selections logged in clean/balance_logs/.
- **Next threshold (v6):** 15,594 balanced training people = previous 12,594 + min(50%, 3,000), with a minimum increment of 500. Checked every 5 minutes using actual cleaned and balanced counts.
- **v6 ETA:** approximately 1.0h (2027-01-01 19:33 Istanbul, UTC+3), excluding training time.

## Learning-Curve & Plateau Status
- Last completed batch: v5 (n_train=12594, frozen_test=1596)
- Head daynum: active | best=9.52% [8.14, 11.03] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head gender: PLATEAU reached | best=99.12% [98.62, 99.56] (vit_giantopt_patch16_siglip_256.v2_webli)
- Head lifepath: active | best=12.85% [11.22, 14.54] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head occupation: active | best=54.10% [51.42, 56.78] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head season: active | best=26.19% [24.00, 28.32] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_jupiter: active | best=8.83% [7.52, 10.21] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_mars: active | best=9.15% [7.83, 10.53] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_mercury: active | best=9.52% [8.14, 10.96] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_moon: active | best=8.27% [6.96, 9.65] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_neptune: active | best=67.79% [65.48, 70.17] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_pluto: active | best=66.23% [64.03, 68.55] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_rahu: active | best=10.84% [9.27, 12.34] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_saturn: active | best=17.29% [15.48, 19.11] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_uranus: active | best=44.42% [41.98, 46.93] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sid_venus: active | best=7.46% [6.20, 8.71] (multihead_vit_base_patch16_siglip_224.v2_webli)
- Head sun_sid: active | best=8.52% [7.21, 9.90] (multihead_vit_base_patch16_siglip_224.v2_webli)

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
