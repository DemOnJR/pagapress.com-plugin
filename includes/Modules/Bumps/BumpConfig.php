<?php
/**
 * Pure normalization/sanitization of a bump configuration (stored as post meta `_pagapress_bump`).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Bumps;

defined( 'ABSPATH' ) || exit;

final class BumpConfig {

	const META = '_pagapress_bump';

	/** Classic checkout slots => hook. `side_cart` is rendered by the sidecart module via `pagapress_bumps_for_slot`. */
	const CLASSIC_SLOTS = array(
		'before_customer_details' => 'woocommerce_checkout_before_customer_details',
		'before_payment'          => 'woocommerce_review_order_before_payment',
		'after_place_order'       => 'woocommerce_review_order_after_submit',
		'after_order_review'      => 'woocommerce_checkout_after_order_review',
	);

	const SIDE_CART = 'side_cart';

	/** Virtual slot used on the Checkout block: every checkout slot renders inside the order summary. */
	const BLOCK = 'block';

	public static function slots(): array {
		return array_merge( array_keys( self::CLASSIC_SLOTS ), array( self::SIDE_CART ) );
	}

	public static function defaults(): array {
		return array(
			'offer_id'        => 0,
			'discount_type'   => 'percent',
			'discount_value'  => 10.0,
			'headline'        => '',
			'description'     => '',
			'image_id'        => 0,
			'checkbox_label'  => '',
			'slot'            => 'before_payment',
			'priority'        => 10,
			'active'          => true,
			'start'           => 0,
			'end'             => 0,
			'exclude_in_cart' => true,
			'rules'           => array(),
		);
	}

	/**
	 * Sanitize raw input into a config array.
	 *
	 * @param array $raw Raw values (e.g. from the admin form, already unslashed).
	 */
	public static function sanitize( array $raw ): array {
		$d    = self::defaults();
		$slot = isset( $raw['slot'] ) ? (string) $raw['slot'] : $d['slot'];
		$out  = array(
			'offer_id'        => max( 0, (int) ( $raw['offer_id'] ?? 0 ) ),
			'discount_type'   => Pricing::sanitize_type( $raw['discount_type'] ?? 'none' ),
			'discount_value'  => is_numeric( $raw['discount_value'] ?? null ) ? max( 0.0, (float) $raw['discount_value'] ) : 0.0,
			'headline'        => sanitize_text_field( (string) ( $raw['headline'] ?? '' ) ),
			'description'     => wp_kses_post( (string) ( $raw['description'] ?? '' ) ),
			'image_id'        => max( 0, (int) ( $raw['image_id'] ?? 0 ) ),
			'checkbox_label'  => sanitize_text_field( (string) ( $raw['checkbox_label'] ?? '' ) ),
			'slot'            => in_array( $slot, self::slots(), true ) ? $slot : $d['slot'],
			'priority'        => (int) ( $raw['priority'] ?? $d['priority'] ),
			'active'          => ! empty( $raw['active'] ),
			'start'           => max( 0, (int) ( $raw['start'] ?? 0 ) ),
			'end'             => max( 0, (int) ( $raw['end'] ?? 0 ) ),
			'exclude_in_cart' => ! empty( $raw['exclude_in_cart'] ),
			'rules'           => RulesEngine::sanitize( $raw['rules'] ?? array() ),
		);
		if ( 'percent' === $out['discount_type'] ) {
			$out['discount_value'] = min( 100.0, $out['discount_value'] );
		}
		if ( $out['end'] && $out['start'] && $out['end'] < $out['start'] ) {
			$out['end'] = $out['start'];
		}
		return $out;
	}

	/**
	 * Merge stored meta with defaults (tolerates missing/old keys).
	 *
	 * @param mixed $stored Stored meta.
	 */
	public static function from_meta( $stored ): array {
		$stored = is_array( $stored ) ? $stored : array();
		return array_merge( self::defaults(), array_intersect_key( $stored, self::defaults() ) );
	}

	/** Is the bump scheduled to run at $now (unix time)? */
	public static function in_schedule( array $config, int $now ): bool {
		if ( ! empty( $config['start'] ) && $now < (int) $config['start'] ) {
			return false;
		}
		if ( ! empty( $config['end'] ) && $now > (int) $config['end'] ) {
			return false;
		}
		return true;
	}
}
