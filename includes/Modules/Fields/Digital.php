<?php
/**
 * "Ask for less when nothing needs shipping": which address fields a cart of downloads and services can do without.
 * The rules are pure; the hooks that use them are in Module.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Fields;

defined( 'ABSPATH' ) || exit;

final class Digital {

	/** Address fields (without their billing_ / shipping_ prefix) that can be left out. Name, email and country stay. */
	const OPTIONAL = array( 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'phone' );

	/** @var array|null Rate rows of this request. */
	private static $rates = null;

	/**
	 * Fields to leave out.
	 *
	 * @param string[] $required_by_owner Fields the owner made required in the field editor.
	 * @param string[] $needed_for_tax    Fields the tax rates depend on.
	 * @param bool     $company_required  The shop's company setting is "required".
	 * @return string[]
	 */
	public static function strip( array $required_by_owner, array $needed_for_tax, bool $company_required = false ): array {
		if ( $company_required ) {
			$required_by_owner[] = 'company';
		}
		return array_values( array_diff( self::OPTIONAL, $required_by_owner, $needed_for_tax ) );
	}

	/**
	 * Fields the owner made required himself (a change from WooCommerce's own setting is what gets saved).
	 *
	 * @param array $config Field editor configuration.
	 * @return string[]
	 */
	public static function required_by_owner( array $config ): array {
		$out = array();
		foreach ( array( 'billing', 'shipping' ) as $section ) {
			foreach ( (array) ( $config[ $section ] ?? array() ) as $e ) {
				if ( empty( $e['required'] ) || ! empty( $e['hidden'] ) || ! empty( $e['custom'] ) ) {
					continue;
				}
				$out[] = (string) preg_replace( '/^(billing|shipping)_/', '', (string) ( $e['key'] ?? '' ) );
			}
		}
		return array_values( array_unique( array_intersect( $out, self::OPTIONAL ) ) );
	}

	/**
	 * What the tax of a buyer from $country can depend on.
	 *
	 * @param array[] $rates   [ 'country' => code or '', 'has_state' => bool, 'location' => 'postcode' | 'city' | '' ].
	 * @param string  $country Country code, or '' for "any country".
	 * @param bool    $unknown Taxes are on but there are no rates to look at (a tax service works them out).
	 * @return string[] Of state, postcode, city.
	 */
	public static function tax_needs( array $rates, string $country, bool $unknown = false ): array {
		if ( $unknown ) {
			return array( 'state', 'postcode' );
		}
		$need = array();
		foreach ( $rates as $rate ) {
			$of = (string) ( $rate['country'] ?? '' );
			if ( '' !== $country && '' !== $of && $of !== $country ) {
				continue;
			}
			if ( ! empty( $rate['has_state'] ) ) {
				$need['state'] = true;
			}
			$location = (string) ( $rate['location'] ?? '' );
			if ( 'postcode' === $location || 'city' === $location ) {
				$need[ $location ] = true;
			}
		}
		return array_keys( $need );
	}

	/** What tax needs in this shop for one country ('' = in any country). */
	public static function shop_tax_needs( string $country = '' ): array {
		// Tax worked out from the shop's own address asks nothing of the buyer.
		if ( ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() || 'base' === get_option( 'woocommerce_tax_based_on' ) ) {
			return array();
		}
		if ( null === self::$rates ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce has no function that lists what its rates depend on; read once per request.
			self::$rates = (array) $wpdb->get_results( "SELECT DISTINCT r.tax_rate_country AS country, ( r.tax_rate_state <> '' ) AS has_state, l.location_type AS location FROM {$wpdb->prefix}woocommerce_tax_rates r LEFT JOIN {$wpdb->prefix}woocommerce_tax_rate_locations l ON l.tax_rate_id = r.tax_rate_id", ARRAY_A );
		}
		return self::tax_needs( self::$rates, $country, ! self::$rates );
	}

	/** True when there is something in the cart and none of it is shipped. Not the shop's shipping switch: that says nothing about the goods. */
	public static function cart_is_digital(): bool {
		$digital = false;
		if ( did_action( 'wp_loaded' ) && function_exists( 'WC' ) && WC()->cart ) {
			$items   = WC()->cart->get_cart();
			$digital = ! empty( $items );
			foreach ( $items as $item ) {
				if ( empty( $item['data'] ) || $item['data']->needs_shipping() ) {
					$digital = false;
					break;
				}
			}
		}
		/**
		 * Whether the cart is one of downloads and services only (for "Ask for less when nothing needs shipping").
		 *
		 * @param bool $digital Every item is virtual.
		 */
		return (bool) apply_filters( 'pagapress_fields_cart_is_digital', $digital );
	}
}
