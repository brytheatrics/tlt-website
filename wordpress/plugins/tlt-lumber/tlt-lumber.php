<?php
/**
 * Plugin Name: TLT Lumber Finder
 * Description: Backend for the scene-shop "Where does it go?" page at /lumber/. Takes "this is wrong" reports from the shop, keeps them in WP admin (Lumber Reports), and emails them.
 * Version: 1.0.0
 * Author: Tacoma Little Theatre
 *
 * Frontend: deploy/lumber-frontend/index.html + rules.json, served from public_html/lumber/.
 * REST: POST /wp-json/lumber/v1/report   (public; honeypot + per-IP rate limit)
 * Email goes through Callboard's tlt_cb_send_mail() (Resend) when that plugin is active.
 * Recipient: option `tlt_lumber_report_to` (comma-separated), falling back to the site admin email.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const TLT_LUMBER_CPT = 'tlt_lumber_report';

add_action( 'init', function () {
    register_post_type( TLT_LUMBER_CPT, [
        'labels' => [
            'name'          => 'Lumber Reports',
            'singular_name' => 'Lumber Report',
            'menu_name'     => 'Lumber Reports',
            'edit_item'     => 'Lumber Report',
        ],
        'public'          => false,
        'show_ui'         => true,
        'show_in_menu'    => true,
        'menu_icon'       => 'dashicons-hammer',
        'menu_position'   => 58,
        'supports'        => [ 'title', 'editor' ],
        'capability_type' => 'post',
        'capabilities'    => [ 'create_posts' => 'do_not_allow' ],
        'map_meta_cap'    => true,
    ] );
} );

add_action( 'rest_api_init', function () {
    register_rest_route( 'lumber/v1', '/report', [
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => 'tlt_lumber_report',
    ] );
} );

function tlt_lumber_report( WP_REST_Request $req ) {
    $p = $req->get_json_params() ?: [];

    // Honeypot: real users never fill the hidden "website" field.
    if ( ! empty( $p['website'] ) ) return [ 'ok' => true ];

    // At most 10 reports per IP per hour.
    $ip  = sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '' );
    $key = 'tlt_lumber_rl_' . md5( $ip );
    $n   = (int) get_transient( $key );
    if ( $n >= 10 ) return new WP_Error( 'rate_limited', 'Too many reports from here. Try again later.', [ 'status' => 429 ] );
    set_transient( $key, $n + 1, HOUR_IN_SECONDS );

    $clip = fn( $v, $len ) => mb_substr( sanitize_textarea_field( (string) ( $v ?? '' ) ), 0, $len );
    $message = $clip( $p['message'] ?? '', 2000 );
    if ( trim( $message ) === '' ) {
        return new WP_Error( 'empty', 'Say what was wrong.', [ 'status' => 400 ] );
    }
    $name     = $clip( $p['name'] ?? '', 100 );
    $material = $clip( $p['material'] ?? '', 100 );
    $size     = $clip( $p['size'] ?? '', 200 );
    $answer   = $clip( $p['answer'] ?? '', 200 );
    $steps    = $clip( $p['steps'] ?? '', 300 );

    $title = trim( ( $answer !== '' ? $answer : 'No answer' ) . ' — ' . $material . ' ' . $size );
    $lines = [
        'What was wrong: ' . $message,
        '',
        'Material: ' . $material,
        'Size: ' . $size,
        'App said: ' . $answer . ( $steps !== '' ? '  (first: ' . $steps . ')' : '' ),
        'From: ' . ( $name !== '' ? $name : '(no name)' ),
        'When: ' . wp_date( 'D M j, Y g:i a' ),
    ];
    $body = implode( "\n", $lines );

    $post_id = wp_insert_post( [
        'post_type'    => TLT_LUMBER_CPT,
        'post_status'  => 'private',
        'post_title'   => mb_substr( $title, 0, 180 ),
        'post_content' => $body,
    ], true );
    if ( is_wp_error( $post_id ) ) return $post_id;

    $emailed = false;
    if ( function_exists( 'tlt_cb_send_mail' ) ) {
        $to = array_filter( array_map( 'trim', explode( ',', (string) get_option( 'tlt_lumber_report_to', get_option( 'admin_email' ) ) ) ) );
        if ( $to ) {
            $html = '<p>Someone in the shop says the Lumber Finder got this wrong:</p><pre style="font:14px/1.5 sans-serif;white-space:pre-wrap">'
                . esc_html( $body ) . '</pre><p><a href="' . esc_url( admin_url( 'edit.php?post_type=' . TLT_LUMBER_CPT ) ) . '">All lumber reports</a></p>';
            $r = tlt_cb_send_mail( $to, 'Lumber Finder report: ' . $title, $html );
            $emailed = ! is_wp_error( $r );
        }
    }
    return [ 'ok' => true, 'id' => $post_id, 'emailed' => $emailed ];
}
