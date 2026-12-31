# Day-number scan and season of birth

Both analyses use the same cleaned dataset of **25,175 people**: 21,528 train, 1,838 validation and 1,809 test. Photo features are per-person centroids over the 98,302 retained images. Only aggregate results are stored here.

## 1. Day-number scan

Target: class = 1 + ((day of month − 1) mod 9), nine classes. Chance balanced accuracy is 11.1%. Discovery used the training split; held-out evaluation combined validation and test (3,647 people).

### Ranked probes

Probes are ranked by training permutation p-value. BH q covers all 23 discovery probes. Categories with fewer than 30 training people were pooled into "other". Plain Cramér's V is inflated when a probe has many categories, especially in the smaller held-out set, so the bias-corrected value is also shown.

| Rank | Probe | Train Cramér's V | Train V, bias-corrected | Train p | Train BH q | Held-out V | Held-out V, bias-corrected | Held-out p |
|---:|---|---:|---:|---:|---:|---:|---:|---:|
| 1 | holiday birth | 0.1232 | 0.1217 | 0.0005 | 0.0057 | 0.1341 | 0.1257 | 0.0002 |
| 2 | zodiac sign | 0.0408 | 0.0340 | 0.0005 | 0.0057 | 0.0706 | 0.0444 | 0.0002 |
| 3 | birth country | 0.0568 | 0.0221 | 0.0035 | 0.0259 | 0.1246 | 0.0000 | 0.7386 |
| 4 | birth month | 0.0271 | 0.0149 | 0.0045 | 0.0259 | 0.0592 | 0.0220 | 0.1440 |
| 5 | Image: DINOv2-large | 0.0232 | 0.0129 | 0.0995 | 0.4577 | 0.0368 | — | 0.3796 |
| 6 | Image: EVA02-large | 0.0211 | 0.0085 | 0.1443 | 0.5531 | 0.0409 | — | — |
| 7 | profession family | 0.0239 | 0.0076 | 0.2259 | 0.7422 | 0.0520 | 0.0000 | 0.7631 |
| 8 | Image: SigLIP2 SO400M | 0.0191 | 0.0000 | 0.2935 | 0.7805 | 0.0452 | — | — |
| 9 | name initial | 0.0333 | 0.0065 | 0.3303 | 0.7805 | 0.0740 | 0.0000 | 0.9130 |
| 10 | Face: AdaFace IR101 | 0.0193 | 0.0017 | 0.3980 | 0.7805 | 0.0399 | — | — |
| 11 | name length | 0.0194 | 0.0024 | 0.4423 | 0.7805 | 0.0434 | 0.0000 | 0.7596 |
| 12 | Face: buffalo_l | 0.0189 | 0.0000 | 0.4428 | 0.7805 | 0.0490 | — | — |
| 13 | name numerology | 0.0195 | 0.0029 | 0.4548 | 0.7805 | 0.0503 | 0.0184 | 0.1834 |
| 14 | first name top500 | 0.0935 | 0.0000 | 0.5212 | 0.7805 | 0.2280 | 0.0208 | 0.4033 |
| 15 | profession | 0.0519 | 0.0000 | 0.5997 | 0.7805 | 0.1229 | 0.0000 | 0.8531 |
| 16 | name frequency bin | 0.0178 | 0.0000 | 0.6137 | 0.7805 | 0.0380 | 0.0000 | 0.8526 |
| 17 | moon phase | 0.0186 | 0.0000 | 0.6302 | 0.7805 | 0.0410 | 0.0000 | 0.9045 |
| 18 | name last letter | 0.0247 | 0.0000 | 0.6642 | 0.7805 | 0.0543 | 0.0000 | 0.9715 |
| 19 | weekday | 0.0182 | 0.0000 | 0.6667 | 0.7805 | 0.0479 | 0.0099 | 0.3918 |
| 20 | birth decade | 0.0218 | 0.0000 | 0.6787 | 0.7805 | 0.0475 | 0.0000 | 0.8791 |
| 21 | weekend vs weekday | 0.0158 | 0.0000 | 0.7211 | 0.7898 | 0.0489 | 0.0142 | 0.3648 |
| 22 | Image: ConvNeXt-V2-large | 0.0196 | 0.0035 | 0.8010 | 0.8374 | 0.0453 | — | — |
| 23 | name vowel count | 0.0147 | 0.0000 | 0.9845 | 0.9845 | 0.0416 | 0.0000 | 0.8506 |

Categorical tests use 2,000 permutations, or 4,000 for held-out confirmation of the top categorical probes. Embedding discovery uses 200 permutations. The smallest attainable permutation p-values are therefore 0.0005, 0.00025 and 0.0050 respectively. Asymptotic training p-values are 8.8e-66 for holiday birth and 6.8e-23 for zodiac sign. For embeddings, V compares predicted and true classes.

### Confirmation of the top five

| Probe | Held-out p | BH q among the five | Result |
|---|---:|---:|---|
| holiday birth | 0.0002 | 0.0006 | Confirmed, but circular (calendar-derived) |
| zodiac sign | 0.0002 | 0.0006 | Confirmed, but circular (calendar-derived) |
| birth country | 0.7386 | 0.7386 | Did not replicate |
| birth month | 0.1440 | 0.2399 | Did not replicate |
| Image: DINOv2-large | 0.3796 | 0.4745 | Did not replicate |

Birth country and birth month were significant on train (BH q = 0.026 for both) but did not replicate on held-out people (p = 0.7386 and 0.1440). Country's held-out bias-corrected V is zero. Among all 17 categorical probes tested on held-out data, only holiday birth and zodiac sign have BH q < 0.05.

### Face and image embeddings

Each embedding was standardized and reduced to 128 principal components fitted on the training portion of each split, followed by class-balanced ridge regression. The ridge penalty was chosen by training cross-validation. Intervals are stratified bootstrap 95% confidence intervals from 2,000 resamples.

| Embedding | Train CV balanced accuracy [95% CI] | Permuted-label mean | Train p | Train BH q | Held-out balanced accuracy [95% CI] |
|---|---:|---:|---:|---:|---:|
| Face: buffalo_l | 11.2% [10.7%, 11.6%] | 11.1% | 0.4428 | 0.7805 | 11.4% [10.4%, 12.5%] |
| Face: AdaFace IR101 | 11.2% [10.7%, 11.6%] | 11.1% | 0.3980 | 0.7805 | 11.1% [10.1%, 12.1%] |
| Image: SigLIP2 SO400M | 11.3% [10.9%, 11.7%] | 11.2% | 0.2935 | 0.7805 | 11.2% [10.2%, 12.1%] |
| Image: DINOv2-large | 11.4% [11.0%, 11.9%] | 11.1% | 0.0995 | 0.4577 | 11.3% [10.3%, 12.3%] |
| Image: EVA02-large | 11.5% [11.0%, 11.9%] | 11.2% | 0.1443 | 0.5531 | 11.1% [10.1%, 12.1%] |
| Image: ConvNeXt-V2-large | 11.0% [10.6%, 11.4%] | 11.2% | 0.8010 | 0.8374 | 11.6% [10.6%, 12.7%] |

All six held-out scores are between 11.1% and 11.6%, and every held-out confidence interval includes 11.1%. DINOv2, the embedding selected for confirmation, has held-out permutation p = 0.3796. DINOv2 and EVA02 have training bootstrap intervals slightly above 11.1%, but neither is significant by the training permutation test, and neither shows a held-out signal.

### Why holiday birth and zodiac sign are circular

The day-number class, holiday flag and zodiac sign are all computed from the same birth date. Across the 13,737 distinct birth dates in the data, no date has conflicting values for any of these quantities. The month and day alone fix both the day-number class and the zodiac sign; the only holiday variation within a month and day comes from Easter.

- **Holidays.** The flag covers twelve fixed dates plus Easter Saturday, Easter Sunday and Easter Monday. Each fixed holiday always falls in one day-number class: 1 January is class 1, 25 December is class 7, and 4 July, 31 October and 31 December are class 4. No fixed holiday is class 3 or class 9.
- **Zodiac.** Each sign runs from roughly the 20th of one month to around the 20th of the next. Because the boundaries differ and the day-number classes cover unequal numbers of days, the day-number distribution differs slightly between signs. The scan uses fixed conventional zodiac boundaries, which agree with the Sun's position at 09:00 for 98.8% of people.

The same tests were run on dates unrelated to individual people: every date from 1917 to 2020, and 30 artificial datasets per split in which each birthday was replaced by a random day in the same month and year. Both the attribute and the class were recomputed from each artificial date.

| Probe | Actual train V | Actual held-out V | Synthetic calendar V | Simulated train V, mean [range] | Simulated held-out V, mean [range] |
|---|---:|---:|---:|---:|---:|
| holiday birth | 0.1232 | 0.1341 | 0.1174 | 0.1176 [0.1070, 0.1296] | 0.1233 [0.0974, 0.1609] |
| zodiac sign | 0.0408 | 0.0706 | 0.0299 | 0.0377 [0.0344, 0.0408] | 0.0618 [0.0550, 0.0693] |

| Day-number class | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Holiday births, train | 18.3% | 9.1% | 2.5% | 22.8% | 16.4% | 7.2% | 8.0% | 14.4% | 1.2% |
| Holiday births, held-out | 15.0% | 7.9% | 0.7% | 24.3% | 18.6% | 5.7% | 10.7% | 15.0% | 2.1% |
| Holiday dates, synthetic calendar | 15.9% | 9.8% | 3.3% | 22.9% | 14.7% | 8.6% | 8.6% | 14.9% | 1.4% |
| Non-holiday births, train | 14.3% | 13.1% | 13.5% | 10.7% | 9.8% | 9.6% | 9.4% | 9.5% | 10.2% |

Artificial dates reproduce associations of a similar size: 60 of 60 simulated training tests and 44 of 60 simulated held-out tests were significant at p < 0.05. Zodiac is the weaker association, and the smaller held-out sample detects it in 14 of 30 simulations. Computing zodiac from the actual solar longitude preserves the association (train V = 0.0362; held-out V = 0.0687, p = 0.0006). These confirmed results are properties of the calendar and say nothing independent about the people.

### Power

Minimum detectable Cramér's V at 80% power and α = 0.05, calculated with the non-central chi-square distribution. A binary attribute against nine classes has 8 degrees of freedom; a nine-category attribute has 64. The original summary power values used 1 and 8 degrees of freedom and were over-optimistic. They are corrected in `results.json` and `day_number_scan.py`; the per-probe values were already correct.

| Dataset | n | Binary attribute | 9-category attribute | 12-category attribute | 9-category attribute, α = 0.05/23 |
|---|---:|---:|---:|---:|---:|
| Original dataset | 32,049 | 0.0217 | 0.0114 | 0.0122 | 0.0143 |
| Cleaned, all | 25,175 | 0.0244 | 0.0129 | 0.0138 | 0.0162 |
| Cleaned train | 21,528 | 0.0264 | 0.0139 | 0.0149 | 0.0175 |
| Cleaned validation + test | 3,647 | 0.0642 | 0.0339 | 0.0363 | 0.0425 |

Across individual categorical probes, the minimum detectable V ranges from 0.0139 to 0.0287 on train and from 0.0339 to 0.0698 on held-out data. A normal approximation puts the smallest detectable balanced accuracy at about 12.4% for day number on held-out data and 27.5% for four-way season on test data (one-sided α = 0.05, 80% power). Very weak associations are detectable, but effects below these thresholds cannot be ruled out.

### Day-of-month heaping

Expected counts assume a uniform day within each person's birth month and year. The table shows the four most over-represented days and the two most under-represented days.

| Day | Day-number class | Observed | Expected | Observed / expected | z, all cleaned | z, train | z, held-out |
|---:|---:|---:|---:|---:|---:|---:|---:|
| 19 | 1 | 899 | 827.2 | 1.087 | +2.50 | +3.03 | -0.80 |
| 18 | 9 | 898 | 827.2 | 1.086 | +2.46 | +1.00 | +4.04 |
| 10 | 1 | 896 | 827.2 | 1.083 | +2.39 | +3.22 | -1.53 |
| 14 | 5 | 882 | 827.2 | 1.066 | +1.91 | +1.41 | +1.57 |
| 13 | 4 | 759 | 827.2 | 0.918 | -2.37 | -2.27 | -0.71 |
| 7 | 7 | 767 | 827.2 | 0.927 | -2.09 | -2.35 | +0.20 |

Days 19, 18 and 10 are about 8–9% above expectation (z ≈ 2.4–2.5); day 14 is weaker (z = 1.91). No individual day remains significant after Bonferroni correction across 31 days.

| Dataset | n | χ² (30 df) | p |
|---|---:|---:|---:|
| Cleaned, all | 25,175 | 58.11 | 0.0015 |
| Cleaned train | 21,528 | 67.72 | 9.7e-05 |
| Cleaned validation + test | 3,647 | 99.61 | 2.1e-09 |
| Original dataset | 32,049 | 51.06 | 0.0096 |

Overall day counts differ from a uniform calendar, but the particular days do not agree between splits: the correlation between training and held-out day z-scores is -0.25. There is little evidence of a preference for round dates: day 1 has z = +0.52, day 15 has z = +1.28, and days 5, 10, 15, 20, 25 and 30 combined have z = +1.98.

The nine day-number classes also differ from calendar expectation (χ² = 26.71, 8 df, p = 0.0008). The splits have different class distributions: training class 1 has 3,105 people (14.4%), versus 9.4% for the smallest training class, while validation and test classes are each close to 11%. The existing splits were retained.

## 2. Season of birth (astrological)

The primary season comes from the Sun's tropical ecliptic longitude at 09:00 local civil time on the birth date, using the phasor ephemeris. The boundaries are each year's equinoxes and solstices. There is no hemisphere flip.

| Season | Sun longitude | Signs | People | Test people |
|---|---|---|---:|---:|
| Spring | 0°–90° | Aries–Gemini | 6,391 | 450 |
| Summer | 90°–180° | Cancer–Virgo | 6,627 | 503 |
| Autumn | 180°–270° | Libra–Sagittarius | 6,168 | 422 |
| Winter | 270°–360° | Capricorn–Pisces | 5,989 | 434 |

24,900 people used 09:00 civil time; the 275 whose birthplace could not be geocoded used fallback time 09:00 at longitude 0. Meteorological seasons (December–February winter, March–May spring, June–August summer, September–November autumn), also without a hemisphere flip, agree with astrological seasons for 77.1% of people.

### Fitting methods

All models are class-balanced multinomial logistic regressions, refitted on train + validation after selecting C, and evaluated on the 1,809 test people. Chance is 25%. Names use the 500 most frequent first names in train plus an other-names column; birth year uses a cubic spline. Confidence intervals are 2,000-resample stratified bootstrap intervals. Permutation tests shuffle test labels while keeping predictions fixed.

- **buffalo_l and AdaFace (original method):** 128 PCA components fitted on train; C selected from 0.001, 0.01, 0.1, 1 and 10 by five-fold training cross-validation; lbfgs with up to 5,000 iterations; 2,000 permutations. The shuffled-label control repeated the full pipeline 20 times. These are the results retained from the initial run. Because that run saved its detailed output only at the end, each selected final model was refitted once to recover the confidence interval, macro-F1 and confusion matrix. Both refits exactly reproduced the logged test accuracy.
- **All remaining predictors and the meteorological comparison (lighter method):** the initial run was stopped during SigLIP2, after more than 40 minutes on that predictor. Image embeddings were reduced to 256 PCA components fitted on train only. C was selected from 0.001, 0.01, 0.1 and 1 using the single train/validation split, without cross-validation. lbfgs was limited to 300 iterations, and each test used 1,000 permutations. One shuffled-label control per predictor repeated the same lighter pipeline, including C selection, with labels permuted within each split.

Of the 82 fits in this completion run, 0 reached the iteration limit without converging. Scores from the two methods are not strictly identical in setup and should be compared with that in mind.

| Target | Predictor | Method | C | Test balanced accuracy [95% CI] | Macro-F1 | Permutation p | BH q | Shuffled control |
|---|---|---|---:|---:|---:|---:|---:|---:|
| Astrological | Face: buffalo_l | Original CV | 0.001 | 26.0% [23.9%, 28.0%] | 0.258 | 0.1624 | 0.3821 | 24.8% |
| Astrological | Face: AdaFace IR101 | Original CV | 0.1 | 26.4% [24.3%, 28.4%] | 0.262 | 0.0730 | 0.3821 | 25.1% |
| Astrological | Image: SigLIP2 SO400M | Lighter | 0.001 | 26.0% [24.0%, 28.0%] | 0.259 | 0.1688 | 0.3821 | 26.0% |
| Astrological | Image: DINOv2-large | Lighter | 0.001 | 24.2% [22.1%, 26.2%] | 0.242 | 0.7832 | 0.8462 | 25.5% |
| Astrological | Image: EVA02-large | Lighter | 0.001 | 25.6% [23.7%, 27.6%] | 0.256 | 0.2777 | 0.4999 | 25.5% |
| Astrological | Image: ConvNeXt-V2-large | Lighter | 0.001 | 26.0% [23.9%, 28.0%] | 0.260 | 0.1698 | 0.3821 | 25.5% |
| Astrological | First name (top 500) | Lighter | 0.001 | 24.7% [22.7%, 26.9%] | 0.246 | 0.6024 | 0.8462 | 25.2% |
| Astrological | Name + birth year | Lighter | 0.01 | 24.4% [22.5%, 26.4%] | 0.241 | 0.7433 | 0.8462 | 25.4% |
| Astrological | Birth year alone | Lighter | 1 | 24.1% [22.3%, 26.1%] | 0.215 | 0.8462 | 0.8462 | 25.6% |
| Meteorological (comparison) | Name + birth year | Lighter | 0.001 | 24.2% [22.2%, 26.1%] | 0.241 | 0.7912 | — | 25.4% |

BH q adjusts across the 9 astrological predictors. The meteorological comparison uses Name + birth year, selected because it had the highest validation balanced accuracy among the lighter astrological fits. Its C was then selected separately for the meteorological target using validation data.

### Confusion matrices

Rows are true seasons and columns are predicted seasons.

**Astrological: Face: buffalo_l**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 111 | 114 | 109 | 116 |
| Summer | 123 | 121 | 123 | 136 |
| Autumn | 105 | 97 | 108 | 112 |
| Winter | 98 | 97 | 111 | 128 |

**Astrological: Face: AdaFace IR101**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 114 | 113 | 107 | 116 |
| Summer | 127 | 109 | 116 | 151 |
| Autumn | 89 | 96 | 112 | 125 |
| Winter | 90 | 109 | 96 | 139 |

**Astrological: Image: SigLIP2 SO400M**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 112 | 109 | 102 | 127 |
| Summer | 127 | 135 | 111 | 130 |
| Autumn | 106 | 107 | 109 | 100 |
| Winter | 110 | 107 | 103 | 114 |

**Astrological: Image: DINOv2-large**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 110 | 112 | 101 | 127 |
| Summer | 125 | 123 | 114 | 141 |
| Autumn | 118 | 87 | 101 | 116 |
| Winter | 104 | 105 | 121 | 104 |

**Astrological: Image: EVA02-large**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 132 | 110 | 118 | 90 |
| Summer | 120 | 127 | 137 | 119 |
| Autumn | 132 | 95 | 92 | 103 |
| Winter | 97 | 110 | 114 | 113 |

**Astrological: Image: ConvNeXt-V2-large**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 111 | 107 | 110 | 122 |
| Summer | 122 | 141 | 123 | 117 |
| Autumn | 116 | 106 | 100 | 100 |
| Winter | 120 | 99 | 96 | 119 |

**Astrological: First name (top 500)**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 96 | 99 | 123 | 132 |
| Summer | 110 | 121 | 147 | 125 |
| Autumn | 103 | 96 | 122 | 101 |
| Winter | 111 | 109 | 107 | 107 |

**Astrological: Name + birth year**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 97 | 96 | 150 | 107 |
| Summer | 115 | 117 | 167 | 104 |
| Autumn | 110 | 99 | 137 | 76 |
| Winter | 116 | 98 | 132 | 88 |

**Astrological: Birth year alone**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 37 | 119 | 242 | 52 |
| Summer | 50 | 148 | 241 | 64 |
| Autumn | 38 | 126 | 202 | 56 |
| Winter | 37 | 142 | 207 | 48 |

**Meteorological: Name + birth year**

| True \ predicted | Spring | Summer | Autumn | Winter |
|---|---:|---:|---:|---:|
| Spring | 100 | 118 | 101 | 133 |
| Summer | 103 | 145 | 99 | 124 |
| Autumn | 107 | 127 | 90 | 109 |
| Winter | 118 | 128 | 102 | 105 |

### Season and metadata

Chi-square tests of astrological season against profession, birth country and birth decade. Categories with fewer than 30 training people were pooled. BH q covers the nine tests below.

| Attribute | Split | n | Categories | χ² | df | Cramér's V | Permutation p | BH q |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| profession | All cleaned | 25,175 | 60 | 188.4 | 177 | 0.0499 | 0.2498 | 0.4496 |
| profession | Train | 21,528 | 60 | 171.1 | 177 | 0.0515 | 0.5894 | 0.6631 |
| profession | Validation + test | 3,647 | 60 | 218.9 | 177 | 0.1414 | 0.0110 | 0.0989 |
| birth country | All cleaned | 25,175 | 60 | 173.1 | 177 | 0.0479 | 0.5514 | 0.6631 |
| birth country | Train | 21,528 | 60 | 163.7 | 177 | 0.0503 | 0.7712 | 0.7712 |
| birth country | Validation + test | 3,647 | 60 | 189.6 | 177 | 0.1317 | 0.2478 | 0.4496 |
| birth decade | All cleaned | 25,175 | 12 | 38.7 | 33 | 0.0226 | 0.2118 | 0.4496 |
| birth decade | Train | 21,528 | 12 | 49.3 | 33 | 0.0276 | 0.0360 | 0.1618 |
| birth decade | Validation + test | 3,647 | 11 | 31.1 | 30 | 0.0533 | 0.3976 | 0.5964 |

## Conclusion

**Day number.** No tested attribute independent of the calendar predicts the day-number class on held-out people. The six face and image embeddings score 11.1%–11.6% against 11.1% chance. Holiday birth and zodiac sign replicate only because they are derived from the same birth date as the target. The training associations with birth country and month did not replicate.

**Season of birth.** Astrological four-way test accuracy ranges from 24.1% to 26.4%, against 25% chance. The highest is Face: AdaFace IR101 at 26.4% [24.3%, 28.4%] (p = 0.0730). No predictor is significantly above chance at p < 0.05. The meteorological comparison (Name + birth year) scores 24.2% [22.2%, 26.1%], p = 0.7912. None of the metadata associations with astrological season is significant after correction.

The test split had already been used in earlier experiments on this project, so these are not results from a completely untouched evaluation.

## Files

- `day_number_scan.py` → `results.json`: day-number scan
- `verify_calendar_circularity.py` → `calendar_verification.json`: calendar circularity checks and detailed power calculations
- `season_of_birth.py` → `season_results.json`: season-of-birth analysis, including all confusion matrices
- `write_report.py` → `REPORT.md`

The scripts read local data from `/workspace/cp_work/`; that data and the cached embeddings are not part of the repository.
