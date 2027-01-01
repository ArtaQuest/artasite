# Phasor Gender Search — STATUS

**Status: COMPLETE** (finished 2027-01-01)

- Validation search: 29 variants (W00–W10, G1–G4, NL1–NL8, ENS1–ENS2, 4 baselines, 2 separate name-numerology variants) logged in `variants_log.csv`.
- Shuffled-label control: completed (`runs/wd_shuf_summary.json`; shuffled `ENS2_all_best` val AUC = 0.50357 vs real 0.50912).
- Locked test evaluation (single pass): completed (`final_locked_eval.json`).
  - `wd_test` (n=96,280): Canonical Track B = 0.50153 (p=0.208), `NL1_trackb_tuned` = 0.50191 (p=0.138), `ENS2_all_best` = 0.50645 (Holm p=7.84e-4; within-month 0.50351; `B_month_day_only` = 0.50277).
  - `test_frozen` (n=1,596): `ENS2_all_best` = 0.52637 (Holm p=0.0885, n.s.).
  - `test_large` (n=1,264): `ENS2_all_best` = 0.50623 (p=0.373, n.s.).
- ArtaCalender PR #1 port: **Not ported** (tuned Track B does not beat canonical significantly on any locked test).
- Plots & documentation: `plots/phasor_2d_gender_test.png`, `plots/body_multipliers_vs_canonical.png`, `PHASOR_GENDER.md`.
