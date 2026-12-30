#!/usr/bin/env python3
"""CP-3 Parameter search driver on frozen embeddings (train & val ONLY; test is NEVER touched)."""

from __future__ import annotations

import argparse
import csv
import datetime
import json
import sys
import time
from pathlib import Path
from typing import Any, Dict, List, Mapping, Optional, Sequence, Tuple

import numpy as np

_CP_ROOT = str(Path(__file__).resolve().parent.parent)
if _CP_ROOT not in sys.path:
    sys.path.insert(0, _CP_ROOT)

from alignment import CandidateParams, evaluate_candidate  # noqa: E402

_MODEL_DIR = str(Path(__file__).resolve().parent.parent / "model")
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)
import chrono_phasor_ennead as _cpe  # noqa: E402

try:
    from .param_space import CP6Candidate, candidate_to_dict, cp6_candidate_from_dict, cp6_candidate_to_dict, is_admissible, is_cp6_admissible, sample_candidates, sample_cp6_candidates
    from .probes import (
        DEFAULT_RIDGE_ALPHAS,
        FastRidge2D,
        fit_and_eval_mlp,
        fit_and_eval_ridge,
        label_entropy_bits,
        permutation_test_ridge,
        resample_uniform,
    )
except ImportError:  # pragma: no cover - direct CLI execution
    _SEARCH_DIR = str(Path(__file__).resolve().parent)
    if _SEARCH_DIR not in sys.path:
        sys.path.insert(0, _SEARCH_DIR)
    from param_space import CP6Candidate, candidate_to_dict, cp6_candidate_from_dict, cp6_candidate_to_dict, is_admissible, is_cp6_admissible, sample_candidates, sample_cp6_candidates  # type: ignore[no-redef]
    from probes import (  # type: ignore[no-redef]
        DEFAULT_RIDGE_ALPHAS,
        FastRidge2D,
        fit_and_eval_mlp,
        fit_and_eval_ridge,
        label_entropy_bits,
        permutation_test_ridge,
        resample_uniform,
    )

DEFAULT_BACKBONES: Tuple[str, ...] = (
    "siglip2-so400m",
    "dinov2-large-reg",
    "eva02-large",
    "convnextv2-large",
)
DEFAULT_ACCOUNTS: Tuple[str, ...] = ("arash0ash", "ashranet", "artafather")


def _parse_utc_iso_to_jd(utc_iso: str) -> float:
    s = utc_iso.strip().replace("Z", "+00:00")
    dt = datetime.datetime.fromisoformat(s).astimezone(datetime.timezone.utc).replace(tzinfo=None)
    hrs = dt.hour + dt.minute / 60.0 + dt.second / 3600.0 + dt.microsecond / 3.6e9
    return (dt.date().toordinal() + 1721425.0) + (hrs - 12.0) / 24.0


def _dob_and_lst_to_jd(dob_str: str, lst_hours: float) -> float:
    d = datetime.date.fromisoformat(dob_str.strip()[:10])
    return (d.toordinal() + 1721425.0) + (float(lst_hours) - 12.0) / 24.0


def load_train_val_metadata(prepared_dir: str | Path) -> Dict[str, Any]:
    """Load train and val metadata ONLY from CP-1 outputs. Explicitly excludes test split."""
    pdir = Path(prepared_dir)
    persons_tr_va: Dict[str, Dict[str, Any]] = {}
    with open(pdir / "persons.csv", encoding="utf-8", newline="") as f:
        for row in csv.DictReader(f):
            split = row["split"].strip().lower()
            if split == "test":
                continue  # HARD GUARD: never load test split in CP-3
            if split not in ("train", "val"):
                continue
            persons_tr_va[row["person_id"]] = {
                "person_id": row["person_id"],
                "split": split,
                "dob": row["dob"],
                "jd_utc": _parse_utc_iso_to_jd(row["utc_iso"]),
                "jd_local": _dob_and_lst_to_jd(row["dob"], float(row["lst_hours"])),
            }

    images_tr: List[Dict[str, str]] = []
    images_va: List[Dict[str, str]] = []
    with open(pdir / "images.csv", encoding="utf-8", newline="") as f:
        for row in csv.DictReader(f):
            split = row["split"].strip().lower()
            if split == "test":
                continue  # HARD GUARD: never load test split in CP-3
            pid = row["person_id"]
            if pid not in persons_tr_va:
                continue
            rec = {"person_id": pid, "rel_path": row["rel_path"], "split": split}
            if split == "train":
                images_tr.append(rec)
            elif split == "val":
                images_va.append(rec)

    assert all(p["split"] != "test" for p in persons_tr_va.values())
    tr_pids = {r["person_id"] for r in images_tr}
    va_pids = {r["person_id"] for r in images_va}
    assert tr_pids.isdisjoint(va_pids), "Person leakage between train and val!"

    return {
        "persons": persons_tr_va,
        "train_images": images_tr,
        "val_images": images_va,
    }


def load_train_val_embeddings(
    embeddings_root: str | Path,
    backbone: str,
    meta: Mapping[str, Any],
    accounts: Sequence[str] = DEFAULT_ACCOUNTS,
) -> Tuple[np.ndarray, np.ndarray]:
    """Load frozen shard embeddings aligned to train_images and val_images (never touches test)."""
    eroot = Path(embeddings_root)
    tr_lookup = {r["rel_path"]: i for i, r in enumerate(meta["train_images"])}
    va_lookup = {r["rel_path"]: i for i, r in enumerate(meta["val_images"])}

    x_tr: Optional[np.ndarray] = None
    x_va: Optional[np.ndarray] = None
    tr_filled = 0
    va_filled = 0

    for idx, acc in enumerate(accounts):
        base = eroot / acc / "embeddings" / backbone / f"shard-{idx}-of-{len(accounts)}"
        arr = np.load(str(base) + ".npy", mmap_mode="r")
        if x_tr is None:
            dim = int(arr.shape[1])
            x_tr = np.empty((len(tr_lookup), dim), dtype=np.float32)
            x_va = np.empty((len(va_lookup), dim), dtype=np.float32)

        with open(str(base) + ".manifest.csv", encoding="utf-8", newline="") as f:
            reader = csv.DictReader(f)
            tr_src, tr_dst = [], []
            va_src, va_dst = [], []
            for row in reader:
                rp = row["rel_path"]
                ri = int(row["row_index"])
                if rp in tr_lookup:
                    tr_src.append(ri)
                    tr_dst.append(tr_lookup[rp])
                elif rp in va_lookup:
                    va_src.append(ri)
                    va_dst.append(va_lookup[rp])
            if tr_src:
                x_tr[tr_dst] = arr[tr_src].astype(np.float32)
                tr_filled += len(tr_src)
            if va_src:
                x_va[va_dst] = arr[va_src].astype(np.float32)
                va_filled += len(va_src)

    assert x_tr is not None and x_va is not None
    if tr_filled != len(tr_lookup) or va_filled != len(va_lookup):
        raise RuntimeError(
            f"Missing embeddings for {backbone}: train {tr_filled}/{len(tr_lookup)}, val {va_filled}/{len(va_lookup)}"
        )
    return x_tr, x_va


def _compute_candidate_targets(
    cand: Any,
    meta: Mapping[str, Any],
    seed: int,
    min_val_per_class: int = 1,
) -> Optional[Dict[str, Any]]:
    """Compute candidate (x, y) targets and uniform-class val mask. Returns None if degenerate."""
    persons = meta["persons"]
    pids = sorted(persons.keys())
    jd_utc = np.array([persons[p]["jd_utc"] for p in pids], dtype=np.float64)
    jd_local = np.array([persons[p]["jd_local"] for p in pids], dtype=np.float64)

    if isinstance(cand, CP6Candidate):
        ev = _cpe.compute_cp6_targets(
            jd_utc,
            jd_local,
            cand.astro,
            beta=cand.beta,
            radial_span_frac=cand.radial_span_frac,
            smoothstep_order=cand.smoothstep_order,
        )
    else:
        ev = evaluate_candidate(jd_utc, jd_local, cand)
    xy = np.asarray(ev["xy"], dtype=np.float64)
    classes = np.asarray(ev["classes"], dtype=np.int64)
    r6 = float(ev["r6"])

    pid_to_xy = {pid: xy[i] for i, pid in enumerate(pids)}
    pid_to_cls = {pid: int(classes[i]) for i, pid in enumerate(pids)}

    val_pool = sorted({r["person_id"] for r in meta["val_images"]})
    val_counts = {c: 0 for c in range(1, 10)}
    for pid in val_pool:
        val_counts[pid_to_cls[pid]] += 1
    min_c = min(val_counts.values())
    if min_c < int(min_val_per_class):
        return None

    uniform_val_pids = set(resample_uniform(val_pool, pid_to_cls, per_class=min_c, seed=seed))
    val_mask = np.array([r["person_id"] in uniform_val_pids for r in meta["val_images"]], dtype=bool)

    y_tr = np.array([pid_to_xy[r["person_id"]] for r in meta["train_images"]], dtype=np.float64)
    y_va = np.array(
        [pid_to_xy[r["person_id"]] for r, keep in zip(meta["val_images"], val_mask) if keep],
        dtype=np.float64,
    )
    va_pids = [r["person_id"] for r, keep in zip(meta["val_images"], val_mask) if keep]

    return {
        "y_train": y_tr,
        "y_val": y_va,
        "val_mask": val_mask,
        "val_person_ids": va_pids,
        "r6": r6,
        "val_per_class": min_c,
        "label_entropy": label_entropy_bits(classes),
    }


def run_parameter_search(
    x_train_by_backbone: Mapping[str, np.ndarray],
    x_val_by_backbone: Mapping[str, np.ndarray],
    meta: Mapping[str, Any],
    *,
    candidates: Optional[Sequence[Any]] = None,
    target_mode: str = "base",
    n_candidates: int = 24,
    n_refine: int = 8,
    n_folds: int = 5,
    n_permutations: int = 100,
    min_val_per_class: int = 1,
    alphas: Sequence[float] = DEFAULT_RIDGE_ALPHAS,
    run_mlp_on_best: bool = True,
    seed: int = 42,
) -> Dict[str, Any]:
    """Run CP-3 parameter search across frozen backbones (train & val ONLY)."""
    for p in meta["persons"].values():
        if str(p.get("split", "")).lower() == "test":
            raise ValueError("Forbidden: test split must never be passed to CP-3 parameter search!")

    tr_pids = [r["person_id"] for r in meta["train_images"]]
    solvers = {
        bb: FastRidge2D(x_tr, tr_pids, n_folds=n_folds, seed=seed)
        for bb, x_tr in x_train_by_backbone.items()
    }

    if target_mode not in ("base", "cp6"):
        raise ValueError(f"Unsupported target_mode={target_mode!r}; expected 'base' or 'cp6'")
    if candidates is not None:
        cand_list = list(candidates)
    elif target_mode == "cp6":
        cand_list = sample_cp6_candidates(n_candidates, seed=seed)
    else:
        cand_list = sample_candidates(n_candidates, seed=seed)
    trial_records: List[Dict[str, Any]] = []
    best_overall_r2 = -float("inf")
    best_overall_cand: Optional[Any] = None

    def _eval_batch(batch: Sequence[Any], stage: str) -> None:
        nonlocal best_overall_r2, best_overall_cand
        for cand in batch:
            if isinstance(cand, CP6Candidate):
                ok, rep = is_cp6_admissible(cand)
                rec: Dict[str, Any] = {
                    "trial_index": len(trial_records),
                    "stage": stage,
                    "admissible": ok,
                    "violations": list(rep.get("violations", [])),
                    "params": cp6_candidate_to_dict(cand),
                    "alignment": {
                        "noon_anchor_accuracy": rep.get("noon_anchor_accuracy", 0.0),
                        "birth_time_fidelity": rep.get("birth_time_fidelity", 0.0),
                        "target_rms_radius": rep.get("target_rms_radius", 0.0),
                        "r_out": rep.get("r_out", 0.0),
                        "r6": rep.get("r6", 0.0),
                        "guaranteed_half_window_hours": rep.get("guaranteed_half_window_hours", 0.0),
                        "raw_half_window_hours": rep.get("raw_half_window_hours", 0.0),
                        "analytic_6h_net_margin": rep.get("analytic_6h_net_margin", -1.0),
                        "covers_0600_1800_lst": rep.get("covers_0600_1800_lst", False),
                        "jpl_max_lon_err_deg": rep.get("jpl_max_lon_err_deg", 0.0),
                        "jpl_max_dist_rel_err": rep.get("jpl_max_dist_rel_err", 0.0),
                        "venus_inward_share": rep.get("venus_inward_share", 0.0),
                    },
                    "scores": {},
                }
            else:
                ok, report = is_admissible(cand)
                rec = {
                    "trial_index": len(trial_records),
                    "stage": stage,
                    "admissible": ok,
                    "violations": list(report.violations),
                    "params": candidate_to_dict(cand),
                    "alignment": {
                        "noon_anchor_accuracy": report.noon_anchor_accuracy,
                        "birth_time_fidelity": report.birth_time_fidelity,
                        "target_rms_radius": report.target_rms_radius,
                        "r_out": report.r_out,
                        "r6": report.r6,
                        "jpl_max_lon_err_deg": report.jpl_max_lon_err_deg,
                        "jpl_max_dist_rel_err": report.jpl_max_dist_rel_err,
                        "venus_inward_share": report.venus_inward_share,
                    },
                    "scores": {},
                }
            if not ok:
                trial_records.append(rec)
                continue

            tgt = _compute_candidate_targets(cand, meta, seed=seed, min_val_per_class=min_val_per_class)
            if tgt is None:
                rec["admissible"] = False
                rec["violations"].append("degenerate: underpopulated class in validation pool")
                trial_records.append(rec)
                continue

            rec["val_per_class"] = tgt["val_per_class"]
            rec["label_entropy"] = tgt["label_entropy"]
            val_mask = tgt["val_mask"]

            for bb, solver in solvers.items():
                x_va_sub = x_val_by_backbone[bb][val_mask]
                res = fit_and_eval_ridge(
                    solver,
                    tgt["y_train"],
                    x_va_sub,
                    tgt["y_val"],
                    r6=tgt["r6"],
                    val_person_ids=tgt["val_person_ids"],
                    alphas=alphas,
                )
                rec["scores"][bb] = res
                r2 = res["val_metrics"]["r2_2d"]
                if r2 > best_overall_r2:
                    best_overall_r2 = r2
                    best_overall_cand = cand
            trial_records.append(rec)

    _eval_batch(cand_list, stage="explore")
    if candidates is None and n_refine > 0 and best_overall_cand is not None:
        if isinstance(best_overall_cand, CP6Candidate):
            refine_cands: Sequence[Any] = sample_cp6_candidates(
                n_refine,
                seed=seed + 1000,
                center=best_overall_cand,
                radius_frac=0.35,
            )
        else:
            refine_cands = sample_candidates(
                n_refine,
                seed=seed + 1000,
                center=best_overall_cand,
                radius_frac=0.35,
            )
        _eval_batch(refine_cands, stage="refine")

    best_by_backbone: Dict[str, Any] = {}
    for bb, solver in solvers.items():
        scored = [r for r in trial_records if r["admissible"] and bb in r["scores"]]
        if not scored:
            best_by_backbone[bb] = None
            continue
        best_rec = max(scored, key=lambda r: r["scores"][bb]["val_metrics"]["r2_2d"])
        if "astro" in best_rec["params"]:
            best_cand: Any = cp6_candidate_from_dict(best_rec["params"])
        else:
            best_cand = CandidateParams(
                astro_mode=best_rec["params"]["astro_mode"],
                A_astro=best_rec["params"]["A_astro"],
                gamma=best_rec["params"]["gamma"],
                body_multipliers=best_rec["params"]["body_multipliers"],
                phase_swing_deg=best_rec["params"]["phase_swing_deg"],
                dignity_strength=best_rec["params"]["dignity_strength"],
                venus_radial_eps=best_rec["params"]["venus_radial_eps"],
                pluto_mode=best_rec["params"]["pluto_mode"],
                r6_mode=best_rec["params"]["r6_mode"],
                r6_override=best_rec["params"]["r6_override"],
            )
        tgt = _compute_candidate_targets(best_cand, meta, seed=seed, min_val_per_class=min_val_per_class)
        assert tgt is not None
        x_va_sub = x_val_by_backbone[bb][tgt["val_mask"]]
        best_score = best_rec["scores"][bb]
        perm = permutation_test_ridge(
            solver,
            tgt["y_train"],
            tr_pids,
            x_va_sub,
            tgt["y_val"],
            r6=tgt["r6"],
            alpha=best_score["best_alpha"],
            observed_r2=best_score["val_metrics"]["r2_2d"],
            n_permutations=n_permutations,
            seed=seed,
        )
        entry: Dict[str, Any] = {
            "trial_index": best_rec["trial_index"],
            "params": best_rec["params"],
            "alignment": best_rec["alignment"],
            "ridge": best_score,
            "permutation_test": perm,
        }
        if run_mlp_on_best:
            entry["mlp"] = fit_and_eval_mlp(
                x_train_by_backbone[bb],
                tgt["y_train"],
                x_va_sub,
                tgt["y_val"],
                r6=tgt["r6"],
                val_person_ids=tgt["val_person_ids"],
                seed=seed,
            )
        best_by_backbone[bb] = entry

    return {
        "seed": int(seed),
        "n_trials_total": len(trial_records),
        "n_trials_admissible": sum(1 for r in trial_records if r["admissible"]),
        "n_trials_rejected": sum(1 for r in trial_records if not r["admissible"]),
        "n_train_images": len(meta["train_images"]),
        "n_val_images_pool": len(meta["val_images"]),
        "best_by_backbone": best_by_backbone,
        "trials": trial_records,
    }


def main(argv: Optional[Sequence[str]] = None) -> int:
    p = argparse.ArgumentParser(description="CP-3 parameter search on frozen Chrono Phasor embeddings (train/val only).")
    p.add_argument("--prepared-dir", required=True, help="Directory with CP-1 persons.csv and images.csv.")
    p.add_argument("--embeddings-root", required=True, help="Root directory with per-account embedding shards.")
    p.add_argument("--out-json", required=True, help="Output path for JSON search results.")
    p.add_argument("--backbones", nargs="+", default=list(DEFAULT_BACKBONES), help="Backbones to evaluate.")
    p.add_argument("--include-concat", action="store_true", help="Also evaluate concatenated embeddings across all backbones.")
    p.add_argument("--n-candidates", type=int, default=24, help="Number of exploration candidates.")
    p.add_argument("--n-refine", type=int, default=8, help="Number of local refinement candidates.")
    p.add_argument("--n-folds", type=int, default=5, help="Person-grouped CV folds for Ridge alpha selection.")
    p.add_argument("--n-permutations", type=int, default=200, help="Number of person-level target permutations.")
    p.add_argument("--no-mlp", action="store_true", help="Skip MLP probe on best candidate.")
    p.add_argument("--target-mode", choices=("base", "cp6"), default="base", help="Target model: base (CP-0) or cp6 (variable peaks).")
    p.add_argument("--seed", type=int, default=42, help="Deterministic RNG seed.")
    args = p.parse_args(argv)

    import gc

    t0 = time.time()
    meta = load_train_val_metadata(args.prepared_dir)

    # Evaluate each backbone sequentially to keep peak RAM low (~1-3 GB)
    # while sharing the exact same deterministic exploration candidate pool.
    best_by_backbone: Dict[str, Any] = {}
    all_trials_by_bb: Dict[str, List[Dict[str, Any]]] = {}
    n_total = 0
    n_adm = 0
    n_rej = 0

    for bb in args.backbones:
        print(f"[CP-3] Loading & searching backbone: {bb} ...", flush=True)
        x_tr, x_va = load_train_val_embeddings(args.embeddings_root, bb, meta)
        sub = run_parameter_search(
            {bb: x_tr},
            {bb: x_va},
            meta,
            target_mode=args.target_mode,
            n_candidates=args.n_candidates,
            n_refine=args.n_refine,
            n_folds=args.n_folds,
            n_permutations=args.n_permutations,
            min_val_per_class=50,
            run_mlp_on_best=not args.no_mlp,
            seed=args.seed,
        )
        best_by_backbone[bb] = sub["best_by_backbone"][bb]
        all_trials_by_bb[bb] = sub["trials"]
        n_total = sub["n_trials_total"]
        n_adm = sub["n_trials_admissible"]
        n_rej = sub["n_trials_rejected"]
        del x_tr, x_va, sub
        gc.collect()

    if args.include_concat and len(args.backbones) > 1:
        print("[CP-3] Loading & searching concatenated embeddings (PCA-256 per backbone -> 1024-d) ...", flush=True)
        from probes import _pca_project

        tr_parts, va_parts = [], []
        for bb in args.backbones:
            x_tr, x_va = load_train_val_embeddings(args.embeddings_root, bb, meta)
            xp_tr, xp_va = _pca_project(x_tr, x_va, 256)
            tr_parts.append(xp_tr)
            va_parts.append(xp_va)
            del x_tr, x_va
            gc.collect()
        x_tr_cat = np.concatenate(tr_parts, axis=1)
        x_va_cat = np.concatenate(va_parts, axis=1)
        del tr_parts, va_parts
        gc.collect()
        sub = run_parameter_search(
            {"concat-all-pca1024": x_tr_cat},
            {"concat-all-pca1024": x_va_cat},
            meta,
            target_mode=args.target_mode,
            n_candidates=args.n_candidates,
            n_refine=args.n_refine,
            n_folds=args.n_folds,
            n_permutations=args.n_permutations,
            min_val_per_class=50,
            run_mlp_on_best=not args.no_mlp,
            seed=args.seed,
        )
        best_by_backbone["concat-all-pca1024"] = sub["best_by_backbone"]["concat-all-pca1024"]
        all_trials_by_bb["concat-all-pca1024"] = sub["trials"]
        del x_tr_cat, x_va_cat, sub
        gc.collect()

    res = {
        "target_mode": args.target_mode,
        "seed": int(args.seed),
        "n_trials_total": n_total,
        "n_trials_admissible": n_adm,
        "n_trials_rejected": n_rej,
        "n_train_images": len(meta["train_images"]),
        "n_val_images_pool": len(meta["val_images"]),
        "best_by_backbone": best_by_backbone,
        "trials_by_backbone": all_trials_by_bb,
        "elapsed_sec": round(time.time() - t0, 2),
    }

    out_path = Path(args.out_json)
    out_path.parent.mkdir(parents=True, exist_ok=True)
    out_path.write_text(json.dumps(res, indent=2), encoding="utf-8")

    summary = {
        "elapsed_sec": res["elapsed_sec"],
        "n_trials_total": res["n_trials_total"],
        "n_trials_admissible": res["n_trials_admissible"],
        "n_trials_rejected": res["n_trials_rejected"],
        "best_by_backbone": {
            bb: {
                "trial_index": info["trial_index"],
                "best_alpha": info["ridge"]["best_alpha"],
                "cv_r2_2d": round(info["ridge"]["cv_r2_2d"], 6),
                "val_r2_2d": round(info["ridge"]["val_metrics"]["r2_2d"], 6),
                "val_person_r2_2d": round(info["ridge"]["val_metrics"].get("person_r2_2d", 0.0), 6),
                "val_norm_euclid": round(info["ridge"]["val_metrics"]["norm_euclid_error"], 6),
                "val_class_acc": round(info["ridge"]["val_metrics"]["derived_class_acc"], 4),
                "val_bal_acc": round(info["ridge"]["val_metrics"]["derived_balanced_acc"], 4),
                "mean_baseline_r2": round(info["ridge"]["mean_baseline"]["r2_2d"], 6),
                "perm_null_mean_r2": round(info["permutation_test"]["null_mean_r2_2d"], 6),
                "perm_p_value": round(info["permutation_test"]["p_value"], 4),
                "mlp_val_r2_2d": round(info["mlp"]["val_metrics"]["r2_2d"], 6) if "mlp" in info else None,
            }
            for bb, info in res["best_by_backbone"].items()
            if info is not None
        },
    }
    print(json.dumps(summary, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
