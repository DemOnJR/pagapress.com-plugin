<?php
/**
 * Pure bump price calculation.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Bumps;

defined( 'ABSPATH' ) || exit;

final class Pricing {

	const TYPES = array( 'none', 'percent', 'fixed', 'fixed_price' );

	/**
	 * Discounted unit price. Never negative, never above the base price.
	 *
	 * @param float  $base  Current product price (after other plugins' adjustments).
	 * @param string $type  none|percent|fixed|fixed_price.
	 * @param float  $value Discount value (percent 0-100, amount, or the fixed price).
	 */
	public static function price( float $base, string $type, float $value ): float {
		$base  = max( 0.0, $base );
		$value = max( 0.0, $value );
		switch ( $type ) {
			case 'percent':
				$price = $base * ( 1 - min( 100.0, $value ) / 100 );
				break;
			case 'fixed':
				$price = $base - $value;
				break;
			case 'fixed_price':
				$price = $value;
				break;
			default:
				$price = $base;
		}
		return round( min( $base, max( 0.0, $price ) ), 6 );
	}

	/** Saving per unit. */
	public static function saving( float $base, string $type, float $value ): float {
		return round( max( 0.0, $base - self::price( $base, $type, $value ) ), 6 );
	}

	public static function sanitize_type( $type ): string {
		$type = is_string( $type ) ? $type : '';
		return in_array( $type, self::TYPES, true ) ? $type : 'none';
	}
}
