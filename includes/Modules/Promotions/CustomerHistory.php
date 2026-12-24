<?php
/**
 * Order count / total spent per customer (HPOS-safe), cached 12 h in a transient and busted on order status
 * changes. Only loaded when a rule actually uses a history condition (CartContext::history() is lazy).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class CustomerHistory {

	const TTL = 12 * HOUR_IN_SECONDS;

	public static function hooks(): void {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'bust_for_order' ), 10, 1 );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'bust_for_order' ), 10, 1 );
	}

	/** @return array{order_count:int,total_spent:float} */
	public static function get( int $user_id, string $email ): array {
		$email = strtolower( trim( $email ) );
		if ( ! $user_id && '' === $email ) {
			return array( 'order_count' => 0, 'total_spent' => 0.0 );
		}
		$key    = self::key( $user_id, $email );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$statuses = (array) apply_filters( 'pagapress_promotions_history_statuses', array( 'wc-completed', 'wc-processing', 'wc-on-hold' ) );
		$args     = array(
			'status' => $statuses,
			'limit'  => 500,
			'return' => 'objects',
			'type'   => 'shop_order',
		);
		$asked = array();
		if ( $user_id ) {
			$asked[] = array( 'customer_id' => $user_id );
			$user    = get_userdata( $user_id );
			$email   = $user ? (string) $user->user_email : '';
		}
		if ( '' !== $email ) {
			$asked[] = array( 'billing_email' => $email ); // Of somebody with an account: what they ordered before they had it.
		}
		$orders = array();
		foreach ( function_exists( 'wc_get_orders' ) ? $asked : array() as $who ) {
			foreach ( (array) wc_get_orders( $args + $who ) as $order ) {
				$orders[ $order->get_id() ] = $order;
			}
		}
		$count = 0;
		$spent = 0.0;
		foreach ( $orders as $order ) {
			$count++;
			$spent += (float) $order->get_total() - (float) $order->get_total_refunded();
		}
		$out = array(
			'order_count' => $count,
			'total_spent' => round( $spent, 2 ),
		);
		$out = (array) apply_filters( 'pagapress_promotions_customer_history', $out, $user_id, $email );
		set_transient( $key, $out, self::TTL );
		return $out;
	}

	public static function bust_for_order( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}
		delete_transient( self::key( (int) $order->get_customer_id(), (string) $order->get_billing_email() ) );
		if ( $order->get_customer_id() ) {
			delete_transient( self::key( (int) $order->get_customer_id(), '' ) );
		}
		delete_transient( self::key( 0, (string) $order->get_billing_email() ) );
		$user = $order->get_customer_id() ? false : get_user_by( 'email', (string) $order->get_billing_email() );
		if ( $user ) {
			delete_transient( self::key( (int) $user->ID, '' ) );
		}
	}

	private static function key( int $user_id, string $email ): string {
		return 'pagapress_promo_h_' . ( $user_id ? 'u' . $user_id : md5( strtolower( trim( $email ) ) ) );
	}
}
