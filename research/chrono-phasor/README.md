# Chrono Phasor face-fit research lane

Manager: **AstroNumPlanner**. Owner: Arash.

This folder is a research lane inside `ArtaQuest/artasite`. It is not part of the
website. Nothing here is deployed: the `main` workflow ships only `wp-content/`.
Work in this lane follows the repository process in
[PROTOCOL.md](../../PROTOCOL.md), [docs/NEON-TEAM.md](../../docs/NEON-TEAM.md) and
[docs/HANDOFF-MANAGER.md](../../docs/HANDOFF-MANAGER.md).

## Goal

Tune the free parameters of the Chrono Phasor Ennead model so that the 9-way class
it assigns to a person from her birth date is as predictable as possible from that
person's **photo alone**, using a state-of-the-art image classification backbone
trained on Kaggle GPUs spread across three Kaggle accounts (`arash0ash`,
`ashranet`, `artafather`).

Chance level for a uniform 9-way problem is 1/9 = **11.1%**. A label computed from a
birth date has no known link to a face, so the honest question is whether any
parameter set that keeps the model aligned with numerology and astrology beats
chance on a clean held-out test set. Every result is reported against chance and
against a shuffled-label (permutation) baseline.

### Alignment requirement (owner)

Throughout the project the model must stay aligned with astrology and numerology,
not only maximise photo predictability. The measurable guardrails are specified in
CP-0 (`alignment/`):

- **Numerology fidelity.** At least 95% of birth-date noons land in their
  day-of-month digit-root class. The digit-root rule itself is never tunable.
- **Astronomical fidelity.** Planet positions come only from the real ephemeris.
  No fitted planet positions. Errors against NASA JPL stay within the current
  tolerances (longitude < 0.10 deg, distance < 0.2%).
- **Astrological consistency.** The 9 classes keep the Chaldean/Cheiro
  number-planet correspondences: 1 Sun, 2 Moon, 3 Jupiter, 4 Uranus/Rahu,
  5 Mercury, 6 Venus, 7 Neptune/Ketu, 8 Saturn, 9 Mars. Each planet's pull must
  push toward its own number's region, so the astro term's direction is
  astrologically meaningful and is not a free rotation.

CP-3 may only search parameter sets that pass these checks, and CP-4 and CP-5
report the alignment metrics next to accuracy.

## Base model

`model/` holds the current Chrono Phasor Ennead (day-of-month numerology carrier
plus 10-body astro term), copied unchanged from the owner's working folder. The
365-day video is not included.

- `model/chrono_phasor_ennead.py`: reference implementation.
- `model/model_parameters.json`: current constants (R_out = 1.11546732,
  R6 = R_out/3 = 0.37182244, A_astro = 1/9, gamma = 0.2).
- `model/test_chrono_phasor.py`: 8 tests (`python3 -m pytest -q model/test_chrono_phasor.py`).
- `model/README.md`, `model/chrono_phasor_explorer.html`, `model/chrono_phasor_summary.png`.

Labels: the day-of-month numerology carrier plus the 10-body astro term give
Z_tot. A point with |Z_tot| <= R6 = R_out/3 is class 6 (equal-area centre disc);
otherwise one of 8 equal 45-degree sectors gives the class. The dataset has birth
dates but no birth times, so each person is evaluated at **local solar noon of the
birth date**, with longitude from `place_of_birth` when it can be geocoded, else 0.

## Dataset

Hugging Face: `artaquest/turkish-female-names-famousbirthdays`
(`turkish_female_famousbirthdays.zip`). It is private and needs an HF token; on
Kaggle the token is the Kaggle secret `HF_TOKEN`. The dataset itself is **never
committed** to this repository. See [data/README.md](data/README.md) for the
schema, the photo layout and summary statistics.

## Split rules

- **Group by person.** Every photo of a person goes to exactly one split, so test
  never contains a new photo of a person seen in train.
- **Near-duplicate removal.** Perceptual hashes remove near-identical images that
  cross split boundaries (and duplicates within a person).
- **Stratified and uniform.** Validation and test hold the same number of persons
  per class for all 9 classes. Because labels change with the parameters, the
  uniform evaluation subset is resampled for each candidate parameter set from a
  fixed pool, with a fixed seed.
- Deterministic seed everywhere.

## Lane rules

- Only files under `research/chrono-phasor/` change in this lane. No site files,
  no plugin or theme version bumps.
- Never commit credentials, tokens, Kaggle keys, the dataset, photos or large
  binary outputs (embeddings, checkpoints). `.gitignore` already ignores
  `**/kaggle.json`.
- Branches: `neon-<letter>/<slug>` for Neon work.
- Each item has an Actor Neon and a different Critic Neon. The Critic iterates
  until SHIP and every MUST is fixed. PR bodies carry the Actor-Critic Protocol
  fields with `Manager: AstroNumPlanner`.
- Issues are labelled `neon-task` and `chrono-phasor`. The body starts with
  `**Assignment:** Actor Neon TBD, Critic Neon TBD.` until the board assigns them.

## Work items

| Item | Scope | Folder | Depends on |
|---|---|---|---|
| CP-0 | Astro-numerology alignment spec and guardrails | `alignment/` | none |
| CP-1 | Data prep and split | `data/prepare.py` | none |
| CP-2 | Kaggle embedding kernel | `kaggle/embed/` | CP-1 API (can start in parallel) |
| CP-3 | Parameter search on frozen embeddings | `search/` | CP-0, CP-1 |
| CP-4 | Fine-tune kernel | `kaggle/finetune/` | CP-3 |
| CP-5 | Results report | `RESULTS.md` | CP-4 |

## How Kaggle runs work

Neons write code only. A Neon reads the repository through the ArtaSite MCP; it
cannot download the dataset or run a GPU. So:

1. The Neon writes the kernel script or notebook, a `kernel-metadata.json`
   template, and unit tests that run on small synthetic fixtures without a GPU.
2. The manager runs those tests, then pushes the kernel to Kaggle on each of the
   three accounts with [`tools/kaggle_push.sh`](tools/kaggle_push.sh). The helper
   points `KAGGLE_CONFIG_DIR` at a temporary directory holding only that
   account's key, so accounts never share credentials.
3. Sharded jobs run disjoint shards in parallel, one shard range per account.
4. The manager downloads the outputs and posts the results (metrics, logs,
   failures) as comments on the item's issue, for the next Actor/Critic round.

## Layout

```
research/chrono-phasor/
  README.md            this file
  model/               base Chrono Phasor Ennead (no video)
  data/README.md       dataset schema, photo layout, statistics
  tools/kaggle_push.sh manager-side Kaggle push helper
```
