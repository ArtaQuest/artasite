#!/usr/bin/env python3
"""Design matrices for the widened numero-astro phasor family on the Wikidata pool.

Each variant produces a real feature matrix F; the 2D phasor is Re = F.a, Im = F.b (linear variants),
so the diagonal readout s = (Re+Im)/sqrt(2) is linear in F. MLP variants map F -> 2D output.
Feature groups are saved as separate .npy files (float32) under wd_feat/.
"""
import sys, os, json, math, time, unicodedata, re
import numpy as np, pandas as pd
REPO = '/workspace/gender_fb/season_astro/ArtaCalender'
sys.path.insert(0, REPO)
from src.chrono_phasor.model import variable_peaks as VP
from src.chrono_phasor import targets

D = '/workspace/gender_fb/phasor_gender/'
OUT = D + 'wd_feat/'
os.makedirs(OUT, exist_ok=True)
BODIES = ['Sun', 'Jupiter', 'Saturn', 'Moon', 'Venus', 'Uranus', 'Neptune', 'Mars', 'Mercury', 'Pluto']


def canon_trackb(ut, lst, chunk=250_000):
    m = targets.load_track_b()
    xy = np.empty((len(ut), 2), np.float64)
    for s in range(0, len(ut), chunk):
        ev = VP.compute_cp6_targets(ut[s:s + chunk], lst[s:s + chunk], params=m.candidate, beta=m.beta,
                                    radial_span_frac=m.radial_span_frac, smoothstep_order=m.smoothstep_order)
        xy[s:s + chunk] = ev['xy']
    return xy


def lahiri_ayanamsa(jd):
    # Lahiri ayanamsa approx: 23.853 deg at J2000 + precession 1.39697 deg/century (same precession as canonical ephemeris)
    T = (jd - 2451545.0) / 36525.0
    return np.radians(23.85306 + 1.39697 * T + 0.0003086 * T ** 2)


CHALDEAN = {**{c: 1 for c in 'aijqy'}, **{c: 2 for c in 'bkr'}, **{c: 3 for c in 'cgls'}, **{c: 4 for c in 'dmt'},
            **{c: 5 for c in 'ehxn'}, **{c: 6 for c in 'uvw'}, **{c: 7 for c in 'oz'}, **{c: 8 for c in 'fp'}}
PYTH = {c: (i % 9) + 1 for i, c in enumerate('abcdefghijklmnopqrstuvwxyz')}


def ascii_letters(s):
    s = unicodedata.normalize('NFKD', str(s or ''))
    s = ''.join(c for c in s if not unicodedata.combining(c)).lower()
    return re.sub('[^a-z]', '', s)


def name_number(s, table):
    t = sum(table.get(c, 0) for c in ascii_letters(s))
    if t == 0: return 0
    while t > 9: t = sum(int(c) for c in str(t))
    return t


def dred(k):
    k = int(k)
    while k > 9: k = sum(int(c) for c in str(k))
    return k


def gmst_rad(jd_ut):
    T = (jd_ut - 2451545.0) / 36525.0
    g = 280.46061837 + 360.98564736629 * (jd_ut - 2451545.0) + 0.000387933 * T ** 2 - T ** 3 / 38710000.0
    return np.radians(g % 360.0)


def ascendant(jd_ut, lon_deg, lat_deg):
    eps = np.radians(23.4392911)
    ramc = gmst_rad(jd_ut) + np.radians(lon_deg)
    lat = np.radians(lat_deg)
    asc = np.arctan2(np.cos(ramc), -(np.sin(ramc) * np.cos(eps) + np.tan(lat) * np.sin(eps)))
    mc = np.arctan2(np.sin(ramc), np.cos(ramc) * np.cos(eps))
    return asc % (2 * np.pi), mc % (2 * np.pi)


def main():
    t0 = time.time()
    print("start", flush=True)
    b = pd.read_parquet(D + 'wikidata_splits.parquet')
    e = np.load(D + 'wd_eph.npz', allow_pickle=True)
    n = len(b)
    L = e['L'].astype(np.float64); dist = e['dist'].astype(np.float64)
    ut = e['ut']; lst = e['lst']; known = e['tz_known']
    groups = {}
    meta = json.load(open(OUT + 'meta.json')) if os.path.exists(OUT + 'meta.json') else {}

    def flush_groups():
        for g in list(groups):
            X, names = groups.pop(g)
            np.save(OUT + g + '.npy', np.asarray(X, np.float32))
            meta[g] = list(names)
            json.dump(meta, open(OUT + 'meta.json', 'w'), indent=1)
            print('saved', g, np.shape(X), round(time.time() - t0), flush=True)
            del X

    print("loaded", n, flush=True)
    xy = canon_trackb(ut, lst)
    print("canon done", time.time()-t0, flush=True)
    groups['canon'] = (xy, ['canon_re', 'canon_im'])

    print("at: # gravity variants", round(time.time()-t0), flush=True)
    flush_groups()
    # gravity variants: sum_b m_b * (M_b / d_b^p) * exp(i lon_b), p = 1, 2, 3; m_b learned per body (free complex weights)
    MASS = dict(Sun=1.98847e30, Jupiter=1.8982e27, Saturn=5.6834e26, Moon=7.342e22, Venus=4.8675e24, Uranus=8.681e25,
                Neptune=1.02413e26, Mars=6.4171e23, Mercury=3.3011e23, Pluto=1.303e22)
    for p in (1, 2, 3):
        cols = []; names = []
        for j, bd in enumerate(BODIES):
            g = MASS[bd] / np.maximum(dist[:, j], 1e-6) ** p
            g = g / np.median(g)
            cols += [g * np.cos(L[:, j]), g * np.sin(L[:, j])]; names += [f'grav{p}_{bd}_cos', f'grav{p}_{bd}_sin']
        groups[f'grav{p}'] = (np.column_stack(cols), names)

    print("at: # free per-body", round(time.time()-t0), flush=True)
    flush_groups()
    # free per-body complex weights = cos/sin lon; harmonics up to k=4
    cols = []; names = []
    for j, bd in enumerate(BODIES):
        cols += [np.cos(L[:, j]), np.sin(L[:, j])]; names += [f'{bd}_cos1', f'{bd}_sin1']
    groups['body'] = (np.column_stack(cols), names)
    cols = []; names = []
    for k in (2, 3, 4):
        for j, bd in enumerate(BODIES):
            cols += [np.cos(k * L[:, j]), np.sin(k * L[:, j])]; names += [f'{bd}_cos{k}', f'{bd}_sin{k}']
    groups['harm'] = (np.column_stack(cols), names)

    print("at: # sidereal frame", round(time.time()-t0), flush=True)
    flush_groups()
    # sidereal frame (Lahiri): same body terms in sidereal longitudes (differs by ayanamsa rotation per person/time)
    ay = lahiri_ayanamsa(ut)
    Ls = (L - ay[:, None]) % (2 * np.pi)
    cols = []; names = []
    for k in (1, 2, 3):
        for j, bd in enumerate(BODIES):
            cols += [np.cos(k * Ls[:, j]), np.sin(k * Ls[:, j])]; names += [f'sid{k}_{bd}_cos', f'sid{k}_{bd}_sin']
    groups['sidereal'] = (np.column_stack(cols), names)

    print("at: # aspects", round(time.time()-t0), flush=True)
    flush_groups()
    # aspects: cos/sin of pairwise longitude differences (learned orb shapes via harmonics of the separation)
    cols = []; names = []
    for i in range(10):
        for j in range(i + 1, 10):
            d = L[:, i] - L[:, j]
            for k in (1, 2, 3):
                cols += [np.cos(k * d)]; names += [f'asp{k}_{BODIES[i]}_{BODIES[j]}']
    groups['aspect'] = (np.column_stack(cols), names)

    print("at: # dignities", round(time.time()-t0), flush=True)
    flush_groups()
    # dignities / rulership: sign index (tropical) one-hot per body -> learned sign embeddings
    cols = []; names = []
    for j, bd in enumerate(BODIES):
        sgn = np.floor(L[:, j] / (np.pi / 6)).astype(int) % 12
        for s in range(12):
            cols.append((sgn == s).astype(float)); names.append(f'sign_{bd}_{s}')
    groups['sign'] = (np.column_stack(cols), names)
    cols = []; names = []
    for j, bd in enumerate(BODIES):
        sgn = np.floor(Ls[:, j] / (np.pi / 6)).astype(int) % 12
        for s in range(12):
            cols.append((sgn == s).astype(float)); names.append(f'sidsign_{bd}_{s}')
    groups['sid_sign'] = (np.column_stack(cols), names)

    print("at: # retrograde flags", round(time.time()-t0), flush=True)
    flush_groups()
    # retrograde flags
    motion = np.angle(np.exp(1j * (e['Lp'].astype(np.float64) - e['Lm'].astype(np.float64))))
    cols = []; names = []
    for j, bd in enumerate(BODIES):
        if bd in ('Sun', 'Moon'): continue
        cols.append((motion[:, j] < 0).astype(float)); names.append(f'retro_{bd}')
    groups['retro'] = (np.column_stack(cols), names)

    print("at: # Moon phase", round(time.time()-t0), flush=True)
    flush_groups()
    # Moon phase, lunar nodes (mean node), eclipses near birth
    si = BODIES.index('Sun'); mi = BODIES.index('Moon')
    elong = L[:, mi] - L[:, si]
    T = (ut - 2451545.0) / 36525.0
    node = np.radians((125.04452 - 1934.136261 * T) % 360.0)  # mean ascending node (tropical)
    cols = []; names = []
    for k in (1, 2, 3, 4):
        cols += [np.cos(k * elong), np.sin(k * elong)]; names += [f'mphase_cos{k}', f'mphase_sin{k}']
    groups['moonphase'] = (np.column_stack(cols), names)
    cols = []; names = []
    for k in (1, 2):
        cols += [np.cos(k * node), np.sin(k * node)]; names += [f'node_cos{k}', f'node_sin{k}']
    dsun = np.abs(np.angle(np.exp(1j * (L[:, si] - node))))
    dsun = np.minimum(dsun, np.pi - dsun)  # distance of Sun to nearest node
    dmoon = np.abs(np.angle(np.exp(1j * (L[:, mi] - node))))
    dmoon = np.minimum(dmoon, np.pi - dmoon)
    phase_dist_new = np.abs(np.angle(np.exp(1j * elong)))
    phase_dist_full = np.abs(np.angle(np.exp(1j * (elong - np.pi))))
    solar_ecl = np.exp(-0.5 * (dsun / np.radians(15)) ** 2) * np.exp(-0.5 * (phase_dist_new / np.radians(10)) ** 2)
    lunar_ecl = np.exp(-0.5 * (dsun / np.radians(12)) ** 2) * np.exp(-0.5 * (phase_dist_full / np.radians(6)) ** 2)
    cols += [solar_ecl, lunar_ecl, dsun, dmoon]; names += ['solar_eclipse_prox', 'lunar_eclipse_prox', 'sun_node_dist', 'moon_node_dist']
    groups['nodes_eclipse'] = (np.column_stack(cols), names)

    print("at: # houses", round(time.time()-t0), flush=True)
    flush_groups()
    # houses / ascendant (09:00 local assumed; unknown tz -> missing, flagged)
    lat = b.birth_lat.values.astype(float); lon = b.birth_lon.values.astype(float)
    ok = known & np.isfinite(lat) & np.isfinite(lon)
    asc = np.zeros(n); mc = np.zeros(n)
    a_, m_ = ascendant(ut[ok], lon[ok], np.clip(lat[ok], -66, 66))
    asc[ok] = a_; mc[ok] = m_
    cols = []; names = []
    for k in (1, 2, 3):
        cols += [np.where(ok, np.cos(k * asc), 0), np.where(ok, np.sin(k * asc), 0)]; names += [f'asc_cos{k}', f'asc_sin{k}']
        cols += [np.where(ok, np.cos(k * mc), 0), np.where(ok, np.sin(k * mc), 0)]; names += [f'mc_cos{k}', f'mc_sin{k}']
    # whole-sign house of each body relative to ascendant sign
    asc_sign = np.floor(asc / (np.pi / 6))
    for j, bd in enumerate(BODIES):
        h = (np.floor(L[:, j] / (np.pi / 6)) - asc_sign) % 12
        for hh in range(12):
            cols.append((ok & (h == hh)).astype(float)); names.append(f'house_{bd}_{hh}')
    cols.append((~ok).astype(float)); names.append('no_birthplace_coords')
    groups['houses'] = (np.column_stack(cols), names)

    print("at: # numerology:", round(time.time()-t0), flush=True)
    flush_groups()
    # numerology: day, month, life path, personal year (day + month + current year ... use birth year), name numbers
    dob = pd.to_datetime(b.dob)
    day = dob.dt.day.values; month = dob.dt.month.values; year = dob.dt.year.values
    daynum = 1 + ((day - 1) % 9)
    monthnum = np.array([dred(m) for m in month])
    lp = np.array([dred(dred(m) + dred(dd) + dred(sum(int(c) for c in str(y)))) for m, dd, y in zip(month, day, year)])
    py = np.array([dred(dred(m) + dred(dd) + dred(sum(int(c) for c in str(y)))) for m, dd, y in zip(month, day, year)])  # personal year at birth = life path
    cols = []; names = []
    for k in range(1, 10):
        cols.append((daynum == k).astype(float)); names.append(f'day_{k}')
    for k in range(1, 10):
        cols.append((monthnum == k).astype(float)); names.append(f'month_{k}')
    for k in range(1, 10):
        cols.append((lp == k).astype(float)); names.append(f'lp_{k}')
    for k in range(1, 32):
        cols.append((day == k).astype(float)); names.append(f'dom_{k}')
    groups['numerology'] = (np.column_stack(cols), names)
    print("at: nm = b.name", round(time.time()-t0), flush=True)
    flush_groups()
    nm = b.name.fillna('').values
    chal = np.array([name_number(s, CHALDEAN) for s in nm]); pyth = np.array([name_number(s, PYTH) for s in nm])
    cols = []; names = []
    for k in range(0, 10):
        cols.append((chal == k).astype(float)); names.append(f'chaldean_name_{k}')
    for k in range(0, 10):
        cols.append((pyth == k).astype(float)); names.append(f'pythag_name_{k}')
    groups['name_numerology'] = (np.column_stack(cols), names)

    print("at: # birth-year", round(time.time()-t0), flush=True)
    flush_groups()
    # birth-year smooth spline (control / learned year function)
    from sklearn.preprocessing import SplineTransformer
    spl = SplineTransformer(n_knots=12, degree=3, knots='quantile', include_bias=True)
    tr = (b.wd_split == 'wd_train').values
    spl.fit(year[tr][:, None])
    Ys = spl.transform(year[:, None])
    groups['year'] = (Ys, [f'year_spl{k}' for k in range(Ys.shape[1])])
    # country one-hot (top countries + other) as control
    cty = b.country.values
    top = pd.Series(cty[tr]).value_counts().index[:60]
    cols = [(cty == c).astype(float) for c in top]
    cols.append((~pd.Series(cty).isin(top)).astype(float).values)
    groups['country'] = (np.column_stack(cols), [f'cty_{c}' for c in top] + ['cty_other'])

    flush_groups()
    for g, (X, names) in groups.items():
        np.save(OUT + g + '.npy', np.asarray(X, np.float32))
        meta[g] = names
        json.dump(meta, open(OUT + 'meta.json', 'w'), indent=1)
        print('saved', g, np.shape(X), round(time.time() - t0), flush=True)
    json.dump(meta, open(OUT + 'meta.json', 'w'), indent=1)
    print(json.dumps({g: len(v) for g, v in meta.items()}), 'sec', round(time.time() - t0))


if __name__ == '__main__':
    main()
