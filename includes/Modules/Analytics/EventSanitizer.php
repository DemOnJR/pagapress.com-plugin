<?php
/**
 * Pure event normalisation: validates names, strips PII, builds the row to persist.
 *
 * No WordPress calls except stubs available in tests (sanitize_key).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

final class EventSanitizer {

	/** Keys that are always dropped (exact match, lower-case). */
	const PII_KEYS = array(
		'name',
		'first_name',
		'last_name',
		'firstname',
		'lastname',
		'full_name',
		'fullname',
		'surname',
		'display_name',
		'customer_name',
		'username',
		'user_login',
		'company',
		'city',
		'state',
		'country_name',
		'ip',
		'tel',
		'telephone',
		'mobile',
		'user_agent',
		'ua',
		'dob',
		'birthday',
	);

	/** Substrings that mark a key as PII. */
	const PII_FRAGMENTS = array( 'email', 'e-mail', 'mail', 'phone', 'password', 'address', 'postcode', 'zip', 'street', 'billing_', 'shipping_first', 'shipping_last', 'shipping_addr', 'shipping_company' );

	/** Keys promoted to columns (never stored in meta). */
	const COLUMN_KEYS = array( 'session', 'order_id', 'object_id', 'value' );

	/** Fallback keys for object_id, in order. */
	const OBJECT_KEYS = array( 'object_id', 'bump_id', 'upsell_id', 'offer_id', 'product_id' );

	const MAX_META_KEYS  = 20;
	const MAX_META_CHARS = 190;

	public static function is_valid_event( string $event ): bool {
		return 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $event );
	}

	/**
	 * A visit or a click, as opposed to what an order or a background job reports. Those of people who manage the shop
	 * are not counted: they are testing, not shopping.
	 */
	public static function is_browsing_event( string $event ): bool {
		return self::is_view_event( $event ) || in_array( $event, array( 'sidecart_open', 'reward_unlocked', 'bump_accept', 'bump_remove', 'upsell_accept', 'recovery_click', 'email_captured', 'affiliate_visit' ), true );
	}

	public static function is_view_event( string $event ): bool {
		return '_view' === substr( $event, -5 );
	}

	public static function is_pii_key( string $key ): bool {
		$key = strtolower( $key );
		if ( in_array( $key, self::PII_KEYS, true ) ) {
			return true;
		}
		foreach ( self::PII_FRAGMENTS as $fragment ) {
			if ( false !== strpos( $key, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	/** True if a value looks like an email address (never stored, whatever the key). */
	public static function looks_like_email( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/[^@\s]+@[^@\s]+\.[a-z]{2,}/i', $value );
	}

	/**
	 * Normalise raw props into the row columns + PII-free meta.
	 *
	 * @param array $props Raw props from Events::track().
	 * @return array{session:string,order_id:int,object_id:int,value:float,meta:array}
	 */
	public static function normalize( array $props ): array {
		$object_id = 0;
		foreach ( self::OBJECT_KEYS as $key ) {
			if ( isset( $props[ $key ] ) && is_numeric( $props[ $key ] ) && (int) $props[ $key ] > 0 ) {
				$object_id = (int) $props[ $key ];
				break;
			}
		}

		$session = isset( $props['session'] ) && is_scalar( $props['session'] ) ? (string) $props['session'] : '';
		$session = substr( preg_replace( '/[^A-Za-z0-9_\-:.]/', '', $session ), 0, 64 );

		$value = isset( $props['value'] ) && is_numeric( $props['value'] ) ? round( (float) $props['value'], 4 ) : 0.0;
		// decimal(19,4) bounds.
		$value = max( -999999999999999.0, min( 999999999999999.0, $value ) );

		$meta = array();
		foreach ( $props as $key => $raw ) {
			if ( count( $meta ) >= self::MAX_META_KEYS ) {
				break;
			}
			$key = sanitize_key( (string) $key );
			if ( '' === $key || in_array( $key, self::COLUMN_KEYS, true ) || in_array( $key, self::OBJECT_KEYS, true ) || self::is_pii_key( $key ) ) {
				continue;
			}
			if ( is_bool( $raw ) ) {
				$raw = $raw ? 1 : 0;
			}
			if ( ! is_scalar( $raw ) || self::looks_like_email( $raw ) ) {
				continue;
			}
			if ( is_string( $raw ) ) {
				$raw = substr( trim( $raw ), 0, self::MAX_META_CHARS );
			}
			$meta[ $key ] = $raw;
		}

		return array(
			'session'   => $session,
			'order_id'  => isset( $props['order_id'] ) && is_numeric( $props['order_id'] ) ? max( 0, (int) $props['order_id'] ) : 0,
			'object_id' => $object_id,
			'value'     => $value,
			'meta'      => $meta,
		);
	}

	/** Extra discriminator for view de-duplication (e.g. which step was viewed). */
	public static function view_discriminator( array $meta ): string {
		return isset( $meta['step'] ) && is_scalar( $meta['step'] ) ? (string) $meta['step'] : '';
	}
}
