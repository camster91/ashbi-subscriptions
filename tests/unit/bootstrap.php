<?php
/**
 * PHPUnit bootstrap: no WordPress, just our classes.
 *
 * @package AshbiSubscriptions
 */

// Unit tests run without WordPress; the plugin's direct-access guard only needs ABSPATH.
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// Small WordPress stand-ins for the classes that read options or print attributes.
$GLOBALS['ashbsb_test_options'] = array();
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) { return $text; }
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) { return $GLOBALS['ashbsb_test_options'][ $name ] ?? $default; }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'sanitize_hex_color' ) ) {
	function sanitize_hex_color( $color ) { return preg_match( '/^#([A-Fa-f0-9]{3}){1,2}$/', (string) $color ) ? $color : null; }
}
// The shared kit's list of looks and corners (the plugin file loads it in WordPress).
if ( file_exists( dirname( __DIR__, 2 ) . '/assets/ashbi-ui/looks.php' ) ) {
	require_once dirname( __DIR__, 2 ) . '/assets/ashbi-ui/looks.php';
}
