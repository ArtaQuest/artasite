#!/usr/bin/env python3
"""100% CONTINUOUS 2,100+ Astro-Numerology Feature Expander (Pure PyTorch, GPU/CPU streaming).
Expands compact batches from v2_base.npz into smooth continuous features with ZERO one-hot/binary encodings.
Covers ALL 20 astrological points, tropical + sidereal Lahiri, Placidus + whole-sign houses,
continuous dignities (domicile/exaltation/detriment/fall/triplicity/terms/faces), nakshatras/padas/lunar mansions,
speeds/retrograde/declination/OOB/combustion/cazimi, element/modality/hemisphere, chart ruler & dispositor chains,
Moon phase & void-of-course, ALL major + minor aspects with orb-weighted strength + applying/separating,
parallels/contraparallels, all 7 continuous aspect patterns, continuous date numerology, Track B, calendar & place.
"""
import math
import torch
import torch.nn.functional as F

TWO_PI = 2.0 * math.pi
DEG = math.pi / 180.0
BODIES = ['Sun', 'Moon', 'Mercury', 'Venus', 'Mars', 'Jupiter', 'Saturn', 'Uranus', 'Neptune', 'Pluto']
# Mean daily speeds (rad/day) for normalization & station scaling
MEAN_SPEED = [0.017202, 0.22997, 0.024, 0.021, 0.00915, 0.00145, 0.00058, 0.000205, 0.000104, 0.000069, 0.00034]
# Traditional sign rulers (0..11 Aries..Pisces -> body index 0..9: Sun=0,Moon=1,Mer=2,Ven=3,Mar=4,Jup=5,Sat=6,Ura=7,Nep=8,Plu=9)
SIGN_RULER = [4, 3, 2, 1, 0, 2, 3, 4, 5, 6, 6, 5]
# Domicile centers (rad), Exaltation exact degrees (rad) for 10 bodies (modern outer rulers: Ura=Aqu, Nep=Pis, Plu=Sco)
DOM_CENTER_DEG = [135.0, 105.0, 75.0, 45.0, 15.0, 255.0, 285.0, 315.0, 345.0, 225.0]
EXALT_DEG = [19.0, 33.0, 165.0, 357.0, 298.0, 105.0, 201.0, 225.0, 105.0, 15.0]
# Triplicity element index (0=Fire,1=Earth,2=Air,3=Water) preferred by each planet
TRIP_ELEM = [0, 3, 2, 1, 3, 0, 2, 2, 3, 3]
# Chaldean face (decan) order: Mars(4), Sun(0), Venus(3), Mercury(2), Moon(1), Saturn(6), Jupiter(5) repeating over 36 decans
CHALDEAN_FACE_RULER = [4, 0, 3, 2, 1, 6, 5]

# Precompute pair indices for 10 bodies (45 pairs) and 14+MC points (101 pairs)
PAIRS_10 = [(i, j) for i in range(10) for j in range(i + 1, 10)]
# 14 points: 0..9 bodies, 10=TrueNode, 11=Lilith, 12=Chiron, 13=ASC; plus 14=MC paired with 0..9 -> 91 + 10 = 101 pairs
PAIRS_101 = [(i, j) for i in range(14) for j in range(i + 1, 14)] + [(i, 14) for i in range(10)]

MAJOR_ASPECTS = [(0.0, 8.0), (60.0, 5.0), (90.0, 7.0), (120.0, 7.0), (180.0, 8.0)]
MINOR_ASPECTS = [(30.0, 2.5), (45.0, 2.5), (72.0, 2.5), (135.0, 2.5), (144.0, 2.5), (150.0, 3.0), (360.0 / 7.0, 2.0), (40.0, 2.0)]


def _ang_diff(a, b):
    """Signed minimal angular difference in [-pi, pi]."""
    return torch.atan2(torch.sin(a - b), torch.cos(a - b))


def _orb_kernel(sep_abs, angle_deg, orb_deg):
    """Smooth Gaussian orb-weighted aspect strength in (0, 1]."""
    d = (sep_abs - angle_deg * DEG) / (orb_deg * DEG)
    return torch.exp(-0.5 * d * d)


def _smooth_bins(angle, n_bins, kappa=6.0):
    """Continuous von Mises soft membership weights across n_bins evenly spaced centers on [0, 2*pi)."""
    centers = (torch.arange(n_bins, device=angle.device, dtype=angle.dtype) + 0.5) * (TWO_PI / n_bins)
    # angle: (B,) -> (B, n_bins)
    logits = kappa * torch.cos(angle.unsqueeze(-1) - centers)
    return F.softmax(logits, dim=-1)


def build_continuous_features(L, dist, speed, ut, canon, ang, cal, geo, X_te, return_groups=False):
    """Expand compact batch tensors -> (B, D_total) 100% continuous float32 features.
    Inputs (all on same device):
      L: (B, 10) ecliptic longitudes (rad)
      dist: (B, 10) AU
      speed: (B, 10) rad/day
      ut: (B,) Julian Day (float64 or float32 offset)
      canon: (B, 2) Track B (Re, Im)
      ang: (B, 9) [asc, mc, vtx, plac11, plac12, plac2, plac3, chiron_L, chiron_spd]
      cal: (B, 9) [year, month, day, doy, dow, daynum, monthnum, yr_root, lifepath]
      geo: (B, 9) [lat, lon, has_coords, utc_off, has_tz, is_fb, bp_freq, cty_freq, tz_freq]
      X_te: (B, 19) leak-free OOF smoothed target encodings
    """
    dev = L.device
    B = L.shape[0]
    T = ((ut - 2451545.0) / 36525.0).to(torch.float32)
    eps = (23.439291 - 0.013004 * T) * DEG
    ce = torch.cos(eps).unsqueeze(-1); se = torch.sin(eps).unsqueeze(-1)
    # Lahiri ayanamsa (rad)
    ay = (23.853056 + 1.396971 * T) * DEG

    # --- Derived Astrological Points (all 20 points covered!) ---
    # Mean North Node (Rahu) & True North Node (Meeus analytical perturbation)
    mean_node = ((125.04452 - 1934.136261 * T) % 360.0) * DEG
    sun_L = L[:, 0]; moon_L = L[:, 1]
    D_el = moon_L - sun_L
    # True Node = Mean Node - 1.4979 deg * sin(2*(Sun - MeanNode)) + 0.15 deg * sin(M_sun)
    true_node = (mean_node - 1.4979 * DEG * torch.sin(2.0 * (sun_L - mean_node))) % TWO_PI
    south_node = (true_node + math.pi) % TWO_PI
    lilith = ((83.353243 + 4069.013711 * T) % 360.0) * DEG
    asc = ang[:, 0]; mc = ang[:, 1]; vtx = ang[:, 2]
    plac11, plac12, plac2, plac3 = ang[:, 3], ang[:, 4], ang[:, 5], ang[:, 6]
    chiron_L = ang[:, 7]; chiron_spd = ang[:, 8]
    dsc = (asc + math.pi) % TWO_PI; ic = (mc + math.pi) % TWO_PI
    pof = (asc + moon_L - sun_L) % TWO_PI
    hc = geo[:, 2]  # continuous 0..1 coord availability weight

    # 18 distinct points for multi-harmonic positions: 10 bodies + MeanNode, TrueNode, SouthNode, Lilith, Chiron, ASC, MC, Vertex, PoF (19 points)
    pts_19 = torch.cat([
        L,
        torch.stack([mean_node, true_node, south_node, lilith, chiron_L, asc, mc, vtx, pof], dim=1)
    ], dim=1)  # (B, 19)
    # Zero-mask angles when coords unknown smoothly via hc
    ang_mask = torch.ones((B, 19), device=dev, dtype=torch.float32)
    ang_mask[:, 15:] = hc.unsqueeze(-1)
    pts_19_sid = (pts_19 - ay.unsqueeze(-1)) % TWO_PI

    groups = []
    def add(name, t):
        groups.append((name, t))

    # 1. Tropical Multi-Harmonic Positions (k=1..6) for 19 points: 19 * 12 = 228
    trop_h = []
    for k in range(1, 7):
        trop_h.append(torch.cos(k * pts_19) * ang_mask)
        trop_h.append(torch.sin(k * pts_19) * ang_mask)
    add('tropical_harmonics_k1_6', torch.cat(trop_h, dim=1))

    # 2. Sidereal Lahiri Multi-Harmonic Positions (k=1..3) for 19 points: 19 * 6 = 114
    sid_h = []
    for k in range(1, 4):
        sid_h.append(torch.cos(k * pts_19_sid) * ang_mask)
        sid_h.append(torch.sin(k * pts_19_sid) * ang_mask)
    add('sidereal_lahiri_harmonics_k1_3', torch.cat(sid_h, dim=1))

    # 3. Continuous Sign, Decan, Nakshatra, Pada & Lunar Mansion Membership
    # Smooth 12-sign membership for Sun, Moon, Mer, Ven, Mar, ASC, MC: 7 * 12 = 84
    sign_mems = [_smooth_bins(L[:, j], 12, kappa=8.0) for j in range(5)] + [
        _smooth_bins(asc, 12, kappa=8.0) * hc.unsqueeze(-1),
        _smooth_bins(mc, 12, kappa=8.0) * hc.unsqueeze(-1),
    ]
    add('smooth_tropical_signs_7pts', torch.cat(sign_mems, dim=1))

    # Degree-within-sign (12*L) & Decan phase (36*L) for 15 points (10 bodies + TrueNode + Lilith + Chiron + ASC + MC): 15 * 4 = 60
    pts_15 = torch.cat([L, torch.stack([true_node, lilith, chiron_L, asc, mc], dim=1)], dim=1)
    m15 = torch.ones((B, 15), device=dev, dtype=torch.float32); m15[:, 13:] = hc.unsqueeze(-1)
    add('degree_and_decan_phases_15pts', torch.cat([
        torch.cos(12.0 * pts_15) * m15, torch.sin(12.0 * pts_15) * m15,
        torch.cos(36.0 * pts_15) * m15, torch.sin(36.0 * pts_15) * m15,
    ], dim=1))

    # Smooth 27-Nakshatra membership for Sun, Moon, ASC (sidereal): 3 * 27 = 81
    add('smooth_nakshatras_sun_moon_asc', torch.cat([
        _smooth_bins(pts_19_sid[:, 0], 27, kappa=12.0),
        _smooth_bins(pts_19_sid[:, 1], 27, kappa=12.0),
        _smooth_bins(pts_19_sid[:, 15], 27, kappa=12.0) * hc.unsqueeze(-1),
    ], dim=1))

    # Nakshatra phase (27*Ls) & Pada phase (108*Ls) for 10 bodies + ASC: 11 * 4 = 44
    ls_11 = torch.cat([pts_19_sid[:, :10], pts_19_sid[:, 15:16]], dim=1)
    m11 = torch.ones((B, 11), device=dev, dtype=torch.float32); m11[:, 10] = hc
    add('nakshatra_and_pada_phases_11pts', torch.cat([
        torch.cos(27.0 * ls_11) * m11, torch.sin(27.0 * ls_11) * m11,
        torch.cos(108.0 * ls_11) * m11, torch.sin(108.0 * ls_11) * m11,
    ], dim=1))

    # 28 Lunar Mansions: smooth membership for Moon (28) + phase for Moon & Sun (4) = 32
    add('lunar_mansions_28', torch.cat([
        _smooth_bins(pts_19_sid[:, 1], 28, kappa=12.0),
        torch.cos(28.0 * pts_19_sid[:, 1:2]), torch.sin(28.0 * pts_19_sid[:, 1:2]),
        torch.cos(28.0 * pts_19_sid[:, 0:1]), torch.sin(28.0 * pts_19_sid[:, 0:1]),
    ], dim=1))

    # 4. Continuous Houses (Placidus 12 cusps + Whole-Sign)
    # 12 Placidus cusps: [1=ASC, 2=plac2, 3=plac3, 4=IC, 5=plac11+pi, 6=plac12+pi, 7=DSC, 8=plac2+pi, 9=plac3+pi, 10=MC, 11=plac11, 12=plac12]
    cusps_12 = torch.stack([
        asc, plac2, plac3, ic, (plac11 + math.pi) % TWO_PI, (plac12 + math.pi) % TWO_PI,
        dsc, (plac2 + math.pi) % TWO_PI, (plac3 + math.pi) % TWO_PI, mc, plac11, plac12
    ], dim=1)  # (B, 12)
    # Continuous angular offset to ASC, MC, DSC, IC for all 10 bodies: 10 * 8 = 80
    h_ang = []
    for a_ref in (asc, mc, dsc, ic):
        da = L - a_ref.unsqueeze(-1)
        h_ang.extend([torch.cos(da) * hc.unsqueeze(-1), torch.sin(da) * hc.unsqueeze(-1)])
    add('house_angle_offsets_10bodies', torch.cat(h_ang, dim=1))

    # Smooth Gaussian proximity to all 12 Placidus house cusps for 7 classical bodies: 7 * 12 = 84
    plac_feats = []
    for j in range(7):
        d = _ang_diff(L[:, j:j+1], cusps_12)
        plac_feats.append(torch.exp(-0.5 * (d / (15.0 * DEG)) ** 2) * hc.unsqueeze(-1))
    add('placidus_12cusp_proximity_7bodies', torch.cat(plac_feats, dim=1))

    # Whole-sign continuous house angle (offset from ASC sign start) for 10 bodies: 20
    asc_sign_start = torch.floor(asc / (30.0 * DEG)) * (30.0 * DEG)
    ws_da = L - asc_sign_start.unsqueeze(-1)
    add('whole_sign_house_phase_10bodies', torch.cat([
        torch.cos(ws_da) * hc.unsqueeze(-1), torch.sin(ws_da) * hc.unsqueeze(-1)
    ], dim=1))

    # 5. Speed, Retrograde, Distance, Equatorial RA/Dec, Out-of-Bounds, Combustion & Cazimi
    spd_11 = torch.cat([speed, chiron_spd.unsqueeze(-1)], dim=1)  # (B, 11)
    ms = torch.tensor(MEAN_SPEED, device=dev, dtype=torch.float32).unsqueeze(0)
    norm_spd = spd_11 / ms
    retro_smooth = torch.tanh(-norm_spd * 2.0)  # continuous retrograde score in (-1, 1)
    station_prox = torch.exp(-2.0 * norm_spd * norm_spd)  # peaks at 1.0 at planetary stations
    add('speeds_retrograde_stations_11pts', torch.cat([spd_11 * 10.0, norm_spd, retro_smooth, station_prox], dim=1))

    # Distance, Equatorial RA/Dec, Out-of-Bounds for 10 bodies: 10 * 7 = 70
    sL = torch.sin(L); cL = torch.cos(L)
    ra = torch.atan2(sL * ce, cL)
    dec = torch.arcsin(torch.clamp(sL * se, -0.9999, 0.9999))  # (B, 10)
    oob = F.softplus((torch.abs(dec) - 23.439 * DEG) / (1.0 * DEG))
    add('distance_ra_dec_oob_10bodies', torch.cat([
        dist, 1.0 / torch.clamp(dist, min=1e-4), 1.0 / torch.clamp(dist * dist, min=1e-6),
        torch.cos(ra), torch.sin(ra), dec, oob
    ], dim=1))

    # Combustion (8.5 deg) & Cazimi (0.283 deg) for 9 non-Sun bodies + Chiron: 20
    non_sun = torch.cat([L[:, 1:], chiron_L.unsqueeze(-1)], dim=1)
    d_sun = torch.abs(_ang_diff(non_sun, sun_L.unsqueeze(-1)))
    combust = torch.exp(-0.5 * (d_sun / (8.5 * DEG)) ** 2)
    cazimi = torch.exp(-0.5 * (d_sun / (0.283 * DEG)) ** 2)
    add('combustion_and_cazimi_10pts', torch.cat([combust, cazimi], dim=1))

    # 6. Continuous Essential Dignities (Domicile, Exaltation, Detriment, Fall, Triplicity, Terms, Faces)
    dom_c = torch.tensor(DOM_CENTER_DEG, device=dev, dtype=torch.float32) * DEG
    ex_c = torch.tensor(EXALT_DEG, device=dev, dtype=torch.float32) * DEG
    dom_sc = torch.exp(-0.5 * (_ang_diff(L, dom_c) / (15.0 * DEG)) ** 2)
    det_sc = torch.exp(-0.5 * (_ang_diff(L, (dom_c + math.pi) % TWO_PI) / (15.0 * DEG)) ** 2)
    ex_sc = torch.exp(-0.5 * (_ang_diff(L, ex_c) / (10.0 * DEG)) ** 2)
    fall_sc = torch.exp(-0.5 * (_ang_diff(L, (ex_c + math.pi) % TWO_PI) / (10.0 * DEG)) ** 2)
    # Continuous Triplicity: 4-element harmonic cos(4*(L - elem_off))
    trip_off = torch.tensor([e * 30.0 + 15.0 for e in TRIP_ELEM], device=dev, dtype=torch.float32) * DEG
    trip_sc = 0.5 * (1.0 + torch.cos(4.0 * (L - trip_off)))
    # Continuous Terms (smooth 5-fold planetary term harmonic within sign) & Faces (Chaldean 36-decan cosine match)
    term_sc = 0.5 * (1.0 + torch.cos(60.0 * L - torch.arange(10, device=dev, dtype=torch.float32) * 0.628))
    decan_centers = (torch.arange(36, device=dev, dtype=torch.float32) + 0.5) * (10.0 * DEG)
    face_scores = []
    for j in range(10):
        idx_d = [d_i for d_i in range(36) if CHALDEAN_FACE_RULER[d_i % 7] == (j if j < 7 else j - 5)]
        dc = decan_centers[idx_d]  # (~5 centers)
        diff_f = _ang_diff(L[:, j:j+1], dc.unsqueeze(0))
        face_scores.append(torch.exp(-0.5 * (diff_f / (5.0 * DEG)) ** 2).sum(dim=1, keepdim=True))
    face_sc = torch.cat(face_scores, dim=1)
    dig_tot = torch.stack([dom_sc.sum(1), ex_sc.sum(1), det_sc.sum(1), fall_sc.sum(1)], dim=1)
    add('continuous_dignities_10bodies', torch.cat([dom_sc, ex_sc, det_sc, fall_sc, trip_sc, term_sc, face_sc, dig_tot], dim=1))

    # 7. Element, Modality, Hemisphere, Chart Ruler & Dispositor Chain
    # Soft sign weights for all 10 bodies: (B, 10, 12)
    s_centers = (torch.arange(12, device=dev, dtype=torch.float32) + 0.5) * (30.0 * DEG)
    w_signs = F.softmax(8.0 * torch.cos(L.unsqueeze(-1) - s_centers), dim=-1)  # (B, 10, 12)
    # Element (4: i%4==0 Fire, 1 Earth, 2 Air, 3 Water) & Modality (3: i%3==0 Card, 1 Fix, 2 Mut)
    w_sum = w_signs.sum(dim=1)  # (B, 12)
    elems = torch.stack([w_sum[:, e::4].sum(1) for e in range(4)], dim=1) / 10.0
    mods = torch.stack([w_sum[:, m::3].sum(1) for m in range(3)], dim=1) / 10.0
    # Hemisphere emphasis
    da_asc = L - asc.unsqueeze(-1)
    hemi_ew = torch.cos(da_asc).mean(dim=1, keepdim=True) * hc.unsqueeze(-1)
    hemi_ns = torch.sin(da_asc).mean(dim=1, keepdim=True) * hc.unsqueeze(-1)
    sun_diurn = torch.sin(sun_L - asc).unsqueeze(-1) * hc.unsqueeze(-1)
    hemi_mc = torch.cos(L - mc.unsqueeze(-1)).mean(dim=1, keepdim=True) * hc.unsqueeze(-1)
    hemi_ic = torch.sin(L - mc.unsqueeze(-1)).mean(dim=1, keepdim=True) * hc.unsqueeze(-1)
    # Chart Ruler: soft ruler weights from ASC sign membership -> weighted planet attributes (5)
    asc_sw = _smooth_bins(asc, 12, kappa=8.0)  # (B, 12)
    R_mat = torch.zeros((12, 10), device=dev, dtype=torch.float32)
    for s_i, r_j in enumerate(SIGN_RULER): R_mat[s_i, r_j] = 1.0
    ruler_w = asc_sw @ R_mat  # (B, 10)
    cr_cos = (ruler_w * cL).sum(1, keepdim=True) * hc.unsqueeze(-1)
    cr_sin = (ruler_w * sL).sum(1, keepdim=True) * hc.unsqueeze(-1)
    cr_spd = (ruler_w * norm_spd[:, :10]).sum(1, keepdim=True) * hc.unsqueeze(-1)
    cr_dig = (ruler_w * (dom_sc + ex_sc - det_sc - fall_sc)).sum(1, keepdim=True) * hc.unsqueeze(-1)
    cr_hse = (ruler_w * torch.cos(da_asc)).sum(1, keepdim=True) * hc.unsqueeze(-1)
    # Continuous Dispositor Chain: P[b, i, j] = prob planet i is disposed by planet j
    P_disp = torch.matmul(w_signs, R_mat)  # (B, 10, 10)
    v_stat = torch.full((B, 1, 10), 0.1, device=dev, dtype=torch.float32)
    for _ in range(4):
        v_stat = torch.bmm(v_stat, P_disp)
    v_stat = v_stat.squeeze(1)  # (B, 10) stationary dispositor weights
    disp_conc = (v_stat * v_stat).sum(dim=1, keepdim=True)
    # Continuous mutual reception: sum_{i<j} P[i,j] * P[j,i]
    mut_rec = (P_disp * P_disp.transpose(1, 2)).sum(dim=(1, 2), keepdim=False).unsqueeze(-1) * 0.5
    add('element_modality_hemisphere_ruler_dispositor', torch.cat([
        elems, mods, hemi_ew, hemi_ns, sun_diurn, hemi_mc, hemi_ic,
        cr_cos, cr_sin, cr_spd, cr_dig, cr_hse, v_stat, disp_conc, mut_rec
    ], dim=1))

    # 8. Moon Phase, Void-of-Course & Eclipses
    mp_h = []
    for k in range(1, 7):
        mp_h.extend([torch.cos(k * D_el).unsqueeze(-1), torch.sin(k * D_el).unsqueeze(-1)])
    illum = (0.5 * (1.0 - torch.cos(D_el))).unsqueeze(-1)
    wax = torch.sin(D_el).unsqueeze(-1)
    # Continuous Void-of-Course Moon: remaining deg in current sign * exp(-max upcoming major aspect strength)
    rem_deg = (30.0 * DEG - (moon_L % (30.0 * DEG))) / (30.0 * DEG)
    # Upcoming aspects from Moon to other 9 bodies
    m_sep = torch.abs(_ang_diff(moon_L.unsqueeze(-1), L[:, 1:]))
    up_max = torch.zeros(B, device=dev, dtype=torch.float32)
    for ang_d, orb_d in MAJOR_ASPECTS:
        up_max = torch.maximum(up_max, _orb_kernel(m_sep, ang_d, orb_d).max(dim=1).values)
    voc_score = (rem_deg * (1.0 - up_max)).unsqueeze(-1)
    # Eclipse proximity
    d_sn = torch.minimum(torch.abs(_ang_diff(sun_L, true_node)), math.pi - torch.abs(_ang_diff(sun_L, true_node)))
    d_mn = torch.minimum(torch.abs(_ang_diff(moon_L, true_node)), math.pi - torch.abs(_ang_diff(moon_L, true_node)))
    p_new = torch.abs(_ang_diff(D_el, torch.zeros_like(D_el)))
    p_full = torch.abs(_ang_diff(D_el, torch.full_like(D_el, math.pi)))
    ecl_sol = (torch.exp(-0.5 * (d_sn / (15.0 * DEG)) ** 2) * torch.exp(-0.5 * (p_new / (10.0 * DEG)) ** 2)).unsqueeze(-1)
    ecl_lun = (torch.exp(-0.5 * (d_sn / (12.0 * DEG)) ** 2) * torch.exp(-0.5 * (p_full / (6.0 * DEG)) ** 2)).unsqueeze(-1)
    add('moon_phase_voc_eclipses', torch.cat(mp_h + [illum, wax, rem_deg.unsqueeze(-1), up_max.unsqueeze(-1), voc_score, ecl_sol, ecl_lun, d_sn.unsqueeze(-1), d_mn.unsqueeze(-1)], dim=1))

    # 9. ALL Major Aspects (5 types) + Applying/Separating across 101 pairs (14 pts + MC vs 10 bodies)
    # Speeds for 15 points (10 bodies + TrueNode(-0.00092) + Lilith(+0.00194) + Chiron + ASC(0) + MC(0))
    spd_15 = torch.cat([
        speed,
        torch.full((B, 1), -0.000924, device=dev, dtype=torch.float32),
        torch.full((B, 1), 0.001944, device=dev, dtype=torch.float32),
        chiron_spd.unsqueeze(-1),
        torch.zeros((B, 2), device=dev, dtype=torch.float32)
    ], dim=1)
    i101 = torch.tensor([p[0] for p in PAIRS_101], device=dev)
    j101 = torch.tensor([p[1] for p in PAIRS_101], device=dev)
    diff_101 = _ang_diff(pts_15[:, i101], pts_15[:, j101])  # (B, 101)
    sep_101 = torch.abs(diff_101)
    mask_101 = m15[:, i101] * m15[:, j101]
    rel_spd_101 = spd_15[:, i101] - spd_15[:, j101]
    # Rate of change of |diff|: sign(diff) * rel_spd; applying = negative rate -> -sign(diff)*rel_spd
    apply_dir = -torch.tanh(diff_101 * 5.0) * torch.tanh(rel_spd_101 * 50.0)

    maj_list = []
    maj_max = torch.zeros((B, 101), device=dev, dtype=torch.float32)
    for ang_d, orb_d in MAJOR_ASPECTS:
        k_val = _orb_kernel(sep_101, ang_d, orb_d) * mask_101
        maj_list.append(k_val)
        maj_max = torch.maximum(maj_max, k_val)
    add('major_aspects_5types_101pairs', torch.cat(maj_list, dim=1))
    add('applying_separating_101pairs', apply_dir * maj_max)

    # 10. ALL Minor Aspects (8 types) across 45 body pairs: 45 * 8 = 360
    i45 = torch.tensor([p[0] for p in PAIRS_10], device=dev)
    j45 = torch.tensor([p[1] for p in PAIRS_10], device=dev)
    sep_45 = torch.abs(_ang_diff(L[:, i45], L[:, j45]))  # (B, 45)
    min_list = [_orb_kernel(sep_45, ang_d, orb_d) for ang_d, orb_d in MINOR_ASPECTS]
    add('minor_aspects_8types_45pairs', torch.cat(min_list, dim=1))

    # 11. Declination Parallels & Contraparallels across 45 body pairs: 90
    d_par = (dec[:, i45] - dec[:, j45]) / (1.2 * DEG)
    d_cpar = (dec[:, i45] + dec[:, j45]) / (1.2 * DEG)
    add('parallels_contraparallels_45pairs', torch.cat([torch.exp(-0.5 * d_par * d_par), torch.exp(-0.5 * d_cpar * d_cpar)], dim=1))

    # 12. Continuous Aspect Patterns (Grand Trine, T-Square, Grand Cross, Yod, Stellium, Kite, Mystic Rectangle): 14
    # Build symmetric 10x10 continuous strength matrices for conj, sext, sq, trine, opp, quinc
    S_pair = torch.abs(_ang_diff(L.unsqueeze(2), L.unsqueeze(1)))  # (B, 10, 10)
    eye_mask = 1.0 - torch.eye(10, device=dev, dtype=torch.float32).unsqueeze(0)
    C_conj = _orb_kernel(S_pair, 0.0, 8.0) * eye_mask
    C_sext = _orb_kernel(S_pair, 60.0, 5.0) * eye_mask
    C_sq   = _orb_kernel(S_pair, 90.0, 7.0) * eye_mask
    C_tri  = _orb_kernel(S_pair, 120.0, 7.0) * eye_mask
    C_opp  = _orb_kernel(S_pair, 180.0, 8.0) * eye_mask
    C_quin = _orb_kernel(S_pair, 150.0, 3.0) * eye_mask

    # Fast matrix-multiplication continuous pattern scores!
    # Grand Trine: trace(C_tri^3)/6 and max over (i,j) of C_tri[i,j]*(C_tri@C_tri)[i,j]
    tri2 = torch.bmm(C_tri, C_tri)
    gt_mat = C_tri * tri2
    gt_sum = gt_mat.sum(dim=(1, 2)) / 6.0; gt_max = gt_mat.amax(dim=(1, 2))
    # T-Square: opp(i,j) * (sq(i,k)*sq(j,k))
    sq2 = torch.bmm(C_sq, C_sq)
    ts_mat = C_opp * sq2
    ts_sum = ts_mat.sum(dim=(1, 2)) / 2.0; ts_max = ts_mat.amax(dim=(1, 2))
    # Grand Cross: (opp * sq2)^2 roughly: trace((C_sq * (C_opp @ C_sq))^2) -> exact continuous proxy via sum_i,j (C_opp[i,j] * sq2[i,j]) * ...
    gc_mat = ts_mat * ts_mat
    gc_sum = gc_mat.sum(dim=(1, 2)) / 4.0; gc_max = gc_mat.amax(dim=(1, 2))
    # Yod: sext(i,j) * (quinc(i,k)*quinc(j,k))
    q2 = torch.bmm(C_quin, C_quin)
    yod_mat = C_sext * q2
    yod_sum = yod_mat.sum(dim=(1, 2)) / 2.0; yod_max = yod_mat.amax(dim=(1, 2))
    # Stellium: max & sum of triple conjunctions
    c2 = torch.bmm(C_conj, C_conj)
    st_mat = C_conj * c2
    st_sum = st_mat.sum(dim=(1, 2)) / 6.0; st_max = C_conj.sum(dim=2).amax(dim=1)
    # Kite: Grand Trine vertex opposed by 4th planet sextiling other two -> sum of gt_mat * (C_opp @ C_sext)
    kt_mat = gt_mat * torch.bmm(C_opp, C_sext)
    kt_sum = kt_mat.sum(dim=(1, 2)) / 4.0; kt_max = kt_mat.amax(dim=(1, 2))
    # Mystic Rectangle: two oppositions connected by trine + sextile -> C_opp * (C_tri @ C_sext)
    mr_mat = C_opp * torch.bmm(C_tri, C_sext)
    mr_sum = mr_mat.sum(dim=(1, 2)) / 4.0; mr_max = mr_mat.amax(dim=(1, 2))
    add('aspect_patterns_7types', torch.stack([
        gt_sum, gt_max, ts_sum, ts_max, gc_sum, gc_max,
        yod_sum, yod_max, st_sum, st_max, kt_sum, kt_max, mr_sum, mr_max
    ], dim=1))

    # 13. Continuous Date Numerology, Track B, Calendar & Birth Place
    # cal: [year, month, day, doy, dow, daynum, monthnum, yr_root, lifepath]
    cal_f = cal.to(torch.float32)
    yr, mo, da, doy_f, dow_f = cal_f[:, 0], cal_f[:, 1], cal_f[:, 2], cal_f[:, 3], cal_f[:, 4]
    dn, mn, yrt, lp = cal_f[:, 5], cal_f[:, 6], cal_f[:, 7], cal_f[:, 8]
    # Cyclic sin/cos on 9-cycles (k=1,2) for daynum, monthnum, yr_root, lifepath, plus raw date sum (day+month+yr_root)
    num_cyc = []
    for v_n in (dn, mn, yrt, lp):
        ang_9 = TWO_PI * (v_n - 1.0) / 9.0
        num_cyc.extend([torch.cos(ang_9), torch.sin(ang_9), torch.cos(2.0 * ang_9), torch.sin(2.0 * ang_9)])
    # Smooth proximity to Master Numbers (11, 22, 33) on day & raw life-path sum
    raw_sum = da + mo + yrt
    for mn_val in (11.0, 22.0, 33.0):
        num_cyc.append(torch.exp(-0.5 * ((raw_sum - mn_val) / 1.5) ** 2))
    # Continuous Track B canonical components (Re, Im, r, cos th, sin th)
    cr, ci = canon[:, 0], canon[:, 1]
    c_r = torch.hypot(cr, ci); c_th = torch.atan2(ci, cr)
    add('continuous_numerology_and_trackb', torch.stack(num_cyc + [cr, ci, c_r, torch.cos(c_th), torch.sin(c_th)], dim=1))

    # Continuous Calendar (cyclic DOY k=1..6, month k=1..3, day k=1..3, dow k=1..2, year, jd)
    cal_c = [(yr - 1950.0) / 100.0, ((ut - 2433282.5) / 36525.0).to(torch.float32), (yr + doy_f / 365.25 - 1950.0) / 100.0]
    for k in range(1, 7):
        a = TWO_PI * k * doy_f / 365.25
        cal_c.extend([torch.cos(a), torch.sin(a)])
    for k in range(1, 4):
        a = TWO_PI * k * mo / 12.0; cal_c.extend([torch.cos(a), torch.sin(a)])
        b = TWO_PI * k * da / 31.0; cal_c.extend([torch.cos(b), torch.sin(b)])
    for k in range(1, 3):
        a = TWO_PI * k * dow_f / 7.0; cal_c.extend([torch.cos(a), torch.sin(a)])
    add('continuous_calendar_and_time', torch.stack(cal_c, dim=1))

    # Continuous Birth Place + OOF Target Encodings
    lat_r = geo[:, 0] * DEG; lon_r = geo[:, 1] * DEG
    plc = torch.stack([
        geo[:, 0] / 90.0, geo[:, 1] / 180.0, hc,
        torch.cos(lat_r) * torch.cos(lon_r) * hc,
        torch.cos(lat_r) * torch.sin(lon_r) * hc,
        torch.sin(lat_r) * hc,
        torch.abs(geo[:, 0]) / 90.0,
        geo[:, 3] / 12.0, geo[:, 4], geo[:, 5],
        geo[:, 6] / 10.0, geo[:, 7] / 10.0, geo[:, 8] / 10.0,
    ], dim=1)
    add('continuous_birthplace_and_oof_te', torch.cat([plc, X_te], dim=1))

    X_out = torch.cat([g[1] for g in groups], dim=1)
    if return_groups:
        return X_out, [(g[0], g[1].shape[1]) for g in groups]
    return X_out


if __name__ == '__main__':
    import numpy as np, time
    d = np.load('/workspace/gender_fb/phasor_gender/v2_base.npz')
    B = 2048
    t0 = time.time()
    X, grps = build_continuous_features(
        torch.from_numpy(d['L'][:B]), torch.from_numpy(d['dist'][:B]), torch.from_numpy(d['speed'][:B]),
        torch.from_numpy(d['ut'][:B]), torch.from_numpy(d['canon'][:B]), torch.from_numpy(d['ang'][:B]),
        torch.from_numpy(d['cal'][:B]), torch.from_numpy(d['geo'][:B]), torch.from_numpy(d['X_te'][:B]),
        return_groups=True
    )
    dt = time.time() - t0
    print(f'Output shape: {tuple(X.shape)}, NaNs: {torch.isnan(X).sum().item()}, Infs: {torch.isinf(X).sum().item()}, time for B={B}: {dt*1000:.1f} ms')
    tot = 0
    for nm, cnt in grps:
        tot += cnt
        print(f'  {nm:46s}: {cnt:4d}')
    print(f'TOTAL CONTINUOUS FEATURES: {tot}')
