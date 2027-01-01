# Astronomical season of birth and joint multi-head classifier — RESULTS

Generated 2027-01-01 (Europe/Istanbul). Code: build_labels.py, frozen_eval.py, kernel_multihead/.

## Setup

- **Birth instant:** 09:00 local civil time at the birthplace, using the birthplace IANA time zone from the offline gazetteer of research/chrono-phasor/data/chrono_data.py (plus a few extra places); UTC if the place cannot be resolved. New set: 9037 resolved, 16 UTC fallback, 47 people without a birth date (excluded from all date-derived heads). Old set: 25123 resolved, 52 UTC fallback.
- **Astronomical seasons:** exact equinox/solstice instants of each birth year (skyfield, JPL de421, UTC). Spring = March equinox to June solstice, etc.
- **Hemisphere flip (primary label):** seasons swapped (spring↔autumn, summer↔winter) for births in Southern-Hemisphere countries. New set: 497 people flipped (australia 173, brazil 107, argentina 83, south africa 28, chile 27, indonesia 26, new zealand 26, peru 12, uruguay 6, tanzania 3, zambia 2, paraguay 2, angola 1, eswatini 1). Old set: 2505 flipped.
- **Day-number class:** 1 + ((day of month − 1) mod 9).
- **Western Sun sign:** floor(λ/30°) of the apparent geocentric tropical ecliptic longitude of the Sun (skyfield).
- **Sidereal Sun sign:** floor(((λ − ayanamsa) mod 360°)/30°), Lahiri ayanamsa = 23.85709° at J2000 plus IAU 2006 general precession (pyswisseph could not be built on this box).
- **Life Path:** month, day and year digit sums reduced separately to 1–9 (masters reduced), summed and reduced to 1–9.
- **Occupation:** famousbirthdays profession, gendered forms stripped (Actress→Actor, etc.), TikTok/YouTube/Instagram/Twitch Star merged into *Social Media Star*, singer genres and rapper merged into *Singer/Rapper*, author types into *Writer*. Classes = top normalized occupations with ≥ 100 people in train+val (max 20); other people are masked out of this head.
- **Tropical vs sidereal sign:** they differ for 77.8% of the new set and 77.8% of the old set; whenever they differ, the sidereal sign is the previous tropical sign (shift of exactly one sign: 7047 of 9053 new, 19583 of 25175 old). This is slightly below the expected ~80%, because the Lahiri ayanamsa is about 23.6° on average for these birth years (≈23.6/30 = 79%) and the sign boundaries depend on the time of day.

**Evaluation.** Balanced accuracy (so unequal class sizes do not matter). 95% CIs: stratified bootstrap over test people (2,000). Permutation p: test labels permuted with predictions fixed (2,000 permutations; minimum 0.0005). BH q: across predictors within each head and dataset (majority baseline excluded). Frozen probes: multinomial logistic regression, class-balanced; embeddings standardized and reduced to 256 PCA components fit on train; C chosen from {0.0003 … 0.3} by validation balanced accuracy; refit on train+val; scored on test. Person-level features (mean over a person's crops).

**Datasets.** New mixed-gender set: latest clean build **v3**, 9,100 people (4,638 M / 4,462 F), 13,956 crops; snapshot in snapshot_v3/. The test set is the frozen test set clean/frozen_test_ids.csv (1,596 people, 798 M / 798 F), which is identical to the v3 test split. Train 6,706 / val 798. Old cleaned female set: 25,175 people, existing split train 21,528 / val 1,838 / test 1,809.

**Caveat on "Birth year + month":** birth month (with the day) determines the season and both Sun signs, so for those heads this baseline is a calendar lookup, not a face-based predictor. It is shown only as a sanity check that the labels are recoverable from the date.

## 1. New mixed-gender set (v3): frozen logistic-regression baselines

#### Gender (2) — chance 50.00%, test n = 1596

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 50.00% | [50.00, 50.00] | 33.33% | 1.0000 | — | — |
| ArcFace (buffalo_l) | 75.44% | [73.31, 77.63] | 75.44% | 0.0005 | 0.001 | — |
| SigLIP2 ViT-B/16 | 98.62% | [98.06, 99.19] | 98.62% | 0.0005 | 0.001 | — |
| First name (top 500) | 55.76% | [54.70, 56.95] | 45.08% | 0.0005 | 0.001 | — |
| Birth year | 49.94% | [47.62, 52.13] | 47.85% | 0.5537 | 0.664 | — |
| Birth year + month | 49.50% | [47.18, 51.69] | 48.17% | 0.6967 | 0.697 | — |

#### Astronomical season, hemisphere-aware (4) — PRIMARY — chance 25.00%, test n = 1596

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 25.00% | [25.00, 25.00] | 10.30% | 1.0000 | — | — |
| ArcFace (buffalo_l) | 27.23% | [25.05, 29.27] | 27.21% | 0.0185 | 0.037 | 27.2 / 27.1 |
| SigLIP2 ViT-B/16 | 25.08% | [22.96, 27.21] | 25.05% | 0.4698 | 0.634 | 25.8 / 24.1 |
| First name (top 500) | 24.97% | [23.93, 26.01] | 14.08% | 0.5287 | 0.634 | 24.3 / 25.7 |
| Birth year | 27.38% | [25.49, 29.21] | 21.41% | 0.0070 | 0.021 | 27.7 / 27.0 |
| Birth year + month (calendar-derived, circular) | 83.28% | [81.48, 85.00] | 83.28% | 0.0005 | 0.003 | 83.7 / 82.9 |
| Gender label (gender-only baseline) | 24.70% | [22.99, 26.34] | 16.34% | 0.6407 | 0.641 | 25.0 / 25.0 |

#### Astronomical season, no flip / Northern convention (4) — secondary — chance 25.00%, test n = 1596

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 25.00% | [25.00, 25.00] | 9.90% | 1.0000 | — | — |
| ArcFace (buffalo_l) | 27.45% | [25.28, 29.62] | 27.43% | 0.0135 | 0.040 | 26.3 / 28.4 |
| SigLIP2 ViT-B/16 | 26.19% | [24.00, 28.28] | 26.18% | 0.1384 | 0.208 | 25.5 / 26.8 |
| First name (top 500) | 24.84% | [23.75, 25.92] | 14.39% | 0.5937 | 0.594 | 24.5 / 25.2 |
| Birth year | 26.53% | [24.67, 28.42] | 20.87% | 0.0575 | 0.115 | 27.6 / 25.6 |
| Birth year + month (calendar-derived, circular) | 88.90% | [87.32, 90.42] | 88.91% | 0.0005 | 0.003 | 89.5 / 88.3 |
| Gender label (gender-only baseline) | 25.77% | [24.05, 27.50] | 17.31% | 0.2014 | 0.242 | 25.0 / 25.0 |

#### Day-number class (9) — chance 11.11%, test n = 1596

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 11.11% | [11.11, 11.11] | 2.57% | 1.0000 | — | — |
| ArcFace (buffalo_l) | 11.00% | [9.49, 12.55] | 10.90% | 0.5622 | 0.774 | 11.9 / 10.2 |
| SigLIP2 ViT-B/16 | 10.76% | [9.29, 12.36] | 10.53% | 0.6672 | 0.774 | 9.9 / 11.8 |
| First name (top 500) | 10.95% | [10.25, 11.69] | 4.43% | 0.6507 | 0.774 | 11.3 / 10.6 |
| Birth year | 10.54% | [9.01, 12.01] | 7.76% | 0.7736 | 0.774 | 11.3 / 9.8 |
| Birth year + month | 11.90% | [10.31, 13.49] | 11.42% | 0.1629 | 0.774 | 11.7 / 12.1 |
| Gender label (gender-only baseline) | 10.90% | [9.73, 12.04] | 3.94% | 0.6492 | 0.774 | 11.1 / 11.1 |

#### Western tropical Sun sign (12) — chance 8.33%, test n = 1596

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 8.33% | [8.33, 8.33] | 1.38% | 1.0000 | — | — |
| ArcFace (buffalo_l) | 10.15% | [8.72, 11.64] | 10.17% | 0.0075 | 0.022 | 9.8 / 10.5 |
| SigLIP2 ViT-B/16 | 9.92% | [8.49, 11.41] | 9.87% | 0.0160 | 0.032 | 9.4 / 10.2 |
| First name (top 500) | 8.02% | [7.43, 8.60] | 1.90% | 0.8426 | 0.843 | 8.1 / 7.9 |
| Birth year | 7.85% | [6.76, 8.97] | 4.11% | 0.7816 | 0.843 | 8.3 / 7.5 |
| Birth year + month (calendar-derived, circular) | 67.67% | [65.39, 69.86] | 67.56% | 0.0005 | 0.003 | 67.5 / 67.7 |
| Gender label (gender-only baseline) | 9.07% | [8.09, 10.03] | 2.61% | 0.0860 | 0.129 | 8.3 / 8.3 |

#### Sidereal Sun sign, Lahiri (12) — chance 8.33%, test n = 1596

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 8.33% | [8.33, 8.33] | 1.15% | 1.0000 | — | — |
| ArcFace (buffalo_l) | 9.51% | [8.08, 10.93] | 9.46% | 0.0510 | 0.102 | 8.4 / 10.5 |
| SigLIP2 ViT-B/16 | 7.87% | [6.66, 9.22] | 7.81% | 0.7486 | 0.749 | 7.6 / 8.0 |
| First name (top 500) | 8.21% | [7.54, 8.88] | 1.92% | 0.6422 | 0.749 | 8.2 / 8.2 |
| Birth year | 9.46% | [8.27, 10.71] | 5.42% | 0.0315 | 0.094 | 9.1 / 9.8 |
| Birth year + month (calendar-derived, circular) | 54.19% | [51.87, 56.51] | 53.19% | 0.0005 | 0.003 | 53.9 / 54.1 |
| Gender label (gender-only baseline) | 8.64% | [7.70, 9.53] | 2.74% | 0.2719 | 0.408 | 8.3 / 8.3 |

#### Life Path (9) — chance 11.11%, test n = 1596

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 11.11% | [11.11, 11.11] | 2.12% | 1.0000 | — | — |
| ArcFace (buffalo_l) | 10.22% | [8.75, 11.60] | 10.19% | 0.8751 | 0.875 | 10.2 / 10.3 |
| SigLIP2 ViT-B/16 | 12.72% | [11.22, 14.36] | 12.61% | 0.0260 | 0.078 | 13.5 / 11.9 |
| First name (top 500) | 11.61% | [10.83, 12.39] | 3.83% | 0.1039 | 0.156 | 12.1 / 11.1 |
| Birth year | 11.03% | [9.59, 12.40] | 7.10% | 0.5457 | 0.655 | 11.0 / 11.1 |
| Birth year + month | 13.02% | [11.41, 14.70] | 12.43% | 0.0060 | 0.036 | 13.0 / 13.2 |
| Gender label (gender-only baseline) | 11.85% | [10.62, 13.03] | 4.27% | 0.0995 | 0.156 | 11.1 / 11.1 |

#### Occupation — chance 12.50%, test n = 1305

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 12.50% | [12.50, 12.50] | 7.22% | 1.0000 | — | — |
| ArcFace (buffalo_l) | 38.41% | [33.73, 43.27] | 29.20% | 0.0005 | 0.001 | 30.3 / 36.9 |
| SigLIP2 ViT-B/16 | 56.08% | [52.00, 60.18] | 45.68% | 0.0005 | 0.001 | 47.2 / 53.7 |
| First name (top 500) | 13.43% | [12.53, 14.26] | 3.79% | 0.0845 | 0.084 | 13.3 / 16.2 |
| Birth year | 22.96% | [20.42, 25.67] | 18.07% | 0.0005 | 0.001 | 16.4 / 31.2 |
| Birth year + month | 21.18% | [18.26, 24.37] | 17.30% | 0.0005 | 0.001 | 18.1 / 21.8 |
| Gender label (gender-only baseline) | 24.29% | [23.21, 25.00] | 1.81% | 0.0005 | 0.001 | 12.5 / 14.3 |

Gender head: balanced accuracy equals accuracy here because the frozen test set is 50/50. The other worker's v3 gender result for frozen SigLIP2 + logistic regression is 98.87%; the 98.62% here uses the same backbone with PCA-256 features and balanced-accuracy C selection.

## 2. Old cleaned female set: frozen logistic-regression baselines

Previous astrological-season result on this set (Sun longitude, no flip): AdaFace 26.4% [24.3–28.4], p = 0.073; others 24–26%; lowest q 0.38. The rerun below uses one common lighter setup for all predictors (PCA-256, single validation split), so numbers differ slightly from that earlier run.

#### Astronomical season, hemisphere-aware (4) — PRIMARY — chance 25.00%, test n = 1809

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 25.00% | [25.00, 25.00] | 11.13% | 1.0000 | — | — |
| AdaFace IR101 | 24.33% | [22.48, 26.27] | 24.25% | 0.7441 | 0.837 | — |
| buffalo_l | 25.01% | [23.16, 27.03] | 24.93% | 0.4923 | 0.633 | — |
| SigLIP2 SO400M | 25.73% | [23.75, 27.78] | 25.70% | 0.2354 | 0.568 | — |
| DINOv2-large | 25.49% | [23.52, 27.50] | 25.48% | 0.3153 | 0.568 | — |
| EVA02-large | 25.59% | [23.60, 27.55] | 25.45% | 0.2829 | 0.568 | — |
| ConvNeXt-V2-large | 26.01% | [23.89, 28.03] | 25.97% | 0.1609 | 0.568 | — |
| First name (top 500) | 24.02% | [22.05, 25.97] | 23.04% | 0.8441 | 0.844 | — |
| Birth year | 25.24% | [23.39, 27.00] | 22.90% | 0.3968 | 0.595 | — |
| Birth year + month (calendar-derived, circular) | 79.32% | [77.48, 81.22] | 79.29% | 0.0005 | 0.004 | — |

#### Astronomical season, no flip / Northern convention (4) — secondary — chance 25.00%, test n = 1809

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 25.00% | [25.00, 25.00] | 10.88% | 1.0000 | — | — |
| AdaFace IR101 | 24.72% | [22.78, 26.78] | 24.66% | 0.5907 | 0.695 | — |
| buffalo_l | 24.66% | [22.77, 26.63] | 24.60% | 0.6182 | 0.695 | — |
| SigLIP2 SO400M | 25.45% | [23.39, 27.48] | 25.45% | 0.3253 | 0.695 | — |
| DINOv2-large | 24.91% | [23.02, 26.91] | 24.90% | 0.5287 | 0.695 | — |
| EVA02-large | 25.03% | [23.08, 27.05] | 24.99% | 0.4963 | 0.695 | — |
| ConvNeXt-V2-large | 26.02% | [24.01, 27.98] | 25.99% | 0.1649 | 0.695 | — |
| First name (top 500) | 24.74% | [22.73, 26.65] | 24.61% | 0.6167 | 0.695 | — |
| Birth year | 24.31% | [22.49, 26.21] | 22.11% | 0.7561 | 0.756 | — |
| Birth year + month (calendar-derived, circular) | 88.32% | [86.72, 89.81] | 88.32% | 0.0005 | 0.004 | — |

#### Day-number class (9) — chance 11.11%, test n = 1809

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 11.11% | [11.11, 11.11] | 2.04% | 1.0000 | — | — |
| AdaFace IR101 | 12.22% | [10.78, 13.76] | 12.13% | 0.0815 | 0.147 | — |
| buffalo_l | 10.75% | [9.31, 12.27] | 10.70% | 0.6952 | 0.782 | — |
| SigLIP2 SO400M | 12.28% | [10.84, 13.86] | 12.21% | 0.0480 | 0.144 | — |
| DINOv2-large | 12.62% | [11.15, 14.17] | 12.31% | 0.0195 | 0.088 | — |
| EVA02-large | 13.12% | [11.66, 14.75] | 13.05% | 0.0030 | 0.027 | — |
| ConvNeXt-V2-large | 12.02% | [10.54, 13.54] | 12.04% | 0.1034 | 0.155 | — |
| First name (top 500) | 10.34% | [8.95, 11.76] | 9.91% | 0.8546 | 0.855 | — |
| Birth year | 10.85% | [9.63, 12.11] | 7.04% | 0.6547 | 0.782 | — |
| Birth year + month | 12.08% | [10.70, 13.61] | 10.68% | 0.0755 | 0.147 | — |

#### Western tropical Sun sign (12) — chance 8.33%, test n = 1809

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 8.33% | [8.33, 8.33] | 1.47% | 1.0000 | — | — |
| AdaFace IR101 | 7.36% | [6.22, 8.61] | 7.25% | 0.9305 | 0.931 | — |
| buffalo_l | 7.53% | [6.37, 8.79] | 7.47% | 0.8961 | 0.931 | — |
| SigLIP2 SO400M | 9.31% | [8.04, 10.66] | 9.35% | 0.0820 | 0.246 | — |
| DINOv2-large | 8.12% | [6.88, 9.39] | 8.07% | 0.6192 | 0.876 | — |
| EVA02-large | 8.00% | [6.75, 9.21] | 8.00% | 0.6817 | 0.876 | — |
| ConvNeXt-V2-large | 8.49% | [7.22, 9.83] | 8.42% | 0.4143 | 0.746 | — |
| First name (top 500) | 8.74% | [7.53, 10.04] | 8.20% | 0.2689 | 0.605 | — |
| Birth year | 9.20% | [7.95, 10.47] | 5.88% | 0.0800 | 0.246 | — |
| Birth year + month (calendar-derived, circular) | 67.10% | [65.08, 69.13] | 66.90% | 0.0005 | 0.004 | — |

#### Sidereal Sun sign, Lahiri (12) — chance 8.33%, test n = 1809

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 8.33% | [8.33, 8.33] | 1.28% | 1.0000 | — | — |
| AdaFace IR101 | 8.91% | [7.49, 10.28] | 8.76% | 0.2044 | 0.460 | — |
| buffalo_l | 8.62% | [7.33, 10.01] | 8.63% | 0.3108 | 0.466 | — |
| SigLIP2 SO400M | 7.97% | [6.73, 9.31] | 7.99% | 0.7241 | 0.815 | — |
| DINOv2-large | 8.99% | [7.64, 10.32] | 8.96% | 0.1434 | 0.430 | — |
| EVA02-large | 8.77% | [7.49, 10.12] | 8.63% | 0.2564 | 0.461 | — |
| ConvNeXt-V2-large | 9.22% | [7.78, 10.58] | 9.08% | 0.0810 | 0.364 | — |
| First name (top 500) | 7.32% | [6.17, 8.49] | 6.90% | 0.9345 | 0.935 | — |
| Birth year | 8.37% | [7.25, 9.47] | 3.70% | 0.4758 | 0.612 | — |
| Birth year + month (calendar-derived, circular) | 56.02% | [53.82, 58.16] | 53.36% | 0.0005 | 0.004 | — |

#### Life Path (9) — chance 11.11%, test n = 1809

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 11.11% | [11.11, 11.11] | 2.37% | 1.0000 | — | — |
| AdaFace IR101 | 11.17% | [9.67, 12.66] | 11.11% | 0.4753 | 0.682 | — |
| buffalo_l | 12.53% | [11.04, 14.07] | 12.43% | 0.0320 | 0.288 | — |
| SigLIP2 SO400M | 11.30% | [9.86, 12.78] | 11.22% | 0.3963 | 0.682 | — |
| DINOv2-large | 11.32% | [9.83, 12.80] | 11.31% | 0.3823 | 0.682 | — |
| EVA02-large | 11.03% | [9.60, 12.48] | 10.89% | 0.5307 | 0.682 | — |
| ConvNeXt-V2-large | 10.36% | [9.03, 11.80] | 10.31% | 0.8416 | 0.842 | — |
| First name (top 500) | 11.66% | [10.26, 13.20] | 11.48% | 0.2279 | 0.682 | — |
| Birth year | 10.78% | [9.45, 12.12] | 7.49% | 0.6842 | 0.770 | — |
| Birth year + month | 11.46% | [9.98, 12.91] | 11.16% | 0.3308 | 0.682 | — |

#### Occupation — chance 5.00%, test n = 1563

| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |
|---|---:|---:|---:|---:|---:|---:|
| Majority class | 5.00% | [5.00, 5.00] | 2.76% | 1.0000 | — | — |
| AdaFace IR101 | 19.43% | [15.53, 23.32] | 11.80% | 0.0005 | 0.001 | — |
| buffalo_l | 20.74% | [16.68, 24.60] | 13.30% | 0.0005 | 0.001 | — |
| SigLIP2 SO400M | 39.51% | [35.33, 43.60] | 26.92% | 0.0005 | 0.001 | — |
| DINOv2-large | 31.59% | [27.31, 35.82] | 20.32% | 0.0005 | 0.001 | — |
| EVA02-large | 33.33% | [29.42, 37.52] | 22.48% | 0.0005 | 0.001 | — |
| ConvNeXt-V2-large | 28.13% | [24.20, 32.19] | 18.79% | 0.0005 | 0.001 | — |
| First name (top 500) | 8.97% | [6.12, 11.98] | 4.28% | 0.0015 | 0.001 | — |
| Birth year | 13.86% | [11.64, 16.27] | 6.45% | 0.0005 | 0.001 | — |
| Birth year + month | 11.69% | [9.53, 14.05] | 6.31% | 0.0005 | 0.001 | — |

The old set is female-only, so there is no gender head and no gender-only occupation baseline.

## 3. Joint multi-head model (new mixed-gender v3)

One shared SigLIP2 ViT-B/16 backbone (vit_base_patch16_siglip_224.v2_webli), fine-tuned end to end on Kaggle (kernel artafather/fb-multihead-joint), with seven linear heads: gender (2), astronomical season hemisphere-aware (4), day-number (9), Western tropical Sun sign (12), sidereal Sun sign (12), Life Path (9), occupation (8). Loss = Σ_h ½·exp(−s_h)·CE_h + ½·s_h (Kendall uncertainty weighting, s_h learned). Gender uses plain cross-entropy; the other heads use class-balanced cross-entropy. 8 epochs; the epoch is chosen by the best mean validation balanced accuracy over the non-gender heads (best epoch 5). Person-level logits are the mean over the person's crops. Learned loss weights ½·exp(−s_h): gender 1.742, season 0.362, daynum 0.260, sun_trop 0.247, sun_sid 0.247, lifepath 0.259, occupation 0.397. Weights are saved as multihead_siglip2.pt outside git.

| Head | Balanced acc. | 95% CI | Accuracy | Macro-F1 | Perm. p | BH q (across heads) | By gender (M / F) | Single-task reference |
|---|---:|---:|---:|---:|---:|---:|---:|---|
| Gender (2) | 98.31% | [97.62, 98.87] | 98.31% | 98.31% | 0.0005 | 0.002 | — | frozen SigLIP2 ViT-B/16 98.62%; frozen SigLIP2 gender run 98.87% |
| Astronomical season, hemisphere-aware (4) | 25.81% | [23.77, 27.83] | 25.63% | 24.73% | 0.2219 | 0.404 | 26.1 / 25.7 | frozen ArcFace (buffalo_l) 27.23% |
| Astronomical season, no flip (4) — secondary | 25.71% | [23.59, 27.83] | — | 24.91% | 0.2419 | — | — | see frozen table |
| Day-number (9) | 11.26% | [9.73, 12.89] | 11.03% | 10.59% | 0.4308 | 0.503 | 11.5 / 11.4 | frozen ArcFace (buffalo_l) 11.00% |
| Western tropical Sun sign (12) | 7.84% | [6.58, 9.14] | 7.89% | 7.05% | 0.7706 | 0.771 | 8.1 / 7.5 | frozen ArcFace (buffalo_l) 10.15% |
| Sidereal Sun sign (12) | 8.80% | [7.50, 10.15] | 8.90% | 8.23% | 0.2309 | 0.404 | 10.0 / 7.6 | frozen ArcFace (buffalo_l) 9.51% |
| Life Path (9) | 11.54% | [10.09, 13.05] | 11.78% | 10.63% | 0.2889 | 0.404 | 13.0 / 10.1 | frozen SigLIP2 ViT-B/16 12.72% |
| Occupation (8) | 56.27% | [52.01, 60.40] | 57.16% | 49.03% | 0.0005 | 0.002 | 49.1 / 54.6 | frozen SigLIP2 ViT-B/16 56.08% |

The no-flip row re-scores the hemisphere-aware season head after mapping its predictions back to the Northern convention for Southern-Hemisphere births (the head was trained on the hemisphere-aware label).

**Occupation head, confusion summary (test).** Rows = true, columns = predicted.

| True \\ Pred | Social Media Star | Actor (TV) | Singer/Rapper | Actor (movie) | Soccer player | Reality star | Model | Football player | n | recall |
|---|---|---|---|---|---|---|---|---|---|---|
| Social Media Star | 411 | 15 | 28 | 4 | 3 | 33 | 30 | 6 | 530 | 77.5% |
| Actor (TV) | 43 | 76 | 30 | 102 | 2 | 13 | 17 | 4 | 287 | 26.5% |
| Singer/Rapper | 41 | 10 | 82 | 15 | 1 | 21 | 13 | 4 | 187 | 43.9% |
| Actor (movie) | 8 | 27 | 21 | 87 | 1 | 2 | 6 | 3 | 155 | 56.1% |
| Soccer player | 3 | 1 | 4 | 1 | 46 | 0 | 0 | 3 | 58 | 79.3% |
| Reality star | 4 | 4 | 5 | 4 | 0 | 15 | 3 | 1 | 36 | 41.7% |
| Model | 9 | 3 | 2 | 2 | 0 | 4 | 15 | 0 | 35 | 42.9% |
| Football player | 2 | 0 | 0 | 0 | 1 | 0 | 0 | 14 | 17 | 82.4% |

## Takeaways

- **Gender** is learned well by the joint model (98.31%), close to the single-task frozen SigLIP2 probe on v3 (98.87%).
- **Occupation** is predictable from faces well above chance and above the gender-only, birth-year and name baselines (joint 56.3%, frozen SigLIP2 56.1%, vs 12.5% chance). It is not explained by gender alone.
- **Date-derived heads** (season, day number, Western and sidereal Sun sign, Life Path): the joint model is at chance on the test set for all of them. Among frozen probes on the new set, ArcFace is slightly above chance for the hemisphere-aware season (27.2%, q 0.037) and the Western Sun sign (10.2%, q 0.022), but the birth-year-only baseline reaches 27.4% on season, and these small effects do not appear on the old female set (all season probes 24.3–26.0%, none significant) or in the fine-tuned joint model. Treat them as not replicated.
- The old-set day-number probes reach 12.2–13.1% vs 11.1% chance (EVA02 p 0.003, q 0.027); the earlier day-number scan already found no confirmed face signal for day number.
