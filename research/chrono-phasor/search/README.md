# CP-3: Parameter search on frozen embeddings

Searches the Chrono Phasor Ennead's tunable parameters for the highest 2D
regression R^2 on frozen photo embeddings from CP-2 (siglip2-so400m,
dinov2-large-reg, eva02-large, convnextv2-large, plus concatenated
embeddings), strictly subject to the CP-0 (alignment/) astro-numerology
guardrails.

## Rules enforced
- 2D Regression: predicts continuous (x, y) = Z_tot; primary metric is 2D R^2, with normalized Euclidean error and derived 9-way class accuracy / balanced accuracy as secondary metrics.
- Hard CP-0 guardrails: every candidate calls alignment.check_alignment(cand) before any probe is fitted; inadmissible candidates are rejected and never scored.
- No test leakage: load_train_val_metadata and run_parameter_search strictly exclude the test split and raise if any test person is passed.
- Person-grouped CV & permutation test: Ridge alpha is selected by 5-fold person-grouped CV; significance is tested via person-level target permutation tests alongside the predict-the-mean baseline (R^2 = 0).

## Real-dataset validation results (train & val ONLY; test frozen)

Evaluated on 100,161 train images (27,279 persons) and 7,169 uniform-class val
images (2,385 persons, 265/class × 9) across 32 candidates (20 CP-0 admissible,
12 rejected before scoring), 5-fold person-grouped CV, and 200 person-level
permutations (`seed=42`, class-balanced train intercept):

| Backbone | Best Ridge α | Val R² (2D) | Person Val R² | Norm. Euclid | Class Acc | Bal. Acc | Mean Baseline R² | Perm Null Mean R² | Perm p-value | MLP Val R² |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `siglip2-so400m` | 1e5 | -0.000121 | -0.000013 | 0.942152 | 11.30% | 11.11% | -0.000126 | -0.000125 | 0.4279 | -0.010233 |
| `dinov2-large-reg` | 1e5 | -0.000159 | -0.000048 | 0.942171 | 11.30% | 11.11% | -0.000126 | -0.000127 | 0.9751 | -0.008923 |
| `eva02-large` | 1e5 | -0.000130 | -0.000020 | 0.942157 | 11.30% | 11.11% | -0.000126 | -0.000125 | 0.6219 | -0.009204 |
| `convnextv2-large` | 1e5 | -0.000141 | -0.000033 | 0.942161 | 11.30% | 11.11% | -0.000126 | -0.000126 | 0.7960 | -0.008973 |
| `concat-all-pca1024` | 1e5 | -0.000174 | -0.000107 | 0.942186 | 11.30% | 11.11% | -0.000126 | -0.000128 | 0.8308 | -0.009371 |

**Finding:** Across all four frozen SOTA vision backbones and their PCA-1024
concatenation, neither Ridge nor MLP 2D regression beats the predict-the-mean
baseline ($R^2 \approx 0$) or the person-level permutation null ($p \in [0.43, 0.98]$),
and derived 9-way balanced accuracy sits at exact chance (**11.11%** = 1/9).
Full structured results are saved in `results_summary.json`.
