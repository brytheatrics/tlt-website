<?php
/**
 * Database tables + uploads directory for CallScript.
 *
 * Tables (all prefixed):
 *   wp_callscript_shows      — one row per script
 *   wp_callscript_states     — current cue/block/bookmark JSON per show (1:1)
 *   wp_callscript_snapshots  — timestamped history of states (many-to-1)
 *   wp_callscript_sessions   — active login tokens
 *
 * Uploads:
 *   wp-content/uploads/callscript/{show_id}.pdf
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class TLT_CallScript_Schema {

	public static function shows_table()     { global $wpdb; return $wpdb->prefix . 'callscript_shows'; }
	public static function states_table()    { global $wpdb; return $wpdb->prefix . 'callscript_states'; }
	public static function snapshots_table() { global $wpdb; return $wpdb->prefix . 'callscript_snapshots'; }
	public static function sessions_table()  { global $wpdb; return $wpdb->prefix . 'callscript_sessions'; }
	public static function bugs_table()      { global $wpdb; return $wpdb->prefix . 'callscript_bugs'; }

	public static function install() {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$shows_sql = "CREATE TABLE " . self::shows_table() . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			slug VARCHAR(191) NOT NULL,
			name VARCHAR(255) NOT NULL,
			filename VARCHAR(255) NOT NULL,
			filesize BIGINT UNSIGNED NOT NULL DEFAULT 0,
			cue_count INT UNSIGNED NOT NULL DEFAULT 0,
			archived TINYINT(1) NOT NULL DEFAULT 0,
			is_private TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY slug (slug),
			KEY archived_updated (archived, updated_at),
			KEY private_updated (is_private, updated_at)
		) $charset;";
		dbDelta( $shows_sql );

		$states_sql = "CREATE TABLE " . self::states_table() . " (
			show_id BIGINT UNSIGNED NOT NULL,
			data LONGTEXT NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (show_id)
		) $charset;";
		dbDelta( $states_sql );

		$snapshots_sql = "CREATE TABLE " . self::snapshots_table() . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			show_id BIGINT UNSIGNED NOT NULL,
			taken_at DATETIME NOT NULL,
			bytes INT UNSIGNED NOT NULL DEFAULT 0,
			data LONGTEXT NOT NULL,
			PRIMARY KEY (id),
			KEY show_taken (show_id, taken_at)
		) $charset;";
		dbDelta( $snapshots_sql );

		$bugs_sql = "CREATE TABLE " . self::bugs_table() . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			reported_at DATETIME NOT NULL,
			message TEXT NOT NULL,
			show_id BIGINT UNSIGNED NULL,
			show_slug VARCHAR(191) NULL,
			page_label VARCHAR(64) NULL,
			user_agent VARCHAR(255) NOT NULL DEFAULT '',
			viewport VARCHAR(32) NOT NULL DEFAULT '',
			PRIMARY KEY (id),
			KEY reported (reported_at)
		) $charset;";
		dbDelta( $bugs_sql );

		$sessions_sql = "CREATE TABLE " . self::sessions_table() . " (
			token CHAR(64) NOT NULL,
			is_admin TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			last_seen_at DATETIME NOT NULL,
			user_agent VARCHAR(255) NOT NULL DEFAULT '',
			PRIMARY KEY (token),
			KEY last_seen (last_seen_at)
		) $charset;";
		dbDelta( $sessions_sql );

		// Create upload dir.
		$dir = self::uploads_dir();
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			// Deny direct listing.
			@file_put_contents( trailingslashit( $dir ) . 'index.html', '' );
			// .htaccess: allow direct PDF download only if the request has our session cookie
			// (checked by the REST endpoint that streams it; direct file URLs are not exposed).
			@file_put_contents(
				trailingslashit( $dir ) . '.htaccess',
				"# CallScript uploads — served only via /wp-json/callscript/v1/shows/{id}/pdf\n" .
				"Order deny,allow\nDeny from all\n"
			);
		}

		update_option( 'callscript_db_version', TLT_CALLSCRIPT_DB_VERSION );
	}

	/** Absolute filesystem path to CallScript's uploads dir. */
	public static function uploads_dir() {
		$u = wp_upload_dir();
		return trailingslashit( $u['basedir'] ) . 'callscript';
	}

	/** Absolute filesystem path for a show's PDF. */
	public static function pdf_path( $show_id ) {
		return trailingslashit( self::uploads_dir() ) . intval( $show_id ) . '.pdf';
	}
}
