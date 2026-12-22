<?php
/**
 * Safe mode in the admin: the notice, the Overview alert and the switch to end it.
 *
 * Part of the core, not of Diagnostics: safe mode also works with Diagnostics off, so it must stay visible and easy to
 * end then, although its setting is on the Diagnostics page.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class SafeMode {

	const ACTION = 'pagapress_end_safe_mode';

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'end' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_filter( 'pagapress_overview_alerts', array( __CLASS__, 'alert' ), 5 );
	}

	public static function is_on(): bool {
		return (bool) Settings::get( 'diagnostics', 'safe_mode', false );
	}

	private static function end_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
	}

	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! self::is_on() || ! current_user_can( Admin::CAP ) || ! $screen || false === strpos( (string) $screen->id, 'pagapress' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Paga safe mode is on: all Paga front-end features are disabled.', 'paga' ) . ' <a href="' . esc_url( self::end_url() ) . '">' . esc_html__( 'Turn off safe mode', 'paga' ) . '</a></p></div>';
	}

	/** @param array $alerts Overview alerts. */
	public static function alert( $alerts ): array {
		$alerts = (array) $alerts;
		if ( self::is_on() ) {
			$url      = Settings::module_enabled( 'diagnostics' ) ? Admin::settings_url( 'diagnostics' ) : '';
			$alerts[] = array( 'error', __( 'Safe mode is on: every Paga feature is off for shoppers, who get the stock WooCommerce checkout.', 'paga' ), $url );
		}
		return $alerts;
	}

	public static function end(): void {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ) );
		}
		check_admin_referer( self::ACTION );
		Settings::update_module( 'diagnostics', array( 'safe_mode' => false ) );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=' . Admin::SLUG ) );
		exit;
	}
}
