<?php
/**
 * Password + session auth for CallScript.
 *
 * Model
 *   - One shared password, stored as a WP password hash in the wp_options key
 *     `callscript_password_hash`. Compared with wp_check_password on login.
 *   - Successful login writes a 64-char random token to wp_callscript_sessions,
 *     sets an HttpOnly SameSite=Lax cookie for TLT_CALLSCRIPT_SESSION_TTL, and
 *     returns { ok:true } to the caller.
 *   - Every API call re-validates the cookie against the sessions table. Missing
 *     or unknown token → 401. Valid → last_seen_at bumped so we can prune
 *     idle sessions later.
 *   - Logout clears the cookie + row.
 *
 * Password change: done from the WP admin page (see admin.php). The API does not
 * expose a change-password endpoint; that keeps the attack surface small.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class TLT_CallScript_Auth {

	/**
	 * Check a plain-text password. Returns:
	 *   'admin' if it matches the admin password (unlocks private workspace),
	 *   'user'  if it matches the shared password,
	 *   false   if it matches neither.
	 * (Admin is checked first so someone who happens to reuse the shared password
	 * on both fields still gets the elevated tier.)
	 */
	public static function check_password( $plain ) {
		$plain = (string) $plain;
		$admin = get_option( 'callscript_admin_password_hash', '' );
		if ( $admin && wp_check_password( $plain, $admin ) ) return 'admin';
		$user = get_option( 'callscript_password_hash', '' );
		if ( $user  && wp_check_password( $plain, $user  ) ) return 'user';
		return false;
	}

	/** Set a new shared password. Called from the admin page. */
	public static function set_password( $plain ) {
		update_option( 'callscript_password_hash', wp_hash_password( (string) $plain ) );
		update_option( 'callscript_password_is_default', 0 );
	}
	/** Set a new admin password. */
	public static function set_admin_password( $plain ) {
		update_option( 'callscript_admin_password_hash', wp_hash_password( (string) $plain ) );
		update_option( 'callscript_admin_password_is_default', 0 );
	}

	/** Create a new session, write the cookie, return the token. $tier = 'user' | 'admin'. */
	public static function begin_session( $tier = 'user' ) {
		global $wpdb;
		$token = bin2hex( random_bytes( 32 ) );
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			TLT_CallScript_Schema::sessions_table(),
			[
				'token'        => $token,
				'is_admin'     => ( $tier === 'admin' ) ? 1 : 0,
				'created_at'   => $now,
				'last_seen_at' => $now,
				'user_agent'   => substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 255 ),
			],
			[ '%s', '%d', '%s', '%s', '%s' ]
		);
		self::send_cookie( $token );
		return $token;
	}

	/** Read the session cookie and return its row if valid, else null. */
	public static function current_session() {
		$token = $_COOKIE[ TLT_CALLSCRIPT_COOKIE ] ?? '';
		if ( ! $token || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) return null;
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . TLT_CallScript_Schema::sessions_table() . " WHERE token = %s",
			$token
		), ARRAY_A );
		if ( ! $row ) return null;
		// Expired?
		$age = time() - strtotime( $row['last_seen_at'] . ' UTC' );
		if ( $age > TLT_CALLSCRIPT_SESSION_TTL ) {
			self::end_session( $token );
			return null;
		}
		// Bump last_seen (throttled — at most once/minute per token).
		if ( $age > 60 ) {
			$wpdb->update(
				TLT_CallScript_Schema::sessions_table(),
				[ 'last_seen_at' => current_time( 'mysql', true ) ],
				[ 'token' => $token ],
				[ '%s' ], [ '%s' ]
			);
		}
		return $row;
	}

	/** Kill a specific session (defaults to current). */
	public static function end_session( $token = null ) {
		if ( $token === null ) {
			$token = $_COOKIE[ TLT_CALLSCRIPT_COOKIE ] ?? '';
		}
		if ( $token ) {
			global $wpdb;
			$wpdb->delete( TLT_CallScript_Schema::sessions_table(), [ 'token' => $token ], [ '%s' ] );
		}
		self::clear_cookie();
	}

	/** WP REST auth guard — pass to permission_callback on protected endpoints. */
	public static function require_session_permission() {
		$s = self::current_session();
		if ( $s ) return true;
		return new WP_Error(
			'callscript_auth_required',
			'Not signed in.',
			[ 'status' => 401 ]
		);
	}

	/* ---------- Cookie helpers ---------- */

	protected static function send_cookie( $token ) {
		$secure = is_ssl();
		if ( function_exists( 'setcookie' ) && ! headers_sent() ) {
			setcookie(
				TLT_CALLSCRIPT_COOKIE,
				$token,
				[
					'expires'  => time() + TLT_CALLSCRIPT_SESSION_TTL,
					'path'     => '/',
					'secure'   => $secure,
					'httponly' => true,
					'samesite' => 'Lax',
				]
			);
			$_COOKIE[ TLT_CALLSCRIPT_COOKIE ] = $token; // available same-request
		}
	}

	protected static function clear_cookie() {
		if ( function_exists( 'setcookie' ) && ! headers_sent() ) {
			setcookie(
				TLT_CALLSCRIPT_COOKIE,
				'',
				[
					'expires'  => time() - 3600,
					'path'     => '/',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				]
			);
		}
		unset( $_COOKIE[ TLT_CALLSCRIPT_COOKIE ] );
	}
}
