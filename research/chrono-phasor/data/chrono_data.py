"""Reusable data preparation, target evaluation, deduplication, and split API.

Imported by ``prepare.py`` and downstream lanes (CP-2 embeddings, CP-3 parameter
search, CP-4 fine-tuning). Works on CPU with no network access.

Key conventions (CP-1 #465 + Arash scope notes on #464/#465):
- Continuous 2D regression target ``Z_tot = (target_x, target_y)`` plus derived
  9-way ``label`` (1..9) from the Chrono Phasor model in ``../model/``.
- Default birth-time rule: 09:00 local civil time at ``place_of_birth`` using
  historical UTC offsets (``zoneinfo``), clamped to the guaranteed Local Solar
  Time window ``[06:00, 18:00]`` so every birth date provably lands in its
  day-of-month digit-root class. Un-geocodable places fall back to 09:00 LST at
  longitude 0 (09:00 UTC).
- Person-grouped, near-duplicate-safe train/val/test splits with uniform 9-class
  val and test sets, plus ``resample_uniform`` for parameter search (CP-3).
"""

from __future__ import annotations

import csv
import datetime
import hashlib
import importlib.util
import json
import math
import re
import sys
from pathlib import Path
from typing import Any, Callable, Mapping, Sequence
from urllib.parse import urlparse
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

import numpy as np
from PIL import Image

# Default guaranteed Local Solar Time window [hours] for 100% numerology
# fidelity under the base model bound |Z_astro| <= 0.11547.
DEFAULT_GUARANTEED_LST_WINDOW: tuple[float, float] = (6.0, 18.0)
DEFAULT_BIRTH_HOUR_CIVIL: float = 9.0
DEFAULT_PHASH_THRESHOLD: int = 6

# Precomputed 32x32 orthonormal 1D DCT-II matrix for pure-NumPy 64-bit pHash.
_DCT_N = 32
_DCT_K = np.arange(_DCT_N, dtype=np.float64)[:, None]
_DCT_I = np.arange(_DCT_N, dtype=np.float64)[None, :]
_DCT_MAT = np.cos(np.pi * (2.0 * _DCT_I + 1.0) * _DCT_K / (2.0 * _DCT_N))
_DCT_MAT[0, :] *= math.sqrt(1.0 / _DCT_N)
_DCT_MAT[1:, :] *= math.sqrt(2.0 / _DCT_N)

_MODEL_CACHE: Any = None


def load_base_model(model_path: str | Path | None = None) -> Any:
    """Load ``research/chrono-phasor/model/chrono_phasor_ennead.py`` dynamically."""
    global _MODEL_CACHE
    if model_path is None and _MODEL_CACHE is not None:
        return _MODEL_CACHE

    if model_path is None:
        resolved = Path(__file__).resolve().parent.parent / "model" / "chrono_phasor_ennead.py"
    else:
        resolved = Path(model_path).resolve()

    mod_name = "chrono_phasor_ennead"
    if model_path is None and mod_name in sys.modules:
        _MODEL_CACHE = sys.modules[mod_name]
        return _MODEL_CACHE

    spec = importlib.util.spec_from_file_location(mod_name, str(resolved))
    if spec is None or spec.loader is None:
        raise ImportError(f"Could not load chrono_phasor_ennead from {resolved}")
    module = importlib.util.module_from_spec(spec)
    sys.modules[mod_name] = module
    spec.loader.exec_module(module)
    if model_path is None:
        _MODEL_CACHE = module
    return module


# ------------------------------------------------------------------------------
# 1. PATH MAPPING & PEOPLE.CSV LOADING
# ------------------------------------------------------------------------------
def extract_slug(profile_url: str, fallback_photo_path: str = "") -> str:
    """Extract person slug from ``profile_url`` (last path segment)."""
    url = (profile_url or "").strip()
    if url:
        parsed = urlparse(url)
        path = parsed.path if parsed.scheme else url
        parts = [p for p in path.split("/") if p]
        if parts:
            slug = parts[-1]
            if slug.lower().endswith(".html"):
                slug = slug[:-5]
            if slug:
                return slug
    mapped = map_photo_path(fallback_photo_path)
    if mapped:
        parts = [p for p in mapped.split("/") if p]
        if len(parts) >= 2 and parts[0] == "photos":
            return parts[1]
    raise ValueError(f"Cannot extract person slug from profile_url={profile_url!r}")


def map_photo_path(raw_path: str) -> str:
    """Map an absolute or machine-specific photo path to ``photos/<slug>/<file>``.

    Example::

        /workspace/turkish-names/famousbirthdays/photos/ada/ada_1.jpg
        -> photos/ada/ada_1.jpg
    """
    if not raw_path:
        return ""
    norm = raw_path.strip().replace("\\", "/")
    marker = "/photos/"
    idx = norm.rfind(marker)
    if idx != -1:
        tail = norm[idx + len(marker) :].lstrip("/")
        return f"photos/{tail}" if tail else ""
    if norm.startswith("photos/"):
        return norm
    return norm.lstrip("/")


def parse_photo_paths(photo_paths_field: str, photo_path_field: str = "") -> list[str]:
    """Parse ``|``-separated ``photo_paths`` (fallback to ``photo_path``) into relative paths."""
    raw_items: list[str] = []
    if photo_paths_field and photo_paths_field.strip():
        raw_items = [p.strip() for p in photo_paths_field.split("|") if p.strip()]
    elif photo_path_field and photo_path_field.strip():
        raw_items = [photo_path_field.strip()]

    seen: set[str] = set()
    mapped: list[str] = []
    for item in raw_items:
        rel = map_photo_path(item)
        if rel and rel not in seen:
            seen.add(rel)
            mapped.append(rel)
    return mapped


def load_people_csv(csv_path: str | Path) -> list[dict[str, Any]]:
    """Load ``people.csv`` into a list of normalised person dicts."""
    rows: list[dict[str, Any]] = []
    seen_ids: set[str] = set()
    with open(csv_path, "r", encoding="utf-8", newline="") as f:
        reader = csv.DictReader(f)
        for row in reader:
            rel_paths = parse_photo_paths(row.get("photo_paths", ""), row.get("photo_path", ""))
            first_raw = row.get("photo_path", "") or (rel_paths[0] if rel_paths else "")
            slug = extract_slug(row.get("profile_url", ""), fallback_photo_path=first_raw)
            person_id = slug
            if person_id in seen_ids:
                # Disambiguate rare duplicate slugs deterministically
                suffix = 2
                while f"{slug}__{suffix}" in seen_ids:
                    suffix += 1
                person_id = f"{slug}__{suffix}"
            seen_ids.add(person_id)
            rows.append(
                {
                    "person_id": person_id,
                    "slug": slug,
                    "dob": (row.get("dob") or "").strip(),
                    "place_of_birth": (row.get("place_of_birth") or "").strip(),
                    "profile_url": (row.get("profile_url") or "").strip(),
                    "rel_paths": rel_paths,
                    "n_photos": len(rel_paths),
                }
            )
    return rows


# ------------------------------------------------------------------------------
# 2. OFFLINE GEOCODING & BIRTH-TIME RESOLUTION (09:00 CIVIL + GUARANTEED CLAMP)
# ------------------------------------------------------------------------------
# Compact built-in offline gazetteer: normalized place name -> (lon_deg, iana_tz).
# Covers high-frequency Turkish provinces/cities, US states/major cities, and
# major world countries/cities. Callers may pass a larger offline CSV/JSON table.
OFFLINE_PLACE_LOOKUP: dict[str, tuple[float, str]] = {
    # Turkey
    "turkey": (32.86, "Europe/Istanbul"),
    "turkiye": (32.86, "Europe/Istanbul"),
    "istanbul": (28.98, "Europe/Istanbul"),
    "ankara": (32.86, "Europe/Istanbul"),
    "izmir": (27.14, "Europe/Istanbul"),
    "bursa": (29.06, "Europe/Istanbul"),
    "antalya": (30.71, "Europe/Istanbul"),
    "adana": (35.32, "Europe/Istanbul"),
    "konya": (32.48, "Europe/Istanbul"),
    "gaziantep": (37.38, "Europe/Istanbul"),
    "mersin": (34.64, "Europe/Istanbul"),
    "kayseri": (35.49, "Europe/Istanbul"),
    "eskisehir": (30.52, "Europe/Istanbul"),
    "trabzon": (39.72, "Europe/Istanbul"),
    "samsun": (36.33, "Europe/Istanbul"),
    "diyarbakir": (40.23, "Europe/Istanbul"),
    "mugla": (28.36, "Europe/Istanbul"),
    "bodrum": (27.43, "Europe/Istanbul"),
    "sakarya": (30.40, "Europe/Istanbul"),
    "kocaeli": (29.92, "Europe/Istanbul"),
    "izmit": (29.92, "Europe/Istanbul"),
    # United States (states + major cities)
    "united states": (-98.58, "America/Chicago"),
    "usa": (-98.58, "America/Chicago"),
    "us": (-98.58, "America/Chicago"),
    "california": (-119.42, "America/Los_Angeles"),
    "los angeles": (-118.24, "America/Los_Angeles"),
    "san francisco": (-122.42, "America/Los_Angeles"),
    "san diego": (-117.16, "America/Los_Angeles"),
    "new york": (-74.01, "America/New_York"),
    "new york city": (-74.01, "America/New_York"),
    "brooklyn": (-73.95, "America/New_York"),
    "manhattan": (-73.97, "America/New_York"),
    "texas": (-99.90, "America/Chicago"),
    "houston": (-95.37, "America/Chicago"),
    "dallas": (-96.80, "America/Chicago"),
    "austin": (-97.74, "America/Chicago"),
    "florida": (-81.52, "America/New_York"),
    "miami": (-80.19, "America/New_York"),
    "orlando": (-81.38, "America/New_York"),
    "illinois": (-89.40, "America/Chicago"),
    "chicago": (-87.63, "America/Chicago"),
    "georgia": (-83.44, "America/New_York"),
    "atlanta": (-84.39, "America/New_York"),
    "pennsylvania": (-77.19, "America/New_York"),
    "philadelphia": (-75.17, "America/New_York"),
    "ohio": (-82.91, "America/New_York"),
    "michigan": (-84.56, "America/Detroit"),
    "detroit": (-83.05, "America/Detroit"),
    "new jersey": (-74.41, "America/New_York"),
    "virginia": (-78.66, "America/New_York"),
    "washington": (-120.74, "America/Los_Angeles"),
    "seattle": (-122.33, "America/Los_Angeles"),
    "arizona": (-111.09, "America/Phoenix"),
    "phoenix": (-112.07, "America/Phoenix"),
    "massachusetts": (-71.38, "America/New_York"),
    "boston": (-71.06, "America/New_York"),
    "tennessee": (-86.58, "America/Chicago"),
    "nashville": (-86.78, "America/Chicago"),
    "indiana": (-86.13, "America/Indiana/Indianapolis"),
    "missouri": (-91.83, "America/Chicago"),
    "maryland": (-76.64, "America/New_York"),
    "wisconsin": (-89.62, "America/Chicago"),
    "colorado": (-105.78, "America/Denver"),
    "denver": (-104.99, "America/Denver"),
    "minnesota": (-94.69, "America/Chicago"),
    "south carolina": (-81.16, "America/New_York"),
    "north carolina": (-79.02, "America/New_York"),
    "alabama": (-86.90, "America/Chicago"),
    "louisiana": (-91.96, "America/Chicago"),
    "kentucky": (-84.27, "America/New_York"),
    "oregon": (-120.55, "America/Los_Angeles"),
    "oklahoma": (-97.09, "America/Chicago"),
    "connecticut": (-72.76, "America/New_York"),
    "utah": (-111.09, "America/Denver"),
    "nevada": (-116.42, "America/Los_Angeles"),
    "las vegas": (-115.14, "America/Los_Angeles"),
    "iowa": (-93.10, "America/Chicago"),
    "arkansas": (-92.37, "America/Chicago"),
    "mississippi": (-89.40, "America/Chicago"),
    "kansas": (-98.48, "America/Chicago"),
    "new mexico": (-105.87, "America/Denver"),
    "nebraska": (-99.90, "America/Chicago"),
    "idaho": (-114.74, "America/Boise"),
    "hawaii": (-155.58, "Pacific/Honolulu"),
    "alaska": (-152.40, "America/Anchorage"),
    "washington, d.c.": (-77.04, "America/New_York"),
    "district of columbia": (-77.04, "America/New_York"),
    # Europe
    "united kingdom": (-0.13, "Europe/London"),
    "uk": (-0.13, "Europe/London"),
    "england": (-0.13, "Europe/London"),
    "london": (-0.13, "Europe/London"),
    "scotland": (-3.19, "Europe/London"),
    "wales": (-3.18, "Europe/London"),
    "northern ireland": (-5.93, "Europe/London"),
    "ireland": (-6.26, "Europe/Dublin"),
    "dublin": (-6.26, "Europe/Dublin"),
    "france": (2.35, "Europe/Paris"),
    "paris": (2.35, "Europe/Paris"),
    "germany": (10.45, "Europe/Berlin"),
    "berlin": (13.41, "Europe/Berlin"),
    "munich": (11.58, "Europe/Berlin"),
    "hamburg": (9.99, "Europe/Berlin"),
    "italy": (12.57, "Europe/Rome"),
    "rome": (12.50, "Europe/Rome"),
    "milan": (9.19, "Europe/Rome"),
    "spain": (-3.70, "Europe/Madrid"),
    "madrid": (-3.70, "Europe/Madrid"),
    "barcelona": (2.17, "Europe/Madrid"),
    "portugal": (-9.14, "Europe/Lisbon"),
    "netherlands": (4.90, "Europe/Amsterdam"),
    "amsterdam": (4.90, "Europe/Amsterdam"),
    "belgium": (4.35, "Europe/Brussels"),
    "switzerland": (7.45, "Europe/Zurich"),
    "austria": (16.37, "Europe/Vienna"),
    "sweden": (18.07, "Europe/Stockholm"),
    "norway": (10.75, "Europe/Oslo"),
    "denmark": (12.57, "Europe/Copenhagen"),
    "finland": (24.94, "Europe/Helsinki"),
    "poland": (21.01, "Europe/Warsaw"),
    "czech republic": (14.44, "Europe/Prague"),
    "czechia": (14.44, "Europe/Prague"),
    "hungary": (19.04, "Europe/Budapest"),
    "romania": (26.10, "Europe/Bucharest"),
    "bulgaria": (23.32, "Europe/Sofia"),
    "greece": (23.73, "Europe/Athens"),
    "ukraine": (30.52, "Europe/Kyiv"),
    "russia": (37.62, "Europe/Moscow"),
    "moscow": (37.62, "Europe/Moscow"),
    "saint petersburg": (30.34, "Europe/Moscow"),
    "serbia": (20.45, "Europe/Belgrade"),
    "croatia": (15.98, "Europe/Zagreb"),
    "bosnia and herzegovina": (18.41, "Europe/Sarajevo"),
    "albania": (19.82, "Europe/Tirane"),
    "azerbaijan": (49.87, "Asia/Baku"),
    "baku": (49.87, "Asia/Baku"),
    "cyprus": (33.38, "Asia/Nicosia"),
    # Americas (non-US)
    "canada": (-79.38, "America/Toronto"),
    "toronto": (-79.38, "America/Toronto"),
    "ontario": (-79.38, "America/Toronto"),
    "vancouver": (-123.12, "America/Vancouver"),
    "british columbia": (-123.12, "America/Vancouver"),
    "montreal": (-73.57, "America/Toronto"),
    "quebec": (-71.21, "America/Toronto"),
    "alberta": (-114.07, "America/Edmonton"),
    "mexico": (-99.13, "America/Mexico_City"),
    "mexico city": (-99.13, "America/Mexico_City"),
    "brazil": (-46.63, "America/Sao_Paulo"),
    "sao paulo": (-46.63, "America/Sao_Paulo"),
    "rio de janeiro": (-43.17, "America/Sao_Paulo"),
    "argentina": (-58.38, "America/Argentina/Buenos_Aires"),
    "buenos aires": (-58.38, "America/Argentina/Buenos_Aires"),
    "colombia": (-74.07, "America/Bogota"),
    "chile": (-70.67, "America/Santiago"),
    "peru": (-77.04, "America/Lima"),
    "venezuela": (-66.90, "America/Caracas"),
    "puerto rico": (-66.11, "America/Puerto_Rico"),
    "cuba": (-82.37, "America/Havana"),
    "jamaica": (-76.79, "America/Jamaica"),
    "dominican republic": (-69.93, "America/Santo_Domingo"),
    # Asia, Middle East, Africa, Oceania
    "india": (77.21, "Asia/Kolkata"),
    "kolkata": (88.36, "Asia/Kolkata"),
    "mumbai": (72.88, "Asia/Kolkata"),
    "delhi": (77.21, "Asia/Kolkata"),
    "new delhi": (77.21, "Asia/Kolkata"),
    "bengaluru": (77.59, "Asia/Kolkata"),
    "bangalore": (77.59, "Asia/Kolkata"),
    "chennai": (80.27, "Asia/Kolkata"),
    "hyderabad": (78.49, "Asia/Kolkata"),
    "pakistan": (73.05, "Asia/Karachi"),
    "karachi": (67.01, "Asia/Karachi"),
    "lahore": (74.35, "Asia/Karachi"),
    "bangladesh": (90.41, "Asia/Dhaka"),
    "iran": (51.39, "Asia/Tehran"),
    "tehran": (51.39, "Asia/Tehran"),
    "iraq": (44.37, "Asia/Baghdad"),
    "israel": (34.78, "Asia/Jerusalem"),
    "lebanon": (35.50, "Asia/Beirut"),
    "jordan": (35.93, "Asia/Amman"),
    "saudi arabia": (46.68, "Asia/Riyadh"),
    "united arab emirates": (55.27, "Asia/Dubai"),
    "dubai": (55.27, "Asia/Dubai"),
    "egypt": (31.24, "Africa/Cairo"),
    "cairo": (31.24, "Africa/Cairo"),
    "morocco": (-7.59, "Africa/Casablanca"),
    "tunisia": (10.18, "Africa/Tunis"),
    "algeria": (3.06, "Africa/Algiers"),
    "nigeria": (3.38, "Africa/Lagos"),
    "south africa": (28.05, "Africa/Johannesburg"),
    "kenya": (36.82, "Africa/Nairobi"),
    "ghana": (-0.19, "Africa/Accra"),
    "china": (116.41, "Asia/Shanghai"),
    "beijing": (116.41, "Asia/Shanghai"),
    "shanghai": (121.47, "Asia/Shanghai"),
    "hong kong": (114.17, "Asia/Hong_Kong"),
    "taiwan": (121.57, "Asia/Taipei"),
    "japan": (139.69, "Asia/Tokyo"),
    "tokyo": (139.69, "Asia/Tokyo"),
    "osaka": (135.50, "Asia/Tokyo"),
    "south korea": (126.98, "Asia/Seoul"),
    "seoul": (126.98, "Asia/Seoul"),
    "philippines": (120.98, "Asia/Manila"),
    "manila": (120.98, "Asia/Manila"),
    "indonesia": (106.85, "Asia/Jakarta"),
    "jakarta": (106.85, "Asia/Jakarta"),
    "malaysia": (101.69, "Asia/Kuala_Lumpur"),
    "singapore": (103.82, "Asia/Singapore"),
    "thailand": (100.50, "Asia/Bangkok"),
    "vietnam": (105.85, "Asia/Ho_Chi_Minh"),
    "kazakhstan": (76.89, "Asia/Almaty"),
    "uzbekistan": (69.24, "Asia/Tashkent"),
    "australia": (151.21, "Australia/Sydney"),
    "sydney": (151.21, "Australia/Sydney"),
    "melbourne": (144.96, "Australia/Melbourne"),
    "brisbane": (153.03, "Australia/Brisbane"),
    "perth": (115.86, "Australia/Perth"),
    "new zealand": (174.76, "Pacific/Auckland"),
        "auckland": (174.76, "Pacific/Auckland"),
    # US 2-letter state codes + DC (for "City, ST" and standalone "ST")
    "al": (-86.80, "America/Chicago"),
    "ak": (-149.90, "America/Anchorage"),
    "az": (-112.07, "America/Phoenix"),
    "ar": (-92.29, "America/Chicago"),
    "ca": (-119.42, "America/Los_Angeles"),
    "co": (-104.99, "America/Denver"),
    "ct": (-72.69, "America/New_York"),
    "de": (-75.53, "America/New_York"),
    "dc": (-77.04, "America/New_York"),
    "fl": (-81.52, "America/New_York"),
    "ga": (-84.39, "America/New_York"),
    "hi": (-157.86, "Pacific/Honolulu"),
    "id": (-116.21, "America/Boise"),
    "il": (-87.63, "America/Chicago"),
    "in": (-86.16, "America/Indiana/Indianapolis"),
    "ia": (-93.62, "America/Chicago"),
    "ks": (-95.68, "America/Chicago"),
    "ky": (-85.76, "America/New_York"),
    "la": (-90.07, "America/Chicago"),
    "me": (-70.26, "America/New_York"),
    "md": (-76.61, "America/New_York"),
    "ma": (-71.06, "America/New_York"),
    "mi": (-83.05, "America/Detroit"),
    "mn": (-93.27, "America/Chicago"),
    "ms": (-90.18, "America/Chicago"),
    "mo": (-90.20, "America/Chicago"),
    "mt": (-112.03, "America/Denver"),
    "ne": (-95.93, "America/Chicago"),
    "nv": (-115.14, "America/Los_Angeles"),
    "nh": (-71.54, "America/New_York"),
    "nj": (-74.41, "America/New_York"),
    "nm": (-106.65, "America/Denver"),
    "ny": (-74.01, "America/New_York"),
    "nc": (-78.64, "America/New_York"),
    "nd": (-100.78, "America/Chicago"),
    "oh": (-82.99, "America/New_York"),
    "ok": (-97.52, "America/Chicago"),
    "or": (-122.68, "America/Los_Angeles"),
    "pa": (-75.17, "America/New_York"),
    "ri": (-71.41, "America/New_York"),
    "sc": (-81.03, "America/New_York"),
    "sd": (-96.73, "America/Chicago"),
    "tn": (-86.78, "America/Chicago"),
    "tx": (-97.74, "America/Chicago"),
    "ut": (-111.89, "America/Denver"),
    "vt": (-72.58, "America/New_York"),
    "va": (-77.44, "America/New_York"),
    "wa": (-122.33, "America/Los_Angeles"),
    "wv": (-81.63, "America/New_York"),
    "wi": (-87.91, "America/Chicago"),
    "wy": (-104.82, "America/Denver"),
    # Additional countries & territories
    "ecuador": (-78.47, "America/Guayaquil"),
    "slovakia": (17.11, "Europe/Bratislava"),
    "slovenia": (14.51, "Europe/Ljubljana"),
    "kuwait": (47.98, "Asia/Kuwait"),
    "georgia (country)": (44.79, "Asia/Tbilisi"),
    "costa rica": (-84.09, "America/Costa_Rica"),
    "uruguay": (-56.16, "America/Montevideo"),
    "lithuania": (25.28, "Europe/Vilnius"),
    "latvia": (24.11, "Europe/Riga"),
    "estonia": (24.75, "Europe/Tallinn"),
    "panama": (-79.52, "America/Panama"),
    "paraguay": (-57.58, "America/Asuncion"),
    "bolivia": (-68.15, "America/La_Paz"),
    "guatemala": (-90.51, "America/Guatemala"),
    "honduras": (-87.21, "America/Tegucigalpa"),
    "el salvador": (-89.22, "America/El_Salvador"),
    "nicaragua": (-86.25, "America/Managua"),
    "dominican republic": (-69.93, "America/Santo_Domingo"),
    "cuba": (-82.37, "America/Havana"),
    "jamaica": (-76.79, "America/Jamaica"),
    "puerto rico": (-66.11, "America/Puerto_Rico"),
    "trinidad and tobago": (-61.52, "America/Port_of_Spain"),
    "iceland": (-21.94, "Atlantic/Reykjavik"),
    "luxembourg": (6.13, "Europe/Luxembourg"),
    "malta": (14.51, "Europe/Malta"),
    "cyprus": (33.38, "Asia/Nicosia"),
    "bosnia and herzegovina": (18.41, "Europe/Sarajevo"),
    "albania": (19.82, "Europe/Tirane"),
    "north macedonia": (21.43, "Europe/Skopje"),
    "macedonia": (21.43, "Europe/Skopje"),
    "moldova": (28.86, "Europe/Chisinau"),
    "belarus": (27.57, "Europe/Minsk"),
    "armenia": (44.51, "Asia/Yerevan"),
    "azerbaijan": (49.87, "Asia/Baku"),
    "qatar": (51.53, "Asia/Qatar"),
    "bahrain": (50.56, "Asia/Bahrain"),
    "oman": (58.41, "Asia/Muscat"),
    "jordan": (35.93, "Asia/Amman"),
    "lebanon": (35.50, "Asia/Beirut"),
    "syria": (36.29, "Asia/Damascus"),
    "iraq": (44.37, "Asia/Baghdad"),
    "algeria": (3.06, "Africa/Algiers"),
    "tunisia": (10.18, "Africa/Tunis"),
    "ghana": (-0.19, "Africa/Accra"),
    "kenya": (36.82, "Africa/Nairobi"),
    "ethiopia": (38.75, "Africa/Addis_Ababa"),
    "sri lanka": (79.86, "Asia/Colombo"),
    "nepal": (85.32, "Asia/Kathmandu"),
    "hong kong": (114.17, "Asia/Hong_Kong"),
}


def _normalize_place(text: str) -> str:
    cleaned = re.sub(r"\s+", " ", (text or "").strip().lower())
    # Light ASCII folding for common Turkish diacritics
    trans = str.maketrans("çğıöşüâîû", "cgiosuaiu")
    return cleaned.translate(trans)


def load_geocode_table(path: str | Path) -> dict[str, tuple[float, str]]:
    """Load an external offline geocode lookup table (JSON or CSV).

    JSON format: ``{"place": [lon, "IANA/Timezone"], ...}`` or
    ``{"place": {"lon": ..., "tz": ...}}``.
    CSV format: columns ``place_of_birth`` (or ``place``), ``lon``, ``tz`` (or ``timezone``).
    """
    p = Path(path)
    table: dict[str, tuple[float, str]] = {}
    if p.suffix.lower() == ".json":
        raw = json.loads(p.read_text(encoding="utf-8"))
        for k, v in raw.items():
            if isinstance(v, (list, tuple)) and len(v) >= 2:
                table[_normalize_place(k)] = (float(v[0]), str(v[1]))
            elif isinstance(v, dict):
                lon = float(v["lon"])
                tz = str(v.get("tz") or v.get("timezone"))
                table[_normalize_place(k)] = (lon, tz)
    else:
        with open(p, "r", encoding="utf-8", newline="") as f:
            reader = csv.DictReader(f)
            for row in reader:
                place = row.get("place_of_birth") or row.get("place") or ""
                tz = (row.get("tz") or row.get("timezone") or "").strip()
                lon_s = (row.get("lon") or row.get("longitude") or "").strip()
                if place and tz and lon_s:
                    table[_normalize_place(place)] = (float(lon_s), tz)
    return table


def geocode_place(
    place_of_birth: str,
    lookup_table: Mapping[str, tuple[float, str]] | None = None,
) -> tuple[float, str] | None:
    """Resolve ``place_of_birth`` to ``(lon_deg, iana_tz)`` offline, or ``None``.

    Tries the full normalized string first, then comma-separated segments from
    most specific to broadest (e.g. ``Kolkata, India`` -> ``kolkata`` -> ``india``).
    """
    norm = _normalize_place(place_of_birth)
    if not norm:
        return None

    tables = [lookup_table, OFFLINE_PLACE_LOOKUP] if lookup_table is not None else [OFFLINE_PLACE_LOOKUP]
    parts = [p.strip() for p in norm.split(",") if p.strip()]
    candidates = [norm]
    if len(parts) > 1:
        candidates.extend(parts)

    for tbl in tables:
        for cand in candidates:
            hit = tbl.get(cand)
            if hit is not None:
                return float(hit[0]), str(hit[1])
    return None


def _parse_dob(dob: str | datetime.date) -> datetime.date:
    if isinstance(dob, datetime.datetime):
        return dob.date()
    if isinstance(dob, datetime.date):
        return dob
    return datetime.date.fromisoformat(str(dob).strip()[:10])


def _hours_of(dt: datetime.datetime) -> float:
    return dt.hour + dt.minute / 60.0 + dt.second / 3600.0 + dt.microsecond / 3.6e9


def _fmt_utc_iso(dt: datetime.datetime) -> str:
    if dt.microsecond:
        return dt.strftime("%Y-%m-%dT%H:%M:%S.%fZ")
    return dt.strftime("%Y-%m-%dT%H:%M:%SZ")


def resolve_birth_time(
    dob: str | datetime.date,
    lon_deg: float | None = None,
    tz_name: str | None = None,
    *,
    birth_time_mode: str = "civil_0900",
    civil_hour: float = DEFAULT_BIRTH_HOUR_CIVIL,
    guaranteed_lst_window: tuple[float, float] = DEFAULT_GUARANTEED_LST_WINDOW,
    _tz_cache: dict[str, ZoneInfo | None] | None = None,
) -> dict[str, Any]:
    """Resolve a birth date + optional birthplace ``(lon_deg, tz_name)`` to UT & LST.

    Modes:
      - ``"civil_0900"`` (default, Arash 2026-12-29 17:30 rule):
        09:00 local civil time in ``tz_name`` converted via historical UTC offset
        to UT and Local Solar Time (``UT + lon_deg / 15 h``). If LST falls
        outside ``guaranteed_lst_window`` (default ``[6.0, 18.0]``), clamp LST
        to the nearest guaranteed endpoint and shift UT by the same delta.
        If ``lon_deg`` or ``tz_name`` is missing/invalid, fall back to 09:00 LST
        at longitude 0 (09:00 UTC).
      - ``"noon_lon0"`` / ``"solar_noon"``:
        Local solar noon (12:00 LST) at ``lon_deg`` (or 0.0 if None). Matches
        the base-model noon audit.
    """
    d = _parse_dob(dob)
    midnight_dob = datetime.datetime(d.year, d.month, d.day, 0, 0, 0)
    lst_min, lst_max = float(guaranteed_lst_window[0]), float(guaranteed_lst_window[1])

    if birth_time_mode in ("noon_lon0", "solar_noon"):
        lon = 0.0 if (birth_time_mode == "noon_lon0" or lon_deg is None) else float(lon_deg)
        dt_lst_naive = midnight_dob + datetime.timedelta(hours=12.0)
        dt_utc_naive = dt_lst_naive - datetime.timedelta(hours=lon / 15.0)
        jd_utc = (dt_utc_naive.date().toordinal() + 1721425.0) + (_hours_of(dt_utc_naive) - 12.0) / 24.0
        jd_local = jd_utc + lon / 360.0
        return {
            "dob": d.isoformat(),
            "lon": lon,
            "tz_name": tz_name or "",
            "jd_utc": jd_utc,
            "jd_local": jd_local,
            "utc_iso": _fmt_utc_iso(dt_utc_naive),
            "lst_hours": 12.0,
            "birth_time_status": "solar_noon",
        }

    if birth_time_mode != "civil_0900":
        raise ValueError(f"Unknown birth_time_mode={birth_time_mode!r}")

    zi: ZoneInfo | None = None
    if tz_name and lon_deg is not None and math.isfinite(lon_deg) and -180.0 <= lon_deg <= 180.0:
        if _tz_cache is not None and tz_name in _tz_cache:
            zi = _tz_cache[tz_name]
        else:
            try:
                zi = ZoneInfo(tz_name)
            except (ZoneInfoNotFoundError, ValueError, KeyError):
                zi = None
            if _tz_cache is not None:
                _tz_cache[tz_name] = zi

    if zi is None or lon_deg is None:
        # Un-geocodable fallback: 09:00 LST at longitude 0 (guaranteed inside window)
        lon = 0.0
        lst_h = min(max(float(civil_hour), lst_min), lst_max)
        dt_utc_naive = midnight_dob + datetime.timedelta(hours=lst_h)
        jd_utc = (dt_utc_naive.date().toordinal() + 1721425.0) + (_hours_of(dt_utc_naive) - 12.0) / 24.0
        jd_local = jd_utc
        return {
            "dob": d.isoformat(),
            "lon": lon,
            "tz_name": "",
            "jd_utc": jd_utc,
            "jd_local": jd_local,
            "utc_iso": _fmt_utc_iso(dt_utc_naive),
            "lst_hours": lst_h,
            "birth_time_status": "fallback_lon0",
        }

    lon = float(lon_deg)
    hour_int = int(civil_hour)
    min_int = int(round((civil_hour - hour_int) * 60.0))
    dt_civil = datetime.datetime(d.year, d.month, d.day, hour_int, min_int, 0, tzinfo=zi)
    dt_utc_naive = dt_civil.astimezone(datetime.timezone.utc).replace(tzinfo=None)
    utc_off = dt_civil.utcoffset()
    utc_off_h = (utc_off.total_seconds() / 3600.0) if utc_off is not None else 0.0
    # Wrap (lon/15 - utc_offset) mod 24 into [-12, +12) so IDL zones (e.g. UTC+14) stay on solar day (CP-0 parity)
    solar_shift_h = ((lon / 15.0 - utc_off_h) + 12.0) % 24.0 - 12.0
    lst_hours_rel = float(civil_hour) + solar_shift_h
    dt_lst_naive = midnight_dob + datetime.timedelta(hours=lst_hours_rel)
    if lst_min <= lst_hours_rel <= lst_max:
        status = "civil_0900"
        lst_final = lst_hours_rel
    else:
        status = "clamped"
        lst_final = min(max(lst_hours_rel, lst_min), lst_max)
        delta_h = lst_final - lst_hours_rel
        dt_lst_naive = dt_lst_naive + datetime.timedelta(hours=delta_h)
        dt_utc_naive = dt_utc_naive + datetime.timedelta(hours=delta_h)

    jd_utc = (dt_utc_naive.date().toordinal() + 1721425.0) + (_hours_of(dt_utc_naive) - 12.0) / 24.0
    jd_local = (dt_lst_naive.date().toordinal() + 1721425.0) + (_hours_of(dt_lst_naive) - 12.0) / 24.0
    return {
        "dob": d.isoformat(),
        "lon": lon,
        "tz_name": tz_name or "",
        "jd_utc": jd_utc,
        "jd_local": jd_local,
        "utc_iso": _fmt_utc_iso(dt_utc_naive),
        "lst_hours": round(lst_final, 6),
        "birth_time_status": status,
    }


# ------------------------------------------------------------------------------
# 3. TARGET & LABEL EVALUATION (VECTORISED + CP-6 COMPATIBLE)
# ------------------------------------------------------------------------------
def _evaluate_jds(
    jd_utc: np.ndarray,
    jd_local: np.ndarray,
    params: Mapping[str, Any] | None = None,
    model: Any = None,
) -> tuple[np.ndarray, np.ndarray, np.ndarray, np.ndarray]:
    """Vectorised Chrono Phasor evaluation returning ``(z_tot, labels, z_num, z_astro)``.

    Delegates directly to ``model.evaluate_ephemeris_and_phasors`` (or
    ``model.evaluate_with_params`` when CP-6 provides it) so that base-model
    and CP-6 variable-peak updates are automatically inherited.
    """
    # Support CP-0 CandidateParams or dict with astro_mode="aligned_chaldean"
    try:
        from alignment.astro_term import CandidateParams, evaluate_candidate  # type: ignore[import-not-found]
    except ImportError:
        _cp_root = str(Path(__file__).resolve().parent.parent)
        if _cp_root not in sys.path:
            sys.path.insert(0, _cp_root)
        try:
            from alignment.astro_term import CandidateParams, evaluate_candidate  # type: ignore[import-not-found]
        except ImportError:
            CandidateParams = None  # type: ignore[assignment]
            evaluate_candidate = None  # type: ignore[assignment]

    if CandidateParams is not None and isinstance(params, CandidateParams):
        jd_utc_arr = np.atleast_1d(np.asarray(jd_utc, dtype=np.float64))
        jd_local_arr = np.atleast_1d(np.asarray(jd_local, dtype=np.float64))
        res = evaluate_candidate(jd_utc_arr, jd_local_arr, params)
        return (
            np.asarray(res["z_tot"], dtype=np.complex128),
            np.asarray(res["classes"], dtype=np.int64),
            np.asarray(res["z_num"], dtype=np.complex128),
            np.asarray(res["z_astro"], dtype=np.complex128),
        )

    m = load_base_model() if model is None else model
    p = dict(params or {})
    if CandidateParams is not None and p.get("astro_mode") == "aligned_chaldean":
        cand_fields = {k: v for k, v in p.items() if k in CandidateParams.__dataclass_fields__}
        cand = CandidateParams(**cand_fields)
        jd_utc_arr = np.atleast_1d(np.asarray(jd_utc, dtype=np.float64))
        jd_local_arr = np.atleast_1d(np.asarray(jd_local, dtype=np.float64))
        res = evaluate_candidate(jd_utc_arr, jd_local_arr, cand)
        return (
            np.asarray(res["z_tot"], dtype=np.complex128),
            np.asarray(res["classes"], dtype=np.int64),
            np.asarray(res["z_num"], dtype=np.complex128),
            np.asarray(res["z_astro"], dtype=np.complex128),
        )

    # If CP-6 exposes a parameterised evaluator, delegate to it directly.
    if hasattr(m, "evaluate_with_params"):
        res = m.evaluate_with_params(jd_utc, jd_local, p)
        z_tot = np.asarray(res["z_tot"], dtype=np.complex128)
        labels = np.asarray(res["labels"], dtype=np.int64)
        z_num = np.asarray(res.get("z_num", z_tot), dtype=np.complex128)
        z_astro = np.asarray(res.get("z_astro", np.zeros_like(z_tot)), dtype=np.complex128)
        return z_tot, labels, z_num, z_astro

    jd_utc_arr = np.atleast_1d(np.asarray(jd_utc, dtype=np.float64))
    jd_local_arr = np.atleast_1d(np.asarray(jd_local, dtype=np.float64))

    # Evaluate using the real ephemeris from chrono_phasor_ennead.py
    ts_utc = jd_utc_arr - m.JD_J2000
    ts_num = jd_local_arr - m.JD_J2000
    _, _, md_phys, base_weights, astro_vecs, num_vecs = m.evaluate_ephemeris_and_phasors(
        ts_utc, jd_epoch=m.JD_J2000, ts_numerology=ts_num
    )

    a_astro = float(p.get("A_astro", m.A_ASTRO))
    gamma = float(p.get("gamma", m.GAMMA))
    body_scales = p.get("body_scales") or {}

    if a_astro != m.A_ASTRO or gamma != m.GAMMA or body_scales:
        sigma_0 = sum(
            ((m.MASS_KG[b] / (m.MEAN_DIST_AU[b] * m.AU_M)) / m.PHI_SUN_0) ** gamma
            for b in m.BODY_ORDER
        )
        astro_vecs = astro_vecs.copy()
        astro_amp_bound = 0.0
        for idx, b in enumerate(m.BODY_ORDER):
            scale = float(body_scales.get(b, 1.0))
            new_w = scale * (a_astro / sigma_0) * ((md_phys[b] / m.PHI_SUN_0) ** gamma)
            # Scale existing phasor vectors so direction conventions (base or CP-6) are preserved
            ratio = np.divide(new_w, base_weights[b], out=np.zeros_like(new_w), where=base_weights[b] != 0)
            astro_vecs[idx] = astro_vecs[idx] * ratio
            astro_amp_bound += abs(scale) * (a_astro / sigma_0) * (
                ((m.MASS_KG[b] / (m.MIN_DIST_AU[b] * m.AU_M)) / m.PHI_SUN_0) ** gamma
            )
        r_out = 1.0 + astro_amp_bound
    else:
        r_out = m.R_OUT

    if "r6_thresh" in p and p["r6_thresh"] is not None:
        r6_thresh = float(p["r6_thresh"])
    else:
        r6_ratio = float(p.get("r6_ratio", 1.0 / 3.0))
        r6_thresh = r_out * r6_ratio

    z_num = np.sum(num_vecs, axis=0)
    z_astro = np.sum(astro_vecs, axis=0)
    z_tot = z_num + z_astro

    r_all = np.abs(z_tot)
    sec_idx = np.round(np.angle(z_tot) / (np.pi / 4.0)).astype(int)
    outer_c = np.array([m.SECTOR_TO_P[int(s)] for s in sec_idx], dtype=np.int64)
    labels = np.where(r_all <= r6_thresh, 6, outer_c).astype(np.int64)
    return z_tot, labels, z_num, z_astro


def evaluate_person(
    dob: str | datetime.date,
    lon: float | None = 0.0,
    params: Mapping[str, Any] | None = None,
    *,
    tz_name: str | None = None,
    birth_time_mode: str = "civil_0900",
    model: Any = None,
) -> dict[str, Any]:
    """Evaluate a single person's continuous 2D target ``(target_x, target_y)`` and class ``1..9``."""
    p = params if isinstance(params, Mapping) else {}
    window = tuple(p.get("guaranteed_lst_window", DEFAULT_GUARANTEED_LST_WINDOW))
    bt = resolve_birth_time(
        dob,
        lon_deg=lon,
        tz_name=tz_name,
        birth_time_mode=birth_time_mode,
        guaranteed_lst_window=window,
    )
    z_tot, labels, z_num, z_astro = _evaluate_jds(
        np.array([bt["jd_utc"]]), np.array([bt["jd_local"]]), params=params, model=model
    )
    d = _parse_dob(dob)
    dr = ((d.day - 1) % 9) + 1
    z0 = complex(z_tot[0])
    return {
        **bt,
        "digit_root": dr,
        "target_x": float(z0.real),
        "target_y": float(z0.imag),
        "z_num": complex(z_num[0]),
        "z_astro": complex(z_astro[0]),
        "z_tot": z0,
        "label": int(labels[0]),
    }


def label_person(
    dob: str | datetime.date,
    lon: float | None = 0.0,
    params: Mapping[str, Any] | None = None,
    *,
    tz_name: str | None = None,
    birth_time_mode: str = "civil_0900",
    model: Any = None,
) -> int:
    """Return the personality class ``1..9`` for one person."""
    return int(
        evaluate_person(
            dob,
            lon=lon,
            params=params,
            tz_name=tz_name,
            birth_time_mode=birth_time_mode,
            model=model,
        )["label"]
    )


def _iter_people_rows(df: Any) -> list[Mapping[str, Any]]:
    """Accept either a pandas DataFrame or a sequence of row dicts."""
    if hasattr(df, "to_dict") and callable(df.to_dict):
        return df.to_dict(orient="records")
    return list(df)


def evaluate_people(
    df: Any,
    params: Mapping[str, Any] | None = None,
    *,
    birth_time_mode: str = "civil_0900",
    geocode_table: Mapping[str, tuple[float, str]] | None = None,
    model: Any = None,
) -> dict[str, Any]:
    """Vectorised evaluation of continuous 2D targets and classes for a table of persons.

    Accepts a pandas DataFrame or list of dicts with ``dob`` and optional
    ``lon``, ``tz_name``, and/or ``place_of_birth``.
    """
    rows = _iter_people_rows(df)
    n = len(rows)
    if n == 0:
        return {
            "target_x": np.empty(0, dtype=np.float64),
            "target_y": np.empty(0, dtype=np.float64),
            "labels": np.empty(0, dtype=np.int64),
            "digit_roots": np.empty(0, dtype=np.int64),
            "lons": np.empty(0, dtype=np.float64),
            "tz_names": [],
            "utc_isos": [],
            "lst_hours": np.empty(0, dtype=np.float64),
            "birth_time_statuses": [],
            "geocode_hits": 0,
        }

    p = params if isinstance(params, Mapping) else {}
    window = tuple(p.get("guaranteed_lst_window", DEFAULT_GUARANTEED_LST_WINDOW))
    tz_cache: dict[str, ZoneInfo | None] = {}

    jd_utc = np.empty(n, dtype=np.float64)
    jd_local = np.empty(n, dtype=np.float64)
    lons = np.empty(n, dtype=np.float64)
    lst_hours = np.empty(n, dtype=np.float64)
    digit_roots = np.empty(n, dtype=np.int64)
    tz_names: list[str] = []
    utc_isos: list[str] = []
    statuses: list[str] = []
    geocode_hits = 0

    for i, row in enumerate(rows):
        dob_val = row["dob"]
        d = _parse_dob(dob_val)
        digit_roots[i] = ((d.day - 1) % 9) + 1

        lon_val = row.get("lon")
        tz_val = row.get("tz_name") or row.get("tz") or None
        if lon_val is not None and isinstance(lon_val, float) and math.isnan(lon_val):
            lon_val = None
        if lon_val == "":
            lon_val = None

        if (lon_val is None or tz_val is None) and row.get("place_of_birth"):
            geo = geocode_place(str(row["place_of_birth"]), lookup_table=geocode_table)
            if geo is not None:
                geocode_hits += 1
                if lon_val is None:
                    lon_val = geo[0]
                if not tz_val:
                    tz_val = geo[1]
        elif lon_val is not None and tz_val:
            geocode_hits += 1

        bt = resolve_birth_time(
            d,
            lon_deg=float(lon_val) if lon_val is not None else None,
            tz_name=str(tz_val) if tz_val else None,
            birth_time_mode=birth_time_mode,
            guaranteed_lst_window=window,
            _tz_cache=tz_cache,
        )
        jd_utc[i] = bt["jd_utc"]
        jd_local[i] = bt["jd_local"]
        lons[i] = bt["lon"]
        lst_hours[i] = bt["lst_hours"]
        tz_names.append(bt["tz_name"])
        utc_isos.append(bt["utc_iso"])
        statuses.append(bt["birth_time_status"])

    z_tot, labels, _, _ = _evaluate_jds(jd_utc, jd_local, params=params, model=model)
    return {
        "target_x": z_tot.real.astype(np.float64),
        "target_y": z_tot.imag.astype(np.float64),
        "labels": labels,
        "digit_roots": digit_roots,
        "lons": lons,
        "tz_names": tz_names,
        "utc_isos": utc_isos,
        "lst_hours": lst_hours,
        "birth_time_statuses": statuses,
        "geocode_hits": geocode_hits,
    }


def label_people(
    df: Any,
    params: Mapping[str, Any] | None = None,
    *,
    birth_time_mode: str = "civil_0900",
    geocode_table: Mapping[str, tuple[float, str]] | None = None,
    model: Any = None,
) -> np.ndarray:
    """Vectorised class labels ``1..9`` for a DataFrame or sequence of person dicts."""
    return evaluate_people(
        df,
        params=params,
        birth_time_mode=birth_time_mode,
        geocode_table=geocode_table,
        model=model,
    )["labels"]


# ------------------------------------------------------------------------------
# 4. PERCEPTUAL HASH (64-BIT DCT pHASH) & EXACT MULTI-INDEX DEDUPLICATION
# ------------------------------------------------------------------------------
def compute_phash(image_path: str | Path) -> str:
    """Compute a 64-bit DCT perceptual hash as a 16-character lowercase hex string."""
    with Image.open(image_path) as img:
        gray = img.convert("L").resize((_DCT_N, _DCT_N), Image.Resampling.LANCZOS)
        pixels = np.asarray(gray, dtype=np.float64)
    dct = _DCT_MAT @ pixels @ _DCT_MAT.T
    low = dct[:8, :8].flatten()
    median = float(np.median(low[1:]))  # exclude DC term (0, 0)
    bits = low > median
    val = 0
    for bit in bits:
        val = (val << 1) | int(bool(bit))
    return f"{val:016x}"


def hamming_distance(h1: str | int, h2: str | int) -> int:
    """Exact Hamming distance between two 64-bit perceptual hashes."""
    v1 = int(h1, 16) if isinstance(h1, str) else int(h1)
    v2 = int(h2, 16) if isinstance(h2, str) else int(h2)
    return (v1 ^ v2).bit_count()


def _find_near_duplicate_hash_pairs(unique_hashes: list[int], threshold: int) -> list[tuple[int, int]]:
    """Find all index pairs ``(i, j)`` with ``hamming(h[i], h[j]) <= threshold``.

    Uses exact pigeonhole Multi-Index Hashing (MIH) when ``threshold <= 15`` so
    that 100k+ images run in near-linear time with zero false negatives.
    """
    n = len(unique_hashes)
    if n < 2 or threshold < 0:
        return []
    if threshold == 0:
        return []  # caller already deduplicated unique_hashes

    if n <= 256 or threshold >= 16:
        pairs: list[tuple[int, int]] = []
        for i in range(n):
            hi = unique_hashes[i]
            for j in range(i + 1, n):
                if (hi ^ unique_hashes[j]).bit_count() <= threshold:
                    pairs.append((i, j))
        return pairs

    n_bands = threshold + 1
    base_bits = 64 // n_bands
    extra = 64 % n_bands
    band_specs: list[tuple[int, int]] = []
    shift = 0
    for b in range(n_bands):
        width = base_bits + (1 if b < extra else 0)
        mask = (1 << width) - 1
        band_specs.append((shift, mask))
        shift += width

    buckets: list[dict[int, list[int]]] = [{} for _ in range(n_bands)]
    for idx, h in enumerate(unique_hashes):
        for b, (sh, mask) in enumerate(band_specs):
            key = (h >> sh) & mask
            buckets[b].setdefault(key, []).append(idx)

    found: set[tuple[int, int]] = set()
    for b_dict in buckets:
        for group in b_dict.values():
            m = len(group)
            if m < 2:
                continue
            for a_i in range(m):
                i = group[a_i]
                hi = unique_hashes[i]
                for b_i in range(a_i + 1, m):
                    j = group[b_i]
                    if (hi ^ unique_hashes[j]).bit_count() <= threshold:
                        found.add((i, j) if i < j else (j, i))
    return sorted(found)


class _UnionFind:
    def __init__(self, items: Sequence[str]):
        self.parent = {x: x for x in items}

    def find(self, x: str) -> str:
        root = x
        while self.parent[root] != root:
            root = self.parent[root]
        while self.parent[x] != root:
            nxt = self.parent[x]
            self.parent[x] = root
            x = nxt
        return root

    def union(self, a: str, b: str) -> None:
        ra, rb = self.find(a), self.find(b)
        if ra != rb:
            if ra < rb:
                self.parent[rb] = ra
            else:
                self.parent[ra] = rb


def dedupe_images(
    image_records: list[dict[str, Any]],
    *,
    threshold: int = DEFAULT_PHASH_THRESHOLD,
    cross_person_policy: str = "group_to_train",
) -> dict[str, Any]:
    """Deduplicate exact & near-duplicate images within and across persons.

    Parameters
    ----------
    image_records:
        List of dicts containing at least ``person_id``, ``rel_path``, ``phash``.
    threshold:
        Maximum 64-bit Hamming distance considered a duplicate (0 = exact only).
    cross_person_policy:
        - ``"group_to_train"`` (default): persons sharing a near-duplicate image
          are linked via Union-Find and returned in ``locked_train_ids`` so they
          always stay together in the train split (zero leakage, zero data loss).
        - ``"drop_duplicate"``: drop the near-duplicate image from the later
          person so no near-duplicate image exists in more than one person.
    """
    if cross_person_policy not in ("group_to_train", "drop_duplicate"):
        raise ValueError(f"Unknown cross_person_policy={cross_person_policy!r}")

    # Step 1: within-person dedupe (preserving input order)
    kept_within: list[dict[str, Any]] = []
    by_person_hashes: dict[str, list[int]] = {}
    removed_within = 0
    for rec in image_records:
        pid = rec["person_id"]
        h_int = int(rec["phash"], 16)
        existing = by_person_hashes.setdefault(pid, [])
        if any((h_int ^ eh).bit_count() <= threshold for eh in existing):
            removed_within += 1
            continue
        existing.append(h_int)
        kept_within.append(rec)

    # Step 2: find all cross-person near-duplicate pairs using exact MIH
    hash_to_indices: dict[int, list[int]] = {}
    for idx, rec in enumerate(kept_within):
        hash_to_indices.setdefault(int(rec["phash"], 16), []).append(idx)

    unique_hashes = list(hash_to_indices.keys())
    near_pairs = _find_near_duplicate_hash_pairs(unique_hashes, threshold)

    person_ids = sorted({rec["person_id"] for rec in kept_within})
    uf = _UnionFind(person_ids)
    cross_pairs: list[tuple[int, int]] = []

    # Exact hash collisions across persons
    for h_val, idxs in hash_to_indices.items():
        if len(idxs) > 1:
            for a in range(len(idxs)):
                for b in range(a + 1, len(idxs)):
                    i, j = idxs[a], idxs[b]
                    if kept_within[i]["person_id"] != kept_within[j]["person_id"]:
                        cross_pairs.append((i, j))

    # Near-duplicate hash pairs across persons
    for u_i, u_j in near_pairs:
        idxs_i = hash_to_indices[unique_hashes[u_i]]
        idxs_j = hash_to_indices[unique_hashes[u_j]]
        for i in idxs_i:
            for j in idxs_j:
                if kept_within[i]["person_id"] != kept_within[j]["person_id"]:
                    cross_pairs.append((min(i, j), max(i, j)))

    cross_dropped = 0
    if cross_person_policy == "drop_duplicate":
        drop_indices: set[int] = set()
        for i, j in sorted(set(cross_pairs)):
            if i not in drop_indices and j not in drop_indices:
                drop_indices.add(j)
        kept_final = [rec for idx, rec in enumerate(kept_within) if idx not in drop_indices]
        cross_dropped = len(drop_indices)
        locked_train_ids: set[str] = set()
        multi_groups: list[list[str]] = []
    else:
        for i, j in cross_pairs:
            uf.union(kept_within[i]["person_id"], kept_within[j]["person_id"])
        comps: dict[str, list[str]] = {}
        for pid in person_ids:
            comps.setdefault(uf.find(pid), []).append(pid)
        multi_groups = [sorted(g) for g in comps.values() if len(g) > 1]
        locked_train_ids = {pid for g in multi_groups for pid in g}
        kept_final = kept_within

    return {
        "images": kept_final,
        "removed_within_person": removed_within,
        "cross_person_dropped": cross_dropped,
        "cross_person_groups": multi_groups,
        "locked_train_ids": locked_train_ids,
    }


# ------------------------------------------------------------------------------
# 5. OPTIONAL FACE DETECTION / CROP WITH CLEAN FALLBACK
# ------------------------------------------------------------------------------
def detect_face(
    image_path: str | Path,
    *,
    backend: str = "none",
    crop_out_path: str | Path | None = None,
    detector_fn: Callable[[Image.Image], tuple[int, int, int, int] | None] | None = None,
    _cached_app: dict[str, Any] | None = None,
) -> dict[str, Any]:
    """Optional face detection/crop with clean fallback to the full image.

    Supported ``backend`` values:
      - ``"none"``: skip detection, keep full image (``face_found=False``).
      - ``"auto"`` / ``"insightface"``: try ``insightface.app.FaceAnalysis`` if
        installed; cleanly fall back to full image when unavailable or no face.
      - ``"custom"``: call ``detector_fn(pil_image) -> (x1, y1, x2, y2) | None``.
    """
    bbox: tuple[int, int, int, int] | None = None
    used_backend = "none"

    if detector_fn is not None:
        used_backend = "custom"
        with Image.open(image_path) as img:
            rgb = img.convert("RGB")
            bbox = detector_fn(rgb)
            if bbox is not None and crop_out_path is not None:
                _save_crop(rgb, bbox, crop_out_path)
    elif backend in ("auto", "insightface"):
        app = None
        if _cached_app is not None and "insightface" in _cached_app:
            app = _cached_app["insightface"]
        else:
            try:
                from insightface.app import FaceAnalysis  # type: ignore

                app = FaceAnalysis(providers=["CPUExecutionProvider"])
                app.prepare(ctx_id=-1, det_size=(320, 320))
            except Exception:
                app = None
            if _cached_app is not None:
                _cached_app["insightface"] = app

        if app is not None:
            used_backend = "insightface"
            with Image.open(image_path) as img:
                rgb = img.convert("RGB")
                arr_bgr = np.asarray(rgb)[:, :, ::-1]
                faces = app.get(arr_bgr)
                if faces:
                    best = max(faces, key=lambda f: (f.bbox[2] - f.bbox[0]) * (f.bbox[3] - f.bbox[1]))
                    x1, y1, x2, y2 = [int(round(float(v))) for v in best.bbox[:4]]
                    bbox = (x1, y1, x2, y2)
                    if crop_out_path is not None:
                        _save_crop(rgb, bbox, crop_out_path)

    if bbox is None and crop_out_path is not None:
        # Clean fallback: copy full image if crop output was requested
        out = Path(crop_out_path)
        out.parent.mkdir(parents=True, exist_ok=True)
        with Image.open(image_path) as img:
            img.convert("RGB").save(out, format="JPEG", quality=95)

    return {
        "face_found": bbox is not None,
        "bbox": list(bbox) if bbox is not None else None,
        "backend": used_backend,
    }


def _save_crop(rgb: Image.Image, bbox: tuple[int, int, int, int], out_path: str | Path) -> None:
    w, h = rgb.size
    x1 = max(0, min(w - 1, int(bbox[0])))
    y1 = max(0, min(h - 1, int(bbox[1])))
    x2 = max(x1 + 1, min(w, int(bbox[2])))
    y2 = max(y1 + 1, min(h, int(bbox[3])))
    out = Path(out_path)
    out.parent.mkdir(parents=True, exist_ok=True)
    rgb.crop((x1, y1, x2, y2)).save(out, format="JPEG", quality=95)


# ------------------------------------------------------------------------------
# 6. PERSON-GROUPED SPLITTING & UNIFORM RESAMPLING (CP-3 REUSABLE API)
# ------------------------------------------------------------------------------
def resample_uniform(
    pool: Sequence[Any],
    labels: Mapping[Any, int] | Sequence[int] | np.ndarray,
    per_class: int | None,
    seed: int,
) -> list[Any]:
    """Deterministically sample ``per_class`` persons from each of classes ``1..9``.

    Designed for CP-3 (#467) to rebuild uniform val/test evaluation subsets when
    class labels change with candidate Chrono Phasor parameters.

    Parameters
    ----------
    pool:
        Candidate person IDs (must be unique).
    labels:
        Either a dict ``{person_id: class_1_to_9}`` or a sequence aligned with ``pool``.
    per_class:
        Number of persons to draw per class. If ``None``, uses the minimum count
        across all 9 classes in ``pool``.
    seed:
        Deterministic RNG seed.
    """
    pool_list = list(pool)
    if len(pool_list) != len(set(pool_list)):
        raise ValueError("pool must contain unique person IDs")

    if isinstance(labels, Mapping):
        label_map = {pid: int(labels[pid]) for pid in pool_list}
    else:
        lbl_arr = list(labels)
        if len(lbl_arr) != len(pool_list):
            raise ValueError(f"labels length ({len(lbl_arr)}) != pool length ({len(pool_list)})")
        label_map = {pid: int(lbl) for pid, lbl in zip(pool_list, lbl_arr)}

    by_class: dict[int, list[Any]] = {c: [] for c in range(1, 10)}
    for pid in pool_list:
        c = label_map[pid]
        if c not in by_class:
            raise ValueError(f"Invalid class label {c!r} for person {pid!r}; expected 1..9")
        by_class[c].append(pid)

    min_avail = min(len(by_class[c]) for c in range(1, 10))
    target = min_avail if per_class is None else int(per_class)
    if target <= 0:
        raise ValueError(f"per_class must be positive (min available across 9 classes is {min_avail})")
    if target > min_avail:
        counts = {c: len(by_class[c]) for c in range(1, 10)}
        raise ValueError(f"Requested per_class={target} exceeds smallest class count {min_avail}: {counts}")

    rng = np.random.default_rng(int(seed))
    selected: list[Any] = []
    for c in range(1, 10):
        # Sort before shuffling so output depends only on set membership + seed
        candidates = sorted(by_class[c])
        idx = rng.choice(len(candidates), size=target, replace=False)
        selected.extend(candidates[int(i)] for i in sorted(idx))
    return selected


def split_persons(
    person_ids: Sequence[str],
    labels: Mapping[str, int],
    *,
    val_per_class: int | None = None,
    test_per_class: int | None = None,
    val_frac: float = 0.10,
    test_frac: float = 0.10,
    seed: int = 42,
    locked_train_ids: set[str] | None = None,
) -> dict[str, str]:
    """Assign each person to ``train``, ``val``, or ``test`` with uniform val/test.

    Persons in ``locked_train_ids`` (for example cross-person near-duplicate
    groups) are always placed in ``train`` so near-duplicates never cross splits.
    """
    locked = set(locked_train_ids or ())
    eligible = [pid for pid in person_ids if pid not in locked]

    by_class: dict[int, int] = {c: 0 for c in range(1, 10)}
    for pid in eligible:
        by_class[int(labels[pid])] += 1
    min_eligible = min(by_class.values())

    if test_per_class is None:
        test_per_class = max(1, int(math.floor(min_eligible * test_frac)))
    if val_per_class is None:
        val_per_class = max(1, int(math.floor(min_eligible * val_frac)))

    if val_per_class + test_per_class > min_eligible:
        raise ValueError(
            f"val_per_class ({val_per_class}) + test_per_class ({test_per_class}) "
            f"exceeds smallest eligible class count ({min_eligible})"
        )

    # Sample test first, then val from the remaining eligible pool
    test_ids = set(resample_uniform(eligible, labels, test_per_class, seed=seed))
    rem_eligible = [pid for pid in eligible if pid not in test_ids]
    val_ids = set(resample_uniform(rem_eligible, labels, val_per_class, seed=seed + 1))

    splits: dict[str, str] = {}
    for pid in person_ids:
        if pid in test_ids:
            splits[pid] = "test"
        elif pid in val_ids:
            splits[pid] = "val"
        else:
            splits[pid] = "train"
    return splits


# ------------------------------------------------------------------------------
# 7. END-TO-END DATASET PREPARATION PIPELINE
# ------------------------------------------------------------------------------
def manifest_person_key(person_id: str) -> str:
    """Stable anonymised key for the committed split manifest: sha1(person_id)[:16]."""
    return hashlib.sha1(str(person_id).encode("utf-8")).hexdigest()[:16]


def prepare_dataset(
    dataset_root: str | Path,
    out_dir: str | Path,
    *,
    people_csv: str | Path | None = None,
    params: Mapping[str, Any] | None = None,
    birth_time_mode: str = "civil_0900",
    geocode_table_path: str | Path | None = None,
    geocode_table: Mapping[str, tuple[float, str]] | None = None,
    phash_threshold: int = DEFAULT_PHASH_THRESHOLD,
    cross_person_policy: str = "group_to_train",
    face_backend: str = "none",
    crop_dir: str | Path | None = None,
    face_detector_fn: Callable[[Image.Image], tuple[int, int, int, int] | None] | None = None,
    val_per_class: int | None = None,
    test_per_class: int | None = None,
    val_frac: float = 0.10,
    test_frac: float = 0.10,
    seed: int = 42,
    num_workers: int = 1,
) -> dict[str, Any]:
    """Run the full CP-1 data preparation pipeline and write outputs to ``out_dir``.

    Writes:
      - ``persons.csv``
      - ``images.csv``
      - ``split_summary.json``
    """
    root = Path(dataset_root)
    out = Path(out_dir)
    out.mkdir(parents=True, exist_ok=True)

    csv_path = Path(people_csv) if people_csv is not None else root / "people.csv"
    people = load_people_csv(csv_path)

    geo_tbl = dict(geocode_table) if geocode_table is not None else None
    if geocode_table_path is not None:
        loaded = load_geocode_table(geocode_table_path)
        geo_tbl = {**(geo_tbl or {}), **loaded}

    # 1. Evaluate continuous 2D targets + 9-way classes
    ev = evaluate_people(
        people,
        params=params,
        birth_time_mode=birth_time_mode,
        geocode_table=geo_tbl,
    )

    person_by_id: dict[str, dict[str, Any]] = {}
    for i, person in enumerate(people):
        pid = person["person_id"]
        person.update(
            {
                "lon": float(ev["lons"][i]),
                "tz_name": ev["tz_names"][i],
                "utc_iso": ev["utc_isos"][i],
                "lst_hours": float(ev["lst_hours"][i]),
                "birth_time_status": ev["birth_time_statuses"][i],
                "target_x": float(ev["target_x"][i]),
                "target_y": float(ev["target_y"][i]),
                "digit_root": int(ev["digit_roots"][i]),
                "label": int(ev["labels"][i]),
            }
        )
        person_by_id[pid] = person

    # 2. Compute perceptual hashes and optional face detection per image
    raw_images: list[dict[str, Any]] = []
    missing_images = 0
    existing_items: list[tuple[dict[str, Any], str, Path]] = []
    for person in people:
        for rel_path in person["rel_paths"]:
            abs_path = root / rel_path
            if not abs_path.is_file():
                missing_images += 1
                continue
            existing_items.append((person, rel_path, abs_path))

    if num_workers > 1 and len(existing_items) > 100:
        from concurrent.futures import ProcessPoolExecutor

        abs_paths = [item[2] for item in existing_items]
        with ProcessPoolExecutor(max_workers=int(num_workers)) as ex:
            phashes = list(ex.map(compute_phash, abs_paths, chunksize=128))
    else:
        phashes = [compute_phash(item[2]) for item in existing_items]

    face_cache: dict[str, Any] = {}
    for (person, rel_path, abs_path), phash in zip(existing_items, phashes):
        crop_out = (Path(crop_dir) / rel_path) if crop_dir is not None else None
        face_info = detect_face(
            abs_path,
            backend=face_backend,
            crop_out_path=crop_out,
            detector_fn=face_detector_fn,
            _cached_app=face_cache,
        )
        raw_images.append(
            {
                "person_id": person["person_id"],
                "rel_path": rel_path,
                "target_x": person["target_x"],
                "target_y": person["target_y"],
                "label": person["label"],
                "phash": phash,
                "face_found": bool(face_info["face_found"]),
            }
        )

    # 3. Dedupe exact & near-duplicate images within and across persons
    dedupe_res = dedupe_images(
        raw_images,
        threshold=phash_threshold,
        cross_person_policy=cross_person_policy,
    )
    kept_images = dedupe_res["images"]
    locked_train_ids = dedupe_res["locked_train_ids"]

    # Only keep persons that still have at least one image
    kept_pid_set = {im["person_id"] for im in kept_images}
    active_people = [p for p in people if p["person_id"] in kept_pid_set]
    active_person_ids = [p["person_id"] for p in active_people]
    label_map = {p["person_id"]: p["label"] for p in active_people}

    # 4. Person-grouped split with uniform 9-class val and test
    splits = split_persons(
        active_person_ids,
        label_map,
        val_per_class=val_per_class,
        test_per_class=test_per_class,
        val_frac=val_frac,
        test_frac=test_frac,
        seed=seed,
        locked_train_ids=locked_train_ids,
    )

    for p in active_people:
        p["split"] = splits[p["person_id"]]
    for im in kept_images:
        im["split"] = splits[im["person_id"]]

    # 5. Write persons.csv
    persons_cols = [
        "person_id",
        "slug",
        "dob",
        "place_of_birth",
        "lon",
        "tz_name",
        "utc_iso",
        "lst_hours",
        "birth_time_status",
        "target_x",
        "target_y",
        "digit_root",
        "label",
        "split",
    ]
    with open(out / "persons.csv", "w", encoding="utf-8", newline="") as f:
        writer = csv.DictWriter(f, fieldnames=persons_cols)
        writer.writeheader()
        for p in active_people:
            writer.writerow({k: p[k] for k in persons_cols})

    # 6. Write images.csv
    images_cols = [
        "person_id",
        "rel_path",
        "split",
        "target_x",
        "target_y",
        "label",
        "phash",
        "face_found",
    ]
    with open(out / "images.csv", "w", encoding="utf-8", newline="") as f:
        writer = csv.DictWriter(f, fieldnames=images_cols)
        writer.writeheader()
        for im in kept_images:
            writer.writerow({k: im[k] for k in images_cols})

    # 7. Build and write split_summary.json
    n_persons = len(active_people)
    n_images = len(kept_images)
    bt_counts: dict[str, int] = {}
    for p in active_people:
        st = p["birth_time_status"]
        bt_counts[st] = bt_counts.get(st, 0) + 1

    split_stats: dict[str, Any] = {}
    for sp in ("train", "val", "test"):
        sp_persons = [p for p in active_people if p["split"] == sp]
        sp_images = [im for im in kept_images if im["split"] == sp]
        split_stats[sp] = {
            "persons": len(sp_persons),
            "images": len(sp_images),
            "persons_per_class": {str(c): sum(1 for p in sp_persons if p["label"] == c) for c in range(1, 10)},
            "images_per_class": {str(c): sum(1 for im in sp_images if im["label"] == c) for c in range(1, 10)},
        }

    face_found_count = sum(1 for im in kept_images if im["face_found"])
    numerology_matches = sum(1 for p in active_people if p["label"] == p["digit_root"])
    xs = np.array([p["target_x"] for p in active_people], dtype=np.float64)
    ys = np.array([p["target_y"] for p in active_people], dtype=np.float64)
    rms_radius = float(np.sqrt(np.mean(xs * xs + ys * ys))) if n_persons > 0 else 0.0

    summary = {
        "seed": int(seed),
        "params": dict(params) if isinstance(params, Mapping) else (params.__dict__ if params is not None else {}),
        "birth_time_mode": birth_time_mode,
        "guaranteed_lst_window": list((params if isinstance(params, Mapping) else {}).get("guaranteed_lst_window", DEFAULT_GUARANTEED_LST_WINDOW)),
        "phash_threshold": int(phash_threshold),
        "cross_person_policy": cross_person_policy,
        "face_backend": face_backend,
        "n_persons_input": len(people),
        "n_persons_kept": n_persons,
        "n_images_input": len(raw_images),
        "n_images_missing": missing_images,
        "n_images_kept": n_images,
        "duplicates_removed_within_person": dedupe_res["removed_within_person"],
        "cross_person_near_dup_groups": len(dedupe_res["cross_person_groups"]),
        "cross_person_near_dup_persons": len(locked_train_ids),
        "cross_person_duplicates_dropped": dedupe_res["cross_person_dropped"],
        "face_found_count": face_found_count,
        "face_detection_rate": round(face_found_count / n_images, 6) if n_images else 0.0,
        "geocode_hit_count": int(ev["geocode_hits"]),
        "geocode_hit_rate": round(ev["geocode_hits"] / len(people), 6) if people else 0.0,
        "birth_time_counts": bt_counts,
        "clamp_rate": round(bt_counts.get("clamped", 0) / n_persons, 6) if n_persons else 0.0,
        "fallback_rate": round(bt_counts.get("fallback_lon0", 0) / n_persons, 6) if n_persons else 0.0,
        "numerology_fidelity": round(numerology_matches / n_persons, 6) if n_persons else 0.0,
        "target_rms_radius": round(rms_radius, 8),
        "splits": split_stats,
    }
    # Write lightweight hashed person_id -> split manifest (safe to commit to git).
    # Raw person slugs are replaced by the first 16 hex chars of sha1(slug) so the
    # committed manifest carries no personal names; the slug -> hash mapping is
    # regenerated locally from persons.csv and is never committed.
    with open(out / "split_manifest.csv", "w", encoding="utf-8", newline="") as f:
        w = csv.writer(f)
        w.writerow(["person_id_sha1", "split"])
        for p in sorted(active_people, key=lambda x: manifest_person_key(x["person_id"])):
            w.writerow([manifest_person_key(p["person_id"]), splits[p["person_id"]]])

    with open(out / "split_summary.json", "w", encoding="utf-8") as f:
        json.dump(summary, f, indent=2)

    return summary
