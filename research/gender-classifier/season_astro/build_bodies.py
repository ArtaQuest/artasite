#!/usr/bin/env python3
"""Add sidereal (Lahiri) sign labels for Moon, Mercury, Venus, Mars, Jupiter, Saturn, Uranus, Neptune,
Pluto and Rahu (mean lunar node) to the existing label files, and drop the Western tropical Sun sign.

Position: geocentric apparent ecliptic longitude of date (skyfield, de421; all birth dates 1916-2022 are
inside its 1899-2053 range), at 09:00 local civil time at the birthplace (same instant as build_labels.py).
Sidereal longitude = (lambda - Lahiri ayanamsa) mod 360; sign = floor(sidereal / 30).
Rahu: mean ascending lunar node referred to the mean equinox of date (Meeus, Astronomical Algorithms, ch. 47).
Moon sensitivity: Moon sidereal sign also computed at 00:00 and 23:59 local time on the birth date.
"""
import datetime as dt, json, sys
from zoneinfo import ZoneInfo
import numpy as np, pandas as pd
from skyfield.api import load
from skyfield.framelib import ecliptic_frame

OUT = '/workspace/gender_fb/season_astro/'
sys.path.insert(0, OUT)
ts = load.timescale()
eph = load(OUT + 'de421.bsp')
BODIES = {'moon': 'moon', 'mercury': 'mercury', 'venus': 'venus', 'mars': 'mars', 'jupiter': 'jupiter barycenter',
          'saturn': 'saturn barycenter', 'uranus': 'uranus barycenter', 'neptune': 'neptune barycenter', 'pluto': 'pluto barycenter'}

def lahiri(jd_tt):
    T = (jd_tt - 2451545.0) / 36525.0
    pA = 5028.796195*T + 1.1054348*T**2 + 0.00007964*T**3 - 0.000023857*T**4 - 0.0000000383*T**5
    return 23.85709 + pA / 3600.0

def mean_node(jd_tt):
    T = (jd_tt - 2451545.0) / 36525.0
    return (125.0445479 - 1934.1362891 * T + 0.0020754 * T**2 + T**3 / 467441.0 - T**4 / 60616000.0) % 360.0

def lon_of(body, t):
    _, lon, _ = eph['earth'].at(t).observe(eph[body]).apparent().frame_latlon(ecliptic_frame)
    return np.asarray(lon.degrees) % 360.0

def local_times(df, hour, minute):
    out = []
    for dob, tz in zip(df.dob, df.tz):
        d = dt.date.fromisoformat(str(dob)[:10])
        out.append(dt.datetime(d.year, d.month, d.day, hour, minute, tzinfo=ZoneInfo(tz)).astimezone(dt.timezone.utc))
    return ts.from_datetimes(out)

def add(name):
    df = pd.read_csv(OUT + f'labels_{name}.csv')
    if 'sun_trop' in df.columns:
        df = df.drop(columns=['sun_trop'])
    ok = df.dob.notna().values
    sub = df[ok]
    t9 = ts.from_datetimes([dt.datetime.fromisoformat(s) for s in sub.birth_utc])
    ay = lahiri(t9.tt)
    # check consistency with stored Sun sidereal sign
    sun_sid = (lon_of('sun', t9) - ay) % 360.0 // 30
    agree = float((sun_sid == sub.sun_sid.values).mean())
    for b, key in BODIES.items():
        sid = (lon_of(key, t9) - ay) % 360.0
        df.loc[ok, f'sid_{b}'] = sid // 30
        df.loc[ok, f'sidlon_{b}'] = sid
    rahu = (mean_node(t9.tt) - ay) % 360.0
    df.loc[ok, 'sid_rahu'] = rahu // 30
    df.loc[ok, 'sidlon_rahu'] = rahu
    for tag, (hh, mm) in {'0000': (0, 0), '2359': (23, 59)}.items():
        tt = local_times(sub, hh, mm)
        sid = (lon_of('moon', tt) - lahiri(tt.tt)) % 360.0
        df.loc[ok, f'sid_moon_{tag}'] = sid // 30
    df.to_csv(OUT + f'labels_{name}_bodies.csv', index=False)
    return df, agree

if __name__ == '__main__':
    S = {}
    for name in ['new_v4', 'old_female']:
        df, agree = add(name)
        ok = df.dob.notna()
        d = df[ok]
        st = dict(n=len(df), with_dob=int(ok.sum()), sun_sid_agreement_with_previous=agree)
        for b in ['sun_sid'] + [f'sid_{b}' for b in BODIES] + ['sid_rahu']:
            st[b + '_counts'] = d[b].astype(int).value_counts().sort_index().reindex(range(12), fill_value=0).tolist()
        st['moon_change_0000'] = float((d.sid_moon_0000 != d.sid_moon).mean())
        st['moon_change_2359'] = float((d.sid_moon_2359 != d.sid_moon).mean())
        st['moon_change_either'] = float(((d.sid_moon_0000 != d.sid_moon) | (d.sid_moon_2359 != d.sid_moon)).mean())
        # distance of Moon from the nearest sign boundary (deg)
        lon = d.sidlon_moon.values
        dist = np.minimum(lon % 30, 30 - lon % 30)
        st['moon_within_2deg_of_boundary'] = float((dist < 2).mean())
        # birth-year predictability of each body: fit on all rows, year -> majority sign (in-sample upper bound),
        # plus mutual information style: accuracy of predicting sign from birth year by majority vote per year
        yr = d.birth_year.astype(int)
        for b in ['sun_sid', 'sid_moon'] + [f'sid_{b}' for b in list(BODIES)[1:]] + ['sid_rahu']:
            tab = pd.crosstab(yr, d[b].astype(int))
            st[b + '_year_majority_acc'] = float(tab.max(axis=1).sum() / tab.values.sum())
            st[b + '_majority_class_acc'] = float(d[b].value_counts().max() / len(d))
        S[name] = st
        print(name, json.dumps(st))
    json.dump(S, open(OUT + 'label_stats_bodies.json', 'w'), indent=1)
