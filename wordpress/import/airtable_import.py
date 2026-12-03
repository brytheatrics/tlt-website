"""
Import the Airtable export (archive/airtable/, made by airtable_export.py) into
the tlt-inventory plugin's tables on the LOCAL Sites database, and make
web-sized copies of every photo.

Re-running refreshes imported rows (matched on airtable_id), so it's safe to
tweak inv_value_map.csv and run again. Items people have touched in the app
(edited, verified, seen, photographed, removed) are left alone, and items
deleted in the app are not brought back. --reset refuses to run once any app
change exists.

Prereqs:
  - Local Sites "tlt" running (MySQL on 127.0.0.1:10005)
  - tlt-inventory plugin activated once (creates tables + photo secret)

Usage (from repo root):
    python wordpress/import/airtable_import.py              # everything
    python wordpress/import/airtable_import.py --no-photos  # data only (fast)
    python wordpress/import/airtable_import.py --reset      # wipe tlt_inv_* data first

What goes where — see _planning/INVENTORY_PLAN.md §3/§6.
"""

import argparse
import csv
import hashlib
import json
import re
import sys
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from fractions import Fraction
from pathlib import Path

import pymysql
from PIL import Image, ImageOps

REPO = Path(__file__).resolve().parents[2]
EXPORT = REPO / "archive" / "airtable"
VALUE_MAP = Path(__file__).with_name("inv_value_map.csv")
# Hand-checked corrections for measurements entered with the wrong unit in Airtable.
DIM_FIXES = Path(__file__).with_name("inv_dim_fixes.csv")
# Second cleanup pass (Blake-approved): moves, renames, merges, drops, group themes.
CLEANUP2 = Path(__file__).with_name("inv_cleanup_pass2.csv")
UPLOADS = Path(r"C:\Users\blake\Local Sites\tlt\app\public\wp-content\uploads")
DB = dict(host="127.0.0.1", port=10005, user="root", password="root", database="local", charset="utf8mb4")
P = "wp_tlt_inv_"

WEB_MAX, WEB_Q = 1600, 82
THUMB_MAX, THUMB_Q = 400, 72

Image.MAX_IMAGE_PIXELS = 200_000_000  # phone photos are big but not hostile


# --------------------------------------------------------------------------- #
# Export reading
# --------------------------------------------------------------------------- #

def slug(s):
    return re.sub(r"[^a-z0-9]+", "-", s.lower()).strip("-")


class Base:
    """One exported base: field-name access to records keyed by field id."""

    def __init__(self, name):
        self.dir = EXPORT / name
        self.schema = json.loads((self.dir / "schema.json").read_text(encoding="utf-8"))
        self.tables = {t["name"]: t for t in self.schema["tables"]}
        self.att = {}
        mf = self.dir / "attachments.jsonl"
        if mf.exists():
            for line in mf.open(encoding="utf-8"):
                m = json.loads(line)
                self.att[m["attachment_id"]] = m

    def records(self, table):
        t = self.tables.get(table)
        if not t:
            return []
        name_of = {f["id"]: f["name"] for f in t["fields"]}
        out = []
        path = self.dir / f"{slug(table)}.jsonl"
        for line in path.open(encoding="utf-8"):
            r = json.loads(line)
            out.append({"id": r["id"], "created": r.get("createdTime"),
                        "f": {name_of.get(k, k): v for k, v in r.get("fields", {}).items()}})
        return out


def bc(v):
    """Barcode cell {'text': ...} → str."""
    if isinstance(v, dict):
        return (v.get("text") or "").strip()
    return (v or "").strip() if isinstance(v, str) else ""


def plain(md):
    """Airtable rich text (markdown) → plain text."""
    if not md:
        return None
    s = re.sub(r"\*\*(.+?)\*\*", r"\1", md)
    s = re.sub(r"(?<!\w)_(.+?)_(?!\w)", r"\1", s)
    s = s.replace("\\", "")
    return s.strip() or None


def iso_dt(s):
    if not s:
        return None
    return datetime.fromisoformat(s.replace("Z", "+00:00")).strftime("%Y-%m-%d %H:%M:%S")


# --------------------------------------------------------------------------- #
# Value cleanup
# --------------------------------------------------------------------------- #

FIELD_KEY = {"Color": "color", "Sub type": "kind", "Theme": "theme", "Material": "material"}


def load_cleanup2():
    """{(type, value): [(action, new_value), ...]} for approved rows."""
    out = {}
    if CLEANUP2.exists():
        with CLEANUP2.open(encoding="utf-8-sig", newline="") as f:
            for r in csv.DictReader(f):
                if (r["approve (Y/N)"] or "").strip().upper() != "Y":
                    continue
                key = (FIELD_KEY.get(r["field"].strip(), r["field"].strip().lower()), r["current value"])
                out.setdefault(key, []).append((r["action"].strip(), r["new value"].strip()))
    return out


def apply_cleanup2(tags, rules):
    out = []
    for t in tags:
        acts = rules.get((t["t"], t["v"]), [])
        keep = {"t": t["t"], "v": t["v"]}
        for act, new in acts:
            if act == "drop":
                keep = None
            elif act == "move to Material" and keep:
                keep = {"t": "material", "v": new}
            elif act in ("rename", "merge into") and keep:
                keep = {"t": keep["t"], "v": new}
            elif act == "also add Theme":
                out.append({"t": "theme", "v": new})
        if keep:
            out.append(keep)
    seen, uniq = set(), []
    for t in out:
        k = (t["t"], t["v"].lower())
        if k not in seen:
            seen.add(k)
            uniq.append(t)
    return uniq


def cleanup2_aliases(rules):
    """Old name -> current name, so searching an old term still finds items."""
    al = {}
    for (t, old), acts in rules.items():
        for act, new in acts:
            # Sub type renames fixed wrong data ("Vanity" on a music box) — not real synonyms.
            if t == "kind":
                continue
            if act in ("rename", "merge into", "move to Material") and new and new.lower() != old.lower():
                al[old.lower()] = new
    return al


def load_dim_fixes():
    """{airtable_id: {axis: (inches or None, note)}}"""
    out = {}
    if DIM_FIXES.exists():
        with DIM_FIXES.open(encoding="utf-8-sig", newline="") as f:
            for r in csv.DictReader(f):
                val = float(r["inches"]) if r["inches"].strip() else None
                out.setdefault(r["airtable_id"], {})[r["axis"].strip().lower()] = (val, r["note"].strip())
    return out


def load_value_map():
    vm = {}
    with VALUE_MAP.open(encoding="utf-8-sig", newline="") as f:
        for r in csv.DictReader(f):
            vm[(r["field"].strip(), r["airtable_value"])] = (r["action"].strip(), r["new_value"].strip())
    return vm


DIM_RE = re.compile(r"^\s*(\d+(?:/\d+)?)\s*(['\"])\s*$")


def dim_inches(parts):
    """['1\\'', '5"', '3/4"'] → Fraction inches (Airtable stored them as addends)."""
    total = Fraction(0)
    for p in parts or []:
        m = DIM_RE.match(p)
        if not m:
            continue
        n = Fraction(m.group(1))
        total += n * 12 if m.group(2) == "'" else n
    return total


def fmt_inches(x):
    if not x:
        return None
    ft, rem = divmod(x, 12)
    whole = int(rem)
    frac = rem - whole
    inch = (f"{whole}" if whole else "") + (f"{'-' if whole else ''}{frac.numerator}/{frac.denominator}" if frac else "")
    s = (f"{int(ft)}'" if ft else "") + (f" {inch}\"" if inch and ft else (f"{inch}\"" if inch else ""))
    return s.strip()


def dimensions(f):
    parts = []
    for lab, key in (("L", "Length"), ("W", "Width"), ("H", "Height")):
        v = fmt_inches(dim_inches(f.get(key)))
        if v:
            parts.append(f"{lab} {v}")
    return " × ".join(parts) or None


TYPE_TO_CAT = {"Prop": "prop", "Costume": "costume", "Scenic": "scenic", "Audio": "audio",
               "Lighting": "lighting", "Assets": "asset"}
TAG_ACTIONS = {"kind", "theme", "era", "material", "color"}


# --------------------------------------------------------------------------- #
# Photos
# --------------------------------------------------------------------------- #

class Photos:
    def __init__(self, secret, enabled):
        self.secret = secret
        self.dir = UPLOADS / "tlt-inventory" / secret
        self.dir.mkdir(parents=True, exist_ok=True)
        self.enabled = enabled
        self.pool = ThreadPoolExecutor(max_workers=4)
        self.jobs = []
        self.errors = []

    def names(self, att_id):
        h = hashlib.sha256(f"{self.secret}:{att_id}".encode()).hexdigest()[:24]
        return f"{h}.jpg", f"{h}_t.jpg"

    def queue(self, src: Path, att_id):
        web, thumb = self.names(att_id)
        if self.enabled and not ((self.dir / web).exists() and (self.dir / thumb).exists()):
            self.jobs.append(self.pool.submit(self._resize, src, web, thumb))
        return web, thumb

    def _resize(self, src, web, thumb):
        try:
            with Image.open(src) as im:
                im = ImageOps.exif_transpose(im)
                if im.mode not in ("RGB", "L"):
                    bg = Image.new("RGB", im.size, (255, 255, 255))
                    bg.paste(im.convert("RGBA"), mask=im.convert("RGBA").split()[-1])
                    im = bg
                for name, mx, q in ((web, WEB_MAX, WEB_Q), (thumb, THUMB_MAX, THUMB_Q)):
                    c = im.copy()
                    c.thumbnail((mx, mx), Image.LANCZOS)
                    c.convert("RGB").save(self.dir / name, "JPEG", quality=q, optimize=True, progressive=True)
        except Exception as e:  # noqa: BLE001
            self.errors.append(f"{src.name}: {e}")

    def size_of(self, web):
        try:
            with Image.open(self.dir / web) as im:
                return im.size
        except Exception:  # noqa: BLE001
            return (None, None)

    def wait(self):
        for i, j in enumerate(self.jobs, 1):
            j.result()
            if i % 250 == 0:
                print(f"    resized {i}/{len(self.jobs)}")
        self.pool.shutdown()


# --------------------------------------------------------------------------- #
# Import
# --------------------------------------------------------------------------- #

# An item with any sign of use in the app belongs to the app, not to the import.
TOUCHED = f"""(COALESCE(updated_by,'') <> 'Airtable import' OR verified_at IS NOT NULL
               OR last_seen_at IS NOT NULL OR status <> 'available'
               OR id IN (SELECT item_id FROM {P}log WHERE item_id IS NOT NULL))"""


def app_changes(cur):
    """What --reset would destroy: {description: count}, only non-zero entries."""
    checks = {
        "items changed in the app": f"SELECT COUNT(*) FROM {P}items WHERE airtable_id IS NOT NULL AND {TOUCHED}",
        "items added in the app": f"SELECT COUNT(*) FROM {P}items WHERE airtable_id IS NULL",
        "items deleted in the app": f"SELECT COUNT(*) FROM {P}tombstones",
        "history entries": f"SELECT COUNT(*) FROM {P}log",
        "shelf checks": f"SELECT COUNT(*) FROM {P}audits",
    }
    out = {}
    for what, sql in checks.items():
        cur.execute(sql)
        n = cur.fetchone()[0]
        if n:
            out[what] = n
    return out


class Importer:
    def __init__(self, cx, photos, vm):
        self.cx = cx
        self.cur = cx.cursor()
        self.ph = photos
        self.vm = vm
        self.dim_fixes = load_dim_fixes()
        self.cleanup2 = load_cleanup2()
        self.loc = {}          # airtable loc rec id -> our id
        self.item = {}         # airtable item rec id -> our id
        self.unmapped = {}     # (field, value) -> count
        self.label_clash = []
        self.photo_rows = []   # (item_id, sort, web, thumb, att_id)
        # FOR UPDATE: nobody can edit an item between this check and the commit.
        self.protected = dict(self.q(f"""SELECT airtable_id, id FROM {P}items
                                         WHERE airtable_id IS NOT NULL AND {TOUCHED} FOR UPDATE""").fetchall())
        self.deleted = {r[0] for r in self.q(f"SELECT airtable_id FROM {P}tombstones").fetchall()}
        self.kept = 0
        self.not_revived = 0

    def skip(self, rec_id):
        """True if the app owns this record now (changed there, or deleted there)."""
        if rec_id in self.deleted:
            self.not_revived += 1
            return True
        if rec_id in self.protected:
            self.item[rec_id] = self.protected[rec_id]   # old checkouts still link to it
            self.kept += 1
            return True
        return False

    def q(self, sql, args=None):
        self.cur.execute(sql, args)
        return self.cur

    def upsert(self, table, row, key="airtable_id"):
        cols = list(row)
        # id=LAST_INSERT_ID(id) makes lastrowid return the existing id on the UPDATE path too.
        sql = (f"INSERT INTO {P}{table} ({','.join(cols)}) VALUES ({','.join(['%s'] * len(cols))}) "
               f"ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id), "
               f"{','.join(f'{c}=VALUES({c})' for c in cols if c != key)}")
        self.q(sql, [row[c] for c in cols])
        return self.cur.lastrowid

    def label(self, code, item_id=None, location_id=None):
        code = (code or "").strip()
        if not code:
            return
        code = code[:100]
        hit = self.q(f"SELECT item_id, location_id FROM {P}labels WHERE code=%s", (code,)).fetchone()
        # A label already pointing at something else is a real clash; an unassigned one can be claimed.
        if hit and (hit[0] or hit[1]) and (hit[0] != item_id or hit[1] != location_id):
            self.label_clash.append(code)
            # Keep every owner of a shared barcode so the scanner can ask which one it is.
            self.q(f"INSERT IGNORE INTO {P}label_shares (code,item_id,location_id) VALUES (%s,%s,%s)",
                   (code, item_id or 0, location_id or 0))
            return
        self.q(f"""INSERT INTO {P}labels (code,item_id,location_id,medium,status,legacy,assigned_at)
                   VALUES (%s,%s,%s,'legacy_barcode',%s,1,NOW())
                   ON DUPLICATE KEY UPDATE item_id=VALUES(item_id), location_id=VALUES(location_id), status=VALUES(status)""",
               (code, item_id, location_id, "active" if (item_id or location_id) else "unassigned"))

    def dim(self, rec_id, axis, parts):
        fx = self.dim_fixes.get(rec_id, {}).get(axis)
        if fx:
            return fx[0]
        return float(dim_inches(parts)) or None

    def notes_with_fixes(self, rec_id, notes):
        extra = [n for _, n in self.dim_fixes.get(rec_id, {}).values() if n]
        return "\n".join([x for x in [notes] + extra if x]) or None

    def map_value(self, field, value):
        hit = self.vm.get((field, value))
        if not hit:
            self.unmapped[(field, value)] = self.unmapped.get((field, value), 0) + 1
            return None
        return hit

    # ---- locations ------------------------------------------------------- #
    def locations(self, base, table, name_field, code_field=None):
        n = 0
        for r in base.records(table):
            f = r["f"]
            code = bc(f.get(code_field)) if code_field else ""
            name = (bc(f.get(name_field)) or code or "Unnamed").strip()
            lid = self.upsert("locations", {
                "airtable_id": r["id"], "name": name[:120],
                "shorthand": (f.get("Shorthand") or None),
                "description": (f.get("Location Description") or None),
            })
            self.loc[r["id"]] = lid
            self.label(code or name, location_id=lid)
            n += 1
        return n

    # ---- items ----------------------------------------------------------- #
    def product_item(self, base_name, r, force_category=None):
        if self.skip(r["id"]):
            return None
        f = r["f"]
        tags, extra = [], {}
        category = force_category or TYPE_TO_CAT.get(f.get("Type"), "prop")
        for v in f.get("Sub Type") or []:
            hit = self.map_value("Sub Type", v)
            if not hit:
                tags.append({"t": "kind", "v": v.strip()})
                continue
            act, new = hit
            if act == "category" and not force_category:
                category = new
            elif act in TAG_ACTIONS and new:
                tags.append({"t": act, "v": new})
        for v in f.get("Colors") or []:
            hit = self.map_value("Colors", v)
            if hit and hit[0] in TAG_ACTIONS and hit[1]:
                tags.append({"t": hit[0], "v": hit[1]})
        fits = []
        for v in f.get("Style") or []:
            hit = self.map_value("Style", v)
            if hit and hit[1]:
                fits.append(hit[1])
        cond = None
        if f.get("Item Condition"):
            hit = self.map_value("Item Condition", f["Item Condition"])
            cond = hit[1] if hit and hit[0] == "condition" else None
        # pass-2 cleanup also de-dupes, keeping order
        uniq = apply_cleanup2(tags, self.cleanup2)
        locs = f.get("Location") or []
        # Keep unmapped Airtable fields (old checkout plumbing etc.) so nothing is lost.
        mapped = {"Product ID", "Product Name", "Show on Rental", "Images", "Type", "Sub Type", "Colors",
                  "Style", "Costume Size", "Show Specific", "Location", "Quantity", "Item Condition",
                  "Length", "Height", "Width", "NOTES:", "Rental Price", "Replacement Cost"}
        extra = {k: v for k, v in f.items() if k not in mapped}
        if len(locs) > 1:
            extra["_other_locations"] = [self.loc.get(x) for x in locs[1:]]
        item_id = self.upsert("items", {
            "airtable_id": r["id"], "source_base": base_name,
            "name": (f.get("Product Name") or bc(f.get("Product ID")) or "Unnamed item").strip()[:255],
            "category": category,
            "tags": json.dumps(uniq, ensure_ascii=False),
            "notes": self.notes_with_fixes(r["id"], plain(f.get("NOTES:"))),
            "qty": int(f.get("Quantity") or 1),
            "item_condition": cond,
            "sizes": ", ".join(f.get("Costume Size") or []) or None,
            "fit": ", ".join(fits) or None,
            "dimensions": dimensions(f),
            "length_in": self.dim(r["id"], "length", f.get("Length")),
            "width_in": self.dim(r["id"], "width", f.get("Width")),
            "height_in": self.dim(r["id"], "height", f.get("Height")),
            "location_id": self.loc.get(locs[0]) if locs else None,
            "public_rental": 1 if f.get("Show on Rental") else 0,
            "rental_price": f.get("Rental Price"),
            "replacement_cost": f.get("Replacement Cost"),
            "origin_show": f.get("Show Specific"),
            "status": "available",
            "verified_at": None, "verified_by": None,
            "extra": json.dumps(extra, ensure_ascii=False) if extra else None,
            "created_at": iso_dt(r["created"]), "created_by": "Airtable import",
            "updated_at": datetime.now().strftime("%Y-%m-%d %H:%M:%S"), "updated_by": "Airtable import",
        })
        self.item[r["id"]] = item_id
        self.label(bc(f.get("Product ID")), item_id=item_id)
        self.photos(base_name, item_id, f.get("Images"))
        return item_id

    def tool_item(self, r):
        if self.skip(r["id"]):
            return None
        f = r["f"]
        tags = []
        if f.get("Type"):
            tags.append({"t": "kind", "v": f["Type"]})
        locs = f.get("Location") or []
        mapped = {"Product ID", "Images", "Product Name", "Type", "Location", "Manufacturer", "Model #",
                  "Quantity", "Replacement Cost", "Barcode", "Notes", "Needs Attention",
                  "Attention Requested By", "Describe (attention needed)"}
        extra = {k: v for k, v in f.items() if k not in mapped}
        item_id = self.upsert("items", {
            "airtable_id": r["id"], "source_base": "scene-shop",
            # Product ID is a formula "Name - Manufacturer"; on blank rows it's just "-".
            "name": ((f.get("Product Name") or "").strip()
                     or (f.get("Product ID") or "").strip(" -")
                     or "Unnamed tool")[:255],
            "category": "tool",
            "tags": json.dumps(tags, ensure_ascii=False),
            "notes": (f.get("Notes") or None),
            "qty": int(f.get("Quantity") or 1),
            "location_id": self.loc.get(locs[0]) if locs else None,
            "replacement_cost": f.get("Replacement Cost"),
            "manufacturer": ", ".join(f.get("Manufacturer") or []) or None,
            "model_no": f.get("Model #") or None,
            "status": "available",
            "verified_at": None, "verified_by": None,
            "extra": json.dumps(extra, ensure_ascii=False) if extra else None,
            "created_at": iso_dt(r["created"]), "created_by": "Airtable import",
            "updated_at": datetime.now().strftime("%Y-%m-%d %H:%M:%S"), "updated_by": "Airtable import",
        })
        self.item[r["id"]] = item_id
        self.label(bc(f.get("Barcode")), item_id=item_id)
        self.photos("scene-shop", item_id, f.get("Images"))
        if f.get("Needs Attention"):
            self.q(f"DELETE FROM {P}issues WHERE item_id=%s AND reported_by LIKE 'Airtable%%'", (item_id,))
            who = ", ".join(f.get("Attention Requested By") or [])
            self.q(f"INSERT INTO {P}issues (item_id,kind,note,reported_by) VALUES (%s,'needs_repair',%s,%s)",
                   (item_id, f.get("Describe (attention needed)") or "Flagged in Airtable",
                    f"Airtable ({who})" if who else "Airtable"))
        return item_id

    def photos(self, base_name, item_id, atts):
        base = self.bases[base_name]
        for i, a in enumerate(atts or []):
            m = base.att.get(a.get("id"))
            if not m or m.get("status") == "failed":
                continue
            src = EXPORT / m["path"]
            if not src.exists():
                continue
            web, thumb = self.ph.queue(src, a["id"])
            self.photo_rows.append((item_id, i, web, thumb, a["id"]))

    def flush_photos(self):
        for item_id, sort, web, thumb, att_id in self.photo_rows:
            w, h = self.ph.size_of(web)
            self.q(f"""INSERT INTO {P}photos (item_id,sort,file_web,file_thumb,width,height,airtable_att_id)
                       VALUES (%s,%s,%s,%s,%s,%s,%s)
                       ON DUPLICATE KEY UPDATE item_id=VALUES(item_id), sort=VALUES(sort),
                         file_web=VALUES(file_web), file_thumb=VALUES(file_thumb),
                         width=VALUES(width), height=VALUES(height)""",
                   (item_id, sort, web, thumb, w, h, att_id))

    # ---- history --------------------------------------------------------- #
    def show_id_for(self, title):
        if not title:
            return None
        row = self.q("""SELECT ID FROM wp_posts WHERE post_type='tlt_show' AND post_status='publish'
                        AND (post_title=%s OR post_title LIKE %s) ORDER BY post_date DESC LIMIT 1""",
                     (title, f"%{title}%")).fetchone()
        return row[0] if row else None

    def loans(self, base):
        parties = {}
        for r in base.records("Rental Contacts"):
            f = r["f"]
            addr = ", ".join(x.strip() for x in (f.get("Street Address"), f.get("City"), f.get("State"),
                                                plain(f.get("Zipcode")) if isinstance(f.get("Zipcode"), str) else None) if x)
            parties[r["id"]] = self.upsert("parties", {
                "airtable_id": r["id"], "name": (f.get("Name") or "Unknown").strip()[:120],
                "org": (f.get("Organization") or "").strip() or None, "phone": f.get("Phone"),
                "email": f.get("Email"), "address": addr or None, "notes": plain(f.get("Notes")),
            })
        n = 0
        for kind, table in (("show", "INTERNAL CHECKOUT"), ("rental", "Rental Check Out")):
            for r in base.records(table):
                f = r["f"]
                links = set()
                for k in ("Items", "Scan Barcode", "Product Inventory"):
                    v = f.get(k)
                    if isinstance(v, list):
                        links.update(v)
                items = [self.item[x] for x in links if x in self.item]
                returned = bool(f.get("INTERNAL CHECK IN") or f.get("Check In") or f.get("AUTO Check In"))
                show = f.get("Show") if kind == "show" else None
                loan_id = self.upsert("loans", {
                    "airtable_id": r["id"], "type": kind, "status": "closed",
                    "party_id": parties.get((f.get("Renter") or [None])[0]) if kind == "rental" else None,
                    "show_id": self.show_id_for(show),
                    "person": f.get("Person") or f.get("Checked Out By"),
                    "out_at": iso_dt(r["created"]), "out_by": f.get("Checked Out By") or f.get("Person"),
                    "due_at": f.get("Due Back"),
                    "closed_at": iso_dt(r["created"]),
                    "notes": "; ".join(x for x in (
                        f"Imported from Airtable{'' if returned else ' — return was never recorded'}",
                        f"Show: {show}" if show else None,
                        plain(f.get("NOTES:")), plain(f.get("Proposed alterations"))) if x),
                })
                self.q(f"DELETE FROM {P}loan_items WHERE loan_id=%s", (loan_id,))
                for it in items:
                    self.q(f"INSERT INTO {P}loan_items (loan_id,item_id,returned_at,notes) VALUES (%s,%s,%s,%s)",
                           (loan_id, it, iso_dt(r["created"]) if returned else None, None))
                n += 1
        return len(parties), n

    # ---- concessions / misc ---------------------------------------------- #
    def concessions(self, base):
        sup = {}
        for r in base.records("Suppliers"):
            f = r["f"]
            sup[r["id"]] = self.upsert("con_suppliers", {
                "airtable_id": r["id"], "name": (f.get("Name") or "Unknown").strip()[:120],
                "location": f.get("Location"), "phone": f.get("Phone Number"), "notes": f.get("Notes"),
            })
        n = 0
        for r in base.records("Inventory List"):
            f = r["f"]
            photo = None
            for a in f.get("Pictures") or []:
                m = base.att.get(a.get("id"))
                if m and (EXPORT / m["path"]).exists():
                    photo, _ = self.ph.queue(EXPORT / m["path"], a["id"])
                    break
            s = (f.get("Suppliers") or [None])[0]
            self.upsert("con_products", {
                "airtable_id": r["id"], "name": (f.get("Items") or "Unnamed").strip()[:190],
                "photo_path": photo, "unit": f.get("Unit"),
                "on_hand": f.get("Quantity in stock"), "par_level": f.get("Needed per Weekend"),
                "purchase_price": f.get("Purchase Price"), "unit_price": f.get("Unit Price"),
                "supplier_id": sup.get(s), "notes": f.get("Notes"),
                "updated_at": iso_dt(f.get("Last Modified")) or datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
                "updated_by": "Airtable import",
            })
            n += 1
        return len(sup), n

    def shop_shopping_list(self, base):
        n = 0
        for r in base.records("Shopping List"):
            f = r["f"]
            st = {"Done": "done", "Ordered": "ordered"}.get(f.get("Status"), "needed")
            self.upsert("shopping_list", {
                "airtable_id": r["id"], "module": "shop", "item": (f.get("Item Needed") or "").strip()[:255],
                "qty": f.get("Quantity"), "requested_by": f.get("Requested by"), "status": st,
            })
            n += 1
        return n

    def free_barcodes(self, base):
        n = 0
        for r in base.records("Free Barcodes"):
            code = (r["f"].get("Barcode Number") or "").strip()
            if code and not self.q(f"SELECT 1 FROM {P}labels WHERE code=%s", (code,)).fetchone():
                self.label(code)  # unassigned legacy label
                n += 1
        return n


def main():
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    ap = argparse.ArgumentParser()
    ap.add_argument("--no-photos", action="store_true", help="skip resizing (photo rows still point at expected files)")
    ap.add_argument("--reset", action="store_true", help="delete all imported tlt_inv data first")
    args = ap.parse_args()

    if not EXPORT.exists():
        sys.exit(f"No export at {EXPORT}. Run airtable_export.py first.")
    try:
        cx = pymysql.connect(**DB, autocommit=False)
    except pymysql.err.OperationalError:
        sys.exit("Can't reach Local's MySQL on 127.0.0.1:10005 — start the 'tlt' site in Local.")
    cur = cx.cursor()
    cur.execute("SELECT option_value FROM wp_options WHERE option_name='tlt_inv_photo_secret'")
    row = cur.fetchone()
    if not row:
        sys.exit("tlt-inventory tables/secret missing — activate the TLT Inventory plugin in wp-admin first.")
    secret = row[0]
    cur.execute(f"SHOW TABLES LIKE '{P}audits'")
    if not cur.fetchone():
        sys.exit("The plugin's tables are out of date: load any page on the site once, then run this again.")

    if args.reset:
        changes = app_changes(cur)
        if changes:
            sys.exit("--reset refused: it would erase work done in the app ("
                     + ", ".join(f"{n} {what}" for what, n in changes.items())
                     + "). Run without --reset; app changes are kept.")
        for t in ("photos", "labels", "label_shares", "locations", "items", "issues", "log", "loans", "loan_items", "parties",
                  "con_products", "con_suppliers", "shopping_list"):
            cur.execute(f"DELETE FROM {P}{t}")
        print("Reset: imported inventory tables cleared.")

    vm = load_value_map()
    photos = Photos(secret, enabled=not args.no_photos)
    im = Importer(cx, photos, vm)
    im.bases = {n: Base(n) for n in ("tlt-inventory", "tlt-furniture", "scene-shop", "concessions")}

    inv, furn, shop = im.bases["tlt-inventory"], im.bases["tlt-furniture"], im.bases["scene-shop"]
    print("Locations:", im.locations(inv, "Location", "Name", "Name"), "+",
          im.locations(shop, "Locations", "Name", "Barcode"), "shop")
    n = sum(1 for r in inv.records("Product Inventory") if im.product_item("tlt-inventory", r))
    print("Items (main):", n)
    n = sum(1 for r in furn.records("Product Inventory") if im.product_item("tlt-furniture", r, "furniture"))
    print("Items (furniture base):", n)
    n = sum(1 for r in shop.records("Product Inventory") if im.tool_item(r))
    print("Tools (scene shop):", n)
    print(f"Left alone (changed in the app): {im.kept} | not brought back (deleted in the app): {im.not_revived}")
    print("Free barcodes -> unassigned labels:", im.free_barcodes(inv))
    print("Rental contacts / old checkouts:", im.loans(inv))
    print("Concession suppliers / products:", im.concessions(im.bases["concessions"]))
    print("Shop shopping list:", im.shop_shopping_list(shop))

    if photos.jobs:
        print(f"Resizing {len(photos.jobs)} photos…")
    photos.wait()
    im.flush_photos()
    # Old names → current names for search ("cheetah print" → Animal print).
    aliases = json.dumps(cleanup2_aliases(im.cleanup2), ensure_ascii=False)
    cur.execute("""INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('tlt_inv_aliases', %s, 'no')
                   ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)""", (aliases,))
    cx.commit()

    cur.execute(f"SELECT category, COUNT(*) FROM {P}items GROUP BY category ORDER BY 2 DESC")
    print("\nItems by category:", dict(cur.fetchall()))
    cur.execute(f"SELECT COUNT(*) FROM {P}photos")
    print("Photo rows:", cur.fetchone()[0], "| resize errors:", len(photos.errors))
    for e in photos.errors[:10]:
        print("   ", e)
    if im.label_clash:
        print(f"Legacy barcodes used by more than one record (scanner asks which): {len(im.label_clash)}",
              im.label_clash[:10])
    if im.unmapped:
        print(f"Values not in inv_value_map.csv (kept as kind tags): {len(im.unmapped)}",
              list(im.unmapped)[:10])


if __name__ == "__main__":
    main()
