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
			$steps[] = array( 'checkout', __( 'Choose your checkout layout and style', 'paga' ), $saved( 'checkout' ), $url( 'pagapress-checkout' ) );
		}
		if ( $on( 'recovery' ) ) {
			$steps[] = array( 'recovery', __( 'Check your cart recovery emails', 'paga' ), ! empty( $settings['recovery']['sequence'] ), $url( 'pagapress-recovery', array( 'tab' => 'sequence' ) ) );
		}
		if ( $on( 'bumps' ) ) {
			$steps[] = array( 'bumps', __( 'Create your first order bump', 'paga' ), ( $counts['bumps'] ?? 0 ) > 0, $url( 'pagapress-bumps', array( 'tab' => 'bumps', 'action' => 'new' ) ) );
		}
		if ( $on( 'sidecart' ) ) {
			$tier = false;
			for ( $i = 1; $i <= 5; $i++ ) {
				$tier = $tier || (float) ( $settings['sidecart'][ 'tier' . $i . '_amount' ] ?? 0 ) > 0 || 'zone_free_shipping' === ( $settings['sidecart'][ 'tier' . $i . '_type' ] ?? '' );
			}
			$steps[] = array( 'rewards', __( 'Set a free-shipping or discount goal in the side cart', 'paga' ), $tier, $url( 'pagapress-checkout', array( 'tab' => 'sidecart' ) ) );
		}
		if ( $on( 'promotions' ) ) {
			$steps[] = array( 'promotions', __( 'Create an automatic discount', 'paga' ), ( $counts['promotions'] ?? 0 ) > 0, $url( 'pagapress-promotions' ) );
		}
		return $steps;
	}

	public static function render( array $pages, array $enabled ): void {
		$cards = (array) apply_filters( 'pagapress_overview_cards', array() );
		if ( $cards ) {
			echo '<h2 class="screen-reader-text">' . esc_html__( 'Key figures', 'paga' ) . '</h2>';
			Shell::cards( $cards, __( 'Key figures, last 30 days', 'paga' ) );
		} elseif ( ! in_array( 'analytics', $enabled, true ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Turn on Reports to see conversion and the revenue each tool adds here.', 'paga' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-modules' ) ) . '">' . esc_html__( 'Open Modules', 'paga' ) . '</a></p></div>';
		}

		self::render_alerts( $enabled );
		self::render_revenue( $enabled );
		self::render_checklist( $enabled );
		self::render_tools( $pages, $enabled );

		echo '<p class="pagapress-support">' . esc_html__( 'Paga is free and open source, with every feature included.', 'paga' )
			. ' <a href="https://pagapress.com/docs/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'paga' ) . '</a> · '
			. '<a href="' . esc_url( PAGAPRESS_SUPPORT_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support / Donate', 'paga' ) . '</a></p>';
	}

	/**
	 * Alerts PagaPress raises itself: tools switched on that cannot work with the checkout in use.
	 *
	 * @param array    $support  Module id => block support ('full'|'partial'|'none').
	 * @param array    $titles   Module id => title.
	 * @param string[] $enabled  Enabled module ids.
	 * @param bool     $block    Whether the checkout page uses the Checkout block.
	 */
	public static function core_alerts( array $support, array $titles, array $enabled, bool $block ): array {
		$out = array();
		if ( ! $block ) {
			return $out;
		}
		foreach ( $enabled as $id ) {
			if ( 'none' === ( $support[ $id ] ?? '' ) ) {
				/* translators: %s: tool name */
				$out[] = array( 'warning', sprintf( __( '%s only works with the classic checkout, and your checkout page uses the Checkout block, so shoppers do not see it.', 'paga' ), $titles[ $id ] ?? $id ), admin_url( 'admin.php?page=pagapress-modules' ) );
			}
		}
		return $out;
	}

	private static function render_alerts( array $enabled ): void {
		$support = array();
		$titles  = array();
		foreach ( \PagaPress\Plugin::instance()->modules() as $id => $module ) {
			$support[ $id ] = $module->block_support();
			$titles[ $id ]  = $module->title();
		}
		$alerts = self::core_alerts( $support, $titles, $enabled, \PagaPress\Context::is_block_checkout() );
		$currency = \PagaPress\Modules\Promotions\CurrencySwitchers::problem();
		if ( '' !== $currency ) {
			$alerts[] = array( 'warning', $currency );
		}
		$alerts = (array) apply_filters( 'pagapress_overview_alerts', $alerts );
		if ( ! $alerts ) {
			return;
		}
		echo '<section class="pagapress-shell__section" aria-labelledby="pagapress-alerts"><h2 id="pagapress-alerts">' . esc_html__( 'Needs your attention', 'paga' ) . '</h2>';
		foreach ( $alerts as $a ) {
			$level = 'error' === ( $a[0] ?? '' ) ? 'error' : 'warning';
			echo '<div class="notice notice-' . esc_attr( $level ) . ' inline"><p>' . esc_html( (string) ( $a[1] ?? '' ) );
			if ( ! empty( $a[2] ) ) {
				echo ' <a href="' . esc_url( (string) $a[2] ) . '">' . esc_html__( 'Fix it', 'paga' ) . '</a>';
			}
			echo '</p></div>';
		}
		echo '</section>';
	}

	/** What each tool brought in over the last 30 days, from Reports. */
	private static function render_revenue( array $enabled ): void {
		if ( ! ToolStats::available() ) {
			return;
		}
		$p    = ToolStats::period( ToolStats::OVERVIEW_EVENTS, 30 );
		$rows = ToolStats::revenue_by_tool( $p['cur'], $enabled );
		if ( ! $rows ) {
			return;
		}
		$kinds = array(
			'added'      => __( 'Added', 'paga' ),
			'influenced' => __( 'Influenced', 'paga' ),
			'cost'       => __( 'Cost', 'paga' ),
		);
		$both  = ToolStats::overlap( $p['range']['from'], $p['range']['to'] );
		$added = ToolStats::added( $rows, $both );
		$tools = array_column( $rows, 'key' );
		echo '<section class="pagapress-shell__section" aria-labelledby="pagapress-by-tool"><h2 id="pagapress-by-tool">' . esc_html__( 'What each tool did, last 30 days', 'paga' ) . '</h2>';
		echo '<table class="widefat striped pagapress-revenue-table"><thead><tr><th scope="col">' . esc_html__( 'Tool', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Type', 'paga' ) . '</th><th scope="col" class="num">' . esc_html__( 'Orders', 'paga' ) . '</th><th scope="col" class="num">' . esc_html__( 'Amount', 'paga' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$url = add_query_arg( array_merge( array( 'page' => $r['page'] ), $r['args'] ), admin_url( 'admin.php' ) );
			echo '<tr><th scope="row"><a href="' . esc_url( $url ) . '">' . esc_html( $r['label'] ) . '</a></th><td>' . esc_html( $kinds[ $r['kind'] ] ) . '</td><td class="num">' . esc_html( number_format_i18n( $r['orders'] ) ) . '</td><td class="num">' . esc_html( ( 'cost' === $r['kind'] && $r['value'] > 0 ? '−' : '' ) . ToolStats::money( $r['value'] ) ) . '</td></tr>';
		}
		if ( $both > 0 && in_array( 'bumps', $tools, true ) && in_array( 'recovery', $tools, true ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Order bumps inside recovered carts', 'paga' ) . '</th><td>' . esc_html__( 'Counted once', 'paga' ) . '</td><td class="num"></td><td class="num">' . esc_html( '−' . ToolStats::money( $both ) ) . '</td></tr>';
		}
		echo '</tbody><tfoot><tr><th scope="row" colspan="3">' . esc_html__( 'Added by Paga', 'paga' ) . '</th><th class="num">' . esc_html( ToolStats::money( $added ) ) . '</th></tr></tfoot></table>';
		echo '<p class="description">' . esc_html__( 'Added: revenue that exists because of the tool (bump lines, paid after-purchase orders, recovered orders). Influenced: whole orders where the tool played a part, so they overlap with other rows and are not added up. Cost: discounts you gave. Only paid orders count, minus refunds.', 'paga' ) . '</p></section>';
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
		echo '<h2 id="pagapress-checklist-title">' . esc_html( sprintf( __( 'Finish setting up: %1$d of %2$d done', 'paga' ), $done, count( $steps ) ) ) . '</h2>';
		echo '<progress max="' . (int) count( $steps ) . '" value="' . (int) $done . '" aria-labelledby="pagapress-checklist-title"></progress><ul>';
		foreach ( $steps as $s ) {
			$is_done = ! empty( $s[2] );
			echo '<li class="' . ( $is_done ? 'is-done' : '' ) . '"><span class="dashicons ' . ( $is_done ? 'dashicons-yes-alt' : 'dashicons-marker' ) . '" aria-hidden="true"></span> ';
			echo $is_done ? '<span>' . esc_html( (string) $s[1] ) . '</span> <span class="screen-reader-text">' . esc_html__( '(done)', 'paga' ) . '</span>' : '<a href="' . esc_url( (string) $s[3] ) . '">' . esc_html( (string) $s[1] ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</li>';
		}
		echo '</ul>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="pagapress_hide_checklist" />';
		wp_nonce_field( 'pagapress_hide_checklist' );
		echo '<button type="submit" class="button-link">' . esc_html__( 'Hide this checklist', 'paga' ) . '</button></form>';
		echo '</section>';
	}

	public static function hide_checklist(): void {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ), 403 );
		}
		check_admin_referer( 'pagapress_hide_checklist' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=pagapress' ) );
		exit;
	}

	private static function render_tools( array $pages, array $enabled ): void {
		$groups = Hub::groups();
		echo '<section aria-labelledby="pagapress-tools"><h2 id="pagapress-tools">' . esc_html__( 'Your tools', 'paga' ) . '</h2><ul class="pagapress-tools">';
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
			echo '<p>' . esc_html( sprintf( _n( '%d tool is turned off.', '%d tools are turned off.', $off, 'paga' ), $off ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-modules' ) ) . '">' . esc_html__( 'Turn tools on or off', 'paga' ) . '</a></p>';
		}
		echo '</section>';
	}
}
