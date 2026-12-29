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
