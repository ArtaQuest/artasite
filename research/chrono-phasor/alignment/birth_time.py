"""Fixed 09:00 local civil birth-time resolver with guaranteed LST window clamping.

Implements the CP-0 birth-time rule:
  1. Convert 09:00 local civil time on `dob` in the birthplace IANA timezone
     (`zoneinfo`) to exact civil UT and Local Solar Time on `dob`, wrapping
     `(lon_deg / 15 - utc_offset_hours)` modulo 24 h into `[-12, +12)` so
     International Date Line zones (e.g. Pacific/Kiritimati UTC+14) stay on
     the true solar day.
  2. Keep the civil 09:00 instant iff its LST lies within the model's
     guaranteed window [12 - h*, 12 + h*] around local solar noon, where
     h* = min(cap_half_window_hours, h_max(A_max, R6)) guarantees 100%
     day-of-month numerology fidelity continuously on [12 - h*, 12 + h*].
  3. Otherwise clamp LST to the nearest guaranteed endpoint and shift UT
     consistently: `ut_jd = ut_jd_civil + (lst_h - raw_lst) / 24.0`.
  4. If the birthplace cannot be geocoded (missing lon_deg or valid tz_name),
     fall back to 09:00 LST at longitude 0.0 (clamped only if h* < 3.0 h).
"""

from __future__ import annotations

import datetime
import math
import sys
from dataclasses import dataclass
from pathlib import Path
from typing import List, Optional, Sequence, Tuple
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

import numpy as np

_MODEL_DIR = str(Path(__file__).resolve().parent.parent / "model")
if _MODEL_DIR not in sys.path:
    sys.path.insert(0, _MODEL_DIR)

import chrono_phasor_ennead as cpe  # noqa: E402

SECTOR_HALF_ANGLE_RAD = math.radians(22.5)
DEFAULT_CIVIL_HOUR = 9.0
DEFAULT_CAP_HALF_WINDOW_HOURS = 6.0


def noon_jd(dob: datetime.date) -> float:
    """Julian Date of 12:00 noon on Gregorian date `dob`."""
    return float(dob.toordinal() + 1721425)


def digit_root(day_of_month: int) -> int:
    """Fixed base-10 repeated digit sum for calendar day of month (1..31 -> 1..9)."""
    if not (1 <= int(day_of_month) <= 31):
        raise ValueError(f"day_of_month must be in 1..31, got {day_of_month}")
    return ((int(day_of_month) - 1) % 9) + 1


def _wrap_angle_rad(angle: float) -> float:
    """Wrap angle to (-pi, pi]."""
    return (angle + math.pi) % (2.0 * math.pi) - math.pi


def class_boundary_margin(z: complex, target_class: int, r6: float) -> float:
    """Rigorous lower bound on Euclidean distance from `z` to complement of `target_class`.

    Positive iff `z` is strictly inside `target_class`; any perturbation `dz`
    with `|dz| < margin` is mathematically guaranteed not to change the class.
    """
    r = abs(z)
    if target_class == 6:
        return float(r6 - r)

    if r <= r6:
        return float(r - r6)

    target_rad = math.radians(cpe.TARGET_ANGLES_DEG[target_class])
    dtheta = abs(_wrap_angle_rad(math.atan2(z.imag, z.real) - target_rad))
    if dtheta >= SECTOR_HALF_ANGLE_RAD:
        return -float(r * math.sin(dtheta - SECTOR_HALF_ANGLE_RAD))

    d_radial = r - r6
    d_ray = r * math.sin(SECTOR_HALF_ANGLE_RAD - dtheta)
    return float(min(d_radial, d_ray))


def _canonical_representative_dates() -> List[datetime.date]:
    """Dates covering all 13 Gregorian calendar transition pairs (within-month + 28/29/30/31->1).

    Evaluating both morning [12-h, 12] and afternoon [12, 12+h] around every
    date in this set covers every possible (prev_day -> day -> next_day)
    trajectory segment in the entire Gregorian calendar.
    """
    dates: List[datetime.date] = []
    # All 9 within-month digit-root neighborhoods (days 2..10 in Jan 2024)
    for d in range(2, 11):
        dates.append(datetime.date(2024, 1, d))
    # Month boundaries: 31->1, 29->1, 30->1, and non-leap 28->1
    dates.extend(
        [
            datetime.date(2024, 1, 31),
            datetime.date(2024, 2, 1),
            datetime.date(2024, 2, 29),
            datetime.date(2024, 3, 1),
            datetime.date(2024, 4, 30),
            datetime.date(2024, 5, 1),
            datetime.date(2027, 2, 28),
            datetime.date(2027, 3, 1),
        ]
    )
    return dates


def compute_guaranteed_half_window(
    astro_bound: float,
    r6: float,
    step_hours: float = 0.05,
    cap_hours: Optional[float] = DEFAULT_CAP_HALF_WINDOW_HOURS,
    safety_eps: float = 1e-6,
) -> Tuple[float, float, float]:
    """Derive the guaranteed LST half-window around local solar noon.

    Uses a conservative one-step backoff and half-step Lipschitz margin buffer
    when the boundary is reached before 12 h so the guarantee holds continuously
    on `[12 - active_h, 12 + active_h]`, not only on discrete grid nodes.

    Returns:
      (active_half_window_hours, raw_max_half_window_hours, min_net_margin_at_active)
    where `min_net_margin_at_active = min_num_margin - astro_bound > 0` across
    all 13 Gregorian calendar transitions whenever `active_half_window_hours > 0`.
    """
    if astro_bound < 0.0 or not math.isfinite(astro_bound):
        raise ValueError(f"astro_bound must be finite and >= 0, got {astro_bound}")
    if r6 <= 0.0 or not math.isfinite(r6):
        raise ValueError(f"r6 must be finite and > 0, got {r6}")

    rep_dates = _canonical_representative_dates()
    rep_jds = np.array([noon_jd(d) for d in rep_dates], dtype=np.float64)
    rep_drs = [digit_root(d.day) for d in rep_dates]
    n_rep = len(rep_jds)

    n_steps = int(round(12.0 / step_hours))
    offsets_h = np.linspace(0.0, 12.0, n_steps + 1)

    last_ok_idx = -1
    min_margins: List[float] = []
    max_step_dz = 0.0
    z_m_prev: Optional[np.ndarray] = None
    z_p_prev: Optional[np.ndarray] = None

    for idx, h in enumerate(offsets_h):
        if h == 0.0:
            jds = rep_jds
            drs = rep_drs
        else:
            delta_d = h / 24.0
            jds = np.concatenate([rep_jds - delta_d, rep_jds + delta_d])
            drs = rep_drs + rep_drs
        z_num = np.sum(cpe.evaluate_numerology_phasors(jds), axis=0)
        if h == 0.0:
            z_m_prev = z_num
            z_p_prev = z_num
        else:
            z_m = z_num[:n_rep]
            z_p = z_num[n_rep:]
            if z_m_prev is not None and z_p_prev is not None:
                step_dz = max(
                    float(np.max(np.abs(z_m - z_m_prev))),
                    float(np.max(np.abs(z_p - z_p_prev))),
                )
                if step_dz > max_step_dz:
                    max_step_dz = step_dz
            z_m_prev = z_m
            z_p_prev = z_p

        worst_margin = min(
            class_boundary_margin(complex(z), dr, r6) for z, dr in zip(z_num, drs)
        )
        net_margin = worst_margin - astro_bound
        min_margins.append(net_margin)
        if net_margin > safety_eps:
            last_ok_idx = idx
        else:
            break

    # If noon itself failed, return 0 window and negative margin
    if not min_margins or last_ok_idx < 0:
        return 0.0, 0.0, float(min_margins[0] if min_margins else -astro_bound)

    # Conservative continuous guarantee: back off by one grid step when the
    # boundary is reached before 12 h, and require a half-step Lipschitz buffer
    # (class_boundary_margin is 1-Lipschitz in z_num).
    cont_eps = max(safety_eps, 0.5 * max_step_dz)
    if last_ok_idx < len(offsets_h) - 1:
        last_ok_idx = max(0, last_ok_idx - 1)
    while last_ok_idx > 0 and min_margins[last_ok_idx] <= cont_eps:
        last_ok_idx -= 1
    if min_margins[0] <= cont_eps:
        return 0.0, 0.0, float(min_margins[0])

    raw_max_h = float(offsets_h[last_ok_idx])
    active_h = raw_max_h if cap_hours is None else min(raw_max_h, float(cap_hours))
    # Compute worst net margin over [0, active_h]
    active_idx = min(int(round(active_h / step_hours)), last_ok_idx)
    min_net_active = float(min(min_margins[: active_idx + 1]))
    return float(active_h), float(raw_max_h), min_net_active


@dataclass(frozen=True)
class BirthTimeRecord:
    """Resolved birth time for a single person."""

    dob: datetime.date
    lon_deg: float
    tz_name: Optional[str]
    raw_lst_hours: float
    lst_hours: float
    ut_jd: float
    lst_jd: float
    status: str  # "civil_0900", "clamped", or "fallback"
    half_window_hours: float


@dataclass(frozen=True)
class BirthTimeSummary:
    """Aggregate statistics for a batch of resolved birth times."""

    n_total: int
    n_civil: int
    n_clamped: int
    n_fallback: int
    clamp_rate: float
    fallback_rate: float
    half_window_hours: float


def _parse_dob(dob: datetime.date | str) -> datetime.date:
    if isinstance(dob, datetime.datetime):
        return dob.date()
    if isinstance(dob, datetime.date):
        return dob
    return datetime.date.fromisoformat(str(dob).strip())


def resolve_birth_time(
    dob: datetime.date | str,
    lon_deg: Optional[float] = None,
    tz_name: Optional[str] = None,
    half_window_hours: float = DEFAULT_CAP_HALF_WINDOW_HOURS,
    civil_hour: float = DEFAULT_CIVIL_HOUR,
) -> BirthTimeRecord:
    """Resolve 09:00 local civil time to (ut_jd, lst_jd) under the guaranteed LST rule."""
    date_obj = _parse_dob(dob)
    lo_lst = 12.0 - float(half_window_hours)
    hi_lst = 12.0 + float(half_window_hours)
    j_noon = noon_jd(date_obj)

    valid_lon = (
        lon_deg is not None
        and isinstance(lon_deg, (int, float))
        and math.isfinite(float(lon_deg))
        and -180.0 <= float(lon_deg) <= 180.0
    )

    tz_obj: Optional[ZoneInfo] = None
    if valid_lon and tz_name:
        try:
            tz_obj = ZoneInfo(str(tz_name).strip())
        except (ZoneInfoNotFoundError, ValueError, KeyError):
            tz_obj = None

    if not valid_lon or tz_obj is None:
        # Ungeocodable fallback: 09:00 LST at longitude 0.0 (clamped only if h* < 3h)
        raw_lst = float(civil_hour)
        lst_h = min(max(raw_lst, lo_lst), hi_lst)
        lst_jd_val = j_noon + (lst_h - 12.0) / 24.0
        ut_jd_val = lst_jd_val  # lon = 0.0 -> UT == LST
        return BirthTimeRecord(
            dob=date_obj,
            lon_deg=0.0,
            tz_name=None,
            raw_lst_hours=raw_lst,
            lst_hours=lst_h,
            ut_jd=ut_jd_val,
            lst_jd=lst_jd_val,
            status="fallback",
            half_window_hours=float(half_window_hours),
        )

    lon_val = float(lon_deg)
    hour_int = int(math.floor(civil_hour))
    min_int = int(round((civil_hour - hour_int) * 60.0))
    dt_civil = datetime.datetime(
        date_obj.year, date_obj.month, date_obj.day, hour_int, min_int, 0, tzinfo=tz_obj
    )
    offset = dt_civil.utcoffset()
    offset_hours = 0.0 if offset is None else offset.total_seconds() / 3600.0

    # Wrap (lon_deg / 15 - utc_offset_hours) modulo 24h into [-12, +12) so
    # International Date Line zones (e.g. Pacific/Kiritimati UTC+14 at lon -157.3)
    # resolve to their true local solar time (~08:31) and exact civil UTC instant.
    solar_offset_h = ((lon_val / 15.0 - offset_hours + 12.0) % 24.0) - 12.0
    raw_lst = float(civil_hour) + solar_offset_h
    if lo_lst - 1e-12 <= raw_lst <= hi_lst + 1e-12:
        lst_h = min(max(raw_lst, lo_lst), hi_lst)
        status = "civil_0900"
    else:
        lst_h = min(max(raw_lst, lo_lst), hi_lst)
        status = "clamped"

    lst_jd_val = j_noon + (lst_h - 12.0) / 24.0
    ut_jd_civil = j_noon + (float(civil_hour) - offset_hours - 12.0) / 24.0
    ut_jd_val = ut_jd_civil + (lst_h - raw_lst) / 24.0
    return BirthTimeRecord(
        dob=date_obj,
        lon_deg=lon_val,
        tz_name=str(tz_name).strip(),
        raw_lst_hours=raw_lst,
        lst_hours=lst_h,
        ut_jd=ut_jd_val,
        lst_jd=lst_jd_val,
        status=status,
        half_window_hours=float(half_window_hours),
    )


def resolve_birth_times_batch(
    rows: Sequence[Tuple[datetime.date | str, Optional[float], Optional[str]]],
    half_window_hours: float = DEFAULT_CAP_HALF_WINDOW_HOURS,
) -> Tuple[List[BirthTimeRecord], BirthTimeSummary]:
    """Resolve a batch of `(dob, lon_deg, tz_name)` rows and summarize clamp/fallback rates."""
    records = [
        resolve_birth_time(dob, lon_deg, tz_name, half_window_hours=half_window_hours)
        for dob, lon_deg, tz_name in rows
    ]
    n_total = len(records)
    n_civil = sum(1 for r in records if r.status == "civil_0900")
    n_clamped = sum(1 for r in records if r.status == "clamped")
    n_fallback = sum(1 for r in records if r.status == "fallback")
    denom = float(n_total) if n_total > 0 else 1.0
    summary = BirthTimeSummary(
        n_total=n_total,
        n_civil=n_civil,
        n_clamped=n_clamped,
        n_fallback=n_fallback,
        clamp_rate=n_clamped / denom if n_total > 0 else 0.0,
        fallback_rate=n_fallback / denom if n_total > 0 else 0.0,
        half_window_hours=float(half_window_hours),
    )
    return records, summary
