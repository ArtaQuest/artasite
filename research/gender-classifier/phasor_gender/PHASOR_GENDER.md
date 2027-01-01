# Numero-Astrological Phasor Gender Classifier

## Project Rules

1. **Ignore looking for explanations — 100% of focus is on maximizing accuracy.** Do not spend effort on attribution, confound analysis, or interpretability narratives; optimize validation AUC and balanced accuracy.
2. **Primary Architecture Spec (V2)**:
   - **Input**: 2,242 **100% continuous** astro-numerology features (`FEATURES.md`, `astro_features.py`), zero one-hot/binary encodings, covering all 20 astrological points, tropical + sidereal Lahiri harmonics, smooth signs/decans/nakshatras/padas/lunar mansions, Placidus + whole-sign houses, continuous dignities, speeds/retrograde/declination/OOB/combustion/cazimi, element/modality/hemisphere/chart ruler/dispositor chains, Moon phase/VOC/eclipses, all major + minor aspects with orb-weighted strengths & applying/separating, parallels/contraparallels, all 7 continuous aspect patterns, continuous date numerology, Track B canonical, calendar, and birth place + leak-free 5-fold OOF target encodings.
   - **Model**: Plain single-hidden-layer MLP `2242 -> H -> 1` (nonlinear hidden layer of `H` units, sigmoid output for gender `male = 1`).
   - **Width Sweep**: Sweep `H in {2, 4, 8, 16, 32, 64, 128, 256}` on the full 2,014,682-row training set (`wd_train2`), selecting on `wd_val`. For `H = 2`, the 2D hidden layer `(h1, h2)` is the phasor plane with diagonal readout `s = (h1 + h2) / √2` (males top-right, females bottom-left) and 2D activation scatter plot.
3. **Broader Accuracy Push (V2)**: Full-2.014M 5-fold LightGBM, XGBoost, CatBoost (native categoricals), Deep ResNet-MLP with entity embeddings, and OOF meta-learner stacking; iterate until `wd_val` AUC gains stall (< 0.001 over 3 consecutive rounds).
4. **Locked Evaluation Discipline**: New locked holdout `wd_holdout2` (99,202, exact 50/50 within `birth_year × birth_country`) carved out of `wd_train`, plus `wd_test` (96,280), `fb_test_frozen` (1,596), and `fb_test_large` (1,264), evaluated once at the end. Name numerology is reported strictly separately.

---

## V2 Status (In Progress)

- **Dataset (`v2_base.npz`)**: Built (2,309,304 total rows: `wd_train2` = 2,014,682 including FamousBirthdays train+val; `wd_val` = 96,280; locked `wd_holdout2` = 99,202; locked `wd_test` = 96,280; locked `fb_test_frozen` = 1,596; locked `fb_test_large` = 1,264).
- **2,242 Continuous Features**: Implemented and verified (`astro_features.py`, `FEATURES.md`; 0 NaNs, 0 Infs).
- **Running Now**:
  - Kaggle GPU (`arash0ash`): Single-hidden-layer MLP sweep `2242 -> H -> 1` for `H in {2, 4, 8, 16, 32, 64, 128, 256}` + 5-fold OOF at optimal `H`.
  - Kaggle GPU (`ashranet`): 5-fold Deep ResNet-MLP + Entity Embeddings -> 2D phasor + 5-fold GPU CatBoost with native categoricals.
  - Local box: 5-fold LightGBM (`num_leaves=127`, `num_leaves=255 extra_trees`) + 5-fold XGBoost (`hist, max_depth=8`).

---

## V1 Baseline Results (Archived)

On the earlier V1 birth-date-only search (without birthplace/city/coordinates or the 2,242 continuous astro feature set):
- `wd_val` (n = 96,280): `Canonical_TrackB` = 0.50199, `W03_aspect` = 0.50464, `NL5_mlp_phasor` = 0.50512, `ENS2_all_best` = 0.50912; shuffled-label control `ENS2_all_best` = 0.50357.
- `wd_test` (n = 96,280): `Canonical_TrackB` = 0.50153, `NL1_trackb_tuned` = 0.50191, `W03_aspect` = 0.50272, `NL5_mlp_phasor` = 0.50370, `ENS2_all_best` = 0.50645 (95% CI `[0.50252, 0.50972]`, Holm `p = 7.84e-4`, BAcc = 50.51%).
- FamousBirthdays locked tests: `ENS2_all_best` = 0.52637 on `test_frozen` (n = 1,596), 0.50623 on `test_large` (n = 1,264).
- Name numerology (separate): `N1_name_num_only_LEAK` = 0.50505 on `wd_test`, `W09_with_name_num_LEAK` = 0.50724 on `wd_test`.
- Full V1 metrics and logs are preserved in `variants_log.csv` and `final_locked_eval.json`.

---

## Appendix (Out of Scope)

Earlier exploratory attribution/interpretation notes (such as calendar-month breakdowns or day-number fidelity commentary) are out of scope under the standing project rule above and are not part of the V2 optimization loop.
