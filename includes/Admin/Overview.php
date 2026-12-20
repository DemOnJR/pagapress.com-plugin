<?php
/**
 * PagaPress → Overview: the home page. A setup checklist, the figures that matter (from Analytics when it is on),
 * alerts that need the merchant, and a card per tool linking to its page.
 *
 * Modules add to it through filters, so the page never depends on a module's internals:
 * - `pagapress_overview_cards`     [label, value, note] number cards (Analytics adds revenue and conversion).
 * - `pagapress_overview_checklist` [id, label, done, url] setup steps.
 * - `pagapress_overview_alerts`    [level 'warning'|'error', message, url?] things to fix.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Overview {

	const DISMISS_META = 'pagapress_hide_checklist';

	/**
	 * Built-in setup steps from settings that exist whether or not a module is on.
	 *
	 * @param array    $settings All saved settings (`pagapress_settings`).
	 * @param string[] $enabled  Enabled module ids.
	 * @param array    $counts   Counts by key (bumps, promotions).
	 */
	public static function checklist( array $settings, array $enabled, array $counts ): array {
		$url   = static function ( string $page, array $args = array() ): string {
			return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
		};
		$on    = static function ( string $id ) use ( $enabled ): bool {
			return in_array( $id, $enabled, true );
		};
		$saved = static function ( string $id ) use ( $settings ): bool {
			return isset( $settings[ $id ] ) && is_array( $settings[ $id ] ) && $settings[ $id ];
		};
		$steps = array();
		if ( $on( 'checkout' ) ) {
			$steps[] = array( 'checkout', __( 'Choose your checkout layout and style', 'pagapress' ), $saved( 'checkout' ), $url( 'pagapress-checkout' ) );
		}
		if ( $on( 'recovery' ) ) {
			$steps[] = array( 'recovery', __( 'Check your cart recovery emails', 'pagapress' ), ! empty( $settings['recovery']['sequence'] ), $url( 'pagapress-recovery', array( 'tab' => 'sequence' ) ) );
		}
		if ( $on( 'bumps' ) ) {
			$steps[] = array( 'bumps', __( 'Create your first order bump', 'pagapress' ), ( $counts['bumps'] ?? 0 ) > 0, $url( 'pagapress-bumps', array( 'action' => 'new' ) ) );
		}
		if ( $on( 'sidecart' ) ) {
			$tier = false;
			for ( $i = 1; $i <= 5; $i++ ) {
				$tier = $tier || (float) ( $settings['sidecart'][ 'tier' . $i . '_amount' ] ?? 0 ) > 0;
			}
			$steps[] = array( 'rewards', __( 'Set a free-shipping or discount goal in the side cart', 'pagapress' ), $tier, $url( 'pagapress-checkout', array( 'tab' => 'sidecart' ) ) );
		}
		if ( $on( 'promotions' ) ) {
			$steps[] = array( 'promotions', __( 'Create an automatic discount', 'pagapress' ), ( $counts['promotions'] ?? 0 ) > 0, $url( 'pagapress-promotions' ) );
		}
		return $steps;
	}

	public static function render( array $pages, array $enabled ): void {
		$cards = (array) apply_filters( 'pagapress_overview_cards', array() );
		if ( $cards ) {
			echo '<h2 class="screen-reader-text">' . esc_html__( 'Key figures', 'pagapress' ) . '</h2>';
			Shell::cards( $cards, __( 'Key figures, last 30 days', 'pagapress' ) );
		} elseif ( ! in_array( 'analytics', $enabled, true ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Turn on Reports to see conversion and the revenue each tool adds here.', 'pagapress' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-modules' ) ) . '">' . esc_html__( 'Open Modules', 'pagapress' ) . '</a></p></div>';
		}

		self::render_alerts();
		self::render_checklist( $enabled );
		self::render_tools( $pages, $enabled );
	}

	private static function render_alerts(): void {
		$alerts = (array) apply_filters( 'pagapress_overview_alerts', array() );
		if ( ! $alerts ) {
			return;
		}
		echo '<section class="pagapress-shell__section" aria-labelledby="pagapress-alerts"><h2 id="pagapress-alerts">' . esc_html__( 'Needs your attention', 'pagapress' ) . '</h2>';
		foreach ( $alerts as $a ) {
			$level = 'error' === ( $a[0] ?? '' ) ? 'error' : 'warning';
			echo '<div class="notice notice-' . esc_attr( $level ) . ' inline"><p>' . esc_html( (string) ( $a[1] ?? '' ) );
			if ( ! empty( $a[2] ) ) {
				echo ' <a href="' . esc_url( (string) $a[2] ) . '">' . esc_html__( 'Fix it', 'pagapress' ) . '</a>';
			}
			echo '</p></div>';
		}
		echo '</section>';
	}

	private static function render_checklist( array $enabled ): void {
		if ( get_user_meta( get_current_user_id(), self::DISMISS_META, true ) ) {
			return;
		}
		$counts = array(
			'bumps'      => in_array( 'bumps', $enabled, true ) && class_exists( '\PagaPress\Modules\Bumps\Repository' ) ? count( \PagaPress\Modules\Bumps\Repository::all() ) : 0,
			'promotions' => in_array( 'promotions', $enabled, true ) && class_exists( '\PagaPress\Modules\Promotions\Repository' ) ? count( \PagaPress\Modules\Promotions\Repository::all() ) : 0,
		);
		$steps = (array) apply_filters( 'pagapress_overview_checklist', self::checklist( Settings::all(), $enabled, $counts ) );
		if ( ! $steps ) {
			return;
		}
		$done = count( array_filter( array_column( $steps, 2 ) ) );
		if ( $done === count( $steps ) ) {
			return;
		}
		echo '<section class="pagapress-checklist" aria-labelledby="pagapress-checklist-title">';
		/* translators: 1: steps done, 2: total steps */
		echo '<h2 id="pagapress-checklist-title">' . esc_html( sprintf( __( 'Finish setting up: %1$d of %2$d done', 'pagapress' ), $done, count( $steps ) ) ) . '</h2>';
		echo '<progress max="' . (int) count( $steps ) . '" value="' . (int) $done . '" aria-labelledby="pagapress-checklist-title"></progress><ul>';
		foreach ( $steps as $s ) {
			$is_done = ! empty( $s[2] );
			echo '<li class="' . ( $is_done ? 'is-done' : '' ) . '"><span class="dashicons ' . ( $is_done ? 'dashicons-yes-alt' : 'dashicons-marker' ) . '" aria-hidden="true"></span> ';
			echo $is_done ? '<span>' . esc_html( (string) $s[1] ) . '</span> <span class="screen-reader-text">' . esc_html__( '(done)', 'pagapress' ) . '</span>' : '<a href="' . esc_url( (string) $s[3] ) . '">' . esc_html( (string) $s[1] ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</li>';
		}
		echo '</ul>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="pagapress_hide_checklist" />';
		wp_nonce_field( 'pagapress_hide_checklist' );
		echo '<button type="submit" class="button-link">' . esc_html__( 'Hide this checklist', 'pagapress' ) . '</button></form>';
		echo '</section>';
	}

	public static function hide_checklist(): void {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ), 403 );
		}
		check_admin_referer( 'pagapress_hide_checklist' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=pagapress' ) );
		exit;
	}

	private static function render_tools( array $pages, array $enabled ): void {
		$groups = Hub::groups();
		echo '<section aria-labelledby="pagapress-tools"><h2 id="pagapress-tools">' . esc_html__( 'Your tools', 'pagapress' ) . '</h2><ul class="pagapress-tools">';
		foreach ( $pages as $page ) {
			if ( in_array( $page['id'], array( 'overview', 'modules' ), true ) ) {
				continue;
			}
			$first = $page['tabs'][0];
			echo '<li class="pagapress-tool"><a href="' . esc_url( Shell::tab_url( $first ) ) . '">';
			echo '<span class="pagapress-tool__group">' . esc_html( $groups[ $page['group'] ] ?? '' ) . '</span>';
			echo '<strong class="pagapress-tool__title">' . esc_html( $page['title'] ) . '</strong>';
			echo '<span class="pagapress-tool__desc">' . esc_html( $page['description'] ) . '</span></a></li>';
		}
		echo '</ul>';
		$off = count( \PagaPress\Plugin::instance()->modules() ) - count( $enabled );
		if ( $off > 0 ) {
			/* translators: %d: number of modules switched off */
			echo '<p>' . esc_html( sprintf( _n( '%d tool is turned off.', '%d tools are turned off.', $off, 'pagapress' ), $off ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-modules' ) ) . '">' . esc_html__( 'Turn tools on or off', 'pagapress' ) . '</a></p>';
		}
		echo '</section>';
	}
}
