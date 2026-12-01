"""
One-time, READ-ONLY export of TLT's Airtable inventory bases.

Pulls, for each base:
  - schema.json            every table + field (id, name, type, options)
  - <table>.jsonl          every record, one JSON object per line, keyed by
                           FIELD ID (several tables have duplicate field names
                           like "Check Out copy", so names aren't unique)
  - attachments/<table>/<recordId>/<attachmentId>_<filename>
                           every file in every attachment field, downloaded
                           immediately (Airtable attachment URLs expire ~2h)
  - attachments.jsonl      manifest: which file belongs to which record/field
Plus archive/airtable/summary.json with counts, sizes and failures.

Nothing in Airtable is modified. Safe to re-run: files already downloaded with
the right size are skipped, so a re-run only retries what failed.

Usage (from repo root):
    python wordpress/import/airtable_export.py                # all bases
    python wordpress/import/airtable_export.py --base concessions
    python wordpress/import/airtable_export.py --no-attachments
    python wordpress/import/airtable_export.py --list         # show bases and exit

Token: deploy/airtable.json  {"token": "pat..."}   (gitignored)
   or: env var AIRTABLE_TOKEN
See _planning/INVENTORY_PLAN.md §3.
"""

import argparse
import json
import os
import re
import sys
import time
from concurrent.futures import ThreadPoolExecutor, as_completed
from datetime import datetime, timezone
from pathlib import Path

import requests

REPO_ROOT = Path(__file__).resolve().parents[2]
TOKEN_FILE = REPO_ROOT / "deploy" / "airtable.json"
DEFAULT_OUT = REPO_ROOT / "archive" / "airtable"

API = "https://api.airtable.com/v0"

# slug -> base id.  IDs from the Airtable connector, 2026-12-01.
BASES = {
    "tlt-inventory": "appyfZr2X9Kjr1Oov",   # main inventory, ~2,887 items
    "tlt-furniture": "appaWD7qHYa6CakWu",   # same schema, ~17 items
    "scene-shop":    "appTodTbgK0a0QvxV",   # shop tools, ~52 items
    "concessions":   "app5k0riBjuvXHtMe",   # ~179 products + suppliers
    "lost-found":    "app2qHlg37tJVMUNA",   # ~174 items
}

# Airtable allows 5 requests/sec per base. Stay under it.
API_MIN_INTERVAL = 0.25
DOWNLOAD_WORKERS = 6
TIMEOUT = 60


# --------------------------------------------------------------------------- #
# Helpers
# --------------------------------------------------------------------------- #

def load_token():
    tok = os.environ.get("AIRTABLE_TOKEN", "").strip()
    if tok:
        return tok
    if TOKEN_FILE.exists():
        try:
            # utf-8-sig: PowerShell 5.1's Set-Content -Encoding utf8 writes a BOM.
            tok = json.loads(TOKEN_FILE.read_text(encoding="utf-8-sig")).get("token", "").strip()
        except json.JSONDecodeError as e:
            sys.exit(f"ERROR: {TOKEN_FILE} is not valid JSON ({e}).")
        if tok and not tok.startswith("patXXXX"):
            return tok
    sys.exit(
        "ERROR: no Airtable token.\n"
        f"  Copy deploy/airtable.example.json to {TOKEN_FILE.relative_to(REPO_ROOT)} "
        "and paste a read-only token, or set AIRTABLE_TOKEN."
    )


_SAFE = re.compile(r"[^A-Za-z0-9._ -]+")


def safe_name(s, max_len=120):
    """Filesystem-safe name; strips path separators so nothing escapes the folder."""
    s = _SAFE.sub("_", str(s)).strip(" .")
    return (s or "unnamed")[:max_len]


def slug(s):
    return re.sub(r"[^a-z0-9]+", "-", str(s).lower()).strip("-") or "table"


class Api:
    def __init__(self, token):
        self.s = requests.Session()
        self.s.headers["Authorization"] = f"Bearer {token}"
        self._last = 0.0

    def get(self, url, params=None):
        for attempt in range(6):
            wait = API_MIN_INTERVAL - (time.monotonic() - self._last)
            if wait > 0:
                time.sleep(wait)
            self._last = time.monotonic()
            try:
                r = self.s.get(url, params=params, timeout=TIMEOUT)
            except requests.RequestException as e:
                print(f"    network error ({e.__class__.__name__}), retrying…")
                time.sleep(2 ** attempt)
                continue
            if r.status_code == 429:
                # Airtable asks clients to wait 30s after a rate-limit response.
                print("    rate-limited by Airtable, waiting 30s…")
                time.sleep(30)
                continue
            if r.status_code >= 500:
                time.sleep(2 ** attempt)
                continue
            if r.status_code in (401, 403):
                sys.exit(
                    f"ERROR: Airtable returned {r.status_code} for {url.split('?')[0]}.\n"
                    "  Check the token has scopes data.records:read + schema.bases:read "
                    "and access to this base."
                )
            r.raise_for_status()
            return r.json()
        raise RuntimeError(f"giving up on {url} after retries")


# --------------------------------------------------------------------------- #
# Export
# --------------------------------------------------------------------------- #

def download(session, url, dest, expected_size):
    if dest.exists() and (expected_size is None or dest.stat().st_size == expected_size):
        return "skipped", dest.stat().st_size
    dest.parent.mkdir(parents=True, exist_ok=True)
    tmp = dest.with_suffix(dest.suffix + ".part")
    last_err = None
    for attempt in range(4):
        try:
            with session.get(url, stream=True, timeout=TIMEOUT) as r:
                r.raise_for_status()
                with open(tmp, "wb") as f:
                    for chunk in r.iter_content(1 << 16):
                        f.write(chunk)
            tmp.replace(dest)
            return "downloaded", dest.stat().st_size
        except Exception as e:  # noqa: BLE001 — record and retry any failure
            last_err = e
            time.sleep(2 ** attempt)
    if tmp.exists():
        tmp.unlink()
    return f"failed: {last_err.__class__.__name__}: {last_err}", 0


def export_base(api, base_slug, base_id, out_root, with_attachments):
    out = out_root / base_slug
    out.mkdir(parents=True, exist_ok=True)
    print(f"\n=== {base_slug} ({base_id})")

    schema = api.get(f"{API}/meta/bases/{base_id}/tables")
    (out / "schema.json").write_text(json.dumps(schema, indent=2, ensure_ascii=False), encoding="utf-8")

    # Plain session for attachment downloads (CDN URLs — never send the token there).
    dl_session = requests.Session()

    base_summary = {"base_id": base_id, "tables": {}}
    manifest_path = out / "attachments.jsonl"
    manifest = open(manifest_path, "w", encoding="utf-8")

    try:
        for table in schema["tables"]:
            tname = table["name"]
            tslug = slug(tname)
            att_fields = {f["id"]: f["name"] for f in table["fields"] if f["type"] == "multipleAttachments"}

            records_path = out / f"{tslug}.jsonl"
            n_records = 0
            att = {"files": 0, "downloaded": 0, "skipped": 0, "failed": 0, "bytes": 0}
            failures = []
            offset = None

            with open(records_path, "w", encoding="utf-8") as rf, \
                    ThreadPoolExecutor(max_workers=DOWNLOAD_WORKERS) as pool:
                while True:
                    params = {"pageSize": 100, "returnFieldsByFieldId": "true"}
                    if offset:
                        params["offset"] = offset
                    page = api.get(f"{API}/{base_id}/{table['id']}", params)

                    jobs = []
                    for rec in page.get("records", []):
                        rf.write(json.dumps(rec, ensure_ascii=False) + "\n")
                        n_records += 1
                        if not with_attachments:
                            continue
                        for fid, fname in att_fields.items():
                            for a in rec.get("fields", {}).get(fid) or []:
                                url = a.get("url")
                                if not url:
                                    continue
                                dest = (out / "attachments" / tslug / safe_name(rec["id"])
                                        / f"{safe_name(a.get('id', 'att'))}_{safe_name(a.get('filename', 'file'))}")
                                meta = {
                                    "table": tname, "table_id": table["id"],
                                    "record_id": rec["id"], "field": fname, "field_id": fid,
                                    "attachment_id": a.get("id"), "filename": a.get("filename"),
                                    "type": a.get("type"), "size": a.get("size"),
                                    "width": a.get("width"), "height": a.get("height"),
                                    "path": str(dest.relative_to(out_root)).replace("\\", "/"),
                                }
                                jobs.append((pool.submit(download, dl_session, url, dest, a.get("size")), meta))

                    # Finish this page's downloads before fetching the next page,
                    # so no URL sits around long enough to expire.
                    for fut, meta in jobs:
                        status, size = fut.result()
                        att["files"] += 1
                        att["bytes"] += size
                        if status == "downloaded":
                            att["downloaded"] += 1
                        elif status == "skipped":
                            att["skipped"] += 1
                        else:
                            att["failed"] += 1
                            failures.append({**meta, "error": status})
                        manifest.write(json.dumps({**meta, "status": status.split(":")[0]}, ensure_ascii=False) + "\n")

                    offset = page.get("offset")
                    if not offset:
                        break

            line = f"  {tname}: {n_records} records"
            if att_fields and with_attachments:
                line += (f", {att['files']} files ({att['bytes'] / 1e6:.1f} MB; "
                         f"{att['downloaded']} new, {att['skipped']} already had, {att['failed']} failed)")
            print(line)
            base_summary["tables"][tname] = {
                "table_id": table["id"], "file": records_path.name,
                "records": n_records, "attachment_fields": list(att_fields.values()),
                "attachments": att, "failures": failures,
            }
    finally:
        manifest.close()

    return base_summary


def main():
    ap = argparse.ArgumentParser(description="Read-only export of TLT Airtable inventory bases.")
    ap.add_argument("--base", action="append", choices=sorted(BASES), help="export only this base (repeatable)")
    ap.add_argument("--no-attachments", action="store_true", help="skip downloading photos/files")
    ap.add_argument("--out", type=Path, default=DEFAULT_OUT, help=f"output folder (default {DEFAULT_OUT})")
    ap.add_argument("--list", action="store_true", help="list configured bases and exit")
    args = ap.parse_args()

    if args.list:
        for k, v in BASES.items():
            print(f"{k:15} {v}")
        return

    api = Api(load_token())
    args.out.mkdir(parents=True, exist_ok=True)
    selected = args.base or list(BASES)
    started = datetime.now(timezone.utc)

    summary = {"started": started.isoformat(), "bases": {}}
    for b in selected:
        summary["bases"][b] = export_base(api, b, BASES[b], args.out, not args.no_attachments)

    summary["finished"] = datetime.now(timezone.utc).isoformat()
    tot_files = sum(t["attachments"]["files"] for b in summary["bases"].values() for t in b["tables"].values())
    tot_bytes = sum(t["attachments"]["bytes"] for b in summary["bases"].values() for t in b["tables"].values())
    tot_fail = sum(t["attachments"]["failed"] for b in summary["bases"].values() for t in b["tables"].values())
    tot_recs = sum(t["records"] for b in summary["bases"].values() for t in b["tables"].values())
    summary["totals"] = {"records": tot_recs, "files": tot_files, "bytes": tot_bytes, "failed": tot_fail}

    (args.out / "summary.json").write_text(json.dumps(summary, indent=2, ensure_ascii=False), encoding="utf-8")

    mins = (datetime.now(timezone.utc) - started).total_seconds() / 60
    print(f"\nDone in {mins:.1f} min: {tot_recs} records, {tot_files} files, "
          f"{tot_bytes / 1e9:.2f} GB, {tot_fail} failed.")
    print(f"Output: {args.out}")
    if tot_fail:
        print("Some downloads failed — re-run the same command to retry just those "
              "(see 'failures' in summary.json).")
        sys.exit(1)


if __name__ == "__main__":
    main()
