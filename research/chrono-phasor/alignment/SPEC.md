# CP-0: Astro-Numerology Alignment Specification & Guardrails

**Issue:** `#464` | **Folder:** `research/chrono-phasor/alignment/`  
**Actor:** Neon F | **Critic:** Neon A | **Manager:** AstroNumPlanner

This document specifies the measurable alignment guardrails that **every candidate parameter set** of the Chrono Phasor Ennead must pass before CP-3 (parameter search), CP-4 (fine-tuning), and CP-5 (results reporting). Its purpose is to guarantee that optimizing photo-to-target predictability can never trade away numerological fidelity, astronomical accuracy, or Chaldean/Cheiro astrological consistency.

---

## 1. Target Formulation & Evaluation Metrics (2D Regression)

The Chrono Phasor Ennead maps a birth instant and birthplace onto a continuous 2D point

$$Z_{\text{tot}}(t) = x(t) + i\,y(t) = Z_{\text{num}}(t_{\text{LST}}) + Z_{\text{astro}}(t_{\text{UT}}, Z_{\text{num}}).$$

- **Image model task:** 2D regression predicting $\hat{Z} = (\hat{x}, \hat{y})$ from the photo alone (e.g., backbone + 2-unit head trained with MSE, Huber, or Gaussian NLL).
- **Primary metric:** Variance-normalized 2D coefficient of determination
  $$R^2 = 1 - \frac{\sum_{i=1}^{N} \|Z_i - \hat{Z}_i\|_2^2}{\sum_{i=1}^{N} \|Z_i - \bar{Z}\|_2^2}, \qquad \bar{Z} = \frac{1}{N}\sum_{i=1}^{N} Z_i.$$
  Because $R^2$ is invariant to uniform scaling of the targets, a parameter search cannot inflate its score by collapsing targets toward the origin.
- **Co-primary geometric error:** Mean Euclidean error normalized by the target RMS radius:
  $$\text{NEE} = \frac{\frac{1}{N}\sum_{i=1}^{N} \|Z_i - \hat{Z}_i\|_2}{\sqrt{\frac{1}{N}\sum_{i=1}^{N} \|Z_i\|_2^2}}.$$
- **Secondary metric:** 9-way class accuracy obtained by passing $\hat{Z}_i$ through `classify_point(z, R6)` and comparing against the true class `classify_point(Z_i, R6)`.
- **Mandatory baselines:** Predict-the-mean ($R^2 = 0$) and a shuffled-target permutation test.
- **Split rules (unchanged):** Person-grouped and stratified by true class, with uniform 9-class validation and test sets.

---

## 2. Birth-Time Rule (09:00 Civil Time with Guaranteed LST Window)

The dataset (`people.csv`) contains birth dates (`dob`) and free-text `place_of_birth`, with **no birth time**. The birth time is **fixed** and must never be a tunable parameter:

1. **Geocode & historical timezone:** Geocode `place_of_birth` to `(lat, lon_deg)` and its IANA timezone `tz_name`. Apply the historical UTC offset for `dob` at `09:00:00` local civil time via Python's `zoneinfo.ZoneInfo(tz_name)` to obtain:
   - Exact civil Universal Time $t_{\text{UT,civil}} = \text{JD}_{\text{noon}}(\text{dob}) + (9.0 - \text{utc\_offset\_hours}(\text{dob}, \text{tz}) - 12.0)/24$ (used for the 10-body ephemeris), and
   - Local Solar Time on `dob`, wrapping the solar-minus-civil offset modulo $24\text{ h}$ into $[-12, +12)\text{ h}$ so International Date Line zones (e.g., `Pacific/Kiritimati` UTC+14 at $\text{lon} = -157.3^\circ$) stay on the true local solar day:
     $$\Delta_{\text{solar}} = \left(\left(\frac{\text{lon\_deg}}{15^\circ} - \text{utc\_offset\_hours}(\text{dob}, \text{tz}) + 12\right) \bmod 24\right) - 12, \qquad t_{\text{LST,raw}} = 9.0 + \Delta_{\text{solar}} \text{ hours}.$$
2. **Guaranteed LST window:** For any candidate parameter set with rigorous analytic astrological bound $A_{\max} = \sup_t |Z_{\text{astro}}(t)|$ and center radius $R_6$, let $h_{\max}(A_{\max}, R_6)$ be the largest half-window around local solar noon (12:00 LST) such that, across all 13 canonical Gregorian day transitions (9 within-month + 4 month-end Hermite bridges `28/29/30/31 -> 1`), the Euclidean distance from $Z_{\text{num}}(t_{\text{LST}})$ to the boundary of the birth day's digit-root region strictly exceeds $A_{\max}$:
   $$\inf_{d, \, |\Delta t| \le h_{\max}} \operatorname{margin}\!\big(Z_{\text{num}}(t_{\text{noon}}(d) + \Delta t),\, \operatorname{dr}(d),\, R_6\big) > A_{\max}.$$
   The active guaranteed half-window is $h^* = \min(6.0\text{ h},\, h_{\max}(A_{\max}, R_6))$, defining the interval $[12 - h^*,\, 12 + h^*]$ LST (with conservative one-step backoff and half-step Lipschitz buffer so the guarantee holds continuously between grid nodes).
   - On the base bound ($A_{\max} = 0.115467$, $R_6 = 0.371822$), $h_{\max} \approx 6.80\text{ h} > 6.0\text{ h}$, so the guaranteed window is exactly **$[06{:}00,\, 18{:}00]$ LST** (minimum net margin $0.1785$ at $\pm 6\text{ h}$ and $0.3265$ at $09{:}00$ LST).
   - If a candidate parameter set increases $A_{\max}$ so that $h_{\max} < 6.0\text{ h}$, the window is automatically re-derived and narrowed to $[12 - h_{\max},\, 12 + h_{\max}]$.
3. **Clamping:** If $t_{\text{LST,raw}} \in [12 - h^*,\, 12 + h^*]$, keep the civil 09:00 instant ($t_{\text{LST}} = t_{\text{LST,raw}}$, $t_{\text{UT}} = t_{\text{UT,civil}}$). Otherwise clamp $t_{\text{LST}}$ to the nearest guaranteed endpoint ($12 - h^*$ or $12 + h^*$) and shift Universal Time consistently: $t_{\text{UT}} = t_{\text{UT,civil}} + (t_{\text{LST}} - t_{\text{LST,raw}})/24$.
4. **Fallback:** If `place_of_birth` cannot be geocoded or has no valid IANA timezone, use `09:00` LST at longitude `0.0` (09:00 UTC), clamped only if $h^* < 3.0\text{ h}$.
5. **Reporting:** Every data-prep and evaluation run must report `clamp_rate` and `fallback_rate`.

---

## 3. Guardrail (a): Numerology Fidelity

- **Immutable digit-root rule:** The calendar day-of-month digit root $\operatorname{dr}(d) = ((d - 1) \bmod 9) + 1$ and the 9 compass/center anchors (`TARGET_ANGLES_DEG`, `SECTOR_TO_P`, Fejér–Hermite carrier + month-boundary cubic Hermite bridge) are **fixed**. The checker rejects any parameter set that attempts to modify them.
- **Noon-anchor accuracy threshold:** $\ge 95\%$ of birth-date local solar noons must classify into $\operatorname{dr}(d)$.
  - *Threshold justification:* Analytically, at local solar noon $Z_{\text{num}} = T_{\operatorname{dr}(d)}$, so the distance to the nearest class boundary is $\min(\sin 22.5^\circ, R_6, 1 - R_6) \approx 0.3718$ for $R_6 = R_{\text{out}}/3$. Any physically bounded astro term with $A_{\max} < R_6$ achieves **100%** noon-anchor accuracy; keeping $95\%$ as the hard floor allows mild exploratory increases in $A_{\text{astro}}$ while preventing the astro term from ever overriding the numerology carrier.
- **Guaranteed birth-time fidelity:** Under the 09:00 civil / clamped-LST rule using the candidate's derived window $h^*$, numerology fidelity must be **100%** (exact `1.0`) whenever $h^* > 0$.
- **Target geometry non-degeneracy (for 2D regression):**
  - Analytic outer bound $|Z_{\text{tot}}(t)| \le R_{\text{out}} = 1 + A_{\max}$ holds for all evaluated points.
  - All 9 classes remain populated on a full calendar year (each class share $> 0$).
  - Target RMS radius $\sqrt{\mathbb{E}[|Z_{\text{tot}}|^2]} \ge 0.80$ (cannot collapse targets toward the origin).

---

## 4. Guardrail (b): Astronomical Fidelity

- **Real ephemeris only:** All 10 geocentric ecliptic longitudes $\lambda_b(t)$ and distances $d_b(t)$ must come directly from `model/chrono_phasor_ennead.py::evaluate_ephemeris_and_phasors`. Fitted, shifted, or learned planet longitudes or positions are strictly forbidden and rejected by the checker.
- **JPL DE441 accuracy:** Against the NASA JPL Horizons DE441 reference checkpoints (`2027-01-15 12:00 UTC` and `2027-07-01 12:00 UTC`), every body must satisfy:
  - Longitude error $< 0.10^\circ$,
  - Geocentric distance relative error $< 0.2\%$.

---

## 5. Guardrail (c): Astrological Consistency & First Fix

### 5.1 Chaldean / Cheiro Number–Planet Correspondences

| Number | Planet | Region in 2D Plane | Center Angle $\Theta_n$ | Reference Domicile Midpoint $\lambda^{\text{ref}}_b$ |
|---:|---|---|---:|---:|
| 1 | Sun | Top sector ($+y$) | $+90^\circ$ | $135^\circ$ (Leo) |
| 2 | Moon | Upper-right sector | $+45^\circ$ | $105^\circ$ (Cancer) |
| 3 | Jupiter | Upper-left sector | $+135^\circ$ | $255^\circ$ (Sagittarius) |
| 4 | Uranus / Rahu | Right sector ($+x$) | $0^\circ$ | $315^\circ$ (Aquarius) |
| 5 | Mercury | Left sector ($-x$) | $180^\circ$ | $165^\circ$ (Virgo) |
| 6 | Venus | Center disc ($\|Z\| \le R_6$) | — (inward toward $0$) | $195^\circ$ (Libra) |
| 7 | Neptune / Ketu | Lower-right sector | $-45^\circ$ | $345^\circ$ (Pisces) |
| 8 | Saturn | Lower-left sector | $-135^\circ$ | $285^\circ$ (Capricorn) |
| 9 | Mars | Bottom sector ($-y$) | $-90^\circ$ | $15^\circ$ (Aries) |
| — | Pluto | No Chaldean number | — | $225^\circ$ (Scorpio) |

### 5.2 Audit of the Legacy Base Model

In `model/chrono_phasor_ennead.py`, each body contributes $w_b(t) e^{i\lambda_b(t)}$, pointing along its raw geocentric ecliptic longitude $\lambda_b(t)$. As audited on the 32,049-person dataset, outer-sector bodies land in their own Chaldean sector only at chance ($\approx 12.5\%$, ranging from $5.5\%$ for Uranus to $33.5\%$ for Neptune), and Venus lands in class 6 $0.0\%$ of the time. The legacy base model therefore **fails** Guardrail (c).

### 5.3 Precise Definition of "Push Toward Its Own Number's Region"

1. **Outer-sector Chaldean bodies ($b \in \{1, 2, 3, 4, 5, 7, 8, 9\}$):**  
   Body $b$'s vector $\vec{v}_b(t) \in \mathbb{C}$ pushes toward its own number's region iff $|\vec{v}_b(t)| > 0$ and its direction lies strictly inside its own $45^\circ$ Chaldean sector:
   $$|\operatorname{wrap}(\arg \vec{v}_b(t) - \Theta_{n_b})| < 22.5^\circ.$$
   (Equivalently, $\cos(\arg \vec{v}_b(t) - \Theta_{n_b}) > \cos 22.5^\circ \approx 0.9239$.)

2. **Venus (Number 6 — Center Disc):**  
   Number 6 is the center disc $|Z| \le R_6$ rather than an outer angular sector. Venus pushes toward region 6 iff:
   - Whenever $|Z_{\text{num}}(t)| > 0$, Venus has a strictly inward radial component toward the origin:
     $$\operatorname{Re}\!\big(\vec{v}_{\text{Venus}}(t)\,\overline{Z_{\text{num}}(t)}\big) < 0 \quad\text{and}\quad |\operatorname{wrap}(\arg \vec{v}_{\text{Venus}}(t) - (\arg Z_{\text{num}}(t) + \pi))| < 22.5^\circ,$$
     with magnitude capped at $|\vec{v}_{\text{Venus}}(t)| \le |Z_{\text{num}}(t)|$ so it never overshoots past the origin.
   - Whenever $Z_{\text{num}}(t) = 0$ (a 6-day at local solar noon), $\vec{v}_{\text{Venus}}(t) = 0$ so Venus never pushes a 6-day away from the center.

3. **Pluto (No Chaldean Number):**  
   Pluto has no classical Chaldean number. Two aligned treatments are permitted:
   - `pluto_mode = "zero"` *(default)*: $m_{\text{Pluto}} = 0$, so Pluto contributes zero unaligned rotation while its ephemeris remains validated against JPL DE441.
   - `pluto_mode = "mars_co_ruler"`: Pluto shares Mars's Chaldean sector (number 9, $\Theta_9 = -90^\circ$, modern Scorpio co-ruler) with $0 \le m_{\text{Pluto}} \le m_{\text{Mars}}$.  
   Pointing Pluto along raw $\lambda_{\text{Pluto}}$ fails Guardrail (c).

### 5.4 First Fix: Aligned Chaldean Astro Term (`astro_mode = "aligned_chaldean"`)

To preserve real astronomical dynamics from $(\lambda_b(t), d_b(t))$ while guaranteeing 100% Chaldean directional alignment:

- **Astronomical potential weight:** $w_b(t) = \frac{A_{\text{astro}}}{\Sigma_0(\gamma)}\left(\frac{M_b / d_b(t)}{\Phi_{\odot 0}}\right)^\gamma$, using the exact real ephemeris distances $d_b(t)$.
- **Zodiacal dignity modulation:** $D_b(\lambda_b) = 1 + \alpha_{\text{dig}} \cos(\lambda_b - \lambda^{\text{ref}}_b)$ with $\alpha_{\text{dig}} \in [0, 0.5]$, peaking in the planet's domicile and remaining strictly positive everywhere.
- **In-sector astronomical phase swing:** $\delta_b(t) = \delta_{\max} \sin(\lambda_b(t) - \lambda^{\text{ref}}_b)$ with $\delta_{\max} \in [0^\circ, 22^\circ] < 22.5^\circ$.
- **Outer-sector bodies:**
  $$\vec{v}_b(t) = m_b \, w_b(t) \, D_b(\lambda_b(t)) \, e^{i(\Theta_{n_b} + \delta_b(t))}.$$
- **Venus (6):** With smooth radial envelope $s_{\text{in}}(r) = r / \sqrt{r^2 + \epsilon^2}$ ($\epsilon \in (0, 0.25]$),
  $$\vec{v}_{\text{Venus}}(t) = -\min\!\big(m_{\text{Venus}} w_{\text{Venus}}(t) D_{\text{Venus}}(\lambda_{\text{Venus}}(t)) s_{\text{in}}(|Z_{\text{num}}|),\, |Z_{\text{num}}|\big) \, \frac{Z_{\text{num}}}{\max(|Z_{\text{num}}|, 10^{-12})} \, e^{i\delta_{\text{Venus}}(t)}.$$

**Rigorous analytic bound:**
$$A_{\max} = (1 + \alpha_{\text{dig}})\sum_{b \in \text{BODY\_ORDER}} m_b^{\text{eff}} \, w_{\max, b}, \qquad R_{\text{out}} = 1 + A_{\max}, \qquad R_6 = \frac{R_{\text{out}}}{3}.$$

With default parameters ($A_{\text{astro}} = 1/9$, $\gamma = 0.20$, $\alpha_{\text{dig}} = 0.25$, $\delta_{\max} = 18^\circ$, `pluto_mode = "zero"`), $A_{\max} \approx 0.1434$, which guarantees **100% Chaldean own-region pull** for all 9 planets AND **100% numerology fidelity** across the entire $[06{:}00, 18{:}00]$ LST birth-time window.

---

## 6. Alignment Metrics & Chance Levels

Every candidate checked by `alignment/checker.py` reports:

| Metric | Definition | Chance Level | Guardrail |
|---|---|---|---|
| `noon_anchor_accuracy` | Share of local solar noons where class == `dr(day)` | $1/9 \approx 11.1\%$ | $\ge 95\%$ |
| `birth_time_fidelity` | Share of clamped-09:00 births where class == `dr(day)` | $1/9 \approx 11.1\%$ | $= 100\%$ |
| `planet_own_region_share[b]` | Share of pulls of outer body $b$ inside sector $n_b$ | $1/8 = 12.5\%$ | $= 100\%$ |
| `venus_inward_share` | Share of non-center samples where Venus pulls strictly inward within $22.5^\circ$ | $12.5\%$ | $= 100\%$ |
| `planet_mean_cos_alignment[b]` | Mean $\cos(\arg\vec{v}_b - \Theta_{n_b})$ (or inward cosine for Venus) | $0.0$ | $> \cos 22.5^\circ$ |
| `rel_dominant_planet_agreement` | Class == Chaldean number of relative-dominant body $\arg\max_b (w^{\text{eff}}_b / \bar{w}^{\text{eff}}_b)$ | Marginal product $\sum_k p_c(k) p_d(k)$ (uniform $11.1\%$) | Reported |
| `sun_sign_ruler_traditional` | Class == Chaldean number of traditional Sun-sign ruler | Marginal product (uniform $11.1\%$) | Reported |
| `sun_sign_ruler_modern` | Class == Chaldean number of modern Sun-sign ruler | Marginal product (uniform $11.1\%$) | Reported |
| `moon_sign_ruler_traditional` | Class == Chaldean number of traditional Moon-sign ruler | Marginal product (uniform $11.1\%$) | Reported |
| `moon_sign_ruler_modern` | Class == Chaldean number of modern Moon-sign ruler | Marginal product (uniform $11.1\%$) | Reported |
| `astro_residual_dom_alignment` | Share of samples where net $Z_{\text{astro}}$ has positive projection onto relative-dominant outer body's sector | $50.0\%$ | Reported |

*Why relative dominance?* Raw weight $w_{\text{Sun}}$ is always largest (100% of births), so raw dominance collapses to the marginal share of class 1. Normalizing each body's effective weight by its own epoch mean ($w^{\text{eff}}_b(t) / \bar{w}^{\text{eff}}_b$) measures which planet is unusually strong (near perigee and/or in dignity) at the moment of birth.

---

## 7. Allowed Search Space for CP-3

CP-3 may tune only the following parameters, subject to passing `check_alignment(params)`:

- `A_astro > 0` (astrological coupling scale)
- `gamma >= 0` (potential power-law exponent)
- `body_multipliers[b] > 0` for the 9 Chaldean bodies (relative planetary emphasis)
- `phase_swing_deg in [0.0, 22.0]` (in-sector longitude swing amplitude)
- `dignity_strength in [0.0, 0.5]` (zodiacal dignity modulation)
- `venus_radial_eps in (0.0, 0.25]` (Venus center-disc envelope scale)
- `pluto_mode in {"zero", "mars_co_ruler"}` (with `0 <= m_Pluto <= m_Mars` when co-ruler)
- `r6_mode in {"equal_area", "custom"}` (default `"equal_area"`, $R_6 = R_{\text{out}}/3$)

**Never tunable:** birth time rule, day-of-month digit-root rule, compass angles `TARGET_ANGLES_DEG`, sector map `SECTOR_TO_P`, ephemeris equations, or planet longitudes.
