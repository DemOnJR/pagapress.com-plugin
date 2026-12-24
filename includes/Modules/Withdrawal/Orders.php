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

	/** "2 × Name". */
	public static function text( float $qty, string $name ): string {
		/* translators: 1: quantity, 2: product name */
		return sprintf( __( '%1$s × %2$s', 'paga' ), wc_format_localized_decimal( (string) $qty ), $name );
	}

	/**
	 * Lines of the order: id => [ 'text' => "2 × Name", 'name' => Name, 'left' => how many can go,
	 * 'state' => 'open' | 'done' (withdrawn before) | 'excluded' ].
	 */
	public static function lines( \WC_Order $order ): array {
		$sent = array();
		foreach ( Requests::of_order( $order->get_id() ) as $r ) {
			foreach ( $r['qty'] as $id => $qty ) {
				$sent[ (int) $id ][] = $qty;
			}
		}
		$products   = self::everywhere( (array) Settings::get( Module::ID, 'exclude_products', array() ), 'product' );
		$categories = self::everywhere( (array) Settings::get( Module::ID, 'exclude_categories', array() ), 'product_cat' );
		$out        = array();
		foreach ( $order->get_items() as $id => $item ) {
			$ordered  = (float) $item->get_quantity();
			$refunded = -1 * (float) $order->get_qty_refunded_for_item( $id );
			if ( ! $item instanceof \WC_Order_Item_Product || $ordered - $refunded <= 0 ) {
				continue;
			}
			$product  = (int) $item->get_product_id();
			$ids      = self::everywhere( array_filter( array( $product, (int) $item->get_variation_id() ) ), 'product' );
			$excluded = array_intersect( $ids, $products ) || ( $categories && $product && array_intersect( self::everywhere( wc_get_product_cat_ids( $product ), 'product_cat' ), $categories ) );
			$left     = Rules::left( $ordered, $refunded, $sent[ (int) $id ] ?? array() );
			$name     = wp_strip_all_tags( html_entity_decode( $item->get_name(), ENT_QUOTES, 'UTF-8' ) );
			$out[ (int) $id ] = array(
				'text'  => self::text( $left > 0 ? $left : $ordered - $refunded, $name ),
				'name'  => $name,
				'left'  => $left,
				'state' => $left <= 0 ? 'done' : ( $excluded ? 'excluded' : 'open' ),
			);
		}
		return $out;
	}

	/**
	 * Numbers of products or categories, with those of the same thing in the shop's main language: with WPML and Polylang
	 * each language has its own.
	 *
	 * @param array  $ids  Numbers.
	 * @param string $type product | product_cat.
	 * @return int[]
	 */
	private static function everywhere( array $ids, string $type ): array {
		$out = array_map( 'intval', $ids );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filters; Polylang answers them too.
		$main = $out && has_filter( 'wpml_object_id' ) ? (string) apply_filters( 'wpml_default_language', '' ) : '';
		foreach ( '' !== $main ? $out : array() as $id ) {
			$out[] = (int) apply_filters( 'wpml_object_id', $id, 'product' === $type && 'product_variation' === get_post_type( $id ) ? 'product_variation' : $type, true, $main );
		}
		// phpcs:enable
		return array_values( array_unique( array_filter( $out ) ) );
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
