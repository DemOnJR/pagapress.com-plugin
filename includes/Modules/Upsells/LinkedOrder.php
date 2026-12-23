<?php
/**
 * Default accept handler: creates a NEW linked order for the offer and sends the customer to its
 * order-pay page (works with any gateway; saved payment methods make it one click there).
 *
 * Replace via the `pagapress_upsells_accept_handler` filter for gateway-specific charging.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

use PagaPress\Choices;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class LinkedOrder {

	const CANCEL_HOOK = 'pagapress_upsells_cancel_unpaid';

	/**
	 * @param \WC_Order $parent Paid parent order.
	 * @param array     $offer  Offer (Offers::get()), with `choice` for a product with options.
	 * @return array{order_id:int,redirect:string}|\WP_Error
	 */
	public function __invoke( \WC_Order $parent, array $offer ) {
		$product = Offers::product( $offer );
		if ( ! $product ) {
			return new \WP_Error( 'pagapress_upsell_product', __( 'Sorry, this offer is no longer available.', 'paga' ) );
		}
		$variation = array();
		if ( Choices::needed( $product ) ) {
			$picked = Choices::pick( $product, (string) ( $offer['choice'] ?? '' ) );
			if ( ! $picked ) {
				return new \WP_Error( 'pagapress_upsell_choice', empty( $offer['choice'] ) ? __( 'Please choose an option first.', 'paga' ) : __( 'This option is no longer available. Please choose another one.', 'paga' ) );
			}
			$product   = $picked['product'];
			$variation = array( 'variation' => $picked['attributes'] );
		}
		$unit = Offers::price( $offer, $product );

		$order = wc_create_order(
			array(
				'customer_id' => $parent->get_customer_id(),
				'created_via' => 'pagapress_upsell',
				'status'      => 'pending',
			)
		);
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$order->set_currency( $parent->get_currency() );
		$order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );
		$order->set_address( $parent->get_address( 'billing' ), 'billing' );
		$order->set_address( $parent->get_address( 'shipping' ), 'shipping' );
		$order->set_payment_method( $parent->get_payment_method() );
		$order->set_payment_method_title( $parent->get_payment_method_title() );
		$order->set_customer_ip_address( \WC_Geolocation::get_ip_address() );
		$order->set_customer_user_agent( wc_get_user_agent() );

		if ( 'yes' === $parent->get_meta( 'is_vat_exempt' ) ) {
			$order->update_meta_data( 'is_vat_exempt', 'yes' ); // WooCommerce's own mark: no tax is added below.
		}

		$excl    = wc_get_price_excluding_tax( $product, array( 'qty' => 1, 'price' => $unit ) );
		$item_id = $order->add_product(
			$product,
			1,
			array(
				'subtotal' => $excl,
				'total'    => $excl,
			) + $variation
		);
		if ( $item_id ) {
			wc_add_order_item_meta( $item_id, '_pagapress_upsell_offer', (int) $offer['id'] );
		}

		if ( $product->needs_shipping() ) {
			$mode = (string) Settings::get( 'upsells', 'shipping_mode', 'free' );
			if ( 'none' !== $mode ) {
				$shipping = new \WC_Order_Item_Shipping();
				/* translators: %s: parent order number */
				$shipping->set_method_title( sprintf( __( 'Shipping (sent with order #%s)', 'paga' ), $parent->get_order_number() ) );
				$shipping->set_method_id( 'pagapress_upsell' );
				$shipping->set_total( 'flat' === $mode ? wc_format_decimal( (float) Settings::get( 'upsells', 'shipping_flat', 0 ) ) : 0 );
				$order->add_item( $shipping );
			}
		}

		$order->update_meta_data( '_pagapress_upsell_parent', $parent->get_id() );
		$order->update_meta_data( '_pagapress_upsell_offer_id', (int) $offer['id'] );
		do_action( 'pagapress_upsells_before_linked_order_save', $order, $parent, $offer );
		$order->calculate_totals( true );
		$order->save();

		/* translators: 1: offer title, 2: parent order number */
		$order->add_order_note( sprintf( __( 'After-purchase offer "%1$s" accepted after order #%2$s. Awaiting payment.', 'paga' ), $offer['title'], $parent->get_order_number() ) );
		/* translators: 1: offer title, 2: linked order number */
		$parent->add_order_note( sprintf( __( 'Customer accepted the after-purchase offer "%1$s": order #%2$s created (awaiting payment).', 'paga' ), $offer['title'], $order->get_order_number() ) );
		$parent->update_meta_data( '_pagapress_upsell_child', $order->get_id() );
		$parent->save();

		$hours = (int) Settings::get( 'upsells', 'cancel_unpaid_hours', 24 );
		if ( $hours > 0 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $hours * HOUR_IN_SECONDS, self::CANCEL_HOOK, array( 'order_id' => $order->get_id() ), 'pagapress' );
		}

		return array(
			'order_id' => $order->get_id(),
			'redirect' => $order->get_checkout_payment_url(),
		);
	}

	/** Action Scheduler job: cancel the linked order if it was never paid. */
	public static function cancel_unpaid( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( $order && $order->get_meta( '_pagapress_upsell_parent' ) && $order->has_status( 'pending' ) ) {
			$order->update_status( 'cancelled', __( 'Unpaid after-purchase offer order cancelled automatically.', 'paga' ) );
		}
	}
}
