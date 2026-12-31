# CP-5 results: Chrono Phasor numero-astrological tuning and 128-d face embedding

Issue: [#469](https://github.com/ArtaQuest/artasite/issues/469). Branch: `cp4/upgraded-finetune-v2`.

This report covers the overnight Track B phasor-parameter search, the Kaggle v1/v2 fine-tunes, the Round 3 end-to-end 128-d embedding runs, validation-only model selection, and the single frozen held-out test evaluation.

The held-out test split (2,385 people, 265 per class) was not used for phasor tuning or for choosing the photo model. It was scored once, after the winning configuration was frozen.

## 1. Tuned Track B phasor model

Canonical CP-0-verified winner: **Track B**, stored in `winning_phasor_params.json`.

SHA-256: `ca946636efa2402ff3a37dc20c42cc7ca8388f8c0c9d70015f96bd3dce9c26a1`

| Parameter | Value |
| --- | --- |
| astro mode | aligned Chaldean |
| A_astro | 0.03 |
| gamma | 0.1497570513425734 |
| phase swing | 22° |
| dignity strength | 0.5397308845250688 |
| Venus radial epsilon | 0.0545046921489615 |
| Pluto mode | mars_co_ruler |
| r6 mode | equal area |
| beta | 0.9 |
| radial span fraction | 0.4822158591151664 |
| smoothstep order | 5 |
| r6 | 0.3448757916811889 |

Body multipliers: Sun 0.13708016203002873, Moon 0.09898771520641114, Mercury 0.22204929733696976, Venus 0.3877297918205148, Mars 0.06859575756351353, Jupiter 0.5029782025467087, Saturn 1.5175698245506832, Uranus 6.860245570543478, Neptune 0.13616792083817827, Pluto 0.06859575756351353.

### CP-0 verification

- Official `check_cp6_alignment` passed.
- Guaranteed half-window **h* = 6.00 h**.
- Numerology fidelity **100%** (0 / 29,664 mismatches).
- No alignment violations.
- Target RMS radius on all 29,664 train/val people: 0.80865.

### Clean validation metrics used to choose Track B

These residualized scores refit the photo ridge on residualized training targets, which is the protocol in the Track B tuning report.

| Model | Val R² | 95% CI | BY-residualized | BD-residualized | EA-residualized | 9-way balanced accuracy |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Birth-year ceiling (spline) | +0.02335 | | | | | |
| Birth-year ceiling (LightGBM) | +0.03163 | | | | | |
| Exact birth-date ceiling (spline) | +0.02339 | | | | | |
| Class-balanced SigLIP2 Ridge (a=30) | **+0.02171** | [+0.0128, +0.0291] | **+0.00393** | +0.00397 | **+0.01015** | 11.11% |
| All-6 fused Ridge (a=30) | +0.01682 | [+0.0082, +0.0242] | +0.00166 | +0.00168 | +0.00540 | 11.11% |
| Learned 128-d embedding + Ridge (a=1000) | +0.01448 | [+0.0082, +0.0193] | +0.00104 | +0.00106 | +0.00518 | 11.11% |
| Learned 128-d embedding, direct head | +0.01547 | [+0.0034, +0.0257] | +0.00104 | +0.00106 | +0.00518 | 11.11% |
| Grand ensemble (128-d + all-6 + SigLIP2) | +0.01929 | [+0.0118, +0.0251] | +0.00279 | +0.00283 | +0.00824 | 11.11% |

Track B raw validation R² of +0.02171 is 9.3× the earlier Trial #26 baseline of +0.00233, with permutation p = 0.0005. Every photo model above collapses to a single derived class, so 9-way balanced accuracy stays at chance (1/9 = 11.11%).

## 2. Kaggle GPU runs

### v2 fine-tunes

| Kernel | Account | Status | Notes |
| --- | --- | --- | --- |
| `chrono-phasor-cp4-v2-dinov2-large-all-block-lora` | arash0ash | COMPLETE | Stopped at epoch 1 step 1 by the time-budget reserve bug. Val R² −0.00810. |
| `chrono-phasor-cp4-v2-convnextv2-base-top2-stages` | ashranet | COMPLETE | Same step-1 time-budget bug. Val R² −0.00816. |
| `chrono-phasor-cp4-v2-siglip2-facecrop` | artafather | COMPLETE | Finished after 8,793 s. Best val R² +0.00240. |

The step-1 time-budget bug was fixed before Round 3 (`1104127`).

### Round 3 end-to-end 128-d embeddings on Track B targets

All three Round 3 kernels completed successfully. Each adds a 128-d L2-normalized embedding neck and trains with the class-balanced joint metric + auxiliary loss.

| Kernel | Account | Backbone | Setup | Elapsed | Person-level val R² |
| --- | --- | --- | --- | ---: | ---: |
| `arash0ash/chrono-phasor-r3-siglip2-tuned-emb` | arash0ash | SigLIP2-so400m | all-block LoRA r=16 + 128-d neck | 8,129 s | **+0.02215** |
| `ashranet/chrono-phasor-r3-dinov2-tuned-emb` | ashranet | DINOv2-Large | all-block LoRA r=16 + 128-d neck | 8,283 s | +0.00855 |
| `artafather/chrono-phasor-r3-convnextv2-tuned-emb` | artafather | ConvNeXt-V2-Base | top-2 stages + 128-d neck | 5,254 s | +0.00921 |

ConvNeXt-V2 was staged until the artafather SigLIP2 face-crop v2 kernel finished, then pushed and completed.

After the configuration was frozen, three inference-only kernels reloaded the Round 3 checkpoints and wrote validation and test predictions plus 128-d embeddings:

- `arash0ash/chrono-phasor-r3-siglip2-frozen-test` COMPLETE
- `ashranet/chrono-phasor-r3-dinov2-frozen-test` COMPLETE
- `artafather/chrono-phasor-r3-convnextv2-frozen-test` COMPLETE

Re-inferred validation predictions match the original Round 3 validation predictions to about 1e-4. Test inference kept 7,119 of 7,123 test images after within-person perceptual-hash deduplication, covering all 2,385 test people.

## 3. Validation selection of the 128-d models and ensembles

Selection used validation only. Ensemble weights were fit by nested 5-fold CV on validation person-level predictions. The full-validation refit R² is optimistic and was not the selection score.

The residualized columns in this table use prediction residualization, because the end-to-end Round 3 models do not have train out-of-fold predictions and were not retrained on residualized targets. Targets are residualized by a class-balanced cubic spline (10 knots) fit on train only. The covariate component of each prediction is removed by a Ridge(alpha=10) projection estimated with 5-fold CV inside validation. This is **not** the same residualized score as the Track B tuning table above. Under that earlier refit protocol, class-balanced SigLIP2 Ridge has birth-year-residualized val R² **+0.00393** and estimated-age-residualized val R² **+0.01015**. Under prediction residualization the same SigLIP2 Ridge predictions have birth-year-residualized val R² −0.00501.

| Model | Val R² | 95% CI | BY-residualized (prediction residualization) | EA-residualized | 9-way accuracy | 9-way balanced accuracy |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Class-balanced SigLIP2 Ridge | +0.02171 | [+0.01291, +0.02955] | −0.00501 | +0.01383 | 11.11% | 11.11% |
| 6-backbone LearnedPhasorEmbedder direct head | +0.01547 | [+0.00377, +0.02600] | −0.01573 | +0.00868 | 11.11% | 11.11% |
| Round 3 SigLIP2 128-d | +0.02215 | [+0.01210, +0.03066] | −0.00425 | +0.01714 | 11.11% | 11.11% |
| Round 3 DINOv2 128-d | +0.00855 | [+0.00248, +0.01355] | −0.00312 | +0.00565 | 11.11% | 11.11% |
| Round 3 ConvNeXt-V2 128-d | +0.00921 | [+0.00300, +0.01421] | −0.00263 | +0.00599 | 11.11% | 11.11% |
| Simplex blend, SigLIP2 Ridge + Round 3 SigLIP2, nested OOF | +0.02346 | [+0.01441, +0.03151] | −0.00399 | +0.01619 | 11.11% | 11.11% |
| Ridge stack, SigLIP2 Ridge + Round 3 SigLIP2, nested | +0.02442 | [+0.01504, +0.03248] | −0.00426 | +0.01467 | 11.11% | 11.11% |
| **Ridge stack of the three Round 3 models, nested, alpha=1** | **+0.02471** | **[+0.01546, +0.03252]** | **−0.00397** | **+0.01506** | **11.11%** | **11.11%** |
| Same ridge stack, full-validation refit (optimistic) | +0.02846 | [+0.01923, +0.03626] | +0.00003 | +0.01929 | 11.11% | 11.11% |
| Birth-year spline ceiling | +0.02335 | [+0.01359, +0.03151] | | | 11.11% | 11.11% |

The nested ridge stack of the three Round 3 end-to-end predictions was the best honest validation score, ahead of the simplex blend of frozen SigLIP2 Ridge with Round 3 SigLIP2 (+0.02346) and ahead of Round 3 SigLIP2 alone (+0.02215). Convex blends that included the frozen Track B winners did not beat this stack on nested validation R².

### Frozen configuration

Frozen at 2026-12-31 04:20 GMT+3, before the held-out test was scored.

- Winner: `ridge_stack_r3_siglip2_dinov2_convnextv2`
- Ridge alpha 1.0, intercept, separate coefficients per coordinate including cross-coordinate terms.
- Feature order: Round 3 SigLIP2 (x, y), Round 3 DINOv2 (x, y), Round 3 ConvNeXt-V2 (x, y).
- Coefficients for predicted x: 0.8906523424960737, −0.15886062678490104, −0.03271797385850116, 0.13255267527553127, 0.01573826155662039, 0.3142256522847598
- Coefficients for predicted y: −0.45710387207890757, 1.0909851460153552, −0.17478034968395198, 0.18979167511701614, 0.4390711756072586, 0.360039813996886
- Intercept: 0.037470246023895315, 0.1284702192091698
- Track B parameters SHA-256: `ca946636efa2402ff3a37dc20c42cc7ca8388f8c0c9d70015f96bd3dce9c26a1`

The frozen stack is a linear combination of the three Round 3 prediction heads. Each head sits on that model's trained 128-d L2 embedding.

## 4. Single held-out test evaluation

Test set: **2,385 people, 265 per class**, Track B tuned phasor targets. Scored once after freezing.

For the test residualized scores, the target residualizer is the train-fitted spline. The prediction projection is fit on validation predictions and applied to test predictions, so test labels are not used to residualize predictions.

| Model | Test R² | 95% CI | BY-residualized test R² | EA-residualized test R² | 9-way balanced accuracy |
| --- | ---: | --- | ---: | ---: | ---: |
| **Frozen Round 3 ridge stack** | **+0.02295** | **[+0.01390, +0.03155]** | **−0.00726** | **+0.01591** | **11.11%** |
| Birth-year-only spline ceiling | +0.02538 | [+0.01609, +0.03403] | −0.00001 | +0.01945 | 11.15% |
| Shuffled-label control (seed 42) | −0.02178 | [−0.03114, −0.01267] | −0.01495 | −0.01528 | 11.11% |

Permutation null for the frozen stack, 2,000 shuffles: mean R² −0.02495, 95% range [−0.03379, −0.01620], permutation p = 0.0005.

Component test scores, not used for selection:

| Component | Test R² | 95% CI | BY-residualized | EA-residualized | 9-way balanced accuracy |
| --- | ---: | --- | ---: | ---: | ---: |
| Round 3 SigLIP2 | +0.02049 | [+0.01066, +0.02932] | −0.00845 | +0.01759 | 11.11% |
| Round 3 DINOv2 | +0.00982 | [+0.00353, +0.01504] | −0.00325 | +0.00776 | 11.11% |
| Round 3 ConvNeXt-V2 | +0.00709 | [+0.00098, +0.01174] | −0.00559 | +0.00462 | 11.11% |

## 5. Interpretation

The frozen photo-only stack has a positive held-out raw test R² of +0.02295, with a bootstrap interval entirely above zero, and it is far above the shuffled-label control. The raw signal is real as a continuous 2-D regression score.

It does not beat the birth-year-only spline ceiling on the same test set (+0.02538). After removing the birth-year component with prediction residualization, the stack's test R² is negative (−0.00726). Estimated-age residualization stays positive (+0.01591), but estimated age is a noisier proxy than birth year.

Every photo prediction on validation and test lands in derived class 6, so 9-way accuracy and balanced accuracy remain at chance, 11.11%. The continuous association does not become a usable 9-way face classifier.

The Track B parameter set remains the CP-0-verified phasor target: h* = 6.00 h and 100% numerology fidelity. The best validated photo model is the frozen ridge stack of the three Round 3 128-d embedding models.

## Artifacts

- `winning_phasor_params.json`: frozen Track B parameters and CP-0 audit.
- `frozen_model_config.json`: frozen stack coefficients and checksum.
- `cp5_final_eval.py`: validation summary and the single held-out test evaluation.

Large arrays (`.npy`, `.npz`, `.pt`) and raw personal data are not committed.


## 6. Class-balanced decoding

The frozen Round 3 ridge stack (SigLIP2 + DINOv2 + ConvNeXt-V2, Track B targets) has a small positive 2D R², but its predictions are shrunk toward the map centre: every derived class is 6 (2385/2385 on validation and on test). The decoder below keeps a 2D output while making the derived classes balanced.

**Chosen on validation only** (5 stratified outer folds of validation; each fold is decoded as its own batch):

1. Score each person for each class with a Gaussian class-conditional log density of the stack's 2D prediction. The class means and covariances come from train out-of-fold SigLIP2 ridge predictions.
2. Assign classes with equal quotas (Hungarian assignment) inside the evaluated batch. This is transductive: a person's class depends on the other people in the batch.
3. Place the person at the stack's regression point, projected to the nearest point inside the assigned class region. The derived class of the output then equals the assigned class for 100% of people.

Validation nested-CV balanced accuracy of the alternatives: Gaussian quota 0.1149; classifier quota (C=0.03) 0.1052; regression-direction quota 0.1036; prior-corrected Gaussian 0.1107, but its class shares were not uniform (minimum share 0.010). Mapping to the class-conditional mean instead of projecting the regression gave decoded R² about −0.99, versus about −0.19 for the projection, so the projection was kept.

Quota assignment makes the predicted counts exactly equal: 265 per class on the full splits, and 204–205 per class on cleaned validation and 201 per class on cleaned test. The maximum/minimum ratio is 1.00, and every class gets at least 11.1% of the predictions.

Cleaned subset: `keep_final == true` in `clean_people.csv` (the shared name/face set), with the image `keep` flags in `clean_images.csv`. Kept people: validation 1838, test 1809. On validation the stack inputs were re-averaged over the kept images (45 people had a dropped image). Per-image Round 3 predictions were saved for validation only, so the cleaned test numbers use the stored person means. Those means still include the 68 flagged images of 49 kept test people. On validation, dropping those images changed raw R² only from +0.03164 to +0.0317.

| split | n | balanced acc. [95% CI] | macro-F1 | decoded 2D R² [95% CI] | raw stack 2D R² [95% CI] |
|---|---:|---|---:|---|---|
| validation, full | 2385 | 0.1128 [0.1004, 0.1258] | 0.1128 | −0.1916 [−0.2166, −0.1685] | +0.0247 [+0.0154, +0.0323] |
| validation, cleaned | 1838 | 0.1160 [0.1019, 0.1298] | 0.1159 | −0.1951 [−0.2249, −0.1689] | +0.0317 [+0.0208, +0.0408] |
| test, full | 2385 | 0.1140 [0.1020, 0.1262] | 0.1140 | −0.2027 [−0.2286, −0.1776] | +0.0230 [+0.0140, +0.0311] |
| test, cleaned | 1809 | 0.1202 [0.1061, 0.1357] | 0.1203 | −0.2084 [−0.2377, −0.1826] | +0.0189 [+0.0085, +0.0282] |

The validation rows use the nested out-of-fold stack on the full split and the full-validation refit stack on the cleaned subset. The raw stack puts every person in class 6, so its balanced accuracy is 0.1111 and its macro-F1 is 0.022.

Controls, decoded with the same quota rule:

| split | birth-year spline classifier | birth-year regression direction | shuffled-label face classifier | face classifier (C=0.03) |
|---|---|---|---|---|
| validation, full | 0.1115 | 0.1044 | 0.1078 | 0.1073 |
| validation, cleaned | 0.1136 | 0.1042 | 0.1009 | 0.1007 |
| test, full | 0.1161 | 0.1048 | 0.1073 | 0.1203 |
| test, cleaned | 0.1266 | 0.1101 | 0.1155 | 0.1230 |

Cells are balanced accuracy. Chance is 1/9 = 0.1111. The face decoder is within its confidence interval of chance and of the birth-year control on every split. On cleaned test the birth-year spline classifier (0.1266) is slightly above the face decoder (0.1202). Balancing the classes is solved, but the balanced class predictions carry no reliable face signal beyond chance. Forcing the output out of the centre disc also turns the small positive raw 2D R² into about −0.20. The raw regression R² is therefore reported next to the decoded R².

Confusion matrices (rows = true class 1–9, columns = predicted class) are in `balanced/final_balanced_eval.json`. They are close to flat.

The test set had already been looked at in the earlier CP-5 evaluation, so this is a second look. The decoder itself was chosen on validation only.

## 7. Jointly trained phasor and gravity phasor (validation only)

Same face head for every phasor family: class-balanced weighted ridge (alpha 100) on fixed 384-d PCA features of the six frozen backbones, fitted on train. Same Gaussian-quota decoder.

| phasor targets | val raw R², full | val raw R², cleaned | val balanced acc., full | target RMS |
|---|---:|---:|---:|---:|
| Track B fixed | +0.01943 | +0.02158 | 0.1111 | 0.8087 |
| gravity, real masses, p=1 (potential) | −0.00378 | −0.00404 | 0.1107 | 0.8321 |
| gravity, real masses, p=2 (force) | −0.00379 | −0.00406 | 0.1107 | 0.8323 |
| gravity, real masses, p=3 (tidal) | −0.00382 | −0.00433 | 0.1115 | 0.8731 |
| gravity, convex learned masses, p=1 | −0.00158 | −0.00191 | 0.1031 | 0.7506 |

- **Joint free-weight training.** Earlier completed runs raised the inner train CV R² from about +0.0225 to about +0.0243, and the validation PCA-ridge R² from +0.01943 to about +0.0213. The target RMS was about 0.8047, slightly under the 0.805 floor. The reruns in this session were killed by the out-of-memory killer before saving, so the learned weights were not saved. Even the best of those runs stayed below the frozen Round 3 stack (nested validation R² +0.02471).
- **Convex gravity (cvxpy/CLARABEL, damped sequential convex programming over the daily peaks).** For p=1 the solver returned optimal at every iteration, but the masses kept moving between iterations (last relative change 0.5–2.8), so it did not settle. Minimising the cross-fitted residual shrinks the target spread: RMS fell to about 0.750, below the 0.80 floor. With a linearised RMS floor the subproblem became infeasible. Learned masses, normalised to Sun = 1, for the p=1 solution with no prior, in body order Sun, Jupiter, Saturn, Moon, Venus, Uranus, Neptune, Mars, Mercury, Pluto: 1, 161, 246, 0.011, 396, 1367, 7908, 43, 1.3, 1887. Real masses in the same order: 1, 9.5e-4, 2.9e-4, 3.7e-8, 2.4e-6, 4.4e-5, 5.2e-5, 3.2e-7, 1.7e-7, 6.6e-9. An earlier undamped p=2 solve gave validation R² −0.00348 with RMS 0.828. p=3 and the learned-p search were not completed because of the memory kills.
- **Degenerate optimum.** A direct constrained search that maximises train cross-fitted R², with the RMS floor and the a_max cap, drives all masses to about 0 (a_max about 0). That leaves the numerology-only target, with train CV R² +0.0171 and validation R² +0.0138. It is not a gravity model, and zero body weights fail the CP-0 own-sector checks.
- **Real-mass gravity** passes the CP-0 audit on the 29,664 train+validation people for p = 1, 2 and 3: guaranteed half window 6.0 h, numerology fidelity 100%, RMS ≥ 0.83, and the own-sector and Venus-inward checks pass. Its effective weights are dominated by the Sun. The mean absolute contribution of the Sun is about 0.030. At p=3 the Moon contributes about 0.065, and every other body is below 0.001.
- **Selection.** No gravity variant is within the confidence interval of Track B on validation raw R², so Track B with the frozen stack stays the canonical model. Gravity was not scored on test.

Artifacts: `balanced/` (code and JSON).
