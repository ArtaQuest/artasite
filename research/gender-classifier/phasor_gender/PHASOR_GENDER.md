# Numero-Astrological Phasor Gender Classifier (Wikidata + FamousBirthdays)

## Executive Summary

We exhaustively searched numero-astrological phasor architectures on **2,290,896** stratum-balanced Wikidata people (1,145,448 M / 1,145,448 F, balanced 50/50 within every `birth_year × birth_country` stratum; zero overlap with FamousBirthdays test sets) and evaluated the top 3 birth-date-only finalists **once** on three locked test sets:

1. **`wd_test`** (Wikidata locked test, `n = 96,280`, 48,140 M / 48,140 F)
2. **`test_frozen`** (FamousBirthdays locked test, `n = 1,596`, 798 M / 798 F)
3. **`test_large`** (FamousBirthdays non-photo locked test, `n = 1,264`, 632 M / 632 F)

### Bottom Line
- **Canonical Track B (untuned)** is indistinguishable from random chance on all three locked test sets: `wd_test` AUC = **0.50153** (95% CI `[0.4977, 0.5051]`, `p = 0.208`), `test_frozen` = **0.50937** (`p = 0.237`), `test_large` = **0.49814** (`p = 0.538`).
- **Tuned differentiable Track B (`NL1_trackb_tuned`)** does **not** beat canonical significantly on any locked test: `wd_test` AUC = **0.50191** (95% CI `[0.4983, 0.5053]`, `p = 0.138`), `test_frozen` = **0.51146** (`p = 0.192`), `test_large` = **0.50036** (`p = 0.489`). Because it does not significantly outperform canonical Track B, **we did not port tuned weights to `ArtaCalender` PR #1**.
- **Best birth-date-only architecture (`ENS2_all_best`, 6-member ensemble)** achieves `wd_test` AUC = **0.50645** (effect `+0.00645`, 95% CI `[0.5025, 0.5097]`, permutation `p = 0.0010`, asymptotic `p = 2.61e-4`, **Holm-adjusted `p = 7.84e-4`**; balanced accuracy `50.44%` at threshold 0, `50.51%` with learned scalar offset). On FamousBirthdays it is **not** significant after Holm correction: `test_frozen` = **0.52637** (`p_perm = 0.0295`, **Holm `p = 0.0885`**), `test_large` = **0.50623** (`p_perm = 0.373`).
- **Why `wd_test` is ~0.5065 rather than 0.5000 (Relative Age Effect & cohort × calendar bias):** Even after exact 50/50 balancing within `birth_year × birth_country`, Wikidata has a monotonic birth-month skew — male share drops from **51.22% in January** to **49.14% in December** (and Jan 1 placeholder dates are 51.01% male), consistent with the well-known sports Relative Age Effect in Wikidata's athlete-heavy male biographies. A pure calendar baseline (`B_month_day_only`) reaches **0.50498** on `wd_val` and **0.50277** on `wd_test`. Within-month mean AUC of `ENS2_all_best` drops from `0.50645` to `0.50351`, with the remaining ~`+0.0035` attributable to `birth_year × day_of_year` interactions (captured by outer planets + `doy` in `NL7_lgbm_astro`, since sports RAE is stronger in modern cohorts). In practical terms, **a 0.5065 AUC (~50.5% balanced accuracy) is effectively unusable for individual gender classification** and reflects tiny demographic/calendar artifacts rather than an astrological signal.
- **Name numerology (reported separately — names leak gender):** Chaldean + Pythagorean name-letter sums alone achieve `wd_test` AUC = **0.50505** (`p = 0.0050`) and combined with astro features reach **0.50724** (`p = 0.0010`), but fail to transfer to FamousBirthdays (`0.4944` / `0.4883` on `test_frozen`, `0.4819` / `0.4902` on `test_large`) due to naming-convention differences between global/historical Wikidata and US-heavy FamousBirthdays.

---

## Readout Convention (Fixed Across All Models)

Every model outputs a 2D complex phasor `z = Re + i·Im`:
- **Target quadrants**: Males in **top-right** (`Re > 0, Im > 0`), Females in **bottom-left** (`Re < 0, Im < 0`).
- **Primary scalar score**: diagonal projection `s = (Re + Im) / √2`. Male if `s > 0` (we also report balanced accuracy with one pre-test learned scalar offset `s > t`).
- **Secondary strict-quadrant metrics**: fraction of males in top-right, fraction of females in bottom-left, fraction of all people in the two off-diagonal quadrants.

---

## Datasets & Stratum Balancing

- **Source**: `/workspace/wikidata_people/people.parquet` (5,020,914 cleaned humans with DOB; 3,870,365 M / 1,150,549 F; 3,340,747 with coordinates and IANA timezone).
- **Zero test leakage**: Excluded all 1,434 QIDs overlapping FamousBirthdays `test_frozen` (922) and `test_large` (512).
- **Stratum balancing**: Balanced 50/50 within every `birth_year × birth_country` stratum (eliminating raw birth-year gender skew where raw year AUC was 0.4024 -> balanced year AUC = **0.50000**):
  - `wd_train`: **2,098,336** (1,049,168 M / 1,049,168 F; 500k stratified subsample used for wide/nonlinear architectures)
  - `wd_val`: **96,280** (48,140 M / 48,140 F)
  - `wd_test` (LOCKED): **96,280** (48,140 M / 48,140 F)
- **Birth time**: 09:00 local via `birth_datetime_utc_assumed` when timezone is known (verified 0.0-day max diff vs canonical `ArtaCalender.resolve_birth_time`), 12:00 UTC fallback otherwise.
- **Differentiable Track B**: `phasor_t.py` matches canonical `ArtaCalender` Track B to max abs diff `5.55e-16` (`r6 = 0.3448757916811889`, SHA-256 `ca946636efa2402ff3a37dc20c42cc7ca8388f8c0c9d70015f96bd3dce9c26a1`).

---

## Validation Architecture Search (`wd_val`, n = 96,280)

All 29 variants were tuned and selected strictly on `wd_val` (null SE ≈ 0.00186). Locked test sets were never touched during search.

| Category | Variant | Dim | `n_train` | `wd_val` AUC |
|---|---|---:|---:|---:|
| **Baselines** | `B_year_only` | 14 | 2,098,336 | 0.50000 |
| | `B_country_only` | 61 | 2,098,336 | 0.50000 |
| | `B_year_country` | 75 | 2,098,336 | 0.50000 |
| | `B_month_day_only` (calendar RAE) | 44 | 2,098,336 | 0.50498 |
| **Linear Phasor** | `W00_canon` (Track B, linear head) | 2 | 2,098,336 | 0.50199 |
| | `W01_body` (+ cos/sin 10 bodies) | 22 | 2,098,336 | 0.50432 |
| | `W02_harm4` (+ harmonics k=2..4) | 82 | 2,098,336 | 0.50361 |
| | `W03_aspect` (+ 45 pairwise aspects × k=1..3) | 217 | 2,098,336 | **0.50464** |
| | `W04_signs` (+ 12 tropical zodiac signs) | 337 | 2,098,336 | 0.50461 |
| | `W05_sidereal` (+ Lahiri sidereal & signs) | 517 | 2,098,336 | 0.50297 |
| | `W06_retro_moon_nodes` (+ retro, lunar phase, eclipses) | 541 | 2,098,336 | 0.50286 |
| | `W07_houses` (+ ascendant/houses at 09:00 local) | 674 | 2,098,336 | 0.50296 |
| | `W08_numerology` (+ date numerology: day/month/LP/dom) | 732 | 500,000 | 0.50430 |
| | `W08b_date_num_only` (date numerology only) | 58 | 2,098,336 | 0.50305 |
| | `W10_all_plus_year` (+ birth-year spline) | 746 | 500,000 | 0.50268 |
| **Gravity Models** | `G1_grav_p1` (1/r) | 20 | 2,098,336 | 0.50354 |
| | `G2_grav_p2` (1/r²) | 20 | 2,098,336 | 0.50287 |
| | `G3_grav_p123` (1/r + 1/r² + 1/r³ + canon) | 62 | 2,098,336 | 0.50409 |
| | `G4_grav_p1_convex_nonneg` (learned masses ≥ 0, p=1) | 10 | 500,000 | 0.50204 |
| | `G4_grav_p2_convex_nonneg` (learned masses ≥ 0, p=2) | 10 | 500,000 | 0.50202 |
| **Nonlinear** | `NL1_trackb_tuned` (diff. Track B + offsets) | 27 | 80,000 | 0.50205 |
| | `NL2_body_phasewarp` (complex weights + nonlinear phase warp) | 10 | 500,000 | 0.50027 |
| | `NL3_multiharm_phasor` (multi-harmonic phasor + aspects) | 10 | 500,000 | 0.50431 |
| | `NL4_region_rotations` (per-continent complex rotations) | 217 | 500,000 | 0.50407 |
| | `NL5_mlp_phasor` (MLP [128, 64] -> 2D phasor) | 311 | 500,000 | **0.50512** |
| | `NL6_fourier_rff` (512 Random Fourier Features GP) | 512 | 500,000 | 0.50318 |
| | `NL7_lgbm_astro` (LightGBM over astro + date) | 57 | 500,000 | 0.50501 |
| | `NL8_lgbm_astro_year_cty` (+ year & country) | 59 | 500,000 | 0.50593 |
| **Ensembles** | `ENS1_top_linear` (5 linear/gravity members) | 5 | 500k–2.1M | 0.50773 |
| | `ENS2_all_best` (NL5, NL7, W03, W04, NL3, W08) | 6 | 500k–2.1M | **0.50912** |
| **Name Num (SEPARATE)** | `N1_name_num_only_LEAK` (Chaldean + Pythagorean) | 20 | 2,098,336 | 0.50334 |
| *(names leak gender)* | `W09_with_name_num_LEAK` (W08 + name numerology) | 752 | 500,000 | 0.50631 |

### Shuffled-Label Control (`wd_val`, exact same search budget)
Shuffling labels within `wd_train + wd_val` and repeating the exact same training/early-stopping/ensembling pipeline yielded single-model AUCs of `0.50141–0.50357` and a shuffled `ENS2_all_best` AUC of **0.50357**, quantifying **+0.0036 of pure validation winner's curse**.

---

## Locked Test Results (Single Pass)

### 1. Wikidata Locked Test (`wd_test`, n = 96,280)

| Model | AUC | Effect | 95% Bootstrap CI | `p_perm` | Holm `p` (3 finalists) | BAcc (thr=0 / offset) | Within-Month AUC | Strict Quad (TR M / BL F / Off-diag) |
|---|---:|---:|---|---:|---:|---|---:|---|
| `Canonical_TrackB` (ref) | 0.50153 | +0.00153 | [0.49772, 0.50510] | 0.2078 | — | 50.09% / 50.11% | 0.50151 | 24.4% / 25.7% / 49.9% |
| `NL1_trackb_tuned` (ref) | 0.50191 | +0.00191 | [0.49833, 0.50534] | 0.1379 | — | 50.16% / 50.18% | 0.50193 | 45.5% / 10.6% / 43.9% |
| **`ENS2_all_best` (Finalist 1)** | **0.50645** | **+0.00645** | **[0.50252, 0.50972]** | **0.0010** | **7.84e-4** | **50.44% / 50.51%** | **0.50351** | 33.6% / 19.5% / 47.6% |
| **`NL5_mlp_phasor` (Finalist 2)** | **0.50370** | +0.00370 | [0.50013, 0.50723] | 0.0280 | **0.0466** | 50.28% / 50.11% | 0.50263 | 64.1% / 32.4% / 4.1% |
| **`W03_aspect` (Finalist 3)** | **0.50272** | +0.00272 | [0.49924, 0.50644] | 0.0679 | 0.0717 | 50.26% / 50.30% | 0.50190 | 46.1% / 51.2% / 3.2% |
| `B_year_only` (baseline) | 0.50000 | 0.00000 | [0.49644, 0.50371] | 0.5085 | — | 50.00% / 50.00% | 0.50024 | — |
| `B_country_only` (baseline) | 0.50000 | 0.00000 | [0.49646, 0.50346] | 0.4925 | — | 50.00% / 50.00% | 0.49991 | — |
| `B_year_country` (baseline) | 0.50000 | 0.00000 | [0.49643, 0.50387] | 0.4675 | — | 50.00% / 50.00% | 0.50000 | — |
| `B_month_day_only` (RAE) | 0.50277 | +0.00277 | [0.49916, 0.50615] | 0.0709 | — | 50.23% / 50.23% | 0.49946 | — |
| *`N1_name_num_only_LEAK` (sep)* | *0.50505* | *+0.00505* | *[0.50137, 0.50873]* | *0.0050* | — | — | *0.50490* | — |
| *`W09_with_name_num_LEAK` (sep)* | *0.50724* | *+0.00724* | *[0.50349, 0.51081]* | *0.0010* | — | — | *0.50613* | — |

### 2. FamousBirthdays Locked Tests (`test_frozen` n = 1,596; `test_large` n = 1,264)

| Model | `test_frozen` AUC (95% CI) | `p_perm` (Holm) | `test_large` AUC (95% CI) | `p_perm` (Holm) |
|---|---:|---:|---:|---:|
| `Canonical_TrackB` | 0.50937 [0.4811, 0.5384] | 0.2374 | 0.49814 [0.4663, 0.5302] | 0.5382 |
| `NL1_trackb_tuned` | 0.51146 [0.4830, 0.5402] | 0.1924 | 0.50036 [0.4672, 0.5329] | 0.4888 |
| `ENS2_all_best` (F1) | 0.52637 [0.4979, 0.5558] | 0.0295 (0.0885) | 0.50623 [0.4750, 0.5392] | 0.3728 (0.8142) |
| `NL5_mlp_phasor` (F2) | 0.52542 [0.4971, 0.5538] | 0.0385 (0.0885) | 0.49653 [0.4652, 0.5301] | 0.5877 (0.8142) |
| `W03_aspect` (F3) | 0.48656 [0.4588, 0.5155] | 0.8226 (0.8226) | 0.51014 [0.4792, 0.5415] | 0.2714 (0.8142) |
| `B_month_day_only` | 0.50250 [0.4735, 0.5302] | 0.4263 | 0.49642 [0.4655, 0.5273] | 0.6127 |
| *`N1_name_num_only_LEAK` (sep)* | *0.49435 [0.4673, 0.5227]* | *0.6497* | *0.48187 [0.4507, 0.5151]* | *0.8671* |
| *`W09_with_name_num_LEAK` (sep)* | *0.48826 [0.4607, 0.5175]* | *0.7951* | *0.49015 [0.4572, 0.5211]* | *0.7286* |

---

## Numerology Class Fidelity & Body Multipliers

- **Day-number class fidelity (`wd_test`)**:
  - `Canonical_TrackB`: **99.998%** (`r6 = 0.3449`, RMS radius `0.8086`)
  - `NL1_trackb_tuned`: **99.998%** (`r6 = 0.3351`, RMS radius `0.5442`) — preserves the 9-class numerology structure by shrinking planetary perturbations, but gains only `+0.00038` AUC (`p = 0.138`).
  - `ENS2_all_best` / `NL5_mlp_phasor` / `W03_aspect`: **10.0%–11.1%** (chance = 11.1%; completely destroys Track B's 9-class numerology geometry).
- **Plots**:
  - `plots/phasor_2d_gender_test.png` — 2D phasor scatter colored by gender on `wd_test` (Canonical Track B vs `NL1_trackb_tuned` vs `ENS2_all_best`).
  - `plots/body_multipliers_vs_canonical.png` — Learned vs canonical Track B body multipliers.

---

## Reproducibility

- Full validation log: `variants_log.csv`
- Full locked-test JSON (with CIs, permutation & Holm p-values, quadrant metrics, numerology distortion, shuffled control): `final_locked_eval.json`
- Tuned Track B weights (with SHA-256): `tuned_trackb_weights.json`
- Scripts: `phasor_t.py`, `wd_design.py`, `wd_arch_part1.py`, `wd_arch_part2.py`, `wd_part3_ens_ctrl.py`, `wd_shuffled_ctrl.py`, `final_locked_eval.py`
