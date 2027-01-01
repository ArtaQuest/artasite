#!/usr/bin/env python3
"""Build a unified world first-name gender dictionary from multiple public sources."""
import csv
import json
import math
import os
import re
import unicodedata
from collections import defaultdict

OUT_DIR = "/workspace/gender_fb/namelists"
SSA_PATH = "/workspace/cp_work/names/ssa/hackerb9_alldata.txt"
UCI_PATH = os.path.join(OUT_DIR, "name_gender_dataset.csv")
NAM_DICT_PATH = os.path.join(OUT_DIR, "nam_dict.txt")
MW_PATH = os.path.join(OUT_DIR, "firstnames_mw.csv")
WGND_PATH = os.path.join(OUT_DIR, "wgnd_2_0_nocode.csv")
TR_DIR = "/workspace/cp_work/clean/namelists"

def fold_ascii(s: str) -> str:
    s = str(s).replace("İ", "I").replace("ı", "i").replace("ß", "ss").replace("ø", "o").replace("Ø", "O").replace("ł", "l").replace("Ł", "L")
    s = unicodedata.normalize("NFKD", s)
    s = "".join(c for c in s if not unicodedata.combining(c))
    s = s.lower().strip()
    # Keep only pure alphabetic single-word first names (what famousbirthdays /names/<name>.html uses)
    if not re.fullmatch(r"[a-z]{2,25}", s):
        return ""
    return s

def main():
    names = defaultdict(lambda: {
        "ssa_m": 0, "ssa_f": 0,
        "uci_m": 0, "uci_f": 0,
        "tr_m": 0, "tr_f": 0,
        "intl_m": 0.0, "intl_f": 0.0,
        "intl_countries": 0,
        "wgnd_m": 0, "wgnd_f": 0,
        "sources": set(),
    })

    # 1. US SSA (all years)
    ssa_rows = 0
    if os.path.exists(SSA_PATH):
        with open(SSA_PATH, "r", encoding="utf-8", errors="replace") as f:
            for line in f:
                parts = line.strip().split(",")
                if len(parts) < 3:
                    continue
                nm = fold_ascii(parts[0])
                if not nm:
                    continue
                sex = parts[1].strip().upper()
                try:
                    cnt = int(parts[2])
                except ValueError:
                    continue
                if sex == "M":
                    names[nm]["ssa_m"] += cnt
                elif sex == "F":
                    names[nm]["ssa_f"] += cnt
                else:
                    continue
                names[nm]["sources"].add("ssa")
                ssa_rows += 1
    print(f"SSA rows loaded: {ssa_rows}")

    # 2. UCI Gender by Name (US, UK, CA, AU)
    uci_rows = 0
    if os.path.exists(UCI_PATH):
        with open(UCI_PATH, "r", encoding="utf-8-sig", errors="replace") as f:
            reader = csv.DictReader(f)
            for row in reader:
                nm = fold_ascii(row.get("Name", ""))
                if not nm:
                    continue
                sex = (row.get("Gender") or "").strip().upper()
                try:
                    cnt = int(float(row.get("Count", 0)))
                except ValueError:
                    continue
                if sex == "M":
                    names[nm]["uci_m"] += cnt
                elif sex == "F":
                    names[nm]["uci_f"] += cnt
                else:
                    continue
                names[nm]["sources"].add("uci")
                uci_rows += 1
    print(f"UCI rows loaded: {uci_rows}")

    # 3. Jörg Michael's nam_dict.txt (55 countries/regions)
    # Fixed-width format: cols 0..1 gender code, cols 3..28 name, cols 30..84 country hex frequencies
    nd_rows = 0
    if os.path.exists(NAM_DICT_PATH):
        with open(NAM_DICT_PATH, "r", encoding="iso-8859-1", errors="replace") as f:
            for line in f:
                if not line or line.startswith("#") or len(line) < 30:
                    continue
                code = line[0:2].strip()
                raw_name = line[3:29].strip().replace("+", "")
                if " " in raw_name:
                    continue
                nm = fold_ascii(raw_name)
                if not nm:
                    continue
                freq_str = line[30:85] if len(line) >= 85 else line[30:]
                country_cnt = sum(1 for c in freq_str if c in "123456789ABCDEFabcdef")
                weight = max(1, country_cnt)
                if code == "M":
                    names[nm]["intl_m"] += 1.0 * weight
                elif code == "1M":
                    names[nm]["intl_m"] += 0.85 * weight
                    names[nm]["intl_f"] += 0.15 * weight
                elif code == "?M":
                    names[nm]["intl_m"] += 0.70 * weight
                    names[nm]["intl_f"] += 0.30 * weight
                elif code == "F":
                    names[nm]["intl_f"] += 1.0 * weight
                elif code == "1F":
                    names[nm]["intl_f"] += 0.85 * weight
                    names[nm]["intl_m"] += 0.15 * weight
                elif code == "?F":
                    names[nm]["intl_f"] += 0.70 * weight
                    names[nm]["intl_m"] += 0.30 * weight
                elif code == "?":
                    names[nm]["intl_m"] += 0.50 * weight
                    names[nm]["intl_f"] += 0.50 * weight
                else:
                    continue
                names[nm]["intl_countries"] = max(names[nm]["intl_countries"], country_cnt)
                names[nm]["sources"].add("nam_dict")
                nd_rows += 1
    print(f"nam_dict rows loaded: {nd_rows}")

    # 4. MatthiasWinkelmann firstnames_mw.csv
    mw_rows = 0
    if os.path.exists(MW_PATH):
        with open(MW_PATH, "r", encoding="utf-8", errors="replace") as f:
            reader = csv.reader(f, delimiter=";")
            header = next(reader, None)
            for row in reader:
                if len(row) < 2:
                    continue
                nm = fold_ascii(row[0])
                if not nm:
                    continue
                code = row[1].strip()
                c_cnt = sum(1 for x in row[2:] if x.strip() != "")
                w = max(1, c_cnt) * 0.5  # half weight since it shares lineage with nam_dict
                if code == "M":
                    names[nm]["intl_m"] += 1.0 * w
                elif code == "1M":
                    names[nm]["intl_m"] += 0.85 * w
                    names[nm]["intl_f"] += 0.15 * w
                elif code == "?M":
                    names[nm]["intl_m"] += 0.70 * w
                    names[nm]["intl_f"] += 0.30 * w
                elif code == "F":
                    names[nm]["intl_f"] += 1.0 * w
                elif code == "1F":
                    names[nm]["intl_f"] += 0.85 * w
                    names[nm]["intl_m"] += 0.15 * w
                elif code == "?F":
                    names[nm]["intl_f"] += 0.70 * w
                    names[nm]["intl_m"] += 0.30 * w
                elif code == "?":
                    names[nm]["intl_m"] += 0.50 * w
                    names[nm]["intl_f"] += 0.50 * w
                else:
                    continue
                names[nm]["intl_countries"] = max(names[nm]["intl_countries"], c_cnt)
                names[nm]["sources"].add("mw_firstnames")
                mw_rows += 1
    print(f"MW firstnames rows loaded: {mw_rows}")

    # 5. WIPO WGND 2.0 (if present)
    wgnd_rows = 0
    if os.path.exists(WGND_PATH) and os.path.getsize(WGND_PATH) > 1000:
        with open(WGND_PATH, "r", encoding="utf-8", errors="replace") as f:
            reader = csv.DictReader(f)
            for row in reader:
                nm = fold_ascii(row.get("name", ""))
                if not nm:
                    continue
                g = (row.get("gender") or "").strip().upper()
                if g == "M":
                    names[nm]["wgnd_m"] += 1
                elif g == "F":
                    names[nm]["wgnd_f"] += 1
                elif g == "?":
                    names[nm]["wgnd_m"] += 1
                    names[nm]["wgnd_f"] += 1
                else:
                    continue
                names[nm]["sources"].add("wgnd2")
                wgnd_rows += 1
    print(f"WGND rows loaded: {wgnd_rows}")

    # 6. Turkish name lists
    tr_rows = 0
    for fn, sex in [("erkek.csv", "M"), ("kadin.csv", "F")]:
        p = os.path.join(TR_DIR, fn)
        if not os.path.exists(p):
            continue
        with open(p, "r", encoding="utf-8", errors="replace") as f:
            for line in f:
                parts = line.strip().split(",")
                if len(parts) >= 2 and parts[-1].isdigit():
                    nm = fold_ascii(parts[-2])
                    if not nm:
                        continue
                    cnt = int(parts[-1])
                    if sex == "M":
                        names[nm]["tr_m"] += cnt
                    else:
                        names[nm]["tr_f"] += cnt
                    names[nm]["sources"].add("turkish")
                    tr_rows += 1
    tarik_path = os.path.join(TR_DIR, "tarik.txt")
    if os.path.exists(tarik_path):
        with open(tarik_path, "r", encoding="utf-16", errors="replace") as f:
            for line in f:
                parts = line.strip().split(",")
                if len(parts) == 2:
                    nm = fold_ascii(parts[0])
                    if not nm:
                        continue
                    code = parts[1].strip().upper()
                    if code == "E":
                        names[nm]["tr_m"] += 10
                    elif code == "K":
                        names[nm]["tr_f"] += 10
                    elif code == "U":
                        names[nm]["tr_m"] += 5
                        names[nm]["tr_f"] += 5
                    else:
                        continue
                    names[nm]["sources"].add("turkish")
                    tr_rows += 1
    print(f"Turkish rows loaded: {tr_rows}")

    # Compute combined p_male, gender_prior, and crawl priority score
    rows = []
    for nm, d in names.items():
        # Per-source p_male estimates (for cross-region unisex detection!)
        source_probs = []
        ssa_tot = d["ssa_m"] + d["ssa_f"]
        uci_tot = d["uci_m"] + d["uci_f"]
        tr_tot = d["tr_m"] + d["tr_f"]
        intl_tot = d["intl_m"] + d["intl_f"]
        wgnd_tot = d["wgnd_m"] + d["wgnd_f"]

        if ssa_tot >= 20:
            source_probs.append(("ssa", d["ssa_m"] / ssa_tot, min(1.0, math.log10(ssa_tot + 1) / 5.0)))
        if uci_tot >= 20:
            source_probs.append(("uci", d["uci_m"] / uci_tot, min(1.0, math.log10(uci_tot + 1) / 5.0)))
        if tr_tot >= 10:
            source_probs.append(("tr", d["tr_m"] / tr_tot, min(0.8, math.log10(tr_tot + 1) / 4.0)))
        if intl_tot > 0:
            source_probs.append(("intl", d["intl_m"] / intl_tot, min(1.0, 0.4 + 0.04 * d["intl_countries"])))
        if wgnd_tot > 0:
            source_probs.append(("wgnd", d["wgnd_m"] / wgnd_tot, 0.6))

        if source_probs:
            w_sum = sum(w for _, _, w in source_probs)
            p_male = sum(p * w for _, p, w in source_probs) / w_sum
            # If major sources strongly disagree across regions (e.g. Andrea: F in US, M in Italy), mark unisex!
            min_p = min(p for _, p, _ in source_probs)
            max_p = max(p for _, p, _ in source_probs)
            cross_region_unisex = (min_p < 0.20 and max_p > 0.80)
        else:
            # Rare name only in SSA/UCI with count < 20
            tot_m = d["ssa_m"] + d["uci_m"] + d["tr_m"]
            tot_f = d["ssa_f"] + d["uci_f"] + d["tr_f"]
            p_male = tot_m / (tot_m + tot_f) if (tot_m + tot_f) > 0 else 0.5
            cross_region_unisex = False

        if cross_region_unisex or (0.10 <= p_male <= 0.90):
            prior = "U"
        elif p_male > 0.90:
            prior = "M"
        else:
            prior = "F"

        # Total empirical count (avoid double-counting SSA & UCI by taking max)
        emp_count = max(ssa_tot, uci_tot) + tr_tot
        # Priority score: rewards global popularity + international country breadth + multi-source presence
        priority = (
            math.log10(emp_count + 1) * 2.0
            + d["intl_countries"] * 0.35
            + len(d["sources"]) * 1.2
            + (1.5 if wgnd_tot > 0 else 0.0)
        )
        rows.append({
            "ascii_name": nm,
            "p_male": round(p_male, 4),
            "gender_prior": prior,
            "emp_count": emp_count,
            "ssa_m": d["ssa_m"],
            "ssa_f": d["ssa_f"],
            "uci_m": d["uci_m"],
            "uci_f": d["uci_f"],
            "tr_m": d["tr_m"],
            "tr_f": d["tr_f"],
            "intl_countries": d["intl_countries"],
            "n_sources": len(d["sources"]),
            "sources": "|".join(sorted(d["sources"])),
            "priority": round(priority, 4),
        })

    rows.sort(key=lambda r: (-r["priority"], -r["emp_count"], r["ascii_name"]))
    out_csv = os.path.join(OUT_DIR, "world_names.csv")
    fieldnames = list(rows[0].keys())
    with open(out_csv, "w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=fieldnames)
        w.writeheader()
        w.writerows(rows)

    counts = defaultdict(int)
    src_counts = defaultdict(int)
    for r in rows:
        counts[r["gender_prior"]] += 1
        for s in r["sources"].split("|"):
            src_counts[s] += 1

    summary = {
        "total_unique_ascii_names": len(rows),
        "gender_prior_counts": dict(counts),
        "source_coverage": dict(src_counts),
        "top_10_M": [r["ascii_name"] for r in rows if r["gender_prior"] == "M"][:10],
        "top_10_F": [r["ascii_name"] for r in rows if r["gender_prior"] == "F"][:10],
        "top_10_U": [r["ascii_name"] for r in rows if r["gender_prior"] == "U"][:10],
    }
    with open(os.path.join(OUT_DIR, "world_names_summary.json"), "w") as f:
        json.dump(summary, f, indent=2)
    print(json.dumps(summary, indent=2))

if __name__ == "__main__":
    main()
