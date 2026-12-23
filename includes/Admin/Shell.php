<?php
/**
 * The one page layout every PagaPress admin screen uses: header (title, one-line purpose, main action), tab bar,
 * then the tab's content. Also the shared pieces pages build from: settings forms, number cards, empty states.
 *
 * Native WordPress markup and classes (wrap, nav-tab-wrapper, notice, button, widefat) so it looks like wp-admin
 * and follows the user's admin colour scheme.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Modules\AbstractModule;
use PagaPress\Plugin;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Shell {

	/**
	 * Render a page: header, tabs, then the tab's content.
	 *
	 * @param array    $page    Hub page (visible tabs only).
	 * @param array    $tab     Current tab.
	 * @param callable $content Prints the tab's content.
	 */
	public static function render( array $page, array $tab, callable $content ): void {
		echo '<div class="wrap pagapress-admin pagapress-shell pagapress-shell--' . esc_attr( $page['id'] ) . '">';
		echo '<div class="pagapress-shell__head">';
		echo '<div class="pagapress-shell__title">';
		echo '<h1 class="wp-heading-inline">' . esc_html( $page['title'] ) . '</h1>';
		foreach ( self::actions( $page['id'], $tab['key'] ) as $action ) {
			echo ' ' . $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in actions().
		}
		if ( ! empty( $page['description'] ) ) {
			echo '<p class="pagapress-shell__desc">' . esc_html( $page['description'] ) . '</p>';
		}
		echo '</div></div>';
		echo '<hr class="wp-header-end" />';

		if ( count( $page['tabs'] ) > 1 ) {
			/* translators: %s: page title */
			echo '<nav class="nav-tab-wrapper pagapress-shell__tabs" aria-label="' . esc_attr( sprintf( __( '%s sections', 'paga' ), $page['title'] ) ) . '">';
			foreach ( $page['tabs'] as $t ) {
				$current = $t['key'] === $tab['key'];
				printf(
					'<a href="%s" class="nav-tab%s"%s>%s</a>',
					esc_url( self::tab_url( $t ) ),
					$current ? ' nav-tab-active' : '',
					$current ? ' aria-current="page"' : '',
					esc_html( $t['label'] )
				);
			}
			echo '</nav>';
		}

		echo '<div class="pagapress-shell__body">';
		$content();
		echo '</div></div>';
	}

	public static function tab_url( array $tab ): string {
		return add_query_arg( array_merge( array( 'page' => $tab['page'] ), $tab['args'] ), admin_url( 'admin.php' ) );
	}

	/** Main actions shown next to the page title, per tab. */
	private static function actions( string $page_id, string $tab_key ): array {
		$link = static function ( string $url, string $label ): string {
			return '<a class="page-title-action" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		};
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only: no action button on sub-screens.
		$sub = isset( $_GET['action'] ) || isset( $_GET['edit'] ) || isset( $_GET['cart'] );
		$out = array();
		if ( 'offers' === $page_id && 'bumps' === $tab_key && ! $sub ) {
			$out[] = $link( admin_url( 'admin.php?page=pagapress-bumps&tab=bumps&action=new' ), __( 'Add order bump', 'paga' ) );
		} elseif ( 'offers' === $page_id && 'upsells' === $tab_key ) {
			$out[] = $link( admin_url( 'post-new.php?post_type=' . \PagaPress\Modules\Upsells\Offers::CPT ), __( 'Add offer', 'paga' ) );
		} elseif ( 'promotions' === $page_id && 'promotions' === $tab_key ) {
			// The promotions editor binds this button by id.
			$out[] = '<button type="button" class="page-title-action" id="pagapress-promo-new">' . esc_html__( 'Add promotion', 'paga' ) . '</button>';
		}
		return (array) apply_filters( 'pagapress_admin_page_actions', $out, $page_id, $tab_key );
	}

	/**
	 * Settings forms of the tab's modules, one form per module.
	 *
	 * @param string[] $modules Module ids.
	 */
	public static function settings( array $modules ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice after redirect.
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'paga' ) . '</p></div>';
		}
		$plugin = Plugin::instance();
		$many   = count( $modules ) > 1;
		foreach ( $modules as $id ) {
			$module = $plugin->module( $id );
			if ( ! $module || ! $module->fields() ) {
				continue;
			}
			echo '<section class="pagapress-shell__section" aria-labelledby="pagapress-settings-' . esc_attr( $id ) . '">';
			echo '<h2 id="pagapress-settings-' . esc_attr( $id ) . '"' . ( $many ? '' : ' class="screen-reader-text"' ) . '>' . esc_html( $module->title() ) . '</h2>';
			if ( $module->description() ) {
				echo '<p class="description">' . esc_html( $module->description() ) . '</p>';
			}
			self::block_support_note( $module->block_support() );
			Status::render( Status::of( $module ) );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-settings-form">';
			wp_nonce_field( 'pagapress_save_settings' );
			echo '<input type="hidden" name="action" value="pagapress_save_settings" />';
			echo '<input type="hidden" name="tab" value="' . esc_attr( $id ) . '" />';
			Fields::render_table( $id, $module->fields(), Settings::module( $id ), $module->defaults() );
			/* translators: %s: module title */
			submit_button( $many ? sprintf( __( 'Save %s settings', 'paga' ), $module->title() ) : __( 'Save settings', 'paga' ) );
			echo '</form></section>';
		}
	}

	public static function block_support_note( string $support ): void {
		if ( 'full' === $support || 'n/a' === $support || ! \PagaPress\Context::is_block_checkout() ) {
			return;
		}
		$msg = 'partial' === $support
			? __( 'Your checkout page uses the WooCommerce Checkout block. Some of these settings only work on the classic checkout; they are marked "Classic checkout only".', 'paga' )
			: __( 'Your checkout page uses the WooCommerce Checkout block. This tool only works with the classic [woocommerce_checkout] shortcode checkout.', 'paga' );
		echo '<div class="notice notice-info inline"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/**
	 * A row of number cards.
	 *
	 * @param array  $cards List of [label, value, note?, delta?]: delta is the % change against the previous period
	 *                      (null = no previous data); leave it out for cards without a comparison.
	 * @param string $label Accessible name of the group.
	 * @param int    $days  Range length, for "vs previous N days".
	 */
	public static function cards( array $cards, string $label = '', int $days = 0 ): void {
		echo '<div class="pagapress-cards" role="list"' . ( $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' ) . '>';
		foreach ( $cards as $c ) {
			echo '<div class="pagapress-card" role="listitem"><div class="pagapress-card__label">' . esc_html( (string) $c[0] ) . '</div>';
			echo '<div class="pagapress-card__value">' . esc_html( (string) $c[1] ) . '</div>';
			if ( array_key_exists( 3, $c ) && $days ) {
				$d = $c[3];
				if ( null === $d ) {
					/* translators: %d: number of days */
					$text  = sprintf( __( 'no data for the previous %d days', 'paga' ), $days );
					$class = '';
				} else {
					/* translators: 1: signed percentage, 2: number of days */
					$text  = sprintf( __( '%1$s vs previous %2$d days', 'paga' ), ( $d > 0 ? '+' : '' ) . number_format_i18n( $d, 1 ) . '%', $days );
					$class = $d > 0 ? ' is-up' : ( $d < 0 ? ' is-down' : '' );
				}
				echo '<div class="pagapress-card__delta' . esc_attr( $class ) . '">' . esc_html( $text ) . '</div>';
			}
			if ( ! empty( $c[2] ) ) {
				echo '<div class="pagapress-card__note">' . esc_html( (string) $c[2] ) . '</div>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Last 7 / 30 / 90 days switch, keeping the page and tab.
	 *
	 * @param int   $days Current range.
	 * @param array $keep Query args to keep (page, tab).
	 */
	public static function range_picker( int $days, array $keep ): void {
		echo '<div class="pagapress-range" role="group" aria-label="' . esc_attr__( 'Date range', 'paga' ) . '">';
		foreach ( ToolStats::RANGES as $d ) {
			$url = add_query_arg( array_merge( $keep, array( 'days' => $d ) ), admin_url( 'admin.php' ) );
			/* translators: %d: number of days */
			$text = sprintf( __( 'Last %d days', 'paga' ), $d );
			echo '<a class="button' . ( $d === $days ? ' button-primary' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $d === $days ? ' aria-current="true"' : '' ) . '>' . esc_html( $text ) . '</a> ';
		}
		echo '<span class="description">' . esc_html__( 'Site time, today included.', 'paga' ) . '</span></div>';
	}

	/** Arrow of a link that goes back or on, in the reading direction. */
	public static function arrow( bool $back ): string {
		return $back !== is_rtl() ? '&larr;' : '&rarr;';
	}

	/** An empty state: what this is for, and the one thing to do next. */
	public static function empty_state( string $title, string $text, string $url = '', string $cta = '' ): void {
		echo '<div class="pagapress-empty"><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $text ) . '</p>';
		if ( $url && $cta ) {
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( $cta ) . '</a></p>';
		}
		echo '</div>';
	}
}
