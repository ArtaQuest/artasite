#!/usr/bin/env python3
"""Sync ArtaTask honor_queue_app.tsv alumni rows to ArtaOutreach.

The honor list's `semester` column is a STARS donem code (20252 = 2025-2026 Spring), so the year parsed
from it is the semester's year, not the graduation year. Almost everyone on the list is already in
aq_alumni from the roster under the same name|department key with the real graduation year (and a GPA,
profiles, photos). Ingesting them again would add a second, GPA-less row per person under the semester
year, so by default people whose name|department key already exists (any grad_year) are skipped and only
people the site does not have yet are ingested. Existing rows are never touched by this script.

  --dry-run                 parse + per-department counts, no network
  --dry-run --check-existing  also reads the site's keys (token) and reports new vs already present
  --include-existing        ingest every row (creates the duplicates described above; not recommended)
"""

import argparse
import collections
import csv
import json
import os
import re
import sys
import time
import unicodedata
import urllib.error
import urllib.request

DEFAULT_URL = "https://" + "artaquest" + ".com/wp-json/aq/v1/outreach/alumni/ingest"
BATCH_SIZE = 500
DUMP_PAGE = 500
YEAR_RE = re.compile(r"(?:19|20)\d{2}")


def parse_grad_year(semester):
    matches = YEAR_RE.findall(semester or "")
    if not matches:
        return None
    return int(matches[-1])


def name_key(name, department=""):
    """AlumniSearch::name_key: lower-cased single-spaced name + '|' + department (stored at 120 chars), 191 max."""
    n = lambda v: re.sub(r"\s+", " ", unicodedata.normalize("NFC", (v or "").strip())).lower()
    return (n(name) + "|" + n((department or "").strip()[:120]))[:191]


def load_alumni(tsv_path):
    deduped = {}
    with open(tsv_path, "r", encoding="utf-8", newline="") as f:
        reader = csv.reader(f, delimiter="\t")
        for row in reader:
            if not row or len(row) < 6:
                continue
            if row[0].strip().lower() == "id" and row[1].strip().lower() == "last":
                continue
            last = row[1].strip()
            first = row[2].strip()
            department = row[3].strip()
            semester = row[5].strip()
            full_name = f"{first} {last}".strip()
            if not full_name:
                continue
            grad_year = parse_grad_year(semester)
            key = (full_name, department)
            prev = deduped.get(key)
            if prev is None:
                deduped[key] = {
                    "full_name": full_name,
                    "grad_year": grad_year,
                    "department": department,
                }
            else:
                prev_year = prev["grad_year"] if prev["grad_year"] is not None else -1
                curr_year = grad_year if grad_year is not None else -1
                if curr_year > prev_year:
                    deduped[key] = {
                        "full_name": full_name,
                        "grad_year": grad_year,
                        "department": department,
                    }
    return list(deduped.values())


def call(url, token, body, tries=4):
    payload = json.dumps(body).encode("utf-8")
    for attempt in range(tries):
        req = urllib.request.Request(
            url,
            data=payload,
            method="POST",
            headers={
                "Content-Type": "application/json",
                "X-AQ-Alumni-Token": token,
                "User-Agent": "ArtaTask-honor-sync/2",
            },
        )
        try:
            with urllib.request.urlopen(req, timeout=120) as resp:
                text = resp.read().decode("utf-8")
                return json.loads(text) if text else {}
        except urllib.error.HTTPError as exc:
            if exc.code == 429:
                wait = int(exc.headers.get("Retry-After") or 0) or 600
                print(f"  rate limited; waiting {wait} s for the next window", file=sys.stderr)
                time.sleep(wait + 5)
                continue
            if exc.code >= 500 and attempt < tries - 1:
                time.sleep(10 * (attempt + 1))
                continue
            raise
    raise RuntimeError("gave up after retries")


def post_batch(url, token, batch):
    return call(url, token, {"alumni": batch})


def existing_keys(url, token):
    """Every name_key the site holds (dump op, 500 rows per call). Prints nothing secret."""
    keys, offset, total = set(), 0, None
    while True:
        res = call(url, token, {"dump": {"offset": offset, "limit": DUMP_PAGE}})
        rows = res.get("dump") or []
        total = res.get("total", total)
        for r in rows:
            k = unicodedata.normalize("NFC", str(r.get("name_key", "")))
            if k:
                keys.add(k)
        offset += len(rows)
        if len(rows) < DUMP_PAGE:
            break
        time.sleep(1.0)
    print(f"Site holds {total} rows, {len(keys)} distinct name|department keys")
    return keys


def main():
    parser = argparse.ArgumentParser(
        description="Sync ArtaTask honor_queue_app.tsv to ArtaOutreach alumni ingest."
    )
    parser.add_argument("--tsv", default="honor_queue_app.tsv", help="Path to honor_queue_app.tsv")
    parser.add_argument("--url", default=DEFAULT_URL, help="Target ingest endpoint URL")
    parser.add_argument("--dry-run", action="store_true", help="Parse and deduplicate without POSTing")
    parser.add_argument("--check-existing", action="store_true",
                        help="With --dry-run: read the site's keys and report new vs already present")
    parser.add_argument("--include-existing", action="store_true",
                        help="Also ingest people the site already has under the same name|department (duplicates)")
    args = parser.parse_args()

    rows = load_alumni(args.tsv)
    depts = collections.Counter(r["department"] for r in rows)
    print(f"Loaded {len(rows)} unique alumni rows from {args.tsv} across {len(depts)} departments")
    for d, n in sorted(depts.items()):
        print(f"  {n:6d}  {d}")

    token = os.environ.get("BOT_ARTASEARCH_TOKEN", "").strip()
    need_site = not args.dry_run or args.check_existing
    if need_site and not token:
        print("Error: BOT_ARTASEARCH_TOKEN environment variable is required.", file=sys.stderr)
        return 1

    todo = rows
    if need_site and not args.include_existing:
        have = existing_keys(args.url, token)
        todo = [r for r in rows if name_key(r["full_name"], r["department"]) not in have]
        print(f"Already on the site (skipped): {len(rows) - len(todo)}; new: {len(todo)}")
        nd = collections.Counter(r["department"] for r in todo)
        for d, n in sorted(nd.items()):
            print(f"  new {n:5d}  {d}")

    if args.dry_run:
        for i in range(0, len(todo), BATCH_SIZE):
            print(f"[dry-run] Would POST batch {i // BATCH_SIZE + 1}: {len(todo[i:i + BATCH_SIZE])} rows to {args.url}")
        return 0

    totals = collections.Counter()
    for i in range(0, len(todo), BATCH_SIZE):
        batch = todo[i: i + BATCH_SIZE]
        try:
            res = post_batch(args.url, token, batch)
        except urllib.error.HTTPError as exc:
            err_body = exc.read().decode("utf-8", errors="replace")
            print(f"Batch {i // BATCH_SIZE + 1} failed: HTTP {exc.code} {err_body}", file=sys.stderr)
            return 1
        totals["inserted"] += int(res.get("inserted", 0))
        totals["updated"] += int(res.get("updated", 0))
        totals["errors"] += len(res.get("errors") or [])
        print(f"Batch {i // BATCH_SIZE + 1} ({len(batch)} rows): inserted={res.get('inserted')} "
              f"updated={res.get('updated')} errors={(res.get('errors') or [])[:3]}")
        time.sleep(1.0)
    print(f"Done: {dict(totals)}")
    return 0 if totals["errors"] == 0 else 2


if __name__ == "__main__":
    raise SystemExit(main())
