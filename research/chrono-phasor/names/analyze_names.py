#!/usr/bin/env python3
"""Can a first name predict the Chrono Phasor map position / 9-way numerology class?

Main analysis: the kept (noise- and male-filtered, >= 5 train people) names. Each kept name gets a
predicted class and a mean 2D point, fitted on train only with class-balanced weights, smoothing and a
balanced assignment over names (~1/9 of names per class). People are then scored on validation and test.

Also: person-level models (target encoding, char n-grams, multilingual text embedding), birth-year controls,
shuffled-label controls, and a direct name -> class association test with a permutation null.

Selection (smoothing alpha, feature set, ridge alpha) uses train cross-validation and validation only.
The test split is scored once, at the end.
"""
from __future__ import annotations
import argparse, collections, csv, json, math, sys, unicodedata
from pathlib import Path
import numpy as np
from scipy.optimize import linear_sum_assignment
from scipy.stats import chi2_contingency
from sklearn.feature_extraction.text import CountVectorizer
from sklearn.linear_model import LogisticRegression, Ridge
from sklearn.metrics import f1_score
from sklearn.model_selection import KFold

HERE = Path(__file__).resolve().parent
sys.path.insert(0, "/workspace/artasite/research/chrono-phasor/model")
SEED = 42


def cls_of_points(yp, r6):
    import chrono_phasor_ennead as cpe
    return np.array([cpe.classify_point(complex(x, y), r6) for x, y in yp], dtype=int)


def r2(yt, yp):
    yt = np.asarray(yt, float); yp = np.asarray(yp, float)
    den = np.sum((yt - yt.mean(0)) ** 2)
    return float(1 - np.sum((yt - yp) ** 2) / den) if den > 0 else float("nan")


def bal_acc(pred, y):
    ks = [k for k in range(1, 10) if np.any(y == k)]
    return float(np.mean([np.mean(pred[y == k] == k) for k in ks])) if ks else float("nan")


def macro_f1(pred, y):
    return float(f1_score(y, pred, average="macro", labels=list(range(1, 10))))


def counts(pred):
    c = np.bincount(pred, minlength=10)[1:]
    return {str(k): int(c[k - 1]) for k in range(1, 10)}


def quotas(n, k=9):
    q = [n // k] * k
    for i in range(n % k):
        q[i] += 1
    return q


def quota_assign(S):
    """Assign classes 1..9 to rows maximising sum of scores S (n, 9) with (near-)equal quotas."""
    n = len(S)
    q = quotas(n)
    cols = np.concatenate([np.full(q[k], k) for k in range(9)])
    ri, ci = linear_sum_assignment(-S[:, cols])
    out = np.empty(n, int)
    out[ri] = cols[ci] + 1
    return out


def boot_ci(fn, n, n_boot=2000, seed=0):
    rng = np.random.default_rng(seed)
    vals = []
    for _ in range(n_boot):
        v = fn(rng.integers(0, n, n))
        if np.isfinite(v):
            vals.append(v)
    return [float(np.percentile(vals, 2.5)), float(np.percentile(vals, 97.5))]


def bh(p):
    p = np.asarray(p, float); n = len(p)
    order = np.argsort(p)
    q = np.empty(n)
    prev = 1.0
    for rank, i in zip(range(n, 0, -1), order[::-1]):
        prev = min(prev, p[i] * n / rank)
        q[i] = prev
    return q


def class_weights(y):
    c = np.bincount(y, minlength=10).astype(float)
    w = np.zeros(len(y))
    for k in range(1, 10):
        if c[k] > 0:
            w[y == k] = len(y) / (9.0 * c[k])
    return w


# ---------------------------------------------------------------- name-level model
def name_stats(names_list, nm, y, Y, w, alpha, prior):
    """Class-balanced smoothed class probabilities, enrichment and mean 2D point per name."""
    P = np.zeros((len(names_list), 9)); E = np.zeros_like(P); M = np.zeros((len(names_list), 2))
    gmean = np.average(Y, axis=0, weights=w) if len(Y) else np.zeros(2)
    for j, n in enumerate(names_list):
        m = nm == n
        wk = np.array([w[m & (y == k)].sum() for k in range(1, 10)])
        P[j] = (wk + alpha * prior) / (wk.sum() + alpha)
        E[j] = P[j] / prior
        ww = w[m].sum()
        M[j] = (np.sum(Y[m] * w[m][:, None], axis=0) + alpha * gmean) / (ww + alpha)
    return P, E, M


def fit_name_model(names_list, nm, y, Y, alpha):
    w = class_weights(y)
    prior = np.full(9, 1 / 9)
    P, E, M = name_stats(names_list, nm, y, Y, w, alpha, prior)
    assigned = quota_assign(np.log(P))
    return dict(P=P, E=E, M=M, assigned=assigned)


def apply_names(model, names_list, nm):
    idx = {n: j for j, n in enumerate(names_list)}
    j = np.array([idx[n] for n in nm])
    return model["assigned"][j], model["M"][j], model["P"][j]


def score_people(pred_cls, pred_xy, y, Y):
    return dict(n=int(len(y)), balanced_accuracy=bal_acc(pred_cls, y), macro_f1=macro_f1(pred_cls, y),
                accuracy=float(np.mean(pred_cls == y)), r2=r2(Y, pred_xy),
                pred_class_counts=counts(pred_cls), true_class_counts=counts(y))


def perm_null(pred_cls, pred_xy, y, Y, n_perm=2000, seed=0):
    rng = np.random.default_rng(seed)
    obs_ba = bal_acc(pred_cls, y); obs_r2 = r2(Y, pred_xy)
    bas, r2s = [], []
    for _ in range(n_perm):
        p = rng.permutation(len(y))
        bas.append(bal_acc(pred_cls, y[p])); r2s.append(r2(Y[p], pred_xy))
    bas = np.array(bas); r2s = np.array(r2s)
    return dict(n_perm=n_perm,
                balanced_accuracy_obs=obs_ba, balanced_accuracy_null_mean=float(np.nanmean(bas)),
                balanced_accuracy_null_p95=float(np.nanpercentile(bas, 95)),
                p_balanced_accuracy=float((1 + np.sum(bas >= obs_ba)) / (1 + n_perm)),
                r2_obs=obs_r2, r2_null_mean=float(np.mean(r2s)),
                p_r2=float((1 + np.sum(r2s >= obs_r2)) / (1 + n_perm)))


def per_name_pvalues(names_list, nm, y, n_perm=5000, seed=1):
    """Train-only test per name: chi-square of the name's class counts vs all other train people,
    p-value from permuting class labels across the train set."""
    K = 9
    idx = {n: j for j, n in enumerate(names_list)}
    def table(lbl):
        T = np.zeros((len(names_list), K))
        for n, l in zip(nm, lbl):
            j = idx.get(n)
            if j is not None:
                T[j, l - 1] += 1
        return T
    def stat(T):
        tot = np.bincount(y, minlength=10)[1:].astype(float)  # placeholder replaced below
        return tot
    total_all = None
    def chi(T, all_counts):
        out = np.zeros(len(T))
        for j in range(len(T)):
            a = T[j]; b = all_counts - a
            N = a.sum() + b.sum()
            if a.sum() == 0:
                continue
            col = a + b
            ea = a.sum() * col / N; eb = b.sum() * col / N
            s = 0.0
            for o, e in ((a, ea), (b, eb)):
                ok = e > 0
                s += np.sum((o[ok] - e[ok]) ** 2 / e[ok])
            out[j] = s
        return out
    T0 = table(y)
    all0 = np.bincount(y, minlength=10)[1:].astype(float)
    obs = chi(T0, all0)
    rng = np.random.default_rng(seed)
    ge = np.zeros(len(names_list))
    for _ in range(n_perm):
        yp = rng.permutation(y)
        Tp = table(yp)
        ge += chi(Tp, np.bincount(yp, minlength=10)[1:].astype(float)) >= obs - 1e-12
    p = (1 + ge) / (1 + n_perm)
    return obs, p


def association_test(nm, y, min_n=30, n_perm=2000, seed=2):
    c = collections.Counter(nm)
    keep = np.array([c[n] >= min_n for n in nm])
    names = sorted(set(nm[keep]))
    if len(names) < 2:
        return dict(min_n=min_n, n_names=len(names), n_people=int(keep.sum()), note="fewer than 2 names meet the minimum")
    idx = {n: j for j, n in enumerate(names)}
    rows = np.array([idx[n] for n in nm[keep]])
    yy = y[keep]
    def stats(lbl):
        T = np.zeros((len(names), 9))
        np.add.at(T, (rows, lbl - 1), 1)
        chi = chi2_contingency(T, correction=False)[0]
        # mutual information (nats)
        Pj = T / T.sum()
        pr = Pj.sum(1, keepdims=True); pc = Pj.sum(0, keepdims=True)
        nz = Pj > 0
        mi = float(np.sum(Pj[nz] * np.log(Pj[nz] / (pr @ pc)[nz])))
        return chi, mi
    chi0, mi0 = stats(yy)
    rng = np.random.default_rng(seed)
    ge_c = ge_m = 0
    null_mi = []
    for _ in range(n_perm):
        yp = rng.permutation(yy)
        ch, mi = stats(yp)
        ge_c += ch >= chi0 - 1e-9
        ge_m += mi >= mi0 - 1e-12
        null_mi.append(mi)
    return dict(min_n=min_n, n_names=len(names), n_people=int(keep.sum()), chi2=float(chi0),
                dof=int((len(names) - 1) * 8), p_chi2_perm=float((1 + ge_c) / (1 + n_perm)),
                mutual_information_nats=mi0, mi_null_mean=float(np.mean(null_mi)),
                p_mi_perm=float((1 + ge_m) / (1 + n_perm)), n_perm=n_perm)


# ---------------------------------------------------------------- person-level feature models
def fold_ascii(s):
    s = unicodedata.normalize("NFKD", s)
    return "".join(ch for ch in s if not unicodedata.combining(ch)).lower()


def target_encode(nm_fit, y_fit, Y_fit, nm_apply, alpha):
    w = class_weights(y_fit)
    names = sorted(set(nm_fit))
    P, E, M = name_stats(names, nm_fit, y_fit, Y_fit, w, alpha, np.full(9, 1 / 9))
    idx = {n: j for j, n in enumerate(names)}
    out = np.zeros((len(nm_apply), 11))
    for i, n in enumerate(nm_apply):
        j = idx.get(n)
        if j is None:
            out[i, :9] = 1 / 9
            out[i, 9:] = np.average(Y_fit, axis=0, weights=w)
        else:
            out[i, :9] = P[j]
            out[i, 9:] = M[j]
    return out


def oof_target_encode(nm, y, Y, alpha, folds=5):
    out = np.zeros((len(nm), 11))
    for a, b in KFold(folds, shuffle=True, random_state=SEED).split(nm):
        out[b] = target_encode(nm[a], y[a], Y[a], nm[b], alpha)
    return out


def build_features(kind, nm_tr, y_tr, Y_tr, nm_ap, alpha, vec=None, emb=None, fit_vec=False):
    parts_tr, parts_ap = [], []
    if "te" in kind:
        parts_tr.append(oof_target_encode(nm_tr, y_tr, Y_tr, alpha))
        parts_ap.append(target_encode(nm_tr, y_tr, Y_tr, nm_ap, alpha))
    if "ng" in kind:
        if fit_vec:
            vec = CountVectorizer(analyzer="char_wb", ngram_range=(2, 4), min_df=2)
            A = vec.fit_transform([fold_ascii(n) for n in nm_tr]).toarray().astype(float)
        else:
            A = vec.transform([fold_ascii(n) for n in nm_tr]).toarray().astype(float)
        B = vec.transform([fold_ascii(n) for n in nm_ap]).toarray().astype(float)
        parts_tr.append(A / np.maximum(A.sum(1, keepdims=True), 1)); parts_ap.append(B / np.maximum(B.sum(1, keepdims=True), 1))
    if "emb" in kind:
        parts_tr.append(np.array([emb[n] for n in nm_tr])); parts_ap.append(np.array([emb.get(n, np.zeros(384)) for n in nm_ap]))
    return np.hstack(parts_tr), np.hstack(parts_ap), vec


def year_features(yr, ref):
    yr = np.asarray(yr, float)
    z = (yr - ref[0]) / ref[1]
    return np.column_stack([z, z ** 2, z ** 3])


def fit_ridge(X, Y, w, alpha):
    m = Ridge(alpha=alpha)
    m.fit(X, Y, sample_weight=w)
    return m


def fit_logit(X, y, w, C):
    m = LogisticRegression(C=C, max_iter=2000)
    m.fit(X, y, sample_weight=w)
    return m


def logit_scores(m, X):
    lp = np.log(np.maximum(m.predict_proba(X), 1e-12))
    full = np.full((len(X), 9), -50.0)
    for j, k in enumerate(m.classes_):
        full[:, k - 1] = lp[:, j]
    return full


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--tag", default="preliminary")
    a = ap.parse_args()
    P = np.load(HERE / "person_table.npz")
    pk = np.load(HERE / "person_keep.npy")
    filt = json.loads((HERE / "filter_result.json").read_text())
    kept = filt["kept_names"]
    split = P["split"].astype(str); nm_all = P["name"].astype(str); ft_all = P["first_token"].astype(str)
    Y_all = P["Y"]; y_all = P["label"].astype(int); yr_all = P["year"].astype(float); r6 = float(P["r6"][0])
    E = np.load(HERE / "name_text_emb.npz")
    emb = {n: e for n, e in zip(E["names"].astype(str), E["emb"].astype(float))}

    res = dict(tag=a.tag, keep_list=filt["keep_list"], persons_after_keep_list=int(pk.sum()),
               unique_names_all=len(set(nm_all)), unique_names_train=filt["unique_names_train"],
               n_kept_names=len(kept), kept_names=kept, filter_reason_counts=filt["reason_counts"])

    inkept = np.isin(nm_all, kept) & pk
    tr = (split == "train") & pk
    # ---------------- name-level model on kept names, smoothing alpha by train CV log-loss
    nm_tr, y_tr, Y_tr = nm_all[tr & inkept], y_all[tr & inkept], Y_all[tr & inkept]
    alphas = [1, 2, 5, 10, 20, 50, 100]
    cv = {}
    for al in alphas:
        ll = []
        for f_tr, f_va in KFold(5, shuffle=True, random_state=SEED).split(nm_tr):
            mdl = fit_name_model(kept, nm_tr[f_tr], y_tr[f_tr], Y_tr[f_tr], al)
            _, _, Pj = apply_names(mdl, kept, nm_tr[f_va])
            ll.append(-np.mean(np.log(Pj[np.arange(len(f_va)), y_tr[f_va] - 1])))
        cv[al] = float(np.mean(ll))
    alpha = min(cv, key=cv.get)
    res["name_level"] = dict(alpha_cv_logloss={str(k): v for k, v in cv.items()}, alpha_selected=alpha)
    model = fit_name_model(kept, nm_tr, y_tr, Y_tr, alpha)
    obs_chi, pvals = per_name_pvalues(kept, nm_tr, y_tr)
    qvals = bh(pvals)
    n_train_name = collections.Counter(nm_tr)

    # validation selection is not needed for the name-level model beyond alpha (chosen by train CV).
    evals = {}
    for s in ("val", "test"):
        m = (split == s) & inkept
        pc, xy, Pj = apply_names(model, kept, nm_all[m])
        sc = score_people(pc, xy, y_all[m], Y_all[m])
        if m.sum() > 0:
            sc["balanced_accuracy_ci95"] = boot_ci(lambda ii: bal_acc(pc[ii], y_all[m][ii]), int(m.sum()))
            sc["r2_ci95"] = boot_ci(lambda ii: r2(Y_all[m][ii], xy[ii]), int(m.sum()))
            sc["permutation_null"] = perm_null(pc, xy, y_all[m], Y_all[m])
            sc["geometric_class_of_predicted_point"] = counts(cls_of_points(xy, r6))
        evals[s] = sc
    # pooled val+test (more people; still held out from fitting)
    m = np.isin(split, ["val", "test"]) & inkept
    pc, xy, Pj = apply_names(model, kept, nm_all[m])
    sc = score_people(pc, xy, y_all[m], Y_all[m])
    if m.sum() > 0:
        sc["balanced_accuracy_ci95"] = boot_ci(lambda ii: bal_acc(pc[ii], y_all[m][ii]), int(m.sum()))
        sc["permutation_null"] = perm_null(pc, xy, y_all[m], Y_all[m])
    evals["val_plus_test"] = sc
    # train (in-sample) for reference
    pc, xy, Pj = apply_names(model, kept, nm_tr)
    evals["train_in_sample"] = score_people(pc, xy, y_tr, Y_tr)
    res["name_level"]["evaluation"] = evals
    res["name_level"]["name_class_counts"] = counts(model["assigned"])

    # CSV of kept names
    with (HERE / "top500_name_classes.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["name", "n_train", "predicted_class", "class_probabilities", "class_enrichment",
                    "prob_predicted_class", "enrichment_predicted_class", "mean_x", "mean_y", "p_value_train", "q_value_bh", "flag"])
        flags = {}
        with (HERE / "removed_names.csv").open(encoding="utf-8") as g:
            for r in csv.DictReader(g):
                flags[r["name"]] = r["flag"]
        order = np.argsort(-model["P"][np.arange(len(kept)), model["assigned"] - 1])
        for j in order:
            k = model["assigned"][j]
            w.writerow([kept[j], n_train_name[kept[j]], int(k),
                        " ".join(f"{v:.4f}" for v in model["P"][j]), " ".join(f"{v:.3f}" for v in model["E"][j]),
                        f"{model['P'][j, k - 1]:.4f}", f"{model['E'][j, k - 1]:.3f}",
                        f"{model['M'][j, 0]:.5f}", f"{model['M'][j, 1]:.5f}", f"{pvals[j]:.4f}", f"{qvals[j]:.4f}", flags.get(kept[j], "")])
    res["name_level"]["per_name"] = [dict(name=kept[j], n_train=int(n_train_name[kept[j]]), predicted_class=int(model["assigned"][j]),
                                          prob=model["P"][j].round(4).tolist(), enrichment=model["E"][j].round(3).tolist(),
                                          mean_xy=model["M"][j].round(5).tolist(), p=float(pvals[j]), q=float(qvals[j]),
                                          chi2=float(obs_chi[j])) for j in range(len(kept))]

    # ---------------- association tests (train only)
    assoc = {}
    assoc["kept_names_all_kept"] = association_test(nm_tr, y_tr, min_n=1)
    assoc["kept_names_min30"] = association_test(nm_tr, y_tr, min_n=30)
    tr_all_nm, tr_all_y = nm_all[tr], y_all[tr]
    assoc["all_names_min30_unfiltered"] = association_test(tr_all_nm, tr_all_y, min_n=30)
    res["association"] = assoc

    # ---------------- person-level models on kept-name people
    ref = (yr_all[tr].mean(), yr_all[tr].std())
    pm = {}
    va = (split == "val") & inkept
    alphas_r = [1, 10, 100, 1000]
    kinds = ["te", "ng", "emb", "te+ng", "te+emb", "ng+emb", "te+ng+emb"]
    sel = {}
    for kind in kinds:
        best = None
        for al in alphas_r:
            # train CV R2
            preds = np.zeros((len(nm_tr), 2))
            for f_tr, f_va in KFold(5, shuffle=True, random_state=SEED).split(nm_tr):
                Xa, Xb, _ = build_features(kind, nm_tr[f_tr], y_tr[f_tr], Y_tr[f_tr], nm_tr[f_va], alpha, fit_vec=True, emb=emb)
                mdl = fit_ridge(Xa, Y_tr[f_tr], class_weights(y_tr[f_tr]), al)
                preds[f_va] = mdl.predict(Xb)
            cv_r2 = r2(Y_tr, preds)
            if best is None or cv_r2 > best[0]:
                best = (cv_r2, al)
        Xa, Xv, vec = build_features(kind, nm_tr, y_tr, Y_tr, nm_all[va], alpha, fit_vec=True, emb=emb)
        mdl = fit_ridge(Xa, Y_tr, class_weights(y_tr), best[1])
        pv = mdl.predict(Xv)
        lg = fit_logit(Xa, y_tr, class_weights(y_tr), 1.0 / max(best[1] / 100, 1e-3))
        sv = logit_scores(lg, Xv)
        dec = quota_assign(sv) if va.sum() >= 9 else sv.argmax(1) + 1
        sel[kind] = dict(cv_r2=best[0], ridge_alpha=best[1], val_r2=r2(Y_all[va], pv) if va.sum() else None,
                         val_balanced_accuracy_decoded=bal_acc(dec, y_all[va]) if va.sum() else None,
                         val_balanced_accuracy_argmax=bal_acc(sv.argmax(1) + 1, y_all[va]) if va.sum() else None)
    # choose by validation R2 (fallback CV)
    key = "val_r2" if va.sum() else "cv_r2"
    best_kind = max(sel, key=lambda k: sel[k][key] if sel[k][key] is not None else -1e9)
    pm["selection"] = sel
    pm["selected_kind"] = best_kind

    def fit_predict_person(kind, nm_fit, y_fit, Y_fit, nm_list_eval, alpha_r):
        Xa, Xb, _ = build_features(kind, nm_fit, y_fit, Y_fit, nm_list_eval, alpha, fit_vec=True, emb=emb)
        rg = fit_ridge(Xa, Y_fit, class_weights(y_fit), alpha_r)
        lg = fit_logit(Xa, y_fit, class_weights(y_fit), 1.0)
        return rg.predict(Xb), logit_scores(lg, Xb)

    # final: refit on train, evaluate val; then refit on train+val, evaluate test
    te_split = (split == "test") & inkept
    kind = best_kind; al_r = sel[kind]["ridge_alpha"]
    pv, sv = fit_predict_person(kind, nm_tr, y_tr, Y_tr, nm_all[va], al_r)
    dec = quota_assign(sv) if va.sum() >= 9 else sv.argmax(1) + 1
    pm["val"] = dict(r2=r2(Y_all[va], pv), balanced_accuracy_decoded=bal_acc(dec, y_all[va]),
                     macro_f1_decoded=macro_f1(dec, y_all[va]), pred_class_counts_decoded=counts(dec),
                     geometric_class_counts_raw=counts(cls_of_points(pv, r6)))
    fit_tv = tr | ((split == "val") & pk)
    nm_tv, y_tv, Y_tv = nm_all[fit_tv & inkept], y_all[fit_tv & inkept], Y_all[fit_tv & inkept]
    pt, st = fit_predict_person(kind, nm_tv, y_tv, Y_tv, nm_all[te_split], al_r)
    dec_t = quota_assign(st) if te_split.sum() >= 9 else st.argmax(1) + 1
    pm["test"] = dict(n=int(te_split.sum()), r2=r2(Y_all[te_split], pt) if te_split.sum() else None,
                      balanced_accuracy_decoded=bal_acc(dec_t, y_all[te_split]) if te_split.sum() else None,
                      macro_f1_decoded=macro_f1(dec_t, y_all[te_split]) if te_split.sum() else None,
                      pred_class_counts_decoded=counts(dec_t), geometric_class_counts_raw=counts(cls_of_points(pt, r6)),
                      balanced_decoding="quota" if te_split.sum() >= 9 else "argmax (fewer than 9 people)")
    if te_split.sum():
        pm["test"]["balanced_accuracy_ci95"] = boot_ci(lambda ii: bal_acc(dec_t[ii], y_all[te_split][ii]), int(te_split.sum()))
        pm["test"]["permutation_null"] = perm_null(dec_t, pt, y_all[te_split], Y_all[te_split])

    # controls: birth year alone, name + birth year, shuffled labels (train fit, val selection already fixed)
    def control(extra_year, shuffle=False, seed=0):
        rng = np.random.default_rng(seed)
        yf = y_tv.copy(); Yf = Y_tv.copy()
        if shuffle:
            p = rng.permutation(len(yf)); yf = yf[p]; Yf = Yf[p]
        if extra_year == "year":
            Xa = year_features(yr_all[fit_tv & inkept], ref); Xb = year_features(yr_all[te_split], ref)
        else:
            Xa, Xb, _ = build_features(kind, nm_tv, yf, Yf, nm_all[te_split], alpha, fit_vec=True, emb=emb)
            if extra_year == "name+year":
                Xa = np.hstack([Xa, year_features(yr_all[fit_tv & inkept], ref)])
                Xb = np.hstack([Xb, year_features(yr_all[te_split], ref)])
        rg = fit_ridge(Xa, Yf, class_weights(yf), al_r if extra_year != "year" else 1.0)
        lg = fit_logit(Xa, yf, class_weights(yf), 1.0)
        pr = rg.predict(Xb); s = logit_scores(lg, Xb)
        d = quota_assign(s) if te_split.sum() >= 9 else s.argmax(1) + 1
        return dict(r2=r2(Y_all[te_split], pr), balanced_accuracy_decoded=bal_acc(d, y_all[te_split]),
                    macro_f1_decoded=macro_f1(d, y_all[te_split]), pred_class_counts_decoded=counts(d))
    if te_split.sum():
        pm["test_controls"] = dict(birth_year_alone=control("year"), name_plus_birth_year=control("name+year"),
                                   shuffled_labels=[control("name", shuffle=True, seed=s) for s in range(20)])
        sh = pm["test_controls"]["shuffled_labels"]
        pm["test_controls"]["shuffled_labels_summary"] = dict(
            r2_mean=float(np.mean([x["r2"] for x in sh])),
            balanced_accuracy_mean=float(np.mean([x["balanced_accuracy_decoded"] for x in sh])))
        del pm["test_controls"]["shuffled_labels"]
    res["person_level"] = pm

    # first-token alternative: how different is it from matched_ascii_names
    ft_fold = np.array([fold_ascii(x) for x in ft_all])
    res["first_token_alternative"] = dict(unique_first_token_folded=len(set(ft_fold)),
                                          fraction_equal_to_matched=float(np.mean(ft_fold == np.char.lower(nm_all))),
                                          note="the folded full_name first token equals matched_ascii_names for almost everyone, so it is not a separate signal")
    (HERE / f"results_{a.tag}.json").write_text(json.dumps(res, indent=2, default=float))
    print(json.dumps({k: res[k] for k in ("keep_list", "n_kept_names", "kept_names")}, indent=1))
    print(json.dumps(res["name_level"]["evaluation"], indent=1, default=float))
    print("name class counts", res["name_level"]["name_class_counts"], "alpha", alpha)
    print(json.dumps(assoc, indent=1))
    print(json.dumps(pm, indent=1, default=float)[:4000])


if __name__ == "__main__":
    main()
