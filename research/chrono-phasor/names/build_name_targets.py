"""Build all phasor targets for the cleaned shared dataset."""
from __future__ import annotations
import copy, gc, json, sys
from pathlib import Path
import numpy as np

HERE = Path(__file__).resolve().parent
for p in (str(HERE), str(HERE / "convex")):
    if p not in sys.path:
        sys.path.insert(0, p)
sys.path.append("/workspace/cp_work/phasor_tuning")
sys.path.append(str(Path(__file__).resolve().parent / 'convex'))

import eval_names_convex as ev
import name_convex_data as nd
import balanced_decode as dec


def main():
    import torch
    torch.set_num_threads(4)
    from fast_cp6 import FastCP6Evaluator, BODY_ORDER as FAST_BODIES
    from alignment import CandidateParams
    from torch_cp6 import params_from_dict
    from torch_cp6_ext import make_with_test
    from gravity_targets import GravityAll
    import convex_gravity as cg
    from gravity_cp6 import BODY_ORDER, REAL_MASS_REL

    pp = nd.load_people()
    win = json.loads(Path("/workspace/cp_work/phasor_tuning/winning_phasor_params.json").read_text())["params"]
    arrays, meta = {}, {}
    fast = FastCP6Evaluator()
    tt = make_with_test()
    for key, ablate in (("trackB", False), ("trackB_uranus1", True)):
        w = copy.deepcopy(win)
        ap = w["astro"]
        if ablate:
            ap["body_multipliers"]["Uranus"] = 1.0
        cand = CandidateParams(
            astro_mode=ap["astro_mode"], A_astro=ap["A_astro"], gamma=ap["gamma"],
            body_multipliers={k: float(ap["body_multipliers"][k]) for k in FAST_BODIES},
            phase_swing_deg=ap["phase_swing_deg"], dignity_strength=ap["dignity_strength"],
            venus_radial_eps=ap["venus_radial_eps"], pluto_mode=ap["pluto_mode"],
            r6_mode="equal_area", r6_override=None)
        ytv, _, info = fast.compute_targets(cand, w["beta"], w["radial_span_frac"], w["smoothstep_order"])
        if ytv is None:
            raise RuntimeError(f"Invalid Track B targets: {key}")
        P, beta, rsf, sso, pm = params_from_dict(w)
        yte, _ = tt.targets(P, pm, beta, rsf, sso, grid="test")
        arrays[key] = nd.gather(pp, ytv, yte.numpy())
        meta[key] = dict(kind="trackB", r6=float(info["r6"]), uranus_multiplier=float(ap["body_multipliers"]["Uranus"]))
    del fast, tt
    gc.collect()
    diff = float(np.max(np.abs(arrays["trackB"] - pp["Y_trackB"])))
    assert diff < 1e-6, diff

    sols = json.loads((ev.OUT / "name_convex_solutions_main.json").read_text())
    ga = GravityAll()
    for key, s in sols["solutions"].items():
        M = np.array([s["M"][b] for b in BODY_ORDER])
        ytv, yte, info = ga.targets(s["p"], M, cg.TB["astro"]["phase_swing_deg"],
                                    cg.TB["astro"]["dignity_strength"], cg.TB["beta"], cg.TB["radial_span_frac"])
        k = "convex_" + key
        arrays[k] = nd.gather(pp, ytv, yte)
        last = s["scp_hist"][-1]
        meta[k] = dict(
            kind="convex", p=s["p"], lam_rel=s["lam_rel"], M=s["M"],
            mass_relative_to_sun={b: float(M[i] / M[0]) if M[0] > 0 else None for i, b in enumerate(BODY_ORDER)},
            real_mass_relative_to_sun={b: float(REAL_MASS_REL[i]) for i, b in enumerate(BODY_ORDER)},
            r6=float(info["r6"]), a_max=float(info["a_max"]), objective=s["objective"],
            scp_iterations=len(s["scp_hist"]), scp_last_change=last.get("rel_change"),
            solver_status=last.get("status"), clip=float(info["clip_live"]))

    active = pp["split"] != "test"
    for k, Y in arrays.items():
        assert np.all(np.isfinite(Y)), k
        fid = float(np.mean(dec.cls_of(Y[active], meta[k]["r6"]) == pp["label"][active]))
        meta[k]["fidelity_train_val"] = fid
        assert fid == 1.0, (k, fid)
    np.savez(ev.OUT / "name_targets_local.npz", **arrays)
    ev.dump(dict(trackB_max_difference_from_saved=diff, variants=meta), ev.OUT / "name_targets_meta.json")
    print("Built", len(arrays), "variants; Track B difference", diff, flush=True)


if __name__ == "__main__":
    main()
