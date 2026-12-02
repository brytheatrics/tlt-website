<?php
/**
 * REST API for CallScript.
 *
 * All endpoints live under /wp-json/callscript/v1/.
 *
 *   Auth
 *     POST   /auth              { password }              → { ok, name }
 *     GET    /auth                                        → { ok } (200) or 401
 *     POST   /auth/logout                                 → { ok }
 *
 *   Shows
 *     GET    /shows                                       → [ show, … ]
 *     POST   /shows              multipart: name, pdf     → show
 *     GET    /shows/{id}                                  → { show, state }
 *     PATCH  /shows/{id}         { name?, slug?, archived? } → show
 *     DELETE /shows/{id}                                  → { ok }
 *     GET    /shows/{id}/pdf                              → binary PDF (auth-gated)
 *
 *   State (cues, blocks, bookmarks, pageOrder, flags)
 *     GET    /shows/{id}/state                            → state
 *     PUT    /shows/{id}/state   { …state }               → { updatedAt }
 *
 *   Backups
 *     GET    /shows/{id}/snapshots                        → [ { id, takenAt, bytes }, … ]
 *     GET    /shows/{id}/snapshots/{sid}                  → state (full JSON)
 *     POST   /shows/{id}/snapshots/{sid}/restore          → state (newly-restored)
 *
 *   Slug lookup (for /callscript/{slug}/ deep links)
 *     GET    /shows/by-slug/{slug}                        → show (or 404)
 *
 * All endpoints (except POST /auth) require a valid session cookie.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class TLT_CallScript_API {

	const NS = 'callscript/v1';

	public static function register_routes() {
		$auth = [ 'TLT_CallScript_Auth', 'require_session_permission' ];

		register_rest_route( self::NS, '/auth', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'post_auth' ],
				'permission_callback' => '__return_true',
				'args' => [
					'password' => [ 'required' => true, 'type' => 'string' ],
				],
			],
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'get_auth' ],
				'permission_callback' => '__return_true',
			],
		] );

		register_rest_route( self::NS, '/auth/logout', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'post_logout' ],
			'permission_callback' => '__return_true',
		] );

		register_rest_route( self::NS, '/shows', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'get_shows' ],
				'permission_callback' => $auth,
			],
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'post_shows' ],
				'permission_callback' => $auth,
			],
		] );

		register_rest_route( self::NS, '/shows/by-slug/(?P<slug>[a-z0-9\-]+)', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'get_show_by_slug' ],
			'permission_callback' => $auth,
			'args' => [ 'slug' => [ 'required' => true ] ],
		] );

		register_rest_route( self::NS, '/shows/(?P<id>\d+)', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'get_show' ],
				'permission_callback' => $auth,
			],
			[
				'methods'             => 'PATCH',
				'callback'            => [ __CLASS__, 'patch_show' ],
				'permission_callback' => $auth,
			],
			[
				'methods'             => 'DELETE',
				'callback'            => [ __CLASS__, 'delete_show' ],
				'permission_callback' => $auth,
			],
		] );

		register_rest_route( self::NS, '/shows/(?P<id>\d+)/pdf', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'get_show_pdf' ],
			'permission_callback' => $auth,
		] );

		register_rest_route( self::NS, '/shows/(?P<id>\d+)/state', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'get_show_state' ],
				'permission_callback' => $auth,
			],
			[
				'methods'             => 'PUT',
				'callback'            => [ __CLASS__, 'put_show_state' ],
				'permission_callback' => $auth,
			],
		] );

		register_rest_route( self::NS, '/shows/(?P<id>\d+)/snapshots', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'get_snapshots' ],
			'permission_callback' => $auth,
		] );

		register_rest_route( self::NS, '/shows/(?P<id>\d+)/snapshots/(?P<sid>\d+)', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'get_snapshot' ],
			'permission_callback' => $auth,
		] );

		register_rest_route( self::NS, '/shows/(?P<id>\d+)/snapshots/(?P<sid>\d+)/restore', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'post_snapshot_restore' ],
			'permission_callback' => $auth,
		] );

		register_rest_route( self::NS, '/bugs', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'get_bugs' ],
				'permission_callback' => $auth,
			],
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'post_bug' ],
				'permission_callback' => $auth,
			],
		] );

		register_rest_route( self::NS, '/bugs/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'callback'            => [ __CLASS__, 'delete_bug' ],
			'permission_callback' => $auth,
		] );
	}

	/* ---------- Auth endpoints ---------- */

	public static function post_auth( WP_REST_Request $req ) {
		$pw = (string) $req->get_param( 'password' );
		$tier = TLT_CallScript_Auth::check_password( $pw );
		if ( ! $tier ) {
			// Tiny sleep to blunt trivial guessing.
			usleep( 300 * 1000 );
			return new WP_Error( 'callscript_bad_password', 'Wrong password.', [ 'status' => 401 ] );
		}
		TLT_CallScript_Auth::begin_session( $tier );
		return [ 'ok' => true, 'isAdmin' => ( $tier === 'admin' ) ];
	}

	public static function get_auth() {
		$s = TLT_CallScript_Auth::current_session();
		if ( ! $s ) return new WP_Error( 'callscript_auth_required', 'Not signed in.', [ 'status' => 401 ] );
		return [ 'ok' => true, 'isAdmin' => (bool) intval( $s['is_admin'] ?? 0 ) ];
	}

	public static function post_logout() {
		TLT_CallScript_Auth::end_session();
		return [ 'ok' => true ];
	}

	/* ---------- Shows ---------- */

	/**
	 * Fetch a show + enforce private-workspace ACL. Returns WP_Error if the show
	 * doesn't exist, or is private and the caller isn't an admin session.
	 */
	protected static function assert_show_access( $id ) {
		$show = TLT_CallScript_Shows::get( intval( $id ) );
		if ( ! $show ) return new WP_Error( 'callscript_not_found', 'Script not found.', [ 'status' => 404 ] );
		if ( ! empty( $show['isPrivate'] ) ) {
			$s = TLT_CallScript_Auth::current_session();
			if ( ! intval( $s['is_admin'] ?? 0 ) ) {
				return new WP_Error( 'callscript_not_found', 'Script not found.', [ 'status' => 404 ] );
			}
		}
		return $show;
	}

	public static function get_shows( WP_REST_Request $req ) {
		$include_archived = $req->get_param( 'archived' ) ? true : false;
		$s = TLT_CallScript_Auth::current_session();
		$is_admin = !! intval( $s['is_admin'] ?? 0 );
		return TLT_CallScript_Shows::list_shows( $include_archived, $is_admin );
	}

	public static function post_shows( WP_REST_Request $req ) {
		$files = $req->get_file_params();
		$file = $files['pdf'] ?? null;
		$name = trim( (string) $req->get_param( 'name' ) );
		$result = TLT_CallScript_Shows::create( $name, $file );
		if ( is_wp_error( $result ) ) return $result;
		return $result;
	}

	public static function get_show( WP_REST_Request $req ) {
		$show = self::assert_show_access( $req['id'] );
		if ( is_wp_error( $show ) ) return $show;
		return [
			'show'  => $show,
			'state' => TLT_CallScript_Shows::read_state( $show['id'] ),
		];
	}

	public static function get_show_by_slug( WP_REST_Request $req ) {
		$slug = strtolower( (string) $req['slug'] );
		$show = TLT_CallScript_Shows::get_by_slug( $slug );
		if ( ! $show ) return new WP_Error( 'callscript_not_found', 'Script not found.', [ 'status' => 404 ] );
		if ( ! empty( $show['isPrivate'] ) ) {
			$s = TLT_CallScript_Auth::current_session();
			if ( ! intval( $s['is_admin'] ?? 0 ) ) {
				return new WP_Error( 'callscript_not_found', 'Script not found.', [ 'status' => 404 ] );
			}
		}
		return $show;
	}

	public static function patch_show( WP_REST_Request $req ) {
		$s = TLT_CallScript_Auth::current_session();
		$is_admin = !! intval( $s['is_admin'] ?? 0 );
		$patch = [];
		foreach ( [ 'name', 'slug', 'archived' ] as $k ) {
			$v = $req->get_param( $k );
			if ( $v !== null ) $patch[ $k ] = $v;
		}
		// Flipping isPrivate is admin-only.
		$isPrivate = $req->get_param( 'isPrivate' );
		if ( $isPrivate !== null ) {
			if ( ! $is_admin ) {
				return new WP_Error( 'callscript_forbidden', 'Only admins can change private status.', [ 'status' => 403 ] );
			}
			$patch['isPrivate'] = $isPrivate;
		}
		// Non-admins can't edit private shows at all.
		$show = TLT_CallScript_Shows::get( intval( $req['id'] ) );
		if ( ! $show ) return new WP_Error( 'callscript_not_found', 'Script not found.', [ 'status' => 404 ] );
		if ( ! empty( $show['isPrivate'] ) && ! $is_admin ) {
			return new WP_Error( 'callscript_forbidden', 'This script is private.', [ 'status' => 403 ] );
		}
		$result = TLT_CallScript_Shows::update_meta( intval( $req['id'] ), $patch );
		if ( is_wp_error( $result ) ) return $result;
		return $result;
	}

	public static function delete_show( WP_REST_Request $req ) {
		$show = self::assert_show_access( $req['id'] );
		if ( is_wp_error( $show ) ) return $show;
		TLT_CallScript_Shows::delete( intval( $req['id'] ) );
		return [ 'ok' => true ];
	}

	public static function get_show_pdf( WP_REST_Request $req ) {
		$show_id = intval( $req['id'] );
		$show = self::assert_show_access( $show_id );
		if ( is_wp_error( $show ) ) return $show;
		$path = TLT_CallScript_Schema::pdf_path( $show_id );
		if ( ! file_exists( $path ) ) return new WP_Error( 'callscript_no_pdf', 'PDF missing on disk.', [ 'status' => 404 ] );

		// Stream the file. We bypass WP_REST_Response since we want binary out.
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: inline; filename="' . rawurlencode( $show['filename'] ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path );
		exit;
	}

	/* ---------- State ---------- */

	public static function get_show_state( WP_REST_Request $req ) {
		$show_id = intval( $req['id'] );
		$show = self::assert_show_access( $show_id );
		if ( is_wp_error( $show ) ) return $show;
		return [
			'state'     => TLT_CallScript_Shows::read_state( $show_id ),
			'updatedAt' => $show['updatedAt'],
		];
	}

	public static function put_show_state( WP_REST_Request $req ) {
		$show_id = intval( $req['id'] );
		$show = self::assert_show_access( $show_id );
		if ( is_wp_error( $show ) ) return $show;

		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'callscript_bad_body', 'State body must be JSON object.', [ 'status' => 400 ] );
		}

		// Sanity cap — a single state blob over 5 MB is almost certainly wrong.
		$json = wp_json_encode( $body );
		if ( strlen( $json ) > 5 * 1024 * 1024 ) {
			return new WP_Error( 'callscript_state_too_big', 'State payload too large.', [ 'status' => 413 ] );
		}

		$now = TLT_CallScript_Shows::write_state( $show_id, $body );
		TLT_CallScript_Snapshots::take( $show_id, $json, $now );
		$refreshed = TLT_CallScript_Shows::get( $show_id );
		return [ 'updatedAt' => $refreshed['updatedAt'] ];
	}

	/* ---------- Snapshots ---------- */

	public static function get_snapshots( WP_REST_Request $req ) {
		$show_id = intval( $req['id'] );
		$show = self::assert_show_access( $show_id );
		if ( is_wp_error( $show ) ) return $show;
		$rows = TLT_CallScript_Snapshots::list_for_show( $show_id );
		return array_map( function ( $r ) {
			return [
				'id'      => intval( $r['id'] ),
				'takenAt' => intval( $r['taken_at'] ) * 1000,
				'bytes'   => intval( $r['bytes'] ),
			];
		}, $rows );
	}

	public static function get_snapshot( WP_REST_Request $req ) {
		$show = self::assert_show_access( $req['id'] );
		if ( is_wp_error( $show ) ) return $show;
		$snap = TLT_CallScript_Snapshots::get( intval( $req['sid'] ) );
		if ( ! $snap || intval( $snap['show_id'] ) !== intval( $req['id'] ) ) {
			return new WP_Error( 'callscript_snapshot_not_found', 'Snapshot not found.', [ 'status' => 404 ] );
		}
		$obj = json_decode( $snap['data'], true );
		return is_array( $obj ) ? $obj : new WP_Error( 'callscript_snapshot_corrupt', 'Snapshot data corrupt.', [ 'status' => 500 ] );
	}

	public static function post_snapshot_restore( WP_REST_Request $req ) {
		$show = self::assert_show_access( $req['id'] );
		if ( is_wp_error( $show ) ) return $show;
		$result = TLT_CallScript_Snapshots::restore( intval( $req['id'] ), intval( $req['sid'] ) );
		if ( is_wp_error( $result ) ) return $result;
		return [ 'state' => $result ];
	}

	/* ---------- Bug reports ---------- */

	public static function post_bug( WP_REST_Request $req ) {
		global $wpdb;
		$message = trim( (string) $req->get_param( 'message' ) );
		if ( $message === '' ) {
			return new WP_Error( 'callscript_empty_bug', 'Please describe the bug.', [ 'status' => 400 ] );
		}
		if ( strlen( $message ) > 4000 ) $message = substr( $message, 0, 4000 );
		$wpdb->insert( TLT_CallScript_Schema::bugs_table(), [
			'reported_at' => current_time( 'mysql', true ),
			'message'     => $message,
			'show_id'     => ($req->get_param('showId')  !== null) ? intval( $req->get_param('showId') ) : null,
			'show_slug'   => substr( (string) ( $req->get_param('showSlug')  ?? '' ), 0, 191 ),
			'page_label'  => substr( (string) ( $req->get_param('pageLabel') ?? '' ), 0, 64 ),
			'user_agent'  => substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 255 ),
			'viewport'    => substr( (string) ( $req->get_param('viewport')  ?? '' ), 0, 32 ),
		], [ '%s', '%s', '%d', '%s', '%s', '%s', '%s' ] );
		return [ 'ok' => true, 'id' => intval( $wpdb->insert_id ) ];
	}

	public static function get_bugs( WP_REST_Request $req ) {
		$s = TLT_CallScript_Auth::current_session();
		if ( ! intval( $s['is_admin'] ?? 0 ) ) {
			return new WP_Error( 'callscript_forbidden', 'Only admins can view bug reports.', [ 'status' => 403 ] );
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT id, UNIX_TIMESTAMP(reported_at) AS reported_at, message,
			        show_id, show_slug, page_label, user_agent, viewport
			 FROM " . TLT_CallScript_Schema::bugs_table() . "
			 ORDER BY reported_at DESC",
			ARRAY_A
		);
		return array_map( function ( $r ) {
			return [
				'id'         => intval( $r['id'] ),
				'reportedAt' => intval( $r['reported_at'] ) * 1000,
				'message'    => (string) $r['message'],
				'showId'     => $r['show_id']   !== null ? intval( $r['show_id'] ) : null,
				'showSlug'   => (string) $r['show_slug'],
				'pageLabel'  => (string) $r['page_label'],
				'userAgent'  => (string) $r['user_agent'],
				'viewport'   => (string) $r['viewport'],
			];
		}, $rows ?: [] );
	}

	public static function delete_bug( WP_REST_Request $req ) {
		$s = TLT_CallScript_Auth::current_session();
		if ( ! intval( $s['is_admin'] ?? 0 ) ) {
			return new WP_Error( 'callscript_forbidden', 'Only admins can delete bug reports.', [ 'status' => 403 ] );
		}
		global $wpdb;
		$wpdb->delete( TLT_CallScript_Schema::bugs_table(), [ 'id' => intval( $req['id'] ) ], [ '%d' ] );
		return [ 'ok' => true ];
	}
}
