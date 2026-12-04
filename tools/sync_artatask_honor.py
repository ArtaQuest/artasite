#!/usr/bin/env python3
"""Sync ArtaTask honor_queue_app.tsv alumni rows to ArtaOutreach."""

import argparse
import csv
import json
import os
import re
import sys
import urllib.error
import urllib.request

DEFAULT_URL = "https://" + "artaquest" + ".com/wp-json/aq/v1/outreach/alumni/ingest"
BATCH_SIZE = 500
YEAR_RE = re.compile(r"(?:19|20)\d{2}")


def parse_grad_year(semester):
    matches = YEAR_RE.findall(semester or "")
    if not matches:
        return None
    return int(matches[-1])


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


def post_batch(url, token, batch):
    payload = json.dumps({"alumni": batch}).encode("utf-8")
    req = urllib.request.Request(
        url,
        data=payload,
        method="POST",
        headers={
            "Content-Type": "application/json",
            "X-AQ-Alumni-Token": token,
        },
    )
    with urllib.request.urlopen(req, timeout=60) as resp:
        body = resp.read().decode("utf-8")
        return json.loads(body) if body else {}


def main():
    parser = argparse.ArgumentParser(
        description="Sync ArtaTask honor_queue_app.tsv to ArtaOutreach alumni ingest."
    )
    parser.add_argument(
        "--tsv",
        default="honor_queue_app.tsv",
        help="Path to honor_queue_app.tsv",
    )
    parser.add_argument(
        "--url",
        default=DEFAULT_URL,
        help="Target ingest endpoint URL",
    )
    parser.add_argument(
        "--dry-run",
        action="store_true",
        help="Parse and deduplicate without POSTing",
    )
    args = parser.parse_args()

    rows = load_alumni(args.tsv)
    print(f"Loaded {len(rows)} unique alumni rows from {args.tsv}")
    if args.dry_run:
        for i in range(0, len(rows), BATCH_SIZE):
            batch = rows[i : i + BATCH_SIZE]
            print(
                f"[dry-run] Would POST batch {i // BATCH_SIZE + 1}: "
                f"{len(batch)} rows to {args.url}"
            )
        return 0

    token = os.environ.get("BOT_ARTASEARCH_TOKEN", "").strip()
    if not token:
        print(
            "Error: BOT_ARTASEARCH_TOKEN environment variable is required.",
            file=sys.stderr,
        )
        return 1

    for i in range(0, len(rows), BATCH_SIZE):
        batch = rows[i : i + BATCH_SIZE]
        try:
            res = post_batch(args.url, token, batch)
            print(f"Batch {i // BATCH_SIZE + 1} ({len(batch)} rows): {res}")
        except urllib.error.HTTPError as exc:
            err_body = exc.read().decode("utf-8", errors="replace")
            print(
                f"Batch {i // BATCH_SIZE + 1} failed: HTTP {exc.code} {err_body}",
                file=sys.stderr,
            )
            return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
