#!/usr/bin/env python3
"""CLI entrypoint for CP-1 Chrono Phasor dataset preparation and splitting.

Example:
    python3 research/chrono-phasor/data/prepare.py \\
        --dataset-root /kaggle/input/turkish-female-names-famousbirthdays \\
        --out-dir ./prepared \\
        --seed 42
"""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

# Support running both as a script and as a module
_DATA_DIR = Path(__file__).resolve().parent
if str(_DATA_DIR) not in sys.path:
    sys.path.insert(0, str(_DATA_DIR))

from chrono_data import DEFAULT_PHASH_THRESHOLD, prepare_dataset  # noqa: E402


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(description="Prepare Chrono Phasor dataset splits and 2D targets.")
    p.add_argument("--dataset-root", required=True, help="Root folder containing people.csv and photos/.")
    p.add_argument("--out-dir", required=True, help="Output directory for persons.csv, images.csv, split_summary.json.")
    p.add_argument("--people-csv", default=None, help="Optional explicit path to people.csv.")
    p.add_argument("--params-json", default=None, help="Optional JSON file with Chrono Phasor parameter overrides.")
    p.add_argument(
        "--birth-time-mode",
        choices=("civil_0900", "noon_lon0", "solar_noon"),
        default="civil_0900",
        help="Birth-time evaluation rule (default: civil_0900 with guaranteed [06:00, 18:00] LST clamp).",
    )
    p.add_argument("--geocode-table", default=None, help="Optional offline geocode CSV/JSON lookup table.")
    p.add_argument("--phash-threshold", type=int, default=DEFAULT_PHASH_THRESHOLD, help="64-bit pHash Hamming threshold.")
    p.add_argument(
        "--cross-person-policy",
        choices=("group_to_train", "drop_duplicate"),
        default="group_to_train",
        help="How to handle near-duplicate images shared by two different persons.",
    )
    p.add_argument(
        "--face-backend",
        choices=("none", "auto", "insightface"),
        default="none",
        help="Optional face detector backend (falls back cleanly to full image when unavailable).",
    )
    p.add_argument("--crop-dir", default=None, help="Optional directory to write cropped/fallback face images.")
    p.add_argument("--val-per-class", type=int, default=None, help="Uniform persons per class in validation split.")
    p.add_argument("--test-per-class", type=int, default=None, help="Uniform persons per class in test split.")
    p.add_argument("--val-frac", type=float, default=0.10, help="Default val fraction of smallest class.")
    p.add_argument("--test-frac", type=float, default=0.10, help="Default test fraction of smallest class.")
    p.add_argument("--seed", type=int, default=42, help="Deterministic RNG seed.")
    p.add_argument("--num-workers", type=int, default=1, help="Parallel workers for perceptual hashing.")
    return p


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    params = None
    if args.params_json:
        params = json.loads(Path(args.params_json).read_text(encoding="utf-8"))

    summary = prepare_dataset(
        dataset_root=args.dataset_root,
        out_dir=args.out_dir,
        people_csv=args.people_csv,
        params=params,
        birth_time_mode=args.birth_time_mode,
        geocode_table_path=args.geocode_table,
        phash_threshold=args.phash_threshold,
        cross_person_policy=args.cross_person_policy,
        face_backend=args.face_backend,
        crop_dir=args.crop_dir,
        val_per_class=args.val_per_class,
        test_per_class=args.test_per_class,
        val_frac=args.val_frac,
        test_frac=args.test_frac,
        seed=args.seed,
        num_workers=args.num_workers,
    )
    print(json.dumps(summary, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
