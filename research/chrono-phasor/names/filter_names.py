#!/usr/bin/env python3
"""Name filtering for the Chrono Phasor name study.

Rules (latest user instructions):
- keep everyone regardless of birthplace (no Turkey-born filter), unless an external
  person keep-list (--keep-list) says otherwise;
- drop noisy matches: names common in US SSA baby-name data (>= 500 births since 1950,
  male or female) unless the name is a genuinely common Turkish female name (hand list);
- also drop non-Turkish names that are rare in the US but common elsewhere (hand list);
- drop names that are mainly male in Turkish or English usage (hand list + SSA male share);
- drop names with fewer than 5 train people.
Optional --keep-list CSV: columns identifying the person (slug or profile_url) and a keep flag.
"""
from __future__ import annotations
import argparse, collections, csv, hashlib, json, sys
from pathlib import Path
import numpy as np

HERE = Path(__file__).resolve().parent
WORK = Path("/workspace/cp_work")
SSA = HERE / "ssa" / "hackerb9_alldata.txt"
SSA_THRESHOLD = 500

# Genuinely Turkish female names kept although they appear in SSA with >= 500 births.
TURKISH_FEMALE_SSA_EXCEPTION = {"Deniz", "Elif", "Zeynep", "Aylin", "Leyla"}
# Unisex Turkish names that are commonly female: kept but flagged.
UNISEX_FLAG = {"Deniz": "unisex Turkish name, commonly female"}
# Borderline kept names, flagged.
BORDERLINE_FLAG = {
    "Leyla": "Turkish female name, also common in Arabic/Persian/English usage; only 1 of 12 born in Turkey",
    "Aylin": "Turkish female name, also used in Spanish-speaking countries",
    "Nil": "Turkish female name, also a Catalan name (3 of 8 born in Spain)",
    "Sila": "Turkish female name (Sila), mixed birthplaces",
}
# Mainly male names (Turkish or English/other usage), hand-checked.
MALE = {
    # Turkish male
    "Baris", "Can", "Arda", "Engin", "Emre", "Mehmet", "Ali", "Emir", "Eren", "Anil", "Irfan", "Yasin",
    "Onur", "Ozan", "Ugur", "Ufuk", "Selcuk", "Caglar", "Taylan", "Bulent", "Yilmaz", "Erdem", "Kivanc",
    "Berke", "Barkin", "Ceyhun", "Emirhan", "Eray", "Aykut", "Ayhan", "Samet", "Ulas", "Oner", "Ozcan",
    "Aras", "Berat", "Ilhan", "Umut", "Ozgur", "Ilkay", "Aydin", "Arslan", "Nuri", "Ege", "Safak", "Tuna",
    # English / other male
    "Ben", "Luis", "Alan", "Ivan", "Erik", "Pete", "Al", "Kurt", "Levi", "Nigel", "Denis", "Emil", "Claude",
    "Dane", "Elvis", "Gunnar", "Luiz", "Ayden", "Kaden", "Mohamed", "Umar", "Imran", "Milo", "Kane", "Van",
    "Ezra", "Reza", "Ilya", "Viktor", "Sami", "Milan", "Alvin", "Karan", "Jan", "Devin", "Terry", "Jean",
    "Ari", "Eli", "Rene", "Adel", "Anas", "Nabil", "Arman", "Sahil", "Armin", "Elvin", "Mat", "Renan", "Per",
    "Ehsan", "Mani", "Ade", "Amine", "Papa", "Aymen", "Bader", "Lalo", "Oz", "Anis", "Raza", "Zoran",
    "Han", "Nam", "Son", "Nino", "Ike", "Cale", "Tobi", "Kofi", "Karel", "Ilan", "Ayman", "Del", "Mahdi",
    "Haile", "Fidel", "Ervin", "Darin", "Loris", "Gabriele", "Emile", "Adi", "Asa", "Ira", "Tate", "Remi",
}
# Borderline dropped names (documented in the report).
BORDERLINE_DROP = {
    "Ayla": "Turkish female name but SSA 23,690 since 1950 and 0 of 14 born in Turkey; treated as noisy international match",
    "Melisa": "Turkish spelling of Melissa, but SSA 18,842 and no Turkey-born person; treated as noisy",
    "Selma": "used in Turkey but common in Scandinavia/Balkans; SSA 4,563",
    "Sultan": "female in Turkish usage but the matched people are Gulf/Indonesian; SSA 1,700",
    "Mina": "used in Turkey but international; SSA 10,736, 1 of 26 born in Turkey",
    "Ada": "used in Turkey but common English name; SSA 26,240",
    "Kaya": "Turkish surname/unisex, also Japanese and English; SSA 9,661",
    "Sina": "Persian male name / German short form; 2 of 11 born in Turkey",
    "Can": "mainly male Turkish name (borderline unisex, but predominantly male)",
    "Deniz": "kept: unisex Turkish name commonly female",
    "Ece": "genuine Turkish female name but only 4 train people (< 5)",
    "Su": "genuine Turkish female name but only 3 train people (< 5)",
    "Ela": "genuine Turkish female name but only 3 train people (< 5)",
}


def load_ssa():
    tot, male = collections.Counter(), collections.Counter()
    with SSA.open() as f:
        for line in f:
            n, s, c, y = line.strip().split(",")
            if int(y) >= 1950:
                tot[n.lower()] += int(c)
                if s == "M":
                    male[n.lower()] += int(c)
    return tot, male


def slug_of_row(row):
    sys.path.insert(0, "/workspace/artasite/research/chrono-phasor/data")
    import chrono_data as cd
    if row.get("slug"):
        return row["slug"]
    return cd.extract_slug(row.get("profile_url", ""), row.get("photo_path", ""))


def load_keep_list(path):
    keep = {}
    with open(path, encoding="utf-8") as f:
        rd = csv.DictReader(f)
        cols = rd.fieldnames or []
        kcol = next((c for c in cols if c.lower() == "keep_final"), None) or next((c for c in cols if c.lower() in ("keep", "keep_flag", "kept", "is_keep")), None)
        if kcol is None:
            raise SystemExit(f"keep-list {path} has no keep column; columns={cols}")
        for row in rd:
            s = slug_of_row(row)
            v = str(row[kcol]).strip().lower()
            keep[s] = v in ("1", "true", "yes", "y", "keep", "t")
    return keep


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--keep-list", default=None, help="person keep-list CSV (uses keep_final column if present); "
                    "default: /workspace/cp_work/clean/clean_people.csv if it exists")
    ap.add_argument("--out", default=str(HERE / "filter_result.json"))
    a = ap.parse_args()
    default_kl = Path("/workspace/cp_work/clean/clean_people.csv")
    if a.keep_list is None and default_kl.exists():
        a.keep_list = str(default_kl)
    P = np.load(HERE / "person_table.npz")
    slug = P["slug"].astype(str); split = P["split"].astype(str); nm = P["name"].astype(str)
    person_keep = np.ones(len(slug), bool)
    keep_src = "none (own name filtering only)"
    if a.keep_list:
        kl = load_keep_list(a.keep_list)
        person_keep = np.array([kl.get(s, False) for s in slug])
        keep_src = a.keep_list
    ssa, ssa_m = load_ssa()
    tr = (split == "train") & person_keep
    n_train = collections.Counter(nm[tr])
    n_all = collections.Counter(nm[person_keep])
    rows = []
    for n in sorted(set(nm)):
        nt = n_train.get(n, 0)
        S = ssa.get(n.lower(), 0); M = ssa_m.get(n.lower(), 0)
        male_share = M / S if S else 0.0
        if n in MALE or (male_share >= 0.8 and S >= 100):
            status, reason = "removed", "male"
        elif nt < 5:
            status, reason = "removed", "fewer_than_5_train"
        elif S >= SSA_THRESHOLD and n not in TURKISH_FEMALE_SSA_EXCEPTION:
            status, reason = "removed", "noisy_ssa_common"
        elif n in TURKISH_FEMALE_SSA_EXCEPTION or n in {
            "Asli", "Ayse", "Cansu", "Demet", "Esra", "Ezgi", "Gizem", "Hande", "Nil", "Ozge", "Sila", "Sinem", "Tugba"}:
            status, reason = "kept", "turkish_female"
        else:
            status, reason = "removed", "noisy_non_turkish"
        flag = UNISEX_FLAG.get(n, "") or BORDERLINE_FLAG.get(n, "")
        note = BORDERLINE_DROP.get(n, "")
        rows.append(dict(name=n, n_train=nt, n_all=n_all.get(n, 0), ssa_births_since_1950=S,
                         ssa_male_share=round(male_share, 3), status=status, reason=reason, flag=flag, note=note))
    kept = [r["name"] for r in rows if r["status"] == "kept"]
    kept.sort(key=lambda n: (-n_train[n], n))
    with (HERE / "removed_names.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=list(rows[0].keys()))
        w.writeheader()
        order = {"turkish_female": 0, "male": 1, "noisy_ssa_common": 2, "noisy_non_turkish": 3, "fewer_than_5_train": 4}
        for r in sorted(rows, key=lambda r: (order[r["reason"]], -r["n_train"], r["name"])):
            w.writerow(r)
    np.save(HERE / "person_keep.npy", person_keep)
    summ = dict(keep_list=keep_src, persons_kept=int(person_keep.sum()),
                unique_names_all=len(set(nm)), unique_names_train=len(set(nm[tr])),
                kept_names=kept, n_kept_names=len(kept),
                reason_counts=dict(collections.Counter(r["reason"] for r in rows)),
                people_in_kept_names={s: int((person_keep & (split == s) & np.isin(nm, kept)).sum()) for s in ("train", "val", "test")})
    Path(a.out).write_text(json.dumps(summ, indent=2))
    print(json.dumps(summ, indent=1))


if __name__ == "__main__":
    main()
