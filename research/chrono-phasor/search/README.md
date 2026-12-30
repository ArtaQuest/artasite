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

## CP-3b: Real-dataset validation results on CP-6 variable-peak targets (train & val ONLY; test frozen)

Re-ran the parameter search using `chrono_phasor_ennead.compute_cp6_targets`
(`--target-mode cp6`), searching both CP-0 astrological parameters and CP-6
peak parameters (`beta`, `radial_span_frac`, `smoothstep_order`). Every
candidate is gated by `is_cp6_admissible`, which requires all CP-0 guardrails
(`RMS >= 0.80`, Chaldean sector pull, Venus inward pull, JPL DE441) **and** a
proven `[06:00, 18:00]` LST window with 100% birth-time fidelity.

Evaluated on 100,161 train images (27,279 persons) and 7,169 uniform-class val
images (2,385 persons, 265/class × 9) across 32 candidates (22 admissible,
10 rejected before scoring), 5-fold person-grouped CV, and 200 person-level
permutations (`seed=42`):

| Backbone | Best Ridge α | Val R² (2D) | Person Val R² | Norm. Euclid | Class Acc | Bal. Acc | Mean Baseline R² | Perm Null Mean R² | Perm p-value | MLP Val R² |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `siglip2-so400m` | 1e3 | +0.001563 | +0.001278 | 0.950617 | 11.30% | 11.11% | -0.000165 | -0.000339 | 0.0050 | -0.009345 |
| `dinov2-large-reg` | 1e3 | +0.000459 | +0.000065 | 0.950525 | 11.30% | 11.11% | -0.000163 | -0.000443 | 0.0398 | -0.007761 |
| `eva02-large` | 1e3 | +0.001141 | +0.000105 | 0.950777 | 11.30% | 11.11% | -0.000165 | -0.000446 | 0.0149 | -0.006957 |
| `convnextv2-large` | 1e3 | +0.000688 | -0.000568 | 0.951118 | 11.30% | 11.11% | -0.000165 | -0.000466 | 0.0498 | -0.008478 |
| `concat-all-pca1024` | 1e3 | +0.000995 | +0.000510 | 0.950620 | 11.30% | 11.11% | -0.000165 | -0.000995 | 0.0299 | -0.007702 |

**Finding & interpretation:**
- Best backbone: **`siglip2-so400m`** (val $R^2 = +0.001563$, person-level val $R^2 = +0.001278$, permutation $p = 0.0050$ across 200 person-level permutations; trial #26: $\beta = 0.683$, $\alpha_r = 0.470$, $p = 6$, $h^* = 8.57\text{ h}$, $\text{RMS} = 0.8185$).
- All five frozen feature sets show a tiny but statistically detectable positive 2D $R^2$ ($+0.0005$ to $+0.0016$, $p \in [0.005, 0.050]$), while derived 9-way balanced class accuracy stays at exact chance (**11.11%** = 1/9).
- **Important scientific note (age / birth-year confound):** Trial #26 upweights slow-moving social/outer planets (Jupiter/Saturn $\times 1.68$, Uranus/Neptune/Pluto $\times 1.40$) and downweights fast inner planets (Mercury/Venus/Mars $\times 0.62$). Slow outer-planet positions vary smoothly over decades and therefore correlate with birth year (age), which face photos predict. The tiny positive $R^2$ is consistent with visual age signal leaking into the slow astrological peak offset rather than day-of-month numerology (whose 9-way accuracy remains 11.11%).
- Full structured results are saved in `results_summary_cp6.json`.
