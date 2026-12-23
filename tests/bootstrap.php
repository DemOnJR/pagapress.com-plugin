<?php
/**
 * Minimal WordPress stubs so pure classes can be unit-tested without WordPress.
 * Only add stubs for functions that pure logic classes call. Keep behaviour close to WP.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'PAGAPRESS_DIR', dirname( __DIR__ ) . '/' );
define( 'PAGAPRESS_URL', 'http://example.test/wp-content/plugins/paga/' );
define( 'PAGAPRESS_VERSION', 'test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'PAGAPRESS_SUPPORT_URL', 'https://example.test/support' );
define( 'PAGAPRESS_FILE', PAGAPRESS_DIR . 'paga.php' );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'PagaPress\\' ) ) {
			return;
		}
		$path = PAGAPRESS_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, strlen( 'PagaPress\\' ) ) ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

$GLOBALS['pagapress_test_options'] = array();
$GLOBALS['pagapress_test_filters'] = array();
$GLOBALS['pagapress_test_actions'] = array();

function pagapress_test_reset() {
	unset( $GLOBALS['pagapress_test_is_admin'], $GLOBALS['pagapress_test_ajax'], $GLOBALS['pagapress_test_did_action'] );
	$GLOBALS['pagapress_test_options'] = array();
	$GLOBALS['pagapress_test_filters'] = array();
	$GLOBALS['pagapress_test_actions'] = array();
	if ( class_exists( 'PagaPress\\Settings', false ) ) {
		\PagaPress\Settings::flush_cache();
	}
}

// ---- Hooks ----
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['pagapress_test_filters'][ $tag ][] = $cb; return true; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['pagapress_test_actions'][ $tag ][] = $cb; return true; }
function apply_filters( $tag, $value, ...$args ) {
	foreach ( $GLOBALS['pagapress_test_filters'][ $tag ] ?? array() as $cb ) { $value = $cb( $value, ...$args ); }
	return $value;
}
function do_action( $tag, ...$args ) {
	foreach ( $GLOBALS['pagapress_test_actions'][ $tag ] ?? array() as $cb ) { $cb( ...$args ); }
}
function has_action( $tag ) { return ! empty( $GLOBALS['pagapress_test_actions'][ $tag ] ); }

// ---- Options ----
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['pagapress_test_options'] ) ? $GLOBALS['pagapress_test_options'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['pagapress_test_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['pagapress_test_options'][ $k ] ); return true; }

// ---- i18n ----
function __( $s, $d = null ) { return $s; }
function _e( $s, $d = null ) { echo $s; }
function esc_html__( $s, $d = null ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function _n( $single, $plural, $n, $d = null ) { return 1 === (int) $n ? $single : $plural; }
function _x( $s, $c, $d = null ) { return $s; }

// ---- Escaping / sanitizing ----
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return filter_var( (string) $s, FILTER_SANITIZE_URL ); }
function esc_url_raw( $s ) { return filter_var( (string) $s, FILTER_SANITIZE_URL ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_email( $s ) { $s = trim( (string) $s ); return filter_var( $s, FILTER_VALIDATE_EMAIL ) ? $s : ''; }
function is_email( $s ) { return (bool) filter_var( (string) $s, FILTER_VALIDATE_EMAIL ); }
function sanitize_hex_color( $c ) { return preg_match( '/^#([A-Fa-f0-9]{3}){1,2}$/', (string) $c ) ? $c : null; }
function wp_kses_post( $s ) { return strip_tags( (string) $s, '<a><b><strong><em><i><p><br><span><ul><ol><li>' ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function absint( $n ) { return abs( (int) $n ); }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function wc_strtolower( $s ) { return strtolower( (string) $s ); }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( (array) $defaults, (array) $args ); }
function wp_generate_password( $len = 12, $special = true ) { return substr( bin2hex( random_bytes( $len ) ), 0, $len ); }
function wp_hash( $data, $scheme = 'auth' ) { return hash_hmac( 'md5', (string) $data, 'pagapress-test-salt' ); }
function current_time( $type = 'mysql', $gmt = 0 ) { return 'timestamp' === $type || 'U' === $type ? time() : gmdate( 'Y-m-d H:i:s' ); }
function wc_price( $amount, $args = array() ) { return '$' . number_format( (float) $amount, 2 ); }
function wc_get_price_decimal_separator() { return get_option( 'woocommerce_price_decimal_sep', '.' ); }
function get_bloginfo( $k = '' ) { return 'Test Store'; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function admin_url( $path = '' ) { return 'http://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function rest_url( $path = '' ) { return 'http://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function plugins_url( $path = '', $plugin = '' ) { return 'http://example.test/wp-content/plugins/' . ( $plugin ? basename( dirname( (string) $plugin ) ) . '/' : '' ) . ltrim( (string) $path, '/' ); }
function wp_make_link_relative( $link ) { return preg_replace( '|^(https?:)?//[^/]+(/?.*)|i', '$2', (string) $link ); }
function add_query_arg( $args, $url ) {
	$parts = explode( '?', (string) $url, 2 );
	$q     = array();
	if ( isset( $parts[1] ) ) {
		parse_str( $parts[1], $q );
	}
	return $parts[0] . '?' . http_build_query( array_merge( $q, (array) $args ) );
}

// ---- Assertions ----
abstract class PagaPress_TestCase {
	protected function assertTrue( $v, $msg = '' ) { if ( true !== $v ) { throw new Exception( $msg ?: 'Expected true, got ' . var_export( $v, true ) ); } }
	protected function assertFalse( $v, $msg = '' ) { if ( false !== $v ) { throw new Exception( $msg ?: 'Expected false, got ' . var_export( $v, true ) ); } }
	protected function assertSame( $e, $a, $msg = '' ) { if ( $e !== $a ) { throw new Exception( ( $msg ? $msg . ': ' : '' ) . 'Expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) ); } }
	protected function assertEquals( $e, $a, $msg = '' ) { if ( $e != $a ) { throw new Exception( ( $msg ? $msg . ': ' : '' ) . 'Expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) ); } } // phpcs:ignore
	protected function assertContains( $needle, $haystack, $msg = '' ) {
		$ok = is_array( $haystack ) ? in_array( $needle, $haystack, true ) : false !== strpos( (string) $haystack, (string) $needle );
		if ( ! $ok ) { throw new Exception( ( $msg ? $msg . ': ' : '' ) . 'Missing ' . var_export( $needle, true ) ); }
	}
	protected function assertNotContains( $needle, $haystack, $msg = '' ) {
		$found = is_array( $haystack ) ? in_array( $needle, $haystack, true ) : false !== strpos( (string) $haystack, (string) $needle );
		if ( $found ) { throw new Exception( ( $msg ? $msg . ': ' : '' ) . 'Unexpected ' . var_export( $needle, true ) ); }
	}
	protected function assertCount( $n, $arr, $msg = '' ) { if ( count( $arr ) !== $n ) { throw new Exception( ( $msg ? $msg . ': ' : '' ) . 'Expected count ' . $n . ', got ' . count( $arr ) ); } }
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $tag ) { return ! empty( $GLOBALS['pagapress_test_filters'][ $tag ] ); }
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() { return ! empty( $GLOBALS['pagapress_test_is_admin'] ); }
}
if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax() { return ! empty( $GLOBALS['pagapress_test_ajax'] ); }
}
if ( ! function_exists( 'did_action' ) ) {
	function did_action( $tag ) { return (int) ( $GLOBALS['pagapress_test_did_action'][ $tag ] ?? 0 ); }
}
