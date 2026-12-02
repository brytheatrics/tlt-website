<?php
/**
 * URL routing for the CallScript SPA.
 *
 *   /callscript/            → app HTML (library view)
 *   /callscript/{slug}/     → app HTML with ?show={slug} in URL for deep-link
 *
 * We do this via a rewrite rule that sets a query var, then template_include
 * to swap the page template for the plugin's app.php shell.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class TLT_CallScript_Router {

	const QVAR = 'callscript_page';

	public static function register_rewrites() {
		add_rewrite_tag( '%' . self::QVAR . '%', '([^&]+)' );
		add_rewrite_tag( '%callscript_slug%', '([a-z0-9\-]+)' );

		// /callscript/         → home view
		add_rewrite_rule( '^callscript/?$',                    'index.php?' . self::QVAR . '=home',    'top' );
		// /callscript/{slug}/  → open a specific show
		add_rewrite_rule( '^callscript/([a-z0-9\-]+)/?$',      'index.php?' . self::QVAR . '=show&callscript_slug=$matches[1]', 'top' );
	}

	public static function template_include( $template ) {
		$page = get_query_var( self::QVAR );
		if ( ! $page ) return $template;
		return __DIR__ . '/../templates/app.php';
	}
}

// Make sure the query vars survive WP's whitelist.
add_filter( 'query_vars', function ( $vars ) {
	$vars[] = TLT_CallScript_Router::QVAR;
	$vars[] = 'callscript_slug';
	return $vars;
} );
