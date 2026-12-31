#!/usr/bin/env python3
"""Select phasor and name models on validation, freeze the choice, then score test once."""
from __future__ import annotations
import argparse, collections, csv, gc, json, os, resource, sys, time
from datetime import datetime
from pathlib import Path
import numpy as np

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import eval_names_convex as ev
import name_convex_data as nd
import balanced_decode as dec

OUT = ev.OUT
T0 = time.time()


def log(*a):
    rss = resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024
    print(f"[{time.time()-T0:7.1f}s peak {rss:.0f} MB]", *a, flush=True)


def dataset():
    pp = nd.load_people()
    assert len(pp["pid"]) == 25175 and len(set(pp["pid"])) == 25175
    assert {s: int(np.sum(pp["split"] == s)) for s in ("train", "val", "test")} == {
        "train": 21528, "val": 1838, "test": 1809}
    day = np.array([int(d[8:10]) for d in pp["dob"]])
    assert np.array_equal(pp["label"], 1 + (day - 1) % 9)
    cnt = collections.Counter(pp["name"][pp["split"] == "train"])
    ranked = sorted(cnt.items(), key=lambda kv: (-kv[1], kv[0]))
    top = [n for n, c in ranked[:500] if c >= 5]
    assert len(top) == 500
    return pp, top, cnt


def heldout_permutation(d, raw, y, Y, n_perm=2000, seed=321):
    rng = np.random.default_rng(seed)
    obs_ba, obs_r2 = dec.bal_acc(d, y), dec.r2(Y, raw)
    ba, rr = [], []
    for _ in range(n_perm):
        ix = rng.permutation(len(y))
        ba.append(dec.bal_acc(d, y[ix]))
        rr.append(dec.r2(Y[ix], raw))
    ba, rr = np.array(ba), np.array(rr)
    return dict(
        method="Permute held-out (class, 2D target) pairs with predictions fixed.",
        n_perm=n_perm,
        balanced_accuracy_mean=float(ba.mean()), r2_raw_mean=float(rr.mean()),
        p_balanced_accuracy=float((1 + np.sum(ba >= obs_ba - 1e-12)) / (1 + n_perm)),
        p_r2=float((1 + np.sum(rr >= obs_r2 - 1e-12)) / (1 + n_perm)))


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--train-permutations", type=int, default=20)
    ap.add_argument("--validation-only", action="store_true")
    args = ap.parse_args()

    pp, top, cnt = dataset()
    masks = {s: pp["split"] == s for s in ("train", "val", "test")}
    L = {s: pp["label"][m] for s, m in masks.items()}
    tm = json.loads((OUT / "name_targets_meta.json").read_text())
    meta = tm["variants"]
    keys = list(meta)
    with np.load(OUT / "name_targets_local.npz") as z:
        Y = {k: z[k] for k in keys}

    F = ev.Features(pp, top)
    te = F.encode(L["train"])
    log("features", F.char.shape, "reduced character dimensions", F.Q.shape[1])

    Ytr = np.hstack([Y[k][masks["train"]] for k in keys])
    spaces, chosen, pred = {}, {}, {}
    validation = {k: {} for k in keys}
    hyper_grid = {k: {} for k in keys}
    verification = {}

    for family in ev.FAMILIES:
        splits = ("val", "names") if family == "name" else ("val",)
        space = ev.RidgeSpace(F, family, te, L["train"], splits=splits)
        spaces[family] = space
        fits = space.fit_many(np.hstack([Ytr, ev.onehot(L["train"])]), sorted(set(ev.ALPHAS + ev.CS)))
        log("fit", family)

        # Classifier targets are the fixed numerology labels and do not depend on the phasor.
        clf_scores = {}
        for c in ev.CS:
            d = dec.quota_assign(fits[c]["val"][:, Ytr.shape[1]:])
            clf_scores[c] = (dec.bal_acc(d, L["val"]), dec.macro_f1(d, L["val"]))
        cbest = max(ev.CS, key=lambda c: clf_scores[c])
        scores = fits[cbest]["val"][:, Ytr.shape[1]:].copy()
        pred[family] = {"scores": {"val": scores}, "raw": {"val": {}}}
        if family == "name":
            pred[family]["scores"]["names"] = fits[cbest]["names"][:, Ytr.shape[1]:].copy()
            pred[family]["raw"]["names"] = {}
        chosen[family] = {}

        for j, k in enumerate(keys):
            sl = slice(2*j, 2*j+2)
            yv = Y[k][masks["val"]]
            vals = {a: dec.r2(yv, fits[a]["val"][:, sl]) for a in ev.ALPHAS}
            abest = max(ev.ALPHAS, key=lambda a: vals[a])
            chosen[family][k] = dict(ridge_alpha=abest, classifier_alpha=cbest)
            raw = fits[abest]["val"][:, sl].copy()
            pred[family]["raw"]["val"][k] = raw
            validation[k][family] = ev.metrics(raw, scores, yv, L["val"], meta[k]["r6"])[0]
            hyper_grid[k][family] = {str(a): float(v) for a, v in vals.items()}

        # Check the reduced calculation against a direct sparse ridge fit.
        from sklearn.linear_model import Ridge
        check = "trackB"
        a = chosen[family][check]["ridge_alpha"]
        model = Ridge(alpha=a, solver="lsqr", tol=1e-10, max_iter=10000)
        model.fit(F.original(family, "train", te), Y[check][masks["train"]], sample_weight=space.w)
        direct = model.predict(F.original(family, "val", te))
        error = float(np.max(np.abs(direct-pred[family]["raw"]["val"][check])))
        verification[family] = error
        if error > 1e-4:
            raise RuntimeError(f"Reduced ridge differs from direct ridge: {family}, {error}")
        del model, fits
        gc.collect()
        log("validated", family, "classifier", cbest, clf_scores[cbest], "direct difference", error)

    def score(k):
        m = validation[k]["name"]
        return m["r2_raw"], m["balanced_accuracy"]

    convex = [k for k in keys if meta[k]["kind"] == "convex"]
    best_by_p = {}
    for p in sorted(set(meta[k]["p"] for k in convex)):
        best_by_p[f"{p:g}"] = max([k for k in convex if meta[k]["p"] == p], key=score)
    selected = max(best_by_p.values(), key=score)
    overall = max(keys, key=score)
    frozen = dict(
        frozen_at=datetime.now().astimezone().isoformat(),
        criterion="Highest validation raw 2D R² of the name-only model; ties broken by validation balanced accuracy.",
        selected=selected, learned_p=meta[selected]["p"], selected_lambda=meta[selected]["lam_rel"],
        best_by_p=best_by_p, best_overall_including_baselines=overall,
        hyperparameters={f: chosen[f][selected] for f in ev.FAMILIES},
        n_convex_evaluated=len(convex))
    ev.dump(frozen, OUT / "frozen_name_selection.json")
    ev.dump(dict(selection=frozen, validation=validation), OUT / "name_validation_results.json")
    log("FROZEN", frozen)
    for k in ["trackB", "trackB_uranus1"] + list(best_by_p.values()):
        m = validation[k]["name"]
        log(k, "R2 %.5f decoded %.5f BA %.4f F1 %.4f" % (
            m["r2_raw"], m["r2_decoded"], m["balanced_accuracy"], m["macro_f1"]))
    if args.validation_only:
        return

    # -------------------- single test pass --------------------
    test, test_pred, val_details = {}, {}, {}
    name_outputs = {}
    for family in ev.FAMILIES:
        space = spaces[family]
        space.add_split("test")
        hp = chosen[family][selected]
        reg = space.fit_many(Y[selected][masks["train"]], [hp["ridge_alpha"]])[hp["ridge_alpha"]]
        clf = space.fit_many(ev.onehot(L["train"]), [hp["classifier_alpha"]])[hp["classifier_alpha"]]
        raw, scores = reg["test"], clf["test"]
        m, d, pos = ev.metrics(raw, scores, Y[selected][masks["test"]], L["test"], meta[selected]["r6"])
        test[family] = m
        test_pred[family] = (raw, scores, d, pos)
        vm = ev.metrics(pred[family]["raw"]["val"][selected], pred[family]["scores"]["val"],
                        Y[selected][masks["val"]], L["val"], meta[selected]["r6"], detail=False)
        val_details[family] = (pred[family]["raw"]["val"][selected], pred[family]["scores"]["val"], vm[1], vm[2])
        if family == "name":
            name_outputs["xy"] = reg["names"]
            name_outputs["scores"] = clf["names"]
        log("TEST", family, {a: m[a] for a in ("balanced_accuracy", "macro_f1", "r2_raw", "r2_decoded")})

    fidelity_test = float(np.mean(dec.cls_of(Y[selected][masks["test"]], meta[selected]["r6"]) == L["test"]))
    assert fidelity_test == 1.0

    controls = {"heldout_permutation": {}, "paired_comparisons": {}}
    details = {"val": val_details, "test": test_pred}
    for s in ("val", "test"):
        controls["heldout_permutation"][s] = {}
        controls["paired_comparisons"][s] = {}
        for f in ev.FAMILIES:
            raw, _, d, _ = details[s][f]
            controls["heldout_permutation"][s][f] = heldout_permutation(
                d, raw, L[s], Y[selected][masks[s]])
        for other in ("year", "name+year"):
            a, b = details[s][other], details[s]["name"]
            ys, Ys = L[s], Y[selected][masks[s]]
            controls["paired_comparisons"][s][f"{other}_minus_name"] = ev.paired_ci(
                a[2], b[2], a[0], b[0], ys, ys, Ys, Ys)

    # Free fitted spaces before refitting shuffled-label controls.
    del spaces, space
    gc.collect()

    # Name-level predictions for the selected model (training data only).
    name_scores = name_outputs["scores"]
    assigned = dec.quota_assign(name_scores)
    ytr = L["train"]
    w = nd.class_weights(ytr)
    alpha = 10.0
    P = np.zeros((len(top), 9))
    empirical = np.zeros((len(top), 2))
    trY = Y[selected][masks["train"]]
    trn = pp["name"][masks["train"]]
    gmean = np.average(trY, axis=0, weights=w)
    for j, n in enumerate(top):
        ix = trn == n
        wk = np.bincount(ytr[ix], weights=w[ix], minlength=10)[1:]
        P[j] = (wk + alpha / 9) / (wk.sum() + alpha)
        empirical[j] = ((trY[ix] * w[ix, None]).sum(0) + alpha*gmean) / (w[ix].sum() + alpha)

    np.savez(OUT / "name_table_inputs_local.npz", assigned=assigned, probabilities=P,
             empirical=empirical, predicted_xy=name_outputs["xy"], scores=name_scores,
             top=np.array(top))

    table_hold = {}
    lookup = {n: j for j, n in enumerate(top)}
    for s in ("val", "test"):
        ix = np.flatnonzero(masks[s] & np.isin(pp["name"], top))
        jj = np.array([lookup[n] for n in pp["name"][ix]], dtype=int)
        d = assigned[jj]
        yy = pp["label"][ix]
        fixed = dec.project(name_outputs["xy"][jj], d, meta[selected]["r6"])
        table_hold[s] = dict(
            n=int(len(ix)), balanced_accuracy=dec.bal_acc(d, yy),
            balanced_accuracy_ci95=ev.bootstrap(d, yy, name_outputs["xy"][jj], Y[selected][ix])[0],
            macro_f1=dec.macro_f1(d, yy), r2_raw=dec.r2(Y[selected][ix], name_outputs["xy"][jj]),
            r2_decoded=dec.r2(Y[selected][ix], fixed), pred_class_counts=dec.counts(d))

    # Refit on shuffled training labels and targets, rebuilding target encodings.
    shuffled = {s: [] for s in ("val", "test")}
    shuffled_examples = {}
    rng = np.random.default_rng(123)
    hp = chosen["name"][selected]
    for it in range(args.train_permutations):
        pm = rng.permutation(len(ytr))
        ys = ytr[pm]
        Ys = Y[selected][masks["train"]][pm]
        tes = F.encode(ys)
        space = ev.RidgeSpace(F, "name", tes, ys, splits=("val", "test"))
        targets = np.hstack([Ys, ev.onehot(ys)])
        reg = space.fit_many(targets, [hp["ridge_alpha"]])[hp["ridge_alpha"]]
        clf = space.fit_many(targets, [hp["classifier_alpha"]])[hp["classifier_alpha"]]
        for s in ("val", "test"):
            m = ev.metrics(reg[s][:, :2], clf[s][:, 2:], Y[selected][masks[s]], L[s],
                           meta[selected]["r6"], detail=(it == 0))[0]
            shuffled[s].append(m)
        del space
        gc.collect()
        log("shuffled training", it+1, "/", args.train_permutations,
            "val R2 %.5f BA %.4f" % (shuffled["val"][-1]["r2_raw"], shuffled["val"][-1]["balanced_accuracy"]))

    controls["shuffled_training"] = {}
    for s in ("val", "test"):
        obs = validation[selected]["name"] if s == "val" else test["name"]
        rows = shuffled[s]
        n = len(rows)
        if not n:
            continue
        c = dict(
            method="Permute training (class, 2D target) pairs, rebuild out-of-fold target encodings, and refit both name models with frozen hyperparameters.",
            n_perm=n, first_run=rows[0])
        for metric, pkey in (("balanced_accuracy", "p_balanced_accuracy"), ("r2_raw", "p_r2")):
            arr = np.array([r[metric] for r in rows])
            c[metric + "_mean"] = float(arr.mean())
            c[metric + "_std"] = float(arr.std(ddof=1)) if n > 1 else 0.0
            c[pkey] = float((1 + np.sum(arr >= obs[metric] - 1e-12)) / (1+n))
        for metric in ("macro_f1", "r2_decoded"):
            c[metric + "_mean"] = float(np.mean([r[metric] for r in rows]))
        controls["shuffled_training"][s] = c

    data = dict(
        n_people=len(pp["pid"]),
        splits={s: int(m.sum()) for s, m in masks.items()},
        class_counts={s: dec.counts(L[s]) for s in L},
        unique_names=int(len(set(pp["name"]))),
        unique_names_train=int(len(cnt)),
        names_with_at_least_5_train=int(sum(c >= 5 for c in cnt.values())),
        top500_min_train=int(min(cnt[n] for n in top)),
        top500_coverage={s: int(np.isin(pp["name"][m], top).sum()) for s, m in masks.items()},
        chance_accuracy=1/9)
    result = dict(
        dataset=data, selection=frozen, variants_meta=meta, validation=validation,
        hyperparameters=chosen, validation_ridge_grid=hyper_grid,
        verification=dict(direct_vs_reduced_ridge_max_abs=verification,
                          trackB_max_difference_from_saved=tm["trackB_max_difference_from_saved"],
                          selected_test_target_fidelity=fidelity_test),
        test=test, controls=controls, name_table_heldout=table_hold)
    ev.dump(result, OUT / "results_names_convex.json")
    log("done")


if __name__ == "__main__":
    main()
