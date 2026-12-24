<?php
/**
 * Next-order coupon: a unique, single-use coupon locked to the billing email, issued once per order when it
 * reaches a configured status, shown on the thank-you page and in the customer processing/completed email,
 * revoked (trashed) when the source order is cancelled/refunded/failed before the coupon is used.
 *
 * Order meta `_pagapress_next_coupon` = ['code','id','issued','expires','state'=>issued|revoked].
 * Coupon meta `_pagapress_next_coupon_order` = source order id.
 * Order meta `_pagapress_next_coupon_redeemed` = id of the next-order coupon an order used (redemption tracked once).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

use PagaPress\Events;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class NextOrderCoupon {

	const META          = '_pagapress_next_coupon';
	const COUPON_SOURCE = '_pagapress_next_coupon_order';
	const META_REDEEMED = '_pagapress_next_coupon_redeemed';

	/** @var Module */
	private $module;

	/** @var array<int,bool> In-request guard. */
	private $busy = array();

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function settings(): array {
		$o = array();
		foreach ( $this->module->defaults() as $k => $v ) {
			if ( 0 === strpos( $k, 'nc_' ) ) {
				$o[ $k ] = $this->module->option( $k );
			}
		}
		return NextOrderRules::normalize_settings( $o );
	}

	public function hooks(): void {
		$s = $this->settings();
		if ( $s['enabled'] ) {
			foreach ( $s['statuses'] as $status ) {
				add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_status' ), 5, 2 );
			}
			if ( $this->module->option( 'nc_email' ) ) {
				add_action( 'woocommerce_email_after_order_table', array( $this, 'render_email' ), 15, 4 );
			}
		}
		// Always on, so coupons issued while the feature was enabled are still revoked / tracked.
		foreach ( NextOrderRules::REVOKE_ON as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_revoke_status' ), 10, 2 );
		}
		add_action( 'woocommerce_payment_complete', array( $this, 'track_redemption' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'track_redemption' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'track_redemption' ), 20 );
	}

	/* ------------------------------------------------------------------ issue */

	/** Id of a next-order coupon used by this order (0 = none). */
	public function used_coupon_id( \WC_Order $order ): int {
		foreach ( $order->get_coupon_codes() as $code ) {
			$id = (int) wc_get_coupon_id_by_code( $code );
			if ( $id && get_post_meta( $id, self::COUPON_SOURCE, true ) ) {
				return $id;
			}
		}
		return 0;
	}

	public function context( \WC_Order $order ): array {
		$had = $order->get_meta( self::META );
		return array(
			'status'           => (string) $order->get_status(),
			'total'            => (float) $order->get_total(),
			'email'            => (string) $order->get_billing_email(),
			'already_issued'   => $had && ! ( is_array( $had ) && 'revoked' === ( $had['state'] ?? '' ) ), // Taken back with a cancellation that was undone: a new one.
			'is_upsell_child'  => (bool) $order->get_meta( '_pagapress_upsell_parent' ),
			'used_next_coupon' => $this->used_coupon_id( $order ) > 0,
		);
	}

	/**
	 * Status hook: `woocommerce_order_status_{status}` passes ( $order_id, $order ).
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    Order instance (reused so emails sent in the same request see the meta).
	 */
	public function on_status( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( absint( $order_id ) );
		if ( $order instanceof \WC_Order ) {
			$this->maybe_issue( $order );
		}
	}

	/**
	 * Issue the coupon for an order if eligible. Idempotent (order meta + a short DB lock).
	 *
	 * @return array|null Stored coupon data, or null.
	 */
	public function maybe_issue( \WC_Order $order ): ?array {
		$id = $order->get_id();
		if ( ! $id || ! empty( $this->busy[ $id ] ) || ! class_exists( '\WC_Coupon' ) ) {
			return null;
		}
		$settings = $this->settings();
		$reason   = NextOrderRules::block_reason( $this->context( $order ), $settings );
		/**
		 * Why the next-order coupon must not be issued ('' = issue it).
		 *
		 * @param string    $reason   Reason code from NextOrderRules::block_reason().
		 * @param \WC_Order $order    Order.
		 * @param array     $settings Normalised settings.
		 */
		$reason = (string) apply_filters( 'pagapress_upsells_next_coupon_block_reason', $reason, $order, $settings );
		if ( '' !== $reason ) {
			return null;
		}

		$lock = '_pagapress_nc_lock_' . $id;
		if ( ! add_option( $lock, time(), '', false ) ) {
			$since = (int) get_option( $lock );
			if ( $since && $since > time() - 60 ) {
				return null; // Another request is issuing it right now.
			}
			update_option( $lock, time(), false );
		}
		$this->busy[ $id ] = true;
		try {
			// Re-check from the database: a concurrent request may have finished first.
			$fresh = wc_get_order( $id );
			if ( $fresh instanceof \WC_Order && $this->context( $fresh )['already_issued'] ) {
				return null;
			}
			$data = $this->create( $order, $settings );
			if ( ! $data ) {
				return null;
			}
			$order->update_meta_data( self::META, $data );
			$order->save_meta_data();
			/* translators: %s: coupon code */
			$order->add_order_note( sprintf( __( 'Next-order coupon %s issued to the customer.', 'paga' ), $data['code'] ) );
			Events::track(
				'next_coupon_issued',
				array(
					'order_id'  => $id,
					'object_id' => (int) $data['id'],
					'session'   => '',
				)
			);
			/**
			 * After a next-order coupon was issued.
			 *
			 * @param array     $data  ['code','id','issued','expires','state'].
			 * @param \WC_Order $order Source order.
			 */
			do_action( 'pagapress_upsells_next_coupon_issued', $data, $order );
			return $data;
		} finally {
			unset( $this->busy[ $id ] );
			delete_option( $lock );
		}
	}

	private function create( \WC_Order $order, array $settings ): ?array {
		$code = '';
		for ( $i = 0; $i < 6; $i++ ) {
			$candidate = NextOrderRules::code( $settings['prefix'], wp_generate_password( 32, false ) . $order->get_id() . microtime() );
			if ( ! wc_get_coupon_id_by_code( $candidate ) ) {
				$code = $candidate;
				break;
			}
		}
		if ( '' === $code ) {
			return null;
		}
		$props = NextOrderRules::coupon_props( $settings, (string) $order->get_billing_email(), time() );
		try {
			$coupon = new \WC_Coupon();
			$coupon->set_code( $code );
			foreach ( $props as $prop => $value ) {
				$setter = 'set_' . $prop;
				if ( is_callable( array( $coupon, $setter ) ) ) {
					$coupon->{$setter}( $value );
				}
			}
			/* translators: %s: order number */
			$coupon->set_description( sprintf( __( 'Paga next-order coupon for order #%s', 'paga' ), $order->get_order_number() ) );
			$coupon->update_meta_data( self::COUPON_SOURCE, $order->get_id() );
			/**
			 * Adjust the coupon before it is saved (e.g. product restrictions).
			 *
			 * @param \WC_Coupon $coupon   Coupon.
			 * @param \WC_Order  $order    Source order.
			 * @param array      $settings Normalised settings.
			 */
			$coupon = apply_filters( 'pagapress_upsells_next_coupon', $coupon, $order, $settings );
			if ( ! $coupon instanceof \WC_Coupon ) {
				return null;
			}
			$coupon->save();
		} catch ( \Throwable $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Next-order coupon creation failed: ' . $e->getMessage(), array( 'source' => 'pagapress' ) );
			}
			return null;
		}
		if ( ! $coupon->get_id() ) {
			return null;
		}
		$expires = $coupon->get_date_expires();
		return array(
			'code'    => $coupon->get_code(),
			'id'      => $coupon->get_id(),
			'issued'  => time(),
			'expires' => $expires ? $expires->getTimestamp() : 0,
			'state'   => 'issued',
		);
	}

	/* ------------------------------------------------------------------ revoke */

	/**
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    Order.
	 */
	public function on_revoke_status( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$data = $order->get_meta( self::META );
		if ( ! is_array( $data ) || empty( $data['id'] ) ) {
			return;
		}
		$coupon = new \WC_Coupon( (int) $data['id'] );
		$usage  = $coupon->get_id() ? (int) $coupon->get_usage_count() : 0;
		if ( ! NextOrderRules::should_revoke( (string) $order->get_status(), $usage, (string) ( $data['state'] ?? '' ) ) ) {
			return;
		}
		if ( $coupon->get_id() ) {
			/**
			 * Permanently delete (true) instead of trashing (false, default) revoked coupons.
			 *
			 * @param bool      $force Default false.
			 * @param \WC_Order $order Source order.
			 */
			$coupon->delete( (bool) apply_filters( 'pagapress_upsells_next_coupon_force_delete', false, $order ) );
		}
		$data['state']   = 'revoked';
		$data['revoked'] = time();
		$order->update_meta_data( self::META, $data );
		$order->save_meta_data();
		/* translators: 1: coupon code, 2: order status */
		$order->add_order_note( sprintf( __( 'Next-order coupon %1$s revoked because the order is %2$s.', 'paga' ), $data['code'], wc_get_order_status_name( $order->get_status() ) ) );
		do_action( 'pagapress_upsells_next_coupon_revoked', $data, $order );
	}

	/* ------------------------------------------------------------------ redemption */

	/** Track once when a paid order used a next-order coupon. */
	public function track_redemption( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order || $order->get_meta( self::META_REDEEMED ) ) {
			return;
		}
		$coupon_id = $this->used_coupon_id( $order );
		if ( ! $coupon_id ) {
			return;
		}
		$order->update_meta_data( self::META_REDEEMED, $coupon_id );
		$order->save_meta_data();
		$discount = 0.0;
		$code     = '';
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			/** @var \WC_Order_Item_Coupon $item */
			if ( (int) wc_get_coupon_id_by_code( $item->get_code() ) === $coupon_id ) {
				$discount = (float) $item->get_discount() + (float) $item->get_discount_tax();
				$code     = $item->get_code();
			}
		}
		Events::track(
			'next_coupon_redeemed',
			array(
				'order_id'     => $order->get_id(),
				'object_id'    => $coupon_id,
				'value'        => (float) $order->get_total(),
				'discount'     => $discount,
				'source_order' => (int) get_post_meta( $coupon_id, self::COUPON_SOURCE, true ),
				'session'      => '',
			)
		);
		do_action( 'pagapress_upsells_next_coupon_redeemed', $coupon_id, $order, $code );
	}

	/* ------------------------------------------------------------------ display */

	/**
	 * Template vars for a still-valid issued coupon of this order, or null.
	 */
	public function view( \WC_Order $order ): ?array {
		$data = $order->get_meta( self::META );
		if ( ! is_array( $data ) || 'issued' !== ( $data['state'] ?? '' ) || empty( $data['id'] ) ) {
			return null;
		}
		$coupon = new \WC_Coupon( (int) $data['id'] );
		if ( ! $coupon->get_id() || 'publish' !== get_post_status( $coupon->get_id() ) || $coupon->get_usage_count() > 0 ) {
			return null;
		}
		$expires = $coupon->get_date_expires();
		if ( $expires && $expires->getTimestamp() < time() ) {
			return null;
		}
		if ( $coupon->get_free_shipping() && 0.0 === (float) $coupon->get_amount() ) {
			$offer = __( 'Free shipping on your next order', 'paga' );
		} elseif ( 'percent' === $coupon->get_discount_type() ) {
			/* translators: %s: percentage */
			$offer = sprintf( __( '%s%% off your next order', 'paga' ), wc_format_localized_decimal( (float) $coupon->get_amount() ) );
		} else {
			/* translators: %s: amount */
			$offer = sprintf( __( '%s off your next order', 'paga' ), html_entity_decode( wp_strip_all_tags( wc_price( (float) $coupon->get_amount() ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		$terms = array();
		if ( (float) $coupon->get_minimum_amount() > 0 ) {
			/* translators: %s: minimum spend */
			$terms[] = sprintf( __( 'Minimum spend %s.', 'paga' ), html_entity_decode( wp_strip_all_tags( wc_price( (float) $coupon->get_minimum_amount() ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		if ( $expires ) {
			/* translators: %s: date */
			$terms[] = sprintf( __( 'Valid until %s.', 'paga' ), wc_format_datetime( $expires ) );
		}
		if ( $coupon->get_exclude_sale_items() ) {
			$terms[] = __( 'Not valid on sale items.', 'paga' );
		}
		$terms[] = __( 'Single use, for your email address only.', 'paga' );
		$vars    = array(
			'code'    => wc_strtoupper( $coupon->get_code() ),
			'heading' => __( 'A thank-you gift for your next order', 'paga' ),
			'offer'   => $offer,
			'terms'   => $terms,
			'shop'    => (string) wc_get_page_permalink( 'shop' ),
			'order'   => $order,
			'coupon'  => $coupon,
		);
		/**
		 * Filter the next-order coupon view (thank-you page and email).
		 *
		 * @param array     $vars  Template vars.
		 * @param \WC_Order $order Source order.
		 */
		return (array) apply_filters( 'pagapress_upsells_next_coupon_view', $vars, $order );
	}

	public function render_thankyou( \WC_Order $order ): void {
		$vars = $this->view( $order );
		if ( $vars ) {
			Templates::render( 'upsells/next-coupon', $vars );
		}
	}

	/**
	 * `woocommerce_email_after_order_table`.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Admin email.
	 * @param bool      $plain_text    Plain text email.
	 * @param \WC_Email $email         Email object.
	 */
	public function render_email( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( ! $order instanceof \WC_Order || $sent_to_admin || ! is_object( $email ) ) {
			return;
		}
		/**
		 * Email ids that include the next-order coupon.
		 *
		 * @param string[] $ids Default customer_processing_order, customer_completed_order.
		 */
		$ids = (array) apply_filters( 'pagapress_upsells_next_coupon_emails', array( 'customer_processing_order', 'customer_completed_order' ) );
		if ( empty( $email->id ) || ! in_array( $email->id, $ids, true ) ) {
			return;
		}
		if ( ! $order->get_meta( self::META ) ) {
			$this->maybe_issue( $order ); // E.g. the email is (re)sent for a status we issue on.
		}
		$vars = $this->view( $order );
		if ( ! $vars ) {
			return;
		}
		Templates::render( $plain_text ? 'upsells/next-coupon-email-plain' : 'upsells/next-coupon-email', $vars );
	}
}
