# FamousBirthdays Binary Gender Classifier — Status

Updated: $(date -Is)

## Stage Completed
- World name list: 340,711 names (110,084 M, 201,409 F, 29,218 unisex)
- Profiles crawled: 16,000 (14,706 kept after pronoun/name-prior/group/age filtering; 177 pronoun-vs-name-prior conflicts dropped)
- Photo downloader (`crawl_fb.py photos`) still running in background (PID 452873)
- Fixed `run_insightface.py` tight-crop face detection with border-replicate padding (~96% crop yield)
- Built v1 clean dataset: 1,999 people (1,023 M, 976 F), 2,463 photos; Train 1,179 / Val 272 / Test 548 (50/50 gender & age-band balanced)
- Local v1 baselines on Test (n=548): InsightFace genderage 96.90% acc / 0.9902 AUC; Frozen ArcFace LogReg 74.27% acc / 0.8217 AUC
- Launched Kaggle GPU v1 runs:
  - `arash0ash/fb-gender-convnext-v2-v1` (ConvNeXt-V2 Base + frozen LogReg)
  - `ashranet/fb-gender-siglip2-v1` (SigLIP2 ViT-B/16 + frozen LogReg)
- Background InsightFace detection (PID 488136) processing remaining chunks toward v2 (~5,500+ photos)
