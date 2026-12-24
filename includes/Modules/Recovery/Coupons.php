<?php
/**
 * Recovery coupons: generated only at send time, unique, single use, locked to the cart email, expiring,
 * abuse-limited, and garbage-collected by a daily job (no nonce, so it works under cron).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

use PagaPress\Modules\Promotions\Api;

defined( 'ABSPATH' ) || exit;

final class Coupons {

	const META = '_pagapress_recovery_coupon';

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	/**
	 * Why a coupon must not be issued for this cart ('' = allowed).
	 */
	public function block_reason( array $cart ): string {
		if ( '' === (string) $cart['email'] ) {
			return 'no_email';
		}
		if ( self::own_codes( (array) $cart['coupons'] ) ) {
			return 'cart_has_coupon';
		}
		$days = (int) $this->s->opt( 'coupon_per_email_days', 30 );
		if ( $days > 0 && $this->s->repo()->coupon_issued_to( (string) $cart['email'], Services::gmt( Services::now() - $days * DAY_IN_SECONDS ) ) ) {
			return 'coupon_recently_issued';
		}
		return (string) apply_filters( 'pagapress_recovery_coupon_block_reason', '', $cart );
	}

	/**
	 * Coupons the shopper entered: without the codes of automatic discounts, which come back by themselves (pure).
	 *
	 * @param array $codes Applied codes.
	 * @return string[]
	 */
	public static function own_codes( array $codes ): array {
		return array_values(
			array_filter(
				array_map( 'strval', $codes ),
				static function ( $code ) {
					return '' !== $code && ! Api::is_pagapress_code( $code );
				}
			)
		);
	}

	/**
	 * Create a coupon for a cart/step.
	 *
	 * @return array{code: string, expires: int}|null
	 */
	public function create( array $cart, int $step ): ?array {
		if ( ! class_exists( '\WC_Coupon' ) ) {
			return null;
		}
		$type    = (string) $this->s->opt( 'coupon_type', 'percent' );
		$amount  = (float) $this->s->opt( 'coupon_amount', 10 );
		$days    = max( 1, (int) $this->s->opt( 'coupon_expiry_days', 3 ) );
		$expires = Services::now() + $days * DAY_IN_SECONDS;
		$prefix  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $this->s->opt( 'coupon_prefix', 'BACK' ) ) );

		$code = '';
		for ( $i = 0; $i < 5; $i++ ) {
			$candidate = ( '' !== $prefix ? $prefix . '-' : '' ) . strtoupper( substr( str_replace( array( '-', '_' ), '', Token::generate( 16 ) ), 0, 8 ) );
			if ( ! wc_get_coupon_id_by_code( $candidate ) ) {
				$code = $candidate;
				break;
			}
		}
		if ( '' === $code ) {
			return null;
		}

		try {
			$coupon = new \WC_Coupon();
			$coupon->set_code( $code );
			if ( 'free_shipping' === $type ) {
				$coupon->set_discount_type( 'fixed_cart' );
				$coupon->set_amount( 0 );
				$coupon->set_free_shipping( true );
			} else {
				$coupon->set_discount_type( 'fixed_cart' === $type ? 'fixed_cart' : 'percent' );
				$coupon->set_amount( 'percent' === $type ? min( 100, max( 0, $amount ) ) : max( 0, $amount ) );
				$coupon->set_free_shipping( (bool) $this->s->opt( 'coupon_free_shipping', false ) );
			}
			$coupon->set_description( sprintf( /* translators: 1: cart id, 2: step */ __( 'Paga cart recovery: cart #%1$d, step %2$d', 'paga' ), (int) $cart['id'], $step ) );
			$coupon->set_usage_limit( 1 );
			$coupon->set_usage_limit_per_user( 1 );
			$coupon->set_individual_use( (bool) $this->s->opt( 'coupon_individual_use', true ) );
			$coupon->set_email_restrictions( array( (string) $cart['email'] ) );
			$coupon->set_date_expires( $expires );
			$min = (float) $this->s->opt( 'coupon_min_spend', 0 );
			if ( $min > 0 ) {
				$coupon->set_minimum_amount( $min );
			}
			$coupon->update_meta_data( self::META, (int) $cart['id'] );
			$coupon = apply_filters( 'pagapress_recovery_coupon', $coupon, $cart, $step );
			$coupon->save();
		} catch ( \Throwable $e ) {
			Services::log( 'Coupon creation failed: ' . $e->getMessage(), 'error' );
			return null;
		}
		return array(
			'code'    => $code,
			'expires' => $expires,
		);
	}

	/** Daily: delete expired, unused recovery coupons, batch after batch, for 30 seconds at most. */
	public function cleanup( int $batch = 100 ): int {
		$started = time();
		$deleted = 0;
		do {
			list( $seen, $gone ) = $this->cleanup_batch( $batch );
			$deleted            += $gone;
		} while ( $seen >= $batch && time() - $started < 30 );
		return $deleted;
	}

	/** @return int[] Coupons looked at, coupons deleted. */
	private function cleanup_batch( int $batch ): array {
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'posts_per_page' => $batch,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Daily cron cleanup, batched (posts_per_page); expired coupons are not a small set, so PHP-side filtering is not viable.
					'relation' => 'AND',
					array(
						'key'     => self::META,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => 'date_expires',
						'value'   => Services::now(),
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$deleted = 0;
		foreach ( $ids as $id ) {
			$coupon = new \WC_Coupon( $id );
			if ( $coupon->get_usage_count() > 0 ) {
				// Used: keep for order history, but drop our marker so it is not re-scanned.
				$coupon->delete_meta_data( self::META );
				$coupon->update_meta_data( '_pagapress_recovery_coupon_used', 1 );
				$coupon->save();
				continue;
			}
			$coupon->delete( true );
			$deleted++;
		}
		return array( count( $ids ), $deleted );
	}

	/** Expiry date for a code (for {coupon_expiry} on resend). */
	public static function expiry_ts( string $code ): int {
		$id = $code ? wc_get_coupon_id_by_code( $code ) : 0;
		if ( ! $id ) {
			return 0;
		}
		$date = ( new \WC_Coupon( $id ) )->get_date_expires();
		return $date ? $date->getTimestamp() : 0;
	}
}
