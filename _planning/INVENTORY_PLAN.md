# Inventory System — Plan

Status: **design only, nothing built.** Written 2026-12-01.

Replace TLT's Airtable inventory with a Callboard-style app inside the WordPress site: a WP plugin + REST API + a single-file phone-first SPA. Goals, in Blake's words: something people will actually use on their phones, good search, good rental / borrow / internal-use (show) checkout, simpler labels than the current generated barcodes, and enough show-usage history that in 10 years we can see what's never used and purge it.

---

## 1. What's in Airtable today (inspected 2026-12-01, read-only)

The Airtable account has ~30 bases. The inventory-relevant ones:

| Base | Contents | Port? |
|---|---|---|
| **TLT INVENTORY** (`appyfZr2X9Kjr1Oov`) | The main inventory. **2,887 items**, **2,819 with photos** (98%). 175 locations. | **Yes — primary source** |
| TLT Furniture (`appaWD7qHYa6CakWu`) | Same schema as TLT INVENTORY, 17 items | Yes — merge in |
| Education INVENTORY (`appLl5H2cQaTMpFEQ`) | Same schema, **0 records** | No |
| Scene Shop Inventory (`appTodTbgK0a0QvxV`) | 52 shop tools (sanders etc.) with manufacturer, model #, replacement cost, "Needs Attention" flag + who/what, its own Check Out / Check In tables, and a Shopping List table. Records date back to 2017. | **Yes — in scope** (tool checkout + loss/damage/theft tracking) |
| Concession Inventory (`app5k0riBjuvXHtMe`) | **179 consumables** (Hot Pockets, Oreos…): quantity in stock, needed per weekend, unit, purchase/unit price, Suppliers table. **Still in use**: last edited Jan 2026. | **Yes — separate module** (stock levels, not checkout) |
| TLT Lost & Found (`app2qHlg37tJVMUNA`) | Fields for date found, item, pictures, claimed by, date claimed, description — but the export showed all **174 rows are empty** (no data in any field). | **Yes — separate module**, starts fresh (nothing to import) |
| CheckMeOut (`app6gqao5TysWunnB`) | Tiny generic who-has-what tracker | No |
| Script & Score Inventory (`appZI94LbEdhpOpak`) | Copy of the TLT INVENTORY schema; **1 blank record** — effectively empty | **Yes — as a new category**, so people can start adding scripts/scores (nothing to import) |
| ~20 "<Show> Scenic" bases + Scenic Template | Per-show scenic build tracking | Out of scope |

### TLT INVENTORY breakdown

- **By Type:** Prop 2,382 · Costume 348 · Scenic 140 · Assets 5 · Lighting 2 · Audio 2 · blank 8.
- Item records created from 2021 on.
- **Checkout tables are nearly empty** — this confirms nobody used them:
  - Internal (show) checkout: **10 records total**, last one Dec 2023.
  - Rental checkout: **13 records total**, last due date May 2023.
  - Rental Contacts table exists (name, org, phone, email, address).
- **Free Barcodes** table: pre-generated barcode numbers handed out on request — the current label workflow. Item IDs look like `TLT02630`; location barcodes look like `PROPS-15-C`.

### Item fields (Product Inventory table)

| Airtable field | Type | Notes for the port |
|---|---|---|
| Product ID | barcode | → legacy label |
| Product Name | text | → `name` |
| Show on Rental | checkbox | → `rentable` |
| Images | attachments | → photos (download during export) |
| Type | single select (6) | → `category` |
| Sub Type | multi select (~160 values) | **Messy grab-bag** — mixes eras (1920s, 1960's, 1960), object kinds (Chair, Teapot), garment kinds (Dress, Suit), material (Wicker, Ceramic), plus typos/dupes (`Patrotic`/`Patriotic`, two `Sewing machine`, a stray `TLT02630`). Split on import — see §6. |
| Costume Size | multi select | Mixed systems: S/M/L, dress sizes, neck sizes, hat sizes, waist×inseam |
| Colors, Style | multi select | → tags |
| Show Specific | single select | Built for a specific show (Seussical, Wizard of Oz…) → `origin_show` |
| Location | link → Location | → `location_id` |
| Quantity | number | → `qty` |
| Item Condition | single select | Good / Very good / New / Slightly distressed / Damaged / Bad / `V` (junk value) |
| Length / Height / Width | multi select (!) | Dimensions stored as select options — normalize to text |
| Rental Price, Replacement Cost | currency | → `rental_price`, `replacement_cost` |
| NOTES: | rich text | → `notes` (markdown → plain) |
| ~10 lookup / "copy" / "Field 10" / "Field 16" fields | links, lookups | Leftover plumbing from checkout experiments — **don't port** |

**Location table:** `Name` (barcode, e.g. `PROPS-15-C`), Shorthand (bay codes like A-1, C2B, CRR4, SC1, AV), Product Types, Description. 175 rows.

---

## 2. Can it move to the website? Yes.

- **Records:** about 3,000 items is small for MySQL.
- **Photos:** these are the real storage cost. There are about 2,800 items with photos, maybe 3–6k images in total; the export will give the exact count. Resized to 1600px long edge (WebP/JPEG, about 200 KB each), that's **roughly 1 GB**, which fits on the Cloudways Micro box. Full-resolution originals go to the archive in Drive / TLT-SERVER, not the web server.
- **Privacy:** inventory isn't public. No WP post types (so no sitemap or search exposure), the app is `noindex`, and photos are served through the plugin or from a non-guessable path, not browsable `/uploads/`.
- **Lost in the port:** only Airtable formulas, lookups and the dead checkout plumbing. All the real data comes over.

---

## 3. Getting the data out

Nobody has been maintaining Airtable, so this is a **one-time export**: no nightly mirror and no two-way sync.

**Script:** `wordpress/import/airtable_export.py` (Python, same style as the other import scripts)
1. Uses the Airtable REST API with a **read-only Personal Access Token** that Blake creates. Scopes: `data.records:read` and `schema.bases:read`, limited to TLT INVENTORY, TLT Furniture, Scene Shop Inventory, Concession Inventory and TLT Lost & Found (Script & Score is empty — nothing to export). Keep the token out of the repo, in the same kind of place as `deploy/cloudways.json`.
2. Pulls the schema to `schema.json`, then every record from every table to one `.jsonl` file per table (100 records per request, under Airtable's limit of 5 requests per second).
3. **Downloads every attachment while the script runs.** Airtable attachment URLs expire after about 2 hours. Files go to `archive/airtable/<base>/attachments/<recordId>/<attId>_<filename>`.
4. Writes a summary: counts per table, photo count and total size, and any failed downloads.

`archive/airtable/` is the permanent raw backup. It goes in `.gitignore` like `archive/reviews/`, and a copy goes to Drive.

**Import:** `wordpress/import/airtable_import.py` maps the dump into the new tables on Local Sites MySQL (`127.0.0.1:10005`). It resizes photos into uploads and ships to Cloudways the usual way. It's idempotent, keyed on `airtable_id`, so it can be re-run while we adjust the mapping.

---

## 4. Workflow design

### Three modules, one app
One plugin, one app at `/inventory/`, one login, one photo and label system, but the three data shapes are different, so each gets its own tables and screens rather than being forced into one items table:

| Module | What it is | Core action |
|---|---|---|
| **Inventory** | Props, costumes, scenic, furniture, lighting/audio, **Scene Shop tools and Scripts & Scores** | Checkout / return (rental, borrow, show use, tool) |
| **Concessions** | Consumable stock | Count stock → restock list |
| **Lost & Found** | Things left in the building | Log found → claim or donate |

The bottom nav on the phone has Inventory · Concessions · Lost & Found · Scan. People only see the modules their role allows (e.g. house managers get Concessions + Lost & Found).

### Scene Shop tools (inside Inventory)
- Tools are items with `category = tool`, plus tool fields: manufacturer, model #, serial #, purchase date, replacement cost.
- **Tool checkout** is a 4th loan type: a person (staff or volunteer), short due ("end of day" by default), scan out and scan in. The shop board shows **who has what right now**.
- **Report a problem** on any tool: broken / needs repair / missing / stolen, with a note and photo. This replaces Airtable's "Needs Attention" fields. It opens an issue that shows on a **Needs Attention** list until someone resolves it (repaired / replaced / written off).
- **Missing/stolen trail:** every tool has a "last seen" (last scan, checkout or audit). Items not returned or not seen in N days get flagged. Written-off tools keep their replacement cost for the insurance or police report.
- The Scene Shop **Shopping List** table carries over as a simple shared "needs to buy" list, shared with the Concessions restock list.

### Scripts & scores (inside Inventory)
- Category `script`: title, author/composer, publisher, kind (script, vocal score, piano-conductor, libretto, band parts), copy count, linked show, location (library shelf).
- **TLT-owned materials only.** Books rented from licensors are not tracked here (decided 2026-12-01).
- **Checking out to cast/crew:** a show-use loan with a person per line (`loan_items.person`), so "who still has script #7" works at closing. Numbered copies can each get their own label if wanted; otherwise one label per set.
- Starts empty. Nothing to import; people add titles as they handle them.

### Concessions
- One row per product: name, photo, unit, **on hand**, **par level** (Airtable's "needed per weekend"), purchase price, unit price, supplier, notes.
- **Count mode:** a quick phone list, tapping +/− or typing counts, done at the end of each weekend. Counts are logged for history, but there are **no usage charts or analytics in v1** (cut 2026-12-01).
- **Restock list** generated automatically from anything below par, grouped by supplier. Copy or share it as text for whoever shops.
- No per-item labels (you don't QR-tag Oreos). Optionally one QR on each shelf/bin that opens that section's count list.
- **Users:** support staff and the office manager do counts and manage products.

### Concessions requests ("we're out of Diet Coke") — replaces the whiteboard
Today: a house manager writes it on the concessions whiteboard, and the office manager only sees it after coming in, then has to go back out to buy it.

- **A QR code posted where the whiteboard is** (and a button in the app) opens a one-screen **Request** form:
  - Tap a product from the concessions list (the most-requested ones at the top), or type anything ("napkins", "ice").
  - **Low** or **Out**.
  - **When needed:** *before tonight's performance* / *this week* / *next restock*. If there's a performance today (from the show calendar), "before tonight" is preselected.
  - Optional note or photo.
  - Takes under 15 seconds; the house manager doesn't need to know any product names.
- **The office manager is notified immediately**, by **email**, with the subject flagged when urgent ("⚠ Needed TONIGHT: Diet Coke — Out"). The email has one-tap **Got it** / **Bought** buttons (signed links, no sign-in needed).
  - Sent with Callboard's existing **Resend** mailer (`tlt_cb_send_mail()`, key in wp-config), so this does **not** wait on WordPress SMTP setup.
  - **Decided 2026-12-01: email only for v1.** All notifications go through one `tlt_inv_notify()` function so other channels can be added without touching the request code. Options if the office manager asks for more:
    - **Google Chat space webhook:** free with TLT's Workspace, sends a push notification on the phone. Try this first.
    - **Real SMS via Twilio:** roughly $20 one-time for US business-texting (10DLC) registration, about $3–5/month, under 1¢ per text, so about $50–60/year at this volume, plus 1–2 weeks for approval. Ask Twilio about nonprofit pricing.
    - Avoid free email-to-SMS carrier gateways: AT&T has shut its gateway down, and the others are unreliable.
- **Notifications go to the office manager only** (decided 2026-12-01). **Any staff member who opens Concessions sees the same open requests** at the top of the screen, so whoever is in the building can grab it.
- **Request board** in the Concessions module: open requests grouped by urgency, with status **Requested → Got it → Bought → Stocked**. The house manager can see that it's handled instead of wondering if anyone saw it.
- Requests feed the restock list, and marking one **Stocked** can optionally update on-hand. Repeated "Out" requests for the same product flag that its par level is too low.
- The same pattern could later cover other "the building needs X" requests (bathroom supplies, lobby). Concessions only for v1.

### Lost & Found
- **Log found:** photo, what, where found, date (defaults to today), and who logged it. About 10 seconds on a phone.
- **Claim:** claimant name and contact, date, and who released it.
- **Hold period** (e.g. 60 days, configurable): after it, items show on a "Ready to donate/discard" list. Mark them in bulk with a disposition.
- Staff-only. No public Lost & Found page (cut 2026-12-01).

### Public rentals (later, but designed in now)
- **Not built in v1**, but the data model supports it from day one, so nothing has to be redone.
- Each item has an **`public_rental` checkbox** (from Airtable's "Show on Rental") to keep things off the public catalog. Default off. Tools, consumables and Lost & Found are never public.
- **Availability is by date range**, worked out from loans: an item is unavailable for any dates covered by an open or future loan.
- **Show use blocks rentals.** Pulling for a show (or a **future hold**, "reserve for *Urinetown*, Jan 10 – Mar 2") makes the item unavailable on the public catalog for those dates, automatically. This is why show checkout matters even if nobody loves it.
- When the public catalog ships: a page on the site (`/rentals/`) with photo grid and search over public-rentable available items, and a "request these items" form that creates a **pending rental** for staff to approve. No online payment.

### Migration = import + audit by use (decided 2026-12-01)
- Every imported item starts **Unverified**, but is **searchable and usable from day one**. The audit does **not** block launch: 2,887 items at about 20s each is 16+ hours of pure scanning, realistically 40+.
- **Audit by use:** any scan or touch verifies an item (show pull, rental, tool checkout, a lookup by someone standing next to it, an edit). Verification happens as a side effect of normal work.
- **Audit mode** on the phone for deliberate sweeps: walk a shelf, then scan or label each item and confirm it, fix it (name, photo, location), or mark it "not found." Scanning a **location** label first sets that location for every item scanned after it.
- **Audit nights:** volunteer events (pizza) with a live **leaderboard** of items verified tonight by person, plus a progress bar for the whole inventory (% verified).
- After 12–18 months, items still unverified go on a review list to retire. This turns the "delete this prop, add this prop" redo into something that happens gradually.

### AI photo tagging (trial before committing — decided 2026-12-01)
- **Idea:** send an item photo to Claude's image API, which suggests name, category, kind, era, colors, material and tags. The person confirms or edits. Used two ways: (a) **adding new items** (photo in, fields filled), and (b) a **one-time backfill** over the 2,819 Airtable photos, so every item gets consistent tags and search finds things nobody typed ("brass candlestick", "Victorian parlor").
- **Trial first:** run it on about 50 imported items across props, costumes and scenic, and show the suggestions next to the current Airtable data. Blake decides from the results whether to integrate.
- Cost to confirm at trial time: roughly tens of dollars for the backfill, pennies per new item. Needs an Anthropic API key stored like the other credentials (outside the repo).
- If adopted: suggestions are stored as `ai_suggested` until a person confirms them, and never overwrite human-entered fields.

### Labels: QR codes that link to the item
- Each label carries a **QR code encoding a short URL**, `tacomalittletheatre.com/i/7K3F9`, plus the **same code printed as text** under it.
  - The phone's built-in camera opens the item page directly, so nobody installs anything.
  - Short URL → low-density QR → still scans when printed small.
  - The text code works for typing into search when a label is damaged.
  - Codes are 5 characters from an unambiguous alphabet (no 0/O, 1/I/L): about 20M combinations.
- **Labels are separate from items**, so adding, removing and replacing labels is easy:
  - Label states: `unassigned` → `active` → `void`.
  - **Pre-print rolls of blank labels.** Stick one on a new thing and scan it. The app sees an unassigned label, asks "New item?", you take a photo, type a name, pick a category, and save. About 20 seconds.
  - **Damaged label:** void it, stick on a new one and scan it; the item's history doesn't change.
  - **Multi-piece items** (a 3-piece costume, a set of 6 chairs): the schema allows several labels per item, but **v1 has no UI for it** (deferred 2026-12-01). One label per item until someone needs more.
  - **Retiring an item** voids its labels.
- **NFC tags for costumes** (decided 2026-12-01): QR labels on fabric fade and go through the wash, so costumes get **laundry-safe NFC tags** sewn into a seam (about $0.30–1 each). An iPhone or Android held against the tag opens the same `/i/<code>` page, with no camera and no app. The app writes the URL onto the tag, or the tag is bought pre-encoded. QR for props/scenic/furniture, NFC for costumes, same label record (`labels.medium ENUM(qr,nfc)`). In-app scan flows accept either.
- **Location labels** use the same system (`/l/<code>`). Scanning one shows everything on that shelf.
- **Old barcodes keep working.** `TLT0xxxx` and `PROPS-15-C` values import as `legacy` labels, and the in-app scanner reads 1D barcodes too, so re-labeling can be gradual.
- **Printer (revised 2026-12-02):** **Blake prefers a Wi-Fi direct thermal printer in the (dark, cool) prop room.** Pick: **Rollo Wireless X1040**, $279.99, no ribbon, lists 2" x 1" labels; with 2" x 1" *polypropylene* direct thermal labels, about $11 per 1,300. Not bought; driverless Windows printing is unproven for us. Keep the helper printer-independent. Longest-lasting alternative: thermal *transfer* with wired network and polyester labels (researched 2026-12-02: **TSC TE210**, about $336, Ethernet built in, accepts ZPL, 2-year printer warranty; alternative Zebra ZD421t Ethernet `ZD4A042-301E00EZ`, about $746. Labels: 2" x 1" white polyester, permanent, 1" core, about $19 per 1,375. Needs a **resin** ribbon with ink coated **outside**; confirm ribbon fit and label roll size with the seller). Direct thermal can fade with heat, light and rubbing, so labels near stage lights or windows may need reprinting. Costumes use NFC (above). **Label images must not hard-code a tape size** until the printer is chosen.
- **Print on demand, no printer setup on phones:** tapping Print adds a job to a queue on the website. A helper on an **always-on computer at the theatre** (Blake confirmed there is one, 2026-12-02; which one is TBD) polls the queue over HTTPS and sends jobs to the printer on the local network. Works from cell data and needs no inbound firewall ports. Jobs wait if the computer or printer is off, and the app shows printed / waiting.
- **Label content:** QR, item name, location, short code (about 2" x 1"). Single or batches ("print 50 blank labels"). Offer "Reprint label" when an item's location changes.

### Phone-first app
- **Offline scan queue** (decided 2026-12-01): scans and edits made with no signal are **saved on the phone and sent when signal returns**, never silently dropped. A small badge shows "3 waiting to sync." If the server rejects a queued action (e.g. the item was already checked out by someone else), it shows up for the person to resolve.
- **Search:** the full catalog (about 3k items, compact JSON, thumbnails loaded lazily) is cached on the phone, so search is instant as you type, tolerates typos, and **keeps working in storage areas with bad signal**. It covers name, notes, tags, era, color, size and location. Filters: category, era, size, color, location, status, rentable. Results show as a photo grid.
- **Item page:** photo carousel, location, status, condition, sizes and dimensions, rental price, and **full history** (rentals, borrows, edits).
- **"Appeared in"** (decided 2026-12-01): the item page lists every show it was used in ("*Arsenic and Old Lace* (2026), *Clue* (2024)"), linked to the `tlt_show` pages. It comes from show-use loans. It makes the purge report trustworthy and is a selling point for a future public rental catalog.
- **In-app scanner** for scan-many flows (audit, pulling for a show, check-in) with continuous scanning. Uses a bundled JS QR/barcode library, because iOS Safari has no built-in barcode reader for web pages.
- **Retire, don't delete:** retiring asks for a reason (sold / donated / trashed / lost / broken) and keeps the record. Hard delete is only for mistakes, such as a duplicate made a minute ago.

### Checkout: one engine, three types

| Type | Who | Extra fields |
|---|---|---|
| **Rental** | outside renter, paid | renter (party), fee per item + subtotal, deposit, due date, condition out/in, proposed alterations, optional agreement via OpenSign |
| **Borrow** | another theatre / partner, free | borrower (party), due date, condition out/in |
| **Show use** | TLT production | linked `tlt_show` post; no due date |

- **Designer pull lists** (decided 2026-12-01). This gives designers a reason to use show checkout:
  - A props/costume/set designer builds a **candidate list for a show** from their phone, while browsing search or walking the shelves ("add to *Urinetown* list").
  - Lists can be shared with the director and production team (read-only link or co-editors), with a comment per item ("too modern?") and swaps.
  - Adding to a list puts a **soft hold** on the item for the show's dates, so a rental or another show can see it's being considered.
  - **"Pull all"** turns the final list into the show-use loan in one tap. Anything not pulled is released.
  - Show history comes from a tool designers want to use, not from paperwork.
- **Pull for show (scan mode):** pick the show once, then scan, scan, scan. Each scan adds a line. No forms per item. Most likely this per-item friction is why internal checkout got 10 uses.
- **Check-in / strike:** scan items back. A loan closes when every line is returned; anything outstanding is flagged. There's also a "return everything for show X" button for strike day.
- **Overdue list** for rentals and borrows. Email reminders can come later using the Callboard dry-run → warnings → send pattern.
- **Usage reports:** last used, times used in N years, never used since import, and most-rented. This is the **purge list**.

### Who and auth (decided: personal sign-ins, reuse Callboard passwords)
- Every checkout and edit records **who** did it, or the history is useless.
- **Staff sign in with the same password they use for Callboard.** Callboard's `tlt_callboard_login()` checks the password against **Theatre tab col C** of the current season sheet and returns role + name, with 30-day sessions. Inventory calls that same function (the Callboard plugin is on the same site), so there's no second password list to maintain.
- **For launch (decided 2026-12-02): one shared volunteer password**, set as `TLT_INV_SHARED_PASSWORD` in wp-config (never in the repo). Search, filter and verify only; it asks for a name. Wrong guesses are limited, and changing it signs out everyone who used the old one. Personal sign-ins come next, by email code (below).
- **Admins:** Blake and Andrew. Other Theatre-tab staff get editor rights; module access by role (support staff + office manager → Concessions; house managers → Concessions requests + Lost & Found).
- **Non-staff: email sign-in code (decided 2026-12-03; replaces the bio-token link idea, so nobody keeps a link or a password).**
  - **Flow:** open `/inventory/` → "Sign in with email" → type your email → if it's in the **Contactbook**, the site emails a **6-digit code** → type it → signed in on that phone for **90 days**.
  - **A code, not a link:** on iPhones an emailed link often opens in a different browser than the one the person was using, so the session lands in the wrong place. A code can be typed into the screen they're already on.
  - **No passwords anywhere.** Nothing goes into the Contactbook. A shared sheet is the wrong place for passwords, even scrambled. Proving you own the email is the point, and choosing a password would need this same step plus a "forgot password" flow.
  - **Mail:** Callboard's existing Resend mailer, so no new email setup. Subject "Your TLT Inventory code"; the body is only the code and "expires in 10 minutes".
  - **Lookup:** case-insensitive email match against the Contactbook email column (read through Callboard's sheet helpers and cached). If two rows share an email, the newest name is used. The session stores first + last name, so history shows real names.
  - **Access levels:**
    - Anyone in the Contactbook signs in as a **volunteer**: search, filter, scan, verify, shelf check.
    - **Editors** (add, edit, remove, attach barcodes) are a short list admins keep in the app, in the `tlt_inv_access` table by email. It's not a sheet tab, so it survives season rollover.
    - Admins stay Blake and Andrew (`TLT_INV_ADMINS`).
    - Removing an editor or blocking someone takes effect on their next request; it doesn't wait for the 90 days.
  - **Safety:**
    - Codes expire after 10 minutes and are good for one use. 5 wrong tries kills the code.
    - At most 3 codes per email per hour, and a per-device limit on requests.
    - The code is stored hashed, never in plain text.
    - **The screen says the same thing whether or not the email is on file** ("If that email is on file, a code is on its way"), so strangers can't use it to find out who's in the Contactbook.
  - **Staff keep the Callboard password option** on the same screen. The **shared volunteer password** stays as an option for audit nights, and an admin can turn it off by removing it from wp-config.
  - **Build size:** about a day. Two endpoints (`POST /login/email` sends the code, `POST /login/code` checks it), a `wp_tlt_inv_codes` table, a sign-in screen with tabs (Email code / Password), and an editor list screen for admins. Test end to end on Live Link with Blake's own email before deploying.
- Anyone who scans a label without being signed in (a renter, a stranger) gets a minimal "Tacoma Little Theatre property — please return to…" page with no internal detail.

---

## 5. Architecture (Callboard pattern, adapted)

**Same as Callboard:**
- Plugin `wordpress/plugins/tlt-inventory/tlt-inventory.php` registers REST routes under `/wp-json/inventory/v1/`.
- Single-file SPA at `deploy/inventory-frontend/index.html`, deployed to `/inventory/index.html`.
- Same `google.script.run`-style Proxy shim mapping method names → REST paths (`INV_READ_ROUTES` / `INV_WRITE_ROUTES`), so the frontend code style matches Callboard's.
- `dryRun: true` → `{warnings: […]}` preflight on bulk and send actions (bulk retire, reminder emails).
- Rewrites: `/i/<code>` and `/l/<code>` → SPA deep links.
- Deploy: `scp` plugin + frontend. **Purge the Cloudways FPC** after frontend changes (and exclude `/inventory/` and `/i/` from FPC if possible).

**Different: storage is WP custom tables, not Google Sheets** (the way Callscript does it). Reasons:
- About 3k items, edited constantly during audits and pulls → Sheets' 60 writes/min quota would hurt.
- Photos and relational data (item ↔ labels ↔ locations ↔ loans) don't fit Sheets well.
- No season rollover need: inventory is one continuous dataset, unlike Callboard's per-season sheets.
- No Google Sheet export (cut 2026-12-01). Add one later only if someone asks.

**Callboard auth dependency, guarded:** the login calls `tlt_callboard_login()` only if `function_exists`, and otherwise shows a clear "sign-in unavailable" message. Sessions last 30 days, so a Sheets outage doesn't lock out people who are already signed in. **At season rollover, make sure staff rows exist on the new season's Theatre tab**, or staff can't sign in again once their sessions expire.

---

## 6. Schema (prefix `wp_tlt_inv_`)

```
items
  id PK, airtable_id UNIQUE NULL,
  name, category ENUM(prop,costume,scenic,furniture,lighting,audio,asset,tool,script),
  script_meta JSON NULL,   -- scripts/scores only: author, composer, publisher,
                           -- kind (script|vocal score|piano-conductor|libretto|parts)
  kind            -- normalized object type: chair, teapot, dress… (from Sub Type)
  era             -- normalized: pre-1900, 1920s … 2010s (from Sub Type)
  description, notes,
  qty INT DEFAULT 1,
  condition ENUM(new,very_good,good,distressed,damaged,poor),
  sizes           -- costume sizes, free text normalized ("M", "16.5 neck", "34x30")
  dimensions      -- free text "L × W × H"
  location_id FK NULL,
  public_rental BOOL DEFAULT 0,  -- shows on future public catalog (Airtable "Show on Rental")
  rental_price DECIMAL, replacement_cost DECIMAL,
  manufacturer, model_no, serial_no, purchased_at,  -- tools (NULL otherwise)
  last_seen_at, last_seen_by,                       -- any scan/checkout/audit
  origin_show     -- "built for" (Show Specific)
  status ENUM(available,out,missing,retired) -- derived from open loans + retire
  verified_at, verified_by,
  retired_at, retired_by, retire_reason,
  extra JSON      -- any unmapped Airtable field, so the import loses nothing
  created_at/by, updated_at/by
  FULLTEXT(name, description, notes)

tags              -- id, name, kind(color|style|material|misc)
item_tags         -- item_id, tag_id

photos            -- id, item_id, path, sort, caption, width, height, airtable_att_id

labels            -- code PK, item_id NULL, location_id NULL,
                     medium ENUM(qr,nfc,legacy_barcode),
                     status ENUM(unassigned,active,void), legacy BOOL,
                     printed_at, assigned_at/by, voided_at/by

locations         -- id, parent_id (building → room → bay → shelf/bin),
                     name, shorthand, description, airtable_id

parties           -- renters/borrowers: id, name, org, phone, email, address, notes

loans             -- id, type ENUM(rental,borrow,show,tool),
                     status ENUM(requested,hold,out,closed,cancelled),  -- hold = future reservation
                     party_id NULL, show_id NULL (tlt_show), person NULL (tool/staff borrower),
                     starts_at, ends_at,        -- date range that blocks availability
                     out_at, out_by, due_at, closed_at,
                     fee_total, deposit, agreement_url, notes

loan_items        -- loan_id, item_id, qty, person NULL (e.g. actor holding script #7),
                     condition_out, condition_in,
                     returned_at, returned_by, fee, notes

pull_lists        -- id, show_id (tlt_show), name, owner, starts_at, ends_at,
                     status ENUM(draft,pulled,cancelled), loan_id NULL (set on "Pull all")
pull_list_items   -- list_id, item_id, added_by, added_at, note
pull_list_shares  -- list_id, person, can_edit BOOL

issues            -- id, item_id, kind ENUM(broken,needs_repair,missing,stolen,other),
                     note, photo_path, reported_at/by,
                     resolution ENUM(repaired,replaced,found,written_off) NULL, resolved_at/by

log               -- id, at, who, action, item_id NULL, loan_id NULL, before JSON, after JSON

-- Concessions
con_products      -- id, airtable_id, name, photo_path, unit, on_hand, par_level,
                     purchase_price, unit_price, supplier_id, notes, active, updated_at/by
con_suppliers     -- id, name, location, phone, notes
con_counts        -- id, product_id, counted_at, counted_by, qty   -- history → usage per weekend
con_requests      -- id, product_id NULL, free_text NULL, level ENUM(low,out),
                     urgency ENUM(tonight,this_week,next_restock), note, photo_path,
                     requested_at, requested_by,
                     status ENUM(requested,acknowledged,bought,stocked,cancelled),
                     acknowledged_at/by, bought_at/by, stocked_at/by

-- Lost & Found
lf_items          -- id, airtable_id, found_at, found_where, logged_by, what, description,
                     photo_path, valuable BOOL,
                     status ENUM(holding,claimed,donated,discarded),
                     claimed_by_name, claimed_contact, claimed_at, released_by,
                     disposed_at, disposed_by

shopping_list     -- id, module ENUM(shop,concessions), item, qty, photo_path,
                     requested_by, status ENUM(needed,ordered,done), created_at
```

**Dimensions:** Airtable stored Length/Height/Width as multi-selects whose chosen values **add up** (`1'` + `4"` + `1/2"` = 1′ 4½″). The import sums them into a single measurement per axis.

**Sub Type cleanup on import:** a hand-edited mapping CSV (`wordpress/import/inv_value_map.csv`, 233 rows covering Sub Type, Colors, Style and Condition) maps each old Sub Type value to `kind`, `era`, a tag, or drop. It fixes the typos and duplicates once instead of carrying them forward. Same approach for Condition (`V` → review) and Costume Size.

---

## 7. Build phases

**Ship in slices** (decided 2026-12-01): each slice goes live and gets used before the next starts, so the habit builds early and five modules don't stall in a long build.

0. **Export + archive. ✅ Done 2026-12-01.** `airtable_export.py` ran with 0 failures: 3,627 records + 3,556 files (14.2 GB, about 4 MB per full-resolution photo) in `archive/airtable/` (local only, gitignored). The read-only token is still in `deploy/airtable.json`; delete it in Airtable once the import is verified. **Copy to TLT-SERVER only after the import is verified** (Blake's call).
1. **Search, item pages + labels.** Plugin skeleton, Callboard-password login, import with the Sub Type map, photo resize, phone search, item pages, label minting + `/i/` deep links, scan unassigned label → create item, **audit-by-use** (any scan verifies), offline scan queue. Labels are tested on sticker paper with an office printer **before buying the label printer**. NFC costume tags are tested here too (a pack of laundry-safe tags is cheap).
2. **Designer pull lists + show checkout.** Lists → "Pull all" → show loan + holds, strike/return, "Appeared in" history on item pages.
3. **Concessions + low/out requests.** Email goes through Callboard's existing Resend mailer, so no SMTP dependency. Could swap ahead of slice 2, since Concessions is still in active use and the whiteboard pain is daily.
4. **Scene Shop tools.** Tool checkout, report a problem, Needs Attention, last seen.
5. **Rentals + borrows.** OpenSign agreement (needs the paper form's terms first), overdue list.
6. **Lost & Found.** After reviewing a rough version with the office manager.
7. **Reports + polish.** Usage and purge candidates, reminder emails.
8. **(Later) Public rental catalog** at `/rentals/` with request form → pending rental.

**Audit nights** run whenever slice 1 is live: volunteers, pizza, and an on-screen leaderboard of items verified that night.

**AI photo tagging trial** (any time after slice 0): run it on about 50 imported items and show Blake the results before deciding to integrate.

### Going live: verification release (planned 2026-12-02)

Checked on the live server (read-only): 8.2 GB free, Callboard sign-in present, PHP 8.2 with GD, table prefix `wp_`, no inventory plugin, folder or settings there yet.

**Before (Blake):**
1. Try scanning and one full shelf check on real labels with a phone over Live Link's https address.
2. Volunteer password: Blake kept the short one for inventory (decided 2026-12-02); it lives only in wp-config.
3. Give Andrew's name exactly as it appears in Callboard (for `TLT_INV_ADMINS`).

**Deploy (about an hour, nothing else on the live site changes):**
1. Commit and push.
2. Copy `wordpress/plugins/tlt-inventory/` to the server's plugins folder and the frontend (`index.html`, `thesaurus.json`, `vendor/`) to `public_html/inventory/`. Activate the plugin with `wp plugin activate tlt-inventory`, which creates the empty `wp_tlt_inv_*` tables.
3. **Data: inventory tables only.** `mysqldump` just the `wp_tlt_inv_*` tables from Local and import them on the server. **Never `deploy/export_db.py`**: it is a full-site dump and would overwrite the live site.
4. **Photos:** `uploads/tlt-inventory/` (976 MB, 7,082 files) as one tar file over scp, unpacked in place. The folder name is the secret path, so copy it unchanged.
5. In the server's `wp-config.php` (never the repo): `TLT_INV_SHARED_PASSWORD` and `TLT_INV_ADMINS`. **Do not** set `TLT_INV_DEV_PASSWORD` there.
6. Purge the Cloudways Full Page Cache. If the dashboard allows it, exclude `/inventory/` and `/wp-json/inventory/` from caching.

**Check on the live site:**
- Signed out, `/wp-json/inventory/v1/catalog` refuses (401). That proves the cache isn't serving the catalog to strangers.
- Item, photo, label and location counts match Local (2,956 / 3,392 / 3,079 / 206).
- Phone: volunteer password signs in, asks for a name, can't edit. Blake's Callboard password signs in as admin. The camera scan works (live site is https). One real shelf check finishes and saves.

**After:**
- **The live site is now the only copy that counts.** Stop editing on tlt.local; never re-run the Airtable import against the live server.
- Cloudways backups include these tables. Check how often backups run before audit nights start.
- Once the live data checks out: delete the Airtable token and copy `archive/airtable/` to TLT-SERVER.
- **Undo, if needed:** deactivate the plugin and remove `/inventory/`. The rest of the site isn't touched.

---

## 8. Decisions and open questions

**Decided (2026-12-01):**
- Scope: Inventory (TLT INVENTORY + Furniture) + **Scene Shop tools** + **Scripts & Scores** (new, empty) + **Concessions** + **Lost & Found**, as modules of one app.
- Public rental catalog: **later**. v1 stores the `public_rental` flag and date-range availability so show use and holds already block rentals.
- Auth: **personal sign-ins using the existing Callboard password** (Theatre tab col C).
- No label printer yet; buying one is the step after the label design is proven.

- Scripts & Scores: **TLT-owned only**; licensor rentals not tracked.
- Non-staff access: **email sign-in code** checked against the Contactbook (decided 2026-12-03, replaced the bio-token idea); volunteer rights unless on the editor list.
- Admins: **Blake and Andrew**.
- Locations: the **175 Airtable locations are still accurate**. Import them as-is; the audit fixes stragglers.
- Concessions: **support staff + office manager** count stock. **House managers send low/out requests** that notify the office manager (replaces the whiteboard).

- Added from review: **designer pull lists**, **NFC tags for costumes**, **audit by use + audit nights**, **"Appeared in" history**, **offline scan queue**, **ship in slices**. **AI photo tagging** is trial-only until Blake sees results.
- Cut or deferred: nightly Sheet export, public Lost & Found page, concessions analytics, multi-label UI (schema still supports it).

**Still open:**
1. **Rental terms.** Rentals will use **OpenSign e-signature** (no photo-of-paper workaround). Callboard's contract pipeline is reused: Google Doc template → fill markers → `tlt_cb_contract_export_pdf()` → `tlt_cb_contract_opensign_send()` → status polling like `tlt_cb_co_poll_opensign_rows()` → signed PDF filed in Drive. Needed before phase 5: the current **paper rental form** (terms, deposit, damage/late policy, fee structure) to turn into the Doc template. Check whether OpenSign can give a direct signing link so a renter can sign on a staff phone or tablet at pickup, not only by email.
2. **Lost & Found hold period and process.** Talk to the office manager once a rough version exists; build v1 with a configurable hold period.
