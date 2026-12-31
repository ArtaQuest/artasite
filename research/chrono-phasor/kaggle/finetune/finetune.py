#!/usr/bin/env python3
"""CP-4 (#468): Fine-tune SOTA vision backbone (LoRA or end-to-end) as a 2D regressor on CP-6 targets.

Strict data hygiene:
  - Train and val splits are used for training, model selection, and early stopping ONLY.
  - The frozen test split is NEVER loaded during training; it can only be evaluated ONCE
    via the separate `--eval-test-only --checkpoint <path>` entrypoint.
  - Zero credentials or tokens are ever embedded or logged.
  - PyTorch is imported lazily for GPU backbones (`siglip2-so400m`, `timm`); the `tiny`
    backbone runs in pure NumPy so offline CPU unit tests require no torch or downloads.
"""

from __future__ import annotations

import argparse
import csv
import hashlib
import json
import math
import os
import random
import sys
import tempfile
import time
import zipfile
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Dict, List, Mapping, Optional, Sequence, Tuple

import numpy as np
from PIL import Image, ImageOps

_THIS_DIR = str(Path(__file__).resolve().parent)
if _THIS_DIR not in sys.path:
    sys.path.insert(0, _THIS_DIR)

from ensemble import (  # noqa: E402
    aggregate_person_predictions,
    compute_2d_regression_and_class_metrics,
)

DEFAULT_CP6_R6 = 0.38112938330749174

BACKBONE_SPECS: Dict[str, Dict[str, Any]] = {
    "siglip2-so400m": {
        "backend": "transformers",
        "model_id": "google/siglip2-so400m-patch14-384",
        "input_size": 384,
        "mean": (0.5, 0.5, 0.5),
        "std": (0.5, 0.5, 0.5),
    },
    "dinov2-large-reg": {
        "backend": "timm",
        "model_id": "vit_large_patch14_reg4_dinov2.lvd142m",
        "input_size": 518,
        "mean": (0.485, 0.456, 0.406),
        "std": (0.229, 0.224, 0.225),
    },
    "eva02-large": {
        "backend": "timm",
        "model_id": "eva02_large_patch14_448.mim_m38m_ft_in22k_in1k",
        "input_size": 448,
        "mean": (0.48145466, 0.4578275, 0.40821073),
        "std": (0.26862954, 0.26130258, 0.27577711),
    },
    "convnextv2-base": {
        "backend": "timm",
        "model_id": "convnextv2_base.fcmae_ft_in22k_in1k_384",
        "input_size": 384,
        "mean": (0.485, 0.456, 0.406),
        "std": (0.229, 0.224, 0.225),
    },
    "convnextv2-large": {
        "backend": "timm",
        "model_id": "convnextv2_large.fcmae_ft_in22k_in1k_384",
        "input_size": 384,
        "mean": (0.485, 0.456, 0.406),
        "std": (0.229, 0.224, 0.225),
    },
    "tiny": {
        "backend": "tiny_numpy",
        "model_id": "tiny-numpy-cpu",
        "input_size": 16,
        "mean": (0.5, 0.5, 0.5),
        "std": (0.5, 0.5, 0.5),
    },
}


@dataclass(frozen=True)
class SampleRecord:
    person_id: str
    image_path: Path
    split: str
    target_x: float
    target_y: float
    label: int
    bbox: Optional[Tuple[float, float, float, float]] = None
    aux_target: Optional[Tuple[float, ...]] = None


def find_dataset_root(search_root: Path, work_dir: Optional[Path] = None) -> Path:
    """Recursively locate an extracted `photos/` directory or `turkish_female_famousbirthdays.zip`.

    Handles Kaggle's nested mount layout `/kaggle/input/datasets/<account>/chrono-phasor-faces-z`.
    """
    root = Path(search_root)
    if (root / "photos").is_dir():
        return root

    for p in sorted(root.rglob("photos")):
        if p.is_dir():
            return p.parent

    zips = sorted(root.rglob("turkish_female_famousbirthdays.zip"))
    if not zips:
        zips = sorted(root.rglob("*.zip"))
    if not zips:
        raise FileNotFoundError(f"No photos/ directory or dataset zip found under {root}")

    extract_dir = Path(work_dir) if work_dir is not None else Path(tempfile.gettempdir()) / "cp4_data"
    if (extract_dir / "photos").is_dir():
        return extract_dir
    extract_dir.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(zips[0], "r") as zf:
        zf.extractall(extract_dir)
    if (extract_dir / "photos").is_dir():
        return extract_dir
    for p in sorted(extract_dir.rglob("photos")):
        if p.is_dir():
            return p.parent
    raise FileNotFoundError(f"Extracted {zips[0]} but found no photos/ directory under {extract_dir}")


def _person_sha1(person_id: str) -> str:
    return hashlib.sha1(person_id.encode("utf-8")).hexdigest()[:16]


def load_person_targets(
    targets_csv: Path,
    *,
    allowed_splits: Sequence[str],
    allow_test: bool = False,
) -> Dict[str, Dict[str, Any]]:
    """Load person-level CP-6 targets CSV, enforcing strict test-split firewall."""
    allowed = {s.lower() for s in allowed_splits}
    if "test" in allowed and not allow_test:
        raise ValueError("Forbidden: test split may only be loaded with allow_test=True (--eval-test-only)")

    split_code = {"0": "train", "1": "val", "2": "test"}
    out: Dict[str, Dict[str, Any]] = {}
    with open(targets_csv, newline="", encoding="utf-8") as f:
        reader = csv.DictReader(f)
        aux_cols = sorted(
            [c for c in (reader.fieldnames or []) if c.startswith("aux_")],
            key=lambda c: int(c.split("_", 1)[1]) if c.split("_", 1)[1].isdigit() else 9999,
        )
        for row in reader:
            raw_split = (row.get("split") if "split" in row else row.get("s", "")).strip().lower()
            sp = split_code.get(raw_split, raw_split)
            if sp == "test" and not allow_test:
                continue
            if sp not in allowed:
                continue
            pid = (row.get("person_id_sha1") or row.get("person_id") or row.get("h") or "").strip()
            tx = float(row["target_x"] if "target_x" in row else row["x"])
            ty = float(row["target_y"] if "target_y" in row else row["y"])
            lbl = int(row["label"] if "label" in row else row["k"])
            aux_t = None
            if sp == "train" and aux_cols and row.get(aux_cols[0], "") != "":
                aux_t = tuple(float(row[c]) for c in aux_cols)
            out[pid] = {
                "person_id": pid, "split": sp, "target_x": tx, "target_y": ty, "label": lbl,
                "aux_target": aux_t,
            }
    return out


def build_sample_records(
    data_root: Path,
    person_targets: Mapping[str, Mapping[str, Any]],
) -> List[SampleRecord]:
    """Scan `data_root/photos/<person_dir>/*.jpg` and join with person_targets by id or sha1[:16]."""
    photos_dir = data_root / "photos"
    if not photos_dir.is_dir():
        raise FileNotFoundError(f"Expected photos/ directory at {photos_dir}")

    records: List[SampleRecord] = []
    for pdir in sorted(photos_dir.iterdir()):
        if not pdir.is_dir():
            continue
        name = pdir.name
        info = person_targets.get(name) or person_targets.get(_person_sha1(name))
        if info is None:
            continue
        pid = str(info["person_id"])
        for img_path in sorted(pdir.iterdir()):
            if img_path.suffix.lower() in (".jpg", ".jpeg", ".png", ".webp"):
                records.append(
                    SampleRecord(
                        person_id=pid,
                        image_path=img_path,
                        split=str(info["split"]),
                        target_x=float(info["target_x"]),
                        target_y=float(info["target_y"]),
                        label=int(info["label"]),
                        aux_target=info.get("aux_target"),
                    )
                )
    return records


def verify_uniform_classes(records: Sequence[SampleRecord], split_name: str = "test") -> Dict[int, int]:
    """Verify that all 9 classes have equal person counts in a uniform split."""
    per_person: Dict[str, int] = {}
    for r in records:
        per_person[r.person_id] = r.label
    counts = {c: 0 for c in range(1, 10)}
    for lbl in per_person.values():
        if lbl in counts:
            counts[lbl] += 1
    vals = list(counts.values())
    if min(vals) == 0 or len(set(vals)) != 1:
        raise ValueError(f"{split_name} split is not uniform across all 9 classes: {counts}")
    return counts


def permute_person_targets(
    records: Sequence[SampleRecord],
    seed: int,
) -> List[SampleRecord]:
    """Deterministically shuffle (target_x, target_y, label) across persons (preserving person grouping)."""
    per_person: Dict[str, Tuple[float, float, int]] = {}
    for r in records:
        per_person[r.person_id] = (r.target_x, r.target_y, r.label)
    pids = sorted(per_person.keys())
    targets = [per_person[p] for p in pids]
    rng = np.random.default_rng(int(seed))
    perm = rng.permutation(len(pids))
    mapped = {pids[i]: targets[int(perm[i])] for i in range(len(pids))}
    return [
        SampleRecord(
            person_id=r.person_id,
            image_path=r.image_path,
            split=r.split,
            target_x=mapped[r.person_id][0],
            target_y=mapped[r.person_id][1],
            label=mapped[r.person_id][2],
        )
        for r in records
    ]


def sample_class_balanced_epoch(
    train_records: Sequence[SampleRecord],
    rng: np.random.Generator,
    max_persons: Optional[int] = None,
) -> List[SampleRecord]:
    """Sample 1 random photo per person, balanced across all 9 digit-root classes."""
    by_person: Dict[str, List[SampleRecord]] = {}
    for r in train_records:
        by_person.setdefault(r.person_id, []).append(r)

    by_class: Dict[int, List[str]] = {c: [] for c in range(1, 10)}
    for pid, recs in by_person.items():
        lbl = recs[0].label
        if lbl in by_class:
            by_class[lbl].append(pid)

    non_empty = [c for c in range(1, 10) if by_class[c]]
    if not non_empty:
        return []
    per_class = max(len(by_class[c]) for c in non_empty)
    if max_persons is not None and max_persons > 0:
        per_class = min(per_class, max(1, max_persons // len(non_empty)))

    epoch_recs: List[SampleRecord] = []
    for c in non_empty:
        pool = by_class[c]
        replace = len(pool) < per_class
        chosen_idx = rng.choice(len(pool), size=per_class, replace=replace)
        for ci in chosen_idx:
            pid = pool[int(ci)]
            photos = by_person[pid]
            epoch_recs.append(photos[int(rng.integers(0, len(photos)))])
    rng.shuffle(epoch_recs)
    return epoch_recs


def save_predictions_csv(
    path: Path,
    person_ids: Sequence[str],
    y_true: np.ndarray,
    y_pred: np.ndarray,
    labels: Sequence[int],
) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    with open(path, "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["person_id", "target_x", "target_y", "pred_x", "pred_y", "label"])
        for pid, yt, yp, lbl in zip(person_ids, y_true, y_pred, labels):
            w.writerow([pid, f"{yt[0]:.6f}", f"{yt[1]:.6f}", f"{yp[0]:.6f}", f"{yp[1]:.6f}", int(lbl)])


# --- Pure-NumPy tiny CPU backend for offline tests (zero torch / network needed) ---
def _tiny_featurize(records: Sequence[SampleRecord], size: int = 16, hflip: bool = False) -> np.ndarray:
    feats = np.empty((len(records), size * size * 3), dtype=np.float32)
    for i, r in enumerate(records):
        with Image.open(r.image_path) as im:
            im = ImageOps.exif_transpose(im).convert("RGB")
            if hflip:
                im = ImageOps.mirror(im)
            im = im.resize((size, size), Image.BILINEAR)
            feats[i] = (np.asarray(im, dtype=np.float32) / 255.0 - 0.5).reshape(-1)
    return feats


def _tiny_train_and_validate(args: argparse.Namespace, train_recs: List[SampleRecord], val_recs: List[SampleRecord]) -> Dict[str, Any]:
    t0 = time.time()
    rng = np.random.default_rng(args.seed)
    spec = BACKBONE_SPECS["tiny"]
    dim = spec["input_size"] * spec["input_size"] * 3
    w = rng.normal(0.0, 0.01, size=(dim, 2)).astype(np.float64)
    b = np.zeros(2, dtype=np.float64)

    out_dir = Path(args.output_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    ckpt_path = out_dir / "best_checkpoint.npz"

    x_va_0 = _tiny_featurize(val_recs, spec["input_size"], hflip=False)
    x_va_1 = _tiny_featurize(val_recs, spec["input_size"], hflip=True) if args.tta else x_va_0
    va_pids = [r.person_id for r in val_recs]
    va_true = np.array([[r.target_x, r.target_y] for r in val_recs], dtype=np.float64)
    va_lbls = [r.label for r in val_recs]

    best_r2 = -float("inf")
    best_metrics: Optional[Dict[str, Any]] = None
    best_preds: Optional[Tuple[List[str], np.ndarray, np.ndarray, np.ndarray]] = None
    history: List[Dict[str, Any]] = []

    for epoch in range(1, args.epochs + 1):
        ep_recs = sample_class_balanced_epoch(train_recs, rng, max_persons=args.max_train_persons_per_epoch)
        x_tr = _tiny_featurize(ep_recs, spec["input_size"], hflip=False)
        y_tr = np.array([[r.target_x, r.target_y] for r in ep_recs], dtype=np.float64)
        pred_tr = x_tr @ w + b
        err = pred_tr - y_tr
        tr_loss = float(np.mean(err * err))
        grad_w = (2.0 / len(x_tr)) * (x_tr.T @ err) + args.weight_decay * w
        grad_b = (2.0 / len(x_tr)) * np.sum(err, axis=0)
        w -= args.lr * grad_w
        b -= args.lr * grad_b

        img_pred = 0.5 * ((x_va_0 @ w + b) + (x_va_1 @ w + b)) if args.tta else (x_va_0 @ w + b)
        p_ids, p_true, p_pred, p_lbl = aggregate_person_predictions(va_pids, va_true, img_pred, va_lbls)
        assert p_lbl is not None
        val_m = compute_2d_regression_and_class_metrics(
            p_true, p_pred, r6=args.r6, true_labels=p_lbl, n_bootstrap=args.n_bootstrap, n_permutations=args.n_permutations, seed=args.seed
        )
        history.append({"epoch": epoch, "train_loss": round(tr_loss, 6), "val_r2_2d": round(val_m["r2_2d"], 6)})
        if val_m["r2_2d"] > best_r2:
            best_r2 = val_m["r2_2d"]
            best_metrics = val_m
            best_preds = (p_ids, p_true, p_pred, p_lbl)
            np.savez(ckpt_path, w=w, b=b, r6=np.array([args.r6]), backbone=np.array(["tiny"]))

    assert best_metrics is not None and best_preds is not None
    prefix = "perm_" if args.permute_labels else ""
    save_predictions_csv(out_dir / f"{prefix}val_predictions.csv", *best_preds)
    summary = {
        "mode": "train_val_only",
        "backbone": "tiny",
        "job_index": args.job_index,
        "seed": args.seed,
        "permute_labels": bool(args.permute_labels),
        "elapsed_sec": round(time.time() - t0, 2),
        "history": history,
        "best_val_metrics": best_metrics,
    }
    (out_dir / f"{prefix}val_metrics.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")
    return summary


def _tiny_eval_test(args: argparse.Namespace, test_recs: List[SampleRecord], class_counts: Dict[int, int]) -> Dict[str, Any]:
    ck = np.load(args.checkpoint)
    w, b = ck["w"], ck["b"]
    r6 = float(ck["r6"][0])
    spec = BACKBONE_SPECS["tiny"]
    x0 = _tiny_featurize(test_recs, spec["input_size"], hflip=False)
    x1 = _tiny_featurize(test_recs, spec["input_size"], hflip=True) if args.tta else x0
    img_pred = 0.5 * ((x0 @ w + b) + (x1 @ w + b)) if args.tta else (x0 @ w + b)
    p_ids, p_true, p_pred, p_lbl = aggregate_person_predictions(
        [r.person_id for r in test_recs],
        np.array([[r.target_x, r.target_y] for r in test_recs], dtype=np.float64),
        img_pred,
        [r.label for r in test_recs],
    )
    assert p_lbl is not None
    test_m = compute_2d_regression_and_class_metrics(
        p_true, p_pred, r6=r6, true_labels=p_lbl, n_bootstrap=args.n_bootstrap, n_permutations=args.n_permutations, seed=args.seed
    )
    out_dir = Path(args.output_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    save_predictions_csv(out_dir / "test_predictions.csv", p_ids, p_true, p_pred, p_lbl)
    summary = {
        "mode": "eval_test_only",
        "checkpoint": str(args.checkpoint),
        "backbone": "tiny",
        "test_class_counts": class_counts,
        "test_metrics": test_m,
    }
    (out_dir / "test_metrics.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")
    return summary


# --- PyTorch GPU LoRA / End-to-End Fine-Tune Backend ---
def _torch_train_and_validate(args: argparse.Namespace, train_recs: List[SampleRecord], val_recs: List[SampleRecord]) -> Dict[str, Any]:
    import torch
    import torch.nn as nn
    from torch.utils.data import DataLoader, Dataset

    t0 = time.time()
    random.seed(args.seed)
    np.random.seed(args.seed)
    torch.manual_seed(args.seed)
    if torch.cuda.is_available():
        torch.cuda.manual_seed_all(args.seed)
    device = torch.device("cuda" if torch.cuda.is_available() and not args.cpu else "cpu")

    class FaceDS(Dataset):
        def __init__(
            self,
            recs: Sequence[SampleRecord],
            size: int,
            mean,
            std,
            augment: bool = False,
            hflip: bool = False,
            strong_aug: bool = False,
            face_crop: bool = False,
            face_crop_margin: float = 0.25,
        ):
            self.recs = list(recs)
            self.size = int(size)
            self.mean = np.asarray(mean, dtype=np.float32).reshape(3, 1, 1)
            self.std = np.asarray(std, dtype=np.float32).reshape(3, 1, 1)
            self.augment = augment
            self.hflip = hflip
            self.strong_aug = strong_aug
            self.face_crop = face_crop
            self.face_crop_margin = float(face_crop_margin)
            self.aux_dim = max((len(r.aux_target) for r in self.recs if r.aux_target is not None), default=0)

        def __len__(self):
            return len(self.recs)

        def __getitem__(self, idx: int):
            r = self.recs[idx]
            with Image.open(r.image_path) as im:
                im = ImageOps.exif_transpose(im).convert("RGB")
                if self.face_crop and r.bbox is not None:
                    w_i, h_i = im.size
                    x1, y1, x2, y2 = r.bbox
                    bw, bh = max(1.0, x2 - x1), max(1.0, y2 - y1)
                    if bw > 4.0 and bh > 4.0:
                        mx, my = bw * self.face_crop_margin, bh * self.face_crop_margin
                        cx1 = max(0, int(math.floor(x1 - mx)))
                        cy1 = max(0, int(math.floor(y1 - my)))
                        cx2 = min(w_i, int(math.ceil(x2 + mx)))
                        cy2 = min(h_i, int(math.ceil(y2 + my)))
                        if cx2 - cx1 >= 16 and cy2 - cy1 >= 16:
                            im = im.crop((cx1, cy1, cx2, cy2))
                if self.augment:
                    w_i, h_i = im.size
                    sc_min = 0.74 if self.strong_aug else 0.82
                    sc = random.uniform(sc_min, 1.0)
                    nw, nh = max(8, int(w_i * sc)), max(8, int(h_i * sc))
                    x0 = random.randint(0, max(0, w_i - nw))
                    y0 = random.randint(0, max(0, h_i - nh))
                    im = im.crop((x0, y0, x0 + nw, y0 + nh))
                    if random.random() < 0.5:
                        im = ImageOps.mirror(im)
                    rot_p = 0.4 if self.strong_aug else 0.3
                    rot_deg = 15.0 if self.strong_aug else 10.0
                    if random.random() < rot_p:
                        im = im.rotate(random.uniform(-rot_deg, rot_deg), resample=Image.BILINEAR)
                    im = im.resize((self.size, self.size), Image.BICUBIC)
                    arr = np.asarray(im, dtype=np.float32) / 255.0
                    j = 0.18 if self.strong_aug else 0.12
                    bf = random.uniform(1.0 - j, 1.0 + j)
                    cf = random.uniform(1.0 - j, 1.0 + j)
                    arr = np.clip((arr - 0.5) * cf + 0.5 * bf, 0.0, 1.0)
                    if self.strong_aug:
                        sf = random.uniform(0.85, 1.15)
                        gray = arr.mean(axis=2, keepdims=True)
                        arr = np.clip(gray + (arr - gray) * sf, 0.0, 1.0)
                else:
                    if self.hflip:
                        im = ImageOps.mirror(im)
                    im = im.resize((self.size, self.size), Image.BICUBIC)
                    arr = np.asarray(im, dtype=np.float32) / 255.0
            chw = (np.transpose(arr, (2, 0, 1)) - self.mean) / self.std
            aux = (
                torch.tensor(r.aux_target, dtype=torch.float32)
                if (self.aux_dim > 0 and r.aux_target is not None)
                else torch.zeros(max(1, self.aux_dim), dtype=torch.float32)
            )
            return (
                torch.from_numpy(np.ascontiguousarray(chw, dtype=np.float32)),
                torch.tensor([r.target_x, r.target_y], dtype=torch.float32),
                r.person_id,
                r.label,
                aux,
            )

    class LoRALinear(nn.Module):
        def __init__(self, base: nn.Linear, rank: int = 8, alpha: float = 16.0, dropout: float = 0.05):
            super().__init__()
            self.base = base
            for p in self.base.parameters():
                p.requires_grad = False
            self.scaling = float(alpha) / float(rank)
            self.drop = nn.Dropout(dropout)
            self.lora_a = nn.Parameter(torch.empty(rank, base.in_features))
            self.lora_b = nn.Parameter(torch.zeros(base.out_features, rank))
            nn.init.kaiming_uniform_(self.lora_a, a=math.sqrt(5.0))

        def forward(self, x):
            return self.base(x) + (self.drop(x) @ self.lora_a.t() @ self.lora_b.t()) * self.scaling

    def inject_lora(mod: nn.Module, rank: int, alpha: float, n_blocks: int) -> int:
        for p in mod.parameters():
            p.requires_grad = False
        blks = None
        if hasattr(mod, "encoder") and hasattr(mod.encoder, "layers"):
            blks = mod.encoder.layers
        elif hasattr(mod, "blocks"):
            blks = mod.blocks
        elif hasattr(mod, "stages"):
            blks = mod.stages
        targets = list(blks)[-n_blocks:] if blks is not None and n_blocks > 0 else [mod]
        n_rep = 0
        for blk in targets:
            for _, parent in list(blk.named_modules()):
                for cname, child in list(parent.named_children()):
                    if isinstance(child, nn.Linear) and any(k in cname.lower() for k in ("q_proj", "k_proj", "v_proj", "qkv")):
                        setattr(parent, cname, LoRALinear(child, rank=rank, alpha=alpha))
                        n_rep += 1
        return n_rep

    class Regressor(nn.Module):
        def __init__(self, bb_name: str):
            super().__init__()
            sp = BACKBONE_SPECS[bb_name]
            self.backend = sp["backend"]
            if self.backend == "transformers":
                from transformers import AutoModel

                full = AutoModel.from_pretrained(sp["model_id"], dtype=torch.float32)
                self.backbone = full.vision_model
                del full
                fdim = int(self.backbone.config.hidden_size)
            else:
                import timm

                self.backbone = timm.create_model(sp["model_id"], pretrained=True, num_classes=0)
                fdim = int(self.backbone.num_features)
            self.frozen_prefix = 0
            if not args.full_finetune and args.unfreeze_stages > 0:
                for p in self.backbone.parameters():
                    p.requires_grad = False
                stages = getattr(self.backbone, "stages", None)
                if stages is None and hasattr(self.backbone, "blocks"):
                    stages = self.backbone.blocks
                if stages is None:
                    raise RuntimeError(f"Backbone {bb_name} has no stages/blocks for --unfreeze-stages")
                for stg in list(stages)[-args.unfreeze_stages :]:
                    for p in stg.parameters():
                        p.requires_grad = True
                for attr in ("norm", "norm_pre", "head"):
                    sub = getattr(self.backbone, attr, None)
                    if sub is not None and isinstance(sub, nn.Module):
                        for p in sub.parameters():
                            p.requires_grad = True
            elif not args.full_finetune and args.lora_rank > 0:
                n_rep = inject_lora(self.backbone, args.lora_rank, args.lora_alpha, args.lora_blocks)
                if n_rep == 0:
                    raise RuntimeError("No attention layers found for LoRA")
                if self.backend == "transformers" and args.lora_blocks > 0:
                    self.frozen_prefix = max(0, len(self.backbone.encoder.layers) - args.lora_blocks)
            self.embed_dim = int(getattr(args, "embed_dim", 0) or 0)
            self.aux_dim = int(aux_dim)
            if self.embed_dim > 0:
                self.neck = nn.Sequential(
                    nn.LayerNorm(fdim),
                    nn.Dropout(0.15),
                    nn.Linear(fdim, self.embed_dim),
                    nn.GELU(),
                    nn.LayerNorm(self.embed_dim),
                    nn.Linear(self.embed_dim, self.embed_dim),
                )
                self.head = nn.Linear(self.embed_dim, 2)
                self.aux_head = nn.Linear(self.embed_dim, self.aux_dim) if self.aux_dim > 0 else None
            else:
                self.neck = None
                self.head = nn.Sequential(nn.LayerNorm(fdim), nn.Dropout(0.15), nn.Linear(fdim, 2))
                self.aux_head = None

        def _extract_feats(self, x):
            if self.backend == "transformers":
                if self.frozen_prefix > 0:
                    bb = self.backbone
                    with torch.no_grad():
                        h = bb.embeddings(x)
                        for layer in bb.encoder.layers[: self.frozen_prefix]:
                            h = layer(h, attention_mask=None)
                    for layer in bb.encoder.layers[self.frozen_prefix :]:
                        h = layer(h, attention_mask=None)
                    h = bb.post_layernorm(h)
                    return bb.head(h) if bb.use_head else h.mean(dim=1)
                out = self.backbone(pixel_values=x)
                return out.pooler_output if getattr(out, "pooler_output", None) is not None else out.last_hidden_state.mean(dim=1)
            return self.backbone(x)

        def forward(self, x):
            feats = self._extract_feats(x)
            if self.neck is not None:
                emb = nn.functional.normalize(self.neck(feats), p=2, dim=-1)
                pred = self.head(emb)
                if self.aux_head is not None:
                    return pred, emb, self.aux_head(emb)
                return pred, emb
            return self.head(feats)

        def trainable_state_dict(self):
            tn = {n for n, p in self.named_parameters() if p.requires_grad}
            return {k: v.detach().cpu() for k, v in self.state_dict().items() if k in tn}

    import gc
    gc.collect()
    aux_dim = max((len(r.aux_target) for r in train_recs if r.aux_target is not None), default=0)
    if float(getattr(args, "aux_ephemeris_weight", 0.0) or 0.0) <= 0.0:
        aux_dim = 0
    # Class-balanced weights w_c = N / (9 * N_c) on train so train matches uniform val/test priors
    cls_counts = np.bincount([r.label for r in train_recs], minlength=10).astype(np.float64)
    n_tr_imgs = float(len(train_recs))
    cls_weight_arr = np.ones(10, dtype=np.float32)
    for c in range(1, 10):
        if cls_counts[c] > 0:
            cls_weight_arr[c] = float(n_tr_imgs / (9.0 * cls_counts[c]))
    cls_weight_tensor = torch.tensor(cls_weight_arr, dtype=torch.float32, device=device)

    spec = BACKBONE_SPECS[args.backbone]
    model = Regressor(args.backbone).to(device)
    # Start from the (class-balanced) training-set mean, which is the constant baseline.
    tr_xy = np.asarray([[r.target_x, r.target_y] for r in train_recs], dtype=np.float64)
    if getattr(args, "class_balanced_loss", False):
        tr_w = np.asarray([cls_weight_arr[r.label] for r in train_recs], dtype=np.float64)
        init_mean = (tr_w[:, None] * tr_xy).sum(axis=0) / max(tr_w.sum(), 1e-8)
    else:
        init_mean = tr_xy.mean(axis=0)
    with torch.no_grad():
        head_lin = model.head if isinstance(model.head, nn.Linear) else model.head[-1]
        head_lin.weight.mul_(0.05 if getattr(args, "embed_dim", 0) > 0 else 0.01)
        head_lin.bias.copy_(torch.tensor(init_mean, dtype=torch.float32, device=device))
    net = model
    if device.type == "cuda" and torch.cuda.device_count() > 1 and not args.single_gpu:
        net = nn.DataParallel(model)
    trainable = [p for p in model.parameters() if p.requires_grad]
    n_trainable = sum(p.numel() for p in trainable)
    n_total = sum(p.numel() for p in model.parameters())
    print(
        f"[CP-4 job={args.job_index} seed={args.seed} perm={args.permute_labels}] "
        f"device={device} backbone={args.backbone} trainable={n_trainable:,}/{n_total:,} "
        f"train_imgs={len(train_recs)} val_imgs={len(val_recs)}",
        flush=True,
    )

    last_image_preds: Dict[str, Any] = {}
    last_person_embs: Dict[str, Any] = {}

    @torch.no_grad()
    def predict(recs: Sequence[SampleRecord]):
        model.eval()
        passes = [False, True] if args.tta else [False]
        p_passes, e_passes, pids_o, yt_o, lb_o = [], [], [], [], []
        for pi, fl in enumerate(passes):
            ld = DataLoader(
                FaceDS(recs, spec["input_size"], spec["mean"], spec["std"], augment=False, hflip=fl, face_crop=args.face_crop, face_crop_margin=args.face_crop_margin),
                batch_size=args.batch_size,
                shuffle=False,
                num_workers=args.num_workers,
                pin_memory=(device.type == "cuda"),
            )
            pl, el = [], []
            for x, y, pids, lbls, _aux in ld:
                x = x.to(device, non_blocking=True)
                with torch.amp.autocast(device_type=device.type, enabled=(device.type == "cuda")):
                    out = net(x)
                if isinstance(out, tuple):
                    p, e = out[0], out[1]
                    el.append(e.float().cpu().numpy())
                else:
                    p = out
                pl.append(p.float().cpu().numpy())
                if pi == 0:
                    pids_o.extend(list(pids))
                    yt_o.append(y.numpy())
                    lb_o.extend([int(v) for v in lbls])
            p_passes.append(np.concatenate(pl, axis=0))
            if el:
                e_passes.append(np.concatenate(el, axis=0))
        img_p = np.mean(np.stack(p_passes, axis=0), axis=0)
        p_ids, p_true, p_pred, p_lbl = aggregate_person_predictions(pids_o, np.concatenate(yt_o, axis=0), img_p, lb_o)
        assert p_lbl is not None
        last_image_preds.clear()
        last_image_preds.update(pids=list(pids_o), yt=np.concatenate(yt_o, axis=0), yp=img_p, labels=list(lb_o))
        last_person_embs.clear()
        if e_passes:
            img_e = np.mean(np.stack(e_passes, axis=0), axis=0)
            by_p: Dict[str, List[np.ndarray]] = {}
            for pid, ev in zip(pids_o, img_e):
                by_p.setdefault(pid, []).append(ev)
            emb_mat = np.stack([np.mean(by_p[pid], axis=0) for pid in p_ids], axis=0).astype(np.float32)
            norms = np.linalg.norm(emb_mat, axis=1, keepdims=True)
            emb_mat = emb_mat / np.maximum(norms, 1e-8)
            last_person_embs.update(person_ids=list(p_ids), embeddings=emb_mat)
        return p_ids, p_true, p_pred, p_lbl

    opt = torch.optim.AdamW(trainable, lr=args.lr, weight_decay=args.weight_decay)
    def compute_loss(
        out: Any,
        target: torch.Tensor,
        lbls: torch.Tensor,
        aux_target: Optional[torch.Tensor] = None,
    ) -> torch.Tensor:
        if isinstance(out, tuple):
            pred = out[0]
            emb = out[1]
            aux_pred = out[2] if len(out) > 2 else None
        else:
            pred, emb, aux_pred = out, None, None
        if getattr(args, "class_balanced_loss", False):
            sw = cls_weight_tensor[lbls.long()]
            sw = sw / sw.mean().clamp_min(1e-6)
        else:
            sw = torch.ones(pred.shape[0], dtype=pred.dtype, device=pred.device)
        if args.loss == "huber":
            per = nn.functional.smooth_l1_loss(pred, target, beta=0.25, reduction="none").mean(dim=-1)
            return (sw * per).mean()
        mse = (sw * ((pred - target) ** 2).mean(dim=-1)).mean()
        if args.loss == "mse_cosine":
            cos_w = float(getattr(args, "cosine_loss_weight", 0.15))
            cos = nn.functional.cosine_similarity(pred + 1e-6, target + 1e-6, dim=-1)
            return mse + cos_w * (sw * (1.0 - cos)).mean()
        if args.loss == "joint":
            cos_w = float(getattr(args, "cosine_loss_weight", 0.15))
            met_w = float(getattr(args, "metric_loss_weight", 0.03))
            aux_w = float(getattr(args, "aux_ephemeris_weight", 0.08))
            total = mse
            if cos_w > 0.0:
                cos = nn.functional.cosine_similarity(pred + 1e-6, target + 1e-6, dim=-1)
                total = total + cos_w * (sw * (1.0 - cos)).mean()
            if met_w > 0.0 and emb is not None and emb.shape[0] >= 4:
                emb_sim = 0.5 * (emb @ emb.T + 1.0)
                d2 = torch.cdist(target.float(), target.float(), p=2.0).pow(2)
                tgt_sim = torch.exp(-d2 / 0.5)
                off_diag = ~torch.eye(emb.shape[0], dtype=torch.bool, device=emb.device)
                total = total + met_w * nn.functional.mse_loss(emb_sim[off_diag], tgt_sim[off_diag])
            if aux_w > 0.0 and aux_pred is not None and aux_target is not None and aux_dim > 0:
                aux_per = ((aux_pred - aux_target) ** 2).mean(dim=-1)
                total = total + aux_w * (sw * aux_per).mean()
            return total
        return mse
    scaler = torch.amp.GradScaler("cuda", enabled=(device.type == "cuda"))
    # Compute single warmup + cosine decay schedule across the entire run (optimizer steps only)
    est_ep_len = len(sample_class_balanced_epoch(train_recs, np.random.default_rng(args.seed), max_persons=args.max_train_persons_per_epoch))
    est_batches = max(1, math.ceil(est_ep_len / max(1, args.batch_size)))
    est_opt_steps_per_ep = max(1, math.ceil(est_batches / max(1, args.grad_accum)))
    total_opt_steps = max(1, est_opt_steps_per_ep * max(1, args.epochs))
    warmup_steps = max(1, min(total_opt_steps // 4, int(round(total_opt_steps * float(args.warmup_frac)))))
    def _lr_lambda(step: int) -> float:
        if step < warmup_steps:
            return float(step + 1) / float(warmup_steps)
        prog = min(1.0, float(step - warmup_steps) / float(max(1, total_opt_steps - warmup_steps)))
        return 0.05 + 0.95 * 0.5 * (1.0 + math.cos(math.pi * prog))
    sched = torch.optim.lr_scheduler.LambdaLR(opt, lr_lambda=_lr_lambda)

    out_dir = Path(args.output_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    ckpt_path = out_dir / ("perm_best_checkpoint.pt" if args.permute_labels else "best_checkpoint.pt")
    rng = np.random.default_rng(args.seed)

    prefix = "perm_" if args.permute_labels else ""
    budget_sec = float(args.max_hours) * 3600.0 if args.max_hours and args.max_hours > 0 else float("inf")
    deadline = float(os.environ.get("CP4_DEADLINE", "inf"))
    deadline = min(deadline, t0 + budget_sec)
    best_r2 = -float("inf")
    best_metrics = None
    best_preds = None
    best_image_metrics = None
    no_imp = 0
    history = []
    prev_epoch_sec = 0.0
    prev_val_sec = 0.0

    for epoch in range(1, args.epochs + 1):
        if best_preds is not None and time.time() + prev_epoch_sec > deadline:
            print(f"Time budget: stopping before epoch {epoch}", flush=True)
            break
        ep_t0 = time.time()
        time_limited = False
        ep_recs = sample_class_balanced_epoch(train_recs, rng, max_persons=args.max_train_persons_per_epoch)
        tr_ld = DataLoader(
            FaceDS(
                ep_recs, spec["input_size"], spec["mean"], spec["std"],
                augment=True, strong_aug=args.strong_aug,
                face_crop=args.face_crop, face_crop_margin=args.face_crop_margin,
            ),
            batch_size=args.batch_size,
            shuffle=True,
            num_workers=args.num_workers,
            pin_memory=(device.type == "cuda"),
        )
        model.train()
        rloss, nseen = 0.0, 0
        steady_t0, steady_seen = None, 0
        opt.zero_grad(set_to_none=True)
        for st, (x, y, _, lbls, aux_t) in enumerate(tr_ld, 1):
            x = x.to(device, non_blocking=True)
            y = y.to(device, non_blocking=True)
            lbls_dev = lbls.to(device, non_blocking=True)
            aux_dev = aux_t.to(device, non_blocking=True) if aux_dim > 0 else None
            with torch.amp.autocast(device_type=device.type, enabled=(device.type == "cuda")):
                loss = compute_loss(net(x), y, lbls_dev, aux_dev) / max(1, args.grad_accum)
            scaler.scale(loss).backward()
            if st % max(1, args.grad_accum) == 0 or st == len(tr_ld):
                scaler.unscale_(opt)
                torch.nn.utils.clip_grad_norm_(trainable, 1.0)
                prev_scale = scaler.get_scale()
                scaler.step(opt)
                scaler.update()
                opt.zero_grad(set_to_none=True)
                if scaler.get_scale() >= prev_scale:
                    sched.step()
            rloss += float(loss.item()) * max(1, args.grad_accum) * len(x)
            nseen += len(x)
            if st == 5:
                steady_t0 = time.time()
                steady_seen = 0
            elif steady_t0 is not None:
                steady_seen += len(x)

            if st == 1 or st % 50 == 0:
                rate = (steady_seen / max(1e-6, time.time() - steady_t0)) if (steady_t0 is not None and steady_seen > 0) else (nseen / max(1e-6, time.time() - ep_t0))
                print(f"[Epoch {epoch}/{args.epochs}] step {st}/{len(tr_ld)} "
                      f"loss={rloss/max(1,nseen):.5f} rate={rate:.2f} img/s "
                      f"elapsed={time.time()-t0:.0f}s", flush=True)

            # Reserve time for validation (only check after warmup step >= 20, capped at 900s).
            if st >= 20 and math.isfinite(deadline):
                steady_rate = steady_seen / max(1e-6, time.time() - steady_t0) if (steady_t0 is not None and steady_seen > 0) else max(1.0, nseen / max(1e-6, time.time() - ep_t0))
                passes = 2 if args.tta else 1
                est_val = len(val_recs) * passes / max(steady_rate, 1.0) * 1.1
                reserve = min(900.0, max(300.0, prev_val_sec * 1.3, est_val))
                if time.time() + reserve >= deadline:
                    if st % max(1, args.grad_accum) != 0:
                        scaler.unscale_(opt)
                        torch.nn.utils.clip_grad_norm_(trainable, 1.0)
                        scaler.step(opt)
                        scaler.update()
                        opt.zero_grad(set_to_none=True)
                    print(f"Time budget: ending epoch {epoch} training at step {st}", flush=True)
                    time_limited = True
                    break

        tr_loss = rloss / max(1, nseen)
        val_t0 = time.time()
        p_ids, p_true, p_pred, p_lbl = predict(val_recs)
        prev_val_sec = time.time() - val_t0
        val_m = compute_2d_regression_and_class_metrics(
            p_true, p_pred, r6=args.r6, true_labels=p_lbl, n_bootstrap=args.n_bootstrap, n_permutations=args.n_permutations, seed=args.seed
        )
        ep_sec = time.time() - ep_t0
        history.append(
            {
                "epoch": epoch,
                "train_loss": round(tr_loss, 6),
                "val_r2_2d": round(val_m["r2_2d"], 6),
                "val_nee": round(val_m["norm_euclid_error"], 6),
                "val_class_acc": round(val_m["derived_class_acc"], 4),
                "val_bal_acc": round(val_m["derived_balanced_acc"], 4),
                "val_perm_p": round(val_m["permutation_p_value"], 4),
                "epoch_sec": round(ep_sec, 1),
            }
        )
        print(
            f"[Epoch {epoch}/{args.epochs}] loss={tr_loss:.5f} val_R2={val_m['r2_2d']:+.5f} "
            f"val_NEE={val_m['norm_euclid_error']:.4f} val_bal_acc={val_m['derived_balanced_acc']*100:.2f}% "
            f"perm_p={val_m['permutation_p_value']:.4f} ({ep_sec:.1f}s)",
            flush=True,
        )
        if val_m["r2_2d"] > best_r2:
            best_r2 = val_m["r2_2d"]
            best_metrics = val_m
            best_preds = (p_ids, p_true, p_pred, p_lbl)
            no_imp = 0
            save_predictions_csv(
                out_dir / f"{prefix}val_image_predictions.csv",
                last_image_preds["pids"], last_image_preds["yt"],
                last_image_preds["yp"], last_image_preds["labels"],
            )
            save_predictions_csv(out_dir / f"{prefix}val_predictions.csv", *best_preds)
            iy, ip = last_image_preds["yt"], last_image_preds["yp"]
            best_image_metrics = compute_2d_regression_and_class_metrics(
                iy, ip, r6=args.r6, true_labels=np.asarray(last_image_preds["labels"]),
                n_bootstrap=1, n_permutations=1, seed=args.seed,
            )
            best_image_metrics = {k: best_image_metrics[k] for k in (
                "r2_2d", "norm_euclid_error", "derived_class_acc",
                "derived_balanced_acc", "derived_macro_f1")}
            best_image_metrics["n_images"] = len(iy)
            if last_person_embs:
                ed = int(last_person_embs["embeddings"].shape[1])
                np.save(out_dir / f"{prefix}val_embeddings_{ed}d.npy", last_person_embs["embeddings"])
                (out_dir / f"{prefix}val_embedding_person_ids.json").write_text(
                    json.dumps(last_person_embs["person_ids"]), encoding="utf-8"
                )
            torch.save(
                {
                    "backbone": args.backbone,
                    "lora_rank": args.lora_rank,
                    "lora_alpha": args.lora_alpha,
                    "lora_blocks": args.lora_blocks,
                    "unfreeze_stages": args.unfreeze_stages,
                    "face_crop": args.face_crop,
                    "face_crop_margin": args.face_crop_margin,
                    "embed_dim": int(getattr(args, "embed_dim", 0) or 0),
                    "aux_dim": int(aux_dim),
                    "full_finetune": args.full_finetune,
                    "seed": args.seed,
                    "job_index": args.job_index,
                    "permute_labels": args.permute_labels,
                    "epoch": epoch,
                    "val_r2_2d": best_r2,
                    "r6": args.r6,
                    "state_dict": model.trainable_state_dict(),
                },
                ckpt_path,
            )
        else:
            no_imp += 1
            if args.patience > 0 and no_imp >= args.patience:
                print(f"Early stopping at epoch {epoch}", flush=True)
                break
        prev_epoch_sec = time.time() - ep_t0
        if time_limited:
            break

    assert best_metrics is not None and best_preds is not None
    prefix = "perm_" if args.permute_labels else ""
    save_predictions_csv(out_dir / f"{prefix}val_predictions.csv", *best_preds)
    summary = {
        "mode": "train_val_only",
        "backbone": args.backbone,
        "job_index": args.job_index,
        "seed": args.seed,
        "permute_labels": bool(args.permute_labels),
        "lora_rank": args.lora_rank,
        "lora_blocks": args.lora_blocks,
        "full_finetune": bool(args.full_finetune),
        "n_trainable_params": n_trainable,
        "n_total_params": n_total,
        "best_val_image_metrics": best_image_metrics,
        "n_gpus": torch.cuda.device_count() if isinstance(net, nn.DataParallel) else (1 if device.type == "cuda" else 0),
        "elapsed_sec": round(time.time() - t0, 1),
        "history": history,
        "best_val_metrics": best_metrics,
    }
    (out_dir / f"{prefix}val_metrics.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")
    return summary


def train_and_validate(args: argparse.Namespace) -> Dict[str, Any]:
    """Train on train split and select best checkpoint on val split ONLY. Test is never loaded."""
    data_root = find_dataset_root(Path(args.data_root))
    targets = load_person_targets(Path(args.targets_csv), allowed_splits=("train", "val"), allow_test=False)
    all_recs = build_sample_records(data_root, targets)
    # Respect exactly the images retained by the CP-1 manifest when provided.
    with open(args.targets_csv, newline="", encoding="utf-8") as mf:
        reader = csv.DictReader(mf)
        if reader.fieldnames and "rel_path" in reader.fieldnames:
            allowed = set()
            bboxes: Dict[str, Tuple[float, float, float, float]] = {}
            has_bbox = all(c in reader.fieldnames for c in ("bbox_x1", "bbox_y1", "bbox_x2", "bbox_y2"))
            for row in reader:
                sp = (row.get("split") or "").strip().lower()
                if sp in ("train", "val") and row.get("rel_path"):
                    rp = row["rel_path"]
                    allowed.add((rp, sp))
                    if has_bbox and row.get("bbox_x1"):
                        try:
                            bboxes[rp] = (
                                float(row["bbox_x1"]),
                                float(row["bbox_y1"]),
                                float(row["bbox_x2"]),
                                float(row["bbox_y2"]),
                            )
                        except ValueError:
                            pass
            filtered_recs = []
            for r in all_recs:
                rp = r.image_path.relative_to(data_root).as_posix()
                if (rp, r.split) in allowed:
                    bb = bboxes.get(rp)
                    filtered_recs.append(
                        SampleRecord(r.person_id, r.image_path, r.split, r.target_x, r.target_y, r.label, bbox=bb, aux_target=r.aux_target)
                        if bb is not None else r
                    )
            all_recs = filtered_recs
            if len(all_recs) != len(allowed):
                raise RuntimeError(f"CP-1 image manifest mismatch: found {len(all_recs)} of {len(allowed)} images")
    # Hard firewall: test split must NEVER appear during training/validation
    assert all(r.split in ("train", "val") for r in all_recs), "Forbidden split encountered in train_and_validate"
    assert sum(r.split == "test" for r in all_recs) == 0, "Zero test records allowed in train_and_validate"
    train_recs = [r for r in all_recs if r.split == "train"]
    val_recs = [r for r in all_recs if r.split == "val"]
    if not train_recs or not val_recs:
        raise RuntimeError(f"Empty split: train={len(train_recs)}, val={len(val_recs)}")
    if args.permute_labels:
        train_recs = permute_person_targets(train_recs, seed=args.seed + 9999)
    if args.backbone == "tiny":
        return _tiny_train_and_validate(args, train_recs, val_recs)
    return _torch_train_and_validate(args, train_recs, val_recs)


def evaluate_frozen_test_once(args: argparse.Namespace) -> Dict[str, Any]:
    """Separate final step: evaluate the frozen test split ONCE with a frozen checkpoint."""
    if not args.checkpoint:
        raise ValueError("--checkpoint is required with --eval-test-only")
    data_root = find_dataset_root(Path(args.data_root))
    targets = load_person_targets(Path(args.targets_csv), allowed_splits=("test",), allow_test=True)
    test_recs = build_sample_records(data_root, targets)
    if not test_recs:
        raise RuntimeError("No test records found")
    class_counts = verify_uniform_classes(test_recs, split_name="test")
    if args.backbone == "tiny" or str(args.checkpoint).endswith(".npz"):
        return _tiny_eval_test(args, test_recs, class_counts)

    import torch
    import torch.nn as nn
    from torch.utils.data import DataLoader, Dataset

    ckpt = torch.load(args.checkpoint, map_location="cpu", weights_only=True)
    bb = str(ckpt.get("backbone", args.backbone))
    spec = BACKBONE_SPECS[bb]
    device = torch.device("cuda" if torch.cuda.is_available() and not args.cpu else "cpu")

    # Build matching model and load trainable LoRA + head weights
    args_eval = argparse.Namespace(**vars(args))
    args_eval.backbone = bb
    args_eval.lora_rank = int(ckpt.get("lora_rank", args.lora_rank))
    args_eval.lora_alpha = float(ckpt.get("lora_alpha", args.lora_alpha))
    args_eval.lora_blocks = int(ckpt.get("lora_blocks", args.lora_blocks))
    args_eval.full_finetune = bool(ckpt.get("full_finetune", args.full_finetune))

    # Minimal inference-only loader
    class EvalDS(Dataset):
        def __init__(self, recs, size, mean, std, hflip=False):
            self.recs, self.size, self.hflip = list(recs), int(size), hflip
            self.mean = np.asarray(mean, dtype=np.float32).reshape(3, 1, 1)
            self.std = np.asarray(std, dtype=np.float32).reshape(3, 1, 1)

        def __len__(self):
            return len(self.recs)

        def __getitem__(self, idx):
            r = self.recs[idx]
            with Image.open(r.image_path) as im:
                im = ImageOps.exif_transpose(im).convert("RGB")
                if self.hflip:
                    im = ImageOps.mirror(im)
                im = im.resize((self.size, self.size), Image.BICUBIC)
                arr = np.asarray(im, dtype=np.float32) / 255.0
            chw = (np.transpose(arr, (2, 0, 1)) - self.mean) / self.std
            return torch.from_numpy(np.ascontiguousarray(chw, dtype=np.float32)), torch.tensor([r.target_x, r.target_y], dtype=torch.float32), r.person_id, r.label

    class LoRALinear(nn.Module):
        def __init__(self, base: nn.Linear, rank: int, alpha: float):
            super().__init__()
            self.base = base
            self.scaling = float(alpha) / float(rank)
            self.lora_a = nn.Parameter(torch.zeros(rank, base.in_features))
            self.lora_b = nn.Parameter(torch.zeros(base.out_features, rank))

        def forward(self, x):
            return self.base(x) + (x @ self.lora_a.t() @ self.lora_b.t()) * self.scaling

    if spec["backend"] == "transformers":
        from transformers import AutoModel

        backbone = AutoModel.from_pretrained(spec["model_id"]).vision_model
        fdim = int(backbone.config.hidden_size)
    else:
        import timm

        backbone = timm.create_model(spec["model_id"], pretrained=True, num_classes=0)
        fdim = int(backbone.num_features)

    if not args_eval.full_finetune and args_eval.lora_rank > 0:
        blks = backbone.encoder.layers if hasattr(backbone, "encoder") and hasattr(backbone.encoder, "layers") else getattr(backbone, "blocks", [backbone])
        for blk in list(blks)[-args_eval.lora_blocks :]:
            for _, parent in list(blk.named_modules()):
                for cname, child in list(parent.named_children()):
                    if isinstance(child, nn.Linear) and any(k in cname.lower() for k in ("q_proj", "v_proj", "qkv")):
                        setattr(parent, cname, LoRALinear(child, args_eval.lora_rank, args_eval.lora_alpha))

    head = nn.Sequential(nn.LayerNorm(fdim), nn.Dropout(0.1), nn.Linear(fdim, 2))
    model = nn.Module()
    model.backbone = backbone
    model.head = head
    model.load_state_dict(ckpt["state_dict"], strict=False)
    model.to(device).eval()

    passes = [False, True] if args.tta else [False]
    p_passes, pids_o, yt_o, lb_o = [], [], [], []
    with torch.no_grad():
        for pi, fl in enumerate(passes):
            ld = DataLoader(EvalDS(test_recs, spec["input_size"], spec["mean"], spec["std"], hflip=fl), batch_size=args.batch_size, shuffle=False, num_workers=args.num_workers)
            pl = []
            for x, y, pids, lbls in ld:
                x = x.to(device)
                with torch.amp.autocast(device_type=device.type, enabled=(device.type == "cuda")):
                    if spec["backend"] == "transformers":
                        o = model.backbone(pixel_values=x)
                        f = o.pooler_output if getattr(o, "pooler_output", None) is not None else o.last_hidden_state.mean(dim=1)
                    else:
                        f = model.backbone(x)
                    p = model.head(f)
                pl.append(p.float().cpu().numpy())
                if pi == 0:
                    pids_o.extend(list(pids))
                    yt_o.append(y.numpy())
                    lb_o.extend([int(v) for v in lbls])
            p_passes.append(np.concatenate(pl, axis=0))

    p_ids, p_true, p_pred, p_lbl = aggregate_person_predictions(pids_o, np.concatenate(yt_o, axis=0), np.mean(np.stack(p_passes, axis=0), axis=0), lb_o)
    assert p_lbl is not None
    r6 = float(ckpt.get("r6", args.r6))
    test_m = compute_2d_regression_and_class_metrics(
        p_true, p_pred, r6=r6, true_labels=p_lbl, n_bootstrap=args.n_bootstrap, n_permutations=args.n_permutations, seed=args.seed
    )
    out_dir = Path(args.output_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    save_predictions_csv(out_dir / "test_predictions.csv", p_ids, p_true, p_pred, p_lbl)
    summary = {
        "mode": "eval_test_only",
        "checkpoint": str(args.checkpoint),
        "backbone": bb,
        "test_class_counts": class_counts,
        "test_metrics": test_m,
    }
    (out_dir / "test_metrics.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")
    return summary


def build_arg_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(description="CP-4 fine-tune 2D regressor on CP-6 Chrono Phasor targets.")
    p.add_argument("--data-root", default="/kaggle/input", help="Root to search recursively for photos/ or dataset zip.")
    p.add_argument("--targets-csv", required=True, help="CSV with person-level CP-6 targets & split.")
    p.add_argument("--output-dir", default=".", help="Output directory for checkpoints, predictions, and metrics.")
    p.add_argument("--backbone", default="siglip2-so400m", choices=list(BACKBONE_SPECS.keys()))
    p.add_argument("--seed", type=int, default=42)
    p.add_argument("--job-index", type=int, default=0)
    p.add_argument("--epochs", type=int, default=3)
    p.add_argument("--batch-size", type=int, default=32)
    p.add_argument("--grad-accum", type=int, default=2)
    p.add_argument("--lr", type=float, default=2e-4)
    p.add_argument("--weight-decay", type=float, default=1e-2)
    p.add_argument("--loss", choices=("huber", "mse", "mse_cosine", "joint"), default="huber")
    p.add_argument("--embed-dim", type=int, default=0, help="L2-normalized embedding neck dim (0 = direct linear head; 128 for Round 3).")
    p.add_argument("--class-balanced-loss", action="store_true", help="Weight train loss by w_c = N / (9 * N_c) to match uniform val/test priors.")
    p.add_argument("--cosine-loss-weight", type=float, default=0.15)
    p.add_argument("--metric-loss-weight", type=float, default=0.03)
    p.add_argument("--aux-ephemeris-weight", type=float, default=0.08)
    p.add_argument("--warmup-frac", type=float, default=0.05)
    p.add_argument("--lora-rank", type=int, default=8)
    p.add_argument("--lora-alpha", type=float, default=16.0)
    p.add_argument("--lora-blocks", type=int, default=8, help="Number of last blocks for LoRA; 0 = all blocks.")
    p.add_argument("--unfreeze-stages", type=int, default=0, help="Unfreeze last N stages (for CNNs like ConvNeXt-V2).")
    p.add_argument("--strong-aug", action="store_true", help="Stronger crop/rotation/color augmentations.")
    p.add_argument("--face-crop", action="store_true", help="Crop to face bbox when bbox columns are present.")
    p.add_argument("--face-crop-margin", type=float, default=0.25)
    p.add_argument("--full-finetune", action="store_true")
    p.add_argument("--patience", type=int, default=2)
    p.add_argument("--max-train-persons-per-epoch", type=int, default=None)
    p.add_argument("--tta", action="store_true", default=True)
    p.add_argument("--no-tta", dest="tta", action="store_false")
    p.add_argument("--r6", type=float, default=DEFAULT_CP6_R6)
    p.add_argument("--n-bootstrap", type=int, default=500)
    p.add_argument("--n-permutations", type=int, default=200)
    p.add_argument("--num-workers", type=int, default=2)
    p.add_argument("--cpu", action="store_true")
    p.add_argument("--single-gpu", action="store_true", help="Disable multi-GPU DataParallel.")
    p.add_argument("--max-hours", type=float, default=5.4, help="Soft time budget in hours; 0 disables it.")
    p.add_argument("--permute-labels", action="store_true", help="Train shuffled-target null baseline.")
    p.add_argument("--eval-test-only", action="store_true", help="Final ONCE-only frozen test evaluation.")
    p.add_argument("--checkpoint", type=str, default="", help="Checkpoint path for --eval-test-only.")
    return p


def main(argv: Optional[Sequence[str]] = None) -> int:
    args = build_arg_parser().parse_args(argv)
    if args.eval_test_only:
        evaluate_frozen_test_once(args)
    else:
        train_and_validate(args)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
