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

	/** What shoppers read of a bump. */
	const TEXTS = array( 'headline', 'description', 'checkbox_label' );

	/** The name a text of a bump has in WPML and Polylang. Translations hang on it: never change it. */
	public static function text_name( int $id, string $key ): string {
		return 'bump_' . $id . '_' . $key;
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
			'require_in_cart' => false,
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
			'exclude_in_cart' => ! empty( $raw['exclude_in_cart'] ) && empty( $raw['require_in_cart'] ),
			'require_in_cart' => ! empty( $raw['require_in_cart'] ),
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

	/**
	 * Ready-made bumps: wording, discount and position to start from. The offer product is always the merchant's choice.
	 *
	 * @return array<string,array{label:string,hint:string,headline:string,description:string,checkbox_label:string,discount_type:string,discount_value:float,slot:string}>
	 */
	public static function templates(): array {
		return array(
			'addon'     => array(
				'label'          => __( 'Small add-on with 10% off', 'paga' ),
				'hint'           => __( 'A low-priced extra that goes with most orders.', 'paga' ),
				'headline'       => __( 'Add this to your order and save 10%', 'paga' ),
				'description'    => __( 'A small extra you can add to this order.', 'paga' ),
				'checkbox_label' => __( 'Yes, add it to my order', 'paga' ),
				'discount_type'  => 'percent',
				'discount_value' => 10.0,
				'slot'           => 'before_payment',
			),
			'second'    => array(
				'label'          => __( 'One more at half price', 'paga' ),
				'hint'           => __( 'Offer a second unit of a product. Shown only when that product is in the cart.', 'paga' ),
				'headline'       => __( 'Get one more at half price', 'paga' ),
				'description'    => __( 'One more of this item, added to this order.', 'paga' ),
				'checkbox_label' => __( 'Yes, add one more at half price', 'paga' ),
				'discount_type'  => 'percent',
				'discount_value' => 50.0,
				'slot'           => 'after_order_review',
				'exclude_in_cart' => false,
				'require_in_cart' => true,
			),
			'protection' => array(
				'label'          => __( 'Protection or extended warranty', 'paga' ),
				'hint'           => __( 'A service product sold at its normal price.', 'paga' ),
				'headline'       => __( 'Protect your purchase', 'paga' ),
				'description'    => __( 'A protection plan, added to this order.', 'paga' ),
				'checkbox_label' => __( 'Yes, protect my order', 'paga' ),
				'discount_type'  => 'none',
				'discount_value' => 0.0,
				'slot'           => 'before_payment',
			),
			'gift_wrap' => array(
				'label'          => __( 'Gift wrapping', 'paga' ),
				'hint'           => __( 'A wrapping or gift-note product at its normal price.', 'paga' ),
				'headline'       => __( 'Is this a gift?', 'paga' ),
				'description'    => __( 'Gift wrapping, added to this order.', 'paga' ),
				'checkbox_label' => __( 'Yes, gift wrap my order', 'paga' ),
				'discount_type'  => 'none',
				'discount_value' => 0.0,
				'slot'           => 'after_order_review',
			),
			'priority'  => array(
				'label'          => __( 'Priority handling', 'paga' ),
				'hint'           => __( 'A paid extra that moves the order to the front of the queue.', 'paga' ),
				'headline'       => __( 'Skip the queue', 'paga' ),
				'description'    => __( 'Priority handling for this order.', 'paga' ),
				'checkbox_label' => __( 'Yes, send my order first', 'paga' ),
				'discount_type'  => 'none',
				'discount_value' => 0.0,
				'slot'           => 'after_place_order',
			),
			'side_cart' => array(
				'label'          => __( 'Last-minute deal in the side cart', 'paga' ),
				'hint'           => __( 'Shown in the side cart, before the customer reaches the checkout.', 'paga' ),
				'headline'       => __( 'Before you go: 15% off this', 'paga' ),
				'description'    => __( 'Add it to your order before you check out.', 'paga' ),
				'checkbox_label' => __( 'Add it for 15% less', 'paga' ),
				'discount_type'  => 'percent',
				'discount_value' => 15.0,
				'slot'           => self::SIDE_CART,
			),
		);
	}

	/** Defaults with a template's wording, discount and position laid over them (unknown key = plain defaults). */
	public static function from_template( string $key ): array {
		$all = self::templates();
		if ( ! isset( $all[ $key ] ) ) {
			return self::defaults();
		}
		return array_merge( self::defaults(), array_intersect_key( $all[ $key ], self::defaults() ) );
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
