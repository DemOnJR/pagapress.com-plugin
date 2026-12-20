<?php
/**
 * Diagnostics module: safe mode, bypass, hook inspector, conflict hints, system report, log viewer.
 *
 * Booted even in bypass/safe mode (Plugin::boot), so it only adds the admin banner on the front end.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	public function id(): string {
		return 'diagnostics';
	}

	public function title(): string {
		return __( 'Diagnostics', 'pagapress' );
	}

	public function description(): string {
		return __( 'Safe mode, bypass link, hook inspector, known-conflict hints, system report and log viewer.', 'pagapress' );
	}

	public function defaults(): array {
		return array(
			'safe_mode'     => false,
			'bypass_public' => false,
			'delete_data'   => false,
			'debug_log'     => false,
		);
	}

	public function fields(): array {
		return array(
			array(
				'key'   => 'safe_mode',
				'type'  => 'checkbox',
				'label' => __( 'Safe mode', 'pagapress' ),
				'help'  => __( 'Disables every PagaPress front-end feature for all visitors. Customers get the stock WooCommerce checkout. Settings and data are kept.', 'pagapress' ),
			),
			array(
				'key'   => 'bypass_public',
				'type'  => 'checkbox',
				'label' => __( 'Public bypass', 'pagapress' ),
				'help'  => __( 'Allow anyone (not only shop managers) to open the stock checkout with ?pagapress_bypass=1. Useful when a support agent or customer needs to compare.', 'pagapress' ),
			),
			array(
				'key'   => 'debug_log',
				'type'  => 'checkbox',
				'label' => __( 'Debug log', 'pagapress' ),
				'help'  => __( 'Write PagaPress activity to WooCommerce → Status → Logs (source "pagapress").', 'pagapress' ),
			),
			array(
				'key'   => 'delete_data',
				'type'  => 'checkbox',
				'label' => __( 'Delete all data on uninstall', 'pagapress' ),
				'help'  => __( 'When the plugin is deleted, also drop PagaPress tables, settings, order bumps and upsell offers. Order meta written on orders is kept.', 'pagapress' ),
			),
		);
	}

	public function block_support(): string {
		return 'full';
	}

	public function enabled_by_default(): bool {
		return true;
	}

	public function boot(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_banner' ) );
		add_action( 'wp_footer', array( $this, 'render_banner' ), 50 );
		add_action( 'template_redirect', array( $this, 'maybe_capture_hooks' ), 1 );
	}

	public function admin_boot(): void {
		add_action( 'pagapress_admin_enqueue', array( $this, 'admin_enqueue' ) );
		add_action( 'admin_notices', array( $this, 'safe_mode_notice' ) );
		add_filter( 'pagapress_overview_alerts', array( $this, 'overview_alerts' ) );
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'   => 'pagapress-diagnostics',
				'title'  => __( 'Diagnostics', 'pagapress' ),
				'render' => array( AdminPage::class, 'render' ),
			),
		);
	}

	private function show_banner(): bool {
		return ! is_admin() && Context::is_bypassed() && current_user_can( 'manage_woocommerce' );
	}

	public function enqueue_banner(): void {
		if ( $this->show_banner() ) {
			Assets::style( 'pagapress-diagnostics-banner', 'css/diagnostics/banner.css' );
		}
	}

	public function render_banner(): void {
		if ( ! $this->show_banner() ) {
			return;
		}
		$safe = (bool) $this->opt( 'safe_mode' );
		if ( $safe ) {
			$text = __( 'PagaPress safe mode is on — this is stock WooCommerce checkout for everyone.', 'pagapress' );
			$link = \PagaPress\Admin\Admin::settings_url( 'diagnostics' );
			$cta  = __( 'Diagnostics settings', 'pagapress' );
		} else {
			$text = __( 'PagaPress bypass active — this is stock WooCommerce checkout', 'pagapress' );
			$link = remove_query_arg( 'pagapress_bypass' );
			$cta  = __( 'Exit bypass', 'pagapress' );
		}
		echo '<div class="pagapress-bypass-banner" role="region" aria-label="' . esc_attr__( 'PagaPress bypass', 'pagapress' ) . '"><span>' . esc_html( $text ) . '</span> <a href="' . esc_url( $link ) . '">' . esc_html( $cta ) . '</a></div>';
	}

	/** `?pagapress_inspect=<nonce>` on the front end: snapshot checkout hooks at the end of the page render. */
	public function maybe_capture_hooks(): void {
		if ( ! isset( $_GET['pagapress_inspect'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['pagapress_inspect'] ) ), 'pagapress_inspect' ) ) {
			return;
		}
		add_action(
			'wp_footer',
			static function () {
				$url = remove_query_arg( 'pagapress_inspect', home_url( add_query_arg( array() ) ) );
				HookInspector::save_snapshot( $url );
				echo '<div class="pagapress-bypass-banner pagapress-bypass-banner--inspect" role="status"><span>' . esc_html__( 'PagaPress: checkout hooks captured.', 'pagapress' ) . '</span> <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-diagnostics#pagapress-diag-hooks' ) ) . '">' . esc_html__( 'Back to diagnostics', 'pagapress' ) . '</a></div>';
				echo '<style>.pagapress-bypass-banner--inspect{position:fixed;left:16px;bottom:16px;z-index:100001;background:#1d2327;color:#fff;padding:10px 14px;border-radius:6px;font:14px/1.4 sans-serif}.pagapress-bypass-banner--inspect a{color:#72aee6}</style>';
			},
			PHP_INT_MAX - 10
		);
	}

	public function admin_enqueue( $hook ): void {
		if ( false === strpos( (string) $hook, 'pagapress-diagnostics' ) ) {
			return;
		}
		wp_enqueue_style( 'pagapress-diagnostics-admin', Assets::url( 'css/diagnostics/admin.css' ), array( 'pagapress-admin' ), Assets::version( 'css/diagnostics/admin.css' ) );
		wp_enqueue_script( 'pagapress-diagnostics-admin', Assets::url( 'js/diagnostics/admin.js' ), array(), Assets::version( 'js/diagnostics/admin.js' ), true );
		wp_localize_script(
			'pagapress-diagnostics-admin',
			'pagapressDiagnostics',
			array(
				'copied' => __( 'Copied to clipboard.', 'pagapress' ),
				'failed' => __( 'Copy failed. Select the text and press Ctrl+C.', 'pagapress' ),
			)
		);
	}

	/** Safe mode and known conflicts, for the Overview. */
	public function overview_alerts( $alerts ): array {
		$alerts = (array) $alerts;
		$url    = admin_url( 'admin.php?page=pagapress-diagnostics' );
		if ( $this->opt( 'safe_mode' ) ) {
			$alerts[] = array( 'error', __( 'Safe mode is on: every PagaPress feature is off for shoppers, who get the stock WooCommerce checkout.', 'pagapress' ), \PagaPress\Admin\Admin::settings_url( 'diagnostics' ) );
		}
		foreach ( AdminPage::detected_conflicts() as $rule ) {
			if ( 'warning' === ( $rule['severity'] ?? '' ) ) {
				/* translators: %s: conflict title */
				$alerts[] = array( 'warning', sprintf( __( 'Possible conflict: %s', 'pagapress' ), $rule['title'] ), $url . '#pagapress-diag-conflicts' );
			}
		}
		return $alerts;
	}

	public function safe_mode_notice(): void {
		if ( ! $this->opt( 'safe_mode' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'pagapress' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'PagaPress safe mode is on: all PagaPress front-end features are disabled.', 'pagapress' ) . ' <a href="' . esc_url( \PagaPress\Admin\Admin::settings_url( 'diagnostics' ) ) . '">' . esc_html__( 'Change', 'pagapress' ) . '</a></p></div>';
	}
}
