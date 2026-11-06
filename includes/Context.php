<?php
/**
 * Request context helpers.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Context {

	/**
	 * Bypass: `?pagapress_bypass=1` for users with manage_woocommerce (or anyone if allowed in diagnostics),
	 * or the global safe-mode switch. Shows stock WooCommerce checkout.
	 */
	public static function is_bypassed(): bool {
		static $bypassed = null;
		if ( null !== $bypassed ) {
			return $bypassed;
		}
		$bypassed = false;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only debug switch.
		$query  = isset( $_GET['pagapress_bypass'] ) ? sanitize_key( wp_unslash( $_GET['pagapress_bypass'] ) ) : null;
		$cookie = isset( $_COOKIE['pagapress_bypass'] ) && '1' === $_COOKIE['pagapress_bypass'];
		// phpcs:enable
		if ( Settings::get( 'diagnostics', 'safe_mode', false ) ) {
			$bypassed = true;
		} elseif ( '0' === $query ) {
			self::set_bypass_cookie( false );
		} elseif ( '1' === $query || $cookie ) {
			// The cookie keeps bypass active on Woo's wc-ajax / Store API refreshes, which don't carry the query arg.
			$allow_all = (bool) Settings::get( 'diagnostics', 'bypass_public', false );
			$bypassed  = $allow_all || ( function_exists( 'current_user_can' ) && current_user_can( 'manage_woocommerce' ) );
			if ( $bypassed && '1' === $query && ! $cookie ) {
				self::set_bypass_cookie( true );
			}
		}
		$bypassed = (bool) apply_filters( 'pagapress_is_bypassed', $bypassed );
		return $bypassed;
	}

	private static function set_bypass_cookie( bool $on ): void {
		if ( headers_sent() ) {
			return;
		}
		$path = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		setcookie( 'pagapress_bypass', $on ? '1' : '', $on ? 0 : time() - 3600, $path, defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '', function_exists( 'is_ssl' ) && is_ssl(), true );
	}

	/** True when the checkout page uses the WooCommerce Checkout Block. */
	public static function is_block_checkout(): bool {
		$page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;
		if ( $page_id <= 0 ) {
			return false;
		}
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils' ) && method_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils', 'is_checkout_block_default' ) ) {
			return (bool) \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default();
		}
		return has_block( 'woocommerce/checkout', $page_id );
	}

	/**
	 * Does the page being rendered right now contain the Checkout block? Falls back to the configured
	 * checkout page when there is no singular queried post (e.g. AJAX).
	 */
	public static function is_block_checkout_request(): bool {
		if ( function_exists( 'is_singular' ) && did_action( 'wp' ) && is_singular() ) {
			$id = (int) get_queried_object_id();
			if ( $id > 0 && ( function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'checkout' ) !== $id ) ) {
				return has_block( 'woocommerce/checkout', $id );
			}
		}
		return self::is_block_checkout();
	}

	/** True when the cart page uses the Cart Block. */
	public static function is_block_cart(): bool {
		$page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'cart' ) : 0;
		return $page_id > 0 && has_block( 'woocommerce/cart', $page_id );
	}

	/** Checkout form page (not thank-you / order-pay). */
	public static function is_checkout_form(): bool {
		return function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && ! is_wc_endpoint_url( 'order-pay' );
	}

	public static function is_thankyou(): bool {
		return function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' );
	}

	public static function is_order_pay(): bool {
		return function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' );
	}

	/** 'checkout' | 'thankyou' | 'order-pay' | 'cart' | 'product' | 'shop' | 'other'. */
	public static function page_type(): string {
		if ( self::is_thankyou() ) {
			return 'thankyou';
		}
		if ( self::is_order_pay() ) {
			return 'order-pay';
		}
		if ( self::is_checkout_form() ) {
			return 'checkout';
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return 'cart';
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			return 'product';
		}
		if ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) {
			return 'shop';
		}
		return 'other';
	}

	/** Stable anonymous visitor/session key (Woo session customer id). */
	public static function session_key(): string {
		if ( function_exists( 'WC' ) && WC()->session ) {
			return (string) WC()->session->get_customer_id();
		}
		return '';
	}
}
