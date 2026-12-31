# Chrono Phasor: can a first name predict the map? (PRELIMINARY)

**Status: preliminary.** The final runs must use only people with `keep_final == true` in
`/workspace/cp_work/clean/clean_people.csv` (the intersection of name cleaning and face cleaning).
That file did not exist when this was written, so these results use all 32,049 people plus the
name filtering described below. To rerun on the cleaned set:

```bash
cd /workspace/cp_work/names && ./run_all.sh cleaned      # picks up clean_people.csv automatically
# or: ../venv/bin/python filter_names.py --keep-list /path/to/clean_people.csv
```

## Data and names

- Metadata: `people.csv`, 32,049 people. Name = `matched_ascii_names`.
- **Unique names: 1,558** across all people (1,516 appear in train).
- The folded first token of `full_name` equals `matched_ascii_names` for 99.98% of people
  (1,561 unique), so it is not a separate signal.
- Split: `split_manifest.csv`, joined by `sha1(slug)[:16]`. Train 27,279, validation 2,385, test 2,385.
- Targets: Track B tuned phasor (`winning_phasor_params.json`, `fast_cp6.py`), the same targets the face
  models used. Train/validation match the saved Track B targets to 5e-8. Test comes from
  `r3_outputs/test_trackB_targets.npz`. Class = day-of-month digital root, and the geometric class of
  every target equals that label. r6 = 0.344876.

## Name filtering ("remove the noises", remove male names)

Applied to names, keeping everyone regardless of birthplace:

1. Drop names with fewer than 5 train people.
2. Drop names common in US SSA baby-name data: at least 500 births since 1950, male or female.
   ssa.gov returned 403 from this box, so the SSA national data came from the public mirror
   `github.com/hackerb9/ssa-baby-names` (`alldata.txt`, 1880–2020).
   Exception: kept if the name is a genuinely common Turkish female name (Deniz, Elif, Zeynep, Aylin, Leyla).
3. Drop non-Turkish names that are rare in the US but common elsewhere (Ale, Duda, Rafa, Agnieszka, ...).
4. Drop names that are mainly male in Turkish or English usage (hand list plus SSA male share ≥ 0.8):
   Barış, Can, Arda, Emir, Eren, Anıl, Ben, Luis, Ivan, ...
5. Hand-checked borderline cases:
   - Deniz: kept, flagged as a unisex Turkish name that is commonly female.
   - Can: dropped as mainly male.
   - Ece, Su, Ela: genuine Turkish female names, but each has fewer than 5 train people, so dropped.
   - Ayla, Melisa, Selma, Sultan, Mina, Ada, Kaya, Sina: dropped as noisy or ambiguous (see `note` in the CSV).
   - Leyla, Aylin, Nil, Sıla: kept but flagged as borderline.

| Outcome | Names |
|---|---:|
| Kept (Turkish female, ≥ 5 train) | 18 |
| Removed: fewer than 5 train | 702 |
| Removed: male | 226 |
| Removed: SSA-common noise | 574 |
| Removed: other non-Turkish noise | 38 |

**18 names remain, far fewer than 500, so all 18 are used.** They cover 119 train, 10 validation and
4 test people. Every removed name and its reason is in `removed_names.csv`.

Kept: Leyla, Deniz, Elif, Nil, Aylin, Ayşe, Cansu, Gizem, Demet, Özge, Aslı, Esra, Ezgi, Hande, Sıla, Sinem, Tuğba, Zeynep.

## Name → class model

For each kept name, the train people give class-balanced weighted counts (weight 1/N_class). These are
smoothed toward the uniform prior with strength α. α = 100 was chosen by 5-fold train CV log-loss; it is
the strongest smoothing tried, which means the per-name counts carry almost no signal.
The 18 names are then assigned to classes by maximum-weight assignment with equal quotas, so each class
gets exactly 2 names. A name's mean 2D point is its class-balanced, smoothed train mean target.

### Evaluation (people given their name's assigned class and mean point)

| Split | People | Balanced acc. (95% CI) | Macro-F1 | R² | Permutation p (bal. acc.) | Permutation p (R²) |
|---|---:|---|---:|---:|---:|---:|
| Validation | 10 | 0.313 [0.000, 0.533] | 0.278 | −0.028 | 0.056 | 0.025 |
| **Test** | 4 | 0.250 [0.000, 0.500] | 0.111 | −0.106 | 0.251 | 0.123 |
| Validation + test | 14 | 0.271 [0.071, 0.458] | 0.259 | −0.048 | 0.046 | 0.011 |
| Train (in-sample) | 119 | 0.281 | 0.280 | +0.005 | | |

Predicted-class counts on test: 1→1, 4→1, 6→1, 7→1, and 0 for the other classes. On validation:
1→2, 2→1, 3→1, 4→3, 7→2, 9→1. The balanced assignment spreads the *names* evenly (2 per class), but with
only 4–10 held-out people the *person* counts cannot be even. The raw mean points all lie inside the
centre disc, so their geometric class is 6 for every person. The class comes from the balanced assignment.

The permutation p-values on validation + test (0.046 and 0.011) come from 14 people. The null mean of
balanced accuracy is about 0.10 because several classes are absent. Test alone is not significant, and
test R² is negative. Treat this as no reliable evidence.

### Per-name results (`top500_name_classes.csv`, 18 rows)

Name-level class counts: exactly 2 names in each of classes 1–9.

The 10 most confident names, by smoothed probability of the assigned class:

| Name | n_train | Assigned class | P(assigned) | Enrichment | Train p | BH q |
|---|---:|---:|---:|---:|---:|---:|
| Sinem | 5 | 3 | 0.133 | 1.20 | 0.217 | 0.731 |
| Deniz | 11 | 4 | 0.129 | 1.16 | 0.296 | 0.731 |
| Gizem | 7 | 7 | 0.127 | 1.14 | 0.176 | 0.731 |
| Elif | 8 | 1 | 0.126 | 1.13 | 0.158 | 0.731 |
| Aslı | 5 | 8 | 0.125 | 1.12 | 0.290 | 0.731 |
| Zeynep | 5 | 9 | 0.123 | 1.10 | 0.193 | 0.731 |
| Leyla | 12 | 2 | 0.123 | 1.10 | 0.681 | 0.962 |
| Ezgi | 5 | 9 | 0.122 | 1.10 | 0.325 | 0.731 |
| Cansu | 7 | 8 | 0.122 | 1.09 | 0.829 | 0.962 |
| Hande | 5 | 1 | 0.121 | 1.09 | 0.320 | 0.731 |

Uniform probability is 0.111. Because of the quota assignment, the assigned class is not always the
name's most probable class.

The 5 names most strongly associated with a class, by train-only permutation p-value of a chi-square
test against the other train people: Elif (p 0.158), Gizem (0.176), Zeynep (0.193), Sinem (0.217),
Aslı (0.290). **None survives Benjamini–Hochberg correction**: the smallest q is 0.731.

## Direct name → class association (train only)

| Set | Names | People | χ² (dof) | Permutation p (χ²) | MI (nats) | Null MI | Permutation p (MI) |
|---|---:|---:|---|---:|---:|---:|---:|
| Kept names | 18 | 119 | 119.7 (136) | 0.895 | 0.612 | 0.653 | 0.813 |
| All names with ≥ 30 people, before filtering | 229 | 19,434 | 1842.4 (1824) | 0.373 | 0.0488 | 0.0488 | 0.486 |

No kept name has 30 or more people. In both sets the name carries no detectable information about the class.

## Person-level models (people with kept names)

Features: out-of-fold class-balanced smoothed target encoding, character 2–4-grams, and the
multilingual MiniLM sentence embedding of the name. Models: class-balanced ridge for the 2D target and
class-balanced logistic regression for the 9 classes, with quota decoding. The feature set was selected
by validation R²: character n-grams + embedding.

| Test (4 people) | R² | Balanced acc. | Macro-F1 |
|---|---:|---:|---:|
| Name model (n-grams + embedding) | −0.109 | 0.500 | 0.222 |
| Birth year alone | −0.207 | 0.000 | 0.000 |
| Name + birth year | −0.121 | 0.250 | 0.074 |
| Shuffled labels (mean of 20) | −0.126 | 0.100 | |

Validation: R² −0.038, decoded balanced accuracy 0.313 (10 people). With 4 test people these numbers
cannot distinguish any model from chance. The raw ridge predictions again all fall in class 6. Decoding
spreads them, but with fewer than 9 test people a quota of about 1/9 each is impossible.

## Conclusion

After removing noisy and male name matches, only 18 Turkish female names with at least 5 train people
remain, covering 133 held-in/held-out people in total and only 14 held out. Neither the name-level nor
the person-level analysis shows reliable evidence that a first name predicts the Chrono Phasor position
or class. This is preliminary until it is rerun on the `keep_final` intersection.

## Files

- `build_table.py`: joins the split to people.csv and builds the Track B targets.
- `filter_names.py`: name filtering; optional `--keep-list` (uses `keep_final` if present).
- `embed_names.py`: MiniLM embeddings of the names.
- `analyze_names.py`: models, controls, association tests, CSV.
- `top500_name_classes.csv`: one row per kept name.
- `removed_names.csv`: every name with its status and reason (male names are marked `male`).
- `results_preliminary.json`, `filter_result_preliminary.json`.

No raw personal data is committed; the CSVs hold per-name aggregates only.
