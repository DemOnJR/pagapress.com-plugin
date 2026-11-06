<?php
/**
 * Pure upsell logic: conditions, offer selection, discounted price, timeline stages, offer state.
 *
 * No WordPress calls. Unit-tested in tests/unit/UpsellsRulesTest.php.
 *
 * Order context shape: ['product_ids'=>int[], 'category_ids'=>int[], 'total'=>float, 'payment_method'=>string,
 *                      'shipping_methods'=>string[] (method ids and "method_id:instance_id")].
 * Offer shape: ['id'=>int,'priority'=>int,'product_id'=>int,'skip_in_order'=>bool,'conditions'=>[...]].
 * Conditions: ['products'=>int[], 'categories'=>int[], 'min_total'=>float|null, 'payment_methods'=>string[],
 *              'shipping_methods'=>string[] (a method id such as "flat_rate" matches every instance; "flat_rate:3" one instance)].
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

defined( 'ABSPATH' ) || exit;

final class Rules {

	const DISCOUNT_TYPES = array( 'percent', 'fixed', 'price' );

	/** Normalise raw conditions. */
	public static function normalize_conditions( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$ids = static function ( $v ) {
			if ( is_string( $v ) ) {
				$v = explode( ',', $v );
			}
			return array_values( array_unique( array_filter( array_map( 'intval', (array) $v ), static function ( $n ) {
				return $n > 0;
			} ) ) );
		};
		$min = isset( $raw['min_total'] ) && '' !== $raw['min_total'] && is_numeric( $raw['min_total'] ) ? max( 0.0, (float) $raw['min_total'] ) : null;
		$pm  = array_values( array_filter( array_map( static function ( $s ) {
			return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
		}, (array) ( $raw['payment_methods'] ?? array() ) ) ) );
		$sm  = array_values( array_unique( array_filter( array_map( static function ( $s ) {
			return preg_replace( '/[^a-z0-9_\-:]/', '', strtolower( (string) $s ) );
		}, (array) ( $raw['shipping_methods'] ?? array() ) ) ) ) );
		return array(
			'products'         => $ids( $raw['products'] ?? array() ),
			'categories'       => $ids( $raw['categories'] ?? array() ),
			'min_total'        => $min,
			'payment_methods'  => $pm,
			'shipping_methods' => $sm,
		);
	}

	/** All set conditions must match (AND); inside a list any entry matches (OR). Empty conditions match everything. */
	public static function matches( array $conditions, array $ctx ): bool {
		$c = self::normalize_conditions( $conditions );
		if ( $c['products'] && ! array_intersect( $c['products'], array_map( 'intval', (array) ( $ctx['product_ids'] ?? array() ) ) ) ) {
			return false;
		}
		if ( $c['categories'] && ! array_intersect( $c['categories'], array_map( 'intval', (array) ( $ctx['category_ids'] ?? array() ) ) ) ) {
			return false;
		}
		if ( null !== $c['min_total'] && (float) ( $ctx['total'] ?? 0 ) < $c['min_total'] ) {
			return false;
		}
		if ( $c['payment_methods'] && ! in_array( (string) ( $ctx['payment_method'] ?? '' ), $c['payment_methods'], true ) ) {
			return false;
		}
		if ( $c['shipping_methods'] && ! array_intersect( $c['shipping_methods'], array_map( 'strval', (array) ( $ctx['shipping_methods'] ?? array() ) ) ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Best matching offer: highest priority first, then lowest id.
	 *
	 * @param array $offers Offers.
	 * @param array $ctx    Order context.
	 */
	public static function select( array $offers, array $ctx ): ?array {
		usort(
			$offers,
			static function ( $a, $b ) {
				$pa = (int) ( $a['priority'] ?? 0 );
				$pb = (int) ( $b['priority'] ?? 0 );
				return $pa === $pb ? ( (int) $a['id'] <=> (int) $b['id'] ) : ( $pb <=> $pa );
			}
		);
		$in_order = array_map( 'intval', (array) ( $ctx['product_ids'] ?? array() ) );
		foreach ( $offers as $offer ) {
			$pid = (int) ( $offer['product_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			if ( ! empty( $offer['skip_in_order'] ) && in_array( $pid, $in_order, true ) ) {
				continue;
			}
			if ( self::matches( (array) ( $offer['conditions'] ?? array() ), $ctx ) ) {
				return $offer;
			}
		}
		return null;
	}

	/**
	 * Discounted unit price.
	 *
	 * @param float  $price    Current product price.
	 * @param string $type     percent|fixed (amount off)|price (fixed price).
	 * @param float  $value    Discount value.
	 * @param int    $decimals Rounding decimals.
	 */
	public static function price( float $price, string $type, float $value, int $decimals = 2 ): float {
		$value = max( 0.0, $value );
		switch ( $type ) {
			case 'percent':
				$new = $price * ( 1 - min( 100.0, $value ) / 100 );
				break;
			case 'fixed':
				$new = $price - $value;
				break;
			case 'price':
				$new = $value;
				break;
			default:
				$new = $price;
		}
		return round( max( 0.0, $new ), max( 0, $decimals ) );
	}

	/** Default status → stage index map (statuses without the wc- prefix). */
	public static function default_status_map(): array {
		return array(
			'pending'    => 0,
			'on-hold'    => 0,
			'processing' => 1,
			'shipped'    => 2,
			'completed'  => 2,
			'delivered'  => 3,
		);
	}

	/**
	 * Timeline stages for a status, or null when the status is not on the timeline (failed, cancelled, refunded…).
	 *
	 * @return array<int,array{key:string,state:string}>|null
	 */
	public static function timeline( string $status, bool $needs_shipping, array $map ): ?array {
		$status = preg_replace( '/^wc-/', '', $status );
		if ( ! isset( $map[ $status ] ) ) {
			return null;
		}
		$stages  = $needs_shipping ? array( 'placed', 'processing', 'shipped', 'delivered' ) : array( 'placed', 'processing', 'completed' );
		$current = max( 0, min( (int) $map[ $status ], count( $stages ) - 1 ) );
		$out     = array();
		foreach ( $stages as $i => $key ) {
			$out[] = array(
				'key'   => $key,
				'state' => $i < $current ? 'done' : ( $i === $current ? 'current' : 'upcoming' ),
			);
		}
		return $out;
	}

	/**
	 * Offer state stored on the parent order: ['id','shown','expires','status'].
	 *
	 * @return string none|active|expired|dismissed|accepted
	 */
	public static function offer_state( $state, int $now, int $grace = 0 ): string {
		if ( ! is_array( $state ) || empty( $state['id'] ) ) {
			return 'none';
		}
		$status = (string) ( $state['status'] ?? 'shown' );
		if ( in_array( $status, array( 'dismissed', 'accepted' ), true ) ) {
			return $status;
		}
		return $now <= (int) ( $state['expires'] ?? 0 ) + $grace ? 'active' : 'expired';
	}

	/** New state for a first display. */
	public static function new_state( int $offer_id, int $now, int $minutes ): array {
		return array(
			'id'      => $offer_id,
			'shown'   => $now,
			'expires' => $now + max( 1, $minutes ) * 60,
			'status'  => 'shown',
		);
	}
}
