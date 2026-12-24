<?php
/**
 * Shareable promo links: `?pagapress_promo=CODE` on any front-end URL, and optionally `/go/CODE/` (no rewrite
 * rules needed). CODE is either a promotion code (a rule with the "Arrived via promo link" condition) or a
 * normal WooCommerce coupon code.
 *
 * Handled on `wp_loaded`, before templates render, then redirected (302, no-cache) to the clean URL, so page
 * caches never store a response for it. WP Super Cache does not serve cached pages for URLs with a query string
 * (the "Don't cache pages with GET parameters" default, and its mod_rewrite rules require an empty query
 * string); `/go/CODE/` always answers with a redirect, which WPSC never caches.
 *
 * The code is stored in the WooCommerce session (cookie set immediately, so it works for brand-new
 * visitors); a coupon is applied as soon as the cart has items.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class PromoLinks {

	const PARAM     = 'pagapress_promo';
	const S_PENDING = 'pagapress_promo_pending_coupons';
	const NOTICE_COOKIE = 'pagapress_promo_notice';

	/** @var Module */
	private $module;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function hooks(): void {
		add_action( 'wp_loaded', array( $this, 'maybe_handle' ), 30 );
		add_action( 'wp_loaded', array( $this, 'apply_pending' ), 40 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'apply_pending' ), 40 );
	}

	/** Code from the request ('' when none). */
	private function requested(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, idempotent campaign link.
		if ( isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ) {
			return substr( sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ), 0, 60 );
		}
		// phpcs:enable
		if ( ! $this->module->get( 'pretty_links' ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$rel  = '/' . ltrim( substr( $path, strlen( rtrim( $home, '/' ) ) ), '/' );
		$base = trim( (string) $this->module->get( 'pretty_base' ), '/' );
		$base = '' !== $base ? preg_quote( $base, '#' ) : 'go';
		if ( preg_match( '#^/' . $base . '/([A-Za-z0-9_\-]{1,60})/?$#', $rel, $m ) ) {
			return $m[1];
		}
		return '';
	}

	public function maybe_handle(): void {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$raw = $this->requested();
		if ( '' === $raw ) {
			return;
		}
		$result = $this->handle( $raw );
		if ( $result['message'] ) {
			wc_add_notice( $result['message'], $result['ok'] ? 'success' : 'error' );
			// The landing page may come from a page cache (no Woo notice there): front.js shows this once.
			if ( ! headers_sent() ) {
				$value = (string) wp_json_encode( array( 'm' => wp_strip_all_tags( $result['message'] ), 'ok' => (bool) $result['ok'] ) );
				setcookie( self::NOTICE_COOKIE, $value, time() + 120, defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/', defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '', is_ssl(), false );
			}
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- page-cache convention.
		}
		$target = $this->clean_url();
		nocache_headers();
		wp_safe_redirect( (string) apply_filters( 'pagapress_promotions_promo_link_redirect', $target, $raw, $result ), 302 );
		exit;
	}

	/**
	 * Store a promo code or a coupon for this visitor.
	 *
	 * @return array{ok: bool, type: string, code: string, message: string}
	 */
	public function handle( string $raw ): array {
		WC()->session->set_customer_session_cookie( true );
		$promo    = RuleSchema::code( $raw );
		$compiled = Repository::compiled();
		$codes    = RuleSchema::promo_codes( (array) ( $compiled['rules'] ?? array() ) );
		$out      = array(
			'ok'      => false,
			'type'    => '',
			'code'    => $promo,
			'message' => __( 'Sorry, this promotion link is not valid or has expired.', 'paga' ),
		);
		if ( '' !== $promo && in_array( $promo, $codes, true ) ) {
			$stored = (array) WC()->session->get( CartBridge::S_CODES, array() );
			if ( ! in_array( $promo, $stored, true ) ) {
				$stored[] = $promo;
			}
			WC()->session->set( CartBridge::S_CODES, array_slice( $stored, -10 ) );
			$out = array(
				'ok'      => true,
				'type'    => 'promotion',
				'code'    => $promo,
				'message' => \PagaPress\Settings::text( 'promotions', 'link_notice' ),
			);
		} else {
			$coupon = wc_format_coupon_code( $raw );
			if ( '' !== $coupon && ! Api::is_pagapress_code( $coupon ) && wc_get_coupon_id_by_code( $coupon ) ) {
				$out = array(
					'ok'      => true,
					'type'    => 'coupon',
					'code'    => $coupon,
					'message' => '',
				);
				if ( WC()->cart && ! WC()->cart->is_empty() ) {
					if ( ! WC()->cart->has_discount( $coupon ) && ! WC()->cart->apply_coupon( $coupon ) && self::keep( $coupon ) ) { // Woo adds its own notice.
						/* translators: %s: coupon code */
						$out['message'] = sprintf( __( 'Coupon “%s” will be applied as soon as your cart qualifies for it.', 'paga' ), wc_strtoupper( $coupon ) );
					}
				} else {
					self::keep( $coupon );
					/* translators: %s: coupon code */
					$out['message'] = sprintf( __( 'Coupon “%s” will be applied as soon as you add something to your cart.', 'paga' ), wc_strtoupper( $coupon ) );
				}
			}
		}
		$out = (array) apply_filters( 'pagapress_promotions_promo_link_result', $out, $raw );
		do_action( 'pagapress_promotions_promo_link', $out, $raw );
		return $out;
	}

	/** Current URL without the parameter (or the home page / `?to=` for /go/ links). */
	private function clean_url(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		if ( isset( $_GET[ self::PARAM ] ) ) {
			// REQUEST_URI already contains any subdirectory: rebuild from the home host only.
			$port = wp_parse_url( home_url(), PHP_URL_PORT );
			$url  = ( is_ssl() ? 'https://' : 'http://' ) . wp_parse_url( home_url(), PHP_URL_HOST ) . ( $port ? ':' . $port : '' ) . $uri;
			return remove_query_arg( self::PARAM, $url );
		}
		$to = isset( $_GET['to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['to'] ) ), '' ) : '';
		// phpcs:enable
		return '' !== $to ? $to : home_url( '/' );
	}

	/** Remember a coupon until the cart can have it. False when it never will: gone, expired or used up. */
	public static function keep( string $code ): bool {
		$coupon = new \WC_Coupon( $code );
		$until  = $coupon->get_date_expires();
		if ( ! $coupon->get_id() || ( $until && $until->getTimestamp() < time() ) || ( $coupon->get_usage_limit() > 0 && $coupon->get_usage_count() >= $coupon->get_usage_limit() ) ) {
			return false;
		}
		$pending   = (array) WC()->session->get( self::S_PENDING, array() );
		$pending[] = $code;
		WC()->session->set( self::S_PENDING, array_slice( array_values( array_unique( $pending ) ), -5 ) );
		return true;
	}

	/** Apply the coupons of links and the popup as soon as the cart qualifies; until then without a word. */
	public function apply_pending(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		$pending = (array) WC()->session->get( self::S_PENDING, array() );
		if ( ! $pending ) {
			return;
		}
		WC()->session->set( self::S_PENDING, array() );
		foreach ( $pending as $code ) {
			if ( WC()->cart->has_discount( (string) $code ) ) {
				continue;
			}
			if ( true === ( new \WC_Discounts( WC()->cart ) )->is_coupon_valid( new \WC_Coupon( (string) $code ) ) ) {
				WC()->cart->apply_coupon( (string) $code );
			} else {
				self::keep( (string) $code );
			}
		}
	}
}
