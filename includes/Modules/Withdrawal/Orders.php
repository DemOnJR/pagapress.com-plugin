<?php
/**
 * An order as the withdrawal form sees it: may it be withdrawn from, and which of its items.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Withdrawal;

use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Orders {

	/** open | late | closed | none (no right of withdrawal here). */
	public static function state( \WC_Order $order ): string {
		$base    = wc_get_base_location();
		$applies = Rules::in_eu( array( (string) ( $base['country'] ?? '' ), $order->get_billing_country(), $order->get_shipping_country() ) );
		/**
		 * Whether an order has the button: by default when the shop or the customer is in the EU or the EEA.
		 *
		 * @param bool      $applies Show it.
		 * @param \WC_Order $order   Order.
		 */
		if ( ! apply_filters( 'pagapress_withdrawal_applies', $applies, $order ) ) {
			return 'none';
		}
		$done  = $order->get_date_completed();
		$state = Rules::state( $order->get_status(), $done && $order->has_status( 'completed' ) ? $done->getTimestamp() : 0, (int) Settings::get( Module::ID, 'days' ), time() );
		if ( 'closed' !== $state && ! array_filter( self::lines( $order ), static function ( $l ) { return 'excluded' !== $l['state']; } ) ) {
			return 'none';
		}
		return $state;
	}

	/**
	 * Lines of the order: id => [ 'text' => "2 × Name", 'state' => 'open' | 'done' (withdrawn before) | 'excluded' ].
	 */
	public static function lines( \WC_Order $order ): array {
		$done = array();
		foreach ( Requests::of_order( $order->get_id() ) as $r ) {
			$done += $r['items'];
		}
		$products   = array_map( 'intval', (array) Settings::get( Module::ID, 'exclude_products', array() ) );
		$categories = array_map( 'intval', (array) Settings::get( Module::ID, 'exclude_categories', array() ) );
		$out        = array();
		foreach ( $order->get_items() as $id => $item ) {
			$qty = (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $id );
			if ( ! $item instanceof \WC_Order_Item_Product || $qty <= 0 ) {
				continue;
			}
			$ids      = array_filter( array( (int) $item->get_product_id(), (int) $item->get_variation_id() ) );
			$excluded = array_intersect( $ids, $products ) || ( $categories && $item->get_product_id() && array_intersect( wc_get_product_cat_ids( $item->get_product_id() ), $categories ) );
			$out[ (int) $id ] = array(
				/* translators: 1: quantity, 2: product name */
				'text'  => sprintf( __( '%1$s × %2$s', 'paga' ), wc_format_localized_decimal( (string) $qty ), wp_strip_all_tags( html_entity_decode( $item->get_name(), ENT_QUOTES, 'UTF-8' ) ) ),
				'state' => isset( $done[ (int) $id ] ) ? 'done' : ( $excluded ? 'excluded' : 'open' ),
			);
		}
		return $out;
	}

	/** Proves that the link was shown to the customer: on the order, or in an email about it. */
	private static function token( \WC_Order $order ): string {
		return substr( hash_hmac( 'sha256', 'withdrawal|' . $order->get_id() . '|' . $order->get_order_key(), wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function ref( \WC_Order $order ): string {
		return $order->get_id() . '.' . self::token( $order );
	}

	/** The order of such a link, or null. */
	public static function by_ref( string $ref ): ?\WC_Order {
		$order = preg_match( '/^(\d+)\.[a-f0-9]{32}$/', $ref, $m ) ? wc_get_order( (int) $m[1] ) : null;
		return $order instanceof \WC_Order && ! $order instanceof \WC_Order_Refund && hash_equals( self::ref( $order ), $ref ) ? $order : null;
	}

	/** The order somebody means who typed its number and email address. */
	public static function find( string $number, string $email ): ?\WC_Order {
		$number = ltrim( trim( $number ), '# ' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, which plugins with their own order numbers answer.
		$id    = absint( apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $number ) );
		$order = $id ? wc_get_order( $id ) : null;
		return $order instanceof \WC_Order && '' !== $email && strtolower( $order->get_billing_email() ) === strtolower( $email ) ? $order : null;
	}
}
