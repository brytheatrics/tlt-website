<?php
/**
 * WP admin page for CallScript.
 *
 *   Dashboard → CallScript
 *     - Change password
 *     - See scripts (upload/rename/archive/delete happen in the app; this is a
 *       read-only overview for admins)
 *     - Snapshot count per show
 *     - Server-side upload limit check
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class TLT_CallScript_Admin {

	public static function register_menu() {
		add_menu_page(
			'CallScript',
			'CallScript',
			'manage_options',
			'callscript',
			[ __CLASS__, 'render_page' ],
			'dashicons-format-aside',
			31
		);
	}

	public static function default_password_notice() {
		if ( ! current_user_can( 'manage_options' ) ) return;
		if ( get_option( 'callscript_password_is_default' ) ) {
			echo '<div class="notice notice-error"><p><strong>CallScript is using the default password (1918).</strong> ';
			echo 'Change it at <a href="' . esc_url( admin_url( 'admin.php?page=callscript' ) ) . '">CallScript admin</a>.</p></div>';
		}
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Nope.' );

		// Handle shared password update.
		if ( ! empty( $_POST['callscript_action'] ) && $_POST['callscript_action'] === 'set_password' ) {
			check_admin_referer( 'callscript_set_password' );
			$pw = (string) ( $_POST['new_password'] ?? '' );
			if ( strlen( $pw ) < 4 ) {
				echo '<div class="notice notice-error"><p>Password must be at least 4 characters.</p></div>';
			} else {
				TLT_CallScript_Auth::set_password( $pw );
				echo '<div class="notice notice-success"><p>Shared password updated.</p></div>';
			}
		}
		// Handle admin password update.
		if ( ! empty( $_POST['callscript_action'] ) && $_POST['callscript_action'] === 'set_admin_password' ) {
			check_admin_referer( 'callscript_set_admin_password' );
			$pw = (string) ( $_POST['new_admin_password'] ?? '' );
			if ( strlen( $pw ) < 4 ) {
				echo '<div class="notice notice-error"><p>Admin password must be at least 4 characters.</p></div>';
			} else {
				TLT_CallScript_Auth::set_admin_password( $pw );
				echo '<div class="notice notice-success"><p>Admin password updated.</p></div>';
			}
		}

		// Handle "kill all sessions" (forces everyone to re-log-in).
		if ( ! empty( $_POST['callscript_action'] ) && $_POST['callscript_action'] === 'kill_sessions' ) {
			check_admin_referer( 'callscript_kill_sessions' );
			global $wpdb;
			$n = $wpdb->query( "DELETE FROM " . TLT_CallScript_Schema::sessions_table() );
			echo '<div class="notice notice-success"><p>Signed out ' . intval( $n ) . ' session(s).</p></div>';
		}

		$is_default = (bool) get_option( 'callscript_password_is_default' );
		$shows      = TLT_CallScript_Shows::list_shows( true );
		$sess_count = self::session_count();
		$upload_max = self::runtime_upload_max();

		?>
		<div class="wrap">
			<h1>CallScript</h1>
			<p style="color:#666; margin-bottom:24px;">
				The app is at <a href="<?php echo esc_url( home_url( '/callscript/' ) ); ?>"><?php echo esc_html( home_url( '/callscript/' ) ); ?></a>.
			</p>

			<h2>Shared password</h2>
			<p style="color:#666; margin-top:0;">Gates the app for everyone. Non-admin users can only see public scripts.</p>
			<?php if ( $is_default ) : ?>
				<p style="color:#a00;"><strong>Currently using the default password (1918).</strong> Change it below.</p>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( 'callscript_set_password' ); ?>
				<input type="hidden" name="callscript_action" value="set_password">
				<table class="form-table">
					<tr>
						<th><label for="cs_new_password">New shared password</label></th>
						<td><input id="cs_new_password" type="text" name="new_password" class="regular-text" autocomplete="new-password" required></td>
					</tr>
				</table>
				<?php submit_button( 'Save shared password' ); ?>
			</form>

			<h2>Admin password</h2>
			<p style="color:#666; margin-top:0;">
				Additionally unlocks a "private" workspace of scripts hidden from non-admin viewers.
				Use it for draft scripts and personal notes. Move a script between public and private from the app's Scripts list.
			</p>
			<?php $admin_is_default = (bool) get_option( 'callscript_admin_password_is_default' ); ?>
			<?php if ( $admin_is_default ) : ?>
				<p style="color:#a00;"><strong>Currently using the default admin password.</strong> Change it below.</p>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( 'callscript_set_admin_password' ); ?>
				<input type="hidden" name="callscript_action" value="set_admin_password">
				<table class="form-table">
					<tr>
						<th><label for="cs_new_admin_password">New admin password</label></th>
						<td><input id="cs_new_admin_password" type="text" name="new_admin_password" class="regular-text" autocomplete="new-password" required></td>
					</tr>
				</table>
				<?php submit_button( 'Save admin password' ); ?>
			</form>

			<h2>Active sessions</h2>
			<p><?php echo intval( $sess_count ); ?> user(s) currently signed in.</p>
			<form method="post" onsubmit="return confirm('Sign everyone out?');">
				<?php wp_nonce_field( 'callscript_kill_sessions' ); ?>
				<input type="hidden" name="callscript_action" value="kill_sessions">
				<?php submit_button( 'Sign everyone out', 'secondary', 'submit', false ); ?>
			</form>

			<h2>Server upload limit</h2>
			<p>PHP <code>upload_max_filesize</code>: <code><?php echo esc_html( $upload_max['upload'] ); ?></code> ·
			   <code>post_max_size</code>: <code><?php echo esc_html( $upload_max['post'] ); ?></code>.
			   CallScript's own cap: <code><?php echo esc_html( size_format( TLT_CALLSCRIPT_MAX_PDF_BYTES ) ); ?></code>.</p>
			<?php if ( $upload_max['upload_bytes'] < TLT_CALLSCRIPT_MAX_PDF_BYTES || $upload_max['post_bytes'] < TLT_CALLSCRIPT_MAX_PDF_BYTES ) : ?>
				<p style="color:#a00;">
					Your PHP upload limit is lower than CallScript's cap. Large PDFs may fail to upload. On Cloudways
					bump both <code>upload_max_filesize</code> and <code>post_max_size</code> to <code>128M</code> under
					Application Settings → PHP Settings.
				</p>
			<?php endif; ?>

			<h2>Scripts (<?php echo count( $shows ); ?>)</h2>
			<?php if ( ! $shows ) : ?>
				<p>None yet. Upload from the app.</p>
			<?php else : ?>
				<table class="wp-list-table widefat striped">
					<thead>
						<tr>
							<th>Name</th><th>Slug</th><th>Filename</th><th>Size</th>
							<th>Cues</th><th>Snapshots</th><th>Updated</th><th>Private</th><th>Archived</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $shows as $s ) : $snap_count = self::snapshot_count( $s['id'] ); ?>
							<tr>
								<td><a href="<?php echo esc_url( home_url( '/callscript/' . $s['slug'] . '/' ) ); ?>"><?php echo esc_html( $s['name'] ); ?></a></td>
								<td><code><?php echo esc_html( $s['slug'] ); ?></code></td>
								<td><?php echo esc_html( $s['filename'] ); ?></td>
								<td><?php echo esc_html( size_format( $s['filesize'] ) ); ?></td>
								<td><?php echo intval( $s['cueCount'] ); ?></td>
								<td><?php echo intval( $snap_count ); ?></td>
								<td><?php echo esc_html( date( 'M j, Y g:i a', $s['updatedAt'] / 1000 ) ); ?></td>
								<td><?php echo ! empty( $s['isPrivate'] ) ? 'Yes' : ''; ?></td>
								<td><?php echo $s['archived'] ? 'Yes' : ''; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	protected static function session_count() {
		global $wpdb;
		return intval( $wpdb->get_var( "SELECT COUNT(*) FROM " . TLT_CallScript_Schema::sessions_table() ) );
	}

	protected static function snapshot_count( $show_id ) {
		global $wpdb;
		return intval( $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM " . TLT_CallScript_Schema::snapshots_table() . " WHERE show_id = %d",
			intval( $show_id )
		) ) );
	}

	protected static function runtime_upload_max() {
		$up  = ini_get( 'upload_max_filesize' );
		$post = ini_get( 'post_max_size' );
		return [
			'upload'       => $up,
			'post'         => $post,
			'upload_bytes' => wp_convert_hr_to_bytes( $up ),
			'post_bytes'   => wp_convert_hr_to_bytes( $post ),
		];
	}
}
