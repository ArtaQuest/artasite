# FamousBirthdays Binary Gender Classifier — Results

Person-level predictions on the held-out test split (a person's photo logits/probabilities are averaged before scoring).
95% CIs are percentile bootstraps over test people (2,000 resamples, seed 42; `scripts/eval_report.py`, outputs in `results/eval_v*.json`).
Positive class = male, threshold 0.5.

Ensembles are convex combinations of model logits. The weights are chosen on the validation split only, by validation
log-loss (pair weights on a 0.01 grid; the 3-way blend on a 0.05 grid). The Kaggle runs did not save validation
probabilities for the frozen probes, so `scripts/frozen_val_kaggle.py` recomputed the frozen SigLIP2 + logistic regression
probe (Kaggle kernels `artafather/fb-gender-frozen-val-v1/v2`). The recomputed test probabilities match the original runs
(max abs diff 0.0003 on v1, 0.0 on v2).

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
