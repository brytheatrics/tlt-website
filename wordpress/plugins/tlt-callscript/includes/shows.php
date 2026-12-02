<?php
/**
 * Show CRUD helpers.
 *
 * A "show" = the row in wp_callscript_shows + a PDF blob on disk + a state row
 * in wp_callscript_states containing all cues, blocks, bookmarks, pageOrder, etc.
 *
 * The state blob is the same JSON shape the SPA already uses internally — see
 * the app HTML's state.* fields. We deliberately store it as opaque JSON rather
 * than columns so the schema doesn't churn every time the SPA adds a field.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class TLT_CallScript_Shows {

	/** Turn a user-typed name into a URL slug. */
	public static function slugify( $name ) {
		$slug = sanitize_title( $name );
		if ( ! $slug ) $slug = 'show';
		return $slug;
	}

	/** Ensure the slug is unique by appending -2, -3, … as needed. */
	public static function unique_slug( $base, $exclude_id = 0 ) {
		global $wpdb;
		$table = TLT_CallScript_Schema::shows_table();
		$slug = $base;
		$i = 2;
		while ( true ) {
			$found = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM $table WHERE slug = %s AND id <> %d",
				$slug, intval( $exclude_id )
			) );
			if ( ! $found ) return $slug;
			$slug = $base . '-' . $i++;
		}
	}

	/**
	 * List shows. If $include_private is false (default), private shows are
	 * excluded (only admin-tier sessions should ever call with true).
	 */
	public static function list_shows( $include_archived = false, $include_private = false ) {
		global $wpdb;
		$where = [];
		if ( ! $include_archived ) $where[] = 'archived = 0';
		if ( ! $include_private )  $where[] = 'is_private = 0';
		$whereSql = $where ? ( 'WHERE ' . implode( ' AND ', $where ) ) : '';
		$rows = $wpdb->get_results(
			"SELECT id, slug, name, filename, filesize, cue_count, archived, is_private,
			        UNIX_TIMESTAMP(created_at) AS created_at,
			        UNIX_TIMESTAMP(updated_at) AS updated_at
			 FROM " . TLT_CallScript_Schema::shows_table() . "
			 $whereSql
			 ORDER BY updated_at DESC",
			ARRAY_A
		);
		return array_map( [ __CLASS__, 'hydrate_row' ], $rows ?: [] );
	}

	/** Look up one show by id. */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, slug, name, filename, filesize, cue_count, archived, is_private,
			        UNIX_TIMESTAMP(created_at) AS created_at,
			        UNIX_TIMESTAMP(updated_at) AS updated_at
			 FROM " . TLT_CallScript_Schema::shows_table() . " WHERE id = %d",
			intval( $id )
		), ARRAY_A );
		return $row ? self::hydrate_row( $row ) : null;
	}

	/** Look up one show by slug (case-insensitive). */
	public static function get_by_slug( $slug ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, slug, name, filename, filesize, cue_count, archived, is_private,
			        UNIX_TIMESTAMP(created_at) AS created_at,
			        UNIX_TIMESTAMP(updated_at) AS updated_at
			 FROM " . TLT_CallScript_Schema::shows_table() . " WHERE slug = %s",
			(string) $slug
		), ARRAY_A );
		return $row ? self::hydrate_row( $row ) : null;
	}

	/**
	 * Create a show. Writes the DB row, moves the uploaded file into place, and
	 * initializes an empty state row. Returns the hydrated show row.
	 *
	 * $file = the WP-style file array: [ 'name'=>…, 'tmp_name'=>…, 'size'=>…, 'error'=>0 ]
	 */
	public static function create( $name, $file ) {
		global $wpdb;
		$name = trim( (string) $name );
		if ( $name === '' ) {
			return new WP_Error( 'callscript_bad_name', 'Script needs a name.', [ 'status' => 400 ] );
		}
		if ( ! is_array( $file ) || empty( $file['tmp_name'] ) || ! empty( $file['error'] ) ) {
			return new WP_Error( 'callscript_bad_upload', 'Upload failed.', [ 'status' => 400 ] );
		}
		if ( intval( $file['size'] ) > TLT_CALLSCRIPT_MAX_PDF_BYTES ) {
			return new WP_Error( 'callscript_too_big', 'PDF exceeds ' . size_format( TLT_CALLSCRIPT_MAX_PDF_BYTES ) . '.', [ 'status' => 413 ] );
		}
		// Cheap magic-byte check — PDFs start with %PDF-
		$fh = fopen( $file['tmp_name'], 'rb' );
		$head = $fh ? fread( $fh, 5 ) : '';
		if ( $fh ) fclose( $fh );
		if ( $head !== '%PDF-' ) {
			return new WP_Error( 'callscript_not_pdf', 'That file is not a PDF.', [ 'status' => 400 ] );
		}

		$slug = self::unique_slug( self::slugify( $name ) );
		$now = current_time( 'mysql', true );

		$wpdb->insert(
			TLT_CallScript_Schema::shows_table(),
			[
				'slug'       => $slug,
				'name'       => $name,
				'filename'   => (string) ( $file['name'] ?? 'script.pdf' ),
				'filesize'   => intval( $file['size'] ),
				'cue_count'  => 0,
				'archived'   => 0,
				'created_at' => $now,
				'updated_at' => $now,
			],
			[ '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ]
		);
		$show_id = intval( $wpdb->insert_id );
		if ( ! $show_id ) {
			return new WP_Error( 'callscript_insert_failed', 'Could not save script row.', [ 'status' => 500 ] );
		}

		// Ensure uploads dir + move the file.
		$dir = TLT_CallScript_Schema::uploads_dir();
		if ( ! file_exists( $dir ) ) wp_mkdir_p( $dir );
		$dest = TLT_CallScript_Schema::pdf_path( $show_id );
		$moved = @move_uploaded_file( $file['tmp_name'], $dest );
		if ( ! $moved ) {
			// If tmp isn't a real uploaded file (unit-test path etc), fall back to rename.
			$moved = @rename( $file['tmp_name'], $dest );
		}
		if ( ! $moved ) {
			$wpdb->delete( TLT_CallScript_Schema::shows_table(), [ 'id' => $show_id ], [ '%d' ] );
			return new WP_Error( 'callscript_store_failed', 'Could not store PDF file.', [ 'status' => 500 ] );
		}
		@chmod( $dest, 0644 );

		// Empty initial state.
		self::write_state( $show_id, self::empty_state() );

		return self::get( $show_id );
	}

	/** Update mutable metadata (name / slug / archived). */
	public static function update_meta( $id, $patch ) {
		$show = self::get( $id );
		if ( ! $show ) return new WP_Error( 'callscript_not_found', 'Script not found.', [ 'status' => 404 ] );

		$fields = [];
		$formats = [];
		if ( isset( $patch['name'] ) ) {
			$name = trim( (string) $patch['name'] );
			if ( $name === '' ) {
				return new WP_Error( 'callscript_bad_name', 'Name cannot be empty.', [ 'status' => 400 ] );
			}
			$fields['name'] = $name;   $formats[] = '%s';
			// If the slug hasn't been manually changed, re-slugify from new name.
			if ( empty( $patch['slug'] ) ) {
				$fields['slug'] = self::unique_slug( self::slugify( $name ), intval( $id ) );
				$formats[] = '%s';
			}
		}
		if ( isset( $patch['slug'] ) ) {
			$fields['slug'] = self::unique_slug( self::slugify( $patch['slug'] ), intval( $id ) );
			$formats[] = '%s';
		}
		if ( isset( $patch['archived'] ) ) {
			$fields['archived'] = $patch['archived'] ? 1 : 0;
			$formats[] = '%d';
		}
		if ( isset( $patch['isPrivate'] ) || isset( $patch['is_private'] ) ) {
			$v = isset( $patch['isPrivate'] ) ? $patch['isPrivate'] : $patch['is_private'];
			$fields['is_private'] = $v ? 1 : 0;
			$formats[] = '%d';
		}
		if ( ! $fields ) return $show;

		$fields['updated_at'] = current_time( 'mysql', true );
		$formats[] = '%s';

		global $wpdb;
		$wpdb->update(
			TLT_CallScript_Schema::shows_table(),
			$fields,
			[ 'id' => intval( $id ) ],
			$formats,
			[ '%d' ]
		);
		return self::get( $id );
	}

	/** Delete a show entirely — PDF, state, snapshots. */
	public static function delete( $id ) {
		global $wpdb;
		$id = intval( $id );
		$path = TLT_CallScript_Schema::pdf_path( $id );
		if ( file_exists( $path ) ) @unlink( $path );
		$wpdb->delete( TLT_CallScript_Schema::states_table(), [ 'show_id' => $id ], [ '%d' ] );
		$wpdb->delete( TLT_CallScript_Schema::snapshots_table(), [ 'show_id' => $id ], [ '%d' ] );
		$wpdb->delete( TLT_CallScript_Schema::shows_table(), [ 'id' => $id ], [ '%d' ] );
		return true;
	}

	/* ---------- State (cues / blocks / etc) ---------- */

	/** Read the current state blob (associative array). Returns empty state if unset. */
	public static function read_state( $show_id ) {
		global $wpdb;
		$json = $wpdb->get_var( $wpdb->prepare(
			"SELECT data FROM " . TLT_CallScript_Schema::states_table() . " WHERE show_id = %d",
			intval( $show_id )
		) );
		if ( ! $json ) return self::empty_state();
		$obj = json_decode( $json, true );
		return is_array( $obj ) ? $obj : self::empty_state();
	}

	/** Write the current state and touch the show's updated_at / cue_count. */
	public static function write_state( $show_id, $state ) {
		global $wpdb;
		$show_id = intval( $show_id );
		$json = wp_json_encode( $state );
		$now = current_time( 'mysql', true );
		// UPSERT via REPLACE — states table has show_id as PRIMARY KEY.
		$wpdb->query( $wpdb->prepare(
			"REPLACE INTO " . TLT_CallScript_Schema::states_table() . " (show_id, data, updated_at)
			 VALUES (%d, %s, %s)",
			$show_id, $json, $now
		) );
		// Roll cue_count + updated_at onto the show row.
		$cue_count = isset( $state['cues'] ) && is_array( $state['cues'] ) ? count( $state['cues'] ) : 0;
		$wpdb->update(
			TLT_CallScript_Schema::shows_table(),
			[ 'cue_count' => $cue_count, 'updated_at' => $now ],
			[ 'id' => $show_id ],
			[ '%d', '%s' ], [ '%d' ]
		);
		return $now;
	}

	/** Shape of a fresh state blob (mirrors the SPA's state defaults). */
	public static function empty_state() {
		return [
			'schemaVersion' => 1,
			'departments' => [
				[ 'id' => 'sm',         'name' => 'SM',         'color' => '#dc2626' ],
				[ 'id' => 'lights',     'name' => 'Lights',     'color' => '#eab308' ],
				[ 'id' => 'sound',      'name' => 'Sound',      'color' => '#16a34a' ],
				[ 'id' => 'projection', 'name' => 'Projection', 'color' => '#9333ea' ],
			],
			'cues'          => [],
			'blocks'        => [],
			'bookmarks'     => [],
			'pageOrder'     => null,
			'activeDept'    => 'sm',
			'autoNumberSM'  => true,
			'darkPages'     => false,
			'smLeadersOnly' => false,
			'sidebarOpen'   => false,
		];
	}

	/** Rehydrate a raw DB row into the JSON shape returned to the SPA. */
	protected static function hydrate_row( $row ) {
		return [
			'id'         => intval( $row['id'] ),
			'slug'       => (string) $row['slug'],
			'name'       => (string) $row['name'],
			'filename'   => (string) $row['filename'],
			'filesize'   => intval( $row['filesize'] ),
			'cueCount'   => intval( $row['cue_count'] ),
			'archived'   => (bool) intval( $row['archived'] ),
			'isPrivate'  => isset( $row['is_private'] ) ? (bool) intval( $row['is_private'] ) : false,
			'createdAt'  => intval( $row['created_at'] ) * 1000, // ms for JS
			'updatedAt'  => intval( $row['updated_at'] ) * 1000,
		];
	}
}
