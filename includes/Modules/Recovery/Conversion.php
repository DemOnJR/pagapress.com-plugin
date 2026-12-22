<?php
/**
 * Conversion detection: ANY order (any status, incl. pending / on-hold / custom) closes the shopper's carts
 * matched by session, customer id or email. Never inferred from a status allow-list.
 *
 * Block checkout draft orders (status checkout-draft) are ignored until they become real orders.
 * Subscription renewals are ignored (not a shopper action).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

use PagaPress\Context;
use PagaPress\Events;
use PagaPress\OrderStats;

defined( 'ABSPATH' ) || exit;

final class Conversion {

	const ORDER_META_CART      = '_pagapress_rc_cart';
	const ORDER_META_RECOVERED = '_pagapress_recovered_cart';
	const ORDER_META_DONE      = '_pagapress_rc_checked';

	/** @var Services */
	private $s;

	/** @var array<int, bool> Orders handled in this request; true once handled as being placed. */
	private $seen = array();

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_placed' ), 5, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_placed' ), 5, 1 );
		add_action( 'woocommerce_new_order', array( $this, 'on_new_order' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 5, 4 );
		add_action( 'woocommerce_payment_complete', array( $this, 'on_order_id' ), 5, 1 );
	}

	/**
	 * May an order that is not being placed right now (paid later, marked completed, imported) close this cart?
	 * Only when the cart was there before the order and has not been used since: anything newer is new shopping.
	 *
	 * @param int $created  Cart created (Unix time).
	 * @param int $activity Last cart activity (Unix time).
	 * @param int $ordered  Order created (Unix time).
	 */
	public static function cart_precedes_order( int $created, int $activity, int $ordered ): bool {
		return $created <= $ordered + MINUTE_IN_SECONDS && $activity <= $ordered + HOUR_IN_SECONDS;
	}

	/** The shopper places the order in this request. @param int|\WC_Order $order Order or id. */
	public function on_placed( $order ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		if ( $order instanceof \WC_Order ) {
			$this->handle( $order, true );
		}
	}

	/** @param int|\WC_Order $order_id */
	public function on_order_id( $order_id ): void {
		$order = $order_id instanceof \WC_Order ? $order_id : wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->handle( $order );
		}
	}

	public function on_new_order( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->handle( $order );
		}
	}

	public function on_status_changed( $order_id, $from, $to, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->handle( $order, 'checkout-draft' === $from );
		}
	}

	/**
	 * Close every open cart of this shopper. Idempotent.
	 *
	 * @param \WC_Order $order  Order.
	 * @param bool      $placed The order is being placed right now (its date can be older: drafts, second attempts).
	 */
	public function handle( \WC_Order $order, bool $placed = false ): void {
		$order_id = (int) $order->get_id();
		if ( ! $order_id || ( isset( $this->seen[ $order_id ] ) && ( $this->seen[ $order_id ] || ! $placed ) ) || ! $this->counts( $order ) ) {
			return;
		}
		$this->seen[ $order_id ] = $placed;

		$session_key = '';
		$session_cart = 0;
		// Only trust the session when this request is the shopper's own checkout (not admin / webhooks / cron).
		if ( function_exists( 'WC' ) && WC()->session && ! is_admin() && ! wp_doing_cron() ) {
			$session_key  = Context::session_key();
			$session_cart = (int) WC()->session->get( Capture::SESSION_CART );
		}
		$email   = strtolower( (string) $order->get_billing_email() );
		$user_id = (int) $order->get_customer_id();
		$repo    = $this->s->repo();

		$carts = $repo->find_convertible( $session_key, $user_id, $email );
		$meta_cart = (int) $order->get_meta( self::ORDER_META_CART );
		foreach ( array_filter( array( $session_cart, $meta_cart ) ) as $extra_id ) {
			$extra = $repo->find( $extra_id );
			if ( $extra && in_array( $extra['status'], Status::convertible(), true ) ) {
				$carts[] = $extra;
			}
		}
		if ( ! $carts ) {
			return;
		}

		$unique = array();
		foreach ( $carts as $c ) {
			$unique[ (int) $c['id'] ] = $c;
		}
		krsort( $unique );

		$created  = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : Services::now();
		$order_ts = $placed ? Services::now() : $created;
		if ( ! $placed ) {
			$unique = array_filter(
				$unique,
				static function ( $c ) use ( $order_ts ) {
					return Conversion::cart_precedes_order( Services::ts( $c['created_gmt'] ), Services::ts( $c['last_activity_gmt'] ), $order_ts );
				}
			);
			if ( ! $unique ) {
				return;
			}
		}

		$window       = max( 1, (int) $this->s->opt( 'attribution_days', 7 ) ) * DAY_IN_SECONDS;
		// A second payment attempt can close another cart with the same order: the order is credited once.
		$credited     = (int) $order->get_meta( self::ORDER_META_RECOVERED );
		$recovered_id = 0;
		$total        = (float) $order->get_total();
		$net          = OrderStats::order_net( $order );
		$counts       = OrderStats::order_counts( $order ) ? 1 : 0;
		$discount     = $repo->has_order( $order_id ) ? 0.0 : $this->recovery_discount( $order );

		foreach ( $unique as $id => $cart ) {
			$click   = $repo->last_click_ts( $id );
			$clicked = $click > 0 && $click <= $order_ts + MINUTE_IN_SECONDS && $click >= $order_ts - $window && 0 === $recovered_id && 0 === $credited;
			// Clicks attribute only the shopper's own cart (session / meta / email), first match wins.
			$target = Status::conversion_target( (string) $cart['status'], $clicked );
			if ( ! $target ) {
				continue;
			}
			$data = array(
				'order_id'      => $order_id,
				'order_total'   => $net,
				'order_counts'  => $counts,
				'next_send_gmt' => null,
			);
			// A recovery coupon can be used without a click (code typed in), so record the cost on converted carts too.
			$data['discount_cost'] = $discount;
			if ( ! $repo->transition( $cart, $target, $data ) ) {
				continue;
			}
			$discount = 0.0; // One order, one cost, however many carts it closed.
			// Cancel queued messages.
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'skipped', error = 'converted' WHERE cart_id = %d AND status = 'scheduled'", $repo->messages_table(), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_cart_messages; write path.

			if ( Status::RECOVERED === $target ) {
				$recovered_id = $id;
				$cart         = array_merge( $cart, $data, array( 'status' => $target ) );
				Events::track(
					'cart_recovered',
					array(
						'value'     => $total,
						'order_id'  => $order_id,
						'object_id' => $id,
					)
				);
				do_action( 'pagapress_recovery_cart_recovered', $cart, $order );
				$this->s->webhooks()->send( 'cart.recovered', $this->s->webhooks()->cart_payload( $cart, array( 'order_id' => $order_id, 'order_total' => $total, 'currency' => $order->get_currency() ) ) );
			} else {
				do_action( 'pagapress_recovery_cart_converted', array_merge( $cart, $data, array( 'status' => $target ) ), $order );
			}
		}

		if ( $recovered_id ) {
			$order->update_meta_data( self::ORDER_META_RECOVERED, $recovered_id );
		}
		if ( ! $order->get_meta( self::ORDER_META_CART ) ) {
			$first = array_key_first( $unique );
			$order->update_meta_data( self::ORDER_META_CART, $first );
		}
		$order->save_meta_data();

		if ( function_exists( 'WC' ) && WC()->session && $session_cart ) {
			WC()->session->set( Capture::SESSION_CART, null );
		}
	}

	/** Orders that count as a purchase: everything except drafts, renewals and refunds. */
	private function counts( \WC_Order $order ): bool {
		if ( 'shop_order_refund' === $order->get_type() ) {
			return false;
		}
		$status = (string) $order->get_status();
		if ( in_array( $status, array( 'checkout-draft', 'draft', 'auto-draft', 'trash' ), true ) ) {
			return false;
		}
		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
			return false;
		}
		if ( 'subscription' === $order->get_created_via() || 'shop_subscription' === $order->get_type() ) {
			return false;
		}
		return (bool) apply_filters( 'pagapress_recovery_order_counts_as_conversion', true, $order );
	}

	/** Discount granted by pagapress recovery coupons in this order. */
	private function recovery_discount( \WC_Order $order ): float {
		$sum = 0.0;
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			/** @var \WC_Order_Item_Coupon $item */
			$code      = (string) $item->get_code();
			$coupon_id = function_exists( 'wc_get_coupon_id_by_code' ) ? wc_get_coupon_id_by_code( $code ) : 0;
			if ( $coupon_id && ( new \WC_Coupon( $coupon_id ) )->get_meta( Coupons::META ) ) {
				$sum += (float) $item->get_discount() + (float) $item->get_discount_tax();
			}
		}
		return $sum;
	}

	/**
	 * Live order check right before a send: any order (except drafts) by this email or user in the last $hours.
	 *
	 * @return int Order id found, or 0.
	 */
	public function recent_order( string $email, int $user_id, int $hours ): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$statuses = array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', 'wc-trash' ) );
		$since    = Services::now() - max( 1, $hours ) * HOUR_IN_SECONDS;
		$queries  = array();
		if ( '' !== $email ) {
			$queries[] = array( 'billing_email' => $email );
		}
		if ( $user_id > 0 ) {
			$queries[] = array( 'customer_id' => $user_id );
		}
		foreach ( $queries as $q ) {
			$ids = wc_get_orders(
				array_merge(
					$q,
					array(
						'limit'        => 1,
						'return'       => 'ids',
						'type'         => 'shop_order',
						'status'       => $statuses,
						'date_created' => '>=' . $since,
					)
				)
			);
			if ( ! empty( $ids ) ) {
				return (int) $ids[0];
			}
		}
		return 0;
	}
}
