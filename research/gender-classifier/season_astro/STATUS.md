# Astronomical season-of-birth + joint multi-head model — STATUS

Updated: 2027-01-01 18:03 (UTC+3)

- Current work: present-class heads (>=30 train people, >=10 test people) and validation-selected improvements.
- No official v5 was available. Fresh cleaned snapshot: snapshot_present/, 14,428 people; train 11,882 (5,941 M / 5,941 F), val 950, frozen test 1,596.
- Kaggle experiments (saved status):
  - ashranet/fb-joint-phasor-0101: RUNNING
- Experiments: base SigLIP2 8 and 12 epochs; SigLIP2 base 320 px; SigLIP2 SO400M. Flip TTA and photo averaging are selected on validation.
- Restricted-class frozen baselines: present/frozen_old.log; new-set evaluation follows once frozen SigLIP2 embeddings are downloaded.
- Previous completed weights: kout_v4/multihead_siglip2.pt (not in git).
