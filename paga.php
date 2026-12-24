<?php
/**
 * Plugin Name:       Paga – Checkout, Cart Recovery & Order Bumps for WooCommerce
 * Plugin URI:        https://pagapress.com/
 * Description:       Checkout for WooCommerce: one-page or multi-step, side cart, order bumps, cart recovery, promotions and delivery slots.
 * Version:           1.8.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Paga
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       paga
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.2
 * WC tested up to:   11.4
 *
 * @package Paga
 */

defined( 'ABSPATH' ) || exit;

// The same plugin is still active under its old folder (pagapress/pagapress.php, before the rename to Paga): let
// that copy run and ask the owner to remove it. Both share the same settings and tables, so nothing is lost.
if ( defined( 'PAGAPRESS_VERSION' )
	|| in_array( 'pagapress/pagapress.php', (array) get_option( 'active_plugins', array() ), true )
	|| ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )['pagapress/pagapress.php'] ) ) ) {
	add_action(
		'admin_notices',
		static function () {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Paga is already active under its old name, PagaPress, so this copy stays idle. Deactivate the PagaPress copy, then delete it: your settings and data are kept, unless "Delete all data on uninstall" is switched on in Diagnostics.', 'paga' ) . '</p></div>';
		}
	);
	return;
}

define( 'PAGAPRESS_VERSION', '1.8.0' );
define( 'PAGAPRESS_SUPPORT_URL', 'https://github.com/sponsors/DemOnJR' );
define( 'PAGAPRESS_FILE', __FILE__ );
define( 'PAGAPRESS_DIR', plugin_dir_path( __FILE__ ) );
define( 'PAGAPRESS_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'PagaPress\\' ) ) {
			return;
		}
		$path = PAGAPRESS_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, strlen( 'PagaPress\\' ) ) ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

// Declare HPOS + Cart/Checkout Blocks compatibility.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'PagaPress\\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PagaPress\\Install', 'deactivate' ) );

// Boot on init (priority 0): translations may only load from init on (WP 6.7+), and current_user_can() is reliable here.
add_action(
	'init',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) || ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Paga requires WooCommerce to be installed and active.', 'paga' ) . '</p></div>';
				}
			);
			return;
		}
		\PagaPress\Plugin::instance()->boot();
	},
	0
);
