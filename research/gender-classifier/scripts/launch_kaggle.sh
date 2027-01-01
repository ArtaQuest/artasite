#!/usr/bin/env bash
set -euo pipefail
VER="${1:-v1}"
DS_DIR="/workspace/gender_fb/kaggle/dataset_${VER}"
mkdir -p "$DS_DIR"

echo "[$VER] Packaging clean_people.csv, clean_photos.csv, and crops.tar..."
cp /workspace/gender_fb/clean/clean_people.csv "$DS_DIR/clean_people.csv"
cp /workspace/gender_fb/clean/clean_photos.csv "$DS_DIR/clean_photos.csv"

# Create crops.tar containing only the clean crops referenced by clean_photos.csv
/workspace/cp_work/venv/bin/python -c "
import os, tarfile, pandas as pd
df = pd.read_csv('$DS_DIR/clean_photos.csv')
crops = sorted(set(df['crop_rel'].tolist()))
tar_path = '$DS_DIR/crops.tar'
with tarfile.open(tar_path, 'w') as tf:
    for c in crops:
        fp = os.path.join('/workspace/gender_fb/crops', c)
        tf.add(fp, arcname=c)
print(f'Packed {len(crops)} crops into {tar_path} ({os.path.getsize(tar_path)/1e6:.1f} MB)')
"

upload_ds() {
  local acc="$1"
  local slug="fb-gender-${VER}"
  local cfg="/tmp/kcfg_${acc}"
  mkdir -p "$cfg"
  cp "/home/box/.kaggle/kaggle.${acc}.json" "$cfg/kaggle.json"
  chmod 600 "$cfg/kaggle.json"
  cat > "$DS_DIR/dataset-metadata.json" <<EOF
{
  "title": "FamousBirthdays Gender ${VER}",
  "id": "${acc}/${slug}",
  "licenses": [{"name": "CC0-1.0"}]
}
EOF
  echo "[$VER] Uploading dataset ${acc}/${slug}..."
  if KAGGLE_CONFIG_DIR="$cfg" /home/box/.local/bin/kaggle datasets status "${acc}/${slug}" >/dev/null 2>&1; then
    KAGGLE_CONFIG_DIR="$cfg" /home/box/.local/bin/kaggle datasets version -p "$DS_DIR" -m "Update ${VER}" --dir-mode zip
  else
    KAGGLE_CONFIG_DIR="$cfg" /home/box/.local/bin/kaggle datasets create -p "$DS_DIR" --dir-mode zip
  fi
}

push_kernel() {
  local acc="$1"
  local kslug="$2"
  local script_src="$3"
  local title="$4"
  local dsslug="fb-gender-${VER}"
  local kdir="/workspace/gender_fb/kaggle/kernel_${kslug}_${VER}"
  local cfg="/tmp/kcfg_${acc}"
  mkdir -p "$kdir"
  cp "$script_src" "$kdir/train.py"
  cat > "$kdir/kernel-metadata.json" <<EOF
{
  "id": "${acc}/${kslug}-${VER}",
  "title": "${title} ${VER}",
  "code_file": "train.py",
  "language": "python",
  "kernel_type": "script",
  "is_private": "true",
  "enable_gpu": "true",
  "enable_tpu": "false",
  "enable_internet": "true",
  "dataset_sources": ["${acc}/${dsslug}"],
  "competition_sources": [],
  "kernel_sources": [],
  "model_sources": []
}
EOF
  echo "[$VER] Pushing kernel ${acc}/${kslug}-${VER}..."
  KAGGLE_CONFIG_DIR="$cfg" /home/box/.local/bin/kaggle kernels push -p "$kdir"
}

upload_ds arash0ash
upload_ds ashranet

echo "[$VER] Waiting 15s for Kaggle datasets to become ready..."
sleep 15

push_kernel arash0ash "fb-gender-convnext-v2" "/workspace/gender_fb/scripts/train_gender_kaggle.py" "FB Gender ConvNeXt-V2"
push_kernel ashranet "fb-gender-siglip2" "/workspace/gender_fb/scripts/train_siglip2_kaggle.py" "FB Gender SigLIP2"
echo "[$VER] All Kaggle jobs pushed!"
