# Chrono-Phasor Ennead

A continuous 2D **Numero-Astro-Personality** model mapping continuous birth time $t$ (and birthplace longitude) onto a 2D plane $Z(t) = x(t) + i\,y(t)$ of **9 personality archetypes**, unifying base-10 **calendar day-of-month** digit summing with a 10-body astrophysical gravitational-potential ($M/d$) ephemeris.

## Model Summary

- **Axes**:
  - **$x$ (Rationality)**: $+x$ = risk-averse / structured (`2, 4, 7` on the right); $-x$ = risk-seeking / daring (`3, 5, 8` on the left); $x = 0$ = balanced (`1, 6, 9`).
  - **$y$ (Willpower / Worldview)**: $+y$ = believes money & human agency run the world (`1` on top); $-y$ = believes God or laws of nature run the world (`9` on bottom); $y = 0$ = synthesis (`5, 6, 4`).
- **Equal-Area Polar Partition**:
  - **Outer Boundary ($R_{\text{out}}$)**: $R_{\text{out}} = 1 + \sum_{b=1}^{10} w_b(d_{\min,b}) = 1.11546732$ is the rigorous analytic upper bound on $|Z(t)| = |Z_{\text{num}}(t) + Z_{\text{astro}}(t)|$ (2027 empirical maximum $|Z(t)| = 1.091362$). All 8 outer sectors are drawn to exactly $R_{\text{out}}$.
  - **Center (`6`)**: $|Z(t)| \le R_6 = R_{\text{out}}/3 \approx 0.371822$, chosen so the center disk area equals each of the 8 outer annular sectors in the classification disc of radius $R_{\text{out}}$ ($\pi R_6^2 = \tfrac{1}{8}\pi(R_{\text{out}}^2 - R_6^2) = \tfrac{1}{9}\pi R_{\text{out}}^2$). Across 2027 this gives **365/365** exact noon accuracy, **98.61%** of $\log_2 9$ uniform Shannon entropy ($H = 3.1260 / 3.1699$ bits), **85.21%** 24 h day-match, and **97.57%** full-day center dwell on `6`-days.
  - **Outer 8**: 8 equal $45^\circ$ phase sectors centered at $+90^\circ$ (`1`), $+45^\circ$ (`2`), $+135^\circ$ (`3`), $0^\circ$ (`4`), $180^\circ$ (`5`), $-45^\circ$ (`7`), $-135^\circ$ (`8`), and $-90^\circ$ (`9`).
- **Master 26-Phasor Equation**:
  $$Z(t) = Z_{\text{num}}(t) + \underbrace{\sum_{b=1}^{10} w_b(t) \, e^{i \lambda_b(t)}}_{Z_{\text{astro}}(t)\text{ (10 Celestial Bodies)}}$$
  where $Z_{\text{num}}(t)$ uses the 16 Fejér–Hermite 9-day harmonics within every calendar month and a $C^1$-smooth cubic Hermite bridge across month boundaries ($28/29/30/31 \to 1$, including Dec 31 $\to$ Jan 1), preserving exact noon anchors, zero-velocity dwell at every noon, and strict unit-disc containment $|Z_{\text{num}}(t)| \le 1$. The astrological term uses timeless solar-normalized weights $w_b(t) = \frac{1}{9\Sigma_0}\left(\frac{M_b / d_b(t)}{M_\odot / \text{AU}}\right)^{1/5}$ over Sun, Jupiter, Saturn, Moon, Venus, Uranus, Neptune, Mars, Mercury, and Pluto.
- **3-Column × 3-Tier RGB Palette**:
  - Left (`3, 5, 8`, Purple): `(210,160,255)`, `(166,66,255)`, `(122,48,188)`
  - Center (`1, 6, 9`, Orange): `(255,210,160)`, `(255,166,66)`, `(188,122,48)`
  - Right (`2, 4, 7`, Cyan-Blue): `(160,210,255)`, `(66,166,255)`, `(48,122,188)`

## The Nine Archetypes

| # | Name | Position | Angle of sector center |
|---|------|----------|------------------------|
| 1 | Sovereign Mogul | Top ($+y$) | $+90^\circ$ |
| 2 | Prudential Steward | Upper-right | $+45^\circ$ |
| 3 | Venture Speculator | Upper-left | $+135^\circ$ |
| 4 | Institutional Architect | Right ($+x$) | $0^\circ$ |
| 5 | Iconoclast Maverick | Left ($-x$) | $180^\circ$ |
| 6 | Harmonic Fulcrum | Center ($r \le R_6 = R_{\text{out}}/3 \approx 0.372$) | — |
| 7 | Natural-Law Empiricist | Lower-right | $-45^\circ$ |
| 8 | Oracular Tempest | Lower-left | $-135^\circ$ |
| 9 | Cosmic Hierophant | Bottom ($-y$) | $-90^\circ$ |

## Mathematics

### 1. Calendar day-of-month numerology and Local Solar Time

The numerology uses the **calendar day of the month** $d \in \{1, \dots, L_m\}$ ($L_m \in \{28, 29, 30, 31\}$) of the birth's **Local Solar Date**:

$$\mathrm{dr}(d) = ((d - 1) \bmod 9) + 1 \in \{1, \dots, 9\},$$

which equals the repeated base-10 digit sum of $d$ because $10 \equiv 1 \pmod 9$:
- Jan 15 $\to d = 15 \to 1+5 = 6$
- Jan 31 $\to d = 31 \to 3+1 = 4$
- Feb 1 $\to d = 1 \to 1$
- Dec 28 $\to d = 28 \to 2+8 = 10 \to 1+0 = 1$

Local Solar Time is $\text{UTC} + \text{lon}/15\text{ h}$ (longitude in degrees East), so birthplace longitude shifts the numerology clock while the 10-body ephemerides are evaluated at the UT instant of birth.

In Julian Date coordinates (where integer JD falls at **12:00 local solar noon**), any local solar instant $\mathrm{JD}_{\text{local}}$ splits uniquely into:

$$j_0 = \lfloor \mathrm{JD}_{\text{local}} \rfloor, \qquad u = \mathrm{JD}_{\text{local}} - j_0 \in [0, 1),$$

where $j_0$ is the most recent local solar noon on Gregorian date $D_0$ (day-of-month $d_0$) and $j_0 + 1$ is the next local solar noon on $D_1 = D_0 + 1\text{ day}$ (day-of-month $d_1$).

### 2. Anchor targets

At the noon of each day the numerology carrier is pinned to a compass point, or to the origin for 6:

$$T_k = \begin{cases}
0 & k = 6 \\
e^{i\Theta_k} & k \neq 6
\end{cases}
\qquad
\begin{aligned}
&\Theta_1 = 90^\circ,\; \Theta_2 = 45^\circ,\; \Theta_3 = 135^\circ,\; \Theta_4 = 0^\circ,\\
&\Theta_5 = 180^\circ,\; \Theta_7 = -45^\circ,\; \Theta_8 = -135^\circ,\; \Theta_9 = -90^\circ .
\end{aligned}$$

These anchors sum to zero, $\sum_{k=1}^{9} T_k = 0$, which makes the constant DC harmonic vanish ($c_0 = 0$).

### 3. The 16 Fejér–Hermite phasors and month-boundary Hermite bridge

Within a calendar month ($d_1 = d_0 + 1$), consecutive days advance by $+1 \pmod 9$, so each of the 16 harmonics $m \in \{-8,\dots,-1, 1, \dots, 8}$ follows the exact 9-day periodic Fejér–Hermite carrier at $s = d_0 + u$:

$$c_m = \left(1 - \frac{|m|}{9}\right)\frac{1}{9}\sum_{k=1}^{9} T_k \, e^{-i 2\pi m k / 9}, \qquad v_m^{\text{within}}(u) = c_m \, e^{i 2\pi m (d_0 + u) / 9}.$$

Summing over all 16 harmonics gives the Fejér-kernel average $Z_{\text{FH}}(s) = \sum_{k=1}^{9} T_k F_9(s - k)$, which hits $T_{\mathrm{dr}(d_0)}$ at $u=0$ and $T_{\mathrm{dr}(d_0+1)}$ at $u=1$ with zero derivative $\dot Z_{\text{FH}}(k) = 0$ at every integer day and zero overshoot $|Z_{\text{FH}}(s)| \le 1$.

Across a **month boundary** ($d_1 = 1$, covering $31 \to 1$, $30 \to 1$, leap $29 \to 1$, non-leap $28 \to 1$, and the year boundary Dec 31 $\to$ Jan 1), the 16 individual phasors transition between their exact noon-$d_0$ and noon-$1$ states via the cubic Hermite smoothstep $\sigma(u) = 3u^2 - 2u^3$:

$$v_m^{\text{bridge}}(u) = (1 - \sigma(u))\, v_m(d_0) + \sigma(u)\, v_m(1),$$

whose sum is the convex combination

$$Z_{\text{bridge}}(u) = \sum_{m \neq 0} v_m^{\text{bridge}}(u) = (1 - \sigma(u))\, T_{\mathrm{dr}(d_0)} + \sigma(u)\, T_1.$$

Properties (all verified numerically to $\sim 10^{-15}$):

- **Exact noon anchors**: $Z_{\text{num}}(j_0) = T_{\mathrm{dr}(d_0)}$ on all 365/366 days of every year.
- **$C^1$-smooth stationary dwell**: $\sigma'(0) = \sigma'(1) = 0$ matches $\dot Z_{\text{FH}}(k) = 0$, so position and velocity are continuous across every month and year boundary, with $\dot Z_{\text{num}} = 0$ at every local solar noon.
- **Zero overshoot**: since $\sigma(u) \in [0, 1]$ and $|T_k| \le 1$, $|Z_{\text{bridge}}(u)| \le (1 - \sigma(u))|T_{\mathrm{dr}(d_0)}| + \sigma(u)|T_1| \le 1$ everywhere.
- **Non-leap Feb 28 $\to$ Mar 1**: $\mathrm{dr}(28) = 1 = \mathrm{dr}(1)$, so $T_{\mathrm{dr}(28)} = T_1 = +i$ and $Z_{\text{bridge}}(u) \equiv +i$ identically across that 24-hour span.

The coefficients $c_m$ are listed in `model_parameters.json` (`fejer_hermite_phasors_cm`) and embedded in the HTML explorer.

### 4. The 10 astrological bodies

The bodies, in `BODY_ORDER`, are Sun, Jupiter, Saturn, Moon, Venus, Uranus, Neptune, Mars, Mercury and Pluto. For each body $b$ the model computes the geocentric ecliptic longitude $\lambda_b(t)$ and geocentric distance $d_b(t)$:

- Planets: Standish (1992) JPL approximate Keplerian elements with secular rates, heliocentric positions minus Earth's.
- Sun: opposite Earth's heliocentric position.
- Moon: a truncated lunar series (Meeus Ch. 47) for geocentric tropical longitude and distance.

Planetary and solar J2000 longitudes are referred to the tropical equinox of date by adding the IAU precession $1.39697^\circ \, T$ ($T$ = Julian centuries since J2000.0); the lunar series is already referred to the mean equinox of date.

Each body is weighted by its Newtonian gravitational potential $M_b / d_b(t)$ raised to $\gamma = 1/5$, normalized by the Sun's potential at 1 AU, $\Phi_{\odot 0} = M_\odot / \text{AU}$:

$$w_b(t) = \frac{A_{\text{astro}}}{\Sigma_0}\left(\frac{M_b / d_b(t)}{\Phi_{\odot 0}}\right)^{\gamma},
\qquad A_{\text{astro}} = \frac{1}{9},\quad \gamma = \frac{1}{5},$$

$$\Sigma_0 = \sum_{b=1}^{10}\left(\frac{M_b / \bar d_b}{\Phi_{\odot 0}}\right)^{1/5} = 1.732463,$$

where $\bar d_b$ are fixed reference distances (1 AU for Sun, Mercury and Venus; the mean geocentric distance 385,000.56 km for the Moon; the orbital semi-major axis for the other planets). $\Sigma_0$ depends only on constants, so the normalization is timeless.

$$Z_{\text{astro}}(t) = \sum_{b=1}^{10} w_b(t)\, e^{i \lambda_b(t)}.$$

### 5. Outer boundary $R_{\text{out}}$, classification, and equal-area threshold $R_6 = R_{\text{out}}/3$

Because $|Z_{\text{num}}(t)| \le 1$ identically (convex Fejér kernel and convex Hermite bridge) and $|Z_{\text{astro}}(t)| \le \sum_{b=1}^{10} w_b(t)$, the total trajectory is strictly bounded inside the disc of radius

$$R_{\text{out}} = 1 + \sum_{b=1}^{10} w_b(d_{\min,b}) = 1.11546732,$$

where $d_{\min,b}$ is each body's analytic minimum possible geocentric distance from the J2000 Keplerian elements (Earth perihelion $a_E(1-e_E)$ for the Sun; $a_E(1-e_E) - a_b(1+e_b)$ for Mercury and Venus; $a_b(1-e_b) - a_E(1+e_E)$ for Mars through Pluto) and the Meeus Ch. 47 lunar distance series ($385{,}000.56 - (20{,}905.355 + 3{,}699.111 + 2{,}955.968 + 569.925) = 356{,}870.201\text{ km}$). Over 2027 at 5-minute resolution, $\max_t \sum_b w_b(t) = 0.112420$ and $\max_t |Z(t)| = 1.091362 < R_{\text{out}}$.

$$P(Z) = \begin{cases}
6 & |Z| \le R_6 \\
\text{sector}\big(\operatorname{atan2}(y, x)\big) & |Z| > R_6
\end{cases}$$

with sector map ($\text{sector index} = \operatorname{round}(\theta / 45^\circ)$): $0 \to 4$, $1 \to 2$, $2 \to 1$, $3 \to 3$, $\pm 4 \to 5$, $-3 \to 8$, $-2 \to 9$, $-1 \to 7$.

The center radius $R_6$ is set analytically so that the area of the center `6` disk equals the area of each of the 8 outer $45^\circ$ annular sectors inside the classification disc of radius $R_{\text{out}}$:

$$\pi R_6^2 = \frac{1}{8}\pi\left(R_{\text{out}}^2 - R_6^2\right) \iff 8 R_6^2 = R_{\text{out}}^2 - R_6^2 \iff 9 R_6^2 = R_{\text{out}}^2 \iff R_6 = \frac{R_{\text{out}}}{3} \approx 0.37182244.$$

Every one of the 9 regions then occupies an exact area of $\tfrac{1}{9}\pi R_{\text{out}}^2$, and both the interactive explorer and the HD poster/video draw the 8 outer sectors to exactly $R_{\text{out}}$ and the center disk to exactly $R_6$ on the same pixel scale.

### 6. Diagnostic entropy check

As a diagnostic, the script also evaluates the 9-class Shannon entropy

$$H = -\sum_{p=1}^{9} q_p \log_2 q_p$$

over 35,040 equally spaced samples in 2027 (4 per hour; maximum $\log_2 9 = 3.169925$ bits) both at the model's equal-area threshold $R_6 = R_{\text{out}}/3$ and at the grid-searched entropy-maximizing radius $R_6^* \in [0.12, 0.40]$.

## Results (2027 audit & diagnostic comparison)

High-resolution entropy and class shares use the 35,040-sample (15-minute) grid; noon accuracy, 24 h day-match, and Day-6 center dwell use the 8,760-sample hourly grid.

| Quantity | Active model ($R_6 = R_{\text{out}}/3$) | Diagnostic max-entropy ($R_6^* = 0.23545$) |
|---|---|---|
| Outer disc boundary $R_{\text{out}}$ | $1.115467$ (2027 max $|Z| = 1.091362$) | $1.115467$ |
| Center radius threshold | $R_{\text{out}}/3 \approx 0.371822$ | $0.235450$ |
| Entropy $H$ (35,040 samples) | $3.125988 / 3.169925$ bits ($98.6139\%$) | $3.137627 / 3.169925$ bits ($98.9811\%$) |
| Noon anchor accuracy (365 noons) | $365 / 365$ ($100.00\%$) | $365 / 365$ ($100.00\%$) |
| Full 24 h agreement with day-of-month digit root (8,760 h) | $85.21\%$ | $85.64\%$ |
| Share of 6-day hours inside center disk (8,760 h) | $97.57\%$ ($\sim 23.4$ h/day) | $82.18\%$ ($\sim 19.7$ h/day) |
| Class shares 1…9 (%, 35,040 samples) | 16.04, 12.75, 9.81, 8.79, 8.60, 15.51, 8.84, 8.64, 11.02 | 16.94, 13.31, 9.83, 9.22, 9.94, 10.91, 9.63, 8.65, 11.57 |

Note: Under calendar day-of-month numerology, days 1, 10, 19, 28 occur 48 times/year (digit root 1) whereas days 5–9, 14–18, 23–27 occur 36 times/year, which naturally makes classes 1 and 2 slightly more frequent than 5–9.

Examples (longitude 0, UTC):
- `2027-01-15 12:00 UTC` $\to$ Day 15 $\to 1+5 = 6$, $r = 0.0612 \le R_6$, personality **6 · Harmonic Fulcrum**.
- `2027-01-31 12:00 UTC` $\to$ Day 31 $\to 3+1 = 4$, personality **4 · Institutional Architect**.
- `2027-02-01 12:00 UTC` $\to$ Day 1 $\to 1$, $x = +0.0463, y = +0.9532, r = 0.9543 > R_6$, personality **1 · Sovereign Mogul**.

## Requirements

- Python 3.9 or newer (developed with 3.13)
- `numpy`, `Pillow`
- `ffmpeg` on `PATH`, only for the MP4 video

```bash
python3 -m venv .venv && . .venv/bin/activate
pip install numpy pillow
```

## How to Run

```bash
# Reproduce all outputs (audit report, JSON, HTML explorer, PNG poster, 365 s HD MP4):
python3 chrono_phasor_ennead.py --out-dir .

# Fast mathematical audit + JSON + HTML only (skip MP4 encoding and the poster):
python3 chrono_phasor_ennead.py --no-video --out-dir .

# Evaluate any birth timestamp (ISO, UTC) and birthplace longitude (degrees East):
python3 chrono_phasor_ennead.py --no-video --birth "2027-02-01 12:00:00" --lon 0.0
```

Options:

| Option | Meaning |
|---|---|
| `--out-dir DIR` | Directory for generated files (default: current directory). |
| `--no-video` | Skip the MP4 render. The summary poster is produced by the video renderer, so it is skipped too. |
| `--birth "YYYY-MM-DD HH:MM:SS"` | Evaluate one birth. Interpreted as UTC; if the string carries a UTC offset (e.g. `2027-01-15 17:30:00+03:00`), it is converted to UTC. |
| `--lon DEG` | Birthplace longitude, degrees East (default 0). |

## Outputs

- `chrono_phasor_ennead.py` — Complete self-contained reference model, audit suite, CLI, HTML generator, and parallel HD video renderer.
- `phasor_simulation_365d.mp4` — 365-second (`1 sec/day`, `24 fps = 1 frame/hour`, `1280×720` H.264) 26-phasor simulation of calendar year 2027.
- `chrono_phasor_explorer.html` — Interactive HTML5 Canvas birth-time explorer, generated by the script with the model's constants embedded.
- `chrono_phasor_summary.png` — High-resolution Day-365 full-year rosette summary poster.
- `model_parameters.json` — Exact exported phasor coefficients, 10-body ephemeris ranges, RGB palette, outer boundary $R_{\text{out}}$, equal-area metrics at $R_6 = R_{\text{out}}/3$, and diagnostic max-entropy metrics.
- `test_chrono_phasor.py` — Automated pytest suite (8 tests covering Fejér–Hermite properties, equal-area $R_6 = R_{\text{out}}/3$ + Monte Carlo disc check, $R_{\text{out}}$ containment, month/year boundary continuity & dwell, JPL DE441 ephemeris checks, single-birth edge cases, and JSON parity).

### `model_parameters.json` fields

| Field | Meaning |
|---|---|
| `epoch_calendar_year`, `jd_day0_noon_utc` | 2027; JD 2461406.0 = 2026-12-31 12:00 UTC = Day 0.0. |
| `numerology_calendar_rule` | Description of the day-of-month + Hermite bridge rule. |
| `r_out`, `r_out_formula`, `r_out_empirical_2027_max_z_tot`, `r_out_empirical_2027_max_sum_w` | Analytic outer boundary $R_{\text{out}} = 1.11546732$ and 2027 empirical maxima. |
| `r6_threshold`, `r6_formula` | Equal-area threshold $R_6 = R_{\text{out}}/3 \approx 0.37182244$ and its derivation. |
| `shannon_entropy_bits`, `max_uniform_entropy_bits`, `uniform_efficiency_pct` | $H(R_6)$, $\log_2 9$, and their ratio. |
| `noon_accuracy_365`, `overall_24h_day_match_pct`, `day6_24h_dwell_pct` | Hourly audit scores at $R_6 = R_{\text{out}}/3$. |
| `class_probabilities_pct` | Class shares at $R_6 = R_{\text{out}}/3$ from the 35,040-sample grid. |
| `diagnostic_max_entropy` | Diagnostic comparison at the entropy-maximizing $R_6^*$. |
| `astro_coupling_A_astro`, `pogson_exponent_gamma`, `solar_reference_Phi_sun_0_kg_per_m`, `timeless_normalization_Sigma_0` | Weight constants. |
| `rgb_palette` | RGB colour of each personality. |
| `fejer_hermite_phasors_cm` | $c_m$ (real, imaginary, amplitude) for $m = \pm 1 \dots \pm 8$. |
| `astrological_bodies` | Mass, reference distance, and 2027 distance and weight ranges per body. |

## Chrono Phasor Explorer (HTML)

Open `chrono_phasor_explorer.html` in a browser. It recomputes the full 26-phasor model in JavaScript for calendar year 2027 at longitude 0 (UTC = Local Solar Time), using the exact same day-of-month Hermite bridge, $R_{\text{out}}$, $R_6 = R_{\text{out}}/3$, orbital elements, masses, and palette as the Python model.

Controls:

- **Play 1d/s / Pause** — animates time forward at the chosen speed and pauses it.
- **1× / 5× / 20×** — cycles playback speed (1, 5, or 20 solar days per second) and loops smoothly across New Year.
- **Jan 15 (Day 15→6)** — jumps to 2027-01-15 12:00 (Day 15, digit root 6).
- **Feb 1 (Day 1→1)** — jumps to 2027-02-01 12:00 (Day 1, digit root 1).
- **Solar Day t** slider — scrubs continuous time across all of 2027 from `t = 0.50` (2027-01-01 00:00) to `t = 365.49` (2027-12-31 23:46) in steps of 0.01 day.

Readouts:

- **Wheel** — 8 coloured sectors drawn to $R_{\text{out}}$, dashed unit circle, equal-area orange center disk of radius $R_6 = R_{\text{out}}/3$, and the 26 tip-to-tail phasors.
- **Title** — active personality, e.g. `1 · Sovereign Mogul`.
- **Digit chain** — day-of-month digit sum and date/time, e.g. `Day 1 → 1 · 2027-02-01 12:00` or `Day 31 → 3+1=4 · 2027-01-31 12:00`.
- **Coordinates** — $x$, $y$, and $r$ compared with $R_6 = R_{\text{out}}/3$.
- **10-body table** — geocentric distance (AU), weight $w \propto (M/d)^{1/5}$, and zodiac sign/degree.

## CP-6: Astro-Modulated Variable Daily Peaks

`variable_peaks.py` (exposed via `chrono_phasor_ennead.compute_cp6_targets`, exported to `model_parameters.json`, and mirrored in `chrono_phasor_explorer.html` with **0 JS–Python mismatches**) replaces the fixed anchor $T_k$ with a smooth, area-preserving astrological peak $P_d = \Phi_k(I_d)$ inside class $k$'s safe region:

1. **Interference $I_d$ & Birthplace-Longitude Rule:** $I_d = Z_{\text{astro}}(\text{noon}_d)$ is the CP-0 Chaldean-aligned planetary interference at Greenwich noon (`UT = noon_jd(d)`, `lon = 0`). Keeping $P_d$ a pure calendar-day anchor ensures a single continuous 1D LST carrier (matching the explorer) with zero longitude discontinuity across midnight, while birthplace longitude still enters $Z_{\text{tot}} = Z_{\text{num,var}}(\text{LST}) + Z_{\text{astro}}(\text{UT})$ via exact birth UT and the civil-to-LST offset.
2. **Empirical Normalization & Area-Preserving Map $\Phi_k(I_d)$:** $I_d$ is whitened using its calibrated 1900–2030 mean/std ($\mu = (-0.003588, +0.063540)$, $\sigma = (0.015352, 0.012595)$) into $(z_x, z_y)$:
   - **Class 6** (center disc $|Z| \le R_6$): $r_{6,\max} = \beta (R_6 - A_{\max})$, $P_d = r_{6,\max}\sqrt{(1 - e^{-(z_x^2+z_y^2)/2})/(z_x^2+z_y^2)}\,(z_x + i z_y)$ ($C^\infty$, exact area-preserving Gaussian-to-disc map).
   - **Outer 8 classes** (45° annular wedge $R_6 < r \le R_{\text{out}}$): rotate $(z_x, z_y)$ to sector coordinates $(z_\parallel, z_\perp)$, apply $u_\parallel = \tfrac{1}{2}(1 + \tanh(\sqrt{2/\pi}\, z_\parallel))$ and $u_\perp = \tanh(\sqrt{2/\pi}\, z_\perp)$, map area-preservingly to $r_d = \sqrt{r_{\min}^2 + u_\parallel (r_{\max}^2 - r_{\min}^2)}$ with $r_{\max} = 1.0$, $r_{\min} = 1.0 - \alpha_r (1 - R_6 - A_{\max})$, and $\Delta\theta_d = \beta (\pi/8 - \arcsin(A_{\max}/r_d))\, u_\perp$.
   - Default parameters: $\beta = 0.85$, $\alpha_r = 0.60$ (chosen to span the usable region while preserving CP-0's target RMS radius $\ge 0.80$ guardrail: RMS = `0.8077` on the 32,049-person dataset, `0.8095` on the CP-0 benchmark).
3. **$C^4$ Rational Symmetric Smoothstep Carrier:** Between consecutive noons,
   $$h_5(s) = \frac{s^5}{s^5 + (1 - s)^5}, \qquad Z_{\text{num,var}}(t) = (1 - h_5(s)) P_0 + h_5(s) P_1,$$
   which is $C^\infty$ on $(0, 1)$ and $C^4$ (hence $C^1$ and $C^2$) across every noon with stationary dwell, preserves $|Z_{\text{num,var}}| \le 1$ and $|Z_{\text{tot}}| \le R_{\text{out}}$, and recomputes Venus's smooth inward pull directly against $Z_{\text{num,var}}$.
4. **Tighter Analytic Guaranteed Window & 1900–2030 Proof:** Using the exact worst-case neighbouring-peak distance $D_{\max} = 2.000$ across all 13 Gregorian calendar transitions, the analytic guaranteed half-window is **$h^* = 6.842\text{ h}$** (capped at **$[06{:}00, 18{:}00]$ LST**, analytic $\pm 6\text{ h}$ net margin `+0.0118`). Verified **100.0% numerology fidelity** and $|Z_{\text{tot}}| \le R_{\text{out}}$ on all **47,847 days (1900–2030)** across 13 LST hours `06:00..18:00` and 7 longitudes `-180°..+180°`.
5. **Real-Dataset Within-Class Spread (32,049 persons):** Within-class 2D variance rises from `0.000618` (fixed peaks) and `0.001508` (initial prototype, 0.3%) to **`0.02171`** (**3.40% of total variance**, **14.4×** the initial prototype and **35.1×** fixed peaks), lowering the class-only $R^2$ ceiling to **`0.96599`** (vs `1.00000` with peaks).

## Caveats and Limitations

- **Longitude** uses Local Solar Time ($\text{UTC} + \text{lon}/15\text{ h}$), not civil time zones. The HTML explorer and video are for longitude 0; use `--birth` with `--lon` for other birthplaces.
- **Other years**: the audit, JSON, explorer, and video are for 2027. `--birth` works for any Gregorian year (including leap years such as 2024 with Feb 29 $\to$ Mar 1).
- **Ephemerides** are approximate analytical series (Standish 1992 elements, truncated Meeus lunar series), accurate to $< 0.08^\circ$ against NASA JPL DE441 in 2027.
- The model is a designed mathematical mapping, not an empirically validated personality predictor.
