#!/usr/bin/env python3
"""Polite, resumable FamousBirthdays crawler for binary gender dataset."""
import argparse
import csv
import html
import json
import os
import re
import sys
import time
import urllib.error
import urllib.request
from collections import defaultdict
from datetime import date

BASE_URL = "https://www.famousbirthdays.com"
WORK_DIR = "/workspace/gender_fb"
WORLD_NAMES_CSV = os.path.join(WORK_DIR, "namelists", "world_names.csv")
CRAWL_DIR = os.path.join(WORK_DIR, "crawl")
PHOTOS_DIR = os.path.join(WORK_DIR, "photos")

HEADERS = {
    "User-Agent": "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36",
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
    "Accept-Language": "en-US,en;q=0.9",
}

HE_RE = re.compile(r"\b(he|him|his|himself)\b", re.I)
SHE_RE = re.compile(r"\b(she|her|hers|herself)\b", re.I)

def strip_tags(s: str) -> str:
    s = re.sub(r"<[^>]+>", " ", s)
    s = html.unescape(s)
    return re.sub(r"\s+", " ", s).strip()

def fetch_url(url: str, timeout: float = 15.0, max_retries: int = 3):
    """Returns (status_code, bytes_or_none, error_str)."""
    backoff = 2.0
    for attempt in range(max_retries):
        req = urllib.request.Request(url, headers=HEADERS)
        try:
            with urllib.request.urlopen(req, timeout=timeout) as resp:
                data = resp.read()
                return resp.status, data, ""
        except urllib.error.HTTPError as e:
            if e.code == 404:
                return 404, None, "not_found"
            if e.code in (429, 500, 502, 503, 504):
                if attempt + 1 < max_retries:
                    time.sleep(backoff)
                    backoff *= 2.5
                    continue
                return e.code, None, f"http_{e.code}"
            return e.code, None, f"http_{e.code}"
        except Exception as e:
            if attempt + 1 < max_retries:
                time.sleep(backoff)
                backoff *= 2.0
                continue
            return 0, None, str(e)[:120]
    return 0, None, "retries_exhausted"

def is_captcha_or_block(status: int, body_text: str) -> bool:
    if status == 403:
        return True
    if status == 200 and len(body_text) < 8000:
        low = body_text.lower()
        if "captcha" in low or "verify you are human" in low or "access denied" in low:
            return True
    return False

def load_interleaved_names(max_names: int):
    """Interleave M, F, and U names ordered by priority for balanced global coverage."""
    buckets = {"M": [], "F": [], "U": []}
    with open(WORLD_NAMES_CSV, "r", encoding="utf-8") as f:
        for row in csv.DictReader(f):
            p = row["gender_prior"]
            if p in buckets:
                buckets[p].append((row["ascii_name"], p, float(row["p_male"]), float(row["priority"])))
    # Pattern: 4 M, 4 F, 1 U (so ~44.4% M, 44.4% F, 11.1% U)
    out = []
    idx = {"M": 0, "F": 0, "U": 0}
    pattern = ["M", "F", "M", "F", "M", "F", "M", "F", "U"]
    while len(out) < max_names:
        progressed = False
        for g in pattern:
            if len(out) >= max_names:
                break
            if idx[g] < len(buckets[g]):
                out.append(buckets[g][idx[g]])
                idx[g] += 1
                progressed = True
        if not progressed:
            break
    return out

def cmd_discover(args):
    os.makedirs(CRAWL_DIR, exist_ok=True)
    done_path = os.path.join(CRAWL_DIR, "name_pages_done.jsonl")
    disc_path = os.path.join(CRAWL_DIR, "discovered_profiles.jsonl")

    done_names = set()
    if os.path.exists(done_path):
        with open(done_path, "r", encoding="utf-8") as f:
            for line in f:
                if line.strip():
                    done_names.add(json.loads(line)["name"])

    seen_urls = set()
    if os.path.exists(disc_path):
        with open(disc_path, "r", encoding="utf-8") as f:
            for line in f:
                if line.strip():
                    seen_urls.add(json.loads(line)["profile_url"])

    seeds = load_interleaved_names(args.max_names)
    todo = [s for s in seeds if s[0] not in done_names]
    print(f"[discover] seeds={len(seeds)} already_done={len(done_names)} todo={len(todo)} existing_profiles={len(seen_urls)}", flush=True)

    delay = 1.0 / max(0.2, args.rate)
    consec_blocks = 0
    t0 = time.time()
    n_found_pages = 0
    n_new_profiles = 0

    with open(done_path, "a", encoding="utf-8") as f_done, open(disc_path, "a", encoding="utf-8") as f_disc:
        for i, (nm, prior, p_male, prio) in enumerate(todo, 1):
            t_req = time.time()
            url = f"{BASE_URL}/names/{nm}.html"
            status, raw, err = fetch_url(url)
            text = raw.decode("utf-8", errors="replace") if raw else ""
            if is_captcha_or_block(status, text):
                consec_blocks += 1
                print(f"[discover] BLOCK/403 on {nm} (status={status}, consec={consec_blocks})", flush=True)
                if consec_blocks >= 10:
                    print("[discover] STOPPING: 10 consecutive blocks/403s", flush=True)
                    sys.exit(2)
                time.sleep(delay * 3)
                continue
            consec_blocks = 0

            slugs = []
            if status == 200 and text:
                # Preserve order (popularity rank on name page)
                seen_local = set()
                for m in re.finditer(r'href="(/people/([^"/]+).html)"', text):
                    rel, slug = m.group(1), m.group(2)
                    if rel not in seen_local:
                        seen_local.add(rel)
                        slugs.append((BASE_URL + rel, slug))
                if slugs:
                    n_found_pages += 1

            for rank, (purl, slug) in enumerate(slugs, 1):
                if purl not in seen_urls:
                    seen_urls.add(purl)
                    n_new_profiles += 1
                    f_disc.write(json.dumps({
                        "profile_url": purl,
                        "slug": slug,
                        "seed_name": nm,
                        "seed_prior": prior,
                        "seed_p_male": p_male,
                        "rank_on_name": rank,
                    }) + "\n")

            f_done.write(json.dumps({
                "name": nm, "prior": prior, "status": status, "n_people": len(slugs), "err": err
            }) + "\n")
            if i % 25 == 0 or i == len(todo):
                f_done.flush()
                f_disc.flush()
                elapsed = time.time() - t0
                print(f"[discover] {i}/{len(todo)} done={len(done_names)+i} hits={n_found_pages} total_unique_profiles={len(seen_urls)} (+{n_new_profiles}) rate={i/max(1,elapsed):.2f}/s", flush=True)

            sleep_for = delay - (time.time() - t_req)
            if sleep_for > 0:
                time.sleep(sleep_for)

def parse_profile_html(profile_url: str, slug: str, seed_info: dict, text: str) -> dict:
    # 1. JSON-LD Person
    person = {}
    for m in re.finditer(r'<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>', text, re.S | re.I):
        try:
            obj = json.loads(m.group(1).strip())
        except Exception:
            continue
        graph = obj.get("@graph", [obj]) if isinstance(obj, dict) else (obj if isinstance(obj, list) else [])
        for item in graph:
            if isinstance(item, dict) and item.get("@type") == "Person":
                person = item
                break
        if person:
            break

    full_name = person.get("name", "")
    if not full_name:
        hm = re.search(r'<span[^>]*class="[^"]*bio-module__full-name[^"]*"[^>]*>(.*?)</span>', text, re.S | re.I)
        if hm:
            full_name = strip_tags(hm.group(1))
    given_name = person.get("givenName", "")
    family_name = person.get("familyName", "")
    profession = person.get("jobTitle", "")
    if isinstance(profession, list):
        profession = ", ".join(str(x) for x in profession)
    dob = person.get("birthDate", "")
    bp = person.get("birthPlace", "")
    if isinstance(bp, dict):
        place_of_birth = bp.get("name", "")
    else:
        place_of_birth = str(bp) if bp else ""
    bio_about = person.get("description", "")

    # Calculate age from dob if possible
    age = ""
    if re.fullmatch(r"\d{4}-\d{2}-\d{2}", str(dob)):
        try:
            y, mo, d = map(int, dob.split("-"))
            today = date(2026, 12, 31)
            age_val = today.year - y - ((today.month, today.day) < (mo, d))
            age = str(age_val)
        except Exception:
            pass

    # 2. Bio sections (Before fame, Trivia, Family life, Associated with)
    bio_sections = {}
    for m in re.finditer(r"<h[23][^>]*>\s*(About|Before fame|Trivia|Family life|Associated with)\s*</h[23]>\s*<p[^>]*>(.*?)</p>", text, re.S | re.I):
        sec = m.group(1).strip().lower()
        bio_sections[sec] = strip_tags(m.group(2))

    # Full bio text for pronoun analysis: About + Before fame + Trivia + Family life
    # (Exclude "Associated with" from pronoun counts to avoid counting pronouns of the other celebrity!)
    primary_bio_parts = [bio_about] if bio_about else []
    for k in ("about", "before fame", "trivia", "family life"):
        if k == "about" and bio_about:
            continue
        if k in bio_sections and bio_sections[k] not in primary_bio_parts:
            primary_bio_parts.append(bio_sections[k])
    bio_primary = " ".join(p for p in primary_bio_parts if p).strip()
    bio_assoc = bio_sections.get("associated with", "")

    he_cnt = len(HE_RE.findall(bio_primary))
    she_cnt = len(SHE_RE.findall(bio_primary))

    # 3. Photos from <script id="cd" type="application/json"> + JSON-LD image
    photo_urls = []
    cd_m = re.search(r'<script[^>]*id="cd"[^>]*>(.*?)</script>', text, re.S | re.I)
    if cd_m:
        try:
            cd = json.loads(cd_m.group(1).strip())
            if cd.get("h"):
                photo_urls.append(cd["h"])
            for hs in cd.get("hs", []) or []:
                fn = hs.get("i") if isinstance(hs, dict) else None
                if fn:
                    u = fn if fn.startswith("http") else f"{BASE_URL}/headshots/{fn}"
                    if u not in photo_urls:
                        photo_urls.append(u)
        except Exception:
            pass
    img_obj = person.get("image")
    if isinstance(img_obj, dict) and img_obj.get("url"):
        if img_obj["url"] not in photo_urls:
            photo_urls.insert(0, img_obj["url"])
    elif isinstance(img_obj, str) and img_obj.startswith("http"):
        if img_obj not in photo_urls:
            photo_urls.insert(0, img_obj)

    return {
        "profile_url": profile_url,
        "slug": slug,
        "matched_ascii_names": seed_info["seed_name"],
        "seed_prior": seed_info["seed_prior"],
        "seed_p_male": seed_info["seed_p_male"],
        "rank_on_name": seed_info["rank_on_name"],
        "full_name": full_name,
        "given_name": given_name,
        "family_name": family_name,
        "profession": profession,
        "dob": dob,
        "place_of_birth": place_of_birth,
        "age": age,
        "photo_url": photo_urls[0] if photo_urls else "",
        "photo_urls": "|".join(photo_urls),
        "n_photos": len(photo_urls),
        "bio_primary": bio_primary,
        "bio_assoc": bio_assoc,
        "he_count": he_cnt,
        "she_count": she_cnt,
    }

def cmd_profiles(args):
    disc_path = os.path.join(CRAWL_DIR, "discovered_profiles.jsonl")
    prof_path = os.path.join(CRAWL_DIR, "profiles.jsonl")
    err_path = os.path.join(CRAWL_DIR, "profiles_errors.jsonl")

    done_urls = set()
    for p in (prof_path, err_path):
        if os.path.exists(p):
            with open(p, "r", encoding="utf-8") as f:
                for line in f:
                    if line.strip():
                        done_urls.add(json.loads(line)["profile_url"])

    # Load discovered profiles and order by (rank_on_name, interleaved M/F/U) for maximum name diversity + balance!
    by_prior = {"M": [], "F": [], "U": []}
    with open(disc_path, "r", encoding="utf-8") as f:
        for line in f:
            if not line.strip():
                continue
            d = json.loads(line)
            if d["profile_url"] in done_urls:
                continue
            by_prior.setdefault(d["seed_prior"], []).append(d)

    for k in by_prior:
        by_prior[k].sort(key=lambda d: (d["rank_on_name"], d["seed_name"], d["slug"]))

    ordered = []
    idx = {"M": 0, "F": 0, "U": 0}
    pattern = ["M", "F", "M", "F", "M", "F", "M", "F", "U"]
    target_new = max(0, args.max_profiles - len(done_urls))
    while len(ordered) < target_new:
        progressed = False
        for g in pattern:
            if len(ordered) >= target_new:
                break
            if idx[g] < len(by_prior[g]):
                ordered.append(by_prior[g][idx[g]])
                idx[g] += 1
                progressed = True
        if not progressed:
            break

    print(f"[profiles] already_done={len(done_urls)} todo={len(ordered)} target_total={args.max_profiles}", flush=True)
    delay = 1.0 / max(0.2, args.rate)
    consec_blocks = 0
    t0 = time.time()
    n_ok = 0
    n_m_pron = 0
    n_f_pron = 0

    with open(prof_path, "a", encoding="utf-8") as f_ok, open(err_path, "a", encoding="utf-8") as f_err:
        for i, d in enumerate(ordered, 1):
            t_req = time.time()
            status, raw, err = fetch_url(d["profile_url"])
            text = raw.decode("utf-8", errors="replace") if raw else ""
            if is_captcha_or_block(status, text):
                consec_blocks += 1
                print(f"[profiles] BLOCK/403 on {d['slug']} (status={status}, consec={consec_blocks})", flush=True)
                if consec_blocks >= 10:
                    print("[profiles] STOPPING: 10 consecutive blocks/403s", flush=True)
                    sys.exit(2)
                time.sleep(delay * 3)
                continue
            consec_blocks = 0

            if status == 200 and text:
                rec = parse_profile_html(d["profile_url"], d["slug"], d, text)
                f_ok.write(json.dumps(rec, ensure_ascii=False) + "\n")
                n_ok += 1
                if rec["he_count"] >= 2 and rec["she_count"] == 0:
                    n_m_pron += 1
                elif rec["she_count"] >= 2 and rec["he_count"] == 0:
                    n_f_pron += 1
            else:
                f_err.write(json.dumps({"profile_url": d["profile_url"], "slug": d["slug"], "status": status, "err": err}) + "\n")

            if i % 50 == 0 or i == len(ordered):
                f_ok.flush()
                f_err.flush()
                elapsed = time.time() - t0
                print(f"[profiles] {i}/{len(ordered)} ok={n_ok} clear_M={n_m_pron} clear_F={n_f_pron} rate={i/max(1,elapsed):.2f}/s", flush=True)

            sleep_for = delay - (time.time() - t_req)
            if sleep_for > 0:
                time.sleep(sleep_for)

def cmd_photos(args):
    os.makedirs(PHOTOS_DIR, exist_ok=True)
    lock_path = os.path.join(CRAWL_DIR, "photos.lock")
    if os.path.exists(lock_path):
        try:
            old = int(open(lock_path).read().strip() or "0")
        except Exception:
            old = 0
        alive = False
        if old > 0:
            try:
                os.kill(old, 0)
                alive = True
            except OSError:
                alive = False
        if alive and old != os.getpid():
            print(f"[photos] another downloader is running (pid {old}); skipping", flush=True)
            return
    with open(lock_path, "w") as lf:
        lf.write(str(os.getpid()))
    prof_path = os.path.join(CRAWL_DIR, "profiles.jsonl")
    manifest_path = os.path.join(CRAWL_DIR, "photos_manifest.jsonl")

    done_keys = set()
    if os.path.exists(manifest_path):
        with open(manifest_path, "r", encoding="utf-8") as f:
            for line in f:
                if line.strip():
                    done_keys.add(json.loads(line)["rel_path"])

    tasks = []
    with open(prof_path, "r", encoding="utf-8") as f:
        for line in f:
            if not line.strip():
                continue
            r = json.loads(line)
            # Optionally only download for profiles that have at least some pronoun signal
            if args.only_labeled and (r["he_count"] + r["she_count"] == 0):
                continue
            urls = [u for u in r.get("photo_urls", "").split("|") if u][:args.max_per_person]
            slug = r["slug"]
            for idx_u, u in enumerate(urls, 1):
                rel = f"{slug}/{slug}_{idx_u}.jpg"
                full = os.path.join(PHOTOS_DIR, rel)
                if rel in done_keys and os.path.exists(full) and os.path.getsize(full) > 500:
                    continue
                tasks.append((slug, idx_u, u, rel, full))

    print(f"[photos] todo={len(tasks)} already_done={len(done_keys)}", flush=True)
    # Cap photo downloads at 2 req/s (polite), even if --rate is higher.
    delay = 1.0 / min(2.0, max(0.5, args.rate))
    t0 = time.time()
    n_ok = 0
    n_fail = 0
    consec_blocks = 0

    with open(manifest_path, "a", encoding="utf-8") as f_man:
        for i, (slug, idx_u, u, rel, full) in enumerate(tasks, 1):
            t_req = time.time()
            status, raw, err = fetch_url(u, timeout=15.0, max_retries=2)
            if status == 403:
                consec_blocks += 1
                if consec_blocks >= 15:
                    print("[photos] STOPPING: 15 consecutive 403s", flush=True)
                    sys.exit(2)
            else:
                consec_blocks = 0

            ok = False
            nbytes = 0
            if status == 200 and raw and len(raw) > 500 and (raw[:2] == b"\xff\xd8" or raw[:4] == b"\x89PNG" or raw[:4] == b"RIFF"):
                os.makedirs(os.path.dirname(full), exist_ok=True)
                with open(full + ".tmp", "wb") as fp:
                    fp.write(raw)
                os.replace(full + ".tmp", full)
                ok = True
                nbytes = len(raw)
                n_ok += 1
            else:
                n_fail += 1

            f_man.write(json.dumps({
                "slug": slug, "idx": idx_u, "url": u, "rel_path": rel, "ok": ok, "status": status, "bytes": nbytes
            }) + "\n")

            if i % 100 == 0 or i == len(tasks):
                f_man.flush()
                elapsed = time.time() - t0
                print(f"[photos] {i}/{len(tasks)} ok={n_ok} fail={n_fail} rate={i/max(1,elapsed):.2f}/s", flush=True)

            sleep_for = delay - (time.time() - t_req)
            if sleep_for > 0:
                time.sleep(sleep_for)

def main():
    ap = argparse.ArgumentParser()
    sub = ap.add_subparsers(dest="cmd", required=True)
    p1 = sub.add_parser("discover")
    p1.add_argument("--max-names", type=int, default=3000)
    p1.add_argument("--rate", type=float, default=2.0)
    p2 = sub.add_parser("profiles")
    p2.add_argument("--max-profiles", type=int, default=24000)
    p2.add_argument("--rate", type=float, default=2.2)
    p3 = sub.add_parser("photos")
    p3.add_argument("--max-per-person", type=int, default=2)
    p3.add_argument("--rate", type=float, default=5.0)
    p3.add_argument("--only-labeled", action="store_true")
    args = ap.parse_args()
    if args.cmd == "discover":
        cmd_discover(args)
    elif args.cmd == "profiles":
        cmd_profiles(args)
    elif args.cmd == "photos":
        cmd_photos(args)

if __name__ == "__main__":
    main()
