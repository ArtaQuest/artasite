# Astronomical season-of-birth + joint multi-head model — STATUS

Updated: 2027-01-01 16:49 (UTC+3)

- Western (tropical) Sun sign head removed. Sidereal (Lahiri) heads: Sun, Moon, Mercury, Venus, Mars, Jupiter, Saturn, Uranus, Neptune, Pluto and Rahu (mean node).
- New mixed-gender set: v4 clean build (11,792 people, including Turkish female data in training), frozen test set clean/frozen_test_ids.csv (1,596). Train 9,256 / val 940 / test 1,596.
- Joint 16-head SigLIP2 model trained on Kaggle (artafather/fb-multihead-joint, version 3), with exact 50/50 gender-balanced training and per-head class-balanced losses. Outputs in kout_v4/; weights in kout_v4/multihead_siglip2.pt (not in git).
- New-set frozen baselines (ArcFace and SigLIP2) and lookup baselines complete: frozen_new_v4.json, frozen_old_v4.json, lookup_baselines.json.
- Frozen baselines for the old female set are complete.
- Label sanity checks: label_stats_bodies.json. RESULTS.md updated for v4.
