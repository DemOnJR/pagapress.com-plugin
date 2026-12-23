<?php
/**
 * Extra preparation days of a product: added to the lead time when the product is in the cart. The largest wins.
 *
 * A normal product meta, so WooCommerce's own CSV export and import carry it.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

defined( 'ABSPATH' ) || exit;

final class PrepDays {

	const META      = '_paga_prep_days';
	const MAX       = 365;
	const TRANSIENT = 'pagapress_delivery_max_prep';

	/** Days from a saved or typed value: 0 to 365, anything else is 0. */
	public static function clean( $value ): int {
		return is_numeric( $value ) ? (int) min( self::MAX, max( 0, floor( (float) $value ) ) ) : 0;
	}

	/**
	 * The product that needs the most time.
	 *
	 * @param array[] $items [ ['name' => string, 'days' => mixed], … ].
	 * @return array ['days' => int, 'name' => string]
	 */
	public static function largest( array $items ): array {
		$out = array(
			'days' => 0,
			'name' => '',
		);
		foreach ( $items as $item ) {
			$days = self::clean( $item['days'] ?? 0 );
			if ( $days > $out['days'] ) {
				$out = array(
					'days' => $days,
					'name' => (string) ( $item['name'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/** A variation's own number, else its product's. "0" on a variation is its own: no extra days. */
	public static function of_product( $product ): int {
		if ( ! $product instanceof \WC_Product ) {
			return 0;
		}
		$own = $product->get_meta( self::META, true, 'edit' );
		if ( '' === (string) $own && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$own    = $parent ? $parent->get_meta( self::META, true, 'edit' ) : '';
		}
		return self::clean( $own );
	}

	public static function in_cart(): array {
		$items = array();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $line ) {
				$product = $line['data'] ?? null;
				if ( $product instanceof \WC_Product ) {
					$items[] = array(
						'name' => $product->get_name(),
						'days' => self::of_product( $product ),
					);
				}
			}
		}
		return self::largest( $items );
	}

	public static function in_order( \WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'name' => $item->get_name(),
				'days' => self::of_product( $item->get_product() ),
			);
		}
		return self::largest( $items );
	}

	/** The largest number of any product: the Checkout block's date list is built before the cart is known. */
	public static function max_in_shop(): int {
		$max = get_transient( self::TRANSIENT );
		if ( false === $max ) {
			global $wpdb;
			$max = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cached in the transient.
			set_transient( self::TRANSIENT, $max, DAY_IN_SECONDS ); // A day: it may change while the module is off.
		}
		return self::clean( $max );
	}

	/** Hooked to added / updated / deleted post meta. */
	public static function forget( $meta_id, $post_id = 0, $meta_key = '' ): void {
		if ( self::META === $meta_key ) {
			delete_transient( self::TRANSIENT );
		}
	}

	/* ------------------------------------------------------------------
	 * Product screen
	 * ---------------------------------------------------------------- */

	public static function admin_hooks(): void {
		add_action( 'woocommerce_product_options_shipping', array( __CLASS__, 'product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ) );
		add_action( 'woocommerce_variation_options_dimensions', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 10, 2 );
	}

	public static function product_field(): void {
		woocommerce_wp_text_input(
			array(
				'id'                => self::META,
				'label'             => __( 'Extra preparation days', 'paga' ),
				'description'       => __( 'Added to your lead time when this product is in the cart.', 'paga' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) self::MAX,
					'step' => '1',
				),
			)
		);
	}

	/** @param \WC_Product $product Product being saved (WooCommerce checked the nonce). */
	public static function save_product( $product ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ self::META ] ) ) {
			$days = self::clean( sanitize_text_field( wp_unslash( $_POST[ self::META ] ) ) );
			if ( $days ) {
				$product->update_meta_data( self::META, $days );
			} else {
				$product->delete_meta_data( self::META );
			}
		}
		// phpcs:enable
	}

	public static function variation_field( $loop, $variation_data, $variation ): void {
		$value  = get_post_meta( $variation->ID, self::META, true );
		$parent = get_post_meta( $variation->post_parent, self::META, true );
		woocommerce_wp_text_input(
			array(
				'id'                => self::META . '_variation_' . (int) $loop,
				'name'              => self::META . '_variation[' . (int) $loop . ']',
				'label'             => __( 'Extra preparation days', 'paga' ),
				'value'             => $value,
				'placeholder'       => (string) self::clean( $parent ),
				'description'       => __( 'Added to your lead time when this product is in the cart.', 'paga' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'wrapper_class'     => 'form-row form-row-full',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) self::MAX,
					'step' => '1',
				),
			)
		);
	}

	/** @param \WC_Product_Variation $variation Variation being saved. */
	public static function save_variation( $variation, $i ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ self::META . '_variation' ][ $i ] ) ) {
			$value = trim( sanitize_text_field( wp_unslash( $_POST[ self::META . '_variation' ][ $i ] ) ) );
			// Empty: take the product's. A typed 0 is an answer of its own.
			if ( '' === $value ) {
				$variation->delete_meta_data( self::META );
			} else {
				$variation->update_meta_data( self::META, self::clean( $value ) );
			}
		}
		// phpcs:enable
	}
}
