# FamousBirthdays Binary Gender Classifier — Status

Updated: 2027-01-01T13:28:34+03:00 (Europe/Istanbul, UTC+3)

## Live Crawl & Face Detection Pipeline
- **World names checked:** 3,900 / 340,711 (rolling yield: 889.2 new profiles / 100 names)
- **Unique profiles discovered:** 84,909
- **Profiles scraped:** 16,000 ok, 0 errors (68,909 remaining of currently discovered)
- **Photos downloaded:** 19,084 ok across 12,270 unique people (19,086 manifest rows)
- **Face crops on disk (InsightFace):** 18,524
- **Block/403/429 events logged:** 0
- **Rough ETA (for currently discovered 84,909 profiles at ~2.4 req/s):** ~8.0h profiles + ~10.1h photos (excluding remaining name discovery)

## Active Pipeline PIDs
- supervisor=558164, discover=558177, profiles=idle, photos=idle, insightface=579158, lc_driver=568449
- Logs: /workspace/gender_fb/crawl/supervisor.log, /workspace/gender_fb/clean/insightface_watch.log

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
