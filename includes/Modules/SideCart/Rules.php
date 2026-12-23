<?php
/**
 * Pure decisions of the side cart: free shipping as a shipping zone gives it, other currencies, hidden pages, the gift
 * chosen on the settings screen and the look taken from Checkout design. No WordPress calls.
 *
 * Unit-tested in tests/unit/SideCartRulesTest.php.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\SideCart;

defined( 'ABSPATH' ) || exit;

final class Rules {

	/** Reward that takes its amount from WooCommerce's "Free shipping" method. */
	const ZONE_TYPE = 'zone_free_shipping';

	/**
	 * How far the cart is towards one "Free shipping" method, counted as WC_Shipping_Free_Shipping::is_available() does.
	 *
	 * @param array $method [ 'requires', 'min_amount', 'ignore_discounts' ].
	 * @param array $cart   [ 'subtotal' (as displayed), 'discount', 'discount_tax', 'incl_tax', 'coupon' (has a free shipping coupon), 'percent' (off everything, also off what is added), 'decimals' ].
	 * @return array|null [ 'amount', 'have', 'met' ]; null when there is nothing this method can promise.
	 */
	public static function zone_goal( array $method, array $cart ): ?array {
		$requires = (string) ( $method['requires'] ?? '' );
		$min      = (float) ( $method['min_amount'] ?? 0 );
		$coupon   = ! empty( $cart['coupon'] );
		if ( ! in_array( $requires, array( 'min_amount', 'either', 'both' ), true ) || $min <= 0 || ( 'both' === $requires && ! $coupon ) ) {
			return null;
		}
		$total    = (float) ( $cart['subtotal'] ?? 0 );
		$decimals = (int) ( $cart['decimals'] ?? 2 );
		$percent  = 0.0;
		if ( 'no' === ( $method['ignore_discounts'] ?? 'no' ) ) {
			$percent = (float) ( $cart['percent'] ?? 0 );
			$total  -= (float) ( $cart['discount'] ?? 0 );
			if ( ! empty( $cart['incl_tax'] ) ) {
				$total -= (float) ( $cart['discount_tax'] ?? 0 );
			}
		}
		$total = round( $total, $decimals );
		$met   = $total >= $min || ( 'either' === $requires && $coupon );
		return array(
			'amount' => $min,
			// WooCommerce compares without any tolerance: a goal that is not met must never look met.
			'have'   => $met ? $min : self::have( $total, $min, $percent, $decimals ),
			'met'    => $met,
		);
	}

	/**
	 * How far a cart is towards a goal it has not reached, so that goal minus this is what the shopper has to add.
	 *
	 * @param float $total    What counts now.
	 * @param float $goal     The goal.
	 * @param float $percent  Percentage off everything.
	 * @param int   $decimals Decimals of the currency.
	 */
	public static function have( float $total, float $goal, float $percent, int $decimals ): float {
		return max( 0.0, $goal - self::to_spend( $goal - $total, $percent, $decimals ) );
	}

	/**
	 * What to add to the cart so that the total grows by an amount, when a percentage goes off everything.
	 *
	 * @param float $missing  What the total is short of.
	 * @param float $percent  Percentage off.
	 * @param int   $decimals Decimals of the currency.
	 */
	private static function to_spend( float $missing, float $percent, int $decimals ): float {
		if ( $percent <= 0 || $percent >= 100 ) {
			return $missing;
		}
		$unit = pow( 10, $decimals );
		return ceil( round( $missing / ( 1 - $percent / 100 ) * $unit, 6 ) ) / $unit;
	}

	/**
	 * Several percentages off, as WooCommerce adds them up.
	 *
	 * @param float[] $percents      Percentages.
	 * @param bool    $one_after_one The shop's setting "Calculate coupon discounts sequentially".
	 */
	public static function percent_off( array $percents, bool $one_after_one ): float {
		$left = 1.0;
		foreach ( $percents as $percent ) {
			$left = $one_after_one ? $left * ( 1 - $percent / 100 ) : $left - $percent / 100;
		}
		return round( 100 * ( 1 - max( 0.0, $left ) ), 6 );
	}

	/**
	 * The goal to show when a zone has several "Free shipping" methods: one that is met, else the closest.
	 *
	 * @param array[] $goals Results of zone_goal().
	 */
	public static function closest_goal( array $goals ): ?array {
		$best = null;
		foreach ( $goals as $goal ) {
			if ( null === $best || ( $goal['met'] && ! $best['met'] ) || ( $goal['met'] === $best['met'] && $goal['amount'] - $goal['have'] < $best['amount'] - $best['have'] ) ) {
				$best = $goal;
			}
		}
		return $best;
	}

	/**
	 * Goal amounts and fixed discounts are typed in the shop's own currency.
	 *
	 * @param array $tiers Raw tiers.
	 * @param float $rate  Exchange rate of the shopper's currency.
	 */
	public static function convert( array $tiers, float $rate ): array {
		if ( $rate <= 0 || 1.0 === $rate ) {
			return $tiers;
		}
		foreach ( $tiers as $i => $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}
			if ( is_numeric( $tier['amount'] ?? null ) ) {
				$tiers[ $i ]['amount'] = (float) $tier['amount'] * $rate;
			}
			if ( 'fixed_discount' === ( $tier['type'] ?? '' ) && is_numeric( $tier['value'] ?? null ) ) {
				$tiers[ $i ]['value'] = (float) $tier['value'] * $rate;
			}
		}
		return $tiers;
	}

	/**
	 * @param int   $page_id Page being shown (0 when it is not a page).
	 * @param mixed $hidden  The "Hide the side cart on these pages" setting.
	 */
	public static function page_hidden( int $page_id, $hidden ): bool {
		return $page_id > 0 && is_array( $hidden ) && in_array( $page_id, array_map( 'intval', $hidden ), true );
	}

	/**
	 * The settings screen picks a gift in its own search box; it is saved where gifts always were, in tierN_value.
	 *
	 * @param array $values Sanitized settings.
	 */
	public static function store_gifts( array $values ): array {
		for ( $i = 1; $i <= RewardsCalculator::MAX; $i++ ) {
			$key = 'tier' . $i . '_gift';
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			if ( 'free_gift' === ( $values[ 'tier' . $i . '_type' ] ?? '' ) ) {
				$values[ 'tier' . $i . '_value' ] = (int) $values[ $key ];
			}
			unset( $values[ $key ] );
		}
		return $values;
	}

	/**
	 * Which parts of the Checkout design look were chosen. Nothing chosen: the side cart keeps its own look.
	 *
	 * @param string $skin    Skin id ('clean' is the default).
	 * @param string $primary Own colour or ''.
	 * @param string $radius  Own corner size or ''.
	 * @param string $font    'inherit' is the default.
	 * @param array  $vars    Variables of Skins::vars() for these choices.
	 * @return array [ 'vars' => array, 'color' => bool, 'radius' => bool, 'font' => bool ]
	 */
	public static function look( string $skin, string $primary, string $radius, string $font, array $vars ): array {
		$whole = '' !== $skin && 'clean' !== $skin;
		$out   = array(
			'color'  => $whole || '' !== $primary,
			'radius' => $whole || '' !== $radius,
			'font'   => '' !== $font && 'inherit' !== $font,
		);
		if ( $whole ) {
			$out['vars'] = $vars;
			return $out;
		}
		$keys = array();
		if ( $out['color'] ) {
			$keys = array( '--pagapress-primary', '--pagapress-primary-contrast', '--pagapress-link', '--pagapress-focus', '--pagapress-ring' );
		}
		if ( $out['radius'] ) {
			$keys[] = '--pagapress-radius';
		}
		if ( $out['font'] ) {
			$keys[] = '--pagapress-font';
		}
		$out['vars'] = array_intersect_key( $vars, array_flip( $keys ) );
		return $out;
	}
}
