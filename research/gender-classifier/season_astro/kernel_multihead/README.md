# Joint multi-head kernel (gender, astronomical season, day number, sidereal Sun sign, Life Path, occupation, sidereal signs of Moon..Pluto and Rahu)

`train.py` is self-contained. It fine-tunes one shared backbone end to end with one linear head per target and a
single combined loss (Kendall uncertainty weighting by default).

## Dataset layout
A Kaggle dataset (or a local folder) containing:
- `clean_people.csv`, `clean_photos.csv` — a clean build of the mixed-gender FamousBirthdays set (person split in `split`)
- `crops.tar` (or a `crops/` folder) — face crops named as in `clean_photos.crop_rel`
- `labels.csv` — output of `../build_labels.py` followed by `../build_bodies.py` for that build (season_hemi, season_north, daynum, sun_sid, lifepath, occupation, sid_moon, sid_mercury, sid_venus, sid_mars, sid_jupiter, sid_saturn, sid_uranus, sid_neptune, sid_pluto, sid_rahu). `build_bodies.py` writes `labels_<set>_bodies.csv`; copy it to `labels.csv`.
- `frozen_test_ids.csv` (optional, column `slug`) — overrides the test split; former test people not listed move to train

## Invoke on Kaggle
```bash
ACC=artafather            # or arash0ash / ashranet
SLUG=fb-multihead-v3      # dataset slug (parameter)
STAGE=/workspace/gender_fb/season_astro/kernel_multihead/dataset_stage
export KAGGLE_CONFIG_DIR=/tmp/kcfg_$ACC   # holds kaggle.json for $ACC
# 1) dataset (create once, then "datasets version -m ...")
cat > $STAGE/dataset-metadata.json <<JSON
{"title": "$SLUG", "id": "$ACC/$SLUG", "licenses": [{"name": "CC0-1.0"}]}
JSON
kaggle datasets create -p $STAGE --dir-mode zip
# 2) kernel: point dataset_sources at $ACC/$SLUG
cd /workspace/gender_fb/season_astro/kernel_multihead
python3 - <<PY
import json
m = json.load(open("kernel-metadata.json")); m["dataset_sources"] = ["$ACC/$SLUG"]; json.dump(m, open("kernel-metadata.json","w"), indent=1)
PY
kaggle kernels push -p .
kaggle kernels status $ACC/fb-multihead-joint
kaggle kernels output $ACC/fb-multihead-joint -p out/
```

## Options (environment variables)
- `MH_BACKBONE=siglip2|convnextv2` (default siglip2 = vit_base_patch16_siglip_224.v2_webli)
- `MH_EPOCHS` (default 8), `MH_WEIGHTING=kendall|equal`, `MH_SEED`
- Sampling is fixed to exact 50/50 gender balance: each epoch uses one image per selected training person, the selected people are exactly half male and half female, and every batch of 32 holds 16 male and 16 female images. `MH_SAMPLING` / `MH_GENDER_BALANCE` overrides are ignored.
- Balanced sampling per head is done through the loss: each epoch, every head's cross-entropy uses inverse-frequency class weights computed from that epoch's training images (masked labels excluded).
- `MH_HEADS` comma list subset of gender,season,daynum,sun_sid,lifepath,occupation,sid_moon,sid_mercury,sid_venus,sid_mars,sid_jupiter,sid_saturn,sid_uranus,sid_neptune,sid_pluto,sid_rahu (single-task = one head)
- `MH_EXTRACT_ONLY=1` only saves frozen person embeddings
- `MH_DATA_DIR`, `MH_OUT` for local runs

## Outputs
- `frozen_<backbone>_person_embs.npz` — frozen person embeddings (mean over crops, L2-normalised)
- `multihead_<backbone>.pt` — weights (do not commit to git)
- `test_preds_multihead.csv`, `val_preds_multihead.csv` — person-level logits, predictions and true labels per head
- `metrics_multihead.json` — per head: balanced accuracy, bootstrap 95% CI, accuracy, macro-F1, permutation p, confusion, by gender

## Reuse for a new clean build (learning-curve driver)
1. Put the new build's `clean_people.csv`, `clean_photos.csv` and crops (`crops.tar`) in a staging folder, plus `frozen_test_ids.csv`.
2. Run `build_labels.py` (edit its input paths to the new build) and then `build_bodies.py`; copy the resulting bodies label file to `labels.csv`.
3. Upload as a new dataset version and push the kernel as above. The kernel applies the frozen test IDs itself and derives occupation classes from train+val.

## Data-driven class sets

Enabled by default for every head, including future learning-curve batches. A class is kept only if it has
at least 30 training people and at least 10 test people. Other labels are masked (-1) for that head in training,
validation and testing. Each head's output size is reduced to the number of retained classes, with contiguous
indices. class_map.json, metrics_multihead.json and the checkpoint store the mapping back to original labels.
The learning-curve driver prefers /workspace/gender_fb/scripts/multihead_learning_curve.py; keep that copy in sync
with this train.py.

## Additional model options

- MH_BACKBONE=siglip2|convnextv2|siglip2_large|siglip2_so400m
- MH_IMG_SIZE: input size (default: native size of the backbone; 224 for SigLIP2 base and SO400M, 256 for large)
- MH_MICRO_BATCH: microbatch size; microbatches accumulate to one 32-image, exactly 50/50 batch
- MH_FREEZE_FRACTION: fraction of early transformer blocks to freeze (default 0.5 for SO400M, otherwise 0)
- MH_INFERENCE=auto|single|single_flip|multi|multi_flip (default auto): choose on validation using gender and occupation
- MH_SKIP_FROZEN=1: skip saving frozen embeddings
- Training always uses warmup followed by cosine decay; MH_EPOCHS controls its length (default 8).

Restricted-class frozen baselines: frozen_eval_present.py {new|old}.

## Track B phasor regression head

Enabled by default, including every learning-curve batch. After building the classification labels, run:

```bash
python build_phasor.py --people clean_people.csv --labels labels.csv --id slug
```

This reuses `src.chrono_phasor.targets` from ArtaCalender (set `CHRONO_PHASOR_REPO` to its checkout if needed)
and verifies the Track B configuration SHA-256
`ca946636efa2402ff3a37dc20c42cc7ca8388f8c0c9d70015f96bd3dce9c26a1`.
Upload the resulting `labels.csv` together with `phasor_meta.json` containing `sha256` and `r6`.
The learning-curve label builder does this automatically.

The linear head has two outputs and uses MSE on coordinates standardized on the training split. Its loss is included
in Kendall uncertainty weighting. People without a birth date are masked. Predictions are saved as
`phasor_pred_x`, `phasor_pred_y`, with true values in `phasor_true_x`, `phasor_true_y`, in original units.
Metrics are under the top-level `phasor` key. Set `MH_PHASOR=0` only for a classification-only ablation.
Evaluation and ridge/spline/shuffled baselines: `phasor_eval.py`.
