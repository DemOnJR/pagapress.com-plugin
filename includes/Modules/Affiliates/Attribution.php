<?php
/**
 * Freezes affiliate attribution on the order at creation time (never at page render), via ONE idempotent
 * function for the classic checkout, the Checkout block / Store API, admin assignment and subscription renewals.
 *
 * Order meta `_pagapress_affiliate` = { affiliate_id, medium: link|coupon|renewal|manual, visit_id, coupon, flags[],
 * source, final, at }.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class Attribution {

	/** Sources after which attribution is final (Store API drafts can still change until the order is placed). */
	const FINAL_SOURCES = array( 'classic', 'store_api', 'manual', 'renewal' );

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		// Classic checkout.
		add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'on_classic_meta' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'on_classic_created' ), 20, 1 );
		// Checkout block / Store API (the classic hooks never fire there).
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'on_store_api_draft' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_store_api_processed' ), 20, 1 );
		// Subscriptions (feature-detected at runtime).
		add_filter( 'wcs_renewal_order_created', array( $this, 'on_renewal' ), 20, 2 );
	}

	public function on_classic_meta( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->attribute( $order, 'classic' );
		}
	}

	public function on_classic_created( $order ): void {
		if ( $order instanceof \WC_Order ) {
			$this->attribute( $order, 'classic' );
		}
	}

	public function on_store_api_draft( $order ): void {
		if ( $order instanceof \WC_Order ) {
			$this->attribute( $order, 'store_api_draft' );
		}
	}

	public function on_store_api_processed( $order ): void {
		if ( $order instanceof \WC_Order ) {
			$this->attribute( $order, 'store_api' );
		}
	}

	/**
	 * Attribute an order (idempotent). Once final, the meta is never overwritten except by an admin reassignment.
	 *
	 * @param \WC_Order $order
	 * @param string    $source classic | store_api_draft | store_api | manual | renewal
	 * @param array     $force  For manual/renewal: ['affiliate_id' => int, 'medium' => string, ...].
	 * @return array|null Attribution meta, or null when the order is not attributed.
	 */
	public function attribute( \WC_Order $order, string $source, array $force = array() ): ?array {
		if ( $order instanceof \WC_Order_Refund ) {
			return null;
		}
		$final = in_array( $source, self::FINAL_SOURCES, true );
		$meta  = $order->get_meta( Services::ORDER_META );
		if ( is_array( $meta ) && ! empty( $meta['final'] ) && 'manual' !== $source ) {
			if ( $final ) {
				$this->s->ledger()->ensure_referral( $order, $meta );
			}
			return $meta;
		}
		if ( ! $force && $this->is_renewal( $order ) ) {
			return null; // Renewals are handled by on_renewal() from the parent order.
		}

		$chosen     = null;
		$candidates = array();
		if ( $force ) {
			$aff = $this->s->repo()->affiliate( (int) ( $force['affiliate_id'] ?? 0 ) );
			if ( $aff ) {
				$chosen = array_merge( array( 'affiliate' => $aff, 'medium' => 'manual', 'visit_id' => 0, 'coupon' => '' ), $force, array( 'affiliate' => $aff ) );
			}
		} else {
			$cookie = $this->s->tracking()->current();
			if ( $cookie ) {
				$aff = $this->s->active_affiliate( (int) $cookie['affiliate_id'] );
				if ( $aff ) {
					$candidates['link'] = array( 'affiliate' => $aff, 'medium' => 'link', 'visit_id' => (int) $cookie['visit_id'], 'coupon' => '' );
				}
			}
			foreach ( $order->get_coupon_codes() as $code ) {
				$aff = $this->s->affiliate_for_coupon( (string) $code );
				if ( $aff && 'active' === $aff['status'] ) {
					$candidates['coupon'] = array(
						'affiliate' => $aff,
						'medium'    => 'coupon',
						'visit_id'  => isset( $candidates['link'] ) && (int) $candidates['link']['affiliate']['id'] === (int) $aff['id'] ? $candidates['link']['visit_id'] : 0,
						'coupon'    => (string) $code,
					);
					break;
				}
			}
			$order_pref = 'cookie' === $this->s->opt( 'precedence', 'coupon' ) ? array( 'link', 'coupon' ) : array( 'coupon', 'link' );
			foreach ( $order_pref as $k ) {
				if ( isset( $candidates[ $k ] ) ) {
					$chosen = $candidates[ $k ];
					break;
				}
			}
		}
		$chosen = apply_filters( 'pagapress_affiliates_attribution', $chosen, $order, $candidates, $source );

		if ( ! is_array( $chosen ) || empty( $chosen['affiliate']['id'] ) ) {
			if ( is_array( $meta ) && empty( $meta['final'] ) ) {
				$order->delete_meta_data( Services::ORDER_META );
				$order->save();
			}
			return null;
		}
		$aff = $chosen['affiliate'];

		// Fraud baseline.
		$flags = 'renewal' === $source ? array() : Fraud::self_referral(
			array(
				'user_id'      => (int) $order->get_customer_id(),
				'email'        => (string) $order->get_billing_email(),
				'address_hash' => Fraud::address_hash(
					array(
						'address_1' => $order->get_billing_address_1(),
						'postcode'  => $order->get_billing_postcode(),
						'country'   => $order->get_billing_country(),
					),
					$this->s->secret()
				),
			),
			array(
				'user_id'        => (int) $aff['user_id'],
				'emails'         => $this->s->affiliate_emails( $aff ),
				'address_hashes' => $this->s->affiliate_address_hashes( $aff ),
			)
		);
		if ( $flags && 'coupon' === $chosen['medium'] ) {
			$flags[] = Fraud::OWN_COUPON;
		}
		if ( 'coupon' === $chosen['medium'] && empty( $chosen['visit_id'] ) && $this->s->opt( 'flag_coupon_only' ) ) {
			$flags[] = Fraud::NO_VISIT;
		}
		$flags = Fraud::flags( apply_filters( 'pagapress_affiliates_fraud_flags', $flags, $order, $aff, $chosen ) );
		$self  = array_intersect( $flags, array( Fraud::SELF_USER, Fraud::SELF_EMAIL, Fraud::SELF_ADDRESS, Fraud::OWN_COUPON ) );

		if ( $self && 'reject' === $this->s->opt( 'self_referral', 'flag' ) && 'manual' !== $source ) {
			if ( $final && ! $order->get_meta( '_pagapress_affiliate_rejected' ) ) {
				$order->update_meta_data( '_pagapress_affiliate_rejected', array( 'affiliate_id' => (int) $aff['id'], 'flags' => array_values( $self ) ) );
				/* translators: %s: reasons */
				$order->add_order_note( sprintf( __( 'Affiliate commission not recorded: self-referral (%s).', 'pagapress' ), implode( ', ', $self ) ) );
				$order->save();
			}
			return null;
		}

		$new = array(
			'affiliate_id'    => (int) $aff['id'],
			'medium'          => (string) $chosen['medium'],
			'visit_id'        => (int) ( $chosen['visit_id'] ?? 0 ),
			'coupon'          => (string) ( $chosen['coupon'] ?? '' ),
			'parent_order_id' => (int) ( $chosen['parent_order_id'] ?? 0 ),
			'flags'           => $flags,
			'source'          => $source,
			'final'           => $final,
			'at'              => time(),
		);
		if ( ! is_array( $meta ) || $meta !== $new ) {
			$order->update_meta_data( Services::ORDER_META, $new );
			$order->save();
		}
		if ( $final ) {
			do_action( 'pagapress_affiliates_order_attributed', $order, $new );
			$this->s->ledger()->ensure_referral( $order, $new );
		}
		return $new;
	}

	private function is_renewal( \WC_Order $order ): bool {
		return function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order );
	}

	/**
	 * WooCommerce Subscriptions renewal: inherit the parent order's affiliate (when enabled).
	 *
	 * @param \WC_Order $renewal
	 * @param mixed     $subscription WC_Subscription.
	 * @return \WC_Order
	 */
	public function on_renewal( $renewal, $subscription ) {
		if ( ! $renewal instanceof \WC_Order || ! $this->s->opt( 'renewals', true ) || ! is_object( $subscription ) || ! method_exists( $subscription, 'get_parent_id' ) ) {
			return $renewal;
		}
		$parent = wc_get_order( (int) $subscription->get_parent_id() );
		$meta   = $parent ? $parent->get_meta( Services::ORDER_META ) : null;
		if ( ! is_array( $meta ) || empty( $meta['affiliate_id'] ) || ! $this->s->active_affiliate( (int) $meta['affiliate_id'] ) ) {
			return $renewal;
		}
		$ref = $this->s->repo()->referral_by_order( $parent->get_id() );
		if ( $ref && in_array( $ref['status'], array( ReferralStatus::VOID, ReferralStatus::REJECTED ), true ) ) {
			return $renewal; // Parent commission was voided/rejected: don't keep paying on it.
		}
		$this->attribute(
			$renewal,
			'renewal',
			array(
				'affiliate_id'    => (int) $meta['affiliate_id'],
				'medium'          => 'renewal',
				'visit_id'        => 0,
				'coupon'          => '',
				'parent_order_id' => $parent->get_id(),
			)
		);
		return $renewal;
	}
}
