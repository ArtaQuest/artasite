#!/usr/bin/env python3
"""CP-2 (#466): Sharded Kaggle frozen-embedding extractor for Chrono Phasor.

Extracts frozen image embeddings for the `turkish-female-names-famousbirthdays`
dataset (114,536 images, 32,049 persons) across configurable SOTA vision
backbones (`timm`, `open_clip`, `transformers`, plus a deterministic CPU `fake`
backbone for unit tests). Sharding is deterministic by image so three Kaggle
accounts (`arash0ash`, `ashranet`, `artafather`) can run disjoint shards in
parallel and resume safely.

No credentials or tokens are ever written to logs, manifests, or repo files.
"""

from __future__ import annotations

import argparse
import csv
import datetime as dt
import functools
import hashlib
import importlib
import json
import os
import re
import sys
import tempfile
import time
import urllib.parse
import zipfile
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Sequence, Tuple

import numpy as np
from PIL import Image, ImageOps


SCHEMA_VERSION = "1.0"
DEFAULT_HF_REPO = "artaquest/turkish-female-names-famousbirthdays"
DEFAULT_HF_FILENAME = "turkish_female_famousbirthdays.zip"

# Configurable registry of SOTA backbones. Additional backbones can be supplied
# via --backbones-config <json> or explicit `<backend>:<model_id>` specs.
BACKBONE_REGISTRY: Dict[str, Dict[str, Any]] = {
    "siglip2-so400m": {
        "backend": "transformers",
        "model_id": "google/siglip2-so400m-patch14-384",
        "input_size": 384,
        "expected_dim": 1152,
        "description": "SigLIP 2 So400m patch14 384px vision tower (transformers)",
    },
    "dinov2-large-reg": {
        "backend": "timm",
        "model_id": "vit_large_patch14_reg4_dinov2.lvd142m",
        "input_size": 518,
        "expected_dim": 1024,
        "description": "DINOv2-L/14 with 4 register tokens (timm)",
    },
    "eva02-large": {
        "backend": "timm",
        "model_id": "eva02_large_patch14_448.mim_m38m_ft_in22k_in1k",
        "input_size": 448,
        "expected_dim": 1024,
        "description": "EVA-02 Large patch14 448px (timm)",
    },
    "convnextv2-large": {
        "backend": "timm",
        "model_id": "convnextv2_large.fcmae_ft_in22k_in1k_384",
        "input_size": 384,
        "expected_dim": 1536,
        "description": "ConvNeXt-V2 Large 384px (timm)",
    },
    "clip-vit-l14": {
        "backend": "open_clip",
        "model_id": "ViT-L-14",
        "pretrained": "datacomp_xl_s13b_b90k",
        "input_size": 224,
        "expected_dim": 768,
        "description": "OpenCLIP ViT-L/14 DataComp-XL (open_clip)",
    },
    "fake": {
        "backend": "fake",
        "model_id": "fake-deterministic-v1",
        "input_size": 16,
        "expected_dim": 16,
        "description": "Deterministic CPU-only pixel-projection backbone for tests",
    },
}

MANIFEST_COLUMNS = [
    "row_index",
    "global_index",
    "person_id",
    "rel_path",
    "shard_index",
    "shard_count",
    "source_kind",
    "status",
    "error",
]


@dataclass(frozen=True)
class ImageRecord:
    """Canonical image entry prior to embedding extraction."""

    person_id: str
    rel_path: str
    image_path: Path
    source_kind: str = "full"  # "full" or "crop"
    global_index: int = -1


def default_work_dir() -> Path:
    """Return a scratch work directory outside output_dir (e.g. /tmp/cp2_work)."""
    return Path(tempfile.gettempdir()) / "cp2_work"


def sanitize_backbone_name(name: str) -> str:
    """Convert a backbone identifier into a safe directory slug."""
    cleaned = re.sub(r"[^A-Za-z0-9._-]+", "-", name.strip()).strip("-._")
    if not cleaned:
        raise ValueError(f"Invalid backbone name: {name!r}")
    return cleaned


@functools.lru_cache(maxsize=1)
def _try_cp1_map_photo_path() -> Optional[Callable[[str], str]]:
    """Use CP-1 (#465)'s path mapper if available in the repository."""
    parents = Path(__file__).resolve().parents
    if len(parents) <= 2:
        return None
    data_dir = parents[2] / "data"
    if not (data_dir / "chrono_data.py").is_file():
        return None
    if str(data_dir) not in sys.path:
        sys.path.insert(0, str(data_dir))
    try:
        mod = importlib.import_module("chrono_data")
    except Exception:
        return None
    fn = getattr(mod, "map_photo_path", None)
    return fn if callable(fn) else None


def map_photo_path(raw_path: str) -> str:
    """Map an absolute or relative dataset photo path to `photos/<slug>/<file>`.

    Matches the documented layout in `research/chrono-phasor/data/README.md`:
        /workspace/turkish-names/famousbirthdays/photos/<slug>/<slug>_N.jpg
          -> photos/<slug>/<slug>_N.jpg
    """
    if not isinstance(raw_path, str) or not raw_path.strip():
        raise ValueError("Empty photo path")
    normalized = raw_path.strip().replace("\\", "/")
    parts = [p for p in normalized.split("/") if p]
    if ".." in parts:
        raise ValueError(f"Unsafe path traversal in photo path: {raw_path!r}")

    cp1_fn = _try_cp1_map_photo_path()
    if cp1_fn is not None:
        mapped = str(cp1_fn(raw_path)).strip().replace("\\", "/")
        if mapped.startswith("photos/") and ".." not in mapped.split("/"):
            return mapped

    marker = "/photos/"
    if marker in normalized:
        suffix = normalized.split(marker, 1)[1].lstrip("/")
        if not suffix:
            raise ValueError(f"Missing relative photo path after /photos/: {raw_path!r}")
        return f"photos/{suffix}"
    if normalized.startswith("photos/"):
        return normalized
    raise ValueError(
        f"Photo path must contain '/photos/' or start with 'photos/': {raw_path!r}"
    )


def extract_person_id(profile_url: str, rel_path: Optional[str] = None) -> str:
    """Extract person slug from `profile_url`, falling back to `photos/<slug>/...`.

    Strips trailing `.html`/`.htm` extensions so IDs match CP-1 and photo folders.
    """
    if isinstance(profile_url, str) and profile_url.strip():
        parsed = urllib.parse.urlparse(profile_url.strip())
        segments = [seg for seg in parsed.path.split("/") if seg]
        if segments:
            slug = re.sub(r"\.html?$", "", segments[-1].strip(), flags=re.IGNORECASE)
            if slug:
                return slug
    if rel_path:
        parts = rel_path.replace("\\", "/").split("/")
        if len(parts) >= 3 and parts[0] == "photos" and parts[1]:
            return parts[1]
    raise ValueError(
        f"Could not determine person_id from profile_url={profile_url!r}, rel_path={rel_path!r}"
    )


def _resolve_crop_or_full(
    input_root: Path,
    rel_path: str,
    crops_root: Optional[Path],
    explicit_crop_path: Optional[str] = None,
) -> Tuple[Path, str]:
    """Return `(resolved_image_path, source_kind)` preferring face crops if present."""
    if explicit_crop_path and explicit_crop_path.strip():
        raw = explicit_crop_path.strip().replace("\\", "/")
        if ".." not in raw.split("/"):
            candidates = []
            if crops_root is not None:
                candidates.append(crops_root / raw)
            candidates.append(input_root / raw)
            p_raw = Path(raw)
            if p_raw.is_absolute():
                candidates.append(p_raw)
            for cand in candidates:
                if cand.is_file():
                    return cand, "crop"

    effective_crops = crops_root
    if effective_crops is None:
        default_crops = input_root / "crops"
        if default_crops.is_dir():
            effective_crops = default_crops

    if effective_crops is not None:
        rel_no_photos = (
            rel_path[len("photos/") :] if rel_path.startswith("photos/") else rel_path
        )
        for cand in (effective_crops / rel_path, effective_crops / rel_no_photos):
            if cand.is_file():
                return cand, "crop"

    return input_root / rel_path, "full"


def load_image_records(
    input_root: Path,
    images_csv: Optional[Path] = None,
    crops_root: Optional[Path] = None,
) -> List[ImageRecord]:
    """Load and canonically sort all dataset image records.

    Prefers CP-1's `images.csv` when supplied or present in `input_root`;
    otherwise reads `people.csv` per `research/chrono-phasor/data/README.md`.
    """
    input_root = Path(input_root)
    if images_csv is None:
        candidate_csv = input_root / "images.csv"
        if candidate_csv.is_file():
            images_csv = candidate_csv

    dedup: Dict[str, ImageRecord] = {}

    if images_csv is not None:
        images_csv = Path(images_csv)
        with images_csv.open("r", encoding="utf-8", newline="") as f:
            reader = csv.DictReader(f)
            for row in reader:
                raw_rel = (row.get("rel_path") or row.get("photo_path") or "").strip()
                if not raw_rel:
                    continue
                rel_path = map_photo_path(raw_rel)
                person_id = (row.get("person_id") or row.get("slug") or "").strip()
                if not person_id:
                    person_id = extract_person_id(row.get("profile_url", ""), rel_path)
                explicit_crop = (row.get("crop_path") or "").strip() or None
                img_path, source_kind = _resolve_crop_or_full(
                    input_root, rel_path, crops_root, explicit_crop
                )
                rec = ImageRecord(
                    person_id=person_id,
                    rel_path=rel_path,
                    image_path=img_path,
                    source_kind=source_kind,
                )
                if rel_path not in dedup or (rec.person_id < dedup[rel_path].person_id):
                    dedup[rel_path] = rec
    else:
        people_csv = input_root / "people.csv"
        if not people_csv.is_file():
            raise FileNotFoundError(
                f"Neither images.csv nor people.csv found under {input_root}"
            )
        with people_csv.open("r", encoding="utf-8", newline="") as f:
            reader = csv.DictReader(f)
            for row in reader:
                profile_url = row.get("profile_url", "")
                raw_list = (row.get("photo_paths") or "").strip()
                raw_paths = [p.strip() for p in raw_list.split("|") if p.strip()]
                if not raw_paths:
                    single = (row.get("photo_path") or "").strip()
                    if single:
                        raw_paths = [single]
                for raw_p in raw_paths:
                    rel_path = map_photo_path(raw_p)
                    person_id = extract_person_id(profile_url, rel_path)
                    img_path, source_kind = _resolve_crop_or_full(
                        input_root, rel_path, crops_root
                    )
                    rec = ImageRecord(
                        person_id=person_id,
                        rel_path=rel_path,
                        image_path=img_path,
                        source_kind=source_kind,
                    )
                    if rel_path not in dedup or (
                        rec.person_id < dedup[rel_path].person_id
                    ):
                        dedup[rel_path] = rec

    ordered = sorted(dedup.values(), key=lambda r: (r.rel_path, r.person_id))
    return [
        ImageRecord(
            person_id=r.person_id,
            rel_path=r.rel_path,
            image_path=r.image_path,
            source_kind=r.source_kind,
            global_index=idx,
        )
        for idx, r in enumerate(ordered)
    ]


def select_shard(
    records: Sequence[ImageRecord],
    shard_index: int,
    shard_count: int,
) -> List[ImageRecord]:
    """Deterministically partition canonical image records into disjoint shards.

    Uses strided assignment (`idx % shard_count == shard_index`) so every shard
    receives a balanced slice of images and sizes differ by at most 1.
    """
    if isinstance(shard_count, bool) or not isinstance(shard_count, int) or shard_count < 1:
        raise ValueError(f"shard_count must be an integer >= 1, got {shard_count!r}")
    if (
        isinstance(shard_index, bool)
        or not isinstance(shard_index, int)
        or shard_index < 0
        or shard_index >= shard_count
    ):
        raise ValueError(
            f"shard_index must satisfy 0 <= shard_index < {shard_count}, got {shard_index!r}"
        )

    out: List[ImageRecord] = []
    for idx, rec in enumerate(records):
        g_idx = rec.global_index if rec.global_index >= 0 else idx
        if g_idx % shard_count == shard_index:
            if rec.global_index < 0:
                out.append(
                    ImageRecord(
                        person_id=rec.person_id,
                        rel_path=rec.rel_path,
                        image_path=rec.image_path,
                        source_kind=rec.source_kind,
                        global_index=g_idx,
                    )
                )
            else:
                out.append(rec)
    return out


def safe_extract_zip(zip_path: Path, dest_dir: Path) -> Path:
    """Safely extract a dataset zip archive, blocking Zip Slip path traversal."""
    zip_path = Path(zip_path)
    dest_dir = Path(dest_dir)
    sentinel = dest_dir / ".extracted_ok"
    if not sentinel.is_file():
        dest_dir.mkdir(parents=True, exist_ok=True)
        resolved_dest = dest_dir.resolve()
        with zipfile.ZipFile(zip_path, "r") as zf:
            for info in zf.infolist():
                member_name = info.filename
                if member_name.startswith("/") or member_name.startswith("\\"):
                    raise ValueError(f"Unsafe absolute path in zip: {member_name!r}")
                target = (dest_dir / member_name).resolve()
                try:
                    target.relative_to(resolved_dest)
                except ValueError as exc:
                    raise ValueError(
                        f"Zip Slip path traversal detected: {member_name!r}"
                    ) from exc
            zf.extractall(dest_dir)
        sentinel.write_text(f"extracted from {zip_path.name}\n", encoding="utf-8")

    return _locate_dataset_dir(dest_dir)


def _locate_dataset_dir(root: Path) -> Path:
    """Locate the directory containing `images.csv` or `people.csv`."""
    if (root / "images.csv").is_file() or (root / "people.csv").is_file():
        return root
    for child in sorted(root.iterdir()):
        if child.is_dir() and (
            (child / "images.csv").is_file() or (child / "people.csv").is_file()
        ):
            return child
    raise FileNotFoundError(
        f"Extracted directory {root} does not contain people.csv or images.csv"
    )


def get_hf_token() -> Optional[str]:
    """Read HF token from environment or Kaggle UserSecretsClient (never logged)."""
    env_tok = os.environ.get("HF_TOKEN", "").strip()
    if env_tok:
        return env_tok
    try:
        from kaggle_secrets import UserSecretsClient  # type: ignore

        tok = UserSecretsClient().get_secret("HF_TOKEN")
        if tok and str(tok).strip():
            return str(tok).strip()
    except Exception:
        return None
    return None


def resolve_dataset_root(
    input_root: Optional[Path],
    work_dir: Path,
    hf_repo: str = DEFAULT_HF_REPO,
    hf_filename: str = DEFAULT_HF_FILENAME,
    kaggle_input_root: Path = Path("/kaggle/input"),
) -> Path:
    """Resolve dataset directory from local path, Kaggle mirror, or Hugging Face."""
    extract_dir = Path(work_dir) / "dataset_extracted"

    if input_root is not None:
        root = Path(input_root)
        if not root.exists():
            raise FileNotFoundError(f"input_root does not exist: {root}")
        if root.is_file() and root.suffix.lower() == ".zip":
            return safe_extract_zip(root, extract_dir)
        if (root / "images.csv").is_file() or (root / "people.csv").is_file():
            return root
        zips = sorted(root.glob("*.zip"))
        if zips:
            return safe_extract_zip(zips[0], extract_dir)
        return _locate_dataset_dir(root)

    if kaggle_input_root.is_dir():
        for child in sorted(kaggle_input_root.iterdir()):
            if not child.is_dir():
                continue
            if (child / "images.csv").is_file() or (child / "people.csv").is_file():
                return child
            zips = sorted(child.glob("*.zip"))
            if zips:
                return safe_extract_zip(zips[0], extract_dir)
            try:
                return _locate_dataset_dir(child)
            except FileNotFoundError:
                continue

    token = get_hf_token()
    if not token:
        raise RuntimeError(
            "No local/Kaggle dataset found and HF_TOKEN is not set in environment "
            "or Kaggle Secrets."
        )
    try:
        from huggingface_hub import hf_hub_download  # type: ignore
    except ImportError as exc:
        raise RuntimeError(
            "huggingface_hub is required to download the private HF dataset"
        ) from exc

    hf_cache = Path(work_dir) / "hf_cache"
    hf_cache.mkdir(parents=True, exist_ok=True)
    zip_local = Path(
        hf_hub_download(
            repo_id=hf_repo,
            filename=hf_filename,
            repo_type="dataset",
            token=token,
            local_dir=str(hf_cache),
        )
    )
    return safe_extract_zip(zip_local, extract_dir)


def load_backbone_registry(config_path: Optional[Path] = None) -> Dict[str, Dict[str, Any]]:
    """Return default backbone registry merged with optional JSON override file."""
    registry = {k: dict(v) for k, v in BACKBONE_REGISTRY.items()}
    if config_path is not None:
        raw = json.loads(Path(config_path).read_text(encoding="utf-8"))
        if not isinstance(raw, dict):
            raise ValueError("Backbones config JSON must be a mapping of name -> spec")
        for key, spec in raw.items():
            if not isinstance(spec, dict) or "backend" not in spec or "model_id" not in spec:
                raise ValueError(
                    f"Backbone config entry {key!r} must define 'backend' and 'model_id'"
                )
            registry[key] = dict(spec)
    return registry


def resolve_backbone_spec(
    backbone_arg: str,
    registry: Optional[Dict[str, Dict[str, Any]]] = None,
) -> Dict[str, Any]:
    """Resolve a backbone name or inline `<backend>:<model_id>` spec."""
    reg = registry if registry is not None else BACKBONE_REGISTRY
    if backbone_arg in reg:
        spec = dict(reg[backbone_arg])
        spec["name"] = backbone_arg
        spec["slug"] = sanitize_backbone_name(backbone_arg)
        return spec

    if ":" in backbone_arg:
        backend, rest = backbone_arg.split(":", 1)
        backend = backend.strip().lower()
        rest = rest.strip()
        if backend not in {"timm", "open_clip", "transformers", "fake"} or not rest:
            raise ValueError(f"Unsupported inline backbone spec: {backbone_arg!r}")
        spec = {
            "name": backbone_arg,
            "slug": sanitize_backbone_name(backbone_arg),
            "backend": backend,
            "model_id": rest,
        }
        if backend == "open_clip" and "::" in rest:
            model_id, pretrained = rest.split("::", 1)
            spec["model_id"] = model_id.strip()
            spec["pretrained"] = pretrained.strip()
        return spec

    available = ", ".join(sorted(reg.keys()))
    raise ValueError(
        f"Unknown backbone {backbone_arg!r}. Available: {available} "
        "(or pass '<backend>:<model_id>')."
    )


def expected_weights_id(spec: Dict[str, Any]) -> str:
    """Return canonical weights identifier matching adapter metadata."""
    if spec.get("backend") == "open_clip":
        return f"{spec['model_id']}::{spec.get('pretrained', 'openai')}"
    return str(spec["model_id"])


class BackboneAdapter:
    """Uniform interface over vision embedding backbones."""

    def embed_pil_batch(self, images: List[Image.Image]) -> np.ndarray:
        raise NotImplementedError

    def metadata(self) -> Dict[str, Any]:
        raise NotImplementedError


class FakeBackboneAdapter(BackboneAdapter):
    """Deterministic CPU-only pixel-projection backbone for fast unit tests."""

    def __init__(self, spec: Dict[str, Any]):
        self.model_id = str(spec.get("model_id", "fake-deterministic-v1"))
        self.image_size = int(spec.get("input_size", 16))
        self.dim = int(spec.get("expected_dim", 16))
        rng = np.random.default_rng(20261229)
        self._proj = rng.standard_normal(
            (self.image_size * self.image_size * 3, self.dim), dtype=np.float32
        ) / np.sqrt(self.image_size * self.image_size * 3)

    def embed_pil_batch(self, images: List[Image.Image]) -> np.ndarray:
        if not images:
            return np.empty((0, self.dim), dtype=np.float32)
        rows = []
        for img in images:
            resized = img.resize((self.image_size, self.image_size), Image.BILINEAR)
            arr = np.asarray(resized, dtype=np.float32) / 255.0
            rows.append(arr.reshape(-1))
        mat = np.stack(rows, axis=0)
        return (mat @ self._proj).astype(np.float32, copy=False)

    def metadata(self) -> Dict[str, Any]:
        return {
            "backend": "fake",
            "weights_id": self.model_id,
            "image_size": [self.image_size, self.image_size],
            "preprocessing": {
                "resize": [self.image_size, self.image_size],
                "interpolation": "bilinear",
                "scale": "1/255",
            },
            "embedding_dim": self.dim,
            "device": "cpu",
            "mixed_precision": "fp32",
        }


def _select_torch_device(device_arg: str) -> Tuple[Any, str, int]:
    import torch  # type: ignore

    if device_arg == "auto":
        use_cuda = torch.cuda.is_available()
    elif device_arg.startswith("cuda"):
        use_cuda = True
    else:
        use_cuda = False

    if use_cuda and torch.cuda.is_available():
        if device_arg.startswith("cuda:"):
            dev = torch.device(device_arg)
            idx = dev.index if dev.index is not None else 0
            gpu_name = torch.cuda.get_device_name(idx)
            return dev, f"cuda:{idx} ({gpu_name})", 1
        n_gpu = torch.cuda.device_count()
        gpu_name = torch.cuda.get_device_name(0)
        dev = torch.device("cuda:0")
        desc = f"cuda:0 ({gpu_name})" + (f" x{n_gpu}" if n_gpu > 1 else "")
        return dev, desc, n_gpu
    return torch.device("cpu"), "cpu", 0


class TimmBackboneAdapter(BackboneAdapter):
    """timm frozen feature extractor with DataParallel and AMP support."""

    def __init__(self, spec: Dict[str, Any], device_arg: str, precision: str, data_parallel: bool):
        import timm  # type: ignore
        import torch  # type: ignore

        self._torch = torch
        self.spec = spec
        self.device, self.device_desc, self.n_gpu = _select_torch_device(device_arg)
        self.use_amp = self.device.type == "cuda" and precision in {"fp16", "bf16"}
        self.amp_dtype = (
            torch.bfloat16 if precision == "bf16" else torch.float16
        )

        model = timm.create_model(spec["model_id"], pretrained=True, num_classes=0)
        model.eval().to(self.device)
        data_cfg = timm.data.resolve_model_data_config(model)
        self.transform = timm.data.create_transform(**data_cfg, is_training=False)
        self.data_cfg = {
            k: (list(v) if isinstance(v, tuple) else v) for k, v in data_cfg.items()
        }
        self.embedding_dim = int(getattr(model, "num_features", spec.get("expected_dim", 0)))

        if data_parallel and self.n_gpu > 1:
            model = torch.nn.DataParallel(model)
        self.model = model

    def embed_pil_batch(self, images: List[Image.Image]) -> np.ndarray:
        torch = self._torch
        tensors = torch.stack([self.transform(img) for img in images], dim=0).to(
            self.device, non_blocking=(self.device.type == "cuda")
        )
        with torch.inference_mode():
            if self.use_amp:
                with torch.amp.autocast("cuda", dtype=self.amp_dtype):
                    feats = self.model(tensors)
            else:
                feats = self.model(tensors)
        if feats.ndim > 2:
            feats = feats.mean(dim=tuple(range(2, feats.ndim)))
        out = feats.detach().float().cpu().numpy()
        self.embedding_dim = int(out.shape[1])
        return out

    def metadata(self) -> Dict[str, Any]:
        input_size = self.data_cfg.get("input_size", [3, self.spec.get("input_size", 0), self.spec.get("input_size", 0)])
        hw = list(input_size[1:]) if isinstance(input_size, list) and len(input_size) == 3 else input_size
        return {
            "backend": "timm",
            "weights_id": self.spec["model_id"],
            "image_size": hw,
            "preprocessing": self.data_cfg,
            "embedding_dim": self.embedding_dim,
            "device": self.device_desc,
            "mixed_precision": str(self.amp_dtype).replace("torch.", "") if self.use_amp else "fp32",
        }


class OpenClipBackboneAdapter(BackboneAdapter):
    """open_clip frozen image encoder with DataParallel and AMP support."""

    def __init__(self, spec: Dict[str, Any], device_arg: str, precision: str, data_parallel: bool):
        import open_clip  # type: ignore
        import torch  # type: ignore

        self._torch = torch
        self.spec = spec
        self.device, self.device_desc, self.n_gpu = _select_torch_device(device_arg)
        self.use_amp = self.device.type == "cuda" and precision in {"fp16", "bf16"}
        self.amp_dtype = torch.bfloat16 if precision == "bf16" else torch.float16

        pretrained = spec.get("pretrained", "openai")
        base_model, _, preprocess = open_clip.create_model_and_transforms(
            spec["model_id"], pretrained=pretrained
        )
        base_model.eval().to(self.device)
        self.preprocess = preprocess
        self.pretrained = pretrained
        self.embedding_dim = int(spec.get("expected_dim", 0))

        class _ImageEncoderWrapper(torch.nn.Module):
            def __init__(self, m: Any):
                super().__init__()
                self.m = m

            def forward(self, x: Any) -> Any:
                return self.m.encode_image(x)

        wrapper: Any = _ImageEncoderWrapper(base_model).eval().to(self.device)
        if data_parallel and self.n_gpu > 1:
            wrapper = torch.nn.DataParallel(wrapper)
        self.model = wrapper

    def embed_pil_batch(self, images: List[Image.Image]) -> np.ndarray:
        torch = self._torch
        tensors = torch.stack([self.preprocess(img) for img in images], dim=0).to(
            self.device, non_blocking=(self.device.type == "cuda")
        )
        with torch.inference_mode():
            if self.use_amp:
                with torch.amp.autocast("cuda", dtype=self.amp_dtype):
                    feats = self.model(tensors)
            else:
                feats = self.model(tensors)
        out = feats.detach().float().cpu().numpy()
        self.embedding_dim = int(out.shape[1])
        return out

    def metadata(self) -> Dict[str, Any]:
        size = self.spec.get("input_size", 224)
        return {
            "backend": "open_clip",
            "weights_id": f"{self.spec['model_id']}::{self.pretrained}",
            "image_size": [size, size] if isinstance(size, int) else size,
            "preprocessing": {"transform": repr(self.preprocess)},
            "embedding_dim": self.embedding_dim,
            "device": self.device_desc,
            "mixed_precision": str(self.amp_dtype).replace("torch.", "") if self.use_amp else "fp32",
        }


class TransformersBackboneAdapter(BackboneAdapter):
    """Hugging Face transformers frozen vision encoder (e.g. SigLIP2)."""

    def __init__(self, spec: Dict[str, Any], device_arg: str, precision: str, data_parallel: bool):
        import torch  # type: ignore
        from transformers import AutoImageProcessor, AutoModel  # type: ignore

        self._torch = torch
        self.spec = spec
        self.device, self.device_desc, self.n_gpu = _select_torch_device(device_arg)
        self.use_amp = self.device.type == "cuda" and precision in {"fp16", "bf16"}
        self.amp_dtype = torch.bfloat16 if precision == "bf16" else torch.float16

        self.processor = AutoImageProcessor.from_pretrained(spec["model_id"])
        base_model = AutoModel.from_pretrained(spec["model_id"]).eval().to(self.device)
        self.embedding_dim = int(spec.get("expected_dim", 0))

        class _VisionWrapper(torch.nn.Module):
            def __init__(self, m: Any):
                super().__init__()
                self.m = m

            def forward(self, pixel_values: Any) -> Any:
                if hasattr(self.m, "get_image_features"):
                    out = self.m.get_image_features(pixel_values=pixel_values)
                else:
                    out = self.m(pixel_values=pixel_values)
                if isinstance(out, torch.Tensor):
                    return out
                if hasattr(out, "pooler_output") and out.pooler_output is not None:
                    return out.pooler_output
                if hasattr(out, "last_hidden_state") and out.last_hidden_state is not None:
                    return out.last_hidden_state.mean(dim=1)
                raise TypeError(f"Unsupported vision output type: {type(out).__name__}")

        wrapper: Any = _VisionWrapper(base_model).eval().to(self.device)
        if data_parallel and self.n_gpu > 1:
            wrapper = torch.nn.DataParallel(wrapper)
        self.model = wrapper

    def embed_pil_batch(self, images: List[Image.Image]) -> np.ndarray:
        torch = self._torch
        inputs = self.processor(images=images, return_tensors="pt")
        pixel_values = inputs["pixel_values"].to(
            self.device, non_blocking=(self.device.type == "cuda")
        )
        with torch.inference_mode():
            if self.use_amp:
                with torch.amp.autocast("cuda", dtype=self.amp_dtype):
                    feats = self.model(pixel_values)
            else:
                feats = self.model(pixel_values)
        out = feats.detach().float().cpu().numpy()
        self.embedding_dim = int(out.shape[1])
        return out

    def metadata(self) -> Dict[str, Any]:
        proc_dict = self.processor.to_dict() if hasattr(self.processor, "to_dict") else {}
        size = proc_dict.get("size", self.spec.get("input_size", 0))
        return {
            "backend": "transformers",
            "weights_id": self.spec["model_id"],
            "image_size": size,
            "preprocessing": {
                k: proc_dict[k]
                for k in ("size", "crop_size", "image_mean", "image_std", "do_resize", "do_center_crop", "resample")
                if k in proc_dict
            },
            "embedding_dim": self.embedding_dim,
            "device": self.device_desc,
            "mixed_precision": str(self.amp_dtype).replace("torch.", "") if self.use_amp else "fp32",
        }


def build_backbone(
    spec: Dict[str, Any],
    device: str = "auto",
    precision: str = "fp16",
    data_parallel: bool = True,
) -> BackboneAdapter:
    """Instantiate the requested backbone adapter."""
    backend = spec["backend"]
    if backend == "fake":
        return FakeBackboneAdapter(spec)
    if backend == "timm":
        return TimmBackboneAdapter(spec, device, precision, data_parallel)
    if backend == "open_clip":
        return OpenClipBackboneAdapter(spec, device, precision, data_parallel)
    if backend == "transformers":
        return TransformersBackboneAdapter(spec, device, precision, data_parallel)
    raise ValueError(f"Unsupported backend: {backend!r}")


def collect_library_versions() -> Dict[str, str]:
    """Collect installed library versions without forcing optional imports."""
    versions: Dict[str, str] = {
        "python": sys.version.split()[0],
        "numpy": getattr(np, "__version__", "unknown"),
    }
    try:
        import PIL

        versions["pillow"] = getattr(PIL, "__version__", "unknown")
    except Exception:
        versions["pillow"] = "not_installed"

    for mod_name in ("torch", "timm", "open_clip", "transformers", "huggingface_hub", "pyarrow"):
        try:
            import importlib.metadata as importlib_metadata

            versions[mod_name] = importlib_metadata.version(
                "open_clip_torch" if mod_name == "open_clip" else mod_name
            )
        except Exception:
            versions[mod_name] = "not_installed"
    return versions


def shard_output_paths(
    output_dir: Path,
    backbone_slug: str,
    shard_index: int,
    shard_count: int,
    manifest_format: str = "csv",
) -> Dict[str, Path]:
    """Return canonical output paths for a shard."""
    if manifest_format not in {"csv", "parquet"}:
        raise ValueError(f"manifest_format must be 'csv' or 'parquet', got {manifest_format!r}")
    base_dir = Path(output_dir) / "embeddings" / backbone_slug
    stem = f"shard-{shard_index}-of-{shard_count}"
    return {
        "dir": base_dir,
        "npy": base_dir / f"{stem}.npy",
        "manifest": base_dir / f"{stem}.manifest.{manifest_format}",
        "run_json": base_dir / f"{stem}.run.json",
    }


def is_shard_complete(
    paths: Dict[str, Path],
    backbone_slug: str,
    shard_index: int,
    shard_count: int,
    expected_rows: int,
    dtype_name: str,
    expected_weights: Optional[str] = None,
    expected_l2_normalized: Optional[bool] = None,
) -> bool:
    """Return True if all shard artifacts exist and match the requested config."""
    if not (
        paths["npy"].is_file()
        and paths["manifest"].is_file()
        and paths["run_json"].is_file()
    ):
        return False
    try:
        meta = json.loads(paths["run_json"].read_text(encoding="utf-8"))
    except Exception:
        return False
    if meta.get("completed") is not True:
        return False
    if meta.get("backbone_slug") != backbone_slug:
        return False
    if meta.get("shard_index") != shard_index or meta.get("shard_count") != shard_count:
        return False
    if meta.get("shard_images") != expected_rows:
        return False
    if meta.get("dtype") != dtype_name:
        return False
    if expected_weights is not None and meta.get("weights_id") != expected_weights:
        return False
    if (
        expected_l2_normalized is not None
        and meta.get("l2_normalized") is not bool(expected_l2_normalized)
    ):
        return False
    try:
        arr = np.load(paths["npy"], mmap_mode="r")
        if arr.ndim != 2 or arr.shape[0] != expected_rows:
            return False
        if str(arr.dtype) != dtype_name:
            return False
    except Exception:
        return False
    return True


def _sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def _atomic_write_npy(path: Path, arr: np.ndarray) -> str:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(dir=str(path.parent), prefix=".tmp_npy_", suffix=".npy")
    tmp_path = Path(tmp_name)
    try:
        with os.fdopen(fd, "wb") as f:
            np.save(f, arr)
        digest = _sha256_file(tmp_path)
        os.replace(tmp_path, path)
        return digest
    except Exception:
        tmp_path.unlink(missing_ok=True)
        raise


def _atomic_write_manifest(
    path: Path,
    rows: List[Dict[str, Any]],
    manifest_format: str,
) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(
        dir=str(path.parent), prefix=".tmp_manifest_", suffix=f".{manifest_format}"
    )
    os.close(fd)
    tmp_path = Path(tmp_name)
    try:
        if manifest_format == "csv":
            with tmp_path.open("w", encoding="utf-8", newline="") as f:
                writer = csv.DictWriter(f, fieldnames=MANIFEST_COLUMNS)
                writer.writeheader()
                for row in rows:
                    writer.writerow({k: row[k] for k in MANIFEST_COLUMNS})
        else:
            try:
                import pyarrow as pa  # type: ignore
                import pyarrow.parquet as pq  # type: ignore
            except ImportError as exc:
                raise RuntimeError(
                    "pyarrow is required when --manifest-format=parquet"
                ) from exc
            cols = {k: [r[k] for r in rows] for k in MANIFEST_COLUMNS}
            pq.write_table(pa.table(cols), tmp_path)
        os.replace(tmp_path, path)
    except Exception:
        tmp_path.unlink(missing_ok=True)
        raise


def _atomic_write_json(path: Path, payload: Dict[str, Any]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(dir=str(path.parent), prefix=".tmp_json_", suffix=".json")
    tmp_path = Path(tmp_name)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as f:
            json.dump(payload, f, indent=2, sort_keys=True)
            f.write("\n")
        os.replace(tmp_path, path)
    except Exception:
        tmp_path.unlink(missing_ok=True)
        raise


def _open_rgb_image(path: Path) -> Image.Image:
    with Image.open(path) as img:
        transposed = ImageOps.exif_transpose(img)
        return transposed.convert("RGB")


def _l2_normalize(arr: np.ndarray) -> np.ndarray:
    norms = np.linalg.norm(arr, axis=1, keepdims=True)
    safe_norms = np.where(norms > 0.0, norms, 1.0)
    return arr / safe_norms


def run_shard(
    *,
    backbone: str,
    shard_index: int,
    shard_count: int,
    input_root: Optional[Path],
    output_dir: Path,
    batch_size: int = 64,
    dtype: str = "float16",
    l2_normalize: bool = True,
    manifest_format: str = "csv",
    device: str = "auto",
    precision: str = "fp16",
    data_parallel: bool = True,
    images_csv: Optional[Path] = None,
    crops_root: Optional[Path] = None,
    backbones_config: Optional[Path] = None,
    work_dir: Optional[Path] = None,
    hf_repo: str = DEFAULT_HF_REPO,
    hf_filename: str = DEFAULT_HF_FILENAME,
    force: bool = False,
    backbone_factory: Optional[Callable[[Dict[str, Any]], BackboneAdapter]] = None,
) -> Dict[str, Any]:
    """Execute embedding extraction for a single shard with resume support."""
    if dtype not in {"float16", "float32"}:
        raise ValueError(f"dtype must be 'float16' or 'float32', got {dtype!r}")
    if batch_size < 1:
        raise ValueError(f"batch_size must be >= 1, got {batch_size!r}")

    registry = load_backbone_registry(backbones_config)
    spec = resolve_backbone_spec(backbone, registry)
    backbone_slug = spec["slug"]

    effective_work = Path(work_dir) if work_dir is not None else default_work_dir()
    dataset_root = resolve_dataset_root(
        input_root=input_root,
        work_dir=effective_work,
        hf_repo=hf_repo,
        hf_filename=hf_filename,
    )
    all_records = load_image_records(
        dataset_root, images_csv=images_csv, crops_root=crops_root
    )
    shard_records = select_shard(all_records, shard_index, shard_count)
    paths = shard_output_paths(
        Path(output_dir), backbone_slug, shard_index, shard_count, manifest_format
    )

    if not force and is_shard_complete(
        paths,
        backbone_slug,
        shard_index,
        shard_count,
        len(shard_records),
        dtype,
        expected_weights=expected_weights_id(spec),
        expected_l2_normalized=bool(l2_normalize),
    ):
        existing_meta = json.loads(paths["run_json"].read_text(encoding="utf-8"))
        return {
            "skipped": True,
            "paths": {k: str(v) for k, v in paths.items()},
            "run_manifest": existing_meta,
        }

    started_utc = dt.datetime.now(dt.timezone.utc).isoformat()
    t0 = time.perf_counter()

    if backbone_factory is not None:
        adapter = backbone_factory(spec)
    else:
        adapter = build_backbone(
            spec, device=device, precision=precision, data_parallel=data_parallel
        )

    np_dtype = np.float16 if dtype == "float16" else np.float32
    n_shard = len(shard_records)
    manifest_rows: List[Dict[str, Any]] = []
    embeddings_blocks: List[np.ndarray] = []
    emb_dim: Optional[int] = None
    ok_count = 0
    failed_count = 0
    crop_count = 0
    full_count = 0

    for start in range(0, n_shard, batch_size):
        batch_recs = shard_records[start : start + batch_size]
        pil_images: List[Image.Image] = []
        valid_positions: List[int] = []
        batch_errors: Dict[int, str] = {}

        for local_i, rec in enumerate(batch_recs):
            if rec.source_kind == "crop":
                crop_count += 1
            else:
                full_count += 1
            try:
                pil_images.append(_open_rgb_image(rec.image_path))
                valid_positions.append(local_i)
            except Exception as exc:
                batch_errors[local_i] = f"{type(exc).__name__}: {exc}"

        valid_feats: Optional[np.ndarray] = None
        if pil_images:
            raw_feats = np.asarray(adapter.embed_pil_batch(pil_images), dtype=np.float32)
            if raw_feats.ndim != 2 or raw_feats.shape[0] != len(pil_images):
                raise RuntimeError(
                    f"Backbone returned shape {raw_feats.shape}, expected ({len(pil_images)}, D)"
                )
            if l2_normalize:
                raw_feats = _l2_normalize(raw_feats)
            valid_feats = raw_feats.astype(np_dtype, copy=False)
            if emb_dim is None:
                emb_dim = int(valid_feats.shape[1])
            elif emb_dim != int(valid_feats.shape[1]):
                raise RuntimeError(
                    f"Inconsistent embedding dim: expected {emb_dim}, got {valid_feats.shape[1]}"
                )

        if emb_dim is None:
            meta_dim = int(adapter.metadata().get("embedding_dim") or spec.get("expected_dim") or 0)
            if meta_dim <= 0:
                raise RuntimeError(
                    "Could not infer embedding dimension because all images in the first batch failed"
                )
            emb_dim = meta_dim

        block = np.full((len(batch_recs), emb_dim), np.nan, dtype=np_dtype)
        if valid_feats is not None:
            for feat_i, local_i in enumerate(valid_positions):
                block[local_i] = valid_feats[feat_i]

        embeddings_blocks.append(block)

        for local_i, rec in enumerate(batch_recs):
            row_idx = start + local_i
            err = batch_errors.get(local_i, "")
            status = "failed" if err else "ok"
            if err:
                failed_count += 1
            else:
                ok_count += 1
            manifest_rows.append(
                {
                    "row_index": row_idx,
                    "global_index": rec.global_index,
                    "person_id": rec.person_id,
                    "rel_path": rec.rel_path,
                    "shard_index": shard_index,
                    "shard_count": shard_count,
                    "source_kind": rec.source_kind,
                    "status": status,
                    "error": err,
                }
            )

    if embeddings_blocks:
        final_embeddings = np.concatenate(embeddings_blocks, axis=0)
    else:
        meta_dim = int(adapter.metadata().get("embedding_dim") or spec.get("expected_dim") or 0)
        final_embeddings = np.empty((0, meta_dim), dtype=np_dtype)
        emb_dim = meta_dim

    if final_embeddings.shape[0] != len(manifest_rows):
        raise AssertionError(
            f"Row count mismatch: embeddings={final_embeddings.shape[0]} manifest={len(manifest_rows)}"
        )

    elapsed = time.perf_counter() - t0
    finished_utc = dt.datetime.now(dt.timezone.utc).isoformat()
    adapter_meta = adapter.metadata()

    sha256_npy = _atomic_write_npy(paths["npy"], final_embeddings)
    _atomic_write_manifest(paths["manifest"], manifest_rows, manifest_format)

    run_manifest: Dict[str, Any] = {
        "schema_version": SCHEMA_VERSION,
        "completed": True,
        "backbone": spec["name"],
        "backbone_slug": backbone_slug,
        "backend": adapter_meta["backend"],
        "weights_id": adapter_meta["weights_id"],
        "embedding_dim": int(emb_dim or 0),
        "dtype": dtype,
        "l2_normalized": bool(l2_normalize),
        "image_size": adapter_meta["image_size"],
        "preprocessing": adapter_meta["preprocessing"],
        "shard_index": shard_index,
        "shard_count": shard_count,
        "total_dataset_images": len(all_records),
        "shard_images": n_shard,
        "ok_images": ok_count,
        "failed_images": failed_count,
        "crop_images": crop_count,
        "full_images": full_count,
        "batch_size": batch_size,
        "device": adapter_meta["device"],
        "mixed_precision": adapter_meta["mixed_precision"],
        "manifest_format": manifest_format,
        "sha256_npy": sha256_npy,
        "library_versions": collect_library_versions(),
        "timing": {
            "started_at_utc": started_utc,
            "finished_at_utc": finished_utc,
            "elapsed_sec": round(elapsed, 4),
            "images_per_sec": round(n_shard / elapsed, 2) if elapsed > 0 else 0.0,
        },
    }
    # Write run.json LAST as the atomic completion marker for resume.
    _atomic_write_json(paths["run_json"], run_manifest)

    return {
        "skipped": False,
        "paths": {k: str(v) for k, v in paths.items()},
        "run_manifest": run_manifest,
    }


def _env_int(name: str, default: int) -> int:
    val = os.environ.get(name, "").strip()
    return int(val) if val else default


def _env_path(name: str, default: Optional[str] = None) -> Optional[Path]:
    val = os.environ.get(name, "").strip()
    if val:
        return Path(val)
    return Path(default) if default is not None else None


def build_arg_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        description="CP-2 (#466): Sharded frozen-embedding extractor for Chrono Phasor."
    )
    parser.add_argument(
        "--backbone",
        default=os.environ.get("CP_BACKBONE", "siglip2-so400m"),
        help="Registered backbone name or '<backend>:<model_id>' spec.",
    )
    parser.add_argument(
        "--shard-index",
        type=int,
        default=_env_int("CP_SHARD_INDEX", 0),
        help="0-based shard index.",
    )
    parser.add_argument(
        "--shard-count",
        type=int,
        default=_env_int("CP_SHARD_COUNT", 3),
        help="Total number of disjoint shards.",
    )
    parser.add_argument(
        "--input-root",
        type=Path,
        default=_env_path("CP_INPUT_ROOT"),
        help="Local dataset directory or zip; if omitted, checks /kaggle/input then HF.",
    )
    parser.add_argument(
        "--output-dir",
        type=Path,
        default=_env_path("CP_OUTPUT_DIR", "/kaggle/working"),
        help="Output root directory (writes embeddings/<backbone>/shard-<i>-of-<n>.*).",
    )
    parser.add_argument(
        "--batch-size",
        type=int,
        default=_env_int("CP_BATCH_SIZE", 64),
        help="Inference batch size.",
    )
    parser.add_argument(
        "--dtype",
        choices=("float16", "float32"),
        default=os.environ.get("CP_DTYPE", "float16"),
        help="Saved embedding dtype (default: float16).",
    )
    parser.add_argument(
        "--no-l2-normalize",
        action="store_true",
        help="Disable L2 normalization of output embeddings.",
    )
    parser.add_argument(
        "--manifest-format",
        choices=("csv", "parquet"),
        default=os.environ.get("CP_MANIFEST_FORMAT", "csv"),
        help="Row manifest format (default: csv).",
    )
    parser.add_argument(
        "--device",
        default=os.environ.get("CP_DEVICE", "auto"),
        help="Compute device: auto, cuda, cuda:<idx>, or cpu.",
    )
    parser.add_argument(
        "--precision",
        choices=("fp16", "bf16", "fp32"),
        default=os.environ.get("CP_PRECISION", "fp16"),
        help="CUDA autocast precision (default: fp16).",
    )
    parser.add_argument(
        "--no-data-parallel",
        action="store_true",
        help="Disable torch.nn.DataParallel on multi-GPU machines (e.g. T4 x2).",
    )
    parser.add_argument(
        "--images-csv",
        type=Path,
        default=_env_path("CP_IMAGES_CSV"),
        help="Optional CP-1 images.csv manifest path.",
    )
    parser.add_argument(
        "--crops-root",
        type=Path,
        default=_env_path("CP_CROPS_ROOT"),
        help="Optional CP-1 face crops root directory.",
    )
    parser.add_argument(
        "--backbones-config",
        type=Path,
        default=_env_path("CP_BACKBONES_CONFIG"),
        help="Optional JSON file extending/overriding BACKBONE_REGISTRY.",
    )
    parser.add_argument(
        "--work-dir",
        type=Path,
        default=_env_path("CP_WORK_DIR"),
        help="Scratch directory for zip extraction and HF cache (default: <tempdir>/cp2_work, outside output_dir).",
    )
    parser.add_argument(
        "--hf-repo",
        default=os.environ.get("CP_HF_REPO", DEFAULT_HF_REPO),
        help="Private Hugging Face dataset repo id.",
    )
    parser.add_argument(
        "--hf-filename",
        default=os.environ.get("CP_HF_FILENAME", DEFAULT_HF_FILENAME),
        help="Archive filename inside the HF dataset repo.",
    )
    parser.add_argument(
        "--force",
        action="store_true",
        help="Recompute shard even if a completed output already exists.",
    )
    parser.add_argument(
        "--list-backbones",
        action="store_true",
        help="Print registered backbones as JSON and exit.",
    )
    return parser


def main(argv: Optional[Sequence[str]] = None) -> int:
    parser = build_arg_parser()
    args = parser.parse_args(argv)

    if args.list_backbones:
        reg = load_backbone_registry(args.backbones_config)
        print(json.dumps(reg, indent=2, sort_keys=True))
        return 0

    result = run_shard(
        backbone=args.backbone,
        shard_index=args.shard_index,
        shard_count=args.shard_count,
        input_root=args.input_root,
        output_dir=args.output_dir,
        batch_size=args.batch_size,
        dtype=args.dtype,
        l2_normalize=not args.no_l2_normalize,
        manifest_format=args.manifest_format,
        device=args.device,
        precision=args.precision,
        data_parallel=not args.no_data_parallel,
        images_csv=args.images_csv,
        crops_root=args.crops_root,
        backbones_config=args.backbones_config,
        work_dir=args.work_dir,
        hf_repo=args.hf_repo,
        hf_filename=args.hf_filename,
        force=args.force,
    )
    rm = result["run_manifest"]
    status = "SKIPPED (already complete)" if result["skipped"] else "DONE"
    print(
        f"[{status}] backbone={rm['backbone_slug']} "
        f"shard={rm['shard_index']}/{rm['shard_count']} "
        f"ok={rm['ok_images']} failed={rm['failed_images']} "
        f"dim={rm['embedding_dim']} dtype={rm['dtype']} "
        f"elapsed={rm['timing']['elapsed_sec']}s"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
