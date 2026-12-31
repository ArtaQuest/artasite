"""Helper: TorchCP6 with the held-out test grid attached (extended noon grid covering test bracketing noons)."""
import numpy as np, torch
from torch_cp6 import TorchCP6, _noon_carrier, DOMICILE_RAD, DT, vp

def make_with_test(path="/workspace/cp_work/balanced/test_ephemeris.npz"):
    E = dict(np.load(path))
    E["h"] = {p: torch.as_tensor(vp.rational_smoothstep(E["s_frac"], order=p), dtype=DT) for p in range(2, 11)}
    E["idx0"] = torch.as_tensor(E["idx0"].astype(np.int64))
    E["idx1"] = torch.as_tensor(E["idx1"].astype(np.int64))
    tc = TorchCP6(extra=E)
    t = lambda a: torch.as_tensor(np.asarray(a), dtype=DT)
    tc.noon_cos_d = t(np.cos(E["noon_lons"] - DOMICILE_RAD[:, None]))
    tc.noon_sin_d = t(np.sin(E["noon_lons"] - DOMICILE_RAD[:, None]))
    tc.noon_log_phi = t(np.log(E["noon_phi"]))
    zn = _noon_carrier(E["k_noons"]); r = np.abs(zn)
    tc.noon_r = t(r)
    tc.noon_ux = t(np.where(r > 1e-12, zn.real / np.maximum(r, 1e-12), 0.0))
    tc.noon_uy = t(np.where(r > 1e-12, zn.imag / np.maximum(r, 1e-12), 0.0))
    tc.k_noons = torch.as_tensor(E["k_noons"].astype(np.int64))
    return tc
