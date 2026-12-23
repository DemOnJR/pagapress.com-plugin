<?php
/**
 * The confirmation the law asks for (what was sent, and when), and the email to the shop.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Withdrawal;

defined( 'ABSPATH' ) || exit;

final class Mail {

	/** Date and time with the time zone, such as "24 December 2026 14:03:11 CET". */
	public static function when( array $r ): string {
		return wp_date( get_option( 'date_format' ) . ' H:i:s T', $r['time'] );
	}

	/** The withdrawal in words: [ [ label, text ], … ]. */
	public static function rows( array $r ): array {
		$rows = array(
			array( __( 'Received', 'paga' ), self::when( $r ) ),
			array( __( 'Order', 'paga' ), $r['order_text'] ),
			array( __( 'Name', 'paga' ), $r['name'] ),
			array( __( 'Email', 'paga' ), $r['email'] ),
			array( __( 'Withdrawn from', 'paga' ), $r['items'] ? implode( "\n", $r['items'] ) : ( '' === $r['note'] ? __( 'The whole order', 'paga' ) : $r['note'] ) ),
		);
		if ( $r['items'] && '' !== $r['note'] ) {
			$rows[] = array( __( 'Note', 'paga' ), $r['note'] );
		}
		return $rows;
	}

	private static function table( array $r ): string {
		$html = '<table class="td" cellspacing="0" cellpadding="6" border="1" style="width:100%;margin-bottom:24px;">';
		foreach ( self::rows( $r ) as $row ) {
			$html .= '<tr><th class="td" scope="row" style="text-align:' . ( is_rtl() ? 'right' : 'left' ) . ';">' . esc_html( $row[0] ) . '</th><td class="td">' . nl2br( esc_html( $row[1] ) ) . '</td></tr>';
		}
		return $html . '</table>';
	}

	/** To the customer. */
	public static function confirm( array $r ): bool {
		/* translators: %s: order number */
		$subject = sprintf( __( 'We received your withdrawal from order %s', 'paga' ), $r['order_text'] );
		$body    = '<p>' . esc_html__( 'You told us that you withdraw from this contract. This email confirms what you sent and when we received it. Please keep it.', 'paga' ) . '</p>' . self::table( $r ) . '<p>' . esc_html__( 'We will contact you about what happens next.', 'paga' ) . '</p>';
		$sent    = (bool) WC()->mailer()->send( $r['email'], $subject, WC()->mailer()->wrap_message( __( 'Your withdrawal', 'paga' ), $body ) );
		Requests::update( $r['id'], array( 'mailed' => (int) $sent ) );
		return $sent;
	}

	/** To the shop. */
	public static function tell_shop( array $r ): void {
		$settings = (array) get_option( 'woocommerce_new_order_settings', array() );
		$to       = ! empty( $settings['recipient'] ) ? (string) $settings['recipient'] : (string) get_option( 'admin_email' );
		/* translators: %s: order number */
		$subject = sprintf( __( 'A customer withdraws from order %s', 'paga' ), $r['order_text'] );
		$url     = admin_url( 'admin.php?page=' . Module::SLUG );
		$body    = self::table( $r ) . ( $r['order_id'] ? '' : '<p>' . esc_html__( 'Paga found no order with this number and email address. Please look it up.', 'paga' ) . '</p>' )
			. '<p>' . esc_html__( 'The customer already got a confirmation. The order and the payment were not changed: that is up to you.', 'paga' ) . '</p><p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the list of withdrawals', 'paga' ) . '</a></p>';
		/**
		 * Who is told about a withdrawal.
		 *
		 * @param string $to Email address(es), separated by commas.
		 * @param array  $r  The withdrawal.
		 */
		WC()->mailer()->send( (string) apply_filters( 'pagapress_withdrawal_recipient', $to, $r ), $subject, WC()->mailer()->wrap_message( $subject, $body ), "Content-Type: text/html\r\nReply-To: " . $r['email'] . "\r\n" );
	}
}
