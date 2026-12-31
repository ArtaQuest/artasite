# Chrono Phasor: predicting the map from a first name

**Final analysis on the cleaned shared dataset.** First names show no useful ability to predict the numerology class or the 2D Chrono Phasor position. The selected convex gravity model is **p = 3, λ = 0**, chosen on validation. On the 1,809 test people it gets balanced accuracy 10.79% (chance 11.11%) and raw 2D R² -0.00033.

This replaces the preliminary analysis, which used the uncleaned data and filtered names.

## Data

- Only people with keep_final = true in the shared cleaned dataset: **25,175 people**, 21,528 train, 1,838 validation and 1,809 test. Original splits are preserved.
- No further name filtering. Names from every language are included; the shared cleanup had already removed males and other unusable records.
- 1,264 unique first names (1,222 in train); 600 have at least 5 training people.
- The top 500 names are ranked by training frequency; the least frequent has 6 training people. They cover 19,729 train, 1,657 validation and 1,616 test people.
- Class = 1 + ((day − 1) mod 9). Class 6 is the central disc; the other eight classes are 45° wedges. All generated training and validation targets, and all selected test targets, agree with this class.
- Person-level evaluation includes every person in each held-out split, including names outside the top 500.

| Split | Actual counts, classes 1–9 |
|---|---|
| train | 3105/2785/2815/2397/2161/2043/2018/2080/2124 |
| val | 210/213/195/196/198/207/209/198/212 |
| test | 183/198/199/206/201/202/204/209/207 |

## Model and selection

- Gravity contribution: w_b = M_b / r_b(t)^p, with nonnegative learned masses and geocentric distance at birth. Normalization prevents the all-zero solution, and linear constraints keep each point in its numerology region.
- For fixed daily peaks, each step minimizes the class-balanced cross-fitted error of the part of the target that name features cannot predict, plus a penalty pulling masses toward the real-mass initialization. Daily peaks are then recomputed. The solver uses CLARABEL for at most 24 damped iterations, on training people only.
- All **20** combinations of p in {1, 1.5, 2, 2.5, 3} and relative λ in {0, 0.1, 1, 10} were solved and evaluated.
- Name features: out-of-fold smoothed class encoding of the first name, plus normalized character 2–4-grams. Class-balanced ridge predicts the 2D point; a separate class-balanced ridge classifier predicts the nine classes.
- Baselines: Track B from winning_phasor_params.json, using fast_cp6.py for training and validation and the equivalent torch implementation for test; and Track B with the Uranus multiplier changed from 6.86 to 1.
- Birth year uses cubic spline features. Name + birth year concatenates both feature sets.
- Selection criterion: Highest validation raw 2D R² of the name-only model; ties broken by validation balanced accuracy. The best λ is chosen for each p, and the best pair across the grid defines the learned p. Classifier regularization is chosen separately by validation balanced accuracy.
- Numerology classes are identical for every phasor. The classifier therefore makes the same class predictions for every variant; only the 2D regression differs.
- Decoding assigns exact equal quotas within each evaluated batch, maximizing the sum of classifier scores without using the batch's labels.
- Raw R² uses the regression output. Decoded R² projects that output into the region of the decoded class.
- Confidence intervals are percentile intervals from 2,000 bootstrap resamples of people.
- Selection was frozen before this analysis scored the test set. The test set was scored once, for the selected convex model and its controls. Earlier face-model experiments had already used this test split.

## Validation results

| Model | Balanced accuracy (95% CI) | Macro-F1 | 2D R² raw | 2D R² decoded | Predictions, classes 1–9 |
|---|---:|---:|---:|---:|---|
| Track B | 10.93% (9.59–12.38%) | 0.1093 | +0.00035 | -0.17565 | 205/205/204/204/204/204/204/204/204 |
| Track B, Uranus = 1 | 10.93% (9.59–12.38%) | 0.1093 | +0.00002 | -0.17224 | 205/205/204/204/204/204/204/204/204 |
| Convex p=1, λ=0 | 10.93% (9.59–12.38%) | 0.1093 | -0.00009 | -0.22768 | 205/205/204/204/204/204/204/204/204 |
| Convex p=1.5, λ=0 | 10.93% (9.59–12.38%) | 0.1093 | -0.00010 | -0.21556 | 205/205/204/204/204/204/204/204/204 |
| Convex p=2, λ=0 | 10.93% (9.59–12.38%) | 0.1093 | -0.00008 | -0.20733 | 205/205/204/204/204/204/204/204/204 |
| Convex p=2.5, λ=0 | 10.93% (9.59–12.38%) | 0.1093 | -0.00007 | -0.20339 | 205/205/204/204/204/204/204/204/204 |
| Convex p=3, λ=0 | 10.93% (9.59–12.38%) | 0.1093 | -0.00002 | -0.20819 | 205/205/204/204/204/204/204/204/204 |
| **Selected / learned p: Convex p=3, λ=0** | 10.93% (9.59–12.38%) | 0.1093 | -0.00002 | -0.20819 | 205/205/204/204/204/204/204/204/204 |

### Validation controls for the selected model

| Model | Balanced accuracy (95% CI) | Macro-F1 | 2D R² raw | 2D R² decoded | Predictions, classes 1–9 |
|---|---:|---:|---:|---:|---|
| name | 10.93% (9.59–12.38%) | 0.1093 | -0.00002 | -0.20819 | 205/205/204/204/204/204/204/204/204 |
| year | 12.65% (11.10–14.15%) | 0.1266 | +0.00996 | -0.16013 | 205/205/204/204/204/204/204/204/204 |
| name+year | 11.86% (10.40–13.36%) | 0.1185 | +0.00967 | -0.15930 | 205/205/204/204/204/204/204/204/204 |

### Validation controls for each phasor

| Phasor | Birth year: R² raw | Birth year: R² decoded | Birth year: balanced accuracy | Name + year: R² raw | Name + year: R² decoded | Name + year: balanced accuracy |
|---|---:|---:|---:|---:|---:|---:|
| Track B | +0.03756 | -0.15843 | 12.65% | +0.03605 | -0.15149 | 11.86% |
| Track B, Uranus = 1 | +0.01761 | -0.16584 | 12.65% | +0.01617 | -0.15251 | 11.86% |
| Convex p=1, λ=0 | +0.00088 | -0.19749 | 12.65% | +0.00068 | -0.19524 | 11.86% |
| Convex p=1.5, λ=0 | +0.00112 | -0.18652 | 12.65% | +0.00090 | -0.18293 | 11.86% |
| Convex p=2, λ=0 | +0.00193 | -0.17569 | 12.65% | +0.00167 | -0.17174 | 11.86% |
| Convex p=2.5, λ=0 | +0.00342 | -0.16817 | 12.65% | +0.00314 | -0.16492 | 11.86% |
| Convex p=3, λ=0 | +0.00996 | -0.16013 | 12.65% | +0.00967 | -0.15930 | 11.86% |

### All convex solutions on validation

| p | λ | Name R² raw | Name R² decoded | Solver status | Final mass change |
|---:|---:|---:|---:|---|---:|
| 1 | 0 | -0.000089 | -0.22768 | optimal | 5.50e-01 |
| 1 | 0.1 | -0.000099 | -0.22799 | optimal | 4.26e-01 |
| 1 | 1 | -0.000099 | -0.22864 | optimal | 3.87e-01 |
| 1 | 10 | -0.000117 | -0.21806 | optimal | 1.27e-01 |
| 1.5 | 0 | -0.000105 | -0.21556 | optimal | 5.85e-01 |
| 1.5 | 0.1 | -0.000106 | -0.21708 | optimal | 2.59e-01 |
| 1.5 | 1 | -0.000121 | -0.20653 | optimal | 2.73e-01 |
| 1.5 | 10 | -0.000175 | -0.20881 | optimal | 1.46e-01 |
| 2 | 0 | -0.000083 | -0.20733 | optimal | 6.90e-01 |
| 2 | 0.1 | -0.000135 | -0.20436 | optimal | 3.50e-01 |
| 2 | 1 | -0.000194 | -0.20159 | optimal | 1.21e-01 |
| 2 | 10 | -0.000181 | -0.20215 | optimal | 1.89e-01 |
| 2.5 | 0 | -0.000069 | -0.20339 | optimal | 3.10e+00 |
| 2.5 | 0.1 | -0.000203 | -0.19913 | optimal | 3.21e-01 |
| 2.5 | 1 | -0.000215 | -0.19926 | optimal | 8.70e-02 |
| 2.5 | 10 | -0.000178 | -0.19998 | optimal | 4.49e-01 |
| 3 | 0 | -0.000024 | -0.20819 | optimal_inaccurate | 5.67e-02 |
| 3 | 0.1 | -0.000223 | -0.19254 | optimal | 2.40e-04 |
| 3 | 1 | -0.000222 | -0.19256 | optimal | 4.39e-04 |
| 3 | 10 | -0.000218 | -0.19277 | optimal | 1.20e-04 |

## Test results

| Model | Balanced accuracy (95% CI) | Macro-F1 | 2D R² raw | 2D R² decoded | Predictions, classes 1–9 |
|---|---:|---:|---:|---:|---|
| Selected convex: name | 10.79% (9.37–12.23%) | 0.1081 | -0.00033 | -0.19913 | 201/201/201/201/201/201/201/201/201 |
| Birth year only | 12.25% (10.75–13.71%) | 0.1223 | +0.00438 | -0.15748 | 201/201/201/201/201/201/201/201/201 |
| Name + birth year | 11.43% (9.95–12.87%) | 0.1140 | +0.00402 | -0.17878 | 201/201/201/201/201/201/201/201/201 |
| Shuffled training labels (validation, first of 100 runs) | 11.57% (10.06–13.08%) | 0.1158 | +0.00002 | -0.19998 | 205/205/204/204/204/204/204/204/204 |
| Shuffled training labels (test, first of 100 runs) | 9.39% (8.10–10.78%) | 0.0939 | -0.00031 | -0.20133 | 201/201/201/201/201/201/201/201/201 |

### Permutation tests for the selected model

The shuffled-training control jointly permutes training classes and 2D targets, rebuilds the target encodings, and refits both models. The held-out control keeps predictions fixed and permutes held-out class/target pairs. All p-values are one-sided.

| Split | Null | Permutations | Mean balanced accuracy | p (accuracy) | Mean raw R² | p (R²) |
|---|---|---:|---:|---:|---:|---:|
| val | Retrained on shuffled training labels | 100 | 11.06% | 0.6040 | -0.00003 | 0.4455 |
| val | Permuted held-out labels | 2000 | 11.12% | 0.5987 | -0.00003 | 0.4358 |
| test | Retrained on shuffled training labels | 100 | 11.11% | 0.6337 | -0.00031 | 0.7129 |
| test | Permuted held-out labels | 2000 | 11.11% | 0.6667 | -0.00032 | 0.6247 |

### Paired test comparisons

| Comparison | Difference in balanced accuracy (95% CI) | Difference in raw R² (95% CI) |
|---|---:|---:|
| year minus name | +1.45 pp (-0.60 to +3.54) | +0.00471 (-0.00190 to +0.01084) |
| name+year minus name | +0.63 pp (-1.22 to +2.45) | +0.00435 (-0.00203 to +0.01023) |

## Solved masses

Masses relative to the Sun for the selected solution, Convex p=3, λ=0.

| Body | Solved M / M(Sun) | Real M / M(Sun) |
|---|---:|---:|
| Sun | 1 | 1 |
| Jupiter | 3.61206e-07 | 0.000954603 |
| Saturn | 1.08149e-07 | 0.000285818 |
| Moon | 2.32769e-11 | 3.69229e-08 |
| Venus | 0.060099 | 2.44786e-06 |
| Uranus | 1.652e-08 | 4.36567e-05 |
| Neptune | 31164 | 5.15034e-05 |
| Mars | 3.05605e-10 | 3.22715e-07 |
| Mercury | 1.47839e-10 | 1.66012e-07 |
| Pluto | 72044.2 | 6.55278e-09 |

These masses should not be interpreted physically. The selected solution's last convex subproblem returned **optimal_inaccurate**, and several masses are extreme. Most grid solutions reached the 24-iteration limit while their masses were still changing. Differences between the name-only R² values are extremely small, so the selected p is not a reliable estimate.

## Train-only association between name and class

Pearson chi-square and mutual information were compared with 5,000 permutations of training labels.

| Set | Names | People | χ² (df) | χ² permutation p | MI (nats) | MI null mean | MI permutation p |
|---|---:|---:|---:|---:|---:|---:|---:|
| top500 names | 500 | 19,729 | 4015.27 (3992) | 0.3957 | 0.11345 | 0.11293 | 0.4087 |
| all names with >= 5 train people | 600 | 20,271 | 4838.35 (4792) | 0.3055 | 0.13262 | 0.13170 | 0.3417 |
| all names with >= 30 train people | 188 | 15,248 | 1500.04 (1496) | 0.4589 | 0.05107 | 0.05114 | 0.5053 |

Each top-500 name was also compared with the remaining training people using a permutation χ² test (5,000 permutations), followed by Benjamini–Hochberg correction. **36** names have p < 0.05; **0** have q < 0.05. The smallest q is 0.2000.

## Top 500 name table

top500_name_classes.csv contains one row per name and is built only from training people.

- predicted_class: balanced assignment of the fitted name classifier's scores across the 500 names. Counts for classes 1–9: 56/56/56/56/56/55/55/55/55.
- class_probabilities: class-balanced training frequencies, smoothed toward uniform with strength 10, ordered from class 1 to 9.
- mean_x, mean_y: class-balanced, smoothed mean training position under the selected phasor. predicted_x, predicted_y: the name model's regression output.
- p, q: per-name permutation p-value and BH-adjusted q-value.

The ten most confident names have the highest probability for their assigned class.

| Name | Train people | Predicted class | Probability | Mean x | Mean y | p | q |
|---|---:|---:|---:|---:|---:|---:|---:|
| Flor | 7 | 7 | 0.3354 | +0.2383 | -0.2411 | 0.0084 | 0.6155 |
| Rina | 7 | 7 | 0.2667 | +0.0981 | -0.2648 | 0.1420 | 0.8912 |
| Gizem | 7 | 7 | 0.2661 | +0.0685 | -0.2295 | 0.0526 | 0.6475 |
| Margarita | 17 | 7 | 0.2625 | +0.0393 | -0.1817 | 0.0394 | 0.6155 |
| Anita | 31 | 7 | 0.2578 | +0.1829 | -0.1099 | 0.0182 | 0.6155 |
| Riya | 10 | 1 | 0.2568 | +0.0169 | -0.0211 | 0.0660 | 0.6763 |
| Payton | 21 | 8 | 0.2545 | -0.0185 | -0.1758 | 0.1434 | 0.8912 |
| Audrey | 64 | 8 | 0.2483 | +0.0045 | -0.1685 | 0.0268 | 0.6155 |
| Debora | 12 | 2 | 0.2472 | +0.1087 | -0.1170 | 0.0514 | 0.6475 |
| Anne | 74 | 7 | 0.2447 | -0.0087 | -0.1730 | 0.0054 | 0.6155 |

The fixed name table assigns each name one class, so its predictions across held-out people are not exactly equal across classes:

| Model | Balanced accuracy (95% CI) | Macro-F1 | 2D R² raw | 2D R² decoded | Predictions, classes 1–9 |
|---|---:|---:|---:|---:|---|
| Name table, val (n=1,657) | 10.96% (9.46–12.45%) | 0.1060 | -0.00002 | -0.22009 | 122/222/286/221/142/128/162/200/174 |
| Name table, test (n=1,616) | 11.02% (9.53–12.62%) | 0.1084 | -0.00047 | -0.20692 | 139/178/296/207/153/137/163/184/159 |

## Interpretation

Balanced decoding removes the tendency to predict only the central class, but lowers 2D R² by moving nearly central predictions into outer regions. Neither decoded classes nor raw positions show a useful name signal.

Track B has the highest validation R² for the name-only model (+0.00035), which is still essentially zero. Birth year alone reaches validation R² +0.03756 on Track B and +0.01761 when Uranus is reduced to 1. This is consistent with the face experiments, where Track B's large Uranus weight appeared to partly encode birth year.

## Reproduce

The scripts use the local workspace data and /workspace/cp_work/venv. build_table.py rebuilds the local person table from source metadata. The decoder requires a C compiler. Only aggregated first-name results are committed.

~~~bash
cd /workspace/cp_work/names
./run_all.sh
# Optional: recompute the convex solutions
# RUN_SOLVER=1 ./run_all.sh
~~~
