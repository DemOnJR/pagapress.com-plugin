<?php
/**
 * Admin menu + schema-driven settings screen.
 *
 * Menu: PagaPress (top level)
 *   - Dashboard      (analytics module renders it if enabled; otherwise a welcome screen)
 *   - Settings       (tabs: Modules, then one tab per enabled module)
 *   - <module pages> (from ModuleInterface::admin_pages())
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Plugin;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const CAP  = 'manage_woocommerce';
	const SLUG = 'pagapress';

	/** @var Plugin */
	private static $plugin;

	public static function init( Plugin $plugin ): void {
		self::$plugin = $plugin;
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_pagapress_save_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PAGAPRESS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=pagapress-settings' ) ) . '">' . esc_html__( 'Settings', 'pagapress' ) . '</a>' );
		return $links;
	}

	public static function menu(): void {
		add_menu_page( __( 'PagaPress', 'pagapress' ), __( 'PagaPress', 'pagapress' ), self::CAP, self::SLUG, array( __CLASS__, 'render_dashboard' ), 'dashicons-cart', 56 );
		add_submenu_page( self::SLUG, __( 'Dashboard', 'pagapress' ), __( 'Dashboard', 'pagapress' ), self::CAP, self::SLUG, array( __CLASS__, 'render_dashboard' ) );
		add_submenu_page( self::SLUG, __( 'Settings', 'pagapress' ), __( 'Settings', 'pagapress' ), self::CAP, 'pagapress-settings', array( __CLASS__, 'render_settings' ) );

		foreach ( self::$plugin->modules() as $id => $module ) {
			if ( ! Settings::module_enabled( $id ) ) {
				continue;
			}
			foreach ( $module->admin_pages() as $page ) {
				if ( empty( $page['slug'] ) || empty( $page['render'] ) ) {
					continue;
				}
				add_submenu_page( self::SLUG, $page['title'], $page['menu_title'] ?? $page['title'], self::CAP, $page['slug'], $page['render'] );
			}
		}
	}

	public static function enqueue( string $hook ): void {
		if ( false === strpos( $hook, 'pagapress' ) ) {
			return;
		}
		wp_enqueue_style( 'pagapress-admin', PAGAPRESS_URL . 'assets/css/admin/admin.css', array(), PAGAPRESS_VERSION );
		wp_enqueue_script( 'pagapress-admin', PAGAPRESS_URL . 'assets/js/admin/admin.js', array(), PAGAPRESS_VERSION, true );
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_localize_script(
			'pagapress-admin',
			'pagapressAdmin',
			array(
				'rest'  => esc_url_raw( rest_url( 'pagapress/v1/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);
		do_action( 'pagapress_admin_enqueue', $hook );
	}

	public static function render_dashboard(): void {
		if ( has_action( 'pagapress_admin_dashboard' ) ) {
			echo '<div class="wrap pagapress-admin">';
			do_action( 'pagapress_admin_dashboard' );
			echo '</div>';
			return;
		}
		echo '<div class="wrap pagapress-admin"><h1>' . esc_html__( 'PagaPress', 'pagapress' ) . '</h1>';
		echo '<p>' . esc_html__( 'Enable the Analytics module to see conversion, order bump, upsell and recovered revenue here.', 'pagapress' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=pagapress-settings' ) ) . '">' . esc_html__( 'Open settings', 'pagapress' ) . '</a></p></div>';
	}

	private static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'modules'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// A disabled module's tab is not reachable by URL (its settings are kept, just not editable while it is off).
		return ( 'modules' === $tab || ( self::$plugin->module( $tab ) && Settings::module_enabled( $tab ) ) ) ? $tab : 'modules';
	}

	public static function render_settings(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab     = self::current_tab();
		$modules = self::$plugin->modules();
		$base    = admin_url( 'admin.php?page=pagapress-settings' );

		echo '<div class="wrap pagapress-admin"><h1>' . esc_html__( 'PagaPress settings', 'pagapress' ) . '</h1>';

		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'pagapress' ) . '</p></div>';
		}

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Settings sections', 'pagapress' ) . '">';
		printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( $base ), 'modules' === $tab ? 'nav-tab-active' : '', esc_html__( 'Modules', 'pagapress' ) );
		foreach ( $modules as $id => $module ) {
			if ( ! Settings::module_enabled( $id ) || ! $module->fields() ) {
				continue;
			}
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( add_query_arg( 'tab', $id, $base ) ), $tab === $id ? 'nav-tab-active' : '', esc_html( $module->title() ) );
		}
		echo '</nav>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-settings-form">';
		wp_nonce_field( 'pagapress_save_settings' );
		echo '<input type="hidden" name="action" value="pagapress_save_settings" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';

		if ( 'modules' === $tab ) {
			self::render_modules_tab( $modules );
		} else {
			$module = $modules[ $tab ];
			if ( $module->description() ) {
				echo '<p class="description">' . esc_html( $module->description() ) . '</p>';
			}
			self::render_block_support_note( $module->block_support() );
			Fields::render_table( $tab, $module->fields(), Settings::module( $tab ) );
		}

		submit_button();
		echo '</form></div>';
	}

	private static function render_block_support_note( string $support ): void {
		if ( ! \PagaPress\Context::is_block_checkout() || 'full' === $support ) {
			return;
		}
		$msg = 'partial' === $support
			? __( 'Your checkout page uses the WooCommerce Checkout block. Some options of this module only apply to the classic (shortcode) checkout; they are marked in the help text.', 'pagapress' )
			: __( 'Your checkout page uses the WooCommerce Checkout block. This module only works with the classic [woocommerce_checkout] shortcode checkout.', 'pagapress' );
		echo '<div class="notice notice-info inline"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/**
	 * @param \PagaPress\Modules\ModuleInterface[] $modules
	 */
	private static function render_modules_tab( array $modules ): void {
		$block = \PagaPress\Context::is_block_checkout();
		echo '<p>' . esc_html__( 'Turn features on or off independently. Disabling a module never touches WooCommerce\'s own checkout, so your store keeps working.', 'pagapress' ) . '</p>';
		echo '<table class="widefat striped pagapress-modules"><thead><tr><th scope="col">' . esc_html__( 'Enabled', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Module', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Checkout block support', 'pagapress' ) . '</th></tr></thead><tbody>';
		$labels = array(
			'full'    => __( 'Full', 'pagapress' ),
			'partial' => __( 'Partial', 'pagapress' ),
			'none'    => __( 'Classic checkout only', 'pagapress' ),
		);
		foreach ( $modules as $id => $module ) {
			$field_id = 'pagapress-module-' . $id;
			echo '<tr><td><input type="checkbox" id="' . esc_attr( $field_id ) . '" name="modules[' . esc_attr( $id ) . ']" value="1" ' . checked( Settings::module_enabled( $id ), true, false ) . ' /></td>';
			echo '<td><label for="' . esc_attr( $field_id ) . '"><strong>' . esc_html( $module->title() ) . '</strong></label><br /><span class="description">' . esc_html( $module->description() ) . '</span></td>';
			echo '<td>' . esc_html( $labels[ $module->block_support() ] ?? '' ) . ( $block ? '' : ' <span class="description">(' . esc_html__( 'you use the classic checkout', 'pagapress' ) . ')</span>' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ) );
		}
		check_admin_referer( 'pagapress_save_settings' );
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'modules';

		if ( 'modules' === $tab ) {
			// Checkboxes are named modules[<id>]; only the presence of a known module id is read, never the value.
			foreach ( self::$plugin->modules() as $id => $module ) {
				Settings::set_module_enabled( $id, isset( $_POST['modules'][ $id ] ) );
			}
			\PagaPress\Install::create_tables();
		} elseif ( self::$plugin->module( $tab ) && Settings::module_enabled( $tab ) ) {
			$module = self::$plugin->module( $tab );
			$raw    = isset( $_POST[ $tab ] ) && is_array( $_POST[ $tab ] ) ? $_POST[ $tab ] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Sanitized per field by Settings::sanitize() below, which wp_unslash()es each value itself.
			$values = Settings::sanitize( $module->fields(), $raw, $module->defaults(), Settings::module( $tab ) );
			$values = (array) apply_filters( 'pagapress_sanitize_settings_' . $tab, $values, $raw );
			Settings::update_module( $tab, $values );
			do_action( 'pagapress_settings_saved_' . $tab, $values );
		}

		wp_safe_redirect( self::return_url( (string) wp_get_referer(), $tab ) );
		exit;
	}

	/**
	 * Where to go after saving settings: back to the PagaPress screen the form was on (e.g. the Affiliates
	 * page's Settings tab), else the Settings screen's tab.
	 *
	 * @param string $referer Referring URL.
	 * @param string $tab     Settings tab saved.
	 */
	public static function return_url( string $referer, string $tab ): string {
		$fallback = add_query_arg( array( 'page' => 'pagapress-settings', 'tab' => $tab, 'saved' => 1 ), admin_url( 'admin.php' ) );
		$query    = (string) wp_parse_url( $referer, PHP_URL_QUERY );
		$path     = (string) wp_parse_url( $referer, PHP_URL_PATH );
		if ( '' === $query || '' === $path || '/admin.php' !== substr( $path, -10 ) ) {
			return $fallback;
		}
		parse_str( $query, $q );
		$page = isset( $q['page'] ) && is_string( $q['page'] ) ? $q['page'] : '';
		if ( 0 !== strpos( $page, 'pagapress' ) || 'pagapress-settings' === $page ) {
			return $fallback;
		}
		$keep = array( 'page' => sanitize_key( $page ) );
		if ( isset( $q['tab'] ) && is_string( $q['tab'] ) ) {
			$keep['tab'] = sanitize_key( $q['tab'] );
		}
		$keep['saved'] = 1;
		return add_query_arg( $keep, admin_url( 'admin.php' ) );
	}
}
