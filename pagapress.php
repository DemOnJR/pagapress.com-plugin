<?php
/**
 * Plugin Name:       PagaPress – Checkout, Cart Recovery & Order Bumps for WooCommerce
 * Plugin URI:        https://pagapress.com/
 * Description:       All-in-one, compatibility-first WooCommerce checkout: modern skins, one-page/multi-step layouts, field editor, keyless address autocomplete, order bumps, side cart with rewards, post-purchase offers, cart abandonment recovery and honest analytics.
 * Version:           1.3.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            PagaPress
 * Author URI:        https://pagapress.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pagapress
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.2
 * WC tested up to:   11.2
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

define( 'PAGAPRESS_VERSION', '1.3.0' );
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
					echo '<div class="notice notice-error"><p>' . esc_html__( 'PagaPress requires WooCommerce to be installed and active.', 'pagapress' ) . '</p></div>';
				}
			);
			return;
		}
		\PagaPress\Plugin::instance()->boot();
	},
	0
);
