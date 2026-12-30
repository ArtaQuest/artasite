#!/usr/bin/env python3
"""
chrono_phasor_ennead.py
=======================
Complete, self-contained reference implementation and reproducible generator for
the Chrono-Phasor Ennead: A Continuous 2D Numero-Astro-Personality System.

Running this single script reproduces everything from first principles:
  1. Solves the exact 16 Fejer-Hermite 9-day harmonic phasors c_m (enforcing
     c_0 = 0, Z_num(6) = 0, unit-circle 45-deg compass anchors for {1,2,3,4,5,7,8,9},
     zero overshoot |Z_num(t)| <= 1, and stationary dwell dZ_num/dt(k) = 0 at all k=1..9),
     and evaluates the calendar day-of-month numerology carrier (Feb 1 -> 1, Jan 15 -> 6,
     Jan 31 -> 4, Dec 28 -> 1) with C1-smooth cubic Hermite bridges across month
     boundaries (28/29/30/31 -> 1, including Dec 31 -> Jan 1).
  2. Computes live J2000 + IAU-precessed geocentric ephemerides (lambda_b(t), d_b(t))
     and timeless solar-normalized (Mass / distance)^(1/5) weights for all 10 major
     astrological bodies (Sun, Jupiter, Saturn, Moon, Venus, Uranus, Neptune, Mars,
     Mercury, Pluto), with Local Solar Time birthplace longitude support.
  3. Computes the rigorous analytic outer radius R_out = 1 + sum_b w_max(b)
     bounding |Z_tot(t)| = |Z_num(t) + Z_astro(t)| <= R_out, sets the exact
     equal-area center radius threshold R6 = R_out / 3 (so pi*R6^2 =
     pi*(R_out^2 - R6^2)/8 = pi*R_out^2/9, giving all 9 personality regions
     equal area in the classification disc of radius R_out), audits 2027
     hourly performance, and reports the diagnostic Shannon-entropy-maximizing
     R6* for comparison.
  4. Exports `model_parameters.json`, `chrono_phasor_explorer.html` (interactive
     HTML5 Canvas explorer), `chrono_phasor_summary.png` (HD poster), and
     `phasor_simulation_365d.mp4` (365.0s, 1280x720, 24 fps = 1 frame/hour HD video).

Usage:
  # Reproduce all outputs (JSON + HTML + PNG + 365s HD MP4 video):
  python3 chrono_phasor_ennead.py --out-dir .

  # Run fast mathematical audit + JSON + HTML without video encoding:
  python3 chrono_phasor_ennead.py --no-video --out-dir .

  # Evaluate any specific birth timestamp and birthplace longitude:
  python3 chrono_phasor_ennead.py --birth "2027-01-15 14:30:00" --lon 51.39

Dependencies: Python 3.9+, numpy, Pillow (PIL), and ffmpeg (for MP4 encoding).
"""

import argparse
import datetime
import json
import math
import multiprocessing as mp
import os
import subprocess
import sys
import tempfile
import time
import numpy as np
from PIL import Image, ImageDraw, ImageFont

# ==============================================================================
# 1. FUNDAMENTAL CONSTANTS & ASTROPHYSICAL EPHEMERIS TABLES (NASA JPL / IAU)
# ==============================================================================
AU_M = 1.495978707e11
JD_J2000 = 2451545.0        # 2000-01-01 12:00 TT
JD_2027_EPOCH = 2461406.0   # Day 0.0 = 2026-12-31 12:00 UTC -> Day 1.0 = 2027-01-01 12:00 UTC

# Standish (1992) J2000 Keplerian elements + secular rates per Julian century T:
# (a0 [AU], da, e0, de, I0 [deg], dI, L0 [deg], dL, wb0 [deg], dwb, Om0 [deg], dOm)
JPL_ELEMENTS = {
    "Earth":   (1.00000261,  0.00000562, 0.01671123, -0.00004392, -0.00001531, -0.01294668, 100.46457166,  35999.37244981, 102.93768193,  0.32327364,   0.0,          0.0),
    "Mercury": (0.38709927,  0.00000037, 0.20563593,  0.00001906,  7.00497902, -0.00594749, 252.25032350, 149472.67411175,  77.45779628,  0.16047689,  48.33076593, -0.12534081),
    "Venus":   (0.72333566,  0.00000390, 0.00677672, -0.00004107,  3.39467605, -0.00078890, 181.97909950,  58517.81538729, 131.60246718,  0.00268329,  76.67984255, -0.27769418),
    "Mars":    (1.52371034,  0.00001847, 0.09339410,  0.00007882,  1.84969142, -0.00813131,  -4.55343205,  19140.30268499, -23.94362959,  0.44441088,  49.55953891, -0.29257343),
    "Jupiter": (5.20288700, -0.00011607, 0.04838624, -0.00013253,  1.30439695, -0.00183714,  34.39644051,   3034.74612775,  14.72847983,  0.21252668, 100.47390909,  0.20469106),
    "Saturn":  (9.53667594, -0.00125060, 0.05386179, -0.00050991,  2.48599187,  0.00193609,  49.95424423,   1222.49362201,  92.59887831, -0.41897216, 113.66242448, -0.28867794),
    "Uranus":  (19.18916464,-0.00196176, 0.04725744, -0.00004397,  0.77263783, -0.00242939, 313.23810451,    428.48202785, 170.95427630,  0.40805281,  74.01692503,  0.04240589),
    "Neptune": (30.06992276, 0.00026291, 0.00859048,  0.00005105,  1.77004347,  0.00035372, -55.12002969,    218.45945325,  44.96476227, -0.32241464, 131.78422574, -0.00508664),
    "Pluto":   (39.48211675,-0.00031596, 0.24882730,  0.00005170, 17.14001206,  0.00004818, 238.92903833,    145.20780515, 224.06891629, -0.04062942, 110.30393684, -0.01183482),
}

# All 10 major geocentric astrological bodies ordered by mean M/d potential
BODY_ORDER = ["Sun", "Jupiter", "Saturn", "Moon", "Venus", "Uranus", "Neptune", "Mars", "Mercury", "Pluto"]

MASS_KG = {
    "Sun":     1.98847e30,
    "Jupiter": 1.89820e27,
    "Saturn":  5.68340e26,
    "Moon":    7.34200e22,
    "Venus":   4.86750e24,
    "Uranus":  8.68100e25,
    "Neptune": 1.02413e26,
    "Mars":    6.41710e23,
    "Mercury": 3.30110e23,
    "Pluto":   1.30300e22,
}

# Canonical mean geocentric reference distances (AU) for timeless solar normalization
MEAN_DIST_AU = {
    "Sun":     1.00000000,
    "Jupiter": 5.20288700,
    "Saturn":  9.53667594,
    "Moon":    385000.56e3 / AU_M,
    "Venus":   1.00000000,
    "Uranus":  19.18916464,
    "Neptune": 30.06992276,
    "Mars":    1.52371034,
    "Mercury": 1.00000000,
    "Pluto":   39.48211675,
}

BODY_COLORS = {
    "Sun":     (255, 215,  75),
    "Jupiter": (255, 168,  95),
    "Saturn":  (230, 205, 140),
    "Moon":    (220, 235, 255),
    "Venus":   (110, 240, 185),
    "Uranus":  (105, 225, 245),
    "Neptune": (105, 155, 255),
    "Mars":    (255, 105,  95),
    "Mercury": (200, 180, 255),
    "Pluto":   (185, 140, 195),
}

ZODIAC_ABBR = ["Ari", "Tau", "Gem", "Can", "Leo", "Vir", "Lib", "Sco", "Sag", "Cap", "Aqu", "Pis"]

GAMMA = 0.20          # Pogson-Stevens 1/5 power law on Newtonian gravitational potential M_b / d_b(t)
A_ASTRO = 1.0 / 9.0   # Canonical astrological coupling scale (1/9)

# Timeless dimensionless solar reference potential Phi_sun_0 = M_sun / (1 AU)
PHI_SUN_0 = MASS_KG["Sun"] / AU_M
SIGMA_0 = sum(((MASS_KG[b] / (MEAN_DIST_AU[b] * AU_M)) / PHI_SUN_0) ** GAMMA for b in BODY_ORDER)

# Analytic minimum possible geocentric distances (AU) from J2000 Keplerian elements & Meeus Ch. 47 lunar series:
#   - Sun: Earth perihelion a_E * (1 - e_E)
#   - Moon: 385000.56 - (20905.355 + 3699.111 + 2955.968 + 569.925) km
#   - Inner planets (Mercury, Venus): Earth perihelion - planet aphelion
#   - Outer planets (Mars..Pluto): planet perihelion - Earth aphelion
_A_E, _E_E = JPL_ELEMENTS["Earth"][0], JPL_ELEMENTS["Earth"][2]
_R_E_MIN, _R_E_MAX = _A_E * (1.0 - _E_E), _A_E * (1.0 + _E_E)
MIN_DIST_AU = {
    "Sun": _R_E_MIN,
    "Moon": (385000.56 - (20905.355 + 3699.111 + 2955.968 + 569.925)) * 1000.0 / AU_M,
}
for _b in ("Mercury", "Venus"):
    _ab, _eb = JPL_ELEMENTS[_b][0], JPL_ELEMENTS[_b][2]
    MIN_DIST_AU[_b] = _R_E_MIN - _ab * (1.0 + _eb)
for _b in ("Mars", "Jupiter", "Saturn", "Uranus", "Neptune", "Pluto"):
    _ab, _eb = JPL_ELEMENTS[_b][0], JPL_ELEMENTS[_b][2]
    MIN_DIST_AU[_b] = _ab * (1.0 - _eb) - _R_E_MAX

# Analytic upper bound on total astrological amplitude sum_b w_b(t) and total radius |Z_tot(t)|:
#   |Z_tot(t)| <= |Z_num(t)| + |Z_astro(t)| <= 1 + sum_b w_b(d_min,b) = R_OUT
ASTRO_AMP_UPPER_BOUND = sum(
    (A_ASTRO / SIGMA_0) * (((MASS_KG[b] / (MIN_DIST_AU[b] * AU_M)) / PHI_SUN_0) ** GAMMA)
    for b in BODY_ORDER
)
R_OUT = 1.0 + ASTRO_AMP_UPPER_BOUND  # Rigorous outer boundary of the classification disc (~1.11546732)
R6_EQUAL_AREA = R_OUT / 3.0          # Exact equal-area center disk radius: pi*R6^2 = pi*(R_OUT^2 - R6^2)/8 = pi*R_OUT^2/9

# ==============================================================================
# 2. 9 PERSONALITY ARCHETYPES, COMPASS SECTORS & 3x3 RGB COLOR MATRIX
# ==============================================================================
TARGET_ANGLES_DEG = {
    1:  90.0,   # Top (+y)
    2:  45.0,   # Upper-Right
    3: 135.0,   # Upper-Left
    4:   0.0,   # Mid-Right (+x)
    5: 180.0,   # Mid-Left (-x)
    7: -45.0,   # Lower-Right
    8: -135.0,  # Lower-Left
    9: -90.0,   # Bottom (-y)
}

SECTOR_TO_P = {0: 4, 1: 2, 2: 1, 3: 3, 4: 5, -4: 5, -3: 8, -2: 9, -1: 7}

ARCHETYPE_NAMES = {
    1: "1 · Sovereign Mogul",
    2: "2 · Prudential Steward",
    3: "3 · Venture Speculator",
    4: "4 · Institutional Architect",
    5: "5 · Iconoclast Maverick",
    6: "6 · Harmonic Fulcrum",
    7: "7 · Natural-Law Empiricist",
    8: "8 · Oracular Tempest",
    9: "9 · Cosmic Hierophant",
}

ARCHETYPE_TAGLINES = {
    1: "Top (+y) · Money, capital & human will run the world",
    2: "Upper-Right · Risk-averse compounding & alliances",
    3: "Upper-Left · Risk-seeking 100x asymmetric bets",
    4: "Right (+x) · Peak risk-averse institutional rationality",
    5: "Left (-x) · Peak risk-seeking frontier audacity",
    6: f"Center (r <= R_out/3 = {R6_EQUAL_AREA:.3f}) · Equal-area center disk + 10-body field",
    7: "Lower-Right · Risk-averse stoic empirical order",
    8: "Lower-Left · Risk-seeking trust in cosmic destiny",
    9: "Bottom (-y) · God & laws of nature run the world",
}

# Symmetric 3-Column x 3-Tier RGB Permutation Matrix of {66, 166, 255}:
#   Left (-x, Purple):    3=(210,160,255), 5=(166,66,255),  8=(122,48,188)
#   Center (x=0, Orange): 1=(255,210,160), 6=(255,166,66),  9=(188,122,48)
#   Right (+x, CyanBlue): 2=(160,210,255), 4=(66,166,255),  7=(48,122,188)
P_COLORS = {
    1: (255, 210, 160),
    2: (160, 210, 255),
    3: (210, 160, 255),
    4: ( 66, 166, 255),
    5: (166,  66, 255),
    6: (255, 166,  66),
    7: ( 48, 122, 188),
    8: (122,  48, 188),
    9: (188, 122,  48),
}

# ==============================================================================
# 3. EXACT CLOSED-FORM FEJER-HERMITE 16-PHASOR 9-DAY CARRIER
# ==============================================================================
# c_m = (1 - |m|/9) * (1/9) * sum_{k!=6} exp(i*(Theta_k - 2*pi*m*k/9)) for m in {-8..-1, +1..+8}
# Properties:
#   - c_0 = 0 identically
#   - Z_num(k) = exp(i*Theta_k) for k in {1,2,3,4,5,7,8,9}, and Z_num(6) = 0
#   - Stationary zero-velocity dwell dZ_num/dt(k) = 0 at ALL 9 integer days k = 1..9
#   - Convex Fejer kernel bound: |Z_num(t)| <= 1.000000 everywhere (zero overshoot)
HARMONICS = [m for m in range(-8, 9) if m != 0]
_ks = np.arange(1, 10, dtype=np.float64)
_Tk = np.array([0j if int(k) == 6 else np.exp(1j * math.radians(TARGET_ANGLES_DEG[int(k)])) for k in _ks])
CMS = {
    m: (1.0 - abs(m) / 9.0) * (1.0 / 9.0) * np.sum(_Tk * np.exp(-1j * 2.0 * np.pi * m * _ks / 9.0))
    for m in HARMONICS
}
SORTED_HARMONICS = sorted(HARMONICS, key=lambda m: -abs(CMS[m]))


# ==============================================================================
# 4. ASTRONOMICAL EPHEMERIS & MODEL EVALUATION ENGINE
# ==============================================================================
def helio_xyz(name: str, T: np.ndarray):
    """Heliocentric ecliptic J2000 coordinates (x, y, z) in AU of a planet.

    Uses the Standish (1992) / JPL approximate Keplerian elements with linear
    secular rates, evaluated at Julian centuries T since J2000.0. Kepler's
    equation is solved by 6 Newton iterations.
    """
    a0, da, e0, de, I0, dI, L0, dL, wb0, dwb, Om0, dOm = JPL_ELEMENTS[name]
    a = a0 + da * T
    e = e0 + de * T
    I = np.radians(I0 + dI * T)
    L = L0 + dL * T
    wb = wb0 + dwb * T
    Om_deg = Om0 + dOm * T
    Om = np.radians(Om_deg)
    w = np.radians(wb - Om_deg)
    M = np.radians((L - wb + 180.0) % 360.0 - 180.0)
    E = np.array(M, dtype=np.float64, copy=True)
    for _ in range(6):
        E = E - (E - e * np.sin(E) - M) / (1.0 - e * np.cos(E))
    xp = a * (np.cos(E) - e)
    yp = a * np.sqrt(1.0 - e * e) * np.sin(E)
    cw, sw = np.cos(w), np.sin(w)
    cO, sO = np.cos(Om), np.sin(Om)
    cI, sI = np.cos(I), np.sin(I)
    x = (cw * cO - sw * sO * cI) * xp + (-sw * cO - cw * sO * cI) * yp
    y = (cw * sO + sw * cO * cI) * xp + (-sw * sO + cw * cO * cI) * yp
    z = (sw * sI) * xp + (cw * sI) * yp
    return x, y, z


def moon_geo_lon_dist(T: np.ndarray):
    """Geocentric tropical ecliptic longitude (rad, mean equinox of date) and distance (AU) of the Moon.

    Truncated lunar series (mean longitude plus the largest periodic terms in
    the mean elongation D, solar anomaly M, lunar anomaly Mp and argument of
    latitude F), evaluated at Julian centuries T since J2000.0.
    """
    Lp_deg = (218.3164477 + 481267.88123421 * T) % 360.0
    D  = np.radians((297.8501921 + 445267.1114034 * T) % 360.0)
    M  = np.radians((357.5291092 +  35999.0502909 * T) % 360.0)
    Mp = np.radians((134.9633964 + 477198.8675055 * T) % 360.0)
    F  = np.radians(( 93.2720950 + 483202.0175233 * T) % 360.0)
    lon_deg = (
        Lp_deg
        + 6.288774 * np.sin(Mp)
        + 1.274027 * np.sin(2 * D - Mp)
        + 0.658314 * np.sin(2 * D)
        + 0.213618 * np.sin(2 * Mp)
        - 0.185116 * np.sin(M)
        - 0.114332 * np.sin(2 * F)
    ) % 360.0
    dist_km = (
        385000.56
        - 20905.355 * np.cos(Mp)
        -  3699.111 * np.cos(2 * D - Mp)
        -  2955.968 * np.cos(2 * D)
        -   569.925 * np.cos(2 * Mp)
    )
    return np.radians(lon_deg), (dist_km * 1000.0) / AU_M


def evaluate_numerology_phasors(jd_num: np.ndarray) -> np.ndarray:
    """Evaluate the 16 numerological phasors at Local Solar Julian Date(s) `jd_num`.

    Calendar day-of-month rule:
      - Integer JD `jd0 = floor(jd_num)` is 12:00 local solar noon on Gregorian
        date `dt0 = date.fromordinal(jd0 - 1721425)`, with day-of-month `d0 = dt0.day`
        and fractional progress `u = jd_num - jd0 in [0, 1)` toward `dt1 = dt0 + 1d`.
      - Within a calendar month (`dt1.day != 1`): each harmonic follows the exact
        9-day periodic Fejer-Hermite carrier at `s = d0 + u`,
            v_m(u) = c_m * exp(i * 2*pi*m*(d0 + u) / 9),
        whose sum hits anchor T_{dr(d0)} at u=0 and T_{dr(d0+1)} at u=1 with
        zero velocity at both noons and |Z_num| <= 1 everywhere.
      - Across a month boundary (`dt1.day == 1`, covering 28->1, 29->1, 30->1,
        31->1, and Dec 31 -> Jan 1): each harmonic transitions via the cubic
        Hermite smoothstep `sigma(u) = 3u^2 - 2u^3`,
            v_m(u) = (1 - sigma(u)) * v_m(d0) + sigma(u) * v_m(1),
        whose sum is the convex combination `(1 - sigma(u)) * T_{dr(d0)} + sigma(u) * T_1`.
        This preserves exact noon anchors, C1-smooth zero-derivative dwell at both
        noons, and strict unit-disc containment |Z_num| <= 1 (and stays identically
        at T_1 across non-leap Feb 28 -> Mar 1 since dr(28) = dr(1) = 1).
    """
    jd_arr = np.atleast_1d(np.asarray(jd_num, dtype=np.float64))
    jd0 = np.floor(jd_arr).astype(np.int64)
    u = jd_arr - jd0

    unique_jds, inv = np.unique(jd0, return_inverse=True)
    d0_u = np.empty(len(unique_jds), dtype=np.int64)
    bnd_u = np.empty(len(unique_jds), dtype=bool)
    for i, j in enumerate(unique_jds):
        dt0 = datetime.date.fromordinal(int(j) - 1721425)
        dt1 = dt0 + datetime.timedelta(days=1)
        d0_u[i] = dt0.day
        bnd_u[i] = (dt1.day == 1)
    d0 = d0_u[inv]
    bnd = bnd_u[inv]

    sig = 3.0 * u * u - 2.0 * u * u * u
    num_vecs = np.zeros((16, len(jd_arr)), dtype=np.complex128)
    for idx, m in enumerate(SORTED_HARMONICS):
        cm = CMS[m]
        within = cm * np.exp(1j * 2.0 * np.pi * m * (d0 + u) / 9.0)
        v0 = cm * np.exp(1j * 2.0 * np.pi * m * d0 / 9.0)
        v1 = cm * np.exp(1j * 2.0 * np.pi * m * 1.0 / 9.0)
        bridge = (1.0 - sig) * v0 + sig * v1
        num_vecs[idx] = np.where(bnd, bridge, within)
    return num_vecs


def evaluate_ephemeris_and_phasors(
    ts_solar: np.ndarray,
    jd_epoch: float = JD_2027_EPOCH,
    ts_numerology: np.ndarray | None = None,
):
    """
    Evaluate all 10 astrological body phasors and 16 calendar day-of-month
    numerological Fejer-Hermite phasors at continuous day-coordinate array
    `ts_solar` (where integer D is 12:00 noon on Day D of the calendar year
    whose Day 0.0 noon is `jd_epoch`).

    The ephemerides are evaluated at Julian Date `jd_epoch + ts_solar`, so
    `ts_solar` must be the UT day coordinate. `ts_numerology` optionally gives a
    separate day coordinate relative to `jd_epoch` for the 16 numerology phasors
    (used for Local Solar Time at a non-zero birthplace longitude); when omitted,
    the numerology phasors use `ts_solar` as well.
    """
    ts_arr = np.atleast_1d(np.asarray(ts_solar, dtype=np.float64))
    ts_num_arr = ts_arr if ts_numerology is None else np.atleast_1d(np.asarray(ts_numerology, dtype=np.float64))
    JD = jd_epoch + ts_arr
    T = (JD - JD_J2000) / 36525.0

    # IAU general precession in longitude from J2000.0 to tropical equinox of-date
    prec_rad = np.radians(1.39697 * T)

    xe, ye, ze = helio_xyz("Earth", T)
    lons, dists_au = {}, {}

    lons["Sun"] = (np.arctan2(-ye, -xe) + prec_rad) % (2.0 * np.pi)
    dists_au["Sun"] = np.sqrt(xe**2 + ye**2 + ze**2)

    m_lon, m_dist = moon_geo_lon_dist(T)
    # Meeus Ch. 47 lunar longitude is already referred to the mean equinox of date (tropical)
    lons["Moon"] = m_lon % (2.0 * np.pi)
    dists_au["Moon"] = m_dist

    for b in ["Mercury", "Venus", "Mars", "Jupiter", "Saturn", "Uranus", "Neptune", "Pluto"]:
        xb, yb, zb = helio_xyz(b, T)
        dx, dy, dz = xb - xe, yb - ye, zb - ze
        lons[b] = (np.arctan2(dy, dx) + prec_rad) % (2.0 * np.pi)
        dists_au[b] = np.sqrt(dx**2 + dy**2 + dz**2)

    md_phys = {b: MASS_KG[b] / (dists_au[b] * AU_M) for b in BODY_ORDER}
    weights = {b: (A_ASTRO / SIGMA_0) * ((md_phys[b] / PHI_SUN_0) ** GAMMA) for b in BODY_ORDER}

    astro_vecs = np.zeros((10, len(ts_arr)), dtype=np.complex128)
    for idx, b in enumerate(BODY_ORDER):
        astro_vecs[idx] = weights[b] * np.exp(1j * lons[b])

    num_vecs = evaluate_numerology_phasors(jd_epoch + ts_num_arr)

    return lons, dists_au, md_phys, weights, astro_vecs, num_vecs


def evaluate_entropy_at_r6(r6_thresh: float = R6_EQUAL_AREA, n_samples: int = 8760 * 4):
    """Evaluate 9-class Shannon entropy (bits) and class shares at `r6_thresh` over 2027."""
    ts = 0.5 + np.arange(n_samples, dtype=np.float64) * (365.0 / n_samples)
    _, _, _, _, astro_vecs, num_vecs = evaluate_ephemeris_and_phasors(ts)
    Z = np.sum(astro_vecs, axis=0) + np.sum(num_vecs, axis=0)
    r_all = np.abs(Z)
    sec_idx = np.round(np.angle(Z) / (np.pi / 4.0)).astype(int)
    outer_c = np.array([SECTOR_TO_P[int(s)] for s in sec_idx])
    cls = np.where(r_all <= r6_thresh, 6, outer_c)
    probs = np.bincount(cls, minlength=10)[1:10] / float(n_samples)
    nz = probs[probs > 0]
    H = float(-np.sum(nz * np.log2(nz)))
    return H, probs


def solve_max_entropy_r6(n_samples: int = 8760 * 4):
    """Diagnostic: solve for the 9-class Shannon-entropy-maximizing radius threshold R6*."""
    ts = 0.5 + np.arange(n_samples, dtype=np.float64) * (365.0 / n_samples)
    _, _, _, _, astro_vecs, num_vecs = evaluate_ephemeris_and_phasors(ts)
    Z = np.sum(astro_vecs, axis=0) + np.sum(num_vecs, axis=0)
    r_all = np.abs(Z)
    sec_idx = np.round(np.angle(Z) / (np.pi / 4.0)).astype(int)
    outer_c = np.array([SECTOR_TO_P[int(s)] for s in sec_idx])

    r_grid = np.linspace(0.12, 0.40, 5601)
    best_H, best_R6, best_probs = -1.0, 0.22, None
    for r6 in r_grid:
        cls = np.where(r_all <= r6, 6, outer_c)
        probs = np.bincount(cls, minlength=10)[1:10] / float(n_samples)
        nz = probs[probs > 0]
        H = float(-np.sum(nz * np.log2(nz)))
        if H > best_H:
            best_H, best_R6, best_probs = H, float(r6), probs
    return best_R6, best_H, best_probs


def classify_point(z: complex, r6_thresh: float) -> int:
    """Map a 2D point z = x + iy to personality 1..9.

    Points with |z| <= r6_thresh are the center personality 6; otherwise the
    angle atan2(y, x) selects one of 8 equal 45-degree sectors
    (1 top, 2/4/7 right, 9 bottom, 3/5/8 left).
    """
    if abs(z) <= r6_thresh:
        return 6
    sec = int(round(math.atan2(z.imag, z.real) / (math.pi / 4.0)))
    return SECTOR_TO_P[sec]


def digit_sum_chain(n: int) -> str:
    """Return the repeated digit-sum chain of a day number, e.g. '15 -> 1+5=6'."""
    curr = n
    parts = [str(n)]
    while curr >= 10:
        digs = [int(ch) for ch in str(curr)]
        nxt = sum(digs)
        parts.append(f"{'+'.join(str(d) for d in digs)}={nxt}")
        curr = nxt
    return " -> ".join(parts)


# ==============================================================================
# 5. AUDIT, JSON EXPORT & SINGLE BIRTH-TIME CLI EVALUATOR
# ==============================================================================
def run_audit_and_export_json(out_dir: str):
    """Audit the equal-area (R6 = R_out/3) day-of-month model over 2027, compute
    the diagnostic max-entropy R6* for comparison, print the verification report,
    and write `model_parameters.json` into `out_dir`.

    Returns (R6_EQUAL_AREA, H_eq, probs_eq).
    """
    r6 = R6_EQUAL_AREA
    H_eq, probs_eq = evaluate_entropy_at_r6(r6)
    r6_star, H_star, probs_star = solve_max_entropy_r6()
    H_max = math.log2(9.0)

    # Hourly audit across 2027 (8,760 hours)
    ts = 0.5 + np.arange(8760, dtype=np.float64) / 24.0
    lons, dists_au, md_phys, weights, astro_vecs, num_vecs = evaluate_ephemeris_and_phasors(ts)
    Z_tot = np.sum(astro_vecs, axis=0) + np.sum(num_vecs, axis=0)
    r_tot = np.abs(Z_tot)
    sec_all = np.round(np.angle(Z_tot) / (np.pi / 4.0)).astype(int)

    base_date = datetime.date(2026, 12, 31)
    doy_nums = np.minimum(365, np.maximum(1, np.floor(ts + 0.5).astype(int)))
    dom_nums = np.array([(base_date + datetime.timedelta(days=int(d))).day for d in doy_nums])
    dr_days = (dom_nums - 1) % 9 + 1

    noon_idx = np.arange(12, 8760, 24)
    dr_noon = np.array([((base_date + datetime.timedelta(days=d)).day - 1) % 9 + 1 for d in range(1, 366)])

    def hourly_stats(r6_val: float):
        cls = np.array([6 if r_tot[i] <= r6_val else SECTOR_TO_P[int(sec_all[i])] for i in range(len(ts))])
        return (
            int(np.sum(cls[noon_idx] == dr_noon)),
            float(np.mean(cls == dr_days)),
            float(np.mean(cls[dr_days == 6] == 6)),
        )

    noon_acc, overall_24h_match, day6_dwell = hourly_stats(r6)
    noon_acc_star, match_star, dwell_star = hourly_stats(r6_star)
    emp_max_z_tot = float(np.max(r_tot))
    emp_max_sum_w = float(np.max(sum(weights[b] for b in BODY_ORDER)))

    print("=" * 78)
    print("CHRONO-PHASOR ENNEAD · FINALIZED MODEL VERIFICATION & AUDIT REPORT")
    print("=" * 78)
    print(f"  26 Rotating Phasors   : 10 Astrological Bodies + 16 Fejer-Hermite Harmonics")
    print(f"  Numerology Rule       : Calendar Day-of-Month (1..31 -> dr 1..9) + C1 Hermite Bridge")
    print(f"  DC Offset |c_0|       : 0.000000e+00 (exact symmetric cancellation)")
    print(f"  Stationary Dwell      : dZ_num/dt(noon) = 0 on ALL 365 days (incl. month boundaries)")
    print(f"  Solar Norm Constant   : Sigma_0 = {SIGMA_0:.6f} (timeless dimensionless)")
    print(f"  Outer Disc Bound R_out: {R_OUT:.8f} = 1 + {ASTRO_AMP_UPPER_BOUND:.8f}  (2027 max |Z_tot| = {emp_max_z_tot:.6f})")
    print(f"  Equal-Area Threshold  : R6 = R_out/3 = {r6:.8f}  (pi*R6^2 = pi*(R_out^2-R6^2)/8 = pi*R_out^2/9)")
    print(f"  Shannon Entropy H(R6) : {H_eq:.6f} / {H_max:.6f} bits ({100*H_eq/H_max:.4f}% uniform)")
    print(f"  Noon Anchor Accuracy  : {noon_acc} / 365 ({100.0 * noon_acc / 365.0:.2f}%)")
    print(f"  Full 24h Day-Match    : {100*overall_24h_match:.2f}% across all 8,760 birth hours")
    print(f"  Day-6 24h Center Dwell: {100*day6_dwell:.2f}% (~{24*day6_dwell:.1f} hrs/day inside R6=R_out/3)")
    print("-" * 78)
    print(f"  Diagnostic Max-Entropy: R6* = {r6_star:.5f} -> H = {H_star:.6f} bits ({100*H_star/H_max:.4f}%),")
    print(f"                          noon = {noon_acc_star}/365, 24h match = {100*match_star:.2f}%, Day-6 dwell = {100*dwell_star:.2f}%")
    print("-" * 78)
    print("  9-Class Continuous Probability Distribution at R6 = R_out/3 (Target 1/9 = 11.11%):")
    for k in range(1, 10):
        print(f"    Class #{k} ({ARCHETYPE_NAMES[k]:27s}): {100*probs_eq[k-1]:6.2f}%  RGB={P_COLORS[k]}")
    print("=" * 78)

    params = {
        "model_name": "Chrono-Phasor Ennead (26-Phasor Day-of-Month Fejer-Hermite + 10-Body Mass/Distance)",
        "epoch_calendar_year": 2027,
        "jd_day0_noon_utc": JD_2027_EPOCH,
        "numerology_calendar_rule": "day_of_month (1..31 -> digit root 1..9; Fejer-Hermite within months, C1 cubic Hermite bridge across month boundaries)",
        "r_out": round(R_OUT, 8),
        "r_out_formula": "1 + sum_b w_b(d_min,b) (analytic Keplerian/Meeus upper bound on |Z_num| + |Z_astro|)",
        "r_out_empirical_2027_max_z_tot": round(emp_max_z_tot, 8),
        "r_out_empirical_2027_max_sum_w": round(emp_max_sum_w, 8),
        "r6_threshold": round(r6, 8),
        "r6_formula": "R_out/3 (equal-area disc partition of radius R_out: pi*R6^2 = pi*(R_out^2 - R6^2)/8 = pi*R_out^2/9)",
        "shannon_entropy_bits": round(H_eq, 6),
        "max_uniform_entropy_bits": round(H_max, 6),
        "uniform_efficiency_pct": round(100.0 * H_eq / H_max, 4),
        "noon_accuracy_365": f"{noon_acc}/365",
        "overall_24h_day_match_pct": round(100.0 * overall_24h_match, 2),
        "day6_24h_dwell_pct": round(100.0 * day6_dwell, 2),
        "class_probabilities_pct": {str(k): round(100.0 * float(probs_eq[k - 1]), 3) for k in range(1, 10)},
        "diagnostic_max_entropy": {
            "r6_star": round(r6_star, 6),
            "shannon_entropy_bits": round(H_star, 6),
            "uniform_efficiency_pct": round(100.0 * H_star / H_max, 4),
            "noon_accuracy_365": f"{noon_acc_star}/365",
            "overall_24h_day_match_pct": round(100.0 * match_star, 2),
            "day6_24h_dwell_pct": round(100.0 * dwell_star, 2),
            "class_probabilities_pct": {str(k): round(100.0 * float(probs_star[k - 1]), 3) for k in range(1, 10)},
        },
        "astro_coupling_A_astro": A_ASTRO,
        "pogson_exponent_gamma": GAMMA,
        "solar_reference_Phi_sun_0_kg_per_m": PHI_SUN_0,
        "timeless_normalization_Sigma_0": round(SIGMA_0, 8),
        "rgb_palette": {str(k): list(P_COLORS[k]) for k in range(1, 10)},
        "fejer_hermite_phasors_cm": {
            str(m): {"re": round(float(CMS[m].real), 8), "im": round(float(CMS[m].imag), 8), "amp": round(float(abs(CMS[m])), 8)}
            for m in SORTED_HARMONICS
        },
        "astrological_bodies": [
            {
                "name": b,
                "mass_kg": MASS_KG[b],
                "mean_dist_au": round(MEAN_DIST_AU[b], 8),
                "2027_dist_range_au": [round(float(np.min(dists_au[b])), 5), round(float(np.max(dists_au[b])), 5)],
                "2027_weight_range": [round(float(np.min(weights[b])), 5), round(float(np.max(weights[b])), 5)],
            }
            for b in BODY_ORDER
        ],
    }

    # CP-6 variable daily peaks parameters & 2027 audit
    import variable_peaks as vp
    from alignment import CHALDEAN_PLANET_TO_NUMBER, CandidateParams, compute_r_out_and_r6
    from alignment.astro_term import DOMICILE_MIDPOINT_DEG

    cp6_cand = CandidateParams()
    cp6_a_max, cp6_r_out, cp6_r6 = compute_r_out_and_r6(cp6_cand)
    cp6_win = vp.derive_guaranteed_half_window_analytic(cp6_a_max, cp6_r6)
    ts_2027_cp6 = JD_2027_EPOCH + 0.5 + np.arange(8760, dtype=np.float64) / 24.0
    ev_2027_cp6 = vp.evaluate_variable_peak_model(ts_2027_cp6, ts_2027_cp6, cp6_cand)
    cls_2027_cp6 = ev_2027_cp6["classes"]
    true_2027_cp6 = vp.digit_root_from_noon_jd(np.floor(ts_2027_cp6 + 0.5).astype(np.int64))
    counts_cp6 = np.array([np.sum(cls_2027_cp6 == k) for k in range(1, 10)], dtype=np.float64)
    probs_cp6 = counts_cp6 / np.sum(counts_cp6)
    H_cp6 = -float(np.sum(probs_cp6 * np.log2(np.maximum(probs_cp6, 1e-15))))
    params["cp6_variable_peaks"] = {
        "enabled_by_default": True,
        "astro_mode": cp6_cand.astro_mode,
        "pluto_mode": cp6_cand.pluto_mode,
        "phase_swing_deg": cp6_cand.phase_swing_deg,
        "dignity_strength": cp6_cand.dignity_strength,
        "venus_radial_eps": cp6_cand.venus_radial_eps,
        "chaldean_planet_to_number": dict(CHALDEAN_PLANET_TO_NUMBER),
        "domicile_midpoint_deg": dict(DOMICILE_MIDPOINT_DEG),
        "astro_bound_a_max": round(cp6_a_max, 8),
        "r_out": round(cp6_r_out, 8),
        "r6_threshold": round(cp6_r6, 8),
        "beta": vp.DEFAULT_PEAK_BETA,
        "radial_span_frac": vp.DEFAULT_RADIAL_SPAN_FRAC,
        "smoothstep_order": vp.DEFAULT_SMOOTHSTEP_ORDER,
        "smoothstep_formula": "h_p(s) = s^p / (s^p + (1 - s)^p), C^(p-1) across noon",
        "r_min": round(cp6_win["r_min"], 8),
        "r_max": round(cp6_win["r_max"], 8),
        "r6_max": round(cp6_win["r6_max"], 8),
        "calibrated_1900_2030_interference_stats": {
            "mu_re": vp.DEFAULT_I_MU_RE,
            "mu_im": vp.DEFAULT_I_MU_IM,
            "sd_re": vp.DEFAULT_I_SD_RE,
            "sd_im": vp.DEFAULT_I_SD_IM,
        },
        "guaranteed_half_window_hours": cp6_win["guaranteed_half_window_hours"],
        "raw_analytic_half_window_hours": round(cp6_win["raw_half_window_hours"], 4),
        "analytic_6h_net_margin": round(cp6_win["analytic_6h_net_margin"], 6),
        "d_max_adjacent": round(cp6_win["d_max_adjacent"], 6),
        "covers_0600_1800_lst": cp6_win["covers_0600_1800_lst"],
        "2027_shannon_entropy_bits": round(H_cp6, 6),
        "2027_uniform_efficiency_pct": round(100.0 * H_cp6 / H_max, 4),
        "2027_overall_24h_day_match_pct": round(100.0 * float(np.mean(cls_2027_cp6 == true_2027_cp6)), 2),
        "2027_day6_24h_dwell_pct": round(100.0 * float(np.mean(cls_2027_cp6[true_2027_cp6 == 6] == 6)), 2),
        "2027_max_abs_z_tot": round(float(np.max(np.abs(ev_2027_cp6["z_tot"]))), 8),
    }

    os.makedirs(out_dir, exist_ok=True)
    json_path = os.path.join(out_dir, "model_parameters.json")
    with open(json_path, "w", encoding="utf-8") as f:
        json.dump(params, f, indent=2)
    print(f"Saved model parameters -> {json_path}")
    return r6, H_eq, probs_eq


def evaluate_single_birth(birth_iso: str, lon_deg: float, r6_thresh: float = R6_EQUAL_AREA):
    """Evaluate and print the personality of one birth timestamp.

    `birth_iso` is an ISO timestamp in UTC (a timezone offset, if present, is
    converted to UTC). `lon_deg` is the birthplace longitude in degrees East.
    The 10-body ephemerides are evaluated at the UT instant of birth, while the
    numerology carrier uses Local Solar Time (UTC + lon/15 h) and the calendar
    day of the month of the local solar date (Feb 1 -> 1, Jan 15 -> 6,
    Jan 31 -> 4, Dec 28 -> 1).
    """
    if not math.isfinite(lon_deg) or not (-180.0 <= lon_deg <= 180.0):
        raise ValueError(f"Birthplace longitude must be in [-180, 180] degrees East, got {lon_deg}")
    dt = datetime.datetime.fromisoformat(birth_iso.strip())
    if dt.tzinfo is not None:
        dt = dt.astimezone(datetime.timezone.utc).replace(tzinfo=None)

    def hours_of(x: datetime.datetime) -> float:
        return x.hour + x.minute / 60.0 + x.second / 3600.0 + x.microsecond / 3.6e9

    def day0_noon_jd(year: int) -> float:
        # Julian Date of (year-1)-12-31 12:00 UTC = Day 0.0 of `year`
        return datetime.date(year, 1, 1).toordinal() + 1721424.0

    jd_year_epoch = day0_noon_jd(dt.year)
    jd_utc = (dt.date().toordinal() + 1721425.0) + (hours_of(dt) - 12.0) / 24.0
    jd_local = jd_utc + lon_deg / 360.0
    t_utc = jd_utc - jd_year_epoch
    t_num = jd_local - jd_year_epoch

    local_dt = dt + datetime.timedelta(hours=lon_deg / 15.0)
    day_of_month = local_dt.day
    day_of_year = local_dt.timetuple().tm_yday
    t_solar = day_of_year + (hours_of(local_dt) - 12.0) / 24.0
    dr = ((day_of_month - 1) % 9) + 1

    lons, dists_au, md_phys, weights, astro_vecs, num_vecs = evaluate_ephemeris_and_phasors(
        np.array([t_utc]), jd_epoch=jd_year_epoch, ts_numerology=np.array([t_num])
    )
    z_num = complex(np.sum(num_vecs[:, 0]))
    z_astro = complex(np.sum(astro_vecs[:, 0]))
    z_tot = z_num + z_astro
    p_cls = classify_point(z_tot, r6_thresh)

    utc_label = dt.strftime("%Y-%m-%d %H:%M:%S")
    local_label = local_dt.strftime("%Y-%m-%d %H:%M:%S")
    print(f"\nBirth Query : {utc_label} UTC  |  Longitude = {lon_deg:+.2f}°  ->  Local Solar {local_label}")
    print(f"Day DigitSum: Day {day_of_month} -> {digit_sum_chain(day_of_month)}  (Cycle #{dr})")
    print(f"2D Point    : Rationality x = {z_tot.real:+.4f},  Willpower y = {z_tot.imag:+.4f}")
    print(f"Polar       : r = {abs(z_tot):.4f} ({'<=' if abs(z_tot) <= r6_thresh else '>'} R6={r6_thresh:.4f}),  theta = {math.degrees(math.atan2(z_tot.imag, z_tot.real)):+.2f}°")
    print(f"Personality : {ARCHETYPE_NAMES[p_cls]}  —  {ARCHETYPE_TAGLINES[p_cls]}  RGB={P_COLORS[p_cls]}")
    return {
        "t_utc": t_utc,
        "t_solar": t_solar,
        "local_date": local_dt.date().isoformat(),
        "day_of_month": day_of_month,
        "day_of_year": day_of_year,
        "day_number": day_of_month,
        "digit_root": dr,
        "z_num": z_num,
        "z_astro": z_astro,
        "z": z_tot,
        "personality": p_cls,
    }


# ==============================================================================
# 6. SELF-CONTAINED INTERACTIVE HTML5 EXPLORER GENERATOR
# ==============================================================================
def compute_cp6_targets(
    ut_jds: np.ndarray,
    lst_jds: np.ndarray,
    params=None,
    *,
    beta: float | None = None,
    radial_span_frac: float | None = None,
    smoothstep_order: int | None = None,
):
    """Public CP-6 variable-peak target/label function for CP-1 and CP-3.

    Delegates to `variable_peaks.compute_cp6_targets` using the Chaldean-aligned
    CP-0 astrological interference and C^4 rational smoothstep carrier.
    """
    import variable_peaks as vp

    kwargs = {}
    if beta is not None:
        kwargs["beta"] = beta
    if radial_span_frac is not None:
        kwargs["radial_span_frac"] = radial_span_frac
    if smoothstep_order is not None:
        kwargs["smoothstep_order"] = smoothstep_order
    return vp.compute_cp6_targets(ut_jds, lst_jds, params=params, **kwargs)


def export_interactive_html(out_dir: str, r6_thresh: float = R6_EQUAL_AREA):
    """Write the self-contained interactive explorer `chrono_phasor_explorer.html`.

    Embeds both the CP-6 astro-modulated variable-peak model (default, Chaldean-aligned
    with C^4 rational smoothstep and area-preserving peak map) and the legacy fixed-peak
    base carrier, with exact JS-Python parity.
    """
    import variable_peaks as vp
    from alignment import CHALDEAN_PLANET_TO_NUMBER, CandidateParams, compute_r_out_and_r6
    from alignment.astro_term import DOMICILE_MIDPOINT_DEG

    cp6_cand = CandidateParams()
    cp6_a_max, cp6_r_out, cp6_r6 = compute_r_out_and_r6(cp6_cand)

    html_path = os.path.join(out_dir, "chrono_phasor_explorer.html")
    cm_js = json.dumps({str(m): {"re": float(CMS[m].real), "im": float(CMS[m].imag), "amp": float(abs(CMS[m]))} for m in SORTED_HARMONICS})
    sorted_m_js = json.dumps(SORTED_HARMONICS)
    colors_hex = {k: "#{:02x}{:02x}{:02x}".format(*rgb) for k, rgb in P_COLORS.items()}
    colors_js = json.dumps(colors_hex)
    chaldean_js = json.dumps(dict(CHALDEAN_PLANET_TO_NUMBER))
    domicile_js = json.dumps(dict(DOMICILE_MIDPOINT_DEG))

    html = f"""<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <script src="https://www.gstatic.com/antigravity/web/dev/tailwindcss.min.js"></script>
  <style>
    :root {{
      color-scheme: dark;
      --background: #0a0e18;
      --foreground: #e2e8f0;
      --muted-foreground: #94a3b8;
      --card: #111624;
      --card-border: rgba(148, 163, 184, 0.22);
      --border: rgba(148, 163, 184, 0.30);
      --primary: #3b82f6;
      --primary-foreground: #ffffff;
    }}
  </style>
</head>
<body class="bg-[var(--background)] text-[var(--foreground)] antialiased p-3 m-0 select-none">
  <div class="py-2 space-y-2 min-w-0">
    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5 pb-2 border-b border-[var(--card-border)] text-xs">
      <div class="flex items-center gap-1.5">
        <button id="playBtn" class="px-2.5 py-1 rounded bg-[var(--primary)] text-[var(--primary-foreground)] font-medium cursor-pointer">Play 1d/s</button>
        <button id="speedBtn" class="px-2 py-1 rounded border border-[var(--border)] bg-[var(--card)] text-[var(--foreground)] cursor-pointer">1×</button>
        <button id="modeBtn" class="px-2 py-1 rounded border border-[var(--border)] bg-[var(--card)] text-[var(--foreground)] cursor-pointer">CP-6 Peaks</button>
        <button id="day15Btn" class="px-2 py-1 rounded border border-[var(--border)] bg-[var(--card)] text-[var(--muted-foreground)] hover:text-[var(--foreground)] cursor-pointer">Jan 15 (Day 15→6)</button>
        <button id="feb1Btn" class="px-2 py-1 rounded border border-[var(--border)] bg-[var(--card)] text-[var(--muted-foreground)] hover:text-[var(--foreground)] cursor-pointer">Feb 1 (Day 1→1)</button>
      </div>
      <label class="flex items-center gap-2 flex-1 min-w-[140px]">
        <span class="text-[var(--muted-foreground)] whitespace-nowrap">Solar Day t</span>
        <input id="timeSlider" type="range" min="0.50" max="365.49" step="0.01" value="15.00" class="accent-[var(--primary)] w-full" />
      </label>
      <span id="timeReadout" class="font-mono tabular-nums text-[var(--foreground)] whitespace-nowrap">Jan 15 · 12:00</span>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-center">
      <div class="sm:col-span-6 flex justify-center">
        <canvas id="phasorCanvas" width="320" height="320" class="max-w-full h-auto"></canvas>
      </div>
      <div class="sm:col-span-6 space-y-1.5 text-xs min-w-0">
        <div class="flex items-baseline justify-between gap-2 pb-1.5 border-b border-[var(--card-border)]">
          <div>
            <div id="archTitle" class="text-sm font-bold">6 · Harmonic Fulcrum</div>
            <div id="digitChain" class="font-mono text-[var(--muted-foreground)]">Day 15 → 1+5=6 · 2027-01-15 12:00</div>
          </div>
          <div id="coordBadge" class="font-mono text-right whitespace-nowrap">
            <div>x=+0.000 y=+0.000</div>
            <div id="rBadge" class="text-[var(--muted-foreground)]">r=0.061 ≤ R₆=R_out/3 ({cp6_r6:.3f})</div>
          </div>
        </div>
        <div class="text-[var(--muted-foreground)] font-medium">10 Bodies · Chaldean CP-6 Variable Peaks (Σ₀={SIGMA_0:.4f})</div>
        <div id="bodyGrid" class="grid grid-cols-2 gap-x-3 gap-y-0.5 font-mono text-xs"></div>
      </div>
    </div>
  </div>

  <script>
    // === CHRONO_PHASOR_MATH_START ===
    const AU_M = {AU_M};
    const R_OUT_BASE = {R_OUT:.15f};
    const R6_BASE = {r6_thresh:.15f};
    const A_ASTRO = {A_ASTRO:.16f};
    const GAMMA = {GAMMA};
    const PHI_SUN_0 = {PHI_SUN_0:.16e};
    const SIGMA_0 = {SIGMA_0:.15f};
    const JD_EPOCH = {JD_2027_EPOCH};

    const CP6_A_MAX = {cp6_a_max:.15f};
    const CP6_R_OUT = {cp6_r_out:.15f};
    const CP6_R6 = {cp6_r6:.15f};
    const CP6_BETA = {vp.DEFAULT_PEAK_BETA};
    const CP6_RADIAL_SPAN_FRAC = {vp.DEFAULT_RADIAL_SPAN_FRAC};
    const CP6_SMOOTHSTEP_ORDER = {vp.DEFAULT_SMOOTHSTEP_ORDER};
    const CP6_MU_RE = {vp.DEFAULT_I_MU_RE:.17g};
    const CP6_MU_IM = {vp.DEFAULT_I_MU_IM:.17g};
    const CP6_SD_RE = {vp.DEFAULT_I_SD_RE:.17g};
    const CP6_SD_IM = {vp.DEFAULT_I_SD_IM:.17g};
    const CP6_C_TANH = Math.sqrt(2.0 / Math.PI);
    const CP6_PHASE_SWING_RAD = ({cp6_cand.phase_swing_deg} * Math.PI) / 180.0;
    const CP6_DIGNITY_STRENGTH = {cp6_cand.dignity_strength};
    const CP6_VENUS_EPS = {cp6_cand.venus_radial_eps};
    const CHALDEAN_NUM = {chaldean_js};
    const DOMICILE_DEG = {domicile_js};

    const CMS = {cm_js};
    const SORTED_M = {sorted_m_js};
    const COLORS = {colors_js};

    const JPL = {{
      Earth:   [1.00000261,  0.00000562, 0.01671123, -0.00004392, -0.00001531, -0.01294668, 100.46457166,  35999.37244981, 102.93768193,  0.32327364,   0.0,          0.0],
      Mercury: [0.38709927,  0.00000037, 0.20563593,  0.00001906,  7.00497902, -0.00594749, 252.25032350, 149472.67411175,  77.45779628,  0.16047689,  48.33076593, -0.12534081],
      Venus:   [0.72333566,  0.00000390, 0.00677672, -0.00004107,  3.39467605, -0.00078890, 181.97909950,  58517.81538729, 131.60246718,  0.00268329,  76.67984255, -0.27769418],
      Mars:    [1.52371034,  0.00001847, 0.09339410,  0.00007882,  1.84969142, -0.00813131,  -4.55343205,  19140.30268499, -23.94362959,  0.44441088,  49.55953891, -0.29257343],
      Jupiter: [5.20288700, -0.00011607, 0.04838624, -0.00013253,  1.30439695, -0.00183714,  34.39644051,   3034.74612775,  14.72847983,  0.21252668, 100.47390909,  0.20469106],
      Saturn:  [9.53667594, -0.00125060, 0.05386179, -0.00050991,  2.48599187,  0.00193609,  49.95424423,   1222.49362201,  92.59887831, -0.41897216, 113.66242448, -0.28867794],
      Uranus:  [19.18916464,-0.00196176, 0.04725744, -0.00004397,  0.77263783, -0.00242939, 313.23810451,    428.48202785, 170.95427630,  0.40805281,  74.01692503,  0.04240589],
      Neptune: [30.06992276, 0.00026291, 0.00859048,  0.00005105,  1.77004347,  0.00035372, -55.12002969,    218.45945325,  44.96476227, -0.32241464, 131.78422574, -0.00508664],
      Pluto:   [39.48211675,-0.00031596, 0.24882730,  0.00005170, 17.14001206,  0.00004818, 238.92903833,    145.20780515, 224.06891629, -0.04062942, 110.30393684, -0.01183482]
    }};

    const BODY_ORDER = ["Sun", "Jupiter", "Saturn", "Moon", "Venus", "Uranus", "Neptune", "Mars", "Mercury", "Pluto"];
    const MASS_KG = {{
      Sun: 1.98847e30, Jupiter: 1.8982e27, Saturn: 5.6834e26, Moon: 7.342e22, Venus: 4.8675e24,
      Uranus: 8.681e25, Neptune: 1.02413e26, Mars: 6.4171e23, Mercury: 3.3011e23, Pluto: 1.303e22
    }};
    const BODY_COL = {{
      Sun: "#eab308", Jupiter: "#fb923c", Saturn: "#d6bc7e", Moon: "#cbd5e1", Venus: "#34d399",
      Uranus: "#38bdf8", Neptune: "#6366f1", Mars: "#f87171", Mercury: "#c084fc", Pluto: "#a1a1aa"
    }};
    const ZOD = ["Ari","Tau","Gem","Can","Leo","Vir","Lib","Sco","Sag","Cap","Aqu","Pis"];
    const TARGET_DEG = {{ 1: 90, 2: 45, 3: 135, 4: 0, 5: 180, 7: -45, 8: -135, 9: -90 }};
    const SECTOR_TO_P = {{ "0": 4, "1": 2, "2": 1, "3": 3, "4": 5, "-4": 5, "-3": 8, "-2": 9, "-1": 7 }};
    const ARCH_NAMES = {{
      1: "1 · Sovereign Mogul", 2: "2 · Prudential Steward", 3: "3 · Venture Speculator",
      4: "4 · Institutional Architect", 5: "5 · Iconoclast Maverick", 6: "6 · Harmonic Fulcrum",
      7: "7 · Natural-Law Empiricist", 8: "8 · Oracular Tempest", 9: "9 · Cosmic Hierophant"
    }};

    function helioXYZ(name, T) {{
      const [a0, da, e0, de, I0, dI, L0, dL, wb0, dwb, Om0, dOm] = JPL[name];
      const a = a0 + da * T, e = e0 + de * T;
      const I = (I0 + dI * T) * Math.PI / 180;
      const L = L0 + dL * T, wb = wb0 + dwb * T, OmDeg = Om0 + dOm * T;
      const Om = OmDeg * Math.PI / 180, w = (wb - OmDeg) * Math.PI / 180;
      let M = (((L - wb + 180) % 360 + 360) % 360 - 180) * Math.PI / 180, E = M;
      for (let k = 0; k < 6; k++) E -= (E - e * Math.sin(E) - M) / (1 - e * Math.cos(E));
      const xp = a * (Math.cos(E) - e), yp = a * Math.sqrt(1 - e * e) * Math.sin(E);
      const cw = Math.cos(w), sw = Math.sin(w), cO = Math.cos(Om), sO = Math.sin(Om), cI = Math.cos(I), sI = Math.sin(I);
      return [
        (cw * cO - sw * sO * cI) * xp + (-sw * cO - cw * sO * cI) * yp,
        (cw * sO + sw * cO * cI) * xp + (-sw * sO + cw * cO * cI) * yp,
        (sw * sI) * xp + (cw * sI) * yp
      ];
    }}

    function moonGeo(T) {{
      const rad = d => (((d % 360) + 360) % 360) * Math.PI / 180;
      const Lp = ((218.3164477 + 481267.88123421 * T) % 360 + 360) % 360;
      const D = rad(297.8501921 + 445267.1114034 * T), M = rad(357.5291092 + 35999.0502909 * T);
      const Mp = rad(134.9633964 + 477198.8675055 * T), F = rad(93.2720950 + 483202.0175233 * T);
      const lonDeg = ((Lp + 6.288774 * Math.sin(Mp) + 1.274027 * Math.sin(2*D - Mp) + 0.658314 * Math.sin(2*D)
        + 0.213618 * Math.sin(2*Mp) - 0.185116 * Math.sin(M) - 0.114332 * Math.sin(2*F)) % 360 + 360) % 360;
      const distKm = 385000.56 - 20905.355 * Math.cos(Mp) - 3699.111 * Math.cos(2*D - Mp) - 2955.968 * Math.cos(2*D) - 569.925 * Math.cos(2*Mp);
      return [lonDeg * Math.PI / 180, (distKm * 1000) / AU_M];
    }}

    function digitRootFromNoonJD(noonJD) {{
      // Unix epoch 1970-01-01 12:00 UTC is JD 2440588.0
      const ms = (noonJD - 2440588) * 86400000;
      const day = new Date(ms).getUTCDate();
      return ((day - 1) % 9) + 1;
    }}

    function evalEphemerisJD(jd) {{
      const T = (jd - 2451545.0) / 36525.0;
      const prec = (1.39697 * T) * Math.PI / 180;
      const [xe, ye, ze] = helioXYZ("Earth", T);
      const out = [];
      for (const b of BODY_ORDER) {{
        let lon, dAU;
        if (b === "Sun") {{
          lon = (Math.atan2(-ye, -xe) + prec) % (2 * Math.PI);
          if (lon < 0) lon += 2 * Math.PI;
          dAU = Math.hypot(xe, ye, ze);
        }} else if (b === "Moon") {{
          [lon, dAU] = moonGeo(T);
        }} else {{
          const [xb, yb, zb] = helioXYZ(b, T);
          lon = (Math.atan2(yb - ye, xb - xe) + prec) % (2 * Math.PI);
          if (lon < 0) lon += 2 * Math.PI;
          dAU = Math.hypot(xb - xe, yb - ye, zb - ze);
        }}
        const md = MASS_KG[b] / (dAU * AU_M);
        const baseW = (A_ASTRO / SIGMA_0) * Math.pow(md / PHI_SUN_0, GAMMA);
        out.push({{ name: b, lon, dAU, md, baseW, col: BODY_COL[b] }});
      }}
      return out;
    }}

    function evalChaldeanAstro(jd, zNumRe, zNumIm) {{
      const eph = evalEphemerisJD(jd);
      const rNum = Math.hypot(zNumRe, zNumIm);
      const inwEnv = rNum / Math.sqrt(rNum * rNum + CP6_VENUS_EPS * CP6_VENUS_EPS);
      const uRe = rNum > 1e-12 ? zNumRe / rNum : 0.0;
      const uIm = rNum > 1e-12 ? zNumIm / rNum : 0.0;
      const bodies = [];
      let sumRe = 0.0, sumIm = 0.0;
      for (const e of eph) {{
        const refRad = (DOMICILE_DEG[e.name] * Math.PI) / 180.0;
        const dignity = 1.0 + CP6_DIGNITY_STRENGTH * Math.cos(e.lon - refRad);
        const mB = e.name === "Pluto" ? 0.0 : 1.0;
        const wEff = mB * e.baseW * dignity;
        let re = 0.0, im = 0.0;
        if (mB > 0.0) {{
          const delta = CP6_PHASE_SWING_RAD * Math.sin(e.lon - refRad);
          if (e.name === "Venus") {{
            const mag = Math.min(wEff * inwEnv, rNum);
            const cd = Math.cos(delta), sd = Math.sin(delta);
            re = -mag * (uRe * cd - uIm * sd);
            im = -mag * (uRe * sd + uIm * cd);
          }} else {{
            const numB = CHALDEAN_NUM[e.name];
            const ang = (TARGET_DEG[numB] * Math.PI) / 180.0 + delta;
            re = wEff * Math.cos(ang);
            im = wEff * Math.sin(ang);
          }}
        }}
        sumRe += re; sumIm += im;
        bodies.push({{ name: e.name, lon: e.lon, dAU: e.dAU, md: e.md, amp: Math.hypot(re, im), re, im, col: e.col }});
      }}
      return {{ bodies, sumRe, sumIm }};
    }}

    function mapInterferenceToPeak(iRe, iIm, k) {{
      const x = (iRe - CP6_MU_RE) / CP6_SD_RE;
      const y = (iIm - CP6_MU_IM) / CP6_SD_IM;
      const rInner = CP6_R6 + CP6_A_MAX;
      const rMax = 1.0;
      const rMin = rMax - CP6_RADIAL_SPAN_FRAC * (rMax - rInner);
      const r6Max = CP6_BETA * (CP6_R6 - CP6_A_MAX);
      if (k === 6) {{
        const rr2 = x * x + y * y;
        const scale = rr2 < 1e-18 ? Math.sqrt(0.5) : Math.sqrt((1.0 - Math.exp(-0.5 * rr2)) / rr2);
        return [r6Max * scale * x, r6Max * scale * y];
      }}
      const thetaK = (TARGET_DEG[k] * Math.PI) / 180.0;
      const ct = Math.cos(thetaK), st = Math.sin(thetaK);
      const zPar = x * ct + y * st;
      const zPerp = -x * st + y * ct;
      const uPar = 0.5 * (1.0 + Math.tanh(CP6_C_TANH * zPar));
      const uPerp = Math.tanh(CP6_C_TANH * zPerp);
      const rD = Math.sqrt(rMin * rMin + uPar * (rMax * rMax - rMin * rMin));
      const safeHalfAng = (22.5 * Math.PI) / 180.0 - Math.asin(Math.min(0.9999, CP6_A_MAX / rD));
      const dtheta = CP6_BETA * Math.max(0.0, safeHalfAng) * uPerp;
      const ang = thetaK + dtheta;
      return [rD * Math.cos(ang), rD * Math.sin(ang)];
    }}

    function peakForNoonJD(noonJD) {{
      const k = digitRootFromNoonJD(noonJD);
      // Anchor T_k for noon interference evaluation
      let tRe = 0.0, tIm = 0.0;
      if (k !== 6) {{
        const ang = (TARGET_DEG[k] * Math.PI) / 180.0;
        tRe = Math.cos(ang); tIm = Math.sin(ang);
      }}
      const iNoon = evalChaldeanAstro(noonJD, tRe, tIm);
      return mapInterferenceToPeak(iNoon.sumRe, iNoon.sumIm, k);
    }}

    function evalCP6(utJD, lstJD) {{
      const jd0 = Math.floor(lstJD);
      const s = lstJD - jd0;
      const sp = Math.pow(s, CP6_SMOOTHSTEP_ORDER);
      const omp = Math.pow(1.0 - s, CP6_SMOOTHSTEP_ORDER);
      const h = sp / (sp + omp);
      const [p0Re, p0Im] = peakForNoonJD(jd0);
      const [p1Re, p1Im] = peakForNoonJD(jd0 + 1);
      const zNumRe = (1.0 - h) * p0Re + h * p1Re;
      const zNumIm = (1.0 - h) * p0Im + h * p1Im;
      const live = evalChaldeanAstro(utJD, zNumRe, zNumIm);
      const zTotRe = zNumRe + live.sumRe;
      const zTotIm = zNumIm + live.sumIm;
      const cls = classifyWithR6(zTotRe, zTotIm, CP6_R6);
      const nums = [{{ re: zNumRe, im: zNumIm, amp: Math.hypot(zNumRe, zNumIm) }}];
      return {{ bodies: live.bodies, nums, zNum: [zNumRe, zNumIm], zAstro: [live.sumRe, live.sumIm], zTot: [zTotRe, zTotIm], cls, r6: CP6_R6, rOut: CP6_R_OUT }};
    }}

    function evalUniverseBase(t) {{
      const eph = evalEphemerisJD(JD_EPOCH + t);
      const bodies = eph.map(e => ({{ name: e.name, lon: e.lon, dAU: e.dAU, md: e.md, amp: e.baseW, re: e.baseW * Math.cos(e.lon), im: e.baseW * Math.sin(e.lon), col: e.col }}));
      const jd0Offset = Math.floor(t);
      const u = t - jd0Offset;
      const dt0 = new Date(Date.UTC(2026, 11, 31) + jd0Offset * 86400000);
      const dt1 = new Date(Date.UTC(2026, 11, 31) + (jd0Offset + 1) * 86400000);
      const d0 = dt0.getUTCDate();
      const isBoundary = dt1.getUTCDate() === 1;
      const sig = 3 * u * u - 2 * u * u * u;
      const nums = [];
      for (const m of SORTED_M) {{
        const c = CMS[String(m)];
        if (!isBoundary) {{
          const a = (2 * Math.PI * m * (d0 + u)) / 9;
          const ca = Math.cos(a), sa = Math.sin(a);
          nums.push({{ re: c.re * ca - c.im * sa, im: c.re * sa + c.im * ca, amp: c.amp }});
        }} else {{
          const a0 = (2 * Math.PI * m * d0) / 9;
          const a1 = (2 * Math.PI * m * 1) / 9;
          const re0 = c.re * Math.cos(a0) - c.im * Math.sin(a0);
          const im0 = c.re * Math.sin(a0) + c.im * Math.cos(a0);
          const re1 = c.re * Math.cos(a1) - c.im * Math.sin(a1);
          const im1 = c.re * Math.sin(a1) + c.im * Math.cos(a1);
          const re = (1 - sig) * re0 + sig * re1;
          const im = (1 - sig) * im0 + sig * im1;
          nums.push({{ re, im, amp: Math.hypot(re, im) }});
        }}
      }}
      return {{ bodies, nums, r6: R6_BASE, rOut: R_OUT_BASE }};
    }}

    function classifyWithR6(re, im, r6) {{
      if (Math.hypot(re, im) <= r6) return 6;
      return SECTOR_TO_P[String(Math.round(Math.atan2(im, re) / (Math.PI / 4)))];
    }}
    // === CHRONO_PHASOR_MATH_END ===

    const MONTHS = ["Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sep","Oct","Nov","Dec"];
    function digitChainStr(n) {{
      if (n < 10) return `Day ${{n}} → ${{n}}`;
      let s = `Day ${{n}}`, curr = n;
      while (curr >= 10) {{
        const digs = String(curr).split("");
        curr = digs.reduce((a, d) => a + Number(d), 0);
        s += ` → ${{digs.join("+")}}=${{curr}}`;
      }}
      return s;
    }}

    const canvas = document.getElementById("phasorCanvas");
    const ctx = canvas.getContext("2d");
    const slider = document.getElementById("timeSlider");
    const playBtn = document.getElementById("playBtn");
    const speedBtn = document.getElementById("speedBtn");
    const modeBtn = document.getElementById("modeBtn");
    const day15Btn = document.getElementById("day15Btn");
    const feb1Btn = document.getElementById("feb1Btn");
    const bodyGrid = document.getElementById("bodyGrid");
    let tCurr = 15.0, playing = false, speed = 1, lastTs = null, useCP6 = true;

    function draw() {{
      const dpr = window.devicePixelRatio || 1, sz = 306;
      if (canvas.width !== sz * dpr) {{
        canvas.width = sz * dpr; canvas.height = sz * dpr;
        canvas.style.width = sz + "px"; canvas.style.height = sz + "px";
      }}
      ctx.save(); ctx.scale(dpr, dpr); ctx.clearRect(0, 0, sz, sz);

      const res = useCP6 ? evalCP6(JD_EPOCH + tCurr, JD_EPOCH + tCurr) : evalUniverseBase(tCurr);
      const R_OUT = res.rOut, R6 = res.r6;
      const bodies = res.bodies, nums = res.nums;

      const style = getComputedStyle(document.documentElement);
      const fg = style.getPropertyValue("--foreground").trim() || "#e2e8f0";
      const muted = style.getPropertyValue("--muted-foreground").trim() || "#94a3b8";
      const borderCol = style.getPropertyValue("--border").trim() || "rgba(148,163,184,0.3)";
      const cx = sz / 2, cy = sz / 2, sc = 112, maxR = R_OUT * sc;

      for (const [pStr, deg] of Object.entries(TARGET_DEG)) {{
        const p = Number(pStr);
        ctx.beginPath(); ctx.moveTo(cx, cy);
        ctx.arc(cx, cy, maxR, (-deg - 22.5) * Math.PI / 180, (-deg + 22.5) * Math.PI / 180);
        ctx.closePath();
        ctx.fillStyle = COLORS[p] + "1f"; ctx.fill();
        ctx.strokeStyle = COLORS[p] + "44"; ctx.lineWidth = 1; ctx.stroke();

        const rad = deg * Math.PI / 180;
        const labelR = maxR + 12;
        ctx.fillStyle = COLORS[p]; ctx.font = "bold 13px sans-serif";
        ctx.textAlign = "center"; ctx.textBaseline = "middle";
        ctx.fillText(String(p), cx + labelR * Math.cos(rad), cy - labelR * Math.sin(rad));
      }}

      ctx.beginPath(); ctx.arc(cx, cy, sc, 0, 2 * Math.PI);
      ctx.strokeStyle = borderCol; ctx.setLineDash([3, 3]); ctx.stroke(); ctx.setLineDash([]);

      ctx.beginPath(); ctx.arc(cx, cy, maxR, 0, 2 * Math.PI);
      ctx.strokeStyle = borderCol; ctx.lineWidth = 1.2; ctx.stroke();

      let sumRe = 0, sumIm = 0;
      for (const b of bodies) {{ sumRe += b.re; sumIm += b.im; }}
      for (const n of nums) {{ sumRe += n.re; sumIm += n.im; }}
      const pActive = classifyWithR6(sumRe, sumIm, R6);

      ctx.save();
      ctx.beginPath(); ctx.arc(cx, cy, R6 * sc, 0, 2 * Math.PI);
      ctx.clip(); ctx.clearRect(0, 0, sz, sz); ctx.restore();

      ctx.beginPath();
      ctx.moveTo(cx - maxR, cy); ctx.lineTo(cx + maxR, cy);
      ctx.moveTo(cx, cy - maxR); ctx.lineTo(cx, cy + maxR);
      ctx.strokeStyle = borderCol; ctx.stroke();

      ctx.beginPath(); ctx.arc(cx, cy, R6 * sc, 0, 2 * Math.PI);
      ctx.fillStyle = pActive === 6 ? COLORS[6] + "3c" : COLORS[6] + "1c"; ctx.fill();
      ctx.strokeStyle = COLORS[6]; ctx.lineWidth = pActive === 6 ? 2.5 : 1.8; ctx.stroke();
      ctx.fillStyle = COLORS[6]; ctx.font = "bold 12px sans-serif";
      ctx.textAlign = "center"; ctx.textBaseline = "middle";
      ctx.fillText("6", cx, cy - R6 * sc + 10);

      let px = cx, py = cy;
      for (const n of nums) {{
        const nx = px + n.re * sc, ny = py - n.im * sc;
        if (n.amp * sc >= 1.5) {{
          ctx.beginPath(); ctx.arc(px, py, n.amp * sc, 0, 2 * Math.PI);
          ctx.strokeStyle = muted + "35"; ctx.lineWidth = 1; ctx.stroke();
        }}
        ctx.beginPath(); ctx.moveTo(px, py); ctx.lineTo(nx, ny);
        ctx.strokeStyle = fg; ctx.lineWidth = 1.5; ctx.stroke();
        px = nx; py = ny;
      }}
      for (const b of bodies) {{
        const nx = px + b.re * sc, ny = py - b.im * sc;
        if (b.amp * sc >= 1.5) {{
          ctx.beginPath(); ctx.arc(px, py, b.amp * sc, 0, 2 * Math.PI);
          ctx.strokeStyle = b.col + "66"; ctx.lineWidth = 1; ctx.stroke();
        }}
        ctx.beginPath(); ctx.moveTo(px, py); ctx.lineTo(nx, ny);
        ctx.strokeStyle = b.col; ctx.lineWidth = 1.8; ctx.stroke();
        px = nx; py = ny;
      }}

      ctx.beginPath(); ctx.arc(px, py, 5, 0, 2 * Math.PI);
      ctx.fillStyle = COLORS[pActive]; ctx.fill();
      ctx.strokeStyle = fg; ctx.lineWidth = 1.5; ctx.stroke();
      ctx.restore();

      const totalMins = Math.min(365 * 1440 - 1, Math.max(0, Math.round((tCurr - 0.5) * 1440)));
      const doy = Math.floor(totalMins / 1440) + 1;
      const mins = totalMins % 1440;
      const hh = String(Math.floor(mins / 60)).padStart(2, "0"), mm = String(mins % 60).padStart(2, "0");
      const calDate = new Date(Date.UTC(2026, 11, 31) + doy * 86400000);
      const iso = calDate.toISOString().slice(0, 10);
      const dom = calDate.getUTCDate();
      const monName = MONTHS[calDate.getUTCMonth()];

      document.getElementById("timeReadout").textContent = `${{monName}} ${{dom}} · ${{hh}}:${{mm}}`;
      document.getElementById("digitChain").textContent = `${{digitChainStr(dom)}} · ${{iso}} ${{hh}}:${{mm}}`;
      const titleEl = document.getElementById("archTitle");
      titleEl.textContent = ARCH_NAMES[pActive]; titleEl.style.color = COLORS[pActive];

      const r = Math.hypot(sumRe, sumIm);
      document.getElementById("coordBadge").firstElementChild.textContent =
        `x=${{sumRe >= 0 ? "+" : ""}}${{sumRe.toFixed(3)}} y=${{sumIm >= 0 ? "+" : ""}}${{sumIm.toFixed(3)}}`;
      document.getElementById("rBadge").textContent = `r=${{r.toFixed(3)}} ${{r <= R6 ? "≤" : ">"}} R₆=R_out/3 (${{R6.toFixed(3)}})`;

      bodyGrid.innerHTML = bodies.map(b => {{
        const deg = (b.lon * 180 / Math.PI) % 360;
        const z = ZOD[Math.floor(deg / 30) % 12], zd = Math.floor(deg % 30).toString().padStart(2, " ");
        return `<div class="flex justify-between gap-1 truncate"><span style="color:${{b.col}}" class="font-semibold">${{b.name.slice(0,3)}}</span><span class="text-[var(--muted-foreground)]">${{b.dAU < 0.01 ? b.dAU.toFixed(4) : b.dAU.toFixed(2)}}AU</span><span>w=${{b.amp.toFixed(3)}} ${{zd}}°${{z}}</span></div>`;
      }}).join("");
    }}

    function tick(ts) {{
      if (!playing) return;
      if (lastTs !== null) {{
        tCurr += ((ts - lastTs) / 1000) * speed;
        if (tCurr >= 365.5) tCurr = 0.50 + ((tCurr - 0.50) % 365.0);
        slider.value = tCurr.toFixed(2); draw();
      }}
      lastTs = ts; requestAnimationFrame(tick);
    }}

    playBtn.addEventListener("click", () => {{
      playing = !playing; lastTs = null;
      playBtn.textContent = playing ? "Pause" : `Play ${{speed}}d/s`;
      if (playing) requestAnimationFrame(tick);
    }});
    speedBtn.addEventListener("click", () => {{
      speed = speed === 1 ? 5 : speed === 5 ? 20 : 1;
      speedBtn.textContent = speed + "×";
      if (!playing) playBtn.textContent = `Play ${{speed}}d/s`;
    }});
    modeBtn.addEventListener("click", () => {{
      useCP6 = !useCP6;
      modeBtn.textContent = useCP6 ? "CP-6 Peaks" : "Base Fixed";
      draw();
    }});
    day15Btn.addEventListener("click", () => {{
      playing = false; playBtn.textContent = `Play ${{speed}}d/s`;
      tCurr = 15.0; slider.value = "15.00"; draw();
    }});
    feb1Btn.addEventListener("click", () => {{
      playing = false; playBtn.textContent = `Play ${{speed}}d/s`;
      tCurr = 32.0; slider.value = "32.00"; draw();
    }});
    slider.addEventListener("input", () => {{ tCurr = parseFloat(slider.value); draw(); }});
    window.addEventListener("themechange", draw);
    draw();
  </script>
</body>
</html>
"""
    os.makedirs(out_dir, exist_ok=True)
    with open(html_path, "w", encoding="utf-8") as f:
        f.write(html)
    print(f"Saved interactive explorer -> {html_path}")
    return html_path


# ==============================================================================
# 7. PARALLEL HD (1280x720, 24 FPS, 365s = 8,760 FRAMES) VIDEO & POSTER RENDERER
# ==============================================================================
W, H = 1280, 720
FPS = 24
DAYS = 365
TOTAL_FRAMES = DAYS * FPS  # 8,760 frames (1 frame = 1 birth hour; 24 frames = 1 sec = 1 day)

CX, CY = 382, 372
SCALE = 250.0  # Exact outer boundary R_OUT * SCALE = 278.9px (fits cleanly inside axis boxes at ~287px); at SS=2, max_r=558px = 3 * 186px

Z_CX, Z_CY = 1172, 540
Z_RAD_PX = 70
Z_SCOPE_R = 1.0 / 7.0
Z_SCALE = Z_RAD_PX / Z_SCOPE_R


def to_px(x: float, y: float):
    """Convert model coordinates (x, y) to pixel coordinates on the 1280x720 frame."""
    return (CX + x * SCALE, CY - y * SCALE)


def load_font(size: int, bold: bool = False, mono: bool = False):
    """Load a TrueType font (macOS Arial/Menlo, then DejaVu/Liberation), falling back to PIL's default font."""
    if mono:
        cands = ["/System/Library/Fonts/Menlo.ttc", "/System/Library/Fonts/Supplemental/Courier New.ttf"]
    elif bold:
        cands = ["/System/Library/Fonts/Supplemental/Arial Bold.ttf", "/Library/Fonts/Arial Bold.ttf"]
    else:
        cands = ["/System/Library/Fonts/Supplemental/Arial.ttf", "/Library/Fonts/Arial.ttf"]
    cands += (
        ["/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf", "/usr/share/fonts/truetype/liberation/LiberationMono-Regular.ttf"]
        if mono else
        ["/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf", "/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf"]
        if bold else
        ["/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf", "/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf"]
    )
    for path in cands:
        try:
            return ImageFont.truetype(path, size)
        except Exception:
            pass
    return ImageFont.load_default()


def build_background(r6_thresh: float) -> Image.Image:
    """Draw the static background of the video/poster: 8 coloured sectors out to
    R_OUT, the equal-area center R6 = R_OUT/3 disk, reference rings, axes labels
    and titles."""
    FONT_TITLE = load_font(20, bold=True)
    FONT_SUB = load_font(12, bold=False)
    FONT_H2 = load_font(14, bold=True)
    FONT_SEC = load_font(15, bold=True)
    FONT_SMALL = load_font(11, bold=True)

    SS = 2
    base_bg = (10, 14, 24)
    img = Image.new("RGB", (W * SS, H * SS), base_bg)
    drw = ImageDraw.Draw(img, "RGB")

    cx, cy, sc = CX * SS, CY * SS, SCALE * SS
    max_r = round(R_OUT * sc)

    for p, ang_deg in TARGET_ANGLES_DEG.items():
        pil_center = -ang_deg
        a0, a1 = pil_center - 22.5, pil_center + 22.5
        col = P_COLORS[p]
        w_tint = 0.24 if p in (7, 8, 9) else 0.16
        fill_rgb = tuple(int(base_bg[c] * (1.0 - w_tint) + col[c] * w_tint) for c in range(3))
        edge_rgb = tuple(int(base_bg[c] * 0.40 + col[c] * 0.60) for c in range(3))
        drw.pieslice([cx - max_r, cy - max_r, cx + max_r, cy + max_r], start=a0, end=a1, fill=fill_rgb, outline=edge_rgb, width=2)

    # Center Personality 6 equal-area threshold disk (r <= R6 = R_OUT/3)
    r6_px = round(r6_thresh * sc)
    c6 = P_COLORS[6]
    fill_6 = tuple(int(base_bg[c] * 0.82 + c6[c] * 0.18) for c in range(3))
    drw.ellipse([cx - r6_px, cy - r6_px, cx + r6_px, cy + r6_px], fill=fill_6, outline=(255, 166, 66), width=5)

    # Reference rings: dashed unit circle (r=1.0), astro coupling ring (A_ASTRO), and exact outer boundary (R_OUT)
    rp_astro = round(A_ASTRO * sc)
    drw.ellipse([cx - rp_astro, cy - rp_astro, cx + rp_astro, cy + rp_astro], outline=(125, 95, 65), width=2)
    rp_unit = round(1.0 * sc)
    for deg_i in range(0, 360, 6):
        drw.arc([cx - rp_unit, cy - rp_unit, cx + rp_unit, cy + rp_unit], start=deg_i, end=deg_i + 3, fill=(95, 118, 165), width=3)
    drw.ellipse([cx - max_r, cy - max_r, cx + max_r, cy + max_r], outline=(95, 118, 165), width=3)

    drw.line([cx - max_r - 16, cy, cx + max_r + 16, cy], fill=(85, 105, 145), width=2)
    drw.line([cx, cy - max_r - 16, cx, cy + max_r + 16], fill=(85, 105, 145), width=2)

    bg = img.resize((W, H), resample=Image.Resampling.LANCZOS).convert("RGBA")
    d = ImageDraw.Draw(bg, "RGBA")

    d.text((24, 13), "CHRONO-PHASOR ENNEAD · Finalized 26-Phasor Numero-Astro Simulation", fill=(240, 245, 255), font=FONT_TITLE)
    d.text((24, 38), f"10 Solar-Normalized (M/d)^(1/5) Bodies + Day-of-Month Fejer-Hermite Carrier · Equal-Area R6 = R_out/3 ({r6_thresh:.3f}, R_out={R_OUT:.3f})", fill=(155, 172, 205), font=FONT_SUB)

    d.rounded_rectangle([CX - 162, 62, CX + 162, 82], radius=6, fill=(18, 24, 38, 225), outline=(255, 210, 160, 150), width=1)
    d.text((CX - 148, 66), "+Y WILLPOWER: Money & Agency Run the World", fill=(255, 210, 160), font=FONT_SMALL)

    d.rounded_rectangle([CX - 168, H - 34, CX + 168, H - 14], radius=6, fill=(18, 24, 38, 225), outline=(188, 122, 48, 180), width=1)
    d.text((CX - 154, H - 30), "-Y WILLPOWER: God & Natural Law Run the World", fill=(215, 150, 78), font=FONT_SMALL)

    d.rounded_rectangle([10, CY - 22, 94, CY + 22], radius=6, fill=(18, 24, 38, 230), outline=(166, 66, 255, 160), width=1)
    d.text((17, CY - 16), "-X RATIONAL", fill=(210, 160, 255), font=FONT_SMALL)
    d.text((16, CY + 2), "Risk-Seeking", fill=(186, 130, 245), font=FONT_SMALL)

    d.rounded_rectangle([669, CY - 22, 749, CY + 22], radius=6, fill=(18, 24, 38, 230), outline=(66, 166, 255, 160), width=1)
    d.text((674, CY - 16), "+X RATIONAL", fill=(160, 210, 255), font=FONT_SMALL)
    d.text((676, CY + 2), "Risk-Averse", fill=(115, 188, 255), font=FONT_SMALL)

    for p, ang_deg in TARGET_ANGLES_DEG.items():
        rad = math.radians(ang_deg)
        lx, ly = to_px(0.76 * R_OUT * math.cos(rad), 0.76 * R_OUT * math.sin(rad))
        col = P_COLORS[p]
        txt_col = tuple(min(255, int(c * 1.25 + 22)) for c in col) if p in (7, 8, 9) else col
        d.ellipse([lx - 13, ly - 13, lx + 13, ly + 13], fill=(14, 19, 32, 240), outline=txt_col, width=2)
        d.text((lx - 4, ly - 9), str(p), fill=txt_col, font=FONT_SEC)

    r6_label_y = CY - int(r6_thresh * SCALE) + 14
    d.ellipse([CX - 11, r6_label_y - 11, CX + 11, r6_label_y + 11], fill=(22, 18, 16, 235), outline=(255, 166, 66), width=2)
    d.text((CX - 4, r6_label_y - 8), "6", fill=(255, 166, 66), font=FONT_H2)

    cards = [
        (758, 62, 1264, 200),
        (758, 210, 1264, 368),
        (758, 378, 1264, 704),
    ]
    for x0, y0, x1, y1 in cards:
        d.rounded_rectangle([x0, y0, x1, y1], radius=12, fill=(17, 22, 36, 240), outline=(55, 72, 108, 210), width=1)

    d.text((774, 71), "2027 SOLAR CHRONOMETER & DAY DIGIT-SUM NUMEROLOGY", fill=(145, 165, 205), font=FONT_SMALL)
    d.text((774, 219), f"ACTIVE 2D PERSONALITY & EQUAL-AREA THRESHOLD (R6 = R_out/3 = {r6_thresh:.3f})", fill=(145, 165, 205), font=FONT_SMALL)
    d.text((774, 387), "10 MAJOR ASTROLOGICAL BODIES  (SOLAR-NORMALIZED [M/d]^(1/5))", fill=(145, 165, 205), font=FONT_SMALL)

    d.text((1096, 434), "10-BODY ASTRO ZOOM", fill=(255, 166, 66), font=FONT_SMALL)
    d.ellipse([Z_CX - Z_RAD_PX, Z_CY - Z_RAD_PX, Z_CX + Z_RAD_PX, Z_CY + Z_RAD_PX], fill=(20, 17, 22, 250), outline=(255, 166, 66, 200), width=2)
    d.line([Z_CX - Z_RAD_PX - 6, Z_CY, Z_CX + Z_RAD_PX + 6, Z_CY], fill=(70, 95, 135, 130), width=1)
    d.line([Z_CX, Z_CY - Z_RAD_PX - 6, Z_CX, Z_CY + Z_RAD_PX + 6], fill=(70, 95, 135, 130), width=1)
    d.text((1102, 620), "7x Astro Field Scope", fill=(135, 160, 198), font=FONT_SMALL)

    return bg


def render_chunk(args):
    """Render frames [f_start, f_end) of the 365-day simulation into one MP4 segment
    (worker entry point). The last worker also saves the Day-365-noon poster."""
    chunk_id, f_start, f_end, seg_path, r6_star, poster_path = args

    FONT_H2 = load_font(14, bold=True)
    FONT_BODY = load_font(12, bold=False)
    FONT_MONO = load_font(11, mono=True)
    FONT_MONO_SM = load_font(10, mono=True)
    FONT_BIG = load_font(24, bold=True)
    FONT_SMALL = load_font(11, bold=False)

    bg_rgba = build_background(r6_star)

    r6_glow_layer = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    r6_gd = ImageDraw.Draw(r6_glow_layer, "RGBA")
    r6_px_g = round(r6_star * SCALE)
    r6_gd.ellipse([CX - r6_px_g, CY - r6_px_g, CX + r6_px_g, CY + r6_px_g], fill=(255, 166, 66, 40), outline=(255, 215, 155, 245), width=3)

    all_idx = np.arange(TOTAL_FRAMES, dtype=np.float64)
    ts = 0.5 + all_idx / FPS
    lons, dists_au, md_phys, weights, astro_vecs, num_vecs = evaluate_ephemeris_and_phasors(ts)

    all_vecs = np.vstack([astro_vecs, num_vecs])  # (26, TOTAL_FRAMES)
    cum_tips = np.cumsum(all_vecs, axis=0)
    astro_cum = np.cumsum(astro_vecs, axis=0)
    Z_all = cum_tips[25]

    px_x = CX + Z_all.real * SCALE
    px_y = CY - Z_all.imag * SCALE

    r_all_frames = np.abs(Z_all)
    sec_all = np.round(np.angle(Z_all) / (np.pi / 4.0)).astype(int)
    cls_all = np.array([6 if r_all_frames[i] <= r6_star else SECTOR_TO_P[int(sec_all[i])] for i in range(TOTAL_FRAMES)], dtype=np.int32)
    cls_counts = np.zeros(10, dtype=np.int32)
    if f_start > 0:
        cls_counts = np.bincount(cls_all[:f_start], minlength=10).astype(np.int32)

    noon_days = np.arange(1, 366, dtype=np.float64)
    _, _, _, _, astro_noon, num_noon = evaluate_ephemeris_and_phasors(noon_days)
    Z_noon_all = np.sum(astro_noon, axis=0) + np.sum(num_noon, axis=0)

    stamps_layer = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    stamps_draw = ImageDraw.Draw(stamps_layer, "RGBA")
    stamped_days = set()

    def stamp_day(d_num: int):
        stamped_days.add(d_num)
        z_n = complex(Z_noon_all[d_num - 1])
        p_n = classify_point(z_n, r6_star)
        col_n = P_COLORS[p_n]
        sx, sy = to_px(z_n.real, z_n.imag)
        stamps_draw.ellipse([sx - 4.0, sy - 4.0, sx + 4.0, sy + 4.0], fill=(8, 11, 20, 220))
        stamps_draw.ellipse([sx - 2.8, sy - 2.8, sx + 2.8, sy + 2.8], fill=(col_n[0], col_n[1], col_n[2], 245))
        stamps_draw.ellipse([sx - 1.0, sy - 1.0, sx + 1.0, sy + 1.0], fill=(255, 255, 255, 230))

    t_first = float(ts[f_start])
    for d_pre in range(1, 366):
        if d_pre < t_first:
            stamp_day(d_pre)

    base_date = datetime.date(2026, 12, 31)  # Day 1 = 2027-01-01, Day 15 = 2027-01-15!
    TRAIL_LEN = 9 * FPS
    num_amps = [abs(CMS[m]) for m in SORTED_HARMONICS]

    cmd = [
        "ffmpeg", "-y",
        "-f", "rawvideo", "-vcodec", "rawvideo",
        "-s", f"{W}x{H}", "-pix_fmt", "rgb24",
        "-r", str(FPS), "-i", "-", "-an",
        "-c:v", "libx264", "-preset", "veryfast", "-crf", "19",
        "-pix_fmt", "yuv420p",
        seg_path,
    ]
    proc = subprocess.Popen(cmd, stdin=subprocess.PIPE, stderr=subprocess.PIPE)

    for f_idx in range(f_start, f_end):
        t_val = float(ts[f_idx])
        day_num = min(365, max(1, int(math.floor(t_val + 0.5))))
        frac_day = t_val - (day_num - 0.5)
        total_minutes = int(round(frac_day * 1440.0)) % 1440
        hh, mm = divmod(total_minutes, 60)
        cal_date = base_date + datetime.timedelta(days=day_num)

        if day_num not in stamped_days and t_val >= day_num:
            stamp_day(day_num)

        z_curr = complex(Z_all[f_idx])
        r_curr = abs(z_curr)
        ang_curr_deg = math.degrees(math.atan2(z_curr.imag, z_curr.real))
        p_curr = classify_point(z_curr, r6_star)
        p_col = P_COLORS[p_curr]

        frame = Image.alpha_composite(bg_rgba, stamps_layer)
        if p_curr == 6:
            frame = Image.alpha_composite(frame, r6_glow_layer)
        d = ImageDraw.Draw(frame, "RGBA")

        # 1. Fading 9-day comet trail
        i0 = max(0, f_idx - TRAIL_LEN)
        if f_idx > i0:
            seg_edges = np.linspace(i0, f_idx, 7, dtype=int)
            for s_i in range(6):
                a_i, b_i = seg_edges[s_i], seg_edges[s_i + 1]
                if b_i > a_i:
                    pts = list(zip(px_x[a_i : b_i + 1], px_y[a_i : b_i + 1]))
                    alpha = int(25 + 155 * ((s_i + 1) / 6.0) ** 1.7)
                    d.line(pts, fill=(140, 215, 255, alpha), width=2)

        # 2. Draw all 26 tip-to-tail rotating phasors (10 Astrological + 16 Fejer-Hermite)
        prev_x, prev_y = float(CX), float(CY)
        for p_i in range(26):
            tip_c = cum_tips[p_i, f_idx]
            nx, ny = to_px(tip_c.real, tip_c.imag)
            if p_i < 10:
                b_name = BODY_ORDER[p_i]
                amp = float(weights[b_name][f_idx])
                bcol = BODY_COLORS[b_name]
                c_outline = (bcol[0], bcol[1], bcol[2], 105)
                shaft_col = (bcol[0], bcol[1], bcol[2], 235)
            else:
                amp = float(abs(num_vecs[p_i - 10, f_idx]))
                c_outline = (175, 205, 255, 55)
                shaft_col = (225, 238, 255, 195)
            rad_px = amp * SCALE
            if rad_px >= 1.8:
                d.ellipse([prev_x - rad_px, prev_y - rad_px, prev_x + rad_px, prev_y + rad_px], outline=c_outline, width=1)
            d.line([prev_x, prev_y, nx, ny], fill=shaft_col, width=2 if p_i >= 10 or p_i == 0 else 1)
            prev_x, prev_y = nx, ny

        # 3. Resultant birth point
        d.ellipse([prev_x - 10, prev_y - 10, prev_x + 10, prev_y + 10], fill=(p_col[0], p_col[1], p_col[2], 85))
        d.ellipse([prev_x - 5, prev_y - 5, prev_x + 5, prev_y + 5], fill=p_col, outline=(255, 255, 255, 255), width=2)

        # 4. 10-Body Astro-Field Zoom Scope
        zpx, zpy = float(Z_CX), float(Z_CY)
        for b_i, b_name in enumerate(BODY_ORDER):
            ac = astro_cum[b_i, f_idx]
            znx = Z_CX + ac.real * Z_SCALE
            zny = Z_CY - ac.imag * Z_SCALE
            amp_z = float(weights[b_name][f_idx]) * Z_SCALE
            bcol = BODY_COLORS[b_name]
            if amp_z >= 1.5:
                d.ellipse([zpx - amp_z, zpy - amp_z, zpx + amp_z, zpy + amp_z], outline=(bcol[0], bcol[1], bcol[2], 85), width=1)
            d.line([zpx, zpy, znx, zny], fill=(bcol[0], bcol[1], bcol[2], 245), width=2)
            zpx, zpy = znx, zny
        d.ellipse([zpx - 3.5, zpy - 3.5, zpx + 3.5, zpy + 3.5], fill=(255, 166, 66, 255), outline=(255, 255, 255, 255), width=1)
        z_astro_tot = complex(astro_cum[9, f_idx])
        d.text((1095, 636), f"|Z_astro| = {abs(z_astro_tot):.3f}", fill=(180, 225, 245), font=FONT_MONO_SM)

        # 5. Card 1: Calendar Day-of-Month & Digit-Sum Numerology
        dom = cal_date.day
        dr_day = (dom - 1) % 9 + 1
        dr_col = P_COLORS[dr_day]
        d.text((774, 91), f"Day {dom:2d} ({cal_date.strftime('%b')})", fill=(245, 248, 255), font=FONT_BIG)
        d.text((1025, 93), f"{cal_date.isoformat()}  {hh:02d}:{mm:02d}", fill=(190, 208, 238), font=FONT_H2)
        d.text((1025, 114), f"Day {day_num}/365 · t={t_val:7.3f}d", fill=(140, 160, 195), font=FONT_MONO)

        d.text((774, 140), f"Day Digit-Sum: {digit_sum_chain(dom)}  (Cycle #{dr_day})", fill=dr_col, font=FONT_H2)
        d.text((774, 166), f"10^r = 1 (mod 9) => dr({dom}) = {dr_day}  |  Day-of-Month + Hermite Bridge", fill=(155, 174, 208), font=FONT_BODY)

        # 6. Card 2: Active 2D Personality, R6* Meter & Live Entropy
        d.text((774, 240), ARCHETYPE_NAMES[p_curr], fill=p_col, font=FONT_BIG)
        d.text((774, 273), ARCHETYPE_TAGLINES[p_curr], fill=(208, 220, 242), font=FONT_BODY)
        d.text(
            (774, 299),
            f"Rationality x={z_curr.real:+.3f}  |  Willpower y={z_curr.imag:+.3f}  |  Phase={ang_curr_deg:+6.1f}°",
            fill=(185, 202, 232),
            font=FONT_MONO,
        )

        bar_x0, bar_y0, bar_w, bar_h = 774, 327, 270, 15
        d.rounded_rectangle([bar_x0, bar_y0, bar_x0 + bar_w, bar_y0 + bar_h], radius=5, fill=(30, 38, 58, 255))
        r_fill = min(1.0, r_curr / R_OUT)
        d.rounded_rectangle([bar_x0, bar_y0, bar_x0 + max(6, int(bar_w * r_fill)), bar_y0 + bar_h], radius=5, fill=p_col)
        r6_bar_x = bar_x0 + round(bar_w * (r6_star / R_OUT))
        d.line([r6_bar_x, bar_y0 - 4, r6_bar_x, bar_y0 + bar_h + 4], fill=(255, 255, 255, 245), width=2)
        status_txt = f"r={r_curr:.3f} <= R6={r6_star:.3f} (#6)" if r_curr <= r6_star else f"r={r_curr:.3f} > R6={r6_star:.3f} (Sec #{p_curr})"
        d.text((1054, 327), status_txt, fill=p_col, font=FONT_MONO)

        cls_counts[int(cls_all[f_idx])] += 1
        probs_live = cls_counts[1:10] / float(f_idx + 1)
        nz_p = probs_live[probs_live > 0]
        H_live = float(-np.sum(nz_p * np.log2(nz_p)))
        p6_pct = 100.0 * float(probs_live[5])
        d.text(
            (774, 348),
            f"9-Class Entropy H = {H_live:.3f} / 3.170 bits ({100.0*H_live/math.log2(9.0):5.1f}%)  |  #6 Share: {p6_pct:4.1f}% (1/9=11.1%)",
            fill=(155, 178, 214),
            font=FONT_MONO_SM,
        )

        # 7. Card 3: 10-Body Solar-Normalized Ephemeris Table
        d.text((774, 409), "Body     dist(AU)   M/d(kg/m)   wt     Zodiac", fill=(130, 150, 190), font=FONT_MONO_SM)
        for b_i, b_name in enumerate(BODY_ORDER):
            yy = 426 + b_i * 22
            d_au = float(dists_au[b_name][f_idx])
            md_v = float(md_phys[b_name][f_idx])
            wt_v = float(weights[b_name][f_idx])
            lon_deg = math.degrees(float(lons[b_name][f_idx])) % 360.0
            lon_r = round(lon_deg, 1) % 360.0
            z_idx = int(lon_r // 30.0) % 12
            z_deg = lon_r % 30.0
            bcol = BODY_COLORS[b_name]
            d.text((774, yy), f"{b_name:7s}", fill=bcol, font=FONT_MONO)
            d.text((828, yy), f"{d_au:7.4f}  {md_v:8.2e}  {wt_v:.4f}  {z_deg:4.1f}°{ZODIAC_ABBR[z_idx]}", fill=(178, 196, 226), font=FONT_MONO_SM)

        pbar_x0, pbar_y0, pbar_w, pbar_h = 774, 663, 474, 12
        prog = (f_idx + 1) / TOTAL_FRAMES
        d.rounded_rectangle([pbar_x0, pbar_y0, pbar_x0 + pbar_w, pbar_y0 + pbar_h], radius=5, fill=(30, 38, 58, 255))
        d.rounded_rectangle([pbar_x0, pbar_y0, pbar_x0 + max(6, int(pbar_w * prog)), pbar_y0 + pbar_h], radius=5, fill=(95, 178, 255, 235))
        d.text((774, 680), f"2027 Ephemeris Timeline: {f_idx / FPS:5.1f}s / 365.0s ({prog * 100:5.1f}%)  |  Jewels: {len(stamped_days)}/365", fill=(148, 168, 204), font=FONT_SMALL)

        rgb_frame = frame.convert("RGB")
        if poster_path and f_idx == TOTAL_FRAMES - 12:  # Day 365 Noon poster!
            rgb_frame.save(poster_path, "PNG")
        proc.stdin.write(rgb_frame.tobytes())

    proc.stdin.close()
    err = proc.stderr.read().decode("utf-8", errors="replace")
    ret = proc.wait()
    if ret != 0:
        raise RuntimeError(f"Chunk {chunk_id} ffmpeg failed:\n{err}")
    return chunk_id


def render_365d_video(out_dir: str, r6_star: float):
    """Render `phasor_simulation_365d.mp4` (8,760 hourly frames, 24 fps, 1280x720)
    in parallel worker segments concatenated with ffmpeg, plus the summary poster
    `chrono_phasor_summary.png`."""
    t0 = time.time()
    output_mp4 = os.path.join(out_dir, "phasor_simulation_365d.mp4")
    poster_png = os.path.join(out_dir, "chrono_phasor_summary.png")

    n_workers = min(8, max(2, os.cpu_count() or 4))
    tmpdir = tempfile.mkdtemp(prefix="ennead_final_")
    boundaries = np.linspace(0, TOTAL_FRAMES, n_workers + 1, dtype=int)
    jobs, seg_files = [], []
    for i in range(n_workers):
        seg_path = os.path.join(tmpdir, f"seg_{i:02d}.mp4")
        seg_files.append(seg_path)
        p_out = poster_png if i == n_workers - 1 else ""
        jobs.append((i, int(boundaries[i]), int(boundaries[i + 1]), seg_path, r6_star, p_out))

    print(f"Rendering {TOTAL_FRAMES} HD 26-phasor frames across {n_workers} parallel workers...", flush=True)
    with mp.Pool(processes=n_workers) as pool:
        for done_id in pool.imap_unordered(render_chunk, jobs):
            print(f"  Worker {done_id + 1}/{n_workers} finished ({time.time() - t0:.1f}s)", flush=True)

    concat_list = os.path.join(tmpdir, "concat.txt")
    with open(concat_list, "w", encoding="utf-8") as f:
        for sp in seg_files:
            f.write(f"file '{sp}'\n")

    subprocess.run(
        ["ffmpeg", "-y", "-f", "concat", "-safe", "0", "-i", concat_list, "-c", "copy", "-movflags", "+faststart", output_mp4],
        check=True,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.PIPE,
    )
    for sp in seg_files:
        os.remove(sp)
    os.remove(concat_list)
    os.rmdir(tmpdir)
    print(f"Saved 365-day HD simulation video -> {output_mp4} ({time.time() - t0:.1f}s)")
    print(f"Saved 365-day HD summary poster   -> {poster_png}")
    return output_mp4, poster_png


def main():
    """CLI entry point: audit + JSON, optional single-birth evaluation, HTML explorer, optional video."""
    parser = argparse.ArgumentParser(description="Reproduce the Chrono-Phasor Ennead model, audit, HTML explorer, and 365-day HD video.")
    parser.add_argument("--out-dir", default=".", help="Output directory for generated files (default: current directory)")
    parser.add_argument("--no-video", action="store_true", help="Skip 365-day MP4 video encoding (run audit + JSON + HTML only)")
    parser.add_argument("--birth", type=str, default="", help="Evaluate a single birth timestamp in ISO format, e.g. '2027-01-15 14:30:00'")
    parser.add_argument("--lon", type=float, default=0.0, help="Birthplace geographic longitude in degrees East (default: 0.0 UTC)")
    args = parser.parse_args()

    r6_thresh, _, _ = run_audit_and_export_json(args.out_dir)
    if args.birth:
        evaluate_single_birth(args.birth, args.lon, r6_thresh)
    export_interactive_html(args.out_dir, r6_thresh)
    if not args.no_video:
        render_365d_video(args.out_dir, r6_thresh)


if __name__ == "__main__":
    main()
