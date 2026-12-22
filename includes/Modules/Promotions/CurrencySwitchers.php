<?php
/**
 * Currency switchers that Paga can recognise, and what to tell the owner about them.
 *
 * Paga cannot read their exchange rates safely (some convert prices after Paga, so a rate applied by Paga would convert
 * twice), so it only says so, and only when the shop uses an amount somewhere. A shop that returns the rate from
 * `pagapress_promotions_currency_rate` is not warned about promotions and goals, which are multiplied by it.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

use PagaPress\Modules\Bumps\Repository as BumpRepository;
use PagaPress\Modules\Delivery\Service as DeliveryService;
use PagaPress\Modules\SideCart\RewardsCalculator;
use PagaPress\Modules\SideCart\Rules as GoalRules;
use PagaPress\Modules\Upsells\Offers;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class CurrencySwitchers {

	/**
	 * Names of the switchers that are running. Pure: the three lookups are passed in.
	 *
	 * @param callable $has_class fn( string $class ): bool (without autoloading).
	 * @param callable $has_const fn( string $constant ): bool.
	 * @param callable $option    fn( string $name ): mixed.
	 * @return string[]
	 */
	public static function found( callable $has_class, callable $has_const, callable $option ): array {
		$out = array();
		if ( $has_class( 'WOOCS' ) ) {
			$out[] = 'FOX (WOOCS)';
		}
		if ( $has_class( 'WC_Aelia_CurrencySwitcher' ) || $has_class( 'Aelia\\WC\\CurrencySwitcher\\WC_Aelia_CurrencySwitcher' ) ) {
			$out[] = 'Aelia Currency Switcher';
		}
		// WPML for WooCommerce changes currencies only when its multi-currency mode is on.
		$wcml = $has_const( 'WCML_VERSION' ) ? $option( '_wcml_settings' ) : null;
		if ( is_array( $wcml ) && 2 === (int) ( $wcml['enable_multi_currency'] ?? 0 ) ) {
			$out[] = 'WooCommerce Multilingual';
		}
		if ( $has_const( 'WOOMULTI_CURRENCY_VERSION' ) || $has_const( 'WOOMULTI_CURRENCY_F_VERSION' ) ) {
			$out[] = 'CURCY';
		}
		// WooPayments is only a switcher once a second currency is enabled.
		if ( $has_const( 'WCPAY_PLUGIN_FILE' ) && '0' !== (string) $option( '_wcpay_feature_customer_multi_currency' ) ) {
			$enabled = $option( 'wcpay_multi_currency_enabled_currencies' );
			if ( is_array( $enabled ) && count( $enabled ) > 1 ) {
				$out[] = 'WooPayments';
			}
		}
		if ( $has_const( 'YAY_CURRENCY_VERSION' ) ) {
			$out[] = 'YayCurrency';
		}
		if ( $has_class( 'Alg_WC_Currency_Switcher' ) ) {
			$out[] = 'Currency Switcher for WooCommerce';
		}
		if ( $has_class( 'WC_Product_Price_Based_Country' ) ) {
			$out[] = 'Price Based on Country';
		}
		return $out;
	}

	/** The switchers on this site. @return string[] */
	public static function active(): array {
		return (array) apply_filters(
			'pagapress_currency_switchers',
			self::found(
				static function ( $name ) {
					return class_exists( $name, false );
				},
				static function ( $name ) {
					return defined( $name );
				},
				static function ( $name ) {
					return get_option( $name );
				}
			)
		);
	}

	/**
	 * Which of these use an amount typed in the shop's own currency. Percentages are right in every currency. Pure.
	 *
	 * @param array[] $rules  Promotions that are switched on, normalized.
	 * @param array[] $goals  Side cart goals.
	 * @param array[] $bumps  Configs of the order bumps that are switched on.
	 * @param array[] $offers After-purchase offers that are switched on.
	 * @param array[] $times  Delivery and pickup times.
	 * @return string[] promotions | goals | bumps | offers | times
	 */
	public static function with_amounts( array $rules, array $goals, array $bumps, array $offers, array $times ): array {
		$out = array();
		if ( array_filter( $rules, array( RuleSchema::class, 'has_amount' ) ) ) {
			$out[] = 'promotions';
		}
		foreach ( $goals as $goal ) {
			if ( GoalRules::ZONE_TYPE !== ( $goal['type'] ?? '' ) ) {
				$out[] = 'goals'; // A goal is an amount to reach; the one of the shipping zones is WooCommerce's own.
				break;
			}
		}
		foreach ( $bumps as $bump ) {
			$types = array();
			foreach ( (array) ( $bump['rules'] ?? array() ) as $group ) {
				$types = array_merge( $types, array_column( (array) ( $group['conditions'] ?? array() ), 'type' ) );
			}
			if ( in_array( $bump['discount_type'] ?? '', array( 'fixed', 'fixed_price' ), true ) || array_intersect( $types, array( 'subtotal_gte', 'subtotal_lte' ) ) ) {
				$out[] = 'bumps';
				break;
			}
		}
		foreach ( $offers as $offer ) {
			if ( 'percent' !== ( $offer['discount_type'] ?? 'percent' ) || ( $offer['conditions']['min_total'] ?? 0 ) > 0 ) {
				$out[] = 'offers';
				break;
			}
		}
		if ( array_filter( array_column( $times, 'fee' ) ) ) {
			$out[] = 'times';
		}
		return $out;
	}

	/** The same for this shop, from the tools that are on. @return string[] */
	private static function amounts_here(): array {
		$on    = static function ( $id ) {
			return Settings::module_enabled( $id );
		};
		$rules = $on( 'promotions' ) ? array_filter(
			Repository::all(),
			static function ( $rule ) {
				return 'active' === $rule['status'];
			}
		) : array();
		$times = array();
		if ( $on( 'delivery' ) ) {
			$config = DeliveryService::config();
			$times  = $config['slots'];
			foreach ( $config['locations'] as $place ) {
				$times = array_merge( $times, (array) ( $place['slots'] ?? array() ) );
			}
		}
		$found = self::with_amounts(
			$rules,
			$on( 'sidecart' ) && Settings::get( 'sidecart', 'rewards_enabled' ) ? RewardsCalculator::normalize( RewardsCalculator::from_settings( Settings::module( 'sidecart' ) ) ) : array(),
			$on( 'bumps' ) ? array_column( BumpRepository::active(), 'config' ) : array(),
			$on( 'upsells' ) ? Offers::published() : array(),
			$times
		);
		// These two are multiplied by the rate a developer returns.
		return has_filter( 'pagapress_promotions_currency_rate' ) ? array_diff( $found, array( 'promotions', 'goals' ) ) : $found;
	}

	/**
	 * What goes wrong and what to do; '' when there is nothing to say.
	 *
	 * @param string $only One of the parts of with_amounts(): say it only if that part is concerned.
	 */
	public static function problem( string $only = '' ): string {
		$names = self::active();
		$parts = $names ? self::amounts_here() : array();
		if ( ! $parts || ( '' !== $only && ! in_array( $only, $parts, true ) ) ) {
			return '';
		}
		$labels = array(
			'promotions' => __( 'promotions', 'paga' ),
			'goals'      => __( 'side cart goals', 'paga' ),
			'bumps'      => __( 'order bumps', 'paga' ),
			'offers'     => __( 'after-purchase offers', 'paga' ),
			'times'      => __( 'fees for a delivery time', 'paga' ),
		);
		return sprintf(
			/* translators: 1: names of currency switcher plugins, 2: list of places, e.g. "promotions, order bumps" */
			__( '%1$s changes the currency in your shop, and Paga does not know its exchange rate. An amount you typed can be wrong in another currency. You use amounts in: %2$s. Use percentages where you can, and try an order in each currency.', 'paga' ),
			implode( ', ', $names ),
			implode( ', ', array_intersect_key( $labels, array_flip( $parts ) ) )
		);
	}
}
