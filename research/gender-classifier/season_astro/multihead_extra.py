"""Extra evaluation of the joint multi-head model on the frozen test set:
- season head re-expressed in the Northern convention (un-flip predictions and labels for southern births) -> season_north
- occupation: confusion summary, per-class recall
- gender accuracy
- BH q across the heads (test permutation p)
"""
import json, numpy as np, pandas as pd
from sklearn.metrics import f1_score
OUT = '/workspace/gender_fb/season_astro/'
P = pd.read_csv(OUT + 'snapshot_v4/clean_people.csv')
L = pd.read_csv(OUT + 'labels_new_v4_bodies.csv')
T = pd.read_csv(OUT + 'kout_v4/test_preds_multihead.csv')
M = json.load(open(OUT + 'kout_v4/metrics_multihead.json'))
d = T.merge(L[['slug', 'season_north', 'south', 'season_hemi']], on='slug', how='left').merge(P[['slug', 'label']], on='slug')
rng = np.random.default_rng(7)
def bacc(yt, yp, K):
    cm = np.bincount(K * yt + yp, minlength=K * K).reshape(K, K)
    pr = cm.sum(1) > 0
    return float(np.mean(np.diag(cm)[pr] / cm.sum(1)[pr]))
m = d.season_north.notna().values
south = d.south.values[m].astype(int)
pred_n = np.where(south == 1, (d.season_pred.values[m] + 2) % 4, d.season_pred.values[m]).astype(int)
yt = d.season_north.values[m].astype(int)
b = bacc(yt, pred_n, 4)
draws = np.zeros(2000)
for c in range(4):
    mm = yt == c
    draws += rng.binomial(int(mm.sum()), float((pred_n[mm] == c).mean()), 2000) / mm.sum()
draws /= 4
ge = sum(bacc(rng.permutation(yt), pred_n, 4) >= b - 1e-12 for _ in range(2000))
extra = dict(season_north=dict(n=int(m.sum()), balanced_accuracy=b, ci95=[float(np.percentile(draws, 2.5)), float(np.percentile(draws, 97.5))],
                               p_perm=(1 + ge) / 2001, macro_f1=float(f1_score(yt, pred_n, average='macro')),
                               note='season head (trained hemisphere-aware) mapped back to the Northern convention for southern births'))
occ = M['occ_classes']
K = len(occ)
yo = d.occupation_true.values; po = d.occupation_pred.values
mm = yo >= 0
cm = np.bincount(K * yo[mm] + po[mm], minlength=K * K).reshape(K, K)
extra['occupation'] = dict(classes=occ, confusion=cm.tolist(),
                           per_class_recall={c: float(cm[i, i] / max(1, cm[i].sum())) for i, c in enumerate(occ)},
                           per_class_n={c: int(cm[i].sum()) for i, c in enumerate(occ)},
                           pred_share={c: float((po[mm] == i).mean()) for i, c in enumerate(occ)})
# BH across heads on test
heads = list(M['test'].keys())
ps = np.array([M['test'][h]['p_perm'] for h in heads]); order = np.argsort(ps); n = len(ps)
q = np.empty(n); prev = 1.0
for rank in range(n - 1, -1, -1):
    i = order[rank]; prev = min(prev, ps[i] * n / (rank + 1)); q[i] = prev
extra['q_bh_across_heads'] = {h: float(q[j]) for j, h in enumerate(heads)}
json.dump(extra, open(OUT + 'multihead_extra_v4.json', 'w'), indent=1)
print(json.dumps(extra, indent=1))
