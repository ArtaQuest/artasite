#!/usr/bin/env python3
"""Build astronomical / calendar labels for both datasets.

Birth instant: 09:00 local civil time at the birthplace, using the birthplace IANA timezone from the
offline gazetteer in research/chrono-phasor/data/chrono_data.py (full place, then comma segments);
UTC when the place cannot be resolved. No LST clamping (that clamp belongs to the day-number phasor).

Labels
- season_north (no-flip): exact equinox/solstice instants of each year (skyfield de421, UTC).
  0 spring (Mar equinox..Jun solstice), 1 summer, 2 autumn, 3 winter.
- season_hemi (primary): for Southern-Hemisphere birth countries swap spring<->autumn, summer<->winter.
- daynum: 1 + ((day-1) mod 9), classes 0..8.
- sun_trop: floor(lambda_sun / 30), apparent geocentric tropical ecliptic longitude of the Sun (skyfield).
- sun_sid: floor(((lambda_sun - ayanamsa_Lahiri) mod 360) / 30); Lahiri ayanamsa = 23.85709 deg at J2000
  plus IAU 2006 (P03) general precession p_A(T).
- lifepath: reduce month, day, year digit sums separately to 1..9 (masters reduced), sum, reduce to 1..9.
- occupation: normalized profession (gendered forms stripped, platform variants merged).
"""
import sys, json, datetime as dt
from zoneinfo import ZoneInfo
import numpy as np, pandas as pd
from skyfield.api import load
from skyfield import almanac
from skyfield.framelib import ecliptic_frame

sys.path[:0] = ['/workspace/artasite/research/chrono-phasor/data']
import chrono_data as cd

OUT = '/workspace/gender_fb/season_astro/'
ts = load.timescale()
eph = load(OUT + 'de421.bsp')

SOUTH = {'australia','new zealand','south africa','argentina','chile','uruguay','paraguay','bolivia','peru',
         'brazil','indonesia','zimbabwe','zambia','mozambique','namibia','botswana','madagascar','angola',
         'fiji','papua new guinea','lesotho','eswatini','swaziland','malawi','east timor','timor-leste',
         'mauritius','tanzania','samoa','tonga','vanuatu','new caledonia','reunion'}
US_STATES = {'alabama','alaska','arizona','arkansas','california','colorado','connecticut','delaware','florida','georgia',
 'hawaii','idaho','illinois','indiana','iowa','kansas','kentucky','louisiana','maine','maryland','massachusetts',
 'michigan','minnesota','mississippi','missouri','montana','nebraska','nevada','new hampshire','new jersey',
 'new mexico','new york','north carolina','north dakota','ohio','oklahoma','oregon','pennsylvania','rhode island',
 'south carolina','south dakota','tennessee','texas','utah','vermont','virginia','washington','west virginia',
 'wisconsin','wyoming','district of columbia',
 'al','ak','az','ar','ca','co','ct','de','fl','ga','hi','id','il','in','ia','ks','ky','la','me','md','ma','mi','mn',
 'ms','mo','mt','ne','nv','nh','nj','nm','ny','nc','nd','oh','ok','or','pa','ri','sc','sd','tn','tx','ut','vt','va',
 'wa','wv','wi','wy','dc'}
UK = {'england','scotland','wales','northern ireland','guernsey','jersey','isle of man'}
EXTRA_TZ = {'kosovo':'Europe/Belgrade','pristina':'Europe/Belgrade','somalia':'Africa/Mogadishu','cameroon':'Africa/Douala',
 'guyana':'America/Guyana','grenada':'America/Grenada','mali':'Africa/Bamako','burkina faso':'Africa/Ouagadougou',
 'democratic republic of the congo':'Africa/Kinshasa','republic of the congo':'Africa/Brazzaville','angola':'Africa/Luanda',
 'mauritania':'Africa/Nouakchott','tanzania':'Africa/Dar_es_Salaam','zanzibar city':'Africa/Dar_es_Salaam',
 'aruba':'America/Aruba','gambia':'Africa/Banjul','the gambia':'Africa/Banjul','uganda':'Africa/Kampala',
 'afghanistan':'Asia/Kabul','zimbabwe':'Africa/Harare','rhode island':'America/New_York','new hampshire':'America/New_York',
 'maine':'America/New_York','montana':'America/Denver','delaware':'America/New_York','west virginia':'America/New_York',
 'vermont':'America/New_York','south dakota':'America/Chicago','palestine':'Asia/Hebron','sierra leone':'Africa/Freetown',
 'senegal':'Africa/Dakar','haiti':'America/Port-au-Prince','myanmar':'Asia/Yangon','rwanda':'Africa/Kigali',
 'barbados':'America/Barbados','guam':'Pacific/Guam','eswatini':'Africa/Mbabane','isle of man':'Europe/Isle_of_Man',
 'monaco':'Europe/Monaco','monte carlo':'Europe/Monaco','yugoslavia':'Europe/Belgrade','montenegro':'Europe/Podgorica',
 'pr':'America/Puerto_Rico','puerto rico':'America/Puerto_Rico','san juan':'America/Puerto_Rico'}

def resolve_place(place):
    p = str(place or '').strip()
    g = cd.geocode_place(p) if p else None
    tz = g[1] if g is not None else None
    parts = [s.strip().lower() for s in p.split(',') if s.strip()]
    if tz is None:
        for c in [p.lower()] + parts[::-1]:
            c2 = c.replace('birthplace.', '')
            if c2 in EXTRA_TZ:
                tz = EXTRA_TZ[c2]; break
    country = parts[-1] if parts else ''
    if country in US_STATES or (len(parts) > 1 and parts[-1] in ('united states','usa','us')):
        country = 'united states'
    elif country in UK:
        country = 'united kingdom'
    if country == 'birthplace.burkina faso':
        country = 'burkina faso'
    return tz, country

def lahiri(jd_tt):
    T = (jd_tt - 2451545.0) / 36525.0
    pA = 5028.796195*T + 1.1054348*T**2 + 0.00007964*T**3 - 0.000023857*T**4 - 0.0000000383*T**5
    return 23.85709 + pA / 3600.0

def dred(n):
    while n > 9:
        n = sum(int(c) for c in str(n))
    return n

def lifepath(y, m, d):
    return dred(dred(m) + dred(d) + dred(sum(int(c) for c in str(y))))

OCC_MAP_SOCIAL = {'tiktok star','youtube star','instagram star','twitch star','social media star','vlogger','vine star'}
def norm_occ(p):
    s = str(p or '').strip().lower()
    if not s or s == 'other' or s == 'nan':
        return None
    if s in OCC_MAP_SOCIAL:
        return 'Social Media Star'
    rep = [('actress','actor'), ('comedienne','comedian'), ('heroine','hero'), ('congresswoman','politician'),
           ('businesswoman','entrepreneur'), ('businessman','entrepreneur'), ('sportswoman','athlete'), ('sportsman','athlete')]
    for a, b in rep:
        s = s.replace(a, b)
    if s in ('tv actor','movie actor','stage actor','soap opera actor','voice actor','film actor'):
        return 'Actor (' + s.split()[0].upper().replace('SOAP','soap').replace('VOICE','voice').replace('STAGE','stage').replace('MOVIE','movie').replace('TV','TV') + ')'
    if s.endswith(' singer') or s in ('rapper','singer'):
        return 'Singer/Rapper'
    if s in ('novelist','non-fiction author','young adult author','poet','author','writer','screenwriter'):
        return 'Writer'
    if s in ('blogger',):
        return 'Blogger'
    return s[:1].upper() + s[1:]

def build(df, idcol, name):
    rows = []
    y0 = int(pd.to_datetime(df.dob, errors='coerce').dt.year.min()) - 1
    y1 = int(pd.to_datetime(df.dob, errors='coerce').dt.year.max()) + 2
    t, y = almanac.find_discrete(ts.utc(y0, 1, 1), ts.utc(y1, 1, 1), almanac.seasons(eph))
    ev_jd = np.array([ti.ut1 for ti in t]); ev_k = np.array(y)
    stats = dict(n=len(df), missing_dob=0, tz_known=0, tz_utc_fallback=0, south=0)
    for _, r in df.iterrows():
        dob = str(r.dob)[:10] if pd.notna(r.dob) else ''
        rec = {idcol: r[idcol]}
        try:
            d = dt.date.fromisoformat(dob)
        except Exception:
            stats['missing_dob'] += 1
            rows.append(rec); continue
        tz, country = resolve_place(r.place_of_birth)
        if tz is None:
            stats['tz_utc_fallback'] += 1; tz_used = 'UTC'
        else:
            stats['tz_known'] += 1; tz_used = tz
        local = dt.datetime(d.year, d.month, d.day, 9, 0, tzinfo=ZoneInfo(tz_used))
        utc = local.astimezone(dt.timezone.utc)
        tsf = ts.from_datetime(utc)
        i = np.searchsorted(ev_jd, tsf.ut1, side='right') - 1
        season = int(ev_k[i])
        south = country in SOUTH
        stats['south'] += south
        app = eph['earth'].at(tsf).observe(eph['sun']).apparent()
        _, lon, _ = app.frame_latlon(ecliptic_frame)
        lam = float(lon.degrees) % 360.0
        ay = lahiri(tsf.tt)
        rec.update(dob=dob, birth_utc=utc.isoformat(), tz=tz_used, country=country, south=int(south),
                   season_north=season, season_hemi=((season + 2) % 4 if south else season),
                   daynum=1 + ((d.day - 1) % 9) - 1,
                   sun_lon=lam, ayanamsa=ay, sun_trop=int(lam // 30), sun_sid=int(((lam - ay) % 360.0) // 30),
                   lifepath=lifepath(d.year, d.month, d.day) - 1,
                   birth_year=d.year, birth_month=d.month, birth_day=d.day,
                   occupation=norm_occ(r.profession), profession_raw=r.profession)
        rows.append(rec)
    out = pd.DataFrame(rows)
    out.to_csv(OUT + f'labels_{name}.csv', index=False)
    ok = out.dropna(subset=['season_north'])
    diff = (ok.sun_trop != ok.sun_sid)
    shift = ((ok.sun_trop - ok.sun_sid) % 12)
    stats.update(tropical_vs_sidereal_differ=float(diff.mean()),
                 shift_counts={int(k): int(v) for k, v in shift.value_counts().items()},
                 season_north_counts=ok.season_north.astype(int).value_counts().sort_index().tolist(),
                 season_hemi_counts=ok.season_hemi.astype(int).value_counts().sort_index().tolist(),
                 flip_changed=int((ok.season_north != ok.season_hemi).sum()),
                 south_countries=ok[ok.south == 1].country.value_counts().to_dict(),
                 lifepath_counts=(ok.lifepath.astype(int) + 1).value_counts().sort_index().to_dict(),
                 sun_trop_counts=ok.sun_trop.astype(int).value_counts().sort_index().tolist())
    print(name, json.dumps(stats, default=str))
    return stats

if __name__ == '__main__':
    new = pd.read_csv('/workspace/gender_fb/clean/clean_people.csv')
    b = pd.read_pickle('/workspace/cp_work/clean/people_base.pkl').reset_index(drop=True)
    cp = pd.read_csv('/workspace/cp_work/clean/clean_people.csv')
    cp = cp[cp.keep_final.astype(str) == 'True']
    old = b.merge(cp[['person_id', 'split']].rename(columns={'split': 'split_c'}), left_on='pid', right_on='person_id', how='inner').reset_index(drop=True)
    assert len(old) == 25175
    old['split'] = old.split_c
    S = {'new_v2': build(new, 'slug', 'new_v2'), 'old_female': build(old, 'pid', 'old_female')}
    json.dump(S, open(OUT + 'label_stats.json', 'w'), indent=1, default=str)
