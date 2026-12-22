<?php
/**
 * Front-end side of the checkout cache test: for the test's own request, show the checkout although the cart is empty
 * (WooCommerce would redirect to the cart page) and repeat the request's marker in the page.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class CacheProbe {

	const HEADER    = 'X-Paga-Cache-Test';
	const TRANSIENT = 'pagapress_cache_test';

	public static function boot(): void {
		$sent = isset( $_SERVER['HTTP_X_PAGA_CACHE_TEST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_PAGA_CACHE_TEST'] ) ) : '';
		if ( '' === $sent || is_admin() ) {
			return;
		}
		$expected = get_transient( self::TRANSIENT );
		if ( ! is_string( $expected ) || '' === $expected || ! hash_equals( $expected, $sent ) ) {
			return;
		}
		add_filter( 'woocommerce_checkout_redirect_empty_cart', '__return_false' );
		add_action(
			'wp_head',
			static function () use ( $expected ) {
				echo '<meta name="paga-cache-test" content="' . esc_attr( $expected ) . '">' . "\n";
			}
		);
	}
}
