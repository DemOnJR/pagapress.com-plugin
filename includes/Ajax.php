<?php
/**
 * Front-end AJAX endpoints on Woo's own wc-ajax router (cart + session are loaded there).
 *
 * We only ADD endpoints (wc_ajax_pagapress_*). We never touch or remove Woo's or other plugins' handlers.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Ajax {

	const NONCE_ACTION = 'pagapress-front';

	public static function init(): void {
		self::front( 'track', array( __CLASS__, 'handle_track' ) );
		self::front( 'nonce', array( __CLASS__, 'handle_nonce' ) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api_callback();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api_callback' ) );
		}
	}

	/**
	 * Single Store API update callback for the Checkout/Cart blocks (JS: PagaPress.refreshCheckout(data)).
	 * Modules listen on `pagapress_store_api_update` and act on $data['action'] (e.g. 'bump_toggle').
	 */
	public static function register_store_api_callback(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'pagapress',
				'callback'  => static function ( $data ) {
					$data = is_array( $data ) ? $data : array();
					do_action( 'pagapress_store_api_update', isset( $data['action'] ) ? sanitize_key( $data['action'] ) : 'refresh', $data );
				},
			)
		);
	}

	/**
	 * Register a front-end endpoint: wc-ajax=pagapress_{$action}.
	 *
	 * @param string   $action   Endpoint suffix.
	 * @param callable $callback Handler; should call wp_send_json_success/error.
	 */
	public static function front( string $action, callable $callback ): void {
		add_action( 'wc_ajax_pagapress_' . $action, $callback );
	}

	/** Endpoint URL for JS / PHP use. */
	public static function url( string $action ): string {
		return class_exists( '\WC_AJAX' ) ? \WC_AJAX::get_endpoint( 'pagapress_' . $action ) : '';
	}

	/** Verify the front nonce; dies with JSON error when invalid. */
	public static function verify(): void {
		$nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Please refresh the page.', 'pagapress' ) ), 403 );
		}
	}

	/**
	 * Fresh front nonce. Page caches (WP Super Cache, WP Rocket, Cloudflare APO...) can serve HTML older than
	 * the nonce lifetime; core JS calls this once after a 403 and retries. A nonce is not a secret, and this
	 * endpoint only returns one bound to the requesting visitor, so it adds no CSRF exposure.
	 */
	public static function handle_nonce(): void {
		nocache_headers();
		wp_send_json_success( array( 'nonce' => wp_create_nonce( self::NONCE_ACTION ) ) );
	}

	/** Generic JS tracking endpoint → Events::track(). Only whitelisted client-side events. */
	public static function handle_track(): void {
		self::verify();
		$event   = isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in handle_track() via self::verify().
		$allowed = (array) apply_filters( 'pagapress_client_events', array( 'checkout_view', 'step_view', 'bump_view', 'upsell_view', 'sidecart_open', 'reward_unlocked' ) );
		if ( ! in_array( $event, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => 'bad event' ), 400 );
		}
		$props = isset( $_POST['props'] ) && is_array( $_POST['props'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['props'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in handle_track() via self::verify().
		Events::track( $event, $props );
		wp_send_json_success();
	}
}
