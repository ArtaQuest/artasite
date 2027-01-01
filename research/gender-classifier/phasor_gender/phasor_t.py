"""Differentiable (PyTorch) Track B numero-astrological phasor.

Reproduces src/chrono_phasor targets (canonical Track B, sha ca946636...) from cached
ephemerides, and is differentiable in the tunable weights:
  body multipliers m_b (log-parametrized, positive), A_astro, gamma, phase swing,
  dignity strength, Venus radial epsilon, beta, radial span, and optional per-body
  phase offsets.
The canonical ephemeris and the canonical CP-0 numerology carrier are reused, not reimplemented.
"""
import sys, math, datetime
import numpy as np, torch

REPO = '/workspace/gender_fb/season_astro/ArtaCalender'
if REPO not in sys.path:
    sys.path.insert(0, REPO)
from src.chrono_phasor import targets
from src.chrono_phasor.model import ennead as cpe
from src.chrono_phasor.alignment import astro_term as AT
from src.chrono_phasor.model import variable_peaks as VP

D64 = torch.float64
BODIES = list(cpe.BODY_ORDER)  # Sun, Jupiter, Saturn, Moon, Venus, Uranus, Neptune, Mars, Mercury, Pluto
NB = len(BODIES)
AU_M = cpe.AU_M
MASS = np.array([cpe.MASS_KG[b] for b in BODIES])
PHI_SUN_0 = cpe.PHI_SUN_0
MIN_DIST = np.array([cpe.MIN_DIST_AU[b] for b in BODIES])
MEAN_DIST = np.array([cpe.MEAN_DIST_AU[b] for b in BODIES])
DOMICILE = np.radians([AT.DOMICILE_MIDPOINT_DEG[b] for b in BODIES])
# Chaldean target angle per body (Pluto = Mars co-ruler -> 9)
CH_NUM = {v: k for k, v in AT.CHALDEAN_NUMBER_TO_BODY.items()}
THETA_BODY = np.radians([cpe.TARGET_ANGLES_DEG[9 if b == 'Pluto' else CH_NUM[b]] if b != 'Venus' else 0.0 for b in BODIES])
THETA_CLASS = {k: math.radians(v) for k, v in cpe.TARGET_ANGLES_DEG.items()}
VENUS = BODIES.index('Venus')
C_TANH = math.sqrt(2.0 / math.pi)


def canonical():
    m = targets.load_track_b()
    assert m.sha256 == targets.TRACK_B_SHA256
    return m


def noon_digit_roots(noons):
    return VP.digit_root_from_noon_jd(np.asarray(noons, dtype=np.int64))


def cp0_numerology(jds):
    nv = cpe.evaluate_numerology_phasors(np.asarray(jds, dtype=np.float64))
    return np.sum(nv, axis=0)


class PhasorData:
    """Holds cached inputs as torch tensors."""
    def __init__(self, path='/workspace/gender_fb/phasor_gender/eph_cache.npz'):
        z = np.load(path, allow_pickle=True)
        assert list(z['bodies']) == BODIES
        t = lambda a: torch.tensor(np.asarray(a), dtype=D64)
        self.lst = t(z['lst']); self.jd0 = z['jd0']
        self.L = {k: t(z['L_' + k]) for k in ['live', 'n0', 'n1', 'cal']}
        self.Dd = {k: t(z['D_' + k]) for k in ['live', 'n0', 'n1', 'cal']}
        self.k0 = torch.tensor(noon_digit_roots(z['jd0']))
        self.k1 = torch.tensor(noon_digit_roots(z['jd0'] + 1))
        self.kcal = torch.tensor(noon_digit_roots(z['cal_noons']))
        zn0 = cp0_numerology(z['jd0'].astype(float)); zn1 = cp0_numerology(z['jd0'].astype(float) + 1)
        znc = cp0_numerology(z['cal_noons'])
        self.zn = {'n0': torch.tensor(zn0, dtype=torch.complex128), 'n1': torch.tensor(zn1, dtype=torch.complex128), 'cal': torch.tensor(znc, dtype=torch.complex128)}
        self.n = len(self.lst)
        self.mass = t(MASS); self.min_dist = t(MIN_DIST); self.mean_dist = t(MEAN_DIST)
        self.dom = t(DOMICILE); self.theta_b = t(THETA_BODY)


class PhasorParams(torch.nn.Module):
    def __init__(self, learn_offsets=False, geometry=True):
        super().__init__()
        m = canonical()
        a = m.params['astro']
        bm = a['body_multipliers']
        self.log_m = torch.nn.Parameter(torch.tensor([math.log(bm[b]) for b in BODIES], dtype=D64))
        self.log_A = torch.nn.Parameter(torch.tensor(math.log(a['A_astro']), dtype=D64))
        self.gamma = torch.nn.Parameter(torch.tensor(a['gamma'], dtype=D64))
        self.swing = torch.nn.Parameter(torch.tensor(math.radians(a['phase_swing_deg']), dtype=D64))
        self.dign = torch.nn.Parameter(torch.tensor(a['dignity_strength'], dtype=D64))
        self.log_eps = torch.nn.Parameter(torch.tensor(math.log(a['venus_radial_eps']), dtype=D64))
        self.beta_raw = torch.nn.Parameter(torch.tensor(math.atanh(m.beta / 0.999), dtype=D64))
        self.span_raw = torch.nn.Parameter(torch.tensor(math.log(m.radial_span_frac / (1 - m.radial_span_frac)), dtype=D64))
        self.offsets = torch.nn.Parameter(torch.zeros(NB, dtype=D64), requires_grad=learn_offsets)
        if not geometry:
            for p in [self.log_A, self.gamma, self.swing, self.dign, self.log_eps, self.beta_raw, self.span_raw]:
                p.requires_grad_(False)
        self.order = int(m.params['smoothstep_order'])

    def values(self):
        return dict(m=torch.exp(self.log_m), A=torch.exp(self.log_A), gamma=self.gamma, swing=self.swing,
                    dign=self.dign, eps=torch.exp(self.log_eps), beta=0.999 * torch.tanh(self.beta_raw),
                    span=torch.sigmoid(self.span_raw), offsets=self.offsets)

    def to_dict(self):
        v = self.values()
        f = lambda x: float(x.detach())
        return dict(body_multipliers={b: f(v['m'][i]) for i, b in enumerate(BODIES)},
                    A_astro=f(v['A']), gamma=f(v['gamma']), phase_swing_deg=math.degrees(f(v['swing'])),
                    dignity_strength=f(v['dign']), venus_radial_eps=f(v['eps']), beta=f(v['beta']),
                    radial_span_frac=f(v['span']), smoothstep_order=self.order,
                    phase_offsets_deg={b: math.degrees(f(v['offsets'][i])) for i, b in enumerate(BODIES)})


def astro_components(L, Dd, zn, v, data, venus_against=None):
    """Per-body astro vectors (N, NB) complex. zn = CP-0 numerology carrier at the same instant (for Venus),
    unless venus_against is given."""
    sigma0 = torch.sum(((data.mass / (data.mean_dist * AU_M)) / PHI_SUN_0) ** v['gamma'])
    md = data.mass / (Dd * AU_M)
    base_w = (v['A'] / sigma0) * ((md / PHI_SUN_0) ** v['gamma'])
    lon = L + v['offsets'][None, :]
    dignity = 1.0 + v['dign'] * torch.cos(lon - data.dom[None, :])
    w_eff = v['m'][None, :] * base_w * dignity
    delta = v['swing'] * torch.sin(lon - data.dom[None, :])
    ang = data.theta_b[None, :] + delta
    re = w_eff * torch.cos(ang); im = w_eff * torch.sin(ang)
    zc = zn if venus_against is None else venus_against
    r_num = torch.abs(zc)
    eps = torch.clamp(v['eps'], min=1e-9)
    env = r_num / torch.sqrt(r_num ** 2 + eps ** 2)
    mag = torch.minimum(w_eff[:, VENUS] * env, r_num)
    safe = r_num > 1e-12
    ux = torch.where(safe, zc.real / torch.clamp(r_num, min=1e-12), torch.zeros_like(r_num))
    uy = torch.where(safe, zc.imag / torch.clamp(r_num, min=1e-12), torch.zeros_like(r_num))
    dv = delta[:, VENUS]
    vre = -mag * (ux * torch.cos(dv) - uy * torch.sin(dv))
    vim = -mag * (ux * torch.sin(dv) + uy * torch.cos(dv))
    re = torch.cat([re[:, :VENUS], vre[:, None], re[:, VENUS + 1:]], 1)
    im = torch.cat([im[:, :VENUS], vim[:, None], im[:, VENUS + 1:]], 1)
    return torch.complex(re, im), sigma0


def upper_bound(v, data):
    sigma0 = torch.sum(((data.mass / (data.mean_dist * AU_M)) / PHI_SUN_0) ** v['gamma'])
    w_max = (v['A'] / sigma0) * (((data.mass / (data.min_dist * AU_M)) / PHI_SUN_0) ** v['gamma'])
    return torch.sum(v['m'] * w_max * (1.0 + v['dign']))


def map_peak(I, k, a_max, r6, beta, span, stats):
    mu_re, mu_im, sd_re, sd_im = stats
    zx = (I.real - mu_re) / torch.clamp(sd_re, min=1e-12)
    zy = (I.imag - mu_im) / torch.clamp(sd_im, min=1e-12)
    r_inner = r6 + a_max
    r_min = 1.0 - span * (1.0 - r_inner)
    r6_max = beta * (r6 - a_max)
    # class 6 disc
    rr2 = zx ** 2 + zy ** 2
    safe_rr2 = torch.clamp(rr2, min=1e-18)
    scale = torch.where(rr2 < 1e-18, torch.full_like(rr2, math.sqrt(0.5)),
                        torch.sqrt((1.0 - torch.exp(-0.5 * safe_rr2)) / safe_rr2))
    px6 = r6_max * scale * zx; py6 = r6_max * scale * zy
    # outer wedges: theta per sample
    theta = torch.zeros_like(zx)
    for kk, th in THETA_CLASS.items():
        theta = torch.where(k == kk, torch.full_like(theta, th), theta)
    ct = torch.cos(theta); st = torch.sin(theta)
    z_par = zx * ct + zy * st
    z_perp = -zx * st + zy * ct
    u_par = 0.5 * (1.0 + torch.tanh(C_TANH * z_par))
    u_perp = torch.tanh(C_TANH * z_perp)
    r_d = torch.sqrt(r_min ** 2 + u_par * (1.0 - r_min ** 2))
    safe_half = math.radians(22.5) - torch.asin(torch.clamp(a_max / r_d, max=0.9999))
    dtheta = beta * torch.clamp(safe_half, min=0.0) * u_perp
    ang = theta + dtheta
    pxo = r_d * torch.cos(ang); pyo = r_d * torch.sin(ang)
    is6 = k == 6
    return torch.complex(torch.where(is6, px6, pxo), torch.where(is6, py6, pyo))


def forward(params: PhasorParams, data: PhasorData, idx=None, return_parts=False):
    v = params.values()
    a_max = upper_bound(v, data)
    r6 = (1.0 + a_max) / 3.0
    # calibration on 1900-2030 Greenwich noons
    comp_cal, _ = astro_components(data.L['cal'], data.Dd['cal'], data.zn['cal'], v, data)
    I_cal = comp_cal.sum(1)
    stats = (I_cal.real.mean(), I_cal.imag.mean(), torch.clamp(I_cal.real.std(unbiased=False), min=1e-9),
             torch.clamp(I_cal.imag.std(unbiased=False), min=1e-9))
    sl = slice(None) if idx is None else idx
    lst = data.lst[sl]
    s = lst - torch.floor(lst)
    p = params.order
    sp = s ** p; omp = (1 - s) ** p
    h = sp / (sp + omp)
    peaks = []
    for key, kk in [('n0', data.k0), ('n1', data.k1)]:
        comp, _ = astro_components(data.L[key][sl], data.Dd[key][sl], data.zn[key][sl], v, data)
        peaks.append(map_peak(comp.sum(1), kk[sl], a_max, r6, v['beta'], v['span'], stats))
    z_num = (1 - h) * peaks[0] + h * peaks[1]
    comp_live, _ = astro_components(data.L['live'][sl], data.Dd['live'][sl], None, v, data, venus_against=z_num)
    z_astro = comp_live.sum(1)
    z = z_num + z_astro
    if return_parts:
        return z, dict(z_num=z_num, comp_live=comp_live, r6=r6, a_max=a_max)
    return z


def classify(z, r6):
    z = np.asarray(z)
    out = np.array([cpe.classify_point(complex(a), float(r6)) for a in z])
    return out
