<?php
/**
 * Express pay (Apple Pay, Google Pay and similar wallet buttons) and custom checkout fields. Pure, except current().
 *
 * A wallet button pays from its own sheet and never shows the shop's extra fields, so a required custom field
 * makes the order fail after the customer has already approved the payment. This class spots those requests
 * and works out which required answers are still missing, so they can be asked for after payment instead.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Fields;

defined( 'ABSPATH' ) || exit;

final class Express {

	const MODE_COLLECT = 'collect';
	const MODE_STRICT  = 'strict';

	/** Order meta: keys of required custom fields the customer has not answered yet. */
	const META_MISSING = '_pagapress_fields_missing';

	/** Order meta: the wallet type the order was paid with (apple_pay, google_pay, payment_request, …). */
	const META_TYPE = '_pagapress_fields_express';

	/** wc-ajax actions older payment-request buttons use to create the order from a product or cart page. */
	const AJAX_ACTIONS = array( 'wc_stripe_create_order', 'wcpay_create_order', 'wcpay_ece_create_order', 'wc_stripe_ece_create_order' );

	/** Request fields gateways use to name the wallet (Stripe, WooPayments). */
	const TYPE_KEYS = array( 'express_payment_type', 'payment_request_type' );

	/** Payment methods that have wallet buttons: the start of their id. */
	const GATEWAYS = array( 'stripe', 'woocommerce_payments' );

	/** The wallet type of the current request, or '' for a normal checkout. */
	public static function current(): string {
		// phpcs:disable WordPress.Security.NonceVerification -- Read-only detection of the request kind; WooCommerce verifies the order request itself.
		$get  = (array) wp_unslash( $_GET );
		$post = (array) wp_unslash( $_POST );
		// phpcs:enable WordPress.Security.NonceVerification
		$body   = array();
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only searched for a fixed string.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' === $method && false !== strpos( $uri, 'wc/store' ) ) {
			$json = json_decode( (string) file_get_contents( 'php://input' ), true );
			$body = is_array( $json ) ? $json : array();
		}
		/**
		 * Payment methods whose wallet buttons skip the checkout form (compared with the start of the method id).
		 *
		 * @param string[] $gateways Default: stripe, woocommerce_payments.
		 */
		$gateways = (array) apply_filters( 'pagapress_fields_express_gateways', self::GATEWAYS );
		$type     = self::from_request( $get, $post, $body, $gateways );
		/**
		 * The express-pay type of the current order request ('' = a normal checkout).
		 * Return a non-empty string for wallets PagaPress does not recognise.
		 *
		 * @param string $type   apple_pay, google_pay, payment_request, … or ''.
		 * @param array  $params Request fields.
		 */
		return (string) apply_filters( 'pagapress_fields_express_type', $type, array_merge( $get, $post, $body ) );
	}

	/**
	 * The wallet named in a request, believed only when the order is paid with a method that has wallet buttons.
	 * Otherwise anyone could add the marker to a cash-on-delivery order to skip required fields and dates.
	 *
	 * @param array    $get      Query.
	 * @param array    $post     Form post.
	 * @param array    $body     Store API JSON body.
	 * @param string[] $gateways Method id prefixes.
	 */
	public static function from_request( array $get, array $post, array $body, array $gateways = self::GATEWAYS ): string {
		$params = array_merge( $get, $post, $body );
		if ( isset( $params['requests'] ) ) {
			return ''; // Store API batch: the order is inside, wallets never send it like that.
		}
		// WooCommerce picks the endpoint from the query and the payment method from the submitted order.
		unset( $params['wc-ajax'] );
		if ( isset( $get['wc-ajax'] ) ) {
			$params['wc-ajax'] = $get['wc-ajax'];
		}
		$method = $body['payment_method'] ?? ( $post['payment_method'] ?? '' );
		foreach ( is_string( $method ) ? $gateways : array() as $prefix ) {
			if ( $method === $prefix || 0 === strpos( $method, $prefix . '_' ) ) {
				return self::detect( $params );
			}
		}
		return '';
	}

	/**
	 * The wallet type of an order request, or '' for a normal checkout.
	 *
	 * @param array $params Request fields: query, form post and (for the Store API) the JSON body, merged.
	 */
	public static function detect( array $params ): string {
		foreach ( self::TYPE_KEYS as $key ) {
			if ( isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) && '' !== (string) $params[ $key ] ) {
				return self::clean( (string) $params[ $key ] );
			}
		}
		// Store API: gateways put it in payment_data, either as a map or as a list of {key, value}.
		$data = $params['payment_data'] ?? null;
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				if ( is_array( $v ) && isset( $v['key'], $v['value'] ) ) {
					$k = $v['key'];
					$v = $v['value'];
				}
				if ( in_array( $k, self::TYPE_KEYS, true ) && is_scalar( $v ) && '' !== (string) $v ) {
					return self::clean( (string) $v );
				}
			}
		}
		if ( isset( $params['wc-ajax'] ) && is_scalar( $params['wc-ajax'] ) && in_array( (string) $params['wc-ajax'], self::AJAX_ACTIONS, true ) ) {
			return 'payment_request';
		}
		return '';
	}

	private static function clean( string $type ): string {
		$type = strtolower( preg_replace( '/[^A-Za-z0-9_\-]/', '', $type ) );
		return '' === $type ? 'express' : substr( $type, 0, 40 );
	}

	/**
	 * Make the given fields optional in one checkout section (the wallet cannot fill them in).
	 *
	 * @param array    $fields Section fields (key => WooCommerce field args).
	 * @param string[] $keys   Custom field keys.
	 */
	public static function relax( array $fields, array $keys ): array {
		foreach ( $keys as $key ) {
			if ( isset( $fields[ $key ] ) && is_array( $fields[ $key ] ) ) {
				$fields[ $key ]['required'] = false;
			}
		}
		return $fields;
	}

	/**
	 * Required custom fields that have no answer.
	 *
	 * @param array    $entries        Custom entries by key (key => entry with `required`, `section`).
	 * @param array    $values         Answers by key.
	 * @param string[] $hidden         Keys hidden by their conditions (not asked, so not missing).
	 * @param bool     $ship_different Whether a separate shipping address was given (shipping fields only count then).
	 * @return string[]
	 */
	public static function missing( array $entries, array $values, array $hidden, bool $ship_different ): array {
		$out = array();
		foreach ( $entries as $key => $e ) {
			if ( empty( $e['required'] ) || in_array( $key, $hidden, true ) ) {
				continue;
			}
			if ( 'shipping' === ( $e['section'] ?? '' ) && ! $ship_different ) {
				continue;
			}
			$value = $values[ $key ] ?? '';
			$value = is_array( $value ) ? implode( '', array_map( 'strval', $value ) ) : (string) $value;
			if ( '' === trim( $value ) || ( 'checkbox' === ( $e['type'] ?? '' ) && '0' === $value ) ) {
				$out[] = (string) $key;
			}
		}
		return $out;
	}

	/**
	 * Labels of the required custom fields, for the warning in the field editor.
	 *
	 * @param array $entries Custom entries by key.
	 * @return string[]
	 */
	public static function required_labels( array $entries ): array {
		$out = array();
		foreach ( $entries as $key => $e ) {
			if ( ! empty( $e['required'] ) ) {
				$out[] = '' !== (string) ( $e['label'] ?? '' ) ? (string) $e['label'] : (string) $key;
			}
		}
		return $out;
	}
}
