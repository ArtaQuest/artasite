# CP-4 (#468): Fine-tune Kaggle kernel (2D Regressor on CP-6 targets)

Fine-tunes the best backbone from CP-3b (`siglip2-so400m`, `google/siglip2-so400m-patch14-384`) with LoRA (or end-to-end) as a continuous 2D regressor predicting $Z_{\text{tot}} = (x, y)$ from face photos alone, using the CP-1 person-grouped splits and CP-6 variable-peak targets.

## Design & Hygiene
- **Primary metric:** 2D $R^2$ and normalized Euclidean error (NEE) aggregated at the person level (averaging predicted $(x, y)$ across each person's photos), with horizontal-flip TTA.
- **Secondary metrics:** derived 9-way accuracy, balanced accuracy, macro-F1, per-class precision/recall, confusion matrix, 95% bootstrap CIs over persons, binomial test vs 1/9, predict-the-mean baseline, and person-level permutation test.
- **Zero test leakage:** `train_and_validate` never loads `split == "test"`. The frozen test split can only be evaluated ONCE via `--eval-test-only --checkpoint <path>` after configuration is frozen.
- **3-account parallel execution:** seeds `42`, `137`, `2027` across `arash0ash`, `ashranet`, and `artafather` (plus a trained `--permute-labels` null baseline), pushed via `research/chrono-phasor/tools/kaggle_push.sh`. No credentials or tokens in any kernel.

## Offline CPU tests
```bash
python3 -m pytest -q research/chrono-phasor/kaggle/finetune
```
