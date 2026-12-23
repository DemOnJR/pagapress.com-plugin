<?php
/**
 * Admin menu, page dispatch and the shared settings save handler.
 *
 * Menu: one top-level PagaPress item. Pages come from Hub::pages(), grouped under grey section headings
 * (WordPress allows one submenu level, so the second level is each page's tab bar, printed by Shell).
 * Every PagaPress admin page is dispatched here: Shell prints the header and tabs, then the tab's content, which is
 * a module's own screen, that module's settings form, or a core page (Overview, Modules, Reports).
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

	/** @var array|null Visible pages for this request. */
	private static $pages = null;

	/** @var array<string, callable> Module screens by admin page slug. */
	private static $screens = array();

	public static function init( Plugin $plugin ): void {
		self::$plugin = $plugin;
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'redirects' ), 1 );
		add_action( 'admin_post_pagapress_save_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_pagapress_hide_checklist', array( Overview::class, 'hide_checklist' ) );
		SafeMode::init();
		BackupPage::init();
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'menu_styles' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ), 10, 2 );
		add_action( 'current_screen', array( __CLASS__, 'hidden_page_title' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PAGAPRESS_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	/** Docs and the donation page, beside the plugin's version on the Plugins screen. */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( PAGAPRESS_FILE ) !== $file ) {
			return $links;
		}
		$links   = (array) $links;
		$links[] = '<a href="https://pagapress.com/docs/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'paga' ) . '</a>';
		$links[] = '<a href="' . esc_url( PAGAPRESS_SUPPORT_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support / Donate', 'paga' ) . '</a>';
		return $links;
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=pagapress' ) ) . '">' . esc_html__( 'Overview', 'paga' ) . '</a>' );
		return $links;
	}

	/** Enabled module ids. */
	private static function enabled(): array {
		$ids = array();
		foreach ( self::$plugin->modules() as $id => $module ) {
			if ( Settings::module_enabled( $id ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/** Pages and tabs visible with the modules that are on. */
	public static function pages(): array {
		if ( null === self::$pages ) {
			self::$pages = Hub::visible( Hub::pages(), self::enabled() );
		}
		return self::$pages;
	}

	/**
	 * Admin URL of a module's settings (its page's Settings tab).
	 *
	 * @param string $module Module id.
	 */
	public static function settings_url( string $module ): string {
		$loc = Hub::settings_location( Hub::pages(), $module );
		if ( ! $loc ) {
			return admin_url( 'admin.php?page=pagapress-modules' );
		}
		return add_query_arg( array_merge( array( 'page' => $loc[0] ), $loc[1] ), admin_url( 'admin.php' ) );
	}

	public static function menu(): void {
		$dispatch = array( __CLASS__, 'dispatch' );
		add_menu_page( __( 'Paga', 'paga' ), __( 'Paga', 'paga' ), self::CAP, self::SLUG, $dispatch, 'dashicons-cart', 56 );

		// Module screens, so a tab can call the screen of the page it lives on.
		foreach ( self::$plugin->modules() as $id => $module ) {
			if ( Settings::module_enabled( $id ) ) {
				foreach ( $module->admin_pages() as $p ) {
					if ( ! empty( $p['slug'] ) && ! empty( $p['render'] ) ) {
						self::$screens[ $p['slug'] ] = $p['render'];
					}
				}
			}
		}

		$pages  = self::pages();
		$groups = Hub::groups();
		foreach ( $groups as $gid => $label ) {
			$in_group = array_filter(
				$pages,
				static function ( $p ) use ( $gid ) {
					return $p['group'] === $gid;
				}
			);
			if ( ! $in_group ) {
				continue;
			}
			if ( '' !== $label ) {
				// Section heading: a submenu row turned into a label (menu_styles); without JS it links to the Overview.
				add_submenu_page( self::SLUG, $label, $label, self::CAP, 'pagapress-group-' . $gid, array( __CLASS__, 'group_fallback' ) );
			}
			foreach ( $in_group as $page ) {
				add_submenu_page( self::SLUG, $page['title'], $page['title'], self::CAP, $page['slug'], $dispatch );
			}
		}

		// Pages a tab lives on that are not menu entries (e.g. after-purchase offers), and the old Settings screen
		// (redirects() sends its links on). They stay under PagaPress, so WordPress keeps the menu open on them,
		// and menu_styles() hides their rows.
		foreach ( self::hidden_pages() as $slug => $title ) {
			add_submenu_page( self::SLUG, $title, $title, self::CAP, $slug, $dispatch );
		}
	}

	/** Current admin page slug. */
	private static function current_slug(): string {
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/** Query args of this request, for tab matching (display only). */
	private static function query(): array {
		return array_map(
			static function ( $v ) {
				return is_scalar( $v ) ? sanitize_text_field( wp_unslash( (string) $v ) ) : '';
			},
			$_GET // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
	}

	/**
	 * Before any output: send old Settings links to the page that now holds those settings, and a page whose default
	 * tab is off (its tool is switched off) to its first remaining tab.
	 */
	public static function redirects(): void {
		$slug = self::current_slug();
		if ( '' === $slug || 0 !== strpos( $slug, 'pagapress' ) || ! current_user_can( self::CAP ) || wp_doing_ajax() ) {
			return;
		}
		if ( 'pagapress-settings' === $slug ) {
			$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'modules'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_safe_redirect( 'modules' === $tab ? admin_url( 'admin.php?page=pagapress-modules' ) : self::settings_url( $tab ) );
			exit;
		}
		if ( 0 === strpos( $slug, 'pagapress-group-' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=pagapress' ) );
			exit;
		}
		// Bump links from before "All offers" became the Offers page's first tab (bookmarks, emails) carry no tab.
		if ( 'pagapress-bumps' === $slug && isset( $_GET['action'] ) && ! isset( $_GET['tab'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
			wp_safe_redirect( add_query_arg( array( 'tab' => 'bumps' ), wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Same-site path, wp_safe_redirect checks the host.
			exit;
		}
		$pages = self::pages();
		if ( Hub::locate( $pages, $slug, self::query() ) ) {
			return;
		}
		foreach ( $pages as $page ) {
			if ( $page['slug'] === $slug ) {
				wp_safe_redirect( Shell::tab_url( $page['tabs'][0] ) );
				exit;
			}
		}
	}

	/** Render the current PagaPress page through the shared shell. */
	public static function dispatch(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$found = Hub::locate( self::pages(), self::current_slug(), self::query() );
		if ( ! $found ) {
			echo '<div class="wrap"><p>' . esc_html__( 'This Paga page is not available. Its tool may be turned off.', 'paga' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-modules' ) ) . '">' . esc_html__( 'Open Modules', 'paga' ) . '</a></p></div>';
			return;
		}
		$page = $found['page'];
		$tab  = $found['tab'];
		Shell::render(
			$page,
			$tab,
			static function () use ( $page, $tab ) {
				self::render_tab( $page, $tab );
			}
		);
	}

	private static function render_tab( array $page, array $tab ): void {
		if ( 'settings' === $tab['kind'] ) {
			Shell::settings( $tab['modules'] );
			return;
		}
		if ( 'core' === $tab['kind'] ) {
			if ( 'overview' === $tab['key'] ) {
				Overview::render( self::pages(), self::enabled() );
			} elseif ( 'modules' === $tab['key'] ) {
				ModulesPage::render();
			} elseif ( 'texts' === $tab['key'] ) {
				TextsPage::render();
			} elseif ( 'all' === $tab['key'] ) {
				OffersHub::render( self::enabled() );
			} elseif ( 'backup' === $tab['key'] ) {
				BackupPage::render();
			} elseif ( 'dashboard' === $tab['key'] ) {
				do_action( 'pagapress_admin_dashboard' );
			}
			return;
		}
		$screen = self::$screens[ $tab['page'] ] ?? null;
		if ( is_callable( $screen ) ) {
			call_user_func( $screen );
		}
	}

	/** Only reached by typing the URL: redirects() normally answers first. */
	public static function group_fallback(): void {
		echo '<div class="wrap"><p><a href="' . esc_url( admin_url( 'admin.php?page=pagapress' ) ) . '">' . esc_html__( 'Open the Paga overview', 'paga' ) . '</a></p></div>';
	}

	/** Registered pages that get no menu row: slug => title. */
	private static function hidden_pages(): array {
		return Hub::hidden_slugs( self::pages() ) + array( 'pagapress-settings' => __( 'Settings', 'paga' ) );
	}

	/** Highlight the menu entry of the page a hidden tab page belongs to. */
	public static function submenu_file( $submenu_file, $parent_file ) {
		$slug = self::current_slug();
		if ( self::SLUG !== $parent_file || '' === $slug ) {
			return $submenu_file;
		}
		$found = Hub::locate( self::pages(), $slug, self::query() );
		return $found ? $found['page']['slug'] : $submenu_file;
	}

	/** Hidden pages are not in the menu, so WordPress cannot find their <title>: give it the page's title. */
	public static function hidden_page_title(): void {
		global $title;
		$slug   = self::current_slug();
		$hidden = self::hidden_pages();
		if ( isset( $hidden[ $slug ] ) && empty( $title ) ) {
			$title = $hidden[ $slug ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Admin page title for a page not listed in the menu.
		}
	}

	/** Section headings in the PagaPress submenu (every admin page, since the menu shows everywhere). */
	public static function menu_styles(): void {
		$h    = '#adminmenu .toplevel_page_pagapress .wp-submenu .pagapress-menu-heading';
		$hide = '';
		foreach ( array_keys( self::hidden_pages() ) as $slug ) {
			$hide .= '#adminmenu .toplevel_page_pagapress .wp-submenu li:has(> a[href$="page=' . esc_attr( $slug ) . '"]){display:none;}';
		}
		wp_register_style( 'pagapress-menu', false, array(), PAGAPRESS_VERSION );
		wp_enqueue_style( 'pagapress-menu' );
		wp_add_inline_style(
			'pagapress-menu',
			$h . '{display:block;cursor:default;font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#a7aaad;padding:12px 12px 2px 14px;line-height:1.4;}'
			. '#adminmenu .toplevel_page_pagapress .wp-submenu a[href*="page=pagapress-group-"]{color:#a7aaad;}'
			. $hide
		);
		// Headings are labels, not links: swap each link for a plain, non-focusable label.
		wp_register_script( 'pagapress-menu', false, array(), PAGAPRESS_VERSION, true );
		wp_enqueue_script( 'pagapress-menu' );
		wp_add_inline_script( 'pagapress-menu', 'document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll(\'#adminmenu a[href*="page=pagapress-group-"]\').forEach(function(a){var s=document.createElement("span");s.className="pagapress-menu-heading";s.textContent=a.textContent;a.parentNode.classList.remove("current");a.replaceWith(s);});});' );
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
				'rest'        => esc_url_raw( rest_url( 'pagapress/v1/' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'decimal'     => \PagaPress\Decimal::sign(),
				'decimalHelp' => \PagaPress\Decimal::help(),
			)
		);
		$at = Hub::locate( self::pages(), self::current_slug(), self::query() );
		foreach ( $at && 'settings' === $at['tab']['kind'] ? $at['tab']['modules'] : array() as $id ) {
			$module = self::$plugin->module( $id );
			if ( $module && array_intersect( array_column( $module->fields(), 'type' ), Fields::PICKERS ) ) {
				Fields::enqueue_pickers();
			}
		}
		do_action( 'pagapress_admin_enqueue', $hook );
	}

	public static function save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ) );
		}
		check_admin_referer( 'pagapress_save_settings' );
		$tab  = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'modules';
		$lost = false;

		if ( 'modules' === $tab ) {
			// Checkboxes are named modules[<id>]; only the presence of a known module id is read, never the value.
			foreach ( self::$plugin->modules() as $id => $module ) {
				Settings::set_module_enabled( $id, isset( $_POST['modules'][ $id ] ) );
			}
			\PagaPress\Install::create_tables();
		} elseif ( \PagaPress\Texts::KEY === $tab ) {
			$lost = ! TextsPage::save( isset( $_POST['texts'] ) && is_array( $_POST['texts'] ) ? $_POST['texts'] : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Unslashed and sanitized one by one in Texts::sanitize().
		} elseif ( self::$plugin->module( $tab ) && Settings::module_enabled( $tab ) ) {
			$module = self::$plugin->module( $tab );
			$raw    = isset( $_POST[ $tab ] ) && is_array( $_POST[ $tab ] ) ? $_POST[ $tab ] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Sanitized per field by Settings::sanitize() below, which wp_unslash()es each value itself.
			$values = Settings::sanitize( $module->fields(), $raw, $module->defaults(), Settings::module( $tab ) );
			$values = (array) apply_filters( 'pagapress_sanitize_settings_' . $tab, $values, $raw );
			Settings::update_module( $tab, $values, $module instanceof \PagaPress\Modules\AbstractModule ? Settings::standard_texts( $module->texts(), $values, $module->defaults() ) : array() );
			do_action( 'pagapress_settings_saved_' . $tab, $values );
		}

		$back = self::return_url( (string) wp_get_referer(), $tab );
		wp_safe_redirect( $lost ? add_query_arg( array( 'lost' => 1 ), $back ) : $back );
		exit;
	}

	/**
	 * Where to go after saving settings: back to the PagaPress screen the form was on, else the page that holds
	 * those settings.
	 *
	 * @param string $referer Referring URL.
	 * @param string $tab     Settings tab saved.
	 */
	public static function return_url( string $referer, string $tab ): string {
		$fallback = add_query_arg( array( 'saved' => 1 ), 'modules' === $tab ? admin_url( 'admin.php?page=pagapress-modules' ) : self::settings_url( $tab ) );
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
