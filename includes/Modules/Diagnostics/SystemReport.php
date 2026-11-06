<?php
/**
 * Collects the system report sections (formatted by ReportFormatter).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

use PagaPress\Context;
use PagaPress\Plugin;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class SystemReport {

	public static function sections(): array {
		global $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$hpos = 'unknown';
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
			$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'on' : 'off (posts storage)';
			if ( 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ) {
				$hpos .= ', compatibility sync on';
			}
		}

		$modules = array();
		foreach ( Plugin::instance()->modules() as $id => $module ) {
			$modules[] = $module->title() . ' (' . $id . '): ' . ( Settings::module_enabled( $id ) ? 'on' : 'off' ) . ', block support ' . $module->block_support();
		}

		$sections = array(
			'PagaPress' => array(
				'Version'          => PAGAPRESS_VERSION,
				'DB version'       => (string) get_option( 'pagapress_db_version', '' ),
				'Safe mode'        => (bool) Settings::get( 'diagnostics', 'safe_mode', false ),
				'Public bypass'    => (bool) Settings::get( 'diagnostics', 'bypass_public', false ),
				'Debug log'        => (bool) Settings::get( 'diagnostics', 'debug_log', false ),
				'Delete on uninstall' => (bool) Settings::get( 'diagnostics', 'delete_data', false ),
				'Modules'          => $modules,
			),
			'WordPress'      => array(
				'Version'          => get_bloginfo( 'version' ),
				'Site URL'         => site_url(),
				'Home URL'         => home_url(),
				'Multisite'        => is_multisite(),
				'Language'         => get_locale(),
				'Timezone'         => wp_timezone_string(),
				'Permalinks'       => (string) get_option( 'permalink_structure' ) ? (string) get_option( 'permalink_structure' ) : 'plain',
				'WP_DEBUG'         => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'WP_CACHE'         => defined( 'WP_CACHE' ) && WP_CACHE,
				'DISABLE_WP_CRON'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'Memory limit'     => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
			),
			'Server'         => array(
				'PHP version'        => PHP_VERSION,
				'PHP memory_limit'   => (string) ini_get( 'memory_limit' ),
				'max_execution_time' => (string) ini_get( 'max_execution_time' ),
				'Database'           => $wpdb->db_server_info(),
				'Server software'    => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			),
			'WooCommerce'    => array(
				'Version'          => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'HPOS'             => $hpos,
				'Checkout'         => Context::is_block_checkout() ? 'Checkout block' : 'Classic [woocommerce_checkout] shortcode',
				'Cart'             => Context::is_block_cart() ? 'Cart block' : 'Classic [woocommerce_cart] shortcode',
				'Checkout page'    => function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'checkout' ) > 0 ? '#' . wc_get_page_id( 'checkout' ) . ' ' . get_permalink( wc_get_page_id( 'checkout' ) ) : 'not set',
				'Guest checkout'   => 'yes' === get_option( 'woocommerce_enable_guest_checkout' ),
				'Currency'         => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
				'Prices incl. tax' => 'yes' === get_option( 'woocommerce_prices_include_tax' ),
				'Action Scheduler past-due (pending)' => self::past_due_actions(),
				'Active gateways'  => self::gateways(),
				'Shipping methods' => self::shipping_methods(),
			),
			'Theme'          => self::theme(),
			'Active plugins' => array( 'Plugins' => self::plugins() ),
		);

		return (array) apply_filters( 'pagapress_diagnostics_system_report', $sections );
	}

	private static function past_due_actions(): string {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 'Action Scheduler not loaded';
		}
		$ids = as_get_scheduled_actions(
			array(
				'status'       => 'pending',
				'date'         => gmdate( 'Y-m-d H:i:s', time() - 600 ),
				'date_compare' => '<=',
				'per_page'     => 100,
			),
			'ids'
		);
		$pagapress = as_get_scheduled_actions(
			array(
				'status'       => 'pending',
				'group'        => 'pagapress',
				'date'         => gmdate( 'Y-m-d H:i:s', time() - 600 ),
				'date_compare' => '<=',
				'per_page'     => 100,
			),
			'ids'
		);
		return count( (array) $ids ) . ( count( (array) $ids ) >= 100 ? '+' : '' ) . ' (pagapress group: ' . count( (array) $pagapress ) . ')';
	}

	private static function gateways(): array {
		$out = array();
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return $out;
		}
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			if ( 'yes' === $gateway->enabled ) {
				$out[] = wp_strip_all_tags( $gateway->get_method_title() ? $gateway->get_method_title() : $gateway->get_title() ) . ' (' . $id . ')';
			}
		}
		return $out;
	}

	private static function shipping_methods(): array {
		$out = array();
		if ( ! class_exists( '\WC_Shipping_Zones' ) ) {
			return $out;
		}
		$zones   = \WC_Shipping_Zones::get_zones();
		$zones[] = array( 'zone_id' => 0 );
		foreach ( $zones as $zone_data ) {
			$zone = \WC_Shipping_Zones::get_zone( (int) $zone_data['zone_id'] );
			if ( ! $zone ) {
				continue;
			}
			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				$out[] = $zone->get_zone_name() . ': ' . wp_strip_all_tags( $method->get_title() ) . ' (' . $method->id . ')';
			}
		}
		return $out;
	}

	private static function theme(): array {
		$theme = wp_get_theme();
		$rows  = array(
			'Name'        => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'Block theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			'Child theme' => (bool) $theme->parent(),
		);
		if ( $theme->parent() ) {
			$rows['Parent theme'] = $theme->parent()->get( 'Name' ) . ' ' . $theme->parent()->get( 'Version' );
		}
		$rows['PagaPress template overrides'] = is_dir( get_stylesheet_directory() . '/pagapress' ) || is_dir( get_template_directory() . '/pagapress' );
		return $rows;
	}

	private static function plugins(): array {
		$all = get_plugins();
		$out = array();
		foreach ( self::active_plugins() as $basename ) {
			if ( isset( $all[ $basename ] ) ) {
				$out[] = $all[ $basename ]['Name'] . ' ' . $all[ $basename ]['Version'] . ' (' . $basename . ')';
			}
		}
		sort( $out );
		return $out;
	}

	/** Active plugin basenames incl. network-active ones. */
	public static function active_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_values( array_unique( array_map( 'strval', $active ) ) );
	}
}
