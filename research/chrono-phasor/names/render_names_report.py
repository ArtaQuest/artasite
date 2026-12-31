#!/usr/bin/env python3
"""Render NAMES.md from aggregate results."""
import json, sys
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parent))
import eval_names_convex as ev

R = json.loads((ev.OUT / "results_names_convex.json").read_text())
T = json.loads((ev.OUT / "name_tables_results.json").read_text())
S = R["selection"]; sel = S["selected"]; M = R["variants_meta"]; D = R["dataset"]

def pct(x): return f"{100*x:.2f}%"
def ci(v): return f"{100*v[0]:.2f}–{100*v[1]:.2f}%"
def cnt(v): return "/".join(str(v[str(k)]) for k in range(1, 10))
def label(k):
    if k == "trackB": return "Track B"
    if k == "trackB_uranus1": return "Track B, Uranus = 1"
    m = M[k]
    return f"Convex p={m['p']:g}, λ={m['lam_rel']:g}"

header = "| Model | Balanced accuracy (95% CI) | Macro-F1 | 2D R² raw | 2D R² decoded | Predictions, classes 1–9 |\n|---|---:|---:|---:|---:|---|"
def row(name, m):
    return f"| {name} | {pct(m['balanced_accuracy'])} ({ci(m['balanced_accuracy_ci95'])}) | {m['macro_f1']:.4f} | {m['r2_raw']:+.5f} | {m['r2_decoded']:+.5f} | {cnt(m['pred_class_counts'])} |"

rows = [("trackB", "Track B"), ("trackB_uranus1", "Track B, Uranus = 1")]
rows += [(k, label(k)) for k in S["best_by_p"].values()]
test = R["test"]; shuf = R["controls"]["shuffled_training"]; hp = R["controls"]["heldout_permutation"]
out = []; a = out.append
a("# Chrono Phasor: predicting the map from a first name\n")
a(f"**Final analysis on the cleaned shared dataset.** First names show no useful ability to predict the numerology class or the 2D Chrono Phasor position. "
  f"The selected convex gravity model is **p = {S['learned_p']:g}, λ = {S['selected_lambda']:g}**, chosen on validation. "
  f"On the 1,809 test people it gets balanced accuracy {pct(test['name']['balanced_accuracy'])} (chance 11.11%) and raw 2D R² {test['name']['r2_raw']:+.5f}.\n")
a("This replaces the preliminary analysis, which used the uncleaned data and filtered names.\n")
a("## Data\n")
a(f"- Only people with keep_final = true in the shared cleaned dataset: **{D['n_people']:,} people**, {D['splits']['train']:,} train, {D['splits']['val']:,} validation and {D['splits']['test']:,} test. Original splits are preserved.")
a("- No further name filtering. Names from every language are included; the shared cleanup had already removed males and other unusable records.")
a(f"- {D['unique_names']:,} unique first names ({D['unique_names_train']:,} in train); {D['names_with_at_least_5_train']} have at least 5 training people.")
a(f"- The top 500 names are ranked by training frequency; the least frequent has {D['top500_min_train']} training people. They cover {D['top500_coverage']['train']:,} train, {D['top500_coverage']['val']:,} validation and {D['top500_coverage']['test']:,} test people.")
a("- Class = 1 + ((day − 1) mod 9). Class 6 is the central disc; the other eight classes are 45° wedges. All generated training and validation targets, and all selected test targets, agree with this class.")
a("- Person-level evaluation includes every person in each held-out split, including names outside the top 500.\n")
a("| Split | Actual counts, classes 1–9 |\n|---|---|")
for s in ("train","val","test"):
    a(f"| {s} | {cnt(D['class_counts'][s])} |")
a("\n## Model and selection\n")
a("- Gravity contribution: w_b = M_b / r_b(t)^p, with nonnegative learned masses and geocentric distance at birth. Normalization prevents the all-zero solution, and linear constraints keep each point in its numerology region.")
a("- For fixed daily peaks, each step minimizes the class-balanced cross-fitted error of the part of the target that name features cannot predict, plus a penalty pulling masses toward the real-mass initialization. Daily peaks are then recomputed. The solver uses CLARABEL for at most 24 damped iterations, on training people only.")
a("- All **20** combinations of p in {1, 1.5, 2, 2.5, 3} and relative λ in {0, 0.1, 1, 10} were solved and evaluated.")
a("- Name features: out-of-fold smoothed class encoding of the first name, plus normalized character 2–4-grams. Class-balanced ridge predicts the 2D point; a separate class-balanced ridge classifier predicts the nine classes.")
a("- Baselines: Track B from winning_phasor_params.json, using fast_cp6.py for training and validation and the equivalent torch implementation for test; and Track B with the Uranus multiplier changed from 6.86 to 1.")
a("- Birth year uses cubic spline features. Name + birth year concatenates both feature sets.")
a(f"- Selection criterion: {S['criterion']} The best λ is chosen for each p, and the best pair across the grid defines the learned p. Classifier regularization is chosen separately by validation balanced accuracy.")
a("- Numerology classes are identical for every phasor. The classifier therefore makes the same class predictions for every variant; only the 2D regression differs.")
a("- Decoding assigns exact equal quotas within each evaluated batch, maximizing the sum of classifier scores without using the batch's labels.")
a("- Raw R² uses the regression output. Decoded R² projects that output into the region of the decoded class.")
a("- Confidence intervals are percentile intervals from 2,000 bootstrap resamples of people.")
a("- Selection was frozen before this analysis scored the test set. The test set was scored once, for the selected convex model and its controls. Earlier face-model experiments had already used this test split.\n")

a("## Validation results\n\n" + header)
for k,l in rows: a(row(l,R["validation"][k]["name"]))
a(row(f"**Selected / learned p: {label(sel)}**",R["validation"][sel]["name"]))
a("\n### Validation controls for the selected model\n\n" + header)
for f in ("name","year","name+year"): a(row(f,R["validation"][sel][f]))

a("\n### Validation controls for each phasor\n")
a("| Phasor | Birth year: R² raw | Birth year: R² decoded | Birth year: balanced accuracy | Name + year: R² raw | Name + year: R² decoded | Name + year: balanced accuracy |\n|---|---:|---:|---:|---:|---:|---:|")
for k,l in rows:
    y=R["validation"][k]["year"]; c=R["validation"][k]["name+year"]
    a(f"| {l} | {y['r2_raw']:+.5f} | {y['r2_decoded']:+.5f} | {pct(y['balanced_accuracy'])} | {c['r2_raw']:+.5f} | {c['r2_decoded']:+.5f} | {pct(c['balanced_accuracy'])} |")

a("\n### All convex solutions on validation\n")
a("| p | λ | Name R² raw | Name R² decoded | Solver status | Final mass change |\n|---:|---:|---:|---:|---|---:|")
for k,m in M.items():
    if m["kind"]=="convex":
        v=R["validation"][k]["name"]
        a(f"| {m['p']:g} | {m['lam_rel']:g} | {v['r2_raw']:+.6f} | {v['r2_decoded']:+.5f} | {m['solver_status']} | {m['scp_last_change']:.2e} |")

a("\n## Test results\n\n" + header)
for f,l in (("name","Selected convex: name"),("year","Birth year only"),("name+year","Name + birth year")):
    a(row(l,test[f]))
for s,title in (("val","validation"),("test","test")):
    a(row(f"Shuffled training labels ({title}, first of {shuf[s]['n_perm']} runs)",shuf[s]["first_run"]))

a("\n### Permutation tests for the selected model\n")
a("The shuffled-training control jointly permutes training classes and 2D targets, rebuilds the target encodings, and refits both models. The held-out control keeps predictions fixed and permutes held-out class/target pairs. All p-values are one-sided.\n")
a("| Split | Null | Permutations | Mean balanced accuracy | p (accuracy) | Mean raw R² | p (R²) |\n|---|---|---:|---:|---:|---:|---:|")
for s in ("val","test"):
  for name,c in (("Retrained on shuffled training labels",shuf[s]),("Permuted held-out labels",hp[s]["name"])):
    a(f"| {s} | {name} | {c['n_perm']} | {pct(c['balanced_accuracy_mean'])} | {c['p_balanced_accuracy']:.4f} | {c['r2_raw_mean']:+.5f} | {c['p_r2']:.4f} |")

a("\n### Paired test comparisons\n")
a("| Comparison | Difference in balanced accuracy (95% CI) | Difference in raw R² (95% CI) |\n|---|---:|---:|")
for key,c in R["controls"]["paired_comparisons"]["test"].items():
    other=key.replace("_minus_name",""); b=c["balanced_accuracy_ci95"]; r=c["r2_raw_ci95"]
    a(f"| {other} minus name | {100*c['balanced_accuracy_difference']:+.2f} pp ({100*b[0]:+.2f} to {100*b[1]:+.2f}) | {c['r2_raw_difference']:+.5f} ({r[0]:+.5f} to {r[1]:+.5f}) |")

a("\n## Solved masses\n")
a(f"Masses relative to the Sun for the selected solution, {label(sel)}.\n")
a("| Body | Solved M / M(Sun) | Real M / M(Sun) |\n|---|---:|---:|")
sm=M[sel]
for b,v in sm["mass_relative_to_sun"].items():
    a(f"| {b} | {v:.6g} | {sm['real_mass_relative_to_sun'][b]:.6g} |")
a(f"\nThese masses should not be interpreted physically. The selected solution's last convex subproblem returned **{sm['solver_status']}**, and several masses are extreme. Most grid solutions reached the 24-iteration limit while their masses were still changing. Differences between the name-only R² values are extremely small, so the selected p is not a reliable estimate.\n")

a("## Train-only association between name and class\n")
a("Pearson chi-square and mutual information were compared with 5,000 permutations of training labels.\n")
a("| Set | Names | People | χ² (df) | χ² permutation p | MI (nats) | MI null mean | MI permutation p |\n|---|---:|---:|---:|---:|---:|---:|---:|")
for x in T["association"]:
    a(f"| {x['set']} | {x['n_names']} | {x['n_people']:,} | {x['chi2']:.2f} ({x['dof']}) | {x['p_chi2_perm']:.4f} | {x['mutual_information_nats']:.5f} | {x['mi_null_mean']:.5f} | {x['p_mi_perm']:.4f} |")
a(f"\nEach top-500 name was also compared with the remaining training people using a permutation χ² test (5,000 permutations), followed by Benjamini–Hochberg correction. **{T['n_per_name_p_lt_0_05']}** names have p < 0.05; **{T['n_per_name_q_lt_0_05']}** have q < 0.05. The smallest q is {T['per_name_min_q']:.4f}.\n")

a("## Top 500 name table\n")
a("top500_name_classes.csv contains one row per name and is built only from training people.\n")
a("- predicted_class: balanced assignment of the fitted name classifier's scores across the 500 names. Counts for classes 1–9: " + cnt(T["name_class_counts"]) + ".")
a("- class_probabilities: class-balanced training frequencies, smoothed toward uniform with strength 10, ordered from class 1 to 9.")
a("- mean_x, mean_y: class-balanced, smoothed mean training position under the selected phasor. predicted_x, predicted_y: the name model's regression output.")
a("- p, q: per-name permutation p-value and BH-adjusted q-value.\n")
a("The ten most confident names have the highest probability for their assigned class.\n")
a("| Name | Train people | Predicted class | Probability | Mean x | Mean y | p | q |\n|---|---:|---:|---:|---:|---:|---:|---:|")
for x in T["top10_confident"]:
    a(f"| {x['name']} | {x['n_train']} | {x['predicted_class']} | {x['probability']:.4f} | {x['mean_x']:+.4f} | {x['mean_y']:+.4f} | {x['p']:.4f} | {x['q']:.4f} |")
a("\nThe fixed name table assigns each name one class, so its predictions across held-out people are not exactly equal across classes:\n\n" + header)
for s in ("val","test"):
    a(row(f"Name table, {s} (n={R['name_table_heldout'][s]['n']:,})",R["name_table_heldout"][s]))

a("\n## Interpretation\n")
a("Balanced decoding removes the tendency to predict only the central class, but lowers 2D R² by moving nearly central predictions into outer regions. Neither decoded classes nor raw positions show a useful name signal.\n")
a(f"Track B has the highest validation R² for the name-only model ({R['validation']['trackB']['name']['r2_raw']:+.5f}), which is still essentially zero. "
  f"Birth year alone reaches validation R² {R['validation']['trackB']['year']['r2_raw']:+.5f} on Track B and {R['validation']['trackB_uranus1']['year']['r2_raw']:+.5f} when Uranus is reduced to 1. "
  "This is consistent with the face experiments, where Track B's large Uranus weight appeared to partly encode birth year.\n")
a("## Reproduce\n")
a("The scripts use the local workspace data and /workspace/cp_work/venv. build_table.py rebuilds the local person table from source metadata. The decoder requires a C compiler. Only aggregated first-name results are committed.\n")
a("~~~bash\ncd /workspace/cp_work/names\n./run_all.sh\n# Optional: recompute the convex solutions\n# RUN_SOLVER=1 ./run_all.sh\n~~~\n")
(ev.OUT/"NAMES.md").write_text("\n".join(out),encoding="utf-8")
print("wrote",ev.OUT/"NAMES.md")
