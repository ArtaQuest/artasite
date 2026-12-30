# Dataset: turkish-female-names-famousbirthdays

Source: Hugging Face dataset `artaquest/turkish-female-names-famousbirthdays`,
file `turkish_female_famousbirthdays.zip` (about 1.45 GB). Private: downloading
needs an HF token. **Do not commit the dataset or any photo to this repository.**

## people.csv

32,049 rows, one per person. Columns:

| Column | Meaning |
|---|---|
| `matched_ascii_names` | ASCII form of the matched Turkish name(s) |
| `full_name` | Full name as listed |
| `profession` | Listed profession |
| `dob` | Birth date, `YYYY-MM-DD`. There is **no birth time**. |
| `place_of_birth` | Free text (for example `Kolkata, India`, `California`, `United States`); never empty in the current copy |
| `age` | Age as listed |
| `profile_url` | famousbirthdays.com profile URL; its last path segment is the person's slug |
| `photo_url` | URL of the main photo |
| `photo_path` | Absolute path of the main photo **on the machine that built the dataset** |
| `n_photos` | Number of photos for this person |
| `photo_urls` | `|`-separated photo URLs |
| `photo_paths` | `|`-separated absolute photo paths, same machine-specific prefix |

Birth years run from 1037 to 2023.

### Path mapping

`photo_path` and `photo_paths` start with a prefix from another machine
(`/workspace/turkish-names/famousbirthdays/photos/...`). Map them to paths
relative to the extracted dataset root by keeping everything after `/photos/`:

    /workspace/turkish-names/famousbirthdays/photos/<slug>/<slug>_N.jpg
      -> photos/<slug>/<slug>_N.jpg

## Photo layout

```
photos/<slug>/<slug>_1.jpg
photos/<slug>/<slug>_2.jpg
...
```

114,536 `.jpg` files in 32,049 slug folders, one folder per person. Every listed
path resolves, and there are no unlisted files.

## Summary statistics

Computed on the extracted copy with the current model parameters
(`model/model_parameters.json`: R6 = R_out/3 = 0.37182244, A_astro = 1/9,
gamma = 0.2), each person at **local solar noon of `dob`, longitude 0**.

Class distribution over the 32,049 persons:

| Class | Persons | Share | Photos |
|---|---|---|---|
| 1 | 4,396 | 13.72% | 15,424 |
| 2 | 3,996 | 12.47% | 14,206 |
| 3 | 4,143 | 12.93% | 14,821 |
| 4 | 3,614 | 11.28% | 12,969 |
| 5 | 3,229 | 10.08% | 11,565 |
| 6 | 3,170 | 9.89% | 11,193 |
| 7 | 3,107 | 9.69% | 11,014 |
| 8 | 3,167 | 9.88% | 11,630 |
| 9 | 3,227 | 10.07% | 11,714 |

- Noon-anchor accuracy (class equals the day-of-month digit root): 100%.
- Smallest class: 3,107 persons (class 7). A uniform test set can therefore hold
  at most 3,107 persons per class before any other constraint.
- Shannon entropy of the class distribution: 99.62% of log2(9).

Photos per person (`n_photos`):

| n_photos | Persons |
|---|---|
| 1 | 17,284 |
| 2 | 1,190 |
| 3 | 2,050 |
| 4 | 1,257 |
| 5 | 1,559 |
| 6 | 2,276 |
| 7 | 840 |
| 8 | 556 |
| 9 | 521 |
| 10 | 4,096 |
| 11 | 59 |
| 12 | 50 |
| 13 | 69 |
| 14 | 36 |
| 15 | 23 |
| 16 | 7 |
| 17 | 9 |
| 18 | 167 |

Most people (53.9%) have a single photo; 4,096 have exactly 10.

## Preparation

`data/prepare.py` (backed by the reusable API in `data/chrono_data.py`) converts
the extracted dataset into person-grouped, leakage-free splits with continuous
2D Chrono Phasor targets `(target_x, target_y)` and derived 9-way classes
(`1..9`).

### Usage

```bash
python3 research/chrono-phasor/data/prepare.py \
  --dataset-root /path/to/extracted-dataset \
  --out-dir /path/to/prepared \
  --seed 42
```

Key options:
- `--birth-time-mode`: `civil_0900` (default) evaluates each person at 09:00
  local civil time in `place_of_birth` using historical `zoneinfo` UTC offsets,
  clamped to the guaranteed Local Solar Time window `[06:00, 18:00]` so every
  birth date lands in its day-of-month digit-root class; un-geocodable places
  fall back to 09:00 LST at longitude 0 (`09:00 UTC`). `noon_lon0` / `solar_noon`
  reproduce the base-model noon audit.
- `--geocode-table`: optional offline CSV or JSON gazetteer mapping
  `place_of_birth` to `(lon, iana_tz)` (extends the built-in offline lookup).
- `--phash-threshold`: 64-bit DCT pHash Hamming distance threshold (default `6`).
  Exact and near-duplicates within a person are dropped; cross-person
  near-duplicates are either grouped together into `train` (`group_to_train`,
  default) or dropped (`drop_duplicate`) so no near-duplicate crosses splits.
- `--face-backend`: `none` (default), `auto`, or `insightface`, with a clean
  fallback to the full image whenever the detector is unavailable or finds no
  face.
- `--val-per-class`, `--test-per-class`: exact uniform persons per class for
  validation and test (default 10% of the smallest eligible class each).

### Outputs

- `persons.csv`: `person_id, slug, dob, place_of_birth, lon, tz_name, utc_iso, lst_hours, birth_time_status, target_x, target_y, digit_root, label, split`
- `images.csv`: `person_id, rel_path, split, target_x, target_y, label, phash, face_found`
- `split_summary.json`: per-split person and image counts by class, duplicate
  counts, face-detection rate, geocode hit rate, birth-time clamp/fallback
  rates, numerology fidelity, target RMS radius, seed, and model parameters.

### Reusable API (for CP-2, CP-3, CP-4)

Import from `research/chrono-phasor/data/chrono_data.py`:
- `evaluate_person(dob, lon, params, ...)` / `label_person(dob, lon, params, ...)`
- `evaluate_people(df, params, ...)` / `label_people(df, params, ...)`
- `resample_uniform(pool, labels, per_class, seed)` to rebuild uniform 9-class
  val/test subsets when candidate parameters change the labels.

When CP-6 (#471) merges variable astro-modulated peaks into
`model/chrono_phasor_ennead.py`, `chrono_data.py` inherits the updated targets
automatically.

### Unit tests (CPU-only, offline)

```bash
python3 -m pytest -q research/chrono-phasor/data
```

### Real-dataset split manifest (`split_manifest.csv`, `split_summary.json`)

`split_manifest.csv` stores `person_id_sha1,split`, where `person_id_sha1` is the first 16 hex characters of `sha1(person_id)`. Raw person slugs are not committed; regenerate the slug-to-hash mapping locally from `persons.csv` with `chrono_data.manifest_person_key`.

Generated with `prepare.py --birth-time-mode civil_0900 --phash-threshold 6 --val-frac 0.10 --test-frac 0.10 --seed 42`:

- **Persons:** 32,049 input / 32,049 kept
- **Images:** 114,536 input / 0 missing / 114,449 kept (87 within-person near-duplicates removed; 349 cross-person near-duplicate groups / 4,880 persons locked to `train` so no near-duplicate crosses split boundaries)
- **Geocoding & birth time:** 31,647 / 32,049 geocoded (**98.75%**), 402 fallback to 09:00 LST at lon 0 (**1.25%**), **0.0%** clamped, **100.0%** day-of-month numerology fidelity (32,049 / 32,049)
- **Target RMS radius:** `0.87475472`
- **Splits (person-grouped, uniform 9-class val & test):**
  - `train`: 27,279 persons (100,161 images)
  - `val`: 2,385 persons (265 per class × 9 classes; 7,169 images)
  - `test`: 2,385 persons (265 per class × 9 classes; 7,119 images) — **frozen until final CP-4 evaluation**
