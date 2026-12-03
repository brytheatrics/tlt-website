<?php
/**
 * Plugin Name: TLT Inventory
 * Description: Phone-first inventory app (props, costumes, scenic, furniture,
 *              shop tools, scripts) + Concessions + Lost & Found. Callboard-style:
 *              REST API here, single-file SPA at /inventory/index.html.
 * Version:     0.1.0
 * Author:      TLT
 *
 * Design: _planning/INVENTORY_PLAN.md (read it first).
 *
 * ARCHITECTURE
 *   - Storage: WP custom tables (prefix {$wpdb->prefix}tlt_inv_), created/updated
 *     by dbDelta whenever TLT_INV_DB_VERSION changes.
 *   - Auth: staff sign in with their Callboard password. We call
 *     tlt_callboard_login() (Theatre tab col C) when the Callboard plugin is
 *     active; our own 30-day session lives in transient tlt_inv_sess_<token>.
 *     Volunteers share one password (TLT_INV_SHARED_PASSWORD in wp-config.php, never
 *     in this repo): search and verify only, and they type their name.
 *     On a LOCAL dev site without Callboard, define TLT_INV_DEV_PASSWORD in
 *     wp-config.php to sign in as a dev admin.
 *   - Photos: resized copies in uploads/tlt-inventory/<secret>/ with random
 *     filenames (non-guessable; the app is staff-only).
 *   - Frontend: static /inventory/index.html (served by nginx). /i/<code> and
 *     /l/<code> label links are rewritten to the same HTML.
 *
 * SLICE 1 (this file): tables, auth, catalog, item read/update, audit-by-use
 * verify. Labels, loans, concessions etc. land in later slices — their tables
 * already exist so imports never need a migration.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const TLT_INV_NS          = 'inventory/v1';
const TLT_INV_DB_VERSION  = '4';
const TLT_INV_SESSION_TTL = 30 * DAY_IN_SECONDS;

// Admins by full name as it appears on the Callboard Theatre tab (case-insensitive).
// Override in wp-config.php: define( 'TLT_INV_ADMINS', 'Blake York,Andrew …' );
if ( ! defined( 'TLT_INV_ADMINS' ) ) define( 'TLT_INV_ADMINS', 'Blake York' );

/* ---------------------------------------------------------------------------
 * Schema
 * ------------------------------------------------------------------------- */

function tlt_inv_table( $name ) {
    global $wpdb;
    return $wpdb->prefix . 'tlt_inv_' . $name;
}

function tlt_inv_install() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $c = $wpdb->get_charset_collate();
    $t = 'tlt_inv_table';

    // dbDelta is picky: one column per line, two spaces after PRIMARY KEY.
    $sql = [];

    $sql[] = "CREATE TABLE {$t('items')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  airtable_id varchar(20) DEFAULT NULL,
  client_key varchar(40) DEFAULT NULL,
  source_base varchar(30) DEFAULT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  category varchar(20) NOT NULL DEFAULT 'prop',
  tags longtext NULL,
  description text NULL,
  notes text NULL,
  qty int(11) NOT NULL DEFAULT 1,
  item_condition varchar(20) DEFAULT NULL,
  sizes varchar(255) DEFAULT NULL,
  fit varchar(60) DEFAULT NULL,
  dimensions varchar(120) DEFAULT NULL,
  length_in decimal(8,3) DEFAULT NULL,
  width_in decimal(8,3) DEFAULT NULL,
  height_in decimal(8,3) DEFAULT NULL,
  location_id bigint(20) unsigned DEFAULT NULL,
  public_rental tinyint(1) NOT NULL DEFAULT 0,
  rental_price decimal(10,2) DEFAULT NULL,
  replacement_cost decimal(10,2) DEFAULT NULL,
  manufacturer varchar(120) DEFAULT NULL,
  model_no varchar(120) DEFAULT NULL,
  serial_no varchar(120) DEFAULT NULL,
  purchased_at date DEFAULT NULL,
  script_meta longtext NULL,
  origin_show varchar(120) DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'available',
  last_seen_at datetime DEFAULT NULL,
  last_seen_by varchar(120) DEFAULT NULL,
  verified_at datetime DEFAULT NULL,
  verified_by varchar(120) DEFAULT NULL,
  retired_at datetime DEFAULT NULL,
  retired_by varchar(120) DEFAULT NULL,
  retire_reason varchar(30) DEFAULT NULL,
  extra longtext NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by varchar(120) DEFAULT NULL,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by varchar(120) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY airtable_id (airtable_id),
  UNIQUE KEY client_key (client_key),
  KEY category (category),
  KEY location_id (location_id),
  KEY status (status),
  KEY updated_at (updated_at)
) $c;";

    // Imported items permanently deleted in the app, so a re-import doesn't revive them.
    $sql[] = "CREATE TABLE {$t('tombstones')} (
  airtable_id varchar(20) NOT NULL,
  deleted_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_by varchar(120) DEFAULT NULL,
  PRIMARY KEY  (airtable_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('photos')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  item_id bigint(20) unsigned NOT NULL,
  sort int(11) NOT NULL DEFAULT 0,
  file_web varchar(255) NOT NULL,
  file_thumb varchar(255) NOT NULL,
  width int(11) DEFAULT NULL,
  height int(11) DEFAULT NULL,
  caption varchar(255) DEFAULT NULL,
  airtable_att_id varchar(30) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY item_id (item_id),
  UNIQUE KEY airtable_att_id (airtable_att_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('locations')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  parent_id bigint(20) unsigned DEFAULT NULL,
  name varchar(120) NOT NULL,
  shorthand varchar(40) DEFAULT NULL,
  description varchar(255) DEFAULT NULL,
  airtable_id varchar(20) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY airtable_id (airtable_id),
  KEY parent_id (parent_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('labels')} (
  code varchar(100) NOT NULL,
  item_id bigint(20) unsigned DEFAULT NULL,
  location_id bigint(20) unsigned DEFAULT NULL,
  medium varchar(20) NOT NULL DEFAULT 'qr',
  status varchar(20) NOT NULL DEFAULT 'unassigned',
  legacy tinyint(1) NOT NULL DEFAULT 0,
  printed_at datetime DEFAULT NULL,
  assigned_at datetime DEFAULT NULL,
  assigned_by varchar(120) DEFAULT NULL,
  voided_at datetime DEFAULT NULL,
  voided_by varchar(120) DEFAULT NULL,
  PRIMARY KEY  (code),
  KEY item_id (item_id),
  KEY location_id (location_id),
  KEY status (status)
) $c;";

    // Old barcodes that more than one record carries. labels.code holds the first
    // owner; every other owner is listed here, so the scanner can ask which one.
    $sql[] = "CREATE TABLE {$t('label_shares')} (
  code varchar(100) NOT NULL,
  item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  location_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (code,item_id,location_id),
  KEY item_id (item_id)
) $c;";

    // One row per finished shelf check.
    $sql[] = "CREATE TABLE {$t('audits')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_key varchar(40) NOT NULL,
  location_id bigint(20) unsigned DEFAULT NULL,
  location_name varchar(120) NOT NULL DEFAULT '',
  started_at datetime DEFAULT NULL,
  finished_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_by varchar(120) DEFAULT NULL,
  result longtext NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY client_key (client_key),
  KEY finished_at (finished_at)
) $c;";

    $sql[] = "CREATE TABLE {$t('parties')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(120) NOT NULL,
  org varchar(120) DEFAULT NULL,
  phone varchar(40) DEFAULT NULL,
  email varchar(190) DEFAULT NULL,
  address text NULL,
  notes text NULL,
  airtable_id varchar(20) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY airtable_id (airtable_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('loans')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(20) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'out',
  party_id bigint(20) unsigned DEFAULT NULL,
  show_id bigint(20) unsigned DEFAULT NULL,
  person varchar(120) DEFAULT NULL,
  starts_at date DEFAULT NULL,
  ends_at date DEFAULT NULL,
  out_at datetime DEFAULT NULL,
  out_by varchar(120) DEFAULT NULL,
  due_at date DEFAULT NULL,
  closed_at datetime DEFAULT NULL,
  fee_total decimal(10,2) DEFAULT NULL,
  deposit decimal(10,2) DEFAULT NULL,
  agreement_url varchar(255) DEFAULT NULL,
  notes text NULL,
  airtable_id varchar(20) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY type_status (type,status),
  KEY show_id (show_id),
  KEY party_id (party_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('loan_items')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  loan_id bigint(20) unsigned NOT NULL,
  item_id bigint(20) unsigned NOT NULL,
  qty int(11) NOT NULL DEFAULT 1,
  person varchar(120) DEFAULT NULL,
  condition_out varchar(20) DEFAULT NULL,
  condition_in varchar(20) DEFAULT NULL,
  returned_at datetime DEFAULT NULL,
  returned_by varchar(120) DEFAULT NULL,
  fee decimal(10,2) DEFAULT NULL,
  notes text NULL,
  PRIMARY KEY  (id),
  KEY loan_id (loan_id),
  KEY item_id (item_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('pull_lists')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  show_id bigint(20) unsigned DEFAULT NULL,
  name varchar(120) NOT NULL,
  owner varchar(120) DEFAULT NULL,
  starts_at date DEFAULT NULL,
  ends_at date DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'draft',
  loan_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY show_id (show_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('pull_list_items')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  list_id bigint(20) unsigned NOT NULL,
  item_id bigint(20) unsigned NOT NULL,
  added_by varchar(120) DEFAULT NULL,
  added_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  note varchar(255) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY list_id (list_id),
  KEY item_id (item_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('pull_list_shares')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  list_id bigint(20) unsigned NOT NULL,
  person varchar(120) NOT NULL,
  can_edit tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY list_id (list_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('issues')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  item_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL,
  note text NULL,
  photo_path varchar(255) DEFAULT NULL,
  reported_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reported_by varchar(120) DEFAULT NULL,
  resolution varchar(20) DEFAULT NULL,
  resolved_at datetime DEFAULT NULL,
  resolved_by varchar(120) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY item_id (item_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('log')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  who varchar(120) DEFAULT NULL,
  action varchar(40) NOT NULL,
  item_id bigint(20) unsigned DEFAULT NULL,
  loan_id bigint(20) unsigned DEFAULT NULL,
  detail longtext NULL,
  PRIMARY KEY  (id),
  KEY item_id (item_id),
  KEY at (at)
) $c;";

    // Non-staff access list (Contactbook bio-token users). Admin-edited in the app.
    $sql[] = "CREATE TABLE {$t('access')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  first_name varchar(80) NOT NULL,
  last_name varchar(80) NOT NULL,
  modules varchar(120) NOT NULL DEFAULT 'inventory',
  added_by varchar(120) DEFAULT NULL,
  added_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY person (first_name,last_name)
) $c;";

    $sql[] = "CREATE TABLE {$t('con_suppliers')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(120) NOT NULL,
  location text NULL,
  phone varchar(40) DEFAULT NULL,
  notes text NULL,
  airtable_id varchar(20) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY airtable_id (airtable_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('con_products')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  photo_path varchar(255) DEFAULT NULL,
  unit varchar(40) DEFAULT NULL,
  on_hand int(11) DEFAULT NULL,
  par_level int(11) DEFAULT NULL,
  purchase_price decimal(10,2) DEFAULT NULL,
  unit_price decimal(10,2) DEFAULT NULL,
  supplier_id bigint(20) unsigned DEFAULT NULL,
  notes text NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  airtable_id varchar(20) DEFAULT NULL,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by varchar(120) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY airtable_id (airtable_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('con_counts')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL,
  counted_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  counted_by varchar(120) DEFAULT NULL,
  qty int(11) NOT NULL,
  PRIMARY KEY  (id),
  KEY product_id (product_id)
) $c;";

    $sql[] = "CREATE TABLE {$t('con_requests')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned DEFAULT NULL,
  free_text varchar(190) DEFAULT NULL,
  level varchar(10) NOT NULL DEFAULT 'low',
  urgency varchar(20) NOT NULL DEFAULT 'next_restock',
  note text NULL,
  photo_path varchar(255) DEFAULT NULL,
  requested_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  requested_by varchar(120) DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'requested',
  acknowledged_at datetime DEFAULT NULL,
  acknowledged_by varchar(120) DEFAULT NULL,
  bought_at datetime DEFAULT NULL,
  bought_by varchar(120) DEFAULT NULL,
  stocked_at datetime DEFAULT NULL,
  stocked_by varchar(120) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) $c;";

    $sql[] = "CREATE TABLE {$t('lf_items')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  found_at date DEFAULT NULL,
  found_where varchar(190) DEFAULT NULL,
  logged_by varchar(120) DEFAULT NULL,
  what varchar(255) NOT NULL DEFAULT '',
  description text NULL,
  photo_path varchar(255) DEFAULT NULL,
  valuable tinyint(1) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'holding',
  claimed_by_name varchar(120) DEFAULT NULL,
  claimed_contact varchar(190) DEFAULT NULL,
  claimed_at date DEFAULT NULL,
  released_by varchar(120) DEFAULT NULL,
  disposed_at date DEFAULT NULL,
  disposed_by varchar(120) DEFAULT NULL,
  airtable_id varchar(20) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY airtable_id (airtable_id),
  KEY status (status)
) $c;";

    $sql[] = "CREATE TABLE {$t('shopping_list')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  module varchar(20) NOT NULL DEFAULT 'shop',
  item varchar(255) NOT NULL,
  qty varchar(40) DEFAULT NULL,
  photo_path varchar(255) DEFAULT NULL,
  requested_by varchar(120) DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'needed',
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  airtable_id varchar(20) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY airtable_id (airtable_id)
) $c;";

    foreach ( $sql as $q ) dbDelta( $q );

    if ( ! get_option( 'tlt_inv_photo_secret' ) ) {
        add_option( 'tlt_inv_photo_secret', bin2hex( random_bytes( 12 ) ), '', false );
    }
    update_option( 'tlt_inv_db_version', TLT_INV_DB_VERSION, false );
}

register_activation_hook( __FILE__, function () {
    tlt_inv_install();
    tlt_inv_add_rewrites();
    flush_rewrite_rules();
} );

// Re-run dbDelta after a deploy that bumps TLT_INV_DB_VERSION (no reactivation needed).
add_action( 'plugins_loaded', function () {
    if ( get_option( 'tlt_inv_db_version' ) !== TLT_INV_DB_VERSION ) tlt_inv_install();
} );

/** Public URL + disk dir for resized photos. */
function tlt_inv_photo_base() {
    $up     = wp_upload_dir( null, false );
    $secret = get_option( 'tlt_inv_photo_secret', 'missing' );
    return [
        'dir' => trailingslashit( $up['basedir'] ) . 'tlt-inventory/' . $secret . '/',
        // Relative URL (/wp-content/uploads/…) so photos load under any hostname
        // (Local Live Link, the Cloudways temp URL, the real domain).
        'url' => wp_make_link_relative( trailingslashit( $up['baseurl'] ) ) . 'tlt-inventory/' . $secret . '/',
    ];
}

/* ---------------------------------------------------------------------------
 * Routes for the SPA: /inventory/ is a static file; /i/<code> and /l/<code>
 * (label links) serve that same HTML so the camera app lands in the SPA.
 * ------------------------------------------------------------------------- */

function tlt_inv_add_rewrites() {
    add_rewrite_tag( '%tlt_inv_label%', '([A-Za-z0-9-]+)' );
    add_rewrite_tag( '%tlt_inv_label_kind%', '([il])' );
    add_rewrite_rule( '^([il])/([A-Za-z0-9-]+)/?$', 'index.php?tlt_inv_label_kind=$matches[1]&tlt_inv_label=$matches[2]', 'top' );
}
add_action( 'init', 'tlt_inv_add_rewrites' );

add_action( 'template_redirect', function () {
    $code = get_query_var( 'tlt_inv_label' );
    if ( $code === '' || $code === null ) return;
    $html = ABSPATH . 'inventory/index.html';
    if ( ! file_exists( $html ) ) return;
    status_header( 200 );
    nocache_headers();
    header( 'Content-Type: text/html; charset=UTF-8' );
    header( 'X-Robots-Tag: noindex, nofollow' );
    readfile( $html );
    exit;
} );

/* ---------------------------------------------------------------------------
 * Auth
 * ------------------------------------------------------------------------- */

function tlt_inv_admin_names() {
    return array_filter( array_map( fn( $n ) => strtolower( trim( $n ) ), explode( ',', TLT_INV_ADMINS ) ) );
}

/** Theatre-tab role/name → inventory permission level + modules. */
function tlt_inv_build_user( $name, $role, $source ) {
    // Shared/token sign-ins are volunteers whatever name they give.
    $volunteer = in_array( $source, [ 'token', 'shared' ], true );
    $is_admin  = ! $volunteer && in_array( strtolower( trim( $name ) ), tlt_inv_admin_names(), true );
    $level     = $is_admin ? 'admin' : ( $volunteer ? 'volunteer' : 'editor' );
    return [
        'name'      => $name,
        'role'      => $role,
        'level'     => $level,
        'source'    => $source,
        'modules'   => [ 'inventory', 'concessions', 'lostfound' ],
        'issued_at' => time(),
    ];
}

function tlt_inv_start_session( array $user ) {
    $token = bin2hex( random_bytes( 24 ) );
    set_transient( 'tlt_inv_sess_' . $token, $user, TLT_INV_SESSION_TTL );
    return [ 'token' => $token, 'user' => $user ];
}

function tlt_inv_current_user( WP_REST_Request $req ) {
    // The app sends its token in X-Inv-Token, NOT Authorization: password-protected
    // previews (Local Live Link, staging basic-auth) need Authorization for themselves,
    // and some hosts strip it. "Authorization: Bearer" is still accepted for API tools.
    $token = trim( (string) $req->get_header( 'x_inv_token' ) );
    if ( $token === '' ) {
        $auth = (string) $req->get_header( 'authorization' );
        if ( stripos( $auth, 'Bearer ' ) !== 0 ) return null;
        $token = trim( substr( $auth, 7 ) );
    }
    if ( ! preg_match( '/^[a-f0-9]{48}$/', $token ) ) return null;
    $user = get_transient( 'tlt_inv_sess_' . $token );
    if ( ! is_array( $user ) ) return null;
    // Changing (or removing) the shared password signs everyone who used the old one out.
    if ( $user['source'] === 'shared' && ! hash_equals( tlt_inv_shared_mark(), (string) ( $user['mark'] ?? '' ) ) ) return null;
    set_transient( 'tlt_inv_sess_' . $token, $user, TLT_INV_SESSION_TTL ); // sliding expiry
    return $user;
}

const TLT_INV_LEVELS = [ 'volunteer' => 1, 'editor' => 2, 'admin' => 3 ];

/** permission_callback factory: require at least $min level. */
function tlt_inv_need( $min ) {
    return function ( WP_REST_Request $req ) use ( $min ) {
        $u = tlt_inv_current_user( $req );
        if ( ! $u ) return new WP_Error( 'unauthorized', 'Please sign in.', [ 'status' => 401 ] );
        if ( ( TLT_INV_LEVELS[ $u['level'] ] ?? 0 ) < TLT_INV_LEVELS[ $min ] ) {
            return new WP_Error( 'forbidden', 'You don\'t have access to do that.', [ 'status' => 403 ] );
        }
        return true;
    };
}

function tlt_inv_ok( $data ) { return rest_ensure_response( [ 'ok' => true, 'data' => $data ] ); }

function tlt_inv_shared_password() {
    return defined( 'TLT_INV_SHARED_PASSWORD' ) ? trim( (string) TLT_INV_SHARED_PASSWORD ) : '';
}
/** Fingerprint of the current shared password, kept in shared sessions. */
function tlt_inv_shared_mark() {
    $pw = tlt_inv_shared_password();
    return $pw === '' ? 'none' : hash_hmac( 'sha256', $pw, wp_salt( 'auth' ) );
}

const TLT_INV_MAX_BAD_LOGINS = 6;   // per address, per 30 minutes

/** Sign in, limiting wrong guesses: the shared password is short. */
function tlt_inv_ep_login( WP_REST_Request $req ) {
    $key = 'tlt_inv_bad_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
    $bad = (int) get_transient( $key );
    if ( $bad >= TLT_INV_MAX_BAD_LOGINS ) {
        return new WP_Error( 'too_many', 'Too many wrong passwords. Try again in about 30 minutes.', [ 'status' => 429 ] );
    }
    $res = tlt_inv_try_login( $req );
    if ( is_wp_error( $res ) ) {
        // Locally Callboard is absent, so a wrong password surfaces as signin_unavailable.
        if ( in_array( $res->get_error_code(), [ 'bad_password', 'signin_unavailable' ], true ) ) set_transient( $key, $bad + 1, 30 * MINUTE_IN_SECONDS );
    } elseif ( $bad ) {
        delete_transient( $key );
    }
    return $res;
}

function tlt_inv_try_login( WP_REST_Request $req ) {
    $in = (array) $req->get_json_params();
    $pw = trim( (string) ( $in['password'] ?? '' ) );
    if ( $pw === '' ) return new WP_Error( 'no_password', 'Enter your password.', [ 'status' => 400 ] );

    $shared = tlt_inv_shared_password();
    if ( $shared !== '' && hash_equals( $shared, $pw ) ) {
        $name = trim( mb_substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 60 ) );
        if ( $name === '' ) return new WP_Error( 'need_name', 'What\'s your name?', [ 'status' => 422 ] );
        $u = tlt_inv_build_user( $name . ' (volunteer)', 'Volunteer', 'shared' );
        $u['mark'] = tlt_inv_shared_mark();
        $s = tlt_inv_start_session( $u );
        unset( $s['user']['mark'] );
        return tlt_inv_ok( $s );
    }

    // Local dev fallback — only on a local/development environment.
    if ( defined( 'TLT_INV_DEV_PASSWORD' ) && TLT_INV_DEV_PASSWORD !== ''
         && in_array( wp_get_environment_type(), [ 'local', 'development' ], true )
         && hash_equals( (string) TLT_INV_DEV_PASSWORD, $pw ) ) {
        $name = defined( 'TLT_INV_DEV_NAME' ) ? TLT_INV_DEV_NAME : 'Blake York';
        return tlt_inv_ok( tlt_inv_start_session( tlt_inv_build_user( $name, 'Dev', 'dev' ) ) );
    }

    if ( ! function_exists( 'tlt_callboard_login' ) ) {
        return new WP_Error( 'signin_unavailable',
            'Sign-in is unavailable right now (Callboard isn\'t active). Tell Blake.', [ 'status' => 503 ] );
    }
    $res = tlt_callboard_login( $pw );
    if ( is_wp_error( $res ) ) {
        return new WP_Error( 'signin_unavailable', 'Couldn\'t reach the staff list. Try again in a minute.', [ 'status' => 503 ] );
    }
    if ( ! $res ) return new WP_Error( 'bad_password', 'Password not recognized.', [ 'status' => 401 ] );

    $u = $res['user'];
    return tlt_inv_ok( tlt_inv_start_session( tlt_inv_build_user( $u['name'], $u['role'], 'callboard' ) ) );
}

/* ---------------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------------- */

function tlt_inv_now() { return current_time( 'mysql' ); }

function tlt_inv_log( $who, $action, $item_id = null, $detail = null, $loan_id = null ) {
    global $wpdb;
    $wpdb->insert( tlt_inv_table( 'log' ), [
        'at'      => tlt_inv_now(),
        'who'     => $who,
        'action'  => $action,
        'item_id' => $item_id,
        'loan_id' => $loan_id,
        'detail'  => $detail === null ? null : wp_json_encode( $detail ),
    ] );
}

/** Audit-by-use: any touch marks the item seen, verified if it wasn't, and no longer missing. */
function tlt_inv_touch( $item_id, $who ) {
    global $wpdb;
    $now = tlt_inv_now();
    $wpdb->query( $wpdb->prepare(
        "UPDATE " . tlt_inv_table( 'items' ) . "
            SET last_seen_at = %s, last_seen_by = %s,
                verified_at = COALESCE(verified_at, %s),
                verified_by = COALESCE(verified_by, %s),
                updated_at = IF(status = 'missing', %s, updated_at),
                status = IF(status = 'missing', 'available', status)
          WHERE id = %d",
        $now, $who, $now, $who, $now, $item_id
    ) );
}

function tlt_inv_location_map() {
    global $wpdb;
    $out = [];
    foreach ( $wpdb->get_results( "SELECT id, name, shorthand, description FROM " . tlt_inv_table( 'locations' ) ) as $l ) {
        $out[ (int) $l->id ] = $l;
    }
    return $out;
}

/* ---------------------------------------------------------------------------
 * Endpoints
 * ------------------------------------------------------------------------- */

/**
 * GET /catalog — the whole searchable catalog in one compact response, cached
 * on the phone. Rows are arrays (not objects) to keep ~3k items small:
 *   [id, name, category, tags, location_id, status, thumb, verified, public_rental, qty,
 *    condition, length_in, width_in, height_in]
 * `v` changes whenever any item changes, so the client can skip re-downloading.
 */
function tlt_inv_ep_catalog( WP_REST_Request $req ) {
    global $wpdb;
    $items  = tlt_inv_table( 'items' );
    $photos = tlt_inv_table( 'photos' );

    $v = $wpdb->get_var( "SELECT CONCAT(COUNT(*), '-', COALESCE(MAX(updated_at),'')) FROM $items" )
       . '-' . $wpdb->get_var( "SELECT COUNT(*) FROM $photos" )
       . '-' . $wpdb->get_var( "SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(COALESCE(item_id,0)+COALESCE(location_id,0)),0)) FROM " . tlt_inv_table( 'labels' ) )
       . '-' . $wpdb->get_var( "SELECT COUNT(*) FROM " . tlt_inv_table( 'label_shares' ) )
       . '-f4-' . substr( md5( (string) get_option( 'tlt_inv_aliases', '' ) ), 0, 6 );   // bump on row-shape or alias changes
    if ( $req->get_param( 'v' ) === $v ) return tlt_inv_ok( [ 'v' => $v, 'unchanged' => true ] );

    $rows = $wpdb->get_results(
        "SELECT i.id, i.name, i.category, i.tags, i.location_id, i.status, i.verified_at,
                i.public_rental, i.qty, i.sizes, i.fit, i.origin_show,
                i.item_condition, i.length_in, i.width_in, i.height_in,
                (SELECT p.file_thumb FROM $photos p WHERE p.item_id = i.id ORDER BY p.sort, p.id LIMIT 1) AS thumb
           FROM $items i
          WHERE i.status <> 'retired'
          ORDER BY i.name", ARRAY_A );

    $out = [];
    foreach ( $rows as $r ) {
        $tags = json_decode( $r['tags'] ?: '[]', true ) ?: [];
        if ( $r['sizes'] ) $tags[] = [ 't' => 'size', 'v' => $r['sizes'] ];
        if ( $r['fit'] )   $tags[] = [ 't' => 'fit',  'v' => $r['fit'] ];
        if ( $r['origin_show'] ) $tags[] = [ 't' => 'show', 'v' => $r['origin_show'] ];   // "Show specific"
        $out[] = [
            (int) $r['id'], $r['name'], $r['category'],
            array_map( fn( $t ) => $t['t'] . ':' . $t['v'], $tags ),
            $r['location_id'] ? (int) $r['location_id'] : null,
            $r['status'], $r['thumb'], $r['verified_at'] ? 1 : 0,
            (int) $r['public_rental'], (int) $r['qty'],
            $r['item_condition'],
            $r['length_in'] !== null ? (float) $r['length_in'] : null,
            $r['width_in']  !== null ? (float) $r['width_in']  : null,
            $r['height_in'] !== null ? (float) $r['height_in'] : null,
        ];
    }

    $locs = [];
    foreach ( tlt_inv_location_map() as $id => $l ) {
        $locs[ $id ] = [ $l->name, $l->shorthand, $l->description ];
    }

    // Every scannable code, so scanning works with no signal: [code, item_id, location_id].
    $codes = $wpdb->get_results(
        "SELECT code, COALESCE(item_id,0) AS i, COALESCE(location_id,0) AS l FROM " . tlt_inv_table( 'labels' ) . "
          WHERE status = 'active'
          UNION SELECT code, item_id, location_id FROM " . tlt_inv_table( 'label_shares' ), ARRAY_N );
    $codes = array_map( fn( $c ) => [ $c[0], (int) $c[1], (int) $c[2] ], $codes );

    return tlt_inv_ok( [
        'v'         => $v,
        'codes'     => $codes,
        'photoBase' => tlt_inv_photo_base()['url'],
        'locations' => $locs,
        'items'     => $out,
        // Old/alternate names → current value, e.g. "cheetah print" → "Animal print".
        'aliases'   => (object) ( json_decode( (string) get_option( 'tlt_inv_aliases', '{}' ), true ) ?: [] ),
    ] );
}

function tlt_inv_get_item( $id ) {
    global $wpdb;
    $item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . tlt_inv_table( 'items' ) . " WHERE id = %d", $id ), ARRAY_A );
    if ( ! $item ) return null;
    foreach ( [ 'tags', 'extra', 'script_meta' ] as $k ) {
        $item[ $k ] = $item[ $k ] ? json_decode( $item[ $k ], true ) : null;
    }
    $item['photos'] = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, file_web, file_thumb, width, height, caption FROM " . tlt_inv_table( 'photos' ) . " WHERE item_id = %d ORDER BY sort, id", $id ), ARRAY_A );
    $item['labels'] = $wpdb->get_results( $wpdb->prepare(
        "SELECT code, medium, status, legacy FROM " . tlt_inv_table( 'labels' ) . " WHERE item_id = %d AND status <> 'void'
          UNION SELECT code, 'legacy_barcode', 'active', 1 FROM " . tlt_inv_table( 'label_shares' ) . " WHERE item_id = %d", $id, $id ), ARRAY_A );
    $item['location'] = $item['location_id']
        ? $wpdb->get_row( $wpdb->prepare( "SELECT id, name, shorthand, description FROM " . tlt_inv_table( 'locations' ) . " WHERE id = %d", $item['location_id'] ), ARRAY_A )
        : null;
    $item['history'] = $wpdb->get_results( $wpdb->prepare(
        "SELECT at, who, action, detail FROM " . tlt_inv_table( 'log' ) . " WHERE item_id = %d ORDER BY at DESC, id DESC LIMIT 50", $id ), ARRAY_A );
    // Leave the raw Airtable leftovers out of the phone payload; admins can ask for them.
    unset( $item['extra'] );
    return $item;
}

function tlt_inv_ep_item( WP_REST_Request $req ) {
    $item = tlt_inv_get_item( (int) $req['id'] );
    if ( ! $item ) return new WP_Error( 'not_found', 'Item not found.', [ 'status' => 404 ] );
    $item['photoBase'] = tlt_inv_photo_base()['url'];
    return tlt_inv_ok( $item );
}

/** Fields an editor may change from the phone, with their sanitizers. */
function tlt_inv_editable_fields() {
    $money = fn( $v ) => ( $v === '' || $v === null ) ? null : round( (float) $v, 2 );
    $text  = fn( $v ) => ( $v === null ) ? null : sanitize_text_field( (string) $v );
    $long  = fn( $v ) => ( $v === null ) ? null : sanitize_textarea_field( (string) $v );
    return [
        'name'             => $text,
        'category'         => fn( $v ) => in_array( $v, [ 'prop','costume','scenic','furniture','lighting','audio','asset','tool','script' ], true ) ? $v : 'prop',
        'description'      => $long,
        'notes'            => $long,
        'qty'              => fn( $v ) => max( 0, (int) $v ),
        'item_condition'   => fn( $v ) => in_array( $v, [ 'new','very_good','good','distressed','damaged','poor' ], true ) ? $v : null,
        'sizes'            => $text,
        'fit'              => $text,
        'dimensions'       => $text,
        'length_in'        => fn( $v ) => ( $v === '' || $v === null ) ? null : max( 0, round( (float) $v, 3 ) ),
        'width_in'         => fn( $v ) => ( $v === '' || $v === null ) ? null : max( 0, round( (float) $v, 3 ) ),
        'height_in'        => fn( $v ) => ( $v === '' || $v === null ) ? null : max( 0, round( (float) $v, 3 ) ),
        'origin_show'      => $text,
        'location_id'      => fn( $v ) => $v ? (int) $v : null,
        'public_rental'    => fn( $v ) => $v ? 1 : 0,
        'rental_price'     => $money,
        'replacement_cost' => $money,
        'manufacturer'     => $text,
        'model_no'         => $text,
        'serial_no'        => $text,
        'tags'             => function ( $v ) {
            if ( ! is_array( $v ) ) return null;
            $clean = [];
            foreach ( $v as $t ) {
                if ( ! is_array( $t ) || empty( $t['t'] ) || ! isset( $t['v'] ) ) continue;
                $clean[] = [ 't' => sanitize_key( $t['t'] ), 'v' => sanitize_text_field( $t['v'] ) ];
            }
            return wp_json_encode( $clean );
        },
    ];
}

/**
 * POST /items: add a new item.
 * `client_key` (random, made once per form) makes retries safe: if the phone
 * lost the reply and sends again, the same item comes back instead of a copy.
 */
function tlt_inv_ep_item_create( WP_REST_Request $req ) {
    global $wpdb;
    $user  = tlt_inv_current_user( $req );
    $items = tlt_inv_table( 'items' );
    $in    = (array) $req->get_json_params();
    $reply = fn( $id ) => tlt_inv_ok( tlt_inv_get_item( (int) $id ) + [ 'photoBase' => tlt_inv_photo_base()['url'] ] );

    $key = (string) ( $in['client_key'] ?? '' );
    if ( ! preg_match( '/^[A-Za-z0-9-]{16,40}$/', $key ) ) $key = null;
    $by_key = fn() => $key ? $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $items WHERE client_key = %s", $key ) ) : null;
    if ( $dup = $by_key() ) return $reply( $dup );

    $row = [];
    foreach ( tlt_inv_editable_fields() as $k => $san ) {
        if ( array_key_exists( $k, $in ) ) $row[ $k ] = $san( $in[ $k ] );
    }
    $row['name'] = trim( (string) ( $row['name'] ?? '' ) );
    if ( $row['name'] === '' ) return new WP_Error( 'no_name', 'Give the item a name.', [ 'status' => 400 ] );
    // Only admins set rental prices / public flag.
    if ( $user['level'] !== 'admin' ) unset( $row['rental_price'], $row['public_rental'] );

    $now = tlt_inv_now();
    // Whoever adds it has it in hand, so it starts out verified.
    $ok = $wpdb->insert( $items, $row + [
        'client_key'   => $key,
        'created_at'   => $now, 'created_by'   => $user['name'],
        'updated_at'   => $now, 'updated_by'   => $user['name'],
        'verified_at'  => $now, 'verified_by'  => $user['name'],
        'last_seen_at' => $now, 'last_seen_by' => $user['name'],
    ] );
    if ( ! $ok ) {
        if ( $dup = $by_key() ) return $reply( $dup );   // the same add arrived twice at once
        return new WP_Error( 'save_failed', "Couldn't save that item. Try shortening the longest field.", [ 'status' => 500 ] );
    }
    $id = (int) $wpdb->insert_id;
    tlt_inv_log( $user['name'], 'create', $id );
    $label = isset( $in['label_code'] ) ? tlt_inv_attach_label( (string) $in['label_code'], $id, $user['name'] ) : true;
    $res   = tlt_inv_get_item( $id ) + [ 'photoBase' => tlt_inv_photo_base()['url'] ];
    if ( is_wp_error( $label ) ) $res['label_error'] = $label->get_error_message();
    return tlt_inv_ok( $res );
}

/* ---------------------------------------------------------------------------
 * Barcodes: put a scanned code on an item
 * ------------------------------------------------------------------------- */

/** True, or WP_Error when the code is unusable or already belongs to something. */
function tlt_inv_attach_label( $code, $item_id, $who ) {
    global $wpdb;
    $labels = tlt_inv_table( 'labels' );
    $code   = trim( sanitize_text_field( $code ) );
    if ( $code === '' || mb_strlen( $code ) > 100 ) return new WP_Error( 'bad_code', 'That barcode can\'t be used.', [ 'status' => 400 ] );
    if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . tlt_inv_table( 'items' ) . " WHERE id = %d AND status <> 'retired'", $item_id ) ) ) {
        return new WP_Error( 'not_found', 'Item not found.', [ 'status' => 404 ] );
    }
    $set = [ 'item_id' => $item_id, 'status' => 'active', 'assigned_at' => tlt_inv_now(), 'assigned_by' => $who ];
    $old = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $labels WHERE code = %s", $code ) );
    if ( $old && (int) $old->item_id === $item_id && $old->status === 'active' ) return true;   // already done
    $taken = new WP_Error( 'code_taken', "Barcode $code is already on something else.", [ 'status' => 409 ] );
    if ( $old ) {
        if ( $old->status !== 'unassigned' || $old->item_id || $old->location_id ) return $taken;
        $n = $wpdb->query( $wpdb->prepare(
            "UPDATE $labels SET item_id = %d, status = 'active', assigned_at = %s, assigned_by = %s
              WHERE code = %s AND status = 'unassigned' AND item_id IS NULL AND location_id IS NULL",
            $item_id, $set['assigned_at'], $who, $code ) );
    } else {
        $n = $wpdb->insert( $labels, $set + [ 'code' => $code, 'medium' => 'legacy_barcode', 'legacy' => 1 ] );
    }
    if ( ! $n ) return $taken;   // someone else claimed it first
    tlt_inv_log( $who, 'label', $item_id, [ 'code' => $code ] );
    tlt_inv_bump( $item_id, $who );
    tlt_inv_touch( $item_id, $who );
    return true;
}

/** POST /labels/attach { code, item_id } */
function tlt_inv_ep_label_attach( WP_REST_Request $req ) {
    $user = tlt_inv_current_user( $req );
    $in   = (array) $req->get_json_params();
    $id   = (int) ( $in['item_id'] ?? 0 );
    $ok   = tlt_inv_attach_label( (string) ( $in['code'] ?? '' ), $id, $user['name'] );
    if ( is_wp_error( $ok ) ) return $ok;
    return tlt_inv_ok( tlt_inv_get_item( $id ) + [ 'photoBase' => tlt_inv_photo_base()['url'] ] );
}

/* ---------------------------------------------------------------------------
 * Shelf checks
 * ------------------------------------------------------------------------- */

/**
 * POST /audits: finish a shelf check.
 *   client_key, location_ids[], location_name, started (epoch seconds),
 *   found[], elsewhere[] (seen here, listed on another shelf), move[] (subset of
 *   elsewhere to relocate here; editors only), missing[], unknown[] (codes)
 * Everything seen is verified. "missing" is only a follow-up mark: it is set on
 * items that are still listed here and nobody has seen since the check began.
 */
function tlt_inv_ep_audit_finish( WP_REST_Request $req ) {
    global $wpdb;
    $user   = tlt_inv_current_user( $req );
    $in     = (array) $req->get_json_params();
    $items  = tlt_inv_table( 'items' );
    $audits = tlt_inv_table( 'audits' );

    $key = (string) ( $in['client_key'] ?? '' );
    if ( ! preg_match( '/^[A-Za-z0-9-]{16,40}$/', $key ) ) return new WP_Error( 'bad_key', 'Couldn\'t save that check.', [ 'status' => 400 ] );
    $ids  = fn( $k ) => array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) ( $in[ $k ] ?? [] ) ) ) ) ), 0, 3000 );
    $locs = $ids( 'location_ids' );
    if ( ! $locs ) return new WP_Error( 'no_location', 'Pick a shelf first.', [ 'status' => 400 ] );
    $name  = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM " . tlt_inv_table( 'locations' ) . " WHERE id = %d", $locs[0] ) );
    if ( $name === null ) return new WP_Error( 'no_location', 'That shelf doesn\'t exist any more.', [ 'status' => 404 ] );
    $move = array_values( array_intersect( $ids( 'move' ), $ids( 'elsewhere' ) ) );
    if ( $move && TLT_INV_LEVELS[ $user['level'] ] < TLT_INV_LEVELS['editor'] ) {
        return new WP_Error( 'forbidden', 'Only editors can move items to another shelf.', [ 'status' => 403 ] );
    }

    $now     = tlt_inv_now();
    $started = min( time(), max( 0, (int) ( $in['started'] ?? 0 ) ) ) ?: time();
    $started = wp_date( 'Y-m-d H:i:s', $started );
    $unknown = array_slice( array_map( 'sanitize_text_field', array_filter( (array) ( $in['unknown'] ?? [] ), 'is_string' ) ), 0, 200 );

    $wpdb->query( 'START TRANSACTION' );
    $hide = $wpdb->suppress_errors( true );   // a duplicate key here just means a retry
    $new  = $wpdb->insert( $audits, [ 'client_key' => $key, 'location_id' => $locs[0], 'location_name' => $name,
        'started_at' => $started, 'finished_at' => $now, 'finished_by' => $user['name'] ] );
    $wpdb->suppress_errors( $hide );
    if ( ! $new ) {
        $wpdb->query( 'ROLLBACK' );
        $old = $wpdb->get_var( $wpdb->prepare( "SELECT result FROM $audits WHERE client_key = %s", $key ) );
        return $old !== null ? tlt_inv_ok( json_decode( $old, true ) )
                             : new WP_Error( 'save_failed', 'Couldn\'t save that check. Try again.', [ 'status' => 500 ] );
    }
    $audit_id = (int) $wpdb->insert_id;

    $res = [ 'found' => [], 'elsewhere' => [], 'moved' => [], 'missing' => [], 'unknown' => $unknown ];
    foreach ( [ 'found', 'elsewhere' ] as $kind ) {
        foreach ( $ids( $kind ) as $id ) {
            $it = $wpdb->get_row( $wpdb->prepare( "SELECT id, location_id, verified_at FROM $items WHERE id = %d AND status <> 'retired'", $id ) );
            if ( ! $it ) continue;
            tlt_inv_touch( $id, $user['name'] );
            tlt_inv_bump( $id, $user['name'] );
            $d = [ 'audit' => $audit_id, 'location' => $name ];
            if ( ! $it->verified_at ) $d['verified'] = 1;
            tlt_inv_log( $user['name'], 'shelf_seen', $id, $d );
            $res[ $kind ][] = $id;
            if ( in_array( $id, $move, true ) && (int) $it->location_id !== $locs[0] ) {
                $wpdb->update( $items, [ 'location_id' => $locs[0] ], [ 'id' => $id ] );
                tlt_inv_log( $user['name'], 'edit', $id, [ 'before' => [ 'location_id' => $it->location_id ], 'after' => [ 'location_id' => $locs[0] ], 'audit' => $audit_id ] );
                $res['moved'][] = $id;
            }
        }
    }
    $in_locs = implode( ',', $locs );   // ints
    foreach ( array_diff( $ids( 'missing' ), $res['found'], $res['elsewhere'] ) as $id ) {
        $n = $wpdb->query( $wpdb->prepare(
            "UPDATE $items SET status = 'missing', updated_at = %s, updated_by = %s
              WHERE id = %d AND status = 'available' AND location_id IN ($in_locs)
                AND (last_seen_at IS NULL OR last_seen_at < %s)", $now, $user['name'], $id, $started ) );
        if ( $n ) {
            tlt_inv_log( $user['name'], 'missing', $id, [ 'audit' => $audit_id, 'location' => $name ] );
            $res['missing'][] = $id;
        }
    }
    $saved = $wpdb->update( $audits, [ 'result' => wp_json_encode( $res ) ], [ 'id' => $audit_id ] );
    if ( $saved === false ) {
        $wpdb->query( 'ROLLBACK' );
        return new WP_Error( 'save_failed', 'Couldn\'t save that check. Try again.', [ 'status' => 500 ] );
    }
    $wpdb->query( 'COMMIT' );
    return tlt_inv_ok( $res );
}

/** GET /audits: the latest finished checks. */
function tlt_inv_ep_audits( WP_REST_Request $req ) {
    global $wpdb;
    $out = [];
    foreach ( $wpdb->get_results( "SELECT * FROM " . tlt_inv_table( 'audits' ) . " ORDER BY finished_at DESC, id DESC LIMIT 30" ) as $a ) {
        $r = json_decode( (string) $a->result, true ) ?: [];
        $out[] = [ 'location' => $a->location_name, 'at' => $a->finished_at, 'by' => $a->finished_by,
            'found' => count( $r['found'] ?? [] ), 'missing' => count( $r['missing'] ?? [] ), 'elsewhere' => count( $r['elsewhere'] ?? [] ) ];
    }
    return tlt_inv_ok( $out );
}

function tlt_inv_ep_item_update( WP_REST_Request $req ) {
    global $wpdb;
    $user = tlt_inv_current_user( $req );
    $id   = (int) $req['id'];
    $old  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . tlt_inv_table( 'items' ) . " WHERE id = %d", $id ), ARRAY_A );
    if ( ! $old ) return new WP_Error( 'not_found', 'Item not found.', [ 'status' => 404 ] );

    $in      = (array) $req->get_json_params();
    $fields  = tlt_inv_editable_fields();
    $changes = [];
    foreach ( $fields as $k => $san ) {
        if ( ! array_key_exists( $k, $in ) ) continue;
        $new = $san( $in[ $k ] );
        $was = $old[ $k ];
        // Tags are JSON; compare decoded so formatting differences don't count as edits.
        if ( $k === 'tags' ) $was = wp_json_encode( json_decode( (string) $was, true ) ?: [] );
        // Numbers come back from MySQL as "7.000"; compare numerically so 7 == "7.000".
        if ( ( is_int( $new ) || is_float( $new ) ) && $was !== null && $was !== '' && is_numeric( $was ) ) {
            if ( abs( (float) $new - (float) $was ) < 0.0005 ) continue;
        }
        if ( (string) $new !== (string) $was ) $changes[ $k ] = $new;
    }
    // Only admins set rental prices / public flag.
    if ( $user['level'] !== 'admin' ) unset( $changes['rental_price'], $changes['public_rental'] );

    if ( $changes ) {
        $changes['updated_at'] = tlt_inv_now();
        $changes['updated_by'] = $user['name'];
        $wpdb->update( tlt_inv_table( 'items' ), $changes, [ 'id' => $id ] );
        $before = array_intersect_key( $old, $changes );
        unset( $before['updated_at'], $before['updated_by'] );
        tlt_inv_log( $user['name'], 'edit', $id, [ 'before' => $before, 'after' => array_diff_key( $changes, [ 'updated_at' => 1, 'updated_by' => 1 ] ) ] );
    }
    tlt_inv_touch( $id, $user['name'] );
    return tlt_inv_ok( tlt_inv_get_item( $id ) + [ 'photoBase' => tlt_inv_photo_base()['url'] ] );
}

/** POST /items/{id}/seen — "I'm looking at it": audit-by-use verification. */
function tlt_inv_ep_item_seen( WP_REST_Request $req ) {
    global $wpdb;
    $user = tlt_inv_current_user( $req );
    $id   = (int) $req['id'];
    $row  = $wpdb->get_row( $wpdb->prepare( "SELECT verified_at, status FROM " . tlt_inv_table( 'items' ) . " WHERE id = %d", $id ) );
    if ( ! $row ) return new WP_Error( 'not_found', 'Item not found.', [ 'status' => 404 ] );
    tlt_inv_touch( $id, $user['name'] );
    if ( $row->status === 'missing' ) tlt_inv_log( $user['name'], 'found', $id );
    if ( ! $row->verified_at ) {
        // Bump updated_at so phones pick up the new verified state on next catalog sync.
        $wpdb->update( tlt_inv_table( 'items' ), [ 'updated_at' => tlt_inv_now() ], [ 'id' => $id ] );
        tlt_inv_log( $user['name'], 'verify', $id );
    }
    return tlt_inv_ok( [ 'verified' => true ] );
}

/* ---------------------------------------------------------------------------
 * Remove (retire) / restore / permanently delete
 * ------------------------------------------------------------------------- */

const TLT_INV_RETIRE_REASONS = [
    'sold'      => 'Sold',
    'donated'   => 'Donated',
    'trashed'   => 'Thrown away',
    'broken'    => 'Broken beyond repair',
    'lost'      => 'Lost / missing',
    'mistake'   => 'Added by mistake / duplicate',
];

function tlt_inv_bump( $item_id, $who ) {
    global $wpdb;
    $wpdb->update( tlt_inv_table( 'items' ), [ 'updated_at' => tlt_inv_now(), 'updated_by' => $who ], [ 'id' => $item_id ] );
}

/**
 * POST /items/{id}/remove { reason, note }
 * Every reason except "mistake" RETIRES the item: hidden from search, but the
 * record + history stay (they feed the purge/usage reports). "mistake" deletes
 * it for real, including its photos, and frees its labels.
 */
function tlt_inv_ep_item_remove( WP_REST_Request $req ) {
    global $wpdb;
    $user   = tlt_inv_current_user( $req );
    $id     = (int) $req['id'];
    $in     = (array) $req->get_json_params();
    $reason = (string) ( $in['reason'] ?? '' );
    $note   = sanitize_textarea_field( (string) ( $in['note'] ?? '' ) );
    if ( ! isset( TLT_INV_RETIRE_REASONS[ $reason ] ) ) {
        return new WP_Error( 'bad_reason', 'Pick a reason.', [ 'status' => 400 ] );
    }
    $item = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, airtable_id FROM " . tlt_inv_table( 'items' ) . " WHERE id = %d", $id ) );
    if ( ! $item ) return new WP_Error( 'not_found', 'Item not found.', [ 'status' => 404 ] );

    if ( $reason === 'mistake' ) {
        if ( $item->airtable_id ) {
            $wpdb->replace( tlt_inv_table( 'tombstones' ), [
                'airtable_id' => $item->airtable_id, 'deleted_at' => tlt_inv_now(), 'deleted_by' => $user['name'],
            ] );
        }
        foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM " . tlt_inv_table( 'photos' ) . " WHERE item_id = %d", $id ) ) as $pid ) {
            tlt_inv_delete_photo_row( (int) $pid );
        }
        $wpdb->update( tlt_inv_table( 'labels' ),
            [ 'item_id' => null, 'status' => 'unassigned', 'assigned_at' => null, 'assigned_by' => null ],
            [ 'item_id' => $id ] );
        $wpdb->delete( tlt_inv_table( 'label_shares' ), [ 'item_id' => $id ] );
        $wpdb->delete( tlt_inv_table( 'items' ), [ 'id' => $id ] );
        tlt_inv_log( $user['name'], 'delete', null, [ 'item_id' => $id, 'name' => $item->name, 'note' => $note ] );
        return tlt_inv_ok( [ 'deleted' => true ] );
    }

    $wpdb->update( tlt_inv_table( 'items' ), [
        'status'        => 'retired',
        'retired_at'    => tlt_inv_now(),
        'retired_by'    => $user['name'],
        'retire_reason' => $reason,
        'updated_at'    => tlt_inv_now(),
        'updated_by'    => $user['name'],
    ], [ 'id' => $id ] );
    tlt_inv_log( $user['name'], 'retire', $id, [ 'reason' => $reason, 'note' => $note ] );
    return tlt_inv_ok( [ 'retired' => true ] );
}

/** POST /items/{id}/restore — undo a retire. */
function tlt_inv_ep_item_restore( WP_REST_Request $req ) {
    global $wpdb;
    $user = tlt_inv_current_user( $req );
    $id   = (int) $req['id'];
    $n = $wpdb->update( tlt_inv_table( 'items' ), [
        'status' => 'available', 'retired_at' => null, 'retired_by' => null, 'retire_reason' => null,
        'updated_at' => tlt_inv_now(), 'updated_by' => $user['name'],
    ], [ 'id' => $id, 'status' => 'retired' ] );
    if ( ! $n ) return new WP_Error( 'not_found', 'Nothing to restore.', [ 'status' => 404 ] );
    tlt_inv_log( $user['name'], 'restore', $id );
    return tlt_inv_ok( tlt_inv_get_item( $id ) + [ 'photoBase' => tlt_inv_photo_base()['url'] ] );
}

/* ---------------------------------------------------------------------------
 * Photos: add / replace / delete / make main
 * ------------------------------------------------------------------------- */

function tlt_inv_delete_photo_row( $pid ) {
    global $wpdb;
    $p = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . tlt_inv_table( 'photos' ) . " WHERE id = %d", $pid ) );
    if ( ! $p ) return null;
    $dir = tlt_inv_photo_base()['dir'];
    foreach ( [ $p->file_web, $p->file_thumb ] as $f ) {
        $f = basename( (string) $f );                 // never follow a path out of the folder
        if ( $f !== '' && is_file( $dir . $f ) ) @unlink( $dir . $f );
    }
    $wpdb->delete( tlt_inv_table( 'photos' ), [ 'id' => $pid ] );
    return $p;
}

/** Resize an uploaded image into web + thumb JPEGs. Returns [web, thumb, w, h] or WP_Error. */
function tlt_inv_store_upload( $tmp_path ) {
    $info = @getimagesize( $tmp_path );
    if ( ! $info || ! in_array( $info[2], [ IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF ], true ) ) {
        return new WP_Error( 'bad_image', 'That file isn\'t a photo we can use (JPEG, PNG or WebP).', [ 'status' => 400 ] );
    }
    $base = tlt_inv_photo_base();
    wp_mkdir_p( $base['dir'] );
    $stem = bin2hex( random_bytes( 12 ) );
    $out  = [ 'web' => [ "$stem.jpg", 1600, 82 ], 'thumb' => [ "{$stem}_t.jpg", 400, 72 ] ];
    $size = [ null, null ];
    foreach ( $out as $kind => [ $name, $max, $q ] ) {
        $ed = wp_get_image_editor( $tmp_path );
        if ( is_wp_error( $ed ) ) return $ed;
        if ( method_exists( $ed, 'maybe_exif_rotate' ) ) $ed->maybe_exif_rotate();
        $ed->resize( $max, $max, false );
        $ed->set_quality( $q );
        $saved = $ed->save( $base['dir'] . $name, 'image/jpeg' );
        if ( is_wp_error( $saved ) ) return $saved;
        if ( $kind === 'web' ) $size = [ $saved['width'], $saved['height'] ];
    }
    return [ $out['web'][0], $out['thumb'][0], $size[0], $size[1] ];
}

/**
 * POST /items/{id}/photos  (multipart: photo=<file>, replace=<photo id>?)
 * Adds a photo to the end, or swaps the file of an existing photo in place.
 */
function tlt_inv_ep_photo_upload( WP_REST_Request $req ) {
    global $wpdb;
    $user  = tlt_inv_current_user( $req );
    $id    = (int) $req['id'];
    if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . tlt_inv_table( 'items' ) . " WHERE id = %d", $id ) ) ) {
        return new WP_Error( 'not_found', 'Item not found.', [ 'status' => 404 ] );
    }
    $files = $req->get_file_params();
    if ( empty( $files['photo']['tmp_name'] ) || ! is_uploaded_file( $files['photo']['tmp_name'] ) ) {
        return new WP_Error( 'no_file', 'No photo received.', [ 'status' => 400 ] );
    }
    $stored = tlt_inv_store_upload( $files['photo']['tmp_name'] );
    if ( is_wp_error( $stored ) ) return $stored;
    [ $web, $thumb, $w, $h ] = $stored;

    $replace = (int) $req->get_param( 'replace' );
    $photos  = tlt_inv_table( 'photos' );
    if ( $replace ) {
        $old = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $photos WHERE id = %d AND item_id = %d", $replace, $id ) );
        if ( ! $old ) return new WP_Error( 'not_found', 'Photo not found.', [ 'status' => 404 ] );
        $dir = tlt_inv_photo_base()['dir'];
        foreach ( [ $old->file_web, $old->file_thumb ] as $f ) {
            $f = basename( (string) $f );
            if ( $f !== '' && is_file( $dir . $f ) ) @unlink( $dir . $f );
        }
        $wpdb->update( $photos, [ 'file_web' => $web, 'file_thumb' => $thumb, 'width' => $w, 'height' => $h,
            'airtable_att_id' => null ], [ 'id' => $replace ] );
        tlt_inv_log( $user['name'], 'photo_replace', $id );
    } else {
        $sort = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(sort), -1) + 1 FROM $photos WHERE item_id = %d", $id ) );
        $wpdb->insert( $photos, [ 'item_id' => $id, 'sort' => $sort, 'file_web' => $web, 'file_thumb' => $thumb,
            'width' => $w, 'height' => $h, 'created_at' => tlt_inv_now() ] );
        tlt_inv_log( $user['name'], 'photo_add', $id );
    }
    tlt_inv_bump( $id, $user['name'] );
    tlt_inv_touch( $id, $user['name'] );   // photographing it means someone has it in hand
    return tlt_inv_ok( tlt_inv_get_item( $id ) + [ 'photoBase' => tlt_inv_photo_base()['url'] ] );
}

/** DELETE /photos/{pid} */
function tlt_inv_ep_photo_delete( WP_REST_Request $req ) {
    $user = tlt_inv_current_user( $req );
    $p    = tlt_inv_delete_photo_row( (int) $req['pid'] );
    if ( ! $p ) return new WP_Error( 'not_found', 'Photo not found.', [ 'status' => 404 ] );
    tlt_inv_log( $user['name'], 'photo_delete', (int) $p->item_id );
    tlt_inv_bump( (int) $p->item_id, $user['name'] );
    return tlt_inv_ok( tlt_inv_get_item( (int) $p->item_id ) + [ 'photoBase' => tlt_inv_photo_base()['url'] ] );
}

/** POST /photos/{pid}/main — make this the first (search-result) photo. */
function tlt_inv_ep_photo_main( WP_REST_Request $req ) {
    global $wpdb;
    $user   = tlt_inv_current_user( $req );
    $photos = tlt_inv_table( 'photos' );
    $p = $wpdb->get_row( $wpdb->prepare( "SELECT id, item_id FROM $photos WHERE id = %d", (int) $req['pid'] ) );
    if ( ! $p ) return new WP_Error( 'not_found', 'Photo not found.', [ 'status' => 404 ] );
    $ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $photos WHERE item_id = %d ORDER BY sort, id", $p->item_id ) );
    $ids = array_merge( [ (int) $p->id ], array_values( array_diff( array_map( 'intval', $ids ), [ (int) $p->id ] ) ) );
    foreach ( $ids as $i => $pid ) $wpdb->update( $photos, [ 'sort' => $i ], [ 'id' => $pid ] );
    tlt_inv_log( $user['name'], 'photo_main', (int) $p->item_id );
    tlt_inv_bump( (int) $p->item_id, $user['name'] );
    return tlt_inv_ok( tlt_inv_get_item( (int) $p->item_id ) + [ 'photoBase' => tlt_inv_photo_base()['url'] ] );
}

function tlt_inv_ep_stats( WP_REST_Request $req ) {
    global $wpdb;
    $items = tlt_inv_table( 'items' );
    return tlt_inv_ok( [
        'total'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $items WHERE status <> 'retired'" ),
        'verified' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $items WHERE status <> 'retired' AND verified_at IS NOT NULL" ),
        'byCategory' => $wpdb->get_results( "SELECT category, COUNT(*) n FROM $items WHERE status <> 'retired' GROUP BY category ORDER BY n DESC", ARRAY_A ),
    ] );
}

add_action( 'rest_api_init', function () {
    $ns = TLT_INV_NS;
    register_rest_route( $ns, '/login', [
        'methods' => 'POST', 'callback' => 'tlt_inv_ep_login', 'permission_callback' => '__return_true',
    ] );
    register_rest_route( $ns, '/me', [
        'methods' => 'GET', 'permission_callback' => tlt_inv_need( 'volunteer' ),
        'callback' => fn( $req ) => tlt_inv_ok( tlt_inv_current_user( $req ) ),
    ] );
    register_rest_route( $ns, '/catalog', [
        'methods' => 'GET', 'callback' => 'tlt_inv_ep_catalog', 'permission_callback' => tlt_inv_need( 'volunteer' ),
    ] );
    register_rest_route( $ns, '/stats', [
        'methods' => 'GET', 'callback' => 'tlt_inv_ep_stats', 'permission_callback' => tlt_inv_need( 'volunteer' ),
    ] );
    register_rest_route( $ns, '/labels/attach', [
        'methods' => 'POST', 'callback' => 'tlt_inv_ep_label_attach', 'permission_callback' => tlt_inv_need( 'editor' ),
    ] );
    register_rest_route( $ns, '/audits', [
        [ 'methods' => 'GET',  'callback' => 'tlt_inv_ep_audits',       'permission_callback' => tlt_inv_need( 'volunteer' ) ],
        [ 'methods' => 'POST', 'callback' => 'tlt_inv_ep_audit_finish', 'permission_callback' => tlt_inv_need( 'volunteer' ) ],
    ] );
    register_rest_route( $ns, '/items', [
        'methods' => 'POST', 'callback' => 'tlt_inv_ep_item_create', 'permission_callback' => tlt_inv_need( 'editor' ),
    ] );
    register_rest_route( $ns, '/items/(?P<id>\d+)', [
        [ 'methods' => 'GET',  'callback' => 'tlt_inv_ep_item',        'permission_callback' => tlt_inv_need( 'volunteer' ) ],
        [ 'methods' => 'POST', 'callback' => 'tlt_inv_ep_item_update', 'permission_callback' => tlt_inv_need( 'editor' ) ],
    ] );
    register_rest_route( $ns, '/items/(?P<id>\d+)/seen', [
        'methods' => 'POST', 'callback' => 'tlt_inv_ep_item_seen', 'permission_callback' => tlt_inv_need( 'volunteer' ),
    ] );
    register_rest_route( $ns, '/items/(?P<id>\d+)/remove', [
        'methods' => 'POST', 'callback' => 'tlt_inv_ep_item_remove', 'permission_callback' => tlt_inv_need( 'admin' ),
    ] );
    register_rest_route( $ns, '/items/(?P<id>\d+)/restore', [
        'methods' => 'POST', 'callback' => 'tlt_inv_ep_item_restore', 'permission_callback' => tlt_inv_need( 'admin' ),
    ] );
    register_rest_route( $ns, '/items/(?P<id>\d+)/photos', [
        'methods' => 'POST', 'callback' => 'tlt_inv_ep_photo_upload', 'permission_callback' => tlt_inv_need( 'editor' ),
    ] );
    register_rest_route( $ns, '/photos/(?P<pid>\d+)', [
        'methods' => 'DELETE', 'callback' => 'tlt_inv_ep_photo_delete', 'permission_callback' => tlt_inv_need( 'editor' ),
    ] );
    register_rest_route( $ns, '/photos/(?P<pid>\d+)/main', [
        'methods' => 'POST', 'callback' => 'tlt_inv_ep_photo_main', 'permission_callback' => tlt_inv_need( 'editor' ),
    ] );
} );

// The REST API must never be page-cached (Cloudways FPC / Varnish).
add_filter( 'rest_post_dispatch', function ( $res, $server, $req ) {
    if ( strpos( $req->get_route(), '/' . TLT_INV_NS ) === 0 && $res instanceof WP_REST_Response ) {
        $res->header( 'Cache-Control', 'no-store, private' );
    }
    return $res;
}, 10, 3 );
