<?php
/**
 * Pure multi-tier rewards calculator (no WordPress calls).
 *
 * Tier: ['index'=>1..5, 'amount'=>float threshold, 'type'=>free_shipping|percent_discount|fixed_discount|free_gift,
 *        'value'=>float (percent / amount / gift product id), 'label'=>string, optional 'have'=>float (what this goal
 *        counts, when that is not the same amount as for the others)]
 *
 * Rules:
 *  - A tier is unlocked when amount >= threshold (with a half-cent tolerance).
 *  - Discounts do not stack: the single most valuable unlocked discount applies, capped at the base amount.
 *  - Every unlocked free_gift tier grants its gift.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\SideCart;

defined( 'ABSPATH' ) || exit;

final class RewardsCalculator {

	const TYPES   = array( 'free_shipping', 'percent_discount', 'fixed_discount', 'free_gift' );
	const MAX     = 5;
	const EPSILON = 0.005;

	/** @var array */
	private $tiers;

	public function __construct( array $tiers ) {
		$this->tiers = self::normalize( $tiers );
	}

	/**
	 * Build tiers from flat settings keys tier{N}_amount / tier{N}_type / tier{N}_value / tier{N}_label.
	 *
	 * @param array $opts Module options.
	 */
	public static function from_settings( array $opts ): array {
		$tiers = array();
		for ( $i = 1; $i <= self::MAX; $i++ ) {
			$tiers[] = array(
				'index'  => $i,
				'amount' => $opts[ 'tier' . $i . '_amount' ] ?? 0,
				'type'   => $opts[ 'tier' . $i . '_type' ] ?? '',
				'value'  => $opts[ 'tier' . $i . '_value' ] ?? 0,
				'label'  => $opts[ 'tier' . $i . '_label' ] ?? '',
			);
		}
		return $tiers;
	}

	/**
	 * Drop invalid tiers, sort by threshold, keep at most MAX.
	 *
	 * @param array $tiers Raw tiers.
	 */
	public static function normalize( array $tiers ): array {
		$out = array();
		foreach ( $tiers as $i => $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			$type   = (string) ( $t['type'] ?? '' );
			$amount = is_numeric( $t['amount'] ?? null ) ? (float) $t['amount'] : -1;
			$value  = is_numeric( $t['value'] ?? null ) ? (float) $t['value'] : 0.0;
			if ( ! in_array( $type, self::TYPES, true ) || $amount <= 0 ) {
				continue;
			}
			if ( 'percent_discount' === $type ) {
				$value = min( 100.0, $value );
			}
			if ( 'free_gift' === $type ) {
				$value = (float) (int) $value;
			}
			if ( 'free_shipping' !== $type && $value <= 0 ) {
				continue;
			}
			$row = array(
				'index'  => isset( $t['index'] ) ? (int) $t['index'] : (int) $i + 1,
				'amount' => round( $amount, 6 ),
				'type'   => $type,
				'value'  => $value,
				'label'  => trim( (string) ( $t['label'] ?? '' ) ),
			);
			if ( isset( $t['have'] ) && is_numeric( $t['have'] ) ) {
				$row['have'] = (float) $t['have']; // This goal counts the cart its own way (a shipping zone's minimum).
			}
			$out[] = $row;
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $a['amount'] === $b['amount'] ? $a['index'] <=> $b['index'] : ( $a['amount'] <=> $b['amount'] );
			}
		);
		return array_slice( $out, 0, self::MAX );
	}

	public function tiers(): array {
		return $this->tiers;
	}

	public function has_tiers(): bool {
		return ! empty( $this->tiers );
	}

	private static function reached( float $amount, float $threshold ): bool {
		return $amount + self::EPSILON >= $threshold;
	}

	/**
	 * Progress state for the bar.
	 *
	 * @param float $amount Qualifying amount (subtotal before or after discounts).
	 * @return array{amount:float,tiers:array,unlocked:int[],next:?array,remaining:float,progress:float,complete:bool,max:float}
	 */
	public function evaluate( float $amount ): array {
		$amount = max( 0.0, $amount );
		$max    = $this->tiers ? (float) end( $this->tiers )['amount'] : 0.0;
		$tiers  = array();
		$unlock = array();
		$next   = null;
		$fill   = $amount;
		foreach ( $this->tiers as $t ) {
			$have           = $t['have'] ?? $amount;
			$t['unlocked']  = self::reached( $have, $t['amount'] );
			$t['remaining'] = $t['unlocked'] ? 0.0 : round( $t['amount'] - $have, 6 );
			$t['position']  = $max > 0 ? round( 100 * $t['amount'] / $max, 2 ) : 0.0;
			if ( $t['unlocked'] ) {
				$unlock[] = $t['index'];
			} elseif ( null === $next ) {
				$next = $t;
				$fill = $have; // The bar fills towards the goal the sentence above it names.
			}
			$tiers[] = $t;
		}
		return array(
			'amount'    => $amount,
			'tiers'     => $tiers,
			'unlocked'  => $unlock,
			'next'      => $next,
			'remaining' => $next ? $next['remaining'] : 0.0,
			'progress'  => $max > 0 ? ( null === $next ? 100.0 : round( min( 100.0, 100 * $fill / $max ), 2 ) ) : 0.0,
			'complete'  => $this->tiers && null === $next,
			'max'       => $max,
		);
	}

	/** Unlocked tiers of a type. */
	private function unlocked_of( string $type, float $amount ): array {
		return array_values(
			array_filter(
				$this->tiers,
				static function ( $t ) use ( $type, $amount ) {
					return $type === $t['type'] && self::reached( $amount, $t['amount'] );
				}
			)
		);
	}

	public function free_shipping( float $amount ): bool {
		return (bool) $this->unlocked_of( 'free_shipping', $amount );
	}

	/**
	 * Best unlocked discount (no stacking), capped at $base.
	 *
	 * @param float $amount Qualifying amount.
	 * @param float $base   Amount the percentage applies to (usually the same subtotal).
	 * @return array{amount:float,tier:?array}
	 */
	public function discount( float $amount, float $base ): array {
		$base = max( 0.0, $base );
		$best = array(
			'amount' => 0.0,
			'tier'   => null,
		);
		foreach ( array_merge( $this->unlocked_of( 'percent_discount', $amount ), $this->unlocked_of( 'fixed_discount', $amount ) ) as $t ) {
			$value = 'percent_discount' === $t['type'] ? $base * $t['value'] / 100 : $t['value'];
			$value = round( min( $base, $value ), 6 );
			if ( $value > $best['amount'] ) {
				$best = array(
					'amount' => $value,
					'tier'   => $t,
				);
			}
		}
		return $best;
	}

	/**
	 * Gift product ids for unlocked gift tiers.
	 *
	 * @param float $amount Qualifying amount.
	 * @return array tier index => product id
	 */
	public function gifts( float $amount ): array {
		$out = array();
		foreach ( $this->unlocked_of( 'free_gift', $amount ) as $t ) {
			if ( $t['value'] > 0 ) {
				$out[ $t['index'] ] = (int) $t['value'];
			}
		}
		return $out;
	}
}
