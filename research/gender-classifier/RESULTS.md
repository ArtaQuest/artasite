# FamousBirthdays Binary Gender Classifier — Results

Person-level predictions on the held-out test split (a person's photo logits/probabilities are averaged before scoring).
95% CIs are percentile bootstraps over test people (2,000 resamples, seed 42; `scripts/eval_report.py`, outputs in `results/eval_v*.json`).
Positive class = male, threshold 0.5.

Ensembles are convex combinations of model logits. The weights are chosen on the validation split only, by validation
log-loss (pair weights on a 0.01 grid; the 3-way blend on a 0.05 grid). The Kaggle runs did not save validation
probabilities for the frozen probes, so `scripts/frozen_val_kaggle.py` recomputed the frozen SigLIP2 + logistic regression
probe (Kaggle kernels `artafather/fb-gender-frozen-val-v1/v2`). The recomputed test probabilities match the original runs
(max abs diff 0.0003 on v1, 0.0 on v2).

## v3 (frozen test set): 9,100 people (4,638 M / 4,462 F), 13,956 photos; test n = 1,596 (798 M / 798 F)

The v3 test set (1,596 people, age-band balanced) is **frozen** (`manifests/v3/frozen_test_ids.csv`). All future batches (v4+) add new people only to train and validation and are tracked in `results/learning_curve.csv` and `results/learning_curve.svg` by the automated learning-curve driver until test accuracy plateaus (< 0.2 pp gain or inside previous 95% CI on two consecutive batches).

| Model | Accuracy [95% CI] | ROC AUC [95% CI] | Errors | Male / female acc |
|---|---|---|---|---|
| **SigLIP2 Large-256 frozen + logistic regression** (`vit_large_patch16_siglip_256.v2_webli`) | **98.87% [98.37, 99.37]** | **0.9970 [0.9936, 0.9992]** | 18 | 99.00 / 98.75 |
| **SigLIP2 Base-224 frozen + logistic regression** (`vit_base_patch16_siglip_224.v2_webli`) | **98.87% [98.31, 99.37]** | **0.9972 [0.9944, 0.9991]** | 18 | 99.25 / 98.50 |
| InsightFace genderage (off the shelf) | 94.24% [93.05, 95.36] | 0.9863 [0.9816, 0.9905] | 92 | 91.98 / 96.49 |
| ArcFace frozen + logistic regression | 75.13% | 0.8489 | 397 | 75.31 / 74.94 |

Age-band test accuracy for frozen SigLIP2 Base-224 on v3: `<20`: 97.92% (n=96), `20-29`: 98.60% (n=500), `30-44`: 99.20% (n=500), `45+`: 99.00% (n=500) — compared to InsightFace `<20`: 77.08%, `20-29`: 93.00%, `30-44`: 96.00%, `45+`: 97.00%.

Additional v3 frozen probes (`vit_so400m_patch14_siglip_224/384`, `vit_giantopt_patch16_siglip_256`, `vit_large_patch14_reg4_dinov2`, `eva02_large_patch14_clip_336`, `convnextv2_large`) are running on Kaggle (`arash0ash/fb-gender-v3-siglip2-so400m-giant` and `artafather/fb-gender-v3-dinov2-eva02-convnextv2`) and will be folded into `results/eval_v3.json` and `results/learning_curve.csv` automatically on completion.

## v2: 3,118 people (1,585 M / 1,533 F), 4,962 photos; test n = 878 (439 M / 439 F)

| Model | Accuracy [95% CI] | ROC AUC [95% CI] | Errors | Male / female acc |
|---|---|---|---|---|
| **SigLIP2 frozen + logistic regression** | **99.54% [99.09, 99.89]** | **0.9978 [0.9935, 1.0000]** | 4 | 99.77 / 99.32 |
| Ensemble: frozen SigLIP2 + fine-tuned SigLIP2 (w = 0.90 / 0.10) | 99.54% [99.09, 99.89] | 0.9980 [0.9939, 1.0000] | 4 | 99.77 / 99.32 |
| Ensemble: frozen SigLIP2 + fine-tuned ConvNeXt-V2 (w = 0.74 / 0.26) | 99.43% [98.86, 99.89] | 0.9977 [0.9932, 1.0000] | 5 | 99.54 / 99.32 |
| Ensemble: frozen SigLIP2 + fine-tuned SigLIP2 + fine-tuned ConvNeXt-V2 (w = 0.75 / 0.00 / 0.25) | 99.43% [98.86, 99.89] | 0.9977 [0.9933, 1.0000] | 5 | 99.54 / 99.32 |
| ConvNeXt-V2 frozen + logistic regression | 98.86% [98.17, 99.54] | 0.9974 [0.9942, 0.9997] | 10 | 98.86 / 98.86 |
| Ensemble: fine-tuned SigLIP2 + fine-tuned ConvNeXt-V2 (w = 0.37 / 0.63) | 98.86% [98.06, 99.54] | 0.9963 [0.9920, 0.9994] | 10 | 99.09 / 98.63 |
| ConvNeXt-V2 fine-tuned | 98.75% [97.95, 99.43] | 0.9922 [0.9841, 0.9982] | 11 | 99.09 / 98.41 |
| SigLIP2 fine-tuned | 98.41% [97.49, 99.20] | 0.9974 [0.9938, 0.9996] | 14 | 98.41 / 98.41 |
| InsightFace genderage (off the shelf) | 95.67% [94.31, 96.92] | 0.9907 [0.9855, 0.9951] | 38 | 93.85 / 97.49 |
| ArcFace frozen + logistic regression | 74.15% [71.30, 76.99] | 0.8394 [0.8138, 0.8648] | 227 | 78.36 / 69.93 |

The 4 errors of the best v2 model: john-oswald (profile of Jani Lane, labeled M), kaylee-halko (F), kerstin-ott (F),
noreen-young (F). Their pronoun labels look consistent, so these are model errors, not obvious label noise.

## v1: 1,999 people (1,023 M / 976 F), 2,463 photos; test n = 548 (274 M / 274 F)

| Model | Accuracy [95% CI] | ROC AUC [95% CI] | Errors | Male / female acc |
|---|---|---|---|---|
| Ensemble: frozen SigLIP2 + fine-tuned ConvNeXt-V2 (w = 0.75 / 0.25) | 99.63% [99.09, 100.00] | 0.9994 [0.9981, 1.0000] | 2 | 99.27 / 100.00 |
| SigLIP2 frozen + logistic regression | 99.27% [98.36, 99.82] | 0.9995 [0.9986, 1.0000] | 4 | 98.91 / 99.63 |
| Ensemble: frozen SigLIP2 + fine-tuned SigLIP2 + fine-tuned ConvNeXt-V2 (w = 0.65 / 0.25 / 0.10) | 99.27% [98.54, 99.82] | 0.9992 [0.9977, 1.0000] | 4 | 98.54 / 100.00 |
| Ensemble: frozen SigLIP2 + fine-tuned SigLIP2 (w = 0.70 / 0.30) | 99.09% [98.17, 99.82] | 0.9992 [0.9977, 1.0000] | 5 | 98.17 / 100.00 |
| ConvNeXt-V2 fine-tuned | 98.54% [97.45, 99.45] | 0.9973 [0.9938, 0.9997] | 8 | 98.54 / 98.54 |
| ConvNeXt-V2 frozen + logistic regression | 98.17% [96.90, 99.27] | 0.9990 [0.9979, 0.9998] | 10 | 96.35 / 100.00 |
| Ensemble: fine-tuned SigLIP2 + fine-tuned ConvNeXt-V2 (w = 0.50 / 0.50) | 98.17% [96.90, 99.27] | 0.9976 [0.9937, 0.9998] | 10 | 97.81 / 98.54 |
| SigLIP2 fine-tuned | 97.99% [96.71, 99.09] | 0.9960 [0.9902, 0.9992] | 11 | 96.71 / 99.27 |
| InsightFace genderage (off the shelf) | 96.90% [95.44, 98.17] | 0.9902 [0.9809, 0.9976] | 17 | 94.16 / 99.63 |
| ArcFace frozen + logistic regression | 74.27% | 0.8217 | 141 | 79.93 / 68.61 |

## Takeaways
- Frozen SigLIP2 features with a linear probe are the strongest single model on both versions, and they beat full
  fine-tuning of the same backbone.
- On v2 (the larger, primary test set) no validation-tuned ensemble beats frozen SigLIP2 on accuracy. The best ensemble
  ties it at 99.54% (4 errors). On v1 the frozen SigLIP2 + fine-tuned ConvNeXt-V2 ensemble reaches 99.63% (2 errors),
  but that is a 2-person difference on 548 people, well inside the CIs.
- InsightFace's mistakes are mostly men predicted female.
- v1 and v2 test sets differ because the split was redrawn when v2 was rebuilt, so compare models within one version.

<!-- learning-curve-start -->
## Learning curve and Turkish female data

v1–v3 did not include the earlier cleaned HF dataset artaquest/turkish-female-names-famousbirthdays. Rows marked yes below include that data after deduplication. From v4, n_train_people is the fixed, seeded, exactly 50/50 training set. All test scores use the frozen 1,596-person test set.

| Batch | Head | Model | n_train_people (M/F) | Turkish HF in train | Turkish HF data | Test accuracy | Balanced accuracy |
|---|---|---|---|---:|---|---:|---:|
| v3 | gender | vit_base_patch16_siglip_224.v2_webli | 6706 (3441/3265) | 0 | no | 98.87% | — |
| v3 | gender | vit_large_patch16_siglip_256.v2_webli | 6706 (3441/3265) | 0 | no | 98.87% | — |
| v3 | gender | insightface_genderage | 6706 (3441/3265) | 0 | no | 94.24% | — |
| v3 | gender | vit_giantopt_patch16_siglip_256.v2_webli | 6706 (3441/3265) | 0 | no | 99.19% | — |
| v3 | gender | vit_so400m_patch14_siglip_224.v2_webli | 6706 (3441/3265) | 0 | no | 98.87% | — |
| v3 | gender | vit_large_patch14_reg4_dinov2.lvd142m | 6706 (3441/3265) | 0 | no | 98.12% | — |
| v3 | gender | convnextv2_large.fcmae_ft_in22k_in1k | 6706 (3441/3265) | 0 | no | 97.87% | — |
| v4 | gender | vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 98.81% | 98.81% |
| v4 | gender | vit_large_patch16_siglip_256.v2_webli | 9256 (4628/4628) | 3845 | yes | 98.75% | 98.75% |
| v4 | gender | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 98.25% | 98.25% |
| v4 | season | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 26.19% | 26.24% |
| v4 | daynum | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 9.52% | 9.43% |
| v4 | sun_sid | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 8.52% | 8.65% |
| v4 | lifepath | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 12.85% | 12.77% |
| v4 | occupation | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 54.10% | 56.57% |
| v4 | sid_moon | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 8.27% | 8.40% |
| v4 | sid_mercury | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 9.52% | 9.54% |
| v4 | sid_venus | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 7.46% | 7.46% |
| v4 | sid_mars | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 9.15% | 9.24% |
| v4 | sid_jupiter | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 8.83% | 8.94% |
| v4 | sid_saturn | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 17.29% | 16.88% |
| v4 | sid_uranus | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 44.42% | 38.51% |
| v4 | sid_neptune | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 67.79% | 62.69% |
| v4 | sid_pluto | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 66.23% | 56.44% |
| v4 | sid_rahu | multihead_vit_base_patch16_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 10.84% | 10.88% |
| v4 | gender | vit_giantopt_patch16_siglip_256.v2_webli | 9256 (4628/4628) | 3845 | yes | 99.12% | 99.12% |
| v4 | gender | vit_so400m_patch14_siglip_224.v2_webli | 9256 (4628/4628) | 3845 | yes | 99.06% | 99.06% |
| v5 | gender | vit_giantopt_patch16_siglip_256.v2_webli | 12594 (6297/6297) | 4939 | yes | 99.12% | 99.12% |
| v5 | gender | vit_so400m_patch14_siglip_224.v2_webli | 12594 (6297/6297) | 4939 | yes | 99.06% | 99.06% |
| v5 | gender | vit_base_patch16_siglip_224.v2_webli | 12594 (6297/6297) | 4939 | yes | 98.81% | 98.81% |
| v5 | gender | vit_large_patch16_siglip_256.v2_webli | 12594 (6297/6297) | 4939 | yes | 98.94% | 98.94% |
| v6 | gender | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 98.50% | 98.50% |
| v6 | season | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 25.81% | 25.80% |
| v6 | daynum | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 10.34% | 10.26% |
| v6 | sun_sid | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 7.71% | 7.76% |
| v6 | lifepath | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 11.84% | 11.92% |
| v6 | occupation | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 55.10% | 55.67% |
| v6 | sid_moon | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 8.52% | 8.62% |
| v6 | sid_mercury | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 7.83% | 8.00% |
| v6 | sid_venus | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 8.83% | 8.80% |
| v6 | sid_mars | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 9.52% | 9.70% |
| v6 | sid_jupiter | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 9.59% | 9.80% |
| v6 | sid_saturn | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 16.98% | 16.63% |
| v6 | sid_uranus | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 46.74% | 41.60% |
| v6 | sid_neptune | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 68.73% | 63.67% |
| v6 | sid_pluto | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 67.06% | 66.53% |
| v6 | sid_rahu | multihead_vit_base_patch16_siglip_224.v2_webli | 15770 (7885/7885) | 5793 | yes | 10.84% | 10.95% |

Latest recorded batch v6: 21,723 Turkish HF people are available in the deduplicated training pool. The joint multi-head model rotates through this pool across gender-balanced epochs.
<!-- learning-curve-end -->
