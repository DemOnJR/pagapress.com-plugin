<?php
/**
 * A product that is given for free, by a promotion or by a goal of the side cart.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Gift {

	/** @var array<string,float> What unpaid orders of others hold back, per product (asked once per request). */
	private static $held = array();

	/** Why a product cannot be given, in a sentence for the shop owner; '' when it can. */
	public static function problem( int $product_id ): string {
		$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
		if ( ! $product || 'trash' === $product->get_status() ) {
			return __( 'The gift no longer exists. Choose another product.', 'paga' );
		}
		if ( $product->is_type( array( 'variable', 'grouped', 'external' ) ) || ( $product->is_type( 'variation' ) && in_array( '', array_map( 'strval', wc_get_product_variation_attributes( $product_id ) ), true ) ) ) {
			return __( 'The gift has options to choose from. Choose one option.', 'paga' );
		}
		// The owner may buy a draft, shoppers may not.
		if ( ! self::published( $product_id ) || ! $product->is_purchasable() ) {
			return __( 'The gift is not for sale. Publish it and give it a price.', 'paga' );
		}
		return $product->is_in_stock() ? '' : __( 'The gift is out of stock, so nobody gets it.', 'paga' );
	}

	/** Can shoppers see this product, and for a variation also its product? */
	public static function published( int $product_id ): bool {
		$parent = 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : 0;
		return 'publish' === get_post_status( $product_id ) && ( ! $parent || 'publish' === get_post_status( $parent ) );
	}

	/**
	 * The product to put in this cart, or null when it cannot be given. The gift must be in stock besides what the shopper
	 * buys: WooCommerce would refuse the whole order otherwise.
	 *
	 * @param int           $product_id Product or variation.
	 * @param int           $qty        How many are given.
	 * @param \WC_Cart|null $cart       Cart.
	 * @param callable      $is_it      Is this cart item the gift itself?
	 */
	public static function for_cart( int $product_id, int $qty, $cart, callable $is_it ): ?\WC_Product {
		if ( '' !== self::problem( $product_id ) ) {
			return null;
		}
		$product = wc_get_product( $product_id );
		$qty     = $product->is_sold_individually() ? 1 : $qty; // The cart takes one of these, however many are given.
		if ( ! $cart || ! $product->managing_stock() || $product->backorders_allowed() ) {
			return $product;
		}
		$stock_id = $product->get_stock_managed_by_id();
		foreach ( $cart->get_cart() as $item ) {
			if ( ( $item['data'] ?? null ) instanceof \WC_Product && $item['data']->get_stock_managed_by_id() === $stock_id && ! $is_it( $item ) ) {
				$qty += (int) $item['quantity'];
			}
		}
		return (float) $product->get_stock_quantity() - self::held( $product ) >= $qty ? $product : null;
	}

	/**
	 * Gifts are put right while the cart is calculated, but the cart and checkout pages check the stock before that: a gift that
	 * sold out would refuse the whole order, and the shopper cannot take it out. So calculate first.
	 */
	public static function refresh(): void {
		$cart = WC()->cart;
		if ( ! $cart || did_action( 'woocommerce_after_calculate_totals' ) ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( ! empty( $item['pagapress_gift'] ) || ! empty( $item['pagapress_promo_gift'] ) ) {
				$cart->calculate_totals();
				return;
			}
		}
	}

	/** Stock that unpaid orders hold back; the shopper's own unfinished order does not count. */
	private static function held( \WC_Product $product ): float {
		$own = WC()->session ? absint( WC()->session->get( 'order_awaiting_payment' ) ) : 0;
		$own = $own || ! WC()->session ? $own : absint( WC()->session->get( 'store_api_draft_order' ) );
		$key = $product->get_stock_managed_by_id() . ':' . $own;
		if ( ! isset( self::$held[ $key ] ) ) {
			self::$held[ $key ] = function_exists( 'wc_get_held_stock_quantity' ) ? (float) wc_get_held_stock_quantity( $product, $own ) : 0.0;
		}
		return self::$held[ $key ];
	}
}
