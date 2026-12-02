<?php
/**
 * PHPUnit bootstrap: parser tests do not need a WordPress install.
 */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
require_once dirname( __DIR__, 2 ) . '/includes/class-media-usage-parser.php';
