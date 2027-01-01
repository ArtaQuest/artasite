# Phasor Gender Search — STATUS

## Project Rules
- **Ignore looking for explanations — 100% of focus is on maximizing accuracy.**
- **Primary architecture**: Plain single-hidden-layer MLP `2242 (100% continuous astro-numerology features) -> H -> 1`, sweeping `H in {2, 4, 8, 16, 32, 64, 128, 256}` on full `wd_train2` (2,014,682 rows). For `H = 2`, report both sigmoid head and diagonal readout `s = (h1 + h2)/√2` (males top-right, females bottom-left) + 2D scatter plot.
- **Broader push**: Full-2.014M 5-fold LightGBM, XGBoost, CatBoost, Deep ResNet-MLP + embeddings, and OOF meta-learner stacking; iterate until `wd_val` AUC gains stall (< 0.001 over 3 consecutive rounds).
- **Locked evaluation**: Evaluate finalists once on `wd_holdout2` (99,202), `wd_test` (96,280), `fb_test_frozen` (1,596), and `fb_test_large` (1,264). Name numerology reported separately.

## Current Progress (V2)
- [x] V1 search, shuffled control, and locked eval archived (`final_locked_eval.json`).
- [x] V2 dataset built (`v2_base.npz`, `v2_splits.parquet`), new locked holdout `wd_holdout2` (99,202) carved, FB train+val merged into `wd_train2` (2,014,682), 5-fold CV & 19 leak-free OOF TEs computed (single feature `te_bp_m50` already hits **0.54733** on `wd_val`).
- [x] 2,242 100% continuous astro-numerology features implemented & verified (`astro_features.py`, `FEATURES.md`).
- [ ] Running: Kaggle GPU (`arash0ash`) single-hidden-layer MLP `2242 -> H -> 1` sweep.
- [ ] Running: Kaggle GPU (`ashranet`) 5-fold ResNet-MLP + embeddings & GPU CatBoost.
- [ ] Running: Local box 5-fold LightGBM (G1, G2) & XGBoost (G3).
- [ ] Pending: OOF stacking, further rounds until stall, plots (AUC-vs-H + H=2 2D scatter), and single locked evaluation.
