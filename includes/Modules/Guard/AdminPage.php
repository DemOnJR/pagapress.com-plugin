<?php
/**
 * Admin screen "PagaPress → Checkout protection": what was refused, and why.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

use PagaPress\Admin\Shell;
use PagaPress\Admin\ToolStats;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	public static function reason_labels(): array {
		return array(
			'rate'   => __( 'Too many order attempts', 'pagapress' ),
			'locked' => __( 'Locked after failed payments', 'pagapress' ),
			'token'  => __( 'Did not come from a shop page', 'pagapress' ),
			'lock'   => __( 'Lock started', 'pagapress' ),
		);
	}

	public static function where_labels(): array {
		return array(
			'checkout'       => __( 'Checkout', 'pagapress' ),
			'store_api'      => __( 'Checkout block / Store API', 'pagapress' ),
			'pay_page'       => __( 'Pay for order page', 'pagapress' ),
			'payment_method' => __( 'Add payment method', 'pagapress' ),
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$days = ToolStats::days( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
		$r    = ToolStats::local_dates( $days, time(), ToolStats::offset() );
		$log  = Module::read_log();
		$c    = Log::totals( $log, $r['from'], $r['to'] );
		$v    = Log::totals( $log, $r['prev_from'], $r['prev_to'] );

		echo '<div class="pagapress-guard-admin">';
		Shell::range_picker( $days, array( 'page' => 'pagapress-guard' ) );
		Shell::cards(
			array(
				ToolStats::card( __( 'Order attempts refused', 'pagapress' ), number_format_i18n( $c['blocked'] ), $c['blocked'], $v['blocked'], __( 'Requests stopped before an order or a payment was made', 'pagapress' ) ),
				ToolStats::card( __( 'Too many attempts', 'pagapress' ), number_format_i18n( $c['rate'] ), $c['rate'], $v['rate'] ),
				ToolStats::card( __( 'During a lock', 'pagapress' ), number_format_i18n( $c['locked'] ), $c['locked'], $v['locked'] ),
				ToolStats::card( __( 'Not from a shop page', 'pagapress' ), number_format_i18n( $c['token'] ), $c['token'], $v['token'], Settings::get( Module::ID, 'token' ) ? '' : __( 'The strict check is off', 'pagapress' ) ),
				ToolStats::card( __( 'Visitors locked out', 'pagapress' ), number_format_i18n( $c['lock'] ), $c['lock'], $v['lock'], __( 'After repeated failed payments', 'pagapress' ) ),
			),
			__( 'Checkout protection results', 'pagapress' ),
			$days
		);

		echo '<h2>' . esc_html__( 'What is protecting your checkout', 'pagapress' ) . '</h2><ul class="ul-disc">';
		foreach ( self::summary( Settings::module( Module::ID ) ) as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';

		echo '<h2>' . esc_html__( 'Latest refused requests', 'pagapress' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The last 50 events. Visitor addresses are shortened, so they do not identify a person.', 'pagapress' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'When', 'pagapress' ), __( 'What happened', 'pagapress' ), __( 'Where', 'pagapress' ), __( 'Visitor', 'pagapress' ) ) as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $log['recent'] ) {
			echo '<tr><td colspan="4">' . esc_html__( 'Nothing has been refused yet. That is the normal state of a shop that is not under attack.', 'pagapress' ) . '</td></tr>';
		}
		$reasons = self::reason_labels();
		$wheres  = self::where_labels();
		foreach ( $log['recent'] as $row ) {
			if ( ! is_array( $row ) || count( $row ) < 4 ) {
				continue;
			}
			echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $row[0] ) ) . '</td>';
			echo '<td>' . esc_html( $reasons[ $row[1] ] ?? (string) $row[1] ) . '</td>';
			echo '<td>' . esc_html( $wheres[ $row[2] ] ?? (string) $row[2] ) . '</td>';
			echo '<td>' . esc_html( '' !== (string) $row[3] ? (string) $row[3] : '—' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * The active rules in plain words. Pure.
	 *
	 * @param array $o Module settings.
	 * @return string[]
	 */
	public static function summary( array $o ): array {
		$out = array();
		if ( (int) ( $o['attempts_limit'] ?? 0 ) > 0 ) {
			/* translators: 1: number of attempts, 2: number of minutes */
			$out[] = sprintf( __( 'A visitor may try to place %1$d orders in %2$d minutes.', 'pagapress' ), (int) $o['attempts_limit'], (int) ( $o['attempts_minutes'] ?? 10 ) );
		} else {
			$out[] = __( 'The limit on order attempts is off.', 'pagapress' );
		}
		if ( (int) ( $o['fail_limit'] ?? 0 ) > 0 ) {
			/* translators: 1: number of failed payments, 2: minutes they are counted in, 3: lock length in minutes */
			$out[] = sprintf( __( 'After %1$d failed payments in %2$d minutes, the visitor is locked out for %3$d minutes.', 'pagapress' ), (int) $o['fail_limit'], (int) ( $o['fail_minutes'] ?? 30 ), (int) ( $o['lock_minutes'] ?? 60 ) );
		} else {
			$out[] = __( 'The lock after failed payments is off.', 'pagapress' );
		}
		$out[] = ! empty( $o['store_api_limit'] ) ? __( 'WooCommerce\'s Store API rate limiting is on.', 'pagapress' ) : __( 'WooCommerce\'s Store API rate limiting is left as it is (off unless another plugin turns it on).', 'pagapress' );
		$out[] = ! empty( $o['token'] ) ? __( 'Strict check on: order requests must come from a browser that loaded a shop page.', 'pagapress' ) : __( 'Strict check off: order requests are accepted from apps and scripts too, within the limits above.', 'pagapress' );
		$out[] = ! empty( $o['behind_proxy'] ) ? __( 'Visitors are told apart by the address your CDN or proxy forwards.', 'pagapress' ) : __( 'Visitors are told apart by the address that connects to your server.', 'pagapress' );
		return $out;
	}
}
