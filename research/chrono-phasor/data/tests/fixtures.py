"""Tiny synthetic dataset generator for CPU-only, offline CP-1 tests.

Generates a mini ``people.csv`` + ``photos/<slug>/<slug>_N.jpg`` directory with:
- Persons covering all 9 digit-root classes (5 persons per class = 45 persons)
  so uniform val/test splits can be tested cleanly.
- Machine-specific absolute paths in ``photo_path`` / ``photo_paths`` matching
  the real dataset schema (``/workspace/turkish-names/famousbirthdays/photos/...``).
- Distinct synthetic 64x64 RGB patterns per image so unrelated images have large
  pHash Hamming distances.
- Intentional duplicates:
  * Exact within-person duplicate (same pixels).
  * Near within-person duplicate (recompressed / slightly brightened copy).
  * Cross-person near-duplicate shared between two distinct persons.
- Mix of geocodable places (Istanbul, Los Angeles, Kolkata), an un-geocodable
  place (``Atlantis, Unknownland`` -> fallback_lon0), and an extreme-timezone
  place (``Akto, Xinjiang`` via custom lookup -> clamped to 06:00 LST).
"""

from __future__ import annotations

import csv
import math
from pathlib import Path
from typing import Any

import numpy as np
from PIL import Image

REMOTE_PREFIX = "/workspace/turkish-names/famousbirthdays/photos"


def _make_distinct_image(seed_idx: int, size: int = 64) -> Image.Image:
    """Create a visually structured synthetic image with a distinct 64-bit pHash."""
    rng = np.random.default_rng(10_000 + seed_idx * 97)
    y = np.linspace(0.0, 1.0, size, dtype=np.float64)[:, None]
    x = np.linspace(0.0, 1.0, size, dtype=np.float64)[None, :]

    # Combine low/mid-frequency 2D cosines with random phases & frequencies so
    # each image's 8x8 DCT signature is well-separated in Hamming space.
    field = np.zeros((size, size), dtype=np.float64)
    for _ in range(6):
        fx = float(rng.integers(1, 7))
        fy = float(rng.integers(1, 7))
        ph = float(rng.uniform(0.0, 2.0 * math.pi))
        amp = float(rng.uniform(0.4, 1.0))
        field += amp * np.cos(2.0 * math.pi * (fx * x + fy * y) + ph)

    field = (field - field.min()) / (field.max() - field.min() + 1e-9)
    r = np.clip(field * 255.0, 0, 255).astype(np.uint8)
    g = np.clip(((1.0 - field) * 0.7 + 0.3 * field) * 255.0, 0, 255).astype(np.uint8)
    b = np.clip(np.sin(field * math.pi) * 255.0, 0, 255).astype(np.uint8)
    rgb = np.stack([r, g, b], axis=-1)
    return Image.fromarray(rgb, mode="RGB")


def _make_near_duplicate(img: Image.Image) -> Image.Image:
    """Perturb brightness slightly to simulate a near-duplicate photo."""
    arr = np.asarray(img, dtype=np.float64)
    shifted = np.clip(arr * 1.02 + 2.0, 0, 255).astype(np.uint8)
    return Image.fromarray(shifted, mode="RGB")


def build_synthetic_dataset(root: Path, persons_per_class: int = 5) -> dict[str, Any]:
    """Write a complete synthetic dataset under ``root`` and return ground-truth metadata."""
    root.mkdir(parents=True, exist_ok=True)
    photos_dir = root / "photos"
    photos_dir.mkdir(parents=True, exist_ok=True)

    # Birth dates chosen so day-of-month digit root equals class 1..9
    places_cycle = [
        "Istanbul, Turkey",
        "Los Angeles, California",
        "Kolkata, India",
        "Atlantis, Unknownland",  # un-geocodable -> fallback_lon0
        "Akto, Xinjiang",         # extreme timezone (when in custom lookup) -> clamped
    ]

    rows: list[dict[str, Any]] = []
    img_counter = 0

    within_dup_person: str | None = None
    cross_dup_pair: tuple[str, str] | None = None
    shared_img: Image.Image | None = None

    for cls in range(1, 10):
        for k in range(persons_per_class):
            slug = f"person-c{cls}-{k:02d}"
            # Day of month with digit root == cls (e.g. cls, cls+9, cls+18)
            day = cls + 9 * (k % 3)
            year = 1985 + (cls * 3 + k) % 25
            month = ((cls + k) % 12) + 1
            dob = f"{year:04d}-{month:02d}-{day:02d}"
            place = places_cycle[k % len(places_cycle)]

            p_dir = photos_dir / slug
            p_dir.mkdir(parents=True, exist_ok=True)

            photo_abs_list: list[str] = []

            # Primary photo
            img_counter += 1
            base_img = _make_distinct_image(img_counter)
            p1 = p_dir / f"{slug}_1.jpg"
            base_img.save(p1, format="JPEG", quality=92)
            photo_abs_list.append(f"{REMOTE_PREFIX}/{slug}/{slug}_1.jpg")

            # Second distinct photo for every even k
            if k % 2 == 0:
                img_counter += 1
                img2 = _make_distinct_image(img_counter)
                p2 = p_dir / f"{slug}_2.jpg"
                img2.save(p2, format="JPEG", quality=92)
                photo_abs_list.append(f"{REMOTE_PREFIX}/{slug}/{slug}_2.jpg")

            # Inject within-person exact + near duplicate on class 1, person 0
            if cls == 1 and k == 0:
                within_dup_person = slug
                p_exact = p_dir / f"{slug}_3.jpg"
                base_img.save(p_exact, format="JPEG", quality=92)
                photo_abs_list.append(f"{REMOTE_PREFIX}/{slug}/{slug}_3.jpg")

                p_near = p_dir / f"{slug}_4.jpg"
                _make_near_duplicate(base_img).save(p_near, format="JPEG", quality=80)
                photo_abs_list.append(f"{REMOTE_PREFIX}/{slug}/{slug}_4.jpg")

            # Inject cross-person near-duplicate between (cls=2, k=0) and (cls=3, k=0)
            if cls == 2 and k == 0:
                shared_img = base_img
            elif cls == 3 and k == 0 and shared_img is not None:
                cross_dup_pair = ("person-c2-00", slug)
                p_shared = p_dir / f"{slug}_shared.jpg"
                _make_near_duplicate(shared_img).save(p_shared, format="JPEG", quality=82)
                photo_abs_list.append(f"{REMOTE_PREFIX}/{slug}/{slug}_shared.jpg")

            rows.append(
                {
                    "matched_ascii_names": f"name{cls}",
                    "full_name": f"Person C{cls} {k}",
                    "profession": "Actor",
                    "dob": dob,
                    "place_of_birth": place,
                    "age": str(2026 - year),
                    "profile_url": f"https://www.famousbirthdays.com/people/{slug}.html",
                    "photo_url": f"https://example.invalid/{slug}_1.jpg",
                    "photo_path": photo_abs_list[0],
                    "n_photos": str(len(photo_abs_list)),
                    "photo_urls": "|".join(f"https://example.invalid/{i}.jpg" for i in range(len(photo_abs_list))),
                    "photo_paths": "|".join(photo_abs_list),
                }
            )

    fieldnames = [
        "matched_ascii_names",
        "full_name",
        "profession",
        "dob",
        "place_of_birth",
        "age",
        "profile_url",
        "photo_url",
        "photo_path",
        "n_photos",
        "photo_urls",
        "photo_paths",
    ]
    with open(root / "people.csv", "w", encoding="utf-8", newline="") as f:
        writer = csv.DictWriter(f, fieldnames=fieldnames)
        writer.writeheader()
        writer.writerows(rows)

    return {
        "n_persons": len(rows),
        "persons_per_class": persons_per_class,
        "within_dup_person": within_dup_person,
        "cross_dup_pair": cross_dup_pair,
        "custom_geocode_table": {
            # Akto, Xinjiang: lon 74.0 E in Asia/Shanghai (UTC+8) ->
            # 09:00+08:00 = 01:00 UTC -> LST = 01:00 + 74/15 = 05:56 < 06:00 -> clamped!
            "akto, xinjiang": (74.0, "Asia/Shanghai"),
        },
    }
