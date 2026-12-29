# CP-2: Kaggle Frozen Embedding Kernel

Sharded GPU feature extraction for the Chrono Phasor 2D `(x, y)` regression pipeline (**114,536 images**, **32,049 persons**).

Because frozen embeddings are **label-agnostic**, every downstream parameter set in CP-3 (2D `(x, y)` regression scored by $R^2$ under the 09:00 local civil time + `[06:00, 18:00]` LST clamp rule) reuses the same `.npy` shards without re-running image backbones.

---

## Configured Backbones

Run `python3 embed.py --list-backbones` to view all presets. Defaults:

| Key | Backend | Weights ID | Input | Dim | Full-set FP16 Size |
|---|---|---|---|---|---|
| `siglip2-so400m` | `transformers` | `google/siglip2-so400m-patch14-384` | 384 | 1152 | ~264 MB |
| `dinov2-large-reg` | `timm` | `vit_large_patch14_reg4_dinov2.lvd142m` | 518 | 1024 | ~235 MB |
| `eva02-large` | `timm` | `eva02_large_patch14_448.mim_m38m_ft_in22k_in1k` | 448 | 1024 | ~235 MB |
| `convnextv2-large` | `timm` | `convnextv2_large.fcmae_ft_in22k_in1k_384` | 384 | 1536 | ~352 MB |
| `clip-vit-l14` | `open_clip` | `ViT-L-14::datacomp_xl_s13b_b90k` | 224 | 768 | ~176 MB |

Custom backbones can be passed directly as `timm:<model_id>`, `open_clip:<model_id>::<pretrained>`, or `transformers:<hf_id>`, or loaded via `--backbones-config <path.json>`.

---

## Throughput & Shard Count Estimates

With `shard_count=3` (~38,179 images per shard, one shard per Kaggle account):

| Backbone | T4 x2 (FP16, DP, bs=64–128) | P100 (single GPU, bs=32–64) | Shard Output (FP16) |
|---|---|---|---|
| `convnextv2-large` | ~60–90 img/s (~7–11 min) | ~25–40 img/s (~16–26 min) | ~117 MB |
| `siglip2-so400m` | ~50–80 img/s (~8–13 min) | ~20–35 img/s (~18–32 min) | ~88 MB |
| `eva02-large` | ~35–55 img/s (~12–18 min) | ~15–25 img/s (~25–43 min) | ~78 MB |
| `dinov2-large-reg` | ~25–45 img/s (~14–25 min) | ~12–20 img/s (~32–53 min) | ~78 MB |

All four backbones combined occupy **~1.09 GB** in `float16` (~362 MB per shard for `shard_count=3`), well inside Kaggle's **12 h runtime** and **30 GB output** limits.

---

## Output Layout & Scratch Isolation

Every shard writes atomically under `<output_dir>/embeddings/<backbone>/`:

- `shard-<i>-of-<n>.npy` — `float16` (default) or `float32` array of shape `(M, D)`, L2-normalized per valid image (`NaN` row if an image fails to decode).
- `shard-<i>-of-<n>.manifest.csv` (or `.parquet` with `--manifest-format parquet`) — 1-to-1 aligned with `.npy` rows:
  `row_index, global_index, person_id, rel_path, shard_index, shard_count, source_kind, status, error`.
- `shard-<i>-of-<n>.run.json` — written last as the atomic completion marker (backbone, weights id, image size, preprocessing config, library versions, device, precision, timing, `sha256_npy`, `completed: true`).

**Scratch isolation:** `--work-dir` defaults to `<tempdir>/cp2_work` (e.g. `/tmp/cp2_work`), strictly **outside** `--output-dir` (`/kaggle/working`), so downloaded Hugging Face archives and extracted private dataset photos never count against Kaggle's output quota or leak into kernel outputs.

Re-running a completed shard automatically skips it unless `--force` is passed (or if `weights_id`, `dtype`, or `l2_normalized` changed).

---

## Input Sources

`embed.py` supports both input modes:

1. **Private Kaggle dataset mirror** attached under `/kaggle/input/<slug>` (auto-detected if `--input-root` is omitted). Supports an extracted tree (`people.csv` + `photos/`), a nested subdirectory created when Kaggle auto-unzips, or a directory containing `turkish_female_famousbirthdays.zip`.
2. **Private Hugging Face dataset** (`artaquest/turkish-female-names-famousbirthdays`, `turkish_female_famousbirthdays.zip`), authenticated via the Kaggle secret `HF_TOKEN` (or `HF_TOKEN` env var). Never committed or logged.

If CP-1's `images.csv` and/or `crops/` directory are present (or passed via `--images-csv` / `--crops-root`), `embed.py` uses CP-1's canonical image list and prefers face crops where available, falling back cleanly to the full image and recording `source_kind` (`crop` vs `full`).

---

## Manager Runbook (Three Kaggle Accounts)

The three accounts run disjoint shards in parallel with `shard_count=3`:

| Account | `--shard-index` | `--shard-count` |
|---|---|---|
| `arash0ash` | `0` | `3` |
| `ashranet` | `1` | `3` |
| `artafather` | `2` | `3` |

### 1. Stage a single self-contained `embed.py` per account

Because `kaggle kernels push` uploads only `code_file`, stage a single self-contained `embed.py` with the per-shard CLI arguments injected into its final `main()` call (never edit credentials into git):

```bash
BACKBONE=siglip2-so400m
SHARD_COUNT=3

for PAIR in "arash0ash:0" "ashranet:1" "artafather:2"; do
  ACCT="${PAIR%%:*}"
  IDX="${PAIR##*:}"
  STAGE="$(mktemp -d)"
  cp research/chrono-phasor/kaggle/embed/embed.py "$STAGE/embed.py"

  # Inject shard arguments into the staged single-file embed.py entry point
  python3 - "$STAGE/embed.py" "$BACKBONE" "$IDX" "$SHARD_COUNT" <<'PY'
import sys
from pathlib import Path

script = Path(sys.argv[1])
backbone, idx, count = sys.argv[2], sys.argv[3], sys.argv[4]
src = script.read_text(encoding="utf-8")
target = "raise SystemExit(main())"
assert target in src, "expected entry point line not found in embed.py"
injected = (
    f"raise SystemExit(main(["
    f'"--backbone", {backbone!r}, '
    f'"--shard-index", {idx!r}, '
    f'"--shard-count", {count!r}, '
    f'"--batch-size", "64", '
    f'"--output-dir", "/kaggle/working"'
    f"]))"
)
script.write_text(src.replace(target, injected, 1), encoding="utf-8")
PY

  SLUG="cp2-embed-${BACKBONE}-s${IDX}of${SHARD_COUNT}"
  cat > "$STAGE/kernel-metadata.json" <<EOF
{
  "id": "${ACCT}/${SLUG}",
  "title": "CP-2 Embed ${BACKBONE} shard ${IDX}/${SHARD_COUNT}",
  "code_file": "embed.py",
  "language": "python",
  "kernel_type": "script",
  "is_private": true,
  "enable_gpu": true,
  "enable_tpu": false,
  "enable_internet": true,
  "dataset_sources": [],
  "competition_sources": [],
  "kernel_sources": [],
  "model_sources": []
}
EOF

  research/chrono-phasor/tools/kaggle_push.sh push "$ACCT" "$STAGE"
  rm -rf "$STAGE"
done
```

> If using a private Kaggle dataset mirror instead of `HF_TOKEN`, set `"dataset_sources": ["<owner>/<dataset-slug>"]` in `kernel-metadata.json`. Otherwise attach the `HF_TOKEN` Kaggle secret to each account.

### 2. Poll status & download shard outputs

```bash
research/chrono-phasor/tools/kaggle_push.sh status arash0ash arash0ash/cp2-embed-siglip2-so400m-s0of3
research/chrono-phasor/tools/kaggle_push.sh output arash0ash arash0ash/cp2-embed-siglip2-so400m-s0of3 /tmp/cp2_out/s0
```

### 3. Run CPU unit tests locally

```bash
python3 -m pytest -q research/chrono-phasor/kaggle/embed
```
