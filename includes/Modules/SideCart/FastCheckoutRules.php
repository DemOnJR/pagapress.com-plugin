<?php
/**
 * Pure decisions for the drawer checkout (embed), Buy now and Skip cart.
 *
 * No WordPress calls. Unit-tested in tests/unit/SideCartFastCheckoutTest.php.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\SideCart;

defined( 'ABSPATH' ) || exit;

final class FastCheckoutRules {

	const EMBED_ARG   = 'pagapress_embed';
	const BUY_NOW_ARG = 'pagapress_buy_now';
	const MODES       = array( 'page', 'drawer' );

	public static function mode( $mode ): string {
		return in_array( (string) $mode, self::MODES, true ) ? (string) $mode : 'page';
	}

	/** Add ?pagapress_embed=1 to a URL (keeps an existing query and #fragment). */
	public static function embed_url( string $url ): string {
		return self::add_arg( $url, self::EMBED_ARG, '1' );
	}

	/** Add ?pagapress_buy_now=1 to a URL. */
	public static function buy_now_url( string $url ): string {
		return self::add_arg( $url, self::BUY_NOW_ARG, '1' );
	}

	public static function add_arg( string $url, string $key, string $value ): string {
		$fragment = '';
		$hash     = strpos( $url, '#' );
		if ( false !== $hash ) {
			$fragment = substr( $url, $hash );
			$url      = substr( $url, 0, $hash );
		}
		$url = (string) preg_replace( '/([?&])' . preg_quote( $key, '/' ) . '=[^&]*(&|$)/', '$1', $url );
		$url = rtrim( $url, '?&' );
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( $key ) . '=' . rawurlencode( $value ) . $fragment;
	}

	/** Strip pagapress_embed from a URL (for the "open normally" fallback). */
	public static function strip_embed( string $url ): string {
		$fragment = '';
		$hash     = strpos( $url, '#' );
		if ( false !== $hash ) {
			$fragment = substr( $url, $hash );
			$url      = substr( $url, 0, $hash );
		}
		$url = (string) preg_replace( '/([?&])' . self::EMBED_ARG . '=[^&]*(&|$)/', '$1', $url );
		return rtrim( $url, '?&' ) . $fragment;
	}

	/** Truthy request flag ("1", "yes", "true"). */
	public static function flag( array $request, string $key ): bool {
		if ( ! isset( $request[ $key ] ) || ! is_scalar( $request[ $key ] ) ) {
			return false;
		}
		return in_array( strtolower( (string) $request[ $key ] ), array( '1', 'yes', 'true', 'on' ), true );
	}

	/** The checkout is rendered as a minimal embed (drawer iframe). */
	public static function is_embed( array $get, string $page_type, string $mode ): bool {
		return 'drawer' === $mode && 'checkout' === $page_type && self::flag( $get, self::EMBED_ARG );
	}

	public static function is_buy_now( array $request ): bool {
		return self::flag( $request, self::BUY_NOW_ARG );
	}

	/**
	 * A thank-you / order-pay page requested inside the drawer iframe must not render there: answer with a
	 * tiny page that moves the top window instead (the page then renders once, at the top).
	 *
	 * @param string $page_type Context::page_type().
	 * @param string $dest      Sec-Fetch-Dest request header ('' when the browser does not send it).
	 * @param string $referer   Referer header.
	 */
	public static function should_break_out( string $page_type, string $dest, string $referer ): bool {
		if ( ! in_array( $page_type, array( 'thankyou', 'order-pay' ), true ) || 'iframe' !== strtolower( trim( $dest ) ) ) {
			return false;
		}
		return 1 === preg_match( '/[?&]' . self::EMBED_ARG . '=1(&|#|$)/', $referer );
	}

	/**
	 * Redirect the cart page to checkout?
	 *
	 * @param bool $enabled      "Skip cart page" option.
	 * @param bool $is_cart      Current page is the cart page.
	 * @param int  $items        Items in the cart.
	 * @param int  $error_count  Pending error notices (stay on the cart so they can be read and fixed).
	 * @param bool $is_post      The request is a form POST (cart updates redirect back to the cart first).
	 */
	public static function skip_cart( bool $enabled, bool $is_cart, int $items, int $error_count, bool $is_post ): bool {
		return $enabled && $is_cart && $items > 0 && 0 === $error_count && ! $is_post;
	}

	/** Product types that get a Buy now button by default. */
	public static function buy_now_supported( string $type, array $allowed = array( 'simple', 'variable' ) ): bool {
		return in_array( $type, $allowed, true );
	}
}
