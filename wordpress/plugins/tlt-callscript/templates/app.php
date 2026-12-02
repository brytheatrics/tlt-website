<?php
/**
 * CallScript app shell.
 *
 * Reads assets/app.html and substitutes the CALLSCRIPT_CONFIG placeholder with a
 * script tag containing the runtime config (API base + initial slug). This lets
 * app.html stay a self-contained HTML file that also runs from disk.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$slug     = get_query_var( 'callscript_slug', '' );
$api_base = esc_url_raw( rest_url( 'callscript/v1' ) );
$app_url  = esc_url_raw( home_url( '/callscript/' ) );

$config = [
	'apiBase'     => $api_base,
	'appUrl'      => $app_url,
	'initialSlug' => (string) $slug,
];

$html_path = plugin_dir_path( __FILE__ ) . '../assets/app.html';
if ( ! file_exists( $html_path ) ) {
	status_header( 500 );
	echo 'CallScript: assets/app.html missing.';
	exit;
}
$html = file_get_contents( $html_path );

$config_tag = '<script>window.CALLSCRIPT_CONFIG = ' . wp_json_encode( $config ) . ';</script>';
$html = str_replace( '<!-- CALLSCRIPT_CONFIG -->', $config_tag, $html );

nocache_headers();
header( 'Content-Type: text/html; charset=utf-8' );
header( 'X-Frame-Options: SAMEORIGIN' );
header( 'X-Content-Type-Options: nosniff' );
echo $html;
exit;
