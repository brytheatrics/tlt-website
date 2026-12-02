<?php
/**
 * Plugin Name: TLT CallScript
 * Description: Digital call script / papertech replacement. Uploads PDF scripts,
 *              lets designers add cues (SM/Lights/Sound/Projection/…) directly on
 *              the pages, exports composite PDFs for printing, and exports CSV
 *              for QLab import. Multi-user, saved server-side.
 * Version:     0.1.0
 * Author:      TLT
 *
 * ARCHITECTURE
 *   - App SPA is one HTML file served at /callscript/ (and /callscript/{slug}/).
 *   - Backend endpoints under /wp-json/callscript/v1/*.
 *   - Auth: single shared password stored hashed in wp_options. Successful login
 *     writes a random session token to wp_callscript_sessions + sets an HttpOnly
 *     cookie for 30 days. Every API call re-validates the cookie.
 *   - Storage:
 *       wp_callscript_shows        — one row per script (name, slug, PDF meta,
 *                                    cue count, timestamps, archived flag)
 *       wp_callscript_states       — current cue/block/bookmark JSON per show
 *       wp_callscript_snapshots    — timestamped backups on every save
 *       wp_callscript_sessions     — active login tokens
 *       wp-content/uploads/callscript/{show_id}.pdf — PDF blob on disk
 *   - Snapshots: written on every save; retention pruned nightly (last 20 saves
 *     + one per day for 30 days + one per week for 6 months).
 *
 * FIRST-TIME SETUP
 *   1. Activate the plugin. Tables + upload dir are created automatically.
 *   2. Visit wp-admin → CallScript → set the password. The default is "1918"
 *      until you change it (surfaces a red notice on the admin page).
 *   3. Visit /callscript/ to see the login gate.
 *
 * PATTERN CREDITS: follows the same layout conventions as tlt-callboard.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/* ---------------------------------------------------------------------------
 * Config / constants. Override in wp-config.php if you need to.
 * ------------------------------------------------------------------------- */

if ( ! defined( 'TLT_CALLSCRIPT_VERSION' ) )      define( 'TLT_CALLSCRIPT_VERSION', '0.1.0' );
if ( ! defined( 'TLT_CALLSCRIPT_DB_VERSION' ) )   define( 'TLT_CALLSCRIPT_DB_VERSION', '1' );

// Cookie name for the session token. Prefixed to avoid colliding with WP's own.
if ( ! defined( 'TLT_CALLSCRIPT_COOKIE' ) )       define( 'TLT_CALLSCRIPT_COOKIE', 'callscript_session' );

// Session lifetime in seconds. 30 days matches Callboard.
if ( ! defined( 'TLT_CALLSCRIPT_SESSION_TTL' ) )  define( 'TLT_CALLSCRIPT_SESSION_TTL', 30 * DAY_IN_SECONDS );

// Maximum accepted PDF size in bytes. 100 MB — real scripts run 5–30 MB, this
// leaves headroom for oversized scans. Plugin also bumps PHP's upload_max_filesize
// on activation via .htaccess (see includes/schema.php).
if ( ! defined( 'TLT_CALLSCRIPT_MAX_PDF_BYTES' ) ) define( 'TLT_CALLSCRIPT_MAX_PDF_BYTES', 100 * 1024 * 1024 );

// Snapshot retention — see includes/snapshots.php for details.
// KEEP_RECENT_HOURS is the "no-pruning window": everything from this many hours
// ago survives, so an active editing session is always fully rewindable.
if ( ! defined( 'TLT_CALLSCRIPT_KEEP_RECENT_HOURS' ) ) define( 'TLT_CALLSCRIPT_KEEP_RECENT_HOURS', 48 );
if ( ! defined( 'TLT_CALLSCRIPT_KEEP_LAST_N' ) )   define( 'TLT_CALLSCRIPT_KEEP_LAST_N', 100 );
if ( ! defined( 'TLT_CALLSCRIPT_KEEP_DAILY_DAYS' ) ) define( 'TLT_CALLSCRIPT_KEEP_DAILY_DAYS', 30 );
if ( ! defined( 'TLT_CALLSCRIPT_KEEP_WEEKLY_MONTHS' ) ) define( 'TLT_CALLSCRIPT_KEEP_WEEKLY_MONTHS', 6 );

// Default passwords on fresh install. Admins should change them via wp-admin.
// Both live in wp_options; the shared password gates the app for everyone,
// the admin password additionally unlocks a private workspace (draft/scratch
// scripts hidden from non-admin viewers).
if ( ! defined( 'TLT_CALLSCRIPT_DEFAULT_PASSWORD' ) )       define( 'TLT_CALLSCRIPT_DEFAULT_PASSWORD',       '1918' );
if ( ! defined( 'TLT_CALLSCRIPT_DEFAULT_ADMIN_PASSWORD' ) ) define( 'TLT_CALLSCRIPT_DEFAULT_ADMIN_PASSWORD', '356906' );

/* ---------------------------------------------------------------------------
 * Load includes.
 * ------------------------------------------------------------------------- */
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/shows.php';
require_once __DIR__ . '/includes/snapshots.php';
require_once __DIR__ . '/includes/api.php';
require_once __DIR__ . '/includes/router.php';
require_once __DIR__ . '/includes/admin.php';

/* ---------------------------------------------------------------------------
 * Activation / deactivation.
 * ------------------------------------------------------------------------- */
register_activation_hook( __FILE__, function () {
	TLT_CallScript_Schema::install();
	TLT_CallScript_Router::register_rewrites();
	flush_rewrite_rules();
	// Seed default password if none has been set yet.
	if ( ! get_option( 'callscript_password_hash' ) ) {
		update_option(
			'callscript_password_hash',
			wp_hash_password( TLT_CALLSCRIPT_DEFAULT_PASSWORD )
		);
		update_option( 'callscript_password_is_default', 1 );
	}
	if ( ! get_option( 'callscript_admin_password_hash' ) ) {
		update_option(
			'callscript_admin_password_hash',
			wp_hash_password( TLT_CALLSCRIPT_DEFAULT_ADMIN_PASSWORD )
		);
		update_option( 'callscript_admin_password_is_default', 1 );
	}
	// Schedule daily snapshot pruning.
	if ( ! wp_next_scheduled( 'callscript_prune_snapshots' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'callscript_prune_snapshots' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	flush_rewrite_rules();
	wp_clear_scheduled_hook( 'callscript_prune_snapshots' );
} );

/* Cron callback for snapshot pruning. */
add_action( 'callscript_prune_snapshots', [ 'TLT_CallScript_Snapshots', 'prune_all' ] );

/* ---------------------------------------------------------------------------
 * Boot the components on init/rest_api_init.
 * ------------------------------------------------------------------------- */
add_action( 'init',           [ 'TLT_CallScript_Router', 'register_rewrites' ] );
add_action( 'template_include', [ 'TLT_CallScript_Router', 'template_include' ], 99 );
add_action( 'rest_api_init',  [ 'TLT_CallScript_API',    'register_routes' ] );
add_action( 'admin_menu',     [ 'TLT_CallScript_Admin',  'register_menu' ] );
add_action( 'admin_notices',  [ 'TLT_CallScript_Admin',  'default_password_notice' ] );

/* Handle upload size on activation via .htaccess is unreliable across hosts; we
 * instead surface a runtime check in the admin page (see admin.php). */
