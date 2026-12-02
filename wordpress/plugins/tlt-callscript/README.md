# TLT CallScript

Digital call-script / papertech replacement for Tacoma Little Theatre.

Designers upload a PDF of the script once, then drop cues (SM / Lights / Sound /
Projection / …) directly on the pages. All work is saved on the server so every
department sees the same source of truth. Exports:
- Composite PDF with cues stamped in a right-side gutter (prints to letter with fit-to-page).
- CSV in QLab-friendly page → cue order.

App URL: `/callscript/`

Deep link into a specific show: `/callscript/{slug}/` — e.g. `/callscript/dot`.

## Install / first-time setup

1. Deploy the plugin folder (this directory) to `wp-content/plugins/tlt-callscript/`.
2. Activate it in WP Admin → Plugins.
3. Visit WP Admin → CallScript.
   - Change the password from the default `1918`.
   - Confirm PHP upload limit is ≥ 100 MB (bump `upload_max_filesize` and
     `post_max_size` in Cloudways → PHP Settings if needed).
4. Visit `/callscript/`, sign in, and upload a script.

## Architecture

- **Auth** — one shared password (stored hashed in `wp_options.callscript_password_hash`).
  Successful login writes an HttpOnly session cookie for 30 days. No user accounts.
- **REST API** — all endpoints live under `/wp-json/callscript/v1/`. See
  `includes/api.php` for the full list.
- **Storage**
  - `wp_callscript_shows` — one row per script.
  - `wp_callscript_states` — current cue/block/bookmark JSON per show.
  - `wp_callscript_snapshots` — backup history (see below).
  - `wp_callscript_sessions` — active login tokens.
  - PDFs live at `wp-content/uploads/callscript/{id}.pdf`, served through an
    auth-gated REST endpoint (direct URL is denied by `.htaccess`).
- **Sync** — the SPA debounces edits at 400 ms and PUTs the full state blob to
  the server on every save. It polls `GET /shows/{id}/state` every 10 s to pick
  up other users' edits. Conflict policy: last-write-wins.
- **Backups** — every save also writes a timestamped row to
  `wp_callscript_snapshots`. A daily WP-cron job prunes to:
  - the last 20 saves
  - one snapshot per day for the past 30 days
  - one snapshot per week for the past 6 months

Restore is `POST /shows/{id}/snapshots/{sid}/restore` and takes an automatic
snapshot of the pre-restore state so restores are themselves reversible.

## The SPA

The whole app is one HTML file: `assets/app.html`. It works standalone (opens
from disk with fallback config) for offline UI polish, but in production is
served by `templates/app.php` which injects `window.CALLSCRIPT_CONFIG` with the
API base URL + the deep-link slug.

CSS + JS are inlined in the HTML on purpose — there's no build step. Vendor
libraries (PDF.js, pdf-lib) load from CDNs; if that's a problem later we can
vendor them into `assets/`.

## Overriding constants

Any of these can be redefined in `wp-config.php`:

- `TLT_CALLSCRIPT_SESSION_TTL` — session lifetime in seconds (default 30 days).
- `TLT_CALLSCRIPT_MAX_PDF_BYTES` — upload cap (default 100 MB).
- `TLT_CALLSCRIPT_KEEP_LAST_N` / `_KEEP_DAILY_DAYS` / `_KEEP_WEEKLY_MONTHS` —
  snapshot retention.
- `TLT_CALLSCRIPT_DEFAULT_PASSWORD` — only used on first activation, before an
  admin sets a real password.

## Deployment

Same flow as the other TLT plugins: rsync the folder to Cloudways via the deploy
toolkit (`deploy/`), then flush WP rewrites once (visit Settings → Permalinks and
save, or `wp rewrite flush`) so the `/callscript/{slug}/` URL rule kicks in.
