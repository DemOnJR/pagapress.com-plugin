<?php
/**
 * Pure condition evaluator. Groups are OR'ed, conditions inside a group AND'ed, cheap checks first
 * (RuleSchema::compile sorts them), customer history last and loaded lazily.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class Conditions {

	/**
	 * @param array       $groups Normalized condition groups.
	 * @param CartContext $ctx    Context.
	 * @return array{0: bool, 1: string} [passes, failing condition type ('' when it passes)]
	 */
	public static function evaluate( array $groups, CartContext $ctx ): array {
		if ( ! $groups ) {
			return array( true, '' );
		}
		$first_fail = '';
		foreach ( $groups as $group ) {
			$ok = true;
			foreach ( $group as $c ) {
				if ( ! self::check( $c, $ctx ) ) {
					$ok         = false;
					$first_fail = '' === $first_fail ? (string) $c['type'] : $first_fail;
					break;
				}
			}
			if ( $ok ) {
				return array( true, '' );
			}
		}
		return array( false, $first_fail );
	}

	/**
	 * Could this shopper get the promotion with the right cart? Looks only at who they are (pure).
	 *
	 * @param array       $groups Normalized condition groups.
	 * @param CartContext $ctx    Context; only the customer counts.
	 */
	public static function for_shopper( array $groups, CartContext $ctx ): bool {
		foreach ( $groups as $group ) {
			$ok = true;
			foreach ( $group as $c ) {
				$ok = $ok && ( ! in_array( $c['type'], array( 'role', 'logged_in' ), true ) || self::check( $c, $ctx ) );
			}
			if ( $ok ) {
				return true;
			}
		}
		return ! $groups;
	}

	public static function check( array $c, CartContext $ctx ): bool {
		$v = $c['value'];
		switch ( $c['type'] ) {
			case 'subtotal':
				return self::compare( $ctx->subtotal, $c['op'], (float) $v * $ctx->rate );
			case 'item_count':
				return self::compare( (float) $ctx->item_count, $c['op'], (float) $v );
			case 'products':
				$in    = array();
				$wants = array_fill_keys( (array) $v, true );
				foreach ( $ctx->lines as $l ) {
					if ( $l['gift'] ) {
						continue;
					}
					foreach ( array( $l['product_id'], $l['variation_id'] ) as $id ) {
						if ( $id && isset( $wants[ $id ] ) ) {
							$in[ $id ] = true;
						}
					}
				}
				if ( 'all' === $c['op'] ) {
					return count( $in ) === count( $wants );
				}
				return 'none' === $c['op'] ? ! $in : (bool) $in;
			case 'categories':
				$wants = array_fill_keys( (array) $v, true );
				$found = false;
				foreach ( $ctx->lines as $l ) {
					if ( ! $l['gift'] && array_intersect_key( array_fill_keys( $l['categories'], true ), $wants ) ) {
						$found = true;
						break;
					}
				}
				return 'none' === $c['op'] ? ! $found : $found;
			case 'role':
				$has = (bool) array_intersect( (array) $ctx->customer['roles'], (array) $v );
				if ( ! $ctx->customer['logged_in'] && in_array( 'guest', (array) $v, true ) ) {
					$has = true;
				}
				return 'none' === $c['op'] ? ! $has : $has;
			case 'logged_in':
				return (bool) $ctx->customer['logged_in'] === (bool) $v;
			case 'country':
				$has = '' !== $ctx->country && in_array( $ctx->country, (array) $v, true );
				return 'none' === $c['op'] ? ! $has : $has;
			case 'coupon':
				$has = $v ? (bool) array_intersect( $ctx->coupons, (array) $v ) : (bool) $ctx->coupons;
				return 'absent' === $c['op'] ? ! $has : $has;
			case 'promo_link':
				$has = $v ? (bool) array_intersect( $ctx->promo_codes, (array) $v ) : (bool) $ctx->promo_codes;
				return 'absent' === $c['op'] ? ! $has : $has;
			case 'first_order':
				return ( 0 === $ctx->history()['order_count'] ) === (bool) $v;
			case 'order_count':
				return self::compare( (float) $ctx->history()['order_count'], $c['op'], (float) $v );
			case 'total_spent':
				return self::compare( $ctx->history()['total_spent'], $c['op'], (float) $v );
		}
		return false;
	}

	public static function compare( float $a, string $op, float $b ): bool {
		$eps = 0.000001;
		switch ( $op ) {
			case 'gt':
				return $a > $b + $eps;
			case 'lte':
				return $a <= $b + $eps;
			case 'lt':
				return $a < $b - $eps;
			case 'eq':
				return abs( $a - $b ) < $eps;
			case 'gte':
			default:
				return $a >= $b - $eps;
		}
	}
}
