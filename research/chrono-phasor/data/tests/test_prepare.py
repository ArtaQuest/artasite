"""CPU-only, offline unit tests for CP-1 data preparation and split API."""

from __future__ import annotations

import csv
import json
import math
import sys
from pathlib import Path

import numpy as np
import pytest

# Ensure research/chrono-phasor/data is importable regardless of cwd
_DATA_DIR = Path(__file__).resolve().parent.parent
if str(_DATA_DIR) not in sys.path:
    sys.path.insert(0, str(_DATA_DIR))

import chrono_data as cd  # noqa: E402
import prepare as prep_cli  # noqa: E402
from tests.fixtures import build_synthetic_dataset  # noqa: E402


def _read_csv(path: Path) -> list[dict[str, str]]:
    with open(path, "r", encoding="utf-8", newline="") as f:
        return list(csv.DictReader(f))


def test_path_mapping_and_slug_extraction():
    raw = "/workspace/turkish-names/famousbirthdays/photos/ada-yilmaz/ada-yilmaz_1.jpg"
    assert cd.map_photo_path(raw) == "photos/ada-yilmaz/ada-yilmaz_1.jpg"
    assert cd.map_photo_path("photos/ada/ada_2.jpg") == "photos/ada/ada_2.jpg"
    assert cd.map_photo_path(r"C:\data\photos\ada\ada_3.jpg") == "photos/ada/ada_3.jpg"

    assert cd.extract_slug("https://www.famousbirthdays.com/people/ada-yilmaz.html") == "ada-yilmaz"
    assert cd.extract_slug("https://www.famousbirthdays.com/people/ada-yilmaz/") == "ada-yilmaz"
    assert cd.extract_slug("", fallback_photo_path=raw) == "ada-yilmaz"


def test_labels_and_targets_match_base_model_at_noon():
    m = cd.load_base_model()
    test_cases = [
        ("1995-01-01", 0.0),
        ("1998-06-15", 0.0),
        ("2001-01-31", 0.0),
        ("2004-02-29", 28.98),
        ("1977-12-28", -118.24),
        ("2020-07-06", 51.39),
    ]
    rows = []
    for dob, lon in test_cases:
        ev = cd.evaluate_person(dob, lon=lon, birth_time_mode="solar_noon")
        # Compare directly against base model's evaluate_single_birth at the same UT instant
        ref = m.evaluate_single_birth(ev["utc_iso"].replace("Z", "+00:00"), lon)
        assert ev["label"] == ref["personality"]
        assert abs(ev["target_x"] - ref["z"].real) < 1e-12
        assert abs(ev["target_y"] - ref["z"].imag) < 1e-12
        assert cd.label_person(dob, lon=lon, birth_time_mode="solar_noon") == ref["personality"]
        rows.append({"dob": dob, "lon": lon})

    # Vectorised evaluate_people / label_people must match single-person calls
    vec = cd.evaluate_people(rows, birth_time_mode="solar_noon")
    vec_labels = cd.label_people(rows, birth_time_mode="solar_noon")
    for i, (dob, lon) in enumerate(test_cases):
        ev = cd.evaluate_person(dob, lon=lon, birth_time_mode="solar_noon")
        assert int(vec["labels"][i]) == ev["label"]
        assert int(vec_labels[i]) == ev["label"]
        assert abs(float(vec["target_x"][i]) - ev["target_x"]) < 1e-12
        assert abs(float(vec["target_y"][i]) - ev["target_y"]) < 1e-12


def test_birth_time_civil_0900_clamping_and_fallback():
    # 1. Standard geocoded place: Istanbul (lon ~28.98, Europe/Istanbul) -> civil_0900
    ev_ist = cd.evaluate_person("1995-05-15", lon=28.98, tz_name="Europe/Istanbul")
    assert ev_ist["birth_time_status"] == "civil_0900"
    assert 6.0 <= ev_ist["lst_hours"] <= 18.0
    assert ev_ist["label"] == 6  # digit root of 15 is 6

    # 2. Extreme timezone: Akto, Xinjiang (lon=74.0, Asia/Shanghai UTC+8)
    #    09:00+08:00 = 01:00 UTC -> LST = 05:56 < 06:00 -> clamped to 06:00 LST
    ev_clamp = cd.evaluate_person("1999-03-15", lon=74.0, tz_name="Asia/Shanghai")
    assert ev_clamp["birth_time_status"] == "clamped"
    assert abs(ev_clamp["lst_hours"] - 6.0) < 1e-6
    assert ev_clamp["label"] == 6

    # 3. Dateline-crossing timezone: Kiritimati (lon=-157.3, Pacific/Kiritimati UTC+14)
    #    Per CP-0 birth_time.py, solar shift wraps mod 24 into [-12, +12), so 09:00 civil is ~08:31 LST (unclamped)
    ev_kiri = cd.evaluate_person("2000-06-22", lon=-157.3, tz_name="Pacific/Kiritimati")
    assert ev_kiri["birth_time_status"] == "civil_0900"
    assert 8.0 <= ev_kiri["lst_hours"] <= 9.0
    assert ev_kiri["label"] == ((22 - 1) % 9) + 1

    # 4. Un-geocodable fallback: lon=None, tz_name=None -> 09:00 LST at lon 0 (09:00 UTC)
    ev_fb = cd.evaluate_person("1992-08-29", lon=None, tz_name=None)
    assert ev_fb["birth_time_status"] == "fallback_lon0"
    assert ev_fb["lon"] == 0.0
    assert abs(ev_fb["lst_hours"] - 9.0) < 1e-6
    assert ev_fb["utc_iso"] == "1992-08-29T09:00:00Z"
    assert ev_fb["label"] == ((29 - 1) % 9) + 1

    # 5. All 31 days of a month at 09:00 LST and clamped 06:00/18:00 LST have 100% numerology fidelity
    for day in range(1, 32):
        dob = f"2001-01-{day:02d}"
        expected_dr = ((day - 1) % 9) + 1
        assert cd.label_person(dob, lon=None, tz_name=None) == expected_dr
        assert cd.label_person(dob, lon=74.0, tz_name="Asia/Shanghai") == expected_dr


def test_parameter_overrides_update_targets_and_labels():
    base = cd.evaluate_person("2001-01-15", lon=0.0, birth_time_mode="noon_lon0")
    scaled = cd.evaluate_person(
        "2001-01-15",
        lon=0.0,
        params={"A_astro": 0.25, "gamma": 0.30},
        birth_time_mode="noon_lon0",
    )
    assert not math.isclose(base["target_x"], scaled["target_x"], rel_tol=1e-6)
    # Shrinking r6_thresh below |Z_tot| pushes day 15 out of class 6
    pushed = cd.evaluate_person(
        "2001-01-15",
        lon=0.0,
        params={"r6_thresh": 0.001},
        birth_time_mode="noon_lon0",
    )
    assert pushed["label"] != 6


def test_end_to_end_prepare_splits_dedupe_and_determinism(tmp_path: Path):
    ds_root = tmp_path / "dataset"
    meta = build_synthetic_dataset(ds_root, persons_per_class=5)

    out1 = tmp_path / "out1"
    out2 = tmp_path / "out2"

    summary1 = cd.prepare_dataset(
        ds_root,
        out1,
        geocode_table=meta["custom_geocode_table"],
        val_per_class=1,
        test_per_class=1,
        seed=123,
    )
    summary2 = cd.prepare_dataset(
        ds_root,
        out2,
        geocode_table=meta["custom_geocode_table"],
        val_per_class=1,
        test_per_class=1,
        seed=123,
    )

    # 1. Determinism: same seed gives byte-for-byte identical outputs
    assert summary1 == summary2
    for fname in ("persons.csv", "images.csv", "split_summary.json"):
        assert (out1 / fname).read_text(encoding="utf-8") == (out2 / fname).read_text(encoding="utf-8")

    persons = _read_csv(out1 / "persons.csv")
    images = _read_csv(out1 / "images.csv")

    # 2. Person-grouped: no person appears in more than one split
    person_splits: dict[str, set[str]] = {}
    for im in images:
        person_splits.setdefault(im["person_id"], set()).add(im["split"])
    assert all(len(s) == 1 for s in person_splits.values())

    person_split_map = {p["person_id"]: p["split"] for p in persons}
    for im in images:
        assert im["split"] == person_split_map[im["person_id"]]

    # 3. Within-person exact + near duplicates were removed (2 duplicates injected on person-c1-00)
    assert summary1["duplicates_removed_within_person"] == 2
    c1_imgs = [im for im in images if im["person_id"] == meta["within_dup_person"]]
    assert len(c1_imgs) == 2  # 2 distinct photos kept, 2 duplicates dropped

    # 4. Cross-person near-duplicate never crosses splits (both persons locked to train)
    p_a, p_b = meta["cross_dup_pair"]
    assert person_split_map[p_a] == "train"
    assert person_split_map[p_b] == "train"
    assert summary1["cross_person_near_dup_groups"] >= 1

    # Verify globally that NO pair of images in different splits has Hamming distance <= threshold
    thr = summary1["phash_threshold"]
    for i in range(len(images)):
        for j in range(i + 1, len(images)):
            if images[i]["split"] != images[j]["split"]:
                dist = cd.hamming_distance(images[i]["phash"], images[j]["phash"])
                assert dist > thr, f"Cross-split near-dup: {images[i]} vs {images[j]} (dist={dist})"

    # 5. Val and test are uniform over all 9 classes (exact 1 person per class each)
    for sp in ("val", "test"):
        counts = summary1["splits"][sp]["persons_per_class"]
        assert set(counts.keys()) == {str(c) for c in range(1, 10)}
        assert all(v == 1 for v in counts.values())

    # 6. Birth-time reporting: clamp_rate > 0, fallback_rate > 0, numerology_fidelity == 1.0
    assert summary1["clamp_rate"] > 0.0
    assert summary1["fallback_rate"] > 0.0
    assert summary1["numerology_fidelity"] == 1.0
    assert summary1["target_rms_radius"] > 0.0


def test_cross_person_drop_duplicate_policy(tmp_path: Path):
    ds_root = tmp_path / "dataset"
    meta = build_synthetic_dataset(ds_root, persons_per_class=5)
    out = tmp_path / "out_drop"

    summary = cd.prepare_dataset(
        ds_root,
        out,
        geocode_table=meta["custom_geocode_table"],
        cross_person_policy="drop_duplicate",
        val_per_class=1,
        test_per_class=1,
        seed=99,
    )
    assert summary["cross_person_duplicates_dropped"] >= 1
    images = _read_csv(out / "images.csv")
    thr = summary["phash_threshold"]
    for i in range(len(images)):
        for j in range(i + 1, len(images)):
            if images[i]["split"] != images[j]["split"]:
                assert cd.hamming_distance(images[i]["phash"], images[j]["phash"]) > thr


def test_resample_uniform_api():
    pool = [f"p{i}" for i in range(90)]
    labels = {f"p{i}": (i % 9) + 1 for i in range(90)}

    sub1 = cd.resample_uniform(pool, labels, per_class=4, seed=7)
    sub2 = cd.resample_uniform(pool, labels, per_class=4, seed=7)
    sub3 = cd.resample_uniform(pool, labels, per_class=4, seed=8)

    assert sub1 == sub2
    assert sub1 != sub3
    assert len(sub1) == 36
    assert len(set(sub1)) == 36
    counts = {c: sum(1 for pid in sub1 if labels[pid] == c) for c in range(1, 10)}
    assert all(v == 4 for v in counts.values())

    # Sequence-aligned labels also supported
    label_seq = [labels[pid] for pid in pool]
    assert cd.resample_uniform(pool, label_seq, per_class=4, seed=7) == sub1

    # Requesting more than smallest class raises ValueError
    with pytest.raises(ValueError):
        cd.resample_uniform(pool, labels, per_class=11, seed=7)


def test_face_detection_custom_and_fallback(tmp_path: Path):
    ds_root = tmp_path / "dataset"
    build_synthetic_dataset(ds_root, persons_per_class=3)
    out = tmp_path / "out_face"
    crop_dir = tmp_path / "crops"

    calls = {"n": 0}

    def fake_detector(img):
        calls["n"] += 1
        # Detect face on half the images, miss on the other half
        if calls["n"] % 2 == 0:
            w, h = img.size
            return (8, 8, w - 8, h - 8)
        return None

    summary = cd.prepare_dataset(
        ds_root,
        out,
        face_backend="custom",
        face_detector_fn=fake_detector,
        crop_dir=crop_dir,
        val_per_class=1,
        test_per_class=1,
        seed=5,
    )
    assert 0.0 < summary["face_detection_rate"] < 1.0
    images = _read_csv(out / "images.csv")
    assert any(im["face_found"] == "True" for im in images)
    assert any(im["face_found"] == "False" for im in images)
    # Every image has either a cropped or fallback full image written in crop_dir
    for im in images:
        assert (crop_dir / im["rel_path"]).is_file()


def test_prepare_cli_entrypoint(tmp_path: Path, capsys):
    ds_root = tmp_path / "dataset"
    build_synthetic_dataset(ds_root, persons_per_class=3)
    out = tmp_path / "cli_out"

    rc = prep_cli.main(
        [
            "--dataset-root",
            str(ds_root),
            "--out-dir",
            str(out),
            "--val-per-class",
            "1",
            "--test-per-class",
            "1",
            "--seed",
            "11",
        ]
    )
    assert rc == 0
    captured = json.loads(capsys.readouterr().out)
    assert captured["seed"] == 11
    assert (out / "persons.csv").is_file()
    assert (out / "images.csv").is_file()
    assert (out / "split_summary.json").is_file()


def test_cp0_aligned_candidate_and_100pct_numerology_fidelity():
    """CP-0 integration: CandidateParams(aligned_chaldean) passes guardrails and achieves 100% numerology fidelity."""
    cp_root = str(Path(__file__).resolve().parents[2])
    if cp_root not in sys.path:
        sys.path.insert(0, cp_root)
    from alignment import CandidateParams, check_alignment

    cand = CandidateParams()
    report = check_alignment(cand)
    assert report.passed, f"Default CP-0 CandidateParams failed: {report.violations}"

    rows = [
        {"person_id": f"p{d}", "dob": f"1994-03-{d:02d}", "place_of_birth": "Istanbul, Turkey"}
        for d in range(1, 32)
    ]
    ev = cd.evaluate_people(rows, params=cand, birth_time_mode="civil_0900")
    assert len(ev["labels"]) == 31
    assert np.all(ev["labels"] == ev["digit_roots"]), "Expected 100% numerology fidelity under CP-0 civil_0900"


def test_idl_timezone_wrapping_matches_cp0():
    """International Date Line timezone (Pacific/Kiritimati UTC+14) stays on true solar day."""
    bt = cd.resolve_birth_time("1999-06-15", lon_deg=-157.38, tz_name="Pacific/Kiritimati", birth_time_mode="civil_0900")
    assert 6.0 <= bt["lst_hours"] <= 18.0
    assert bt["birth_time_status"] in ("civil_0900", "clamped")


def test_split_manifest_csv_written_and_consistent(tmp_path):
    """prepare_dataset writes split_manifest.csv matching persons.csv exactly."""
    ds = tmp_path / "ds"
    out = tmp_path / "out"
    build_synthetic_dataset(ds, persons_per_class=4)
    cd.prepare_dataset(ds, out, val_per_class=1, test_per_class=1, seed=7)
    manifest = out / "split_manifest.csv"
    assert manifest.is_file()
    with open(manifest, encoding="utf-8") as f:
        m_rows = dict(list(csv.reader(f))[1:])
    with open(out / "persons.csv", encoding="utf-8") as f:
        p_rows = {cd.manifest_person_key(r["person_id"]): r["split"] for r in csv.DictReader(f)}
    assert m_rows == p_rows
    # The committed manifest must not carry raw person slugs.
    with open(out / "persons.csv", encoding="utf-8") as f:
        raw_ids = {r["person_id"] for r in csv.DictReader(f)}
    assert raw_ids.isdisjoint(m_rows)
