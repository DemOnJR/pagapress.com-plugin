<?php
/**
 * Admin screen "Paga → Checkout protection": what was refused and why, and who is blocked.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

use PagaPress\Admin\Shell;
use PagaPress\Admin\Status;
use PagaPress\Admin\ToolStats;
use PagaPress\Plugin;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	public static function reason_labels(): array {
		return array(
			'rate'   => __( 'Too many order attempts', 'paga' ),
			'locked' => __( 'Locked after failed payments', 'paga' ),
			'token'  => __( 'Did not come from a shop page', 'paga' ),
			'customer' => __( 'Blocked customer', 'paga' ),
			'lock'   => __( 'Lock started', 'paga' ),
		);
	}

	public static function where_labels(): array {
		return array(
			'checkout'       => __( 'Checkout', 'paga' ),
			'store_api'      => __( 'Checkout block and express buttons', 'paga' ),
			'pay_page'       => __( 'Pay for order page', 'paga' ),
			'payment_method' => __( 'Add payment method', 'paga' ),
		);
	}

	/** Whether clearing the visitor's counters lets them order again: not for the strict check or a blocked customer. */
	public static function can_let_in( array $row ): bool {
		return isset( $row[1], $row[4] ) && in_array( $row[1], array( 'rate', 'locked', 'lock' ), true ) && 1 === preg_match( '/^[a-f0-9]{32}$/', (string) $row[4] );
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
		self::notice();
		$module = Plugin::instance()->module( Module::ID );
		if ( $module instanceof Module ) {
			list( $state, $text, $label ) = $module->protection();
			Status::line( $state, $text, admin_url( 'admin.php?page=pagapress-guard&tab=settings' ), __( 'Settings', 'paga' ), $label );
		}
		Shell::range_picker( $days, array( 'page' => 'pagapress-guard' ) );

		$parts = array();
		foreach ( array( 'rate', 'locked', 'token', 'customer' ) as $reason ) {
			if ( $c[ $reason ] > 0 ) {
				$parts[] = self::reason_labels()[ $reason ] . ': ' . number_format_i18n( $c[ $reason ] );
			}
		}
		Shell::cards(
			array(
				ToolStats::card( __( 'Order attempts refused', 'paga' ), number_format_i18n( $c['blocked'] ), $c['blocked'], $v['blocked'], implode( ' · ', $parts ) ),
				ToolStats::card( __( 'Visitors locked out', 'paga' ), number_format_i18n( $c['lock'] ), $c['lock'], $v['lock'], __( 'After repeated failed payments', 'paga' ) ),
			),
			__( 'Checkout protection results', 'paga' ),
			$days
		);
		echo '<p class="description">' . esc_html__( '"Refused" means the order was stopped before it was made and before any payment.', 'paga' ) . '</p>';

		echo '<details class="pagapress-fold"><summary><h2 class="pagapress-fold__title">' . esc_html__( 'The rules in use now', 'paga' ) . '</h2></summary><ul class="ul-disc">';
		foreach ( self::summary( Settings::module( Module::ID ) ) as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul></details>';

		self::log_table( $log );
		self::blocked_list();
		echo '</div>';
	}

	/** After "Let this visitor in" and "Remove". */
	private static function notice(): void {
		$done = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice after redirect.
		$text = 'let_in' === $done ? __( 'This visitor can order again.', 'paga' ) : ( 'removed' === $done ? __( 'Removed. This customer can order again.', 'paga' ) : '' );
		if ( '' !== $text ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	private static function head( array $columns ): void {
		echo '<table class="widefat striped pagapress-guard-table"><thead><tr>';
		foreach ( $columns as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	/** One cell; the column name is shown in front of it on phones. */
	private static function cell( string $label, string $html ): void {
		echo '<td data-label="' . esc_attr( $label ) . '">' . $html . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller.
	}

	private static function log_table( array $log ): void {
		echo '<h2>' . esc_html__( 'Latest refused requests', 'paga' ) . '</h2>';
		if ( ! $log['recent'] ) {
			echo '<p>' . esc_html__( 'Nothing has been refused yet. That is the normal state of a shop that is not under attack.', 'paga' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'The last 50. Visitor addresses are shortened, so they do not identify a person.', 'paga' ) . '</p>';
		$cols = array( __( 'When', 'paga' ), __( 'What happened', 'paga' ), __( 'Where', 'paga' ), __( 'Visitor', 'paga' ), __( 'Action', 'paga' ) );
		self::head( $cols );
		$reasons = self::reason_labels();
		$wheres  = self::where_labels();
		foreach ( $log['recent'] as $row ) {
			if ( ! is_array( $row ) || count( $row ) < 4 ) {
				continue;
			}
			echo '<tr>';
			self::cell( $cols[0], esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $row[0] ) ) );
			self::cell( $cols[1], esc_html( $reasons[ $row[1] ] ?? (string) $row[1] ) );
			self::cell( $cols[2], esc_html( $wheres[ $row[2] ] ?? (string) $row[2] ) );
			self::cell( $cols[3], esc_html( '' !== (string) $row[3] ? (string) $row[3] : '—' ) );
			self::cell( $cols[4], self::can_let_in( $row ) ? '<a class="button" href="' . esc_url( OrderBox::url( OrderBox::LET_IN, (string) $row[4] ) ) . '">' . esc_html__( 'Let this visitor in', 'paga' ) . '</a>' : '—' );
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function blocked_list(): void {
		$list = Blocklist::all();
		echo '<h2>' . esc_html__( 'Blocked customers', 'paga' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'To block someone, open one of their orders and press "Block this customer". Some express buttons (Apple Pay, Google Pay, PayPal) come from your payment plugin and may take a payment before Paga sees the email address.', 'paga' ) . '</p>';
		if ( ! $list ) {
			echo '<p>' . esc_html__( 'Nobody is blocked.', 'paga' ) . '</p>';
			return;
		}
		$cols = array( __( 'Email', 'paga' ), __( 'Phone', 'paga' ), __( 'Order', 'paga' ), __( 'Date', 'paga' ), __( 'Action', 'paga' ) );
		self::head( $cols );
		foreach ( $list as $e ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) ( $e['order'] ?? 0 ) ) : null;
			echo '<tr>';
			self::cell( $cols[0], esc_html( (string) ( $e['email'] ?? '' ) ?: '—' ) );
			self::cell( $cols[1], '<bdi>' . esc_html( (string) ( $e['phone'] ?? '' ) ?: '—' ) . '</bdi>' );
			self::cell( $cols[2], $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '—' );
			self::cell( $cols[3], esc_html( wp_date( get_option( 'date_format' ), (int) ( $e['time'] ?? 0 ) ) ) );
			self::cell( $cols[4], '<a class="button" href="' . esc_url( OrderBox::url( OrderBox::REMOVE, (string) ( $e['id'] ?? '' ) ) ) . '">' . esc_html__( 'Remove', 'paga' ) . '</a>' );
			echo '</tr>';
		}
		echo '</tbody></table>';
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
			$out[] = sprintf( __( 'A visitor may try to place %1$d orders in %2$d minutes.', 'paga' ), (int) $o['attempts_limit'], (int) ( $o['attempts_minutes'] ?? 10 ) );
		} else {
			$out[] = __( 'The limit on order attempts is off.', 'paga' );
		}
		if ( (int) ( $o['fail_limit'] ?? 0 ) > 0 ) {
			/* translators: 1: number of failed payments, 2: minutes they are counted in, 3: lock length in minutes */
			$out[] = sprintf( __( 'After %1$d failed payments in %2$d minutes, the visitor is locked out for %3$d minutes.', 'paga' ), (int) $o['fail_limit'], (int) ( $o['fail_minutes'] ?? 30 ), (int) ( $o['lock_minutes'] ?? 60 ) );
		} else {
			$out[] = __( 'The lock after failed payments is off.', 'paga' );
		}
		$out[] = ! empty( $o['store_api_limit'] ) ? __( 'WooCommerce\'s speed limit for the cart and checkout is on.', 'paga' ) : __( 'WooCommerce\'s speed limit for the cart and checkout is left as it is.', 'paga' );
		$out[] = ! empty( $o['token'] ) ? __( 'Strict check on: order requests must come from a browser that loaded a shop page.', 'paga' ) : __( 'Strict check off: order requests are accepted from apps and scripts too, within the limits above.', 'paga' );
		$out[] = ! empty( $o['behind_proxy'] ) ? __( 'Visitors are told apart by the address your CDN or proxy forwards.', 'paga' ) : __( 'Visitors are told apart by the address that connects to your server.', 'paga' );
		return $out;
	}
}
