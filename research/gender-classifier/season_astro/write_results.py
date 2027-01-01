import json
OUT = '/workspace/gender_fb/season_astro/'
FN = json.load(open(OUT + 'frozen_new.json'))
FO = json.load(open(OUT + 'frozen_old.json'))
MH = json.load(open(OUT + 'kout/metrics_multihead.json'))
MX = json.load(open(OUT + 'multihead_extra.json'))
LS = json.load(open(OUT + 'label_stats.json'))

HEAD_TITLE = {'gender': 'Gender (2)', 'season_hemi': 'Astronomical season, hemisphere-aware (4) — PRIMARY',
              'season_north': 'Astronomical season, no flip / Northern convention (4) — secondary',
              'daynum': 'Day-number class (9)', 'sun_trop': 'Western tropical Sun sign (12)',
              'sun_sid': 'Sidereal Sun sign, Lahiri (12)', 'lifepath': 'Life Path (9)', 'occupation': 'Occupation'}

def pct(x): return f'{100*x:.2f}%'

def row(name, r):
    ci = f"[{100*r['ci95'][0]:.2f}, {100*r['ci95'][1]:.2f}]"
    bg = r.get('by_gender')
    bgs = f"{100*bg['M']['balanced_accuracy']:.1f} / {100*bg['F']['balanced_accuracy']:.1f}" if bg else '—'
    qq = r.get('q_bh')
    qs = '—' if qq is None else f'{qq:.3f}'
    return f"| {name} | {pct(r['balanced_accuracy'])} | {ci} | {100*r['macro_f1']:.2f}% | {r['p_perm']:.4f} | {qs} | {bgs} |"

HDR = "| Predictor | Balanced acc. | 95% CI | Macro-F1 | Perm. p | BH q | By gender (M / F) |\n|---|---:|---:|---:|---:|---:|---:|"

def frozen_table(D, h):
    H = D['heads'][h]
    lines = [f"#### {HEAD_TITLE[h]} — chance {100*H['chance']:.2f}%, test n = {H['n_test']}", '', HDR]
    for r in H['predictors']:
        if h == 'gender' and r['predictor'] == 'Gender label':
            continue
        name = r['predictor']
        if name == 'Birth year + month' and h in ('season_hemi', 'season_north', 'sun_trop', 'sun_sid'):
            name += ' (calendar-derived, circular)'
        if name == 'Gender label':
            name = 'Gender label (gender-only baseline)'
        lines.append(row(name, r))
    return '\n'.join(lines)

L = []
L.append('# Astronomical season of birth and joint multi-head classifier — RESULTS\n')
L.append('Generated 2027-01-01 (Europe/Istanbul). Code: build_labels.py, frozen_eval.py, kernel_multihead/.\n')
L.append('## Setup\n')
L.append('- **Birth instant:** 09:00 local civil time at the birthplace, using the birthplace IANA time zone from the offline gazetteer of research/chrono-phasor/data/chrono_data.py (plus a few extra places); UTC if the place cannot be resolved. '
         f"New set: {LS['new_v2']['tz_known']} resolved, {LS['new_v2']['tz_utc_fallback']} UTC fallback, {LS['new_v2']['missing_dob']} people without a birth date (excluded from all date-derived heads). "
         f"Old set: {LS['old_female']['tz_known']} resolved, {LS['old_female']['tz_utc_fallback']} UTC fallback.")
L.append('- **Astronomical seasons:** exact equinox/solstice instants of each birth year (skyfield, JPL de421, UTC). Spring = March equinox to June solstice, etc.')
L.append(f"- **Hemisphere flip (primary label):** seasons swapped (spring↔autumn, summer↔winter) for births in Southern-Hemisphere countries. New set: {LS['new_v2']['south']} people flipped ({', '.join(f'{k} {v}' for k, v in LS['new_v2']['south_countries'].items())}). Old set: {LS['old_female']['south']} flipped.")
L.append('- **Day-number class:** 1 + ((day of month − 1) mod 9).')
L.append('- **Western Sun sign:** floor(λ/30°) of the apparent geocentric tropical ecliptic longitude of the Sun (skyfield).')
L.append('- **Sidereal Sun sign:** floor(((λ − ayanamsa) mod 360°)/30°), Lahiri ayanamsa = 23.85709° at J2000 plus IAU 2006 general precession (pyswisseph could not be built on this box).')
L.append('- **Life Path:** month, day and year digit sums reduced separately to 1–9 (masters reduced), summed and reduced to 1–9.')
L.append('- **Occupation:** famousbirthdays profession, gendered forms stripped (Actress→Actor, etc.), TikTok/YouTube/Instagram/Twitch Star merged into *Social Media Star*, singer genres and rapper merged into *Singer/Rapper*, author types into *Writer*. Classes = top normalized occupations with ≥ 100 people in train+val (max 20); other people are masked out of this head.')
sn, so = LS['new_v2'], LS['old_female']
L.append(f"- **Tropical vs sidereal sign:** they differ for {100*sn['tropical_vs_sidereal_differ']:.1f}% of the new set and {100*so['tropical_vs_sidereal_differ']:.1f}% of the old set; whenever they differ, the sidereal sign is the previous tropical sign (shift of exactly one sign: {sn['shift_counts'].get('1')} of {sn['shift_counts'].get('1',0)+sn['shift_counts'].get('0',0)} new, {so['shift_counts'].get('1')} of {so['shift_counts'].get('1',0)+so['shift_counts'].get('0',0)} old). This is slightly below the expected ~80%, because the Lahiri ayanamsa is about 23.6° on average for these birth years (≈23.6/30 = 79%) and the sign boundaries depend on the time of day.\n")
L.append('**Evaluation.** Balanced accuracy (so unequal class sizes do not matter). 95% CIs: stratified bootstrap over test people (2,000). Permutation p: test labels permuted with predictions fixed (2,000 permutations; minimum 0.0005). BH q: across predictors within each head and dataset (majority baseline excluded). '
         'Frozen probes: multinomial logistic regression, class-balanced; embeddings standardized and reduced to 256 PCA components fit on train; C chosen from {0.0003 … 0.3} by validation balanced accuracy; refit on train+val; scored on test. Person-level features (mean over a person\'s crops).\n')
L.append('**Datasets.** New mixed-gender set: latest clean build **v3**, 9,100 people (4,638 M / 4,462 F), 13,956 crops; snapshot in snapshot_v3/. The test set is the frozen test set clean/frozen_test_ids.csv (1,596 people, 798 M / 798 F), which is identical to the v3 test split. Train 6,706 / val 798. '
         'Old cleaned female set: 25,175 people, existing split train 21,528 / val 1,838 / test 1,809.\n')
L.append('**Caveat on "Birth year + month":** birth month (with the day) determines the season and both Sun signs, so for those heads this baseline is a calendar lookup, not a face-based predictor. It is shown only as a sanity check that the labels are recoverable from the date.\n')

L.append('## 1. New mixed-gender set (v3): frozen logistic-regression baselines\n')
for h in ['gender', 'season_hemi', 'season_north', 'daynum', 'sun_trop', 'sun_sid', 'lifepath', 'occupation']:
    L.append(frozen_table(FN, h)); L.append('')
L.append('Gender head: balanced accuracy equals accuracy here because the frozen test set is 50/50. The other worker\'s v3 gender result for frozen SigLIP2 + logistic regression is 98.87%; the 98.62% here uses the same backbone with PCA-256 features and balanced-accuracy C selection.\n')

L.append('## 2. Old cleaned female set: frozen logistic-regression baselines\n')
L.append('Previous astrological-season result on this set (Sun longitude, no flip): AdaFace 26.4% [24.3–28.4], p = 0.073; others 24–26%; lowest q 0.38. The rerun below uses one common lighter setup for all predictors (PCA-256, single validation split), so numbers differ slightly from that earlier run.\n')
for h in ['season_hemi', 'season_north', 'daynum', 'sun_trop', 'sun_sid', 'lifepath', 'occupation']:
    L.append(frozen_table(FO, h)); L.append('')
L.append('The old set is female-only, so there is no gender head and no gender-only occupation baseline.\n')

L.append('## 3. Joint multi-head model (new mixed-gender v3)\n')
L.append(f"One shared SigLIP2 ViT-B/16 backbone ({MH['backbone']}), fine-tuned end to end on Kaggle (kernel artafather/fb-multihead-joint), with seven linear heads: gender (2), astronomical season hemisphere-aware (4), day-number (9), Western tropical Sun sign (12), sidereal Sun sign (12), Life Path (9), occupation ({MH['K']['occupation']}). "
         'Loss = Σ_h ½·exp(−s_h)·CE_h + ½·s_h (Kendall uncertainty weighting, s_h learned). Gender uses plain cross-entropy; the other heads use class-balanced cross-entropy. '
         f"{MH['epochs']} epochs; the epoch is chosen by the best mean validation balanced accuracy over the non-gender heads (best epoch {MH['best_epoch']}). Person-level logits are the mean over the person's crops. "
         'Learned loss weights ½·exp(−s_h): ' + ', '.join(f"{k} {v:.3f}" for k, v in MH['final_loss_weights'].items()) + '. Weights are saved as multihead_siglip2.pt outside git.\n')
L.append('| Head | Balanced acc. | 95% CI | Accuracy | Macro-F1 | Perm. p | BH q (across heads) | By gender (M / F) | Single-task reference |\n|---|---:|---:|---:|---:|---:|---:|---:|---|')
ref = {}
for h, fh in [('gender', 'gender'), ('season', 'season_hemi'), ('daynum', 'daynum'), ('sun_trop', 'sun_trop'), ('sun_sid', 'sun_sid'), ('lifepath', 'lifepath'), ('occupation', 'occupation')]:
    preds = {r['predictor']: r for r in FN['heads'][fh]['predictors']}
    best_face = max([preds[k] for k in preds if k in ('ArcFace (buffalo_l)', 'SigLIP2 ViT-B/16')], key=lambda r: r['balanced_accuracy'])
    ref[h] = f"frozen {best_face['predictor']} {pct(best_face['balanced_accuracy'])}"
ref['gender'] += '; frozen SigLIP2 gender run 98.87%'
names = {'gender': 'Gender (2)', 'season': 'Astronomical season, hemisphere-aware (4)', 'daynum': 'Day-number (9)', 'sun_trop': 'Western tropical Sun sign (12)',
         'sun_sid': 'Sidereal Sun sign (12)', 'lifepath': 'Life Path (9)', 'occupation': f"Occupation ({MH['K']['occupation']})"}
def mh_row(name, r, q, rf):
    bg = r.get('by_gender')
    bgs = f"{100*bg['M']['balanced_accuracy']:.1f} / {100*bg['F']['balanced_accuracy']:.1f}" if bg else '—'
    return f"| {name} | {pct(r['balanced_accuracy'])} | [{100*r['ci95'][0]:.2f}, {100*r['ci95'][1]:.2f}] | {('—' if r['accuracy'] != r['accuracy'] else pct(r['accuracy']))} | {100*r['macro_f1']:.2f}% | {r['p_perm']:.4f} | {q} | {bgs} | {rf} |"
for h in ['gender', 'season', 'daynum', 'sun_trop', 'sun_sid', 'lifepath', 'occupation']:
    L.append(mh_row(names[h], MH['test'][h], f"{MX['q_bh_across_heads'][h]:.3f}", ref[h]))
    if h == 'season':
        L.append(mh_row('Astronomical season, no flip (4) — secondary', dict(MX['season_north'], accuracy=float('nan')), '—', 'see frozen table'))
L.append('')
L.append('The no-flip row re-scores the hemisphere-aware season head after mapping its predictions back to the Northern convention for Southern-Hemisphere births (the head was trained on the hemisphere-aware label).\n')
oc = MX['occupation']
L.append('**Occupation head, confusion summary (test).** Rows = true, columns = predicted.\n')
L.append('| True \\\\ Pred | ' + ' | '.join(oc['classes']) + ' | n | recall |\n|' + '---|' * (len(oc['classes']) + 3))
for i, c in enumerate(oc['classes']):
    L.append(f"| {c} | " + ' | '.join(str(v) for v in oc['confusion'][i]) + f" | {oc['per_class_n'][c]} | {100*oc['per_class_recall'][c]:.1f}% |")
L.append('')
L.append('## Takeaways\n')
L.append('- **Gender** is learned well by the joint model (98.31%), close to the single-task frozen SigLIP2 probe on v3 (98.87%).')
L.append('- **Occupation** is predictable from faces well above chance and above the gender-only, birth-year and name baselines (joint 56.3%, frozen SigLIP2 56.1%, vs 12.5% chance). It is not explained by gender alone.')
L.append('- **Date-derived heads** (season, day number, Western and sidereal Sun sign, Life Path): the joint model is at chance on the test set for all of them. Among frozen probes on the new set, ArcFace is slightly above chance for the hemisphere-aware season (27.2%, q 0.037) and the Western Sun sign (10.2%, q 0.022), but the birth-year-only baseline reaches 27.4% on season, and these small effects do not appear on the old female set (all season probes 24.3–26.0%, none significant) or in the fine-tuned joint model. Treat them as not replicated.')
L.append('- The old-set day-number probes reach 12.2–13.1% vs 11.1% chance (EVA02 p 0.003, q 0.027); the earlier day-number scan already found no confirmed face signal for day number.')
open(OUT + 'RESULTS.md', 'w').write('\n'.join(L) + '\n')
print('written')
