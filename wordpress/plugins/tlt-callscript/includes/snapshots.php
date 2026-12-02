<?php
/**
 * Backup snapshots.
 *
 * On every state save (POST /shows/{id}/state), we write a snapshot row that
 * copies the full JSON blob at that moment. Snapshots are cheap (~5–50 KB per).
 *
 * Retention (pruned nightly by wp-cron):
 *   - Keep EVERYTHING from the last TLT_CALLSCRIPT_KEEP_RECENT_HOURS hours (48
 *     by default). Guarantees any active editing session is fully rewindable.
 *   - Plus the last N saves regardless of age (TLT_CALLSCRIPT_KEEP_LAST_N)
 *   - Plus one snapshot per day for TLT_CALLSCRIPT_KEEP_DAILY_DAYS days
 *   - Plus one snapshot per week for TLT_CALLSCRIPT_KEEP_WEEKLY_MONTHS months
 *   - Everything else is deleted
 *
 * Restore: POST /shows/{id}/snapshots/{snapshot_id}/restore — copies the
 * snapshot's JSON back into the current state (and takes a new snapshot of
 * the pre-restore state so restores are themselves reversible).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class TLT_CallScript_Snapshots {

	/** Write a new snapshot for a show. Called on every state save. */
	public static function take( $show_id, $state, $when = null ) {
		global $wpdb;
		$json = is_string( $state ) ? $state : wp_json_encode( $state );
		$when = $when ?: current_time( 'mysql', true );
		$wpdb->insert(
			TLT_CallScript_Schema::snapshots_table(),
			[
				'show_id'  => intval( $show_id ),
				'taken_at' => $when,
				'bytes'    => strlen( $json ),
				'data'     => $json,
			],
			[ '%d', '%s', '%d', '%s' ]
		);
		return intval( $wpdb->insert_id );
	}

	/** List a show's snapshots (newest first) — returns metadata only (no blob). */
	public static function list_for_show( $show_id, $limit = 500 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT id, UNIX_TIMESTAMP(taken_at) AS taken_at, bytes
			 FROM " . TLT_CallScript_Schema::snapshots_table() . "
			 WHERE show_id = %d
			 ORDER BY taken_at DESC
			 LIMIT %d",
			intval( $show_id ), intval( $limit )
		), ARRAY_A );
	}

	/** Fetch a single snapshot's full data. */
	public static function get( $snapshot_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, show_id, UNIX_TIMESTAMP(taken_at) AS taken_at, bytes, data
			 FROM " . TLT_CallScript_Schema::snapshots_table() . " WHERE id = %d",
			intval( $snapshot_id )
		), ARRAY_A );
		return $row ?: null;
	}

	/**
	 * Restore a snapshot as the current state. Takes a new snapshot of the current
	 * state first so the restore is undoable.
	 */
	public static function restore( $show_id, $snapshot_id ) {
		$snap = self::get( $snapshot_id );
		if ( ! $snap || intval( $snap['show_id'] ) !== intval( $show_id ) ) {
			return new WP_Error( 'callscript_snapshot_not_found', 'Snapshot not found.', [ 'status' => 404 ] );
		}
		// Snapshot the current state first (undo).
		$current = TLT_CallScript_Shows::read_state( $show_id );
		self::take( $show_id, $current );
		// Restore.
		$restored = json_decode( $snap['data'], true );
		if ( ! is_array( $restored ) ) {
			return new WP_Error( 'callscript_bad_snapshot', 'Snapshot data is corrupt.', [ 'status' => 500 ] );
		}
		TLT_CallScript_Shows::write_state( $show_id, $restored );
		return $restored;
	}

	/** Delete one snapshot. */
	public static function delete( $snapshot_id ) {
		global $wpdb;
		return (bool) $wpdb->delete(
			TLT_CallScript_Schema::snapshots_table(),
			[ 'id' => intval( $snapshot_id ) ],
			[ '%d' ]
		);
	}

	/* ---------- Pruning ---------- */

	/** Prune every show. Called from wp-cron daily. */
	public static function prune_all() {
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT id FROM " . TLT_CallScript_Schema::shows_table() );
		foreach ( $ids as $id ) self::prune_for_show( intval( $id ) );
	}

	/**
	 * Prune one show's snapshots per the retention policy:
	 *   keep last N, plus one per day for X days, plus one per week for Y months.
	 * We compute "keep IDs" as the union of those three buckets and delete the rest.
	 */
	public static function prune_for_show( $show_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, UNIX_TIMESTAMP(taken_at) AS ts
			 FROM " . TLT_CallScript_Schema::snapshots_table() . "
			 WHERE show_id = %d
			 ORDER BY ts DESC",
			intval( $show_id )
		), ARRAY_A );
		if ( ! $rows ) return 0;

		$keep = [];

		// Bucket 0: everything from the last KEEP_RECENT_HOURS hours (any active
		// editing session stays fully preserved regardless of how many saves happened).
		$recent_cutoff = time() - ( TLT_CALLSCRIPT_KEEP_RECENT_HOURS * HOUR_IN_SECONDS );
		foreach ( $rows as $r ) {
			if ( (int) $r['ts'] >= $recent_cutoff ) $keep[ (int) $r['id'] ] = true;
			else break; // rows are DESC-sorted; once we pass the cutoff we're done
		}

		// Bucket 1: last N by row order (regardless of age).
		foreach ( array_slice( $rows, 0, TLT_CALLSCRIPT_KEEP_LAST_N ) as $r ) {
			$keep[ (int) $r['id'] ] = true;
		}

		// Bucket 2: one per day for the last KEEP_DAILY_DAYS days (newest of each day).
		$daily_cutoff = time() - ( TLT_CALLSCRIPT_KEEP_DAILY_DAYS * DAY_IN_SECONDS );
		$seen_days = [];
		foreach ( $rows as $r ) {
			$ts = (int) $r['ts'];
			if ( $ts < $daily_cutoff ) break;
			$day = gmdate( 'Y-m-d', $ts );
			if ( ! isset( $seen_days[ $day ] ) ) {
				$seen_days[ $day ] = true;
				$keep[ (int) $r['id'] ] = true;
			}
		}

		// Bucket 3: one per week for the last KEEP_WEEKLY_MONTHS months.
		$weekly_cutoff = time() - ( TLT_CALLSCRIPT_KEEP_WEEKLY_MONTHS * 30 * DAY_IN_SECONDS );
		$seen_weeks = [];
		foreach ( $rows as $r ) {
			$ts = (int) $r['ts'];
			if ( $ts < $weekly_cutoff ) break;
			$week = gmdate( 'o-W', $ts ); // ISO year+week
			if ( ! isset( $seen_weeks[ $week ] ) ) {
				$seen_weeks[ $week ] = true;
				$keep[ (int) $r['id'] ] = true;
			}
		}

		// Delete the ones NOT in $keep.
		$deleted = 0;
		foreach ( $rows as $r ) {
			if ( isset( $keep[ (int) $r['id'] ] ) ) continue;
			$wpdb->delete(
				TLT_CallScript_Schema::snapshots_table(),
				[ 'id' => intval( $r['id'] ) ],
				[ '%d' ]
			);
			$deleted++;
		}
		return $deleted;
	}
}
