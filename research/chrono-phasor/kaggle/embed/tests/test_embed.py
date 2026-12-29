"""CPU-only unit tests for CP-2 (#466) Kaggle embedding kernel.

Runs without GPU, network, PyTorch, or real dataset downloads.
"""

from __future__ import annotations

import csv
import hashlib
import json
import sys
import tempfile
import zipfile
from pathlib import Path
from typing import Dict, List, Tuple

import numpy as np
import pytest
from PIL import Image

EMBED_DIR = Path(__file__).resolve().parents[1]
if str(EMBED_DIR) not in sys.path:
    sys.path.insert(0, str(EMBED_DIR))

import embed  # noqa: E402


def _make_synthetic_dataset(
    root: Path,
    n_persons: int = 17,
    photos_per_person: Tuple[int, ...] = (1, 2, 3),
    corrupt_rel_path: str | None = None,
) -> Tuple[Path, List[Tuple[str, str]]]:
    """Create a synthetic dataset matching `research/chrono-phasor/data/README.md`."""
    root.mkdir(parents=True, exist_ok=True)
    photos_dir = root / "photos"
    photos_dir.mkdir(exist_ok=True)

    rows = []
    expected: List[Tuple[str, str]] = []
    for p_idx in range(n_persons):
        slug = f"person-{p_idx:03d}"
        slug_dir = photos_dir / slug
        slug_dir.mkdir(parents=True, exist_ok=True)
        n_photos = photos_per_person[p_idx % len(photos_per_person)]
        abs_paths = []
        for k in range(1, n_photos + 1):
            rel = f"photos/{slug}/{slug}_{k}.jpg"
            img_file = root / rel
            if corrupt_rel_path is not None and rel == corrupt_rel_path:
                img_file.write_bytes(b"not-a-valid-jpeg-header")
            else:
                # Distinct RGB color per (person, photo) so embeddings are unique
                color = (
                    (p_idx * 13 + k * 41) % 256,
                    (p_idx * 29 + k * 17) % 256,
                    (p_idx * 7 + k * 53) % 256,
                )
                img = Image.new("RGB", (24, 24), color=color)
                img.save(img_file, format="JPEG", quality=95)
            abs_paths.append(
                f"/workspace/turkish-names/famousbirthdays/{rel}"
            )
            expected.append((slug, rel))

        rows.append(
            {
                "matched_ascii_names": f"Name{p_idx}",
                "full_name": f"Person {p_idx}",
                "profession": "Actor",
                "dob": f"199{p_idx % 10}-0{(p_idx % 9) + 1}-{(p_idx % 28) + 1:02d}",
                "place_of_birth": "Istanbul, Turkey",
                "age": "25",
                "profile_url": f"https://www.famousbirthdays.com/people/{slug}.html",
                "photo_url": f"https://example.invalid/{slug}_1.jpg",
                "photo_path": abs_paths[0],
                "n_photos": str(n_photos),
                "photo_urls": "|".join(
                    f"https://example.invalid/{slug}_{k}.jpg"
                    for k in range(1, n_photos + 1)
                ),
                "photo_paths": "|".join(abs_paths),
            }
        )

    people_csv = root / "people.csv"
    with people_csv.open("w", encoding="utf-8", newline="") as f:
        writer = csv.DictWriter(f, fieldnames=list(rows[0].keys()))
        writer.writeheader()
        writer.writerows(rows)

    return root, expected


def _read_manifest_csv(path: Path) -> List[Dict[str, str]]:
    with path.open("r", encoding="utf-8", newline="") as f:
        return list(csv.DictReader(f))


def test_path_mapping_and_person_id() -> None:
    mapped = embed.map_photo_path(
        "/workspace/turkish-names/famousbirthdays/photos/ada-yilmaz/ada-yilmaz_1.jpg"
    )
    assert mapped == "photos/ada-yilmaz/ada-yilmaz_1.jpg"
    assert embed.map_photo_path("photos/ada-yilmaz/ada-yilmaz_2.jpg") == (
        "photos/ada-yilmaz/ada-yilmaz_2.jpg"
    )

    with pytest.raises(ValueError):
        embed.map_photo_path("/workspace/photos/../secret.jpg")
    with pytest.raises(ValueError):
        embed.map_photo_path("/unrelated/path/img.jpg")

    assert (
        embed.extract_person_id("https://www.famousbirthdays.com/people/ada-yilmaz/")
        == "ada-yilmaz"
    )
    assert (
        embed.extract_person_id("https://www.famousbirthdays.com/people/ada-yilmaz.html")
        == "ada-yilmaz"
    )
    assert (
        embed.extract_person_id("https://www.famousbirthdays.com/people/ada-yilmaz.HTM")
        == "ada-yilmaz"
    )
    assert (
        embed.extract_person_id("", "photos/fallback-slug/fallback-slug_1.jpg")
        == "fallback-slug"
    )


@pytest.mark.parametrize("shard_count", [1, 3, 7])
def test_shards_disjoint_complete_and_manifest_consistent(
    tmp_path: Path, shard_count: int
) -> None:
    ds_root, expected_pairs = _make_synthetic_dataset(tmp_path / "dataset", n_persons=17)
    expected_person_by_rel = {rel: slug for slug, rel in expected_pairs}
    out_dir = tmp_path / f"out_{shard_count}"

    # Ground truth embeddings from fake adapter directly for row-alignment verification
    fake_adapter = embed.FakeBackboneAdapter(embed.BACKBONE_REGISTRY["fake"])

    seen_rel_paths = set()
    seen_global_indices = set()
    total_rows = 0

    for shard_idx in range(shard_count):
        res = embed.run_shard(
            backbone="fake",
            shard_index=shard_idx,
            shard_count=shard_count,
            input_root=ds_root,
            output_dir=out_dir,
            batch_size=5,
            dtype="float16",
            device="cpu",
        )
        assert res["skipped"] is False
        paths = {k: Path(v) for k, v in res["paths"].items()}
        assert paths["npy"] == (
            out_dir / "embeddings" / "fake" / f"shard-{shard_idx}-of-{shard_count}.npy"
        )
        assert paths["npy"].is_file()
        assert paths["manifest"].is_file()
        assert paths["run_json"].is_file()

        arr = np.load(paths["npy"])
        manifest = _read_manifest_csv(paths["manifest"])
        run_meta = json.loads(paths["run_json"].read_text(encoding="utf-8"))

        assert arr.dtype == np.float16
        assert arr.ndim == 2
        assert arr.shape == (len(manifest), 16)
        assert run_meta["completed"] is True
        assert run_meta["shard_index"] == shard_idx
        assert run_meta["shard_count"] == shard_count
        assert run_meta["shard_images"] == len(manifest)
        assert run_meta["ok_images"] == len(manifest)
        assert run_meta["failed_images"] == 0
        assert run_meta["total_dataset_images"] == len(expected_pairs)
        assert run_meta["weights_id"] == "fake-deterministic-v1"
        assert "library_versions" in run_meta
        assert "timing" in run_meta and run_meta["timing"]["elapsed_sec"] >= 0
        assert run_meta["sha256_npy"] == hashlib.sha256(paths["npy"].read_bytes()).hexdigest()

        for expected_row_idx, row in enumerate(manifest):
            assert int(row["row_index"]) == expected_row_idx
            assert int(row["shard_index"]) == shard_idx
            assert int(row["shard_count"]) == shard_count
            assert row["status"] == "ok"
            assert row["source_kind"] == "full"

            rel = row["rel_path"]
            assert row["person_id"] == expected_person_by_rel[rel]
            assert not row["person_id"].endswith(".html")

            g_idx = int(row["global_index"])
            assert rel not in seen_rel_paths, f"Duplicate rel_path across shards: {rel}"
            assert g_idx not in seen_global_indices, f"Duplicate global_index: {g_idx}"
            seen_rel_paths.add(rel)
            seen_global_indices.add(g_idx)

            # Verify row r in .npy matches the exact image in manifest[r]
            with Image.open(ds_root / rel) as im:
                raw_vec = fake_adapter.embed_pil_batch([im.convert("RGB")])
            norm_vec = (raw_vec / np.linalg.norm(raw_vec, axis=1, keepdims=True)).astype(
                np.float16
            )[0]
            np.testing.assert_allclose(arr[expected_row_idx], norm_vec, rtol=0, atol=1e-3)

        total_rows += len(manifest)

    expected_rel_set = {rel for _, rel in expected_pairs}
    assert total_rows == len(expected_rel_set)
    assert seen_rel_paths == expected_rel_set
    assert seen_global_indices == set(range(len(expected_rel_set)))


def test_resume_skips_finished_shard_and_invalidates_on_config_change(
    tmp_path: Path,
) -> None:
    ds_root, _ = _make_synthetic_dataset(tmp_path / "dataset", n_persons=9)
    out_dir = tmp_path / "out"

    factory_calls = {"count": 0}

    def counting_factory(spec: Dict[str, object]) -> embed.BackboneAdapter:
        factory_calls["count"] += 1
        return embed.FakeBackboneAdapter(spec)

    first = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=3,
        input_root=ds_root,
        output_dir=out_dir,
        batch_size=4,
        l2_normalize=True,
        backbone_factory=counting_factory,
    )
    assert first["skipped"] is False
    assert factory_calls["count"] == 1

    # Identical config must skip without instantiating the backbone
    second = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=3,
        input_root=ds_root,
        output_dir=out_dir,
        batch_size=4,
        l2_normalize=True,
        backbone_factory=counting_factory,
    )
    assert second["skipped"] is True
    assert factory_calls["count"] == 1

    # Changing l2_normalize must invalidate cached shard and recompute
    unnorm = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=3,
        input_root=ds_root,
        output_dir=out_dir,
        batch_size=4,
        l2_normalize=False,
        backbone_factory=counting_factory,
    )
    assert unnorm["skipped"] is False
    assert factory_calls["count"] == 2

    # Overriding weights_id for the same backbone slug must invalidate cached shard
    override_cfg = tmp_path / "override.json"
    override_cfg.write_text(
        json.dumps(
            {
                "fake": {
                    "backend": "fake",
                    "model_id": "fake-deterministic-v2",
                    "input_size": 16,
                    "expected_dim": 16,
                }
            }
        ),
        encoding="utf-8",
    )
    reweighted = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=3,
        input_root=ds_root,
        output_dir=out_dir,
        batch_size=4,
        l2_normalize=False,
        backbones_config=override_cfg,
        backbone_factory=counting_factory,
    )
    assert reweighted["skipped"] is False
    assert factory_calls["count"] == 3

    # Force recompute must run again
    forced = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=3,
        input_root=ds_root,
        output_dir=out_dir,
        batch_size=4,
        l2_normalize=False,
        backbones_config=override_cfg,
        force=True,
        backbone_factory=counting_factory,
    )
    assert forced["skipped"] is False
    assert factory_calls["count"] == 4

    # Incomplete shard (missing run.json) must not be skipped
    Path(forced["paths"]["run_json"]).unlink()
    rebuilt = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=3,
        input_root=ds_root,
        output_dir=out_dir,
        batch_size=4,
        l2_normalize=False,
        backbones_config=override_cfg,
        backbone_factory=counting_factory,
    )
    assert rebuilt["skipped"] is False
    assert factory_calls["count"] == 5


def test_cp1_images_csv_and_face_crops_fallback(tmp_path: Path) -> None:
    ds_root, pairs = _make_synthetic_dataset(tmp_path / "dataset", n_persons=4)
    crops_root = tmp_path / "crops"

    # Provide a distinctly colored crop for the first image only
    first_rel = sorted(rel for _, rel in pairs)[0]
    crop_file = crops_root / first_rel
    crop_file.parent.mkdir(parents=True, exist_ok=True)
    Image.new("RGB", (24, 24), color=(250, 10, 10)).save(crop_file, format="JPEG", quality=95)

    images_csv = tmp_path / "images.csv"
    with images_csv.open("w", encoding="utf-8", newline="") as f:
        writer = csv.DictWriter(f, fieldnames=["person_id", "rel_path", "split"])
        writer.writeheader()
        for slug, rel in pairs:
            writer.writerow({"person_id": slug, "rel_path": rel, "split": "train"})

    out_dir = tmp_path / "out"
    res = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=1,
        input_root=ds_root,
        output_dir=out_dir,
        images_csv=images_csv,
        crops_root=crops_root,
        dtype="float32",
    )
    rm = res["run_manifest"]
    assert rm["crop_images"] == 1
    assert rm["full_images"] == len(pairs) - 1

    manifest = _read_manifest_csv(Path(res["paths"]["manifest"]))
    kinds = {row["rel_path"]: row["source_kind"] for row in manifest}
    assert kinds[first_rel] == "crop"
    assert sum(1 for v in kinds.values() if v == "full") == len(pairs) - 1


def test_corrupt_image_recorded_without_crashing_shard(tmp_path: Path) -> None:
    bad_rel = "photos/person-000/person-000_1.jpg"
    ds_root, pairs = _make_synthetic_dataset(
        tmp_path / "dataset", n_persons=5, corrupt_rel_path=bad_rel
    )
    out_dir = tmp_path / "out"
    res = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=1,
        input_root=ds_root,
        output_dir=out_dir,
        batch_size=3,
    )
    rm = res["run_manifest"]
    assert rm["failed_images"] == 1
    assert rm["ok_images"] == len(pairs) - 1

    arr = np.load(Path(res["paths"]["npy"]))
    manifest = _read_manifest_csv(Path(res["paths"]["manifest"]))
    for idx, row in enumerate(manifest):
        if row["rel_path"] == bad_rel:
            assert row["status"] == "failed"
            assert row["error"]
            assert np.isnan(arr[idx]).all()
        else:
            assert row["status"] == "ok"
            assert np.isfinite(arr[idx]).all()


def test_zip_input_keeps_output_dir_clean_and_blocks_zip_slip(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    ds_root, pairs = _make_synthetic_dataset(tmp_path / "raw_ds", n_persons=3)
    zip_dir = tmp_path / "mirror"
    zip_dir.mkdir()
    zip_path = zip_dir / "turkish_female_famousbirthdays.zip"
    with zipfile.ZipFile(zip_path, "w") as zf:
        for file_path in ds_root.rglob("*"):
            if file_path.is_file():
                zf.write(file_path, arcname=file_path.relative_to(ds_root))

    # Point system tempdir inside tmp_path and omit work_dir to verify default scratch isolation
    scratch_root = tmp_path / "sys_tmp"
    scratch_root.mkdir()
    monkeypatch.setattr(tempfile, "gettempdir", lambda: str(scratch_root))

    out_dir = tmp_path / "kaggle_working"
    res = embed.run_shard(
        backbone="fake",
        shard_index=0,
        shard_count=1,
        input_root=zip_dir,
        output_dir=out_dir,
    )
    assert res["run_manifest"]["ok_images"] == len(pairs)

    # output_dir must contain ONLY embeddings/ (no _work, photos, or people.csv)
    top_entries = sorted(p.name for p in out_dir.iterdir())
    assert top_entries == ["embeddings"]
    assert not (out_dir / "_work").exists()
    assert (scratch_root / "cp2_work" / "dataset_extracted").is_dir()

    # Zip Slip must be rejected
    evil_zip = tmp_path / "evil.zip"
    with zipfile.ZipFile(evil_zip, "w") as zf:
        zf.writestr("../escape.txt", "blocked")
    with pytest.raises(ValueError, match="Zip Slip"):
        embed.safe_extract_zip(evil_zip, tmp_path / "evil_out")


def test_kaggle_input_nested_subdirectory_autodetect(tmp_path: Path) -> None:
    kaggle_input = tmp_path / "kaggle_input"
    nested_ds = kaggle_input / "famousbirthdays-mirror" / "turkish_female_famousbirthdays"
    _make_synthetic_dataset(nested_ds, n_persons=2)

    found = embed.resolve_dataset_root(
        input_root=None,
        work_dir=tmp_path / "work",
        kaggle_input_root=kaggle_input,
    )
    assert found == nested_ds


def test_backbone_registry_and_kernel_metadata(tmp_path: Path) -> None:
    for required in ("siglip2-so400m", "dinov2-large-reg", "eva02-large", "convnextv2-large"):
        spec = embed.resolve_backbone_spec(required)
        assert spec["backend"] in {"timm", "open_clip", "transformers"}
        assert spec["model_id"]

    custom = embed.resolve_backbone_spec("open_clip:ViT-B-32::laion2b_s34b_b79k")
    assert custom["backend"] == "open_clip"
    assert custom["model_id"] == "ViT-B-32"
    assert custom["pretrained"] == "laion2b_s34b_b79k"

    cfg_path = tmp_path / "backbones.json"
    cfg_path.write_text(
        json.dumps({"my-custom": {"backend": "timm", "model_id": "resnet50"}}),
        encoding="utf-8",
    )
    reg = embed.load_backbone_registry(cfg_path)
    assert embed.resolve_backbone_spec("my-custom", reg)["model_id"] == "resnet50"

    meta_path = EMBED_DIR / "kernel-metadata.json"
    meta = json.loads(meta_path.read_text(encoding="utf-8"))
    assert meta["enable_gpu"] is True
    assert meta["code_file"] == "embed.py"
    assert "<KAGGLE_ACCOUNT>" in meta["id"]
    assert "key" not in meta
