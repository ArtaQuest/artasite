# Continuous Astro-Numerology Feature Set (2,242 Features)

All **2,242 features** in `astro_features.py` (`build_continuous_features`) are **100% continuous** (zero one-hot or binary indicator encodings). Every feature is derived strictly from birth date, assumed 09:00 local birth time, and birth place (with name numerology kept strictly separate).

## Astrological Points Covered (20 Total)
- **10 Ephemeris Bodies**: Sun, Moon, Mercury, Venus, Mars, Jupiter, Saturn, Uranus, Neptune, Pluto (exact ecliptic longitudes, distances, and daily angular speeds `dλ/dt` from `ut ± 0.5d`).
- **4 Calculated Lunar / Minor Points**: Mean North Node (Rahu), True North Node (Meeus analytical perturbation), South Node (Ketu = True Node + 180°), Mean Black Moon Lilith (Lunar Apogee), plus **Chiron** (J2000 analytical geocentric Keplerian elements).
- **6 Chart Angles & Lots** (at 09:00 local where coordinates known, smoothly weighted by coordinate availability): Ascendant (ASC), Midheaven (MC), Descendant (DSC), Imum Coeli (IC), Vertex, and Part of Fortune (`ASC + Moon - Sun`).

## Feature Groups & Exact Counts

| # | Group Name | Count | Continuous Encoding |
|---|---|---:|---|
| 1 | `tropical_harmonics_k1_6` | 228 | `cos(k·λ), sin(k·λ)` for `k = 1..6` across 19 tropical points |
| 2 | `sidereal_lahiri_harmonics_k1_3` | 114 | `cos(k·λ_sid), sin(k·λ_sid)` for `k = 1..3` (Lahiri ayanamsa) across 19 points |
| 3 | `smooth_tropical_signs_7pts` | 84 | von Mises soft sign membership (`κ = 8`) around the 12 zodiac sign centers for Sun, Moon, Mercury, Venus, Mars, ASC, MC |
| 4 | `degree_and_decan_phases_15pts` | 60 | Continuous degree-within-sign `cos/sin(12·λ)` and decan phase `cos/sin(36·λ)` for 15 points |
| 5 | `smooth_nakshatras_sun_moon_asc` | 81 | von Mises soft membership (`κ = 12`) over 27 sidereal Vedic Nakshatras for Sun, Moon, ASC |
| 6 | `nakshatra_and_pada_phases_11pts` | 44 | Continuous Nakshatra phase `cos/sin(27·λ_sid)` and Pada phase `cos/sin(108·λ_sid)` for 10 bodies + ASC |
| 7 | `lunar_mansions_28` | 32 | von Mises soft membership (`κ = 12`) over 28 Lunar Mansions for Moon + `cos/sin(28·λ_sid)` for Moon & Sun |
| 8 | `house_angle_offsets_10bodies` | 80 | Continuous angular offset `cos/sin(λ - angle)` from ASC, MC, DSC, IC for all 10 bodies |
| 9 | `placidus_12cusp_proximity_7bodies` | 84 | Smooth Gaussian proximity (`σ = 15°`) to all 12 Placidus house cusps (iterative Placidus solver) for 7 classical bodies |
| 10 | `whole_sign_house_phase_10bodies` | 20 | Continuous whole-sign house phase `cos/sin(λ - sign_start(ASC))` for 10 bodies |
| 11 | `speeds_retrograde_stations_11pts` | 44 | Signed daily speed `v`, normalized speed `v/v̄`, smooth retrograde `tanh(-2v/v̄)`, station proximity `exp(-2(v/v̄)²)` for 10 bodies + Chiron |
| 12 | `distance_ra_dec_oob_10bodies` | 70 | Distance `r`, `1/r`, `1/r²`, equatorial `cos(RA), sin(RA), Dec`, and continuous out-of-bounds `softplus((|Dec| - 23.439°)/1°)` for 10 bodies |
| 13 | `combustion_and_cazimi_10pts` | 20 | Smooth Gaussian Combustion (`σ = 8.5°`) and Cazimi (`σ = 0.283°`) kernels to Sun for 9 non-Sun bodies + Chiron |
| 14 | `continuous_dignities_10bodies` | 74 | Smooth Gaussian/cosine scores for Domicile, Exaltation, Detriment, Fall, Triplicity, Terms, and Chaldean Faces for 10 bodies + 4 chart-wide totals |
| 15 | `element_modality_hemisphere_ruler_dispositor` | 29 | Soft Fire/Earth/Air/Water (4) & Cardinal/Fixed/Mutable (3) sums; E/W, N/S, diurnal, MC/IC hemisphere emphasis (5); soft-weighted Chart Ruler placement/speed/dignity/house (5); 4-step continuous Dispositor Chain stationary weights (10), final-dispositor concentration (1), and continuous Mutual Reception score (1) |
| 16 | `moon_phase_voc_eclipses` | 21 | Lunar elongation `cos/sin(k·(Moon-Sun))` `k=1..6` (12), illumination & waxing/waning (2), continuous Void-of-Course Moon score (3), solar/lunar eclipse Gaussian kernels & node distances (4) |
| 17 | `major_aspects_5types_101pairs` | 505 | Smooth Gaussian orb-weighted strengths for all 5 major aspects — Conjunction (0°, orb 8°), Sextile (60°, 5°), Square (90°, 7°), Trine (120°, 7°), Opposition (180°, 8°) — across 101 pairs (14 primary points + MC vs 10 bodies) |
| 18 | `applying_separating_101pairs` | 101 | Continuous signed applying/separating rate `-tanh(5·Δλ)·tanh(50·Δv)` weighted by strongest major aspect across all 101 pairs |
| 19 | `minor_aspects_8types_45pairs` | 360 | Smooth Gaussian orb-weighted strengths for all 8 minor aspects — Semisextile (30°), Semisquare (45°), Quintile (72°), Sesquiquadrate (135°), Biquintile (144°), Quincunx (150°), Septile (51.43°), Novile (40°) — across all 45 body pairs |
| 20 | `parallels_contraparallels_45pairs` | 90 | Smooth declination Parallel (`σ = 1.2°`) and Contraparallel (`σ = 1.2°`) across all 45 body pairs |
| 21 | `aspect_patterns_7types` | 14 | Continuous matrix-product sum & max strengths for Grand Trine, T-Square, Grand Cross, Yod, Stellium, Kite, and Mystic Rectangle |
| 22 | `continuous_numerology_and_trackb` | 24 | Cyclic `cos/sin(k·2π(n-1)/9)` (`k=1,2`) for Day Number, Month Number, Year Root, Life Path (16); smooth Master Number (11/22/33) kernels (3); Track B canonical `Re, Im, r, cos θ, sin θ` (5) |
| 23 | `continuous_calendar_and_time` | 31 | Normalized birth year, Julian day, fractional year (3); cyclic DOY `k=1..6` (12), month `k=1..3` (6), day `k=1..3` (6), DOW `k=1..2` (4) |
| 24 | `continuous_birthplace_and_oof_te` | 32 | Continuous coordinates `lat, lon, x_geo, y_geo, z_geo, |lat|, has_coords, utc_offset, has_tz, is_fb, bp/cty/tz log-freq` (13) + 19 leak-free 5-fold OOF smoothed target encodings (19) |
| | **TOTAL** | **2,242** | **100% Continuous Float32** |
