# FamousBirthdays Binary Gender Classifier — Results

Person-level predictions on the held-out test split (a person's photos are averaged before scoring).
95% CIs are percentile bootstrap over test people (2,000 resamples, seed 42; `scripts/eval_report.py`).
Positive class = male, threshold 0.5.

## v1 — 1,999 people, test n = 548 (274 M / 274 F)

| Model | Accuracy [95% CI] | ROC AUC [95% CI] | Errors |
|---|---|---|---|
| SigLIP2 frozen + logistic regression | 99.27% [98.36, 99.82] | 0.9995 [0.9986, 1.0000] | 4 |
| ConvNeXt-V2 fine-tuned | 98.54% [97.45, 99.45] | 0.9973 [0.9938, 0.9997] | 8 |
| ConvNeXt-V2 frozen + logistic regression | 98.18% [96.90, 99.27] | 0.9991 [0.9979, 0.9998] | 10 |
| Ensemble: fine-tuned SigLIP2 + fine-tuned ConvNeXt-V2 (val-tuned logit average, w = 0.5/0.5) | 98.18% [96.90, 99.27] | 0.9976 [0.9937, 0.9998] | 10 |
| SigLIP2 fine-tuned | 97.99% [96.72, 99.09] | 0.9960 [0.9902, 0.9993] | 11 |
| InsightFace genderage (off the shelf) | 96.90% [95.44, 98.18] | 0.9902 [0.9809, 0.9976] | 17 |
| ArcFace frozen + logistic regression | 74.27% | 0.8217 | 141 |

## v2 — 3,118 people, test n = 878 (439 M / 439 F)

| Model | Accuracy [95% CI] | ROC AUC [95% CI] | Errors |
|---|---|---|---|
| SigLIP2 frozen + logistic regression | 99.54% [99.09, 99.89] | 0.9978 [0.9935, 1.0000] | 4 |
| SigLIP2 fine-tuned | 98.41% [97.49, 99.20] | 0.9974 [0.9938, 0.9996] | 14 |
| InsightFace genderage (off the shelf) | 95.67% [94.31, 96.93] | 0.9907 [0.9855, 0.9951] | 38 |
| ConvNeXt-V2 | pending (kernel still running) | | |

## Notes
- Frozen SigLIP2 features with a linear probe beat full fine-tuning of the same backbone on both versions.
- InsightFace's mistakes are mostly men predicted female.
- v1 and v2 test sets differ (the split was redrawn), so compare models within one version.
