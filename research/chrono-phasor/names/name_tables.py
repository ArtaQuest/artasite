#!/usr/bin/env python3
"""Top-500 name table and train-only name/class association tests."""
from __future__ import annotations
import collections, csv, json, sys, time
from pathlib import Path
import numpy as np
from scipy.stats import chi2_contingency

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import eval_names_convex as ev
import name_convex_data as nd
import balanced_decode as dec

OUT = ev.OUT
NP = 5000


def bh(p):
    p = np.asarray(p, float)
    n = len(p)
    order = np.argsort(p)
    q = np.empty(n)
    ranked = p[order] * n / np.arange(1, n + 1)
    q[order] = np.minimum(1.0, np.minimum.accumulate(ranked[::-1])[::-1])
    return q


def contingency(rows, y, n):
    ok = rows >= 0
    return np.bincount(rows[ok] * 9 + y[ok] - 1, minlength=n * 9).reshape(n, 9).astype(float)


def per_name_chi2(T, allc):
    N = allc.sum()
    na = T.sum(1, keepdims=True)
    E = na * allc[None, :] / N
    factor = N * N / (np.maximum(allc, 1e-300)[None, :] * na * (N-na))
    return ((T-E)**2 * factor).sum(1)


def global_stats(T):
    rs = T.sum(1, keepdims=True)
    cs = T.sum(0, keepdims=True)
    N = T.sum()
    E = rs @ cs / N
    chi = float(np.sum((T-E)**2 / np.maximum(E, 1e-300)))
    nz = T > 0
    mi = float(np.sum(T[nz] / N * np.log(T[nz] / E[nz])))
    return chi, mi


def main():
    t0 = time.time()
    pp = nd.load_people()
    tr = pp["split"] == "train"
    names, y = pp["name"][tr], pp["label"][tr]
    cnt = collections.Counter(names)
    Z = np.load(OUT / "name_table_inputs_local.npz")
    top = Z["top"].astype(str).tolist()
    assigned, P = Z["assigned"], Z["probabilities"]
    fin = json.loads((OUT / "results_names_convex.json").read_text())
    rng = np.random.default_rng(7)

    sets = [
        ("top500 names", top),
        ("all names with >= 5 train people", sorted(n for n, c in cnt.items() if c >= 5)),
        ("all names with >= 30 train people", sorted(n for n, c in cnt.items() if c >= 30)),
    ]
    associations = []
    pval = None
    for si, (label, ns) in enumerate(sets):
        ix = {n: j for j, n in enumerate(ns)}
        rr_all = np.array([ix.get(n, -1) for n in names], dtype=int)
        mask = rr_all >= 0
        if si == 0:
            rr, yy = rr_all, y
        else:
            rr, yy = rr_all[mask], y[mask]
        T0 = contingency(rr, yy, len(ns))
        chi0, mi0 = global_stats(T0)
        direct_chi, asym, dof, _ = chi2_contingency(T0, correction=False)
        assert abs(direct_chi-chi0) < 1e-7
        allc = np.bincount(y, minlength=10)[1:].astype(float)
        obs = per_name_chi2(T0, allc) if si == 0 else None
        ge_name = np.zeros(len(top), int)
        gc = gm = 0
        null_chi, null_mi = [], []
        for _ in range(NP):
            yp = rng.permutation(yy)
            T = contingency(rr, yp, len(ns))
            ch, mi = global_stats(T)
            gc += ch >= chi0 - 1e-9
            gm += mi >= mi0 - 1e-12
            null_chi.append(ch); null_mi.append(mi)
            if si == 0:
                ge_name += per_name_chi2(T, allc) >= obs - 1e-12
        if si == 0:
            pval = (1 + ge_name) / (1 + NP)
            qv = bh(pval)
            chi_names = obs
        associations.append(dict(
            set=label, n_names=len(ns), n_people=int(mask.sum()), chi2=chi0, dof=int(dof),
            cramers_v=float(np.sqrt(chi0 / (mask.sum()*8))),
            p_chi2_asym=float(asym),
            p_chi2_perm=float((1+gc)/(1+NP)), chi2_null_mean=float(np.mean(null_chi)),
            mutual_information_nats=mi0, mi_null_mean=float(np.mean(null_mi)),
            p_mi_perm=float((1+gm)/(1+NP)), n_perm=NP))
        print(label, associations[-1], f"{time.time()-t0:.1f}s", flush=True)

    for a in associations:
        a["p_chi2_bonferroni"] = min(1.0, a["p_chi2_perm"] * 2*len(associations))
        a["p_mi_bonferroni"] = min(1.0, a["p_mi_perm"] * 2*len(associations))

    most = P.argmax(1) + 1
    xy = Z["empirical"]
    with (OUT / "top500_name_classes.csv").open("w", newline="", encoding="utf-8") as f:
        wr = csv.writer(f, lineterminator='\n')
        wr.writerow(["name", "n_train", "predicted_class", "class_probabilities", "mean_x", "mean_y", "p", "q",
                     "rank", "most_probable_class"] + [f"prob_class_{k}" for k in range(1, 10)]
                    + ["predicted_x", "predicted_y"])
        for j, n in enumerate(top):
            wr.writerow([n, cnt[n], int(assigned[j]), " ".join(f"{v:.5f}" for v in P[j]),
                         f"{xy[j,0]:.6f}", f"{xy[j,1]:.6f}", f"{pval[j]:.6f}", f"{qv[j]:.6f}",
                         j+1, int(most[j])] + [f"{v:.6f}" for v in P[j]]
                        + [f"{v:.6f}" for v in Z["predicted_xy"][j]])

    conf = sorted(range(len(top)), key=lambda j: (-P[j, assigned[j]-1], -cnt[top[j]]))[:10]
    strong = sorted(range(len(top)), key=lambda j: (pval[j], -chi_names[j]))[:10]

    def item(j):
        return dict(name=top[j], n_train=int(cnt[top[j]]), predicted_class=int(assigned[j]),
                    most_probable_class=int(most[j]), probability=float(P[j, assigned[j]-1]),
                    max_probability=float(P[j].max()), mean_x=float(xy[j, 0]), mean_y=float(xy[j, 1]),
                    p=float(pval[j]), q=float(qv[j]))

    out = dict(
        selected_variant=fin["selection"]["selected"],
        smoothing_alpha=10.0,
        confidence_definition="Smoothed class-balanced training probability of the class assigned to the name by balanced decoding.",
        name_class_counts=dec.counts(assigned),
        assigned_matches_most_probable=int(np.sum(assigned == most)),
        per_name_min_p=float(pval.min()), per_name_min_q=float(qv.min()),
        n_per_name_p_lt_0_05=int((pval < .05).sum()),
        n_per_name_q_lt_0_05=int((qv < .05).sum()),
        per_name_permutations=NP,
        top10_confident=[item(j) for j in conf],
        top10_strongest_association=[item(j) for j in strong],
        association=associations)
    ev.dump(out, OUT / "name_tables_results.json")
    print("done", time.time()-t0, flush=True)


if __name__ == "__main__":
    main()
