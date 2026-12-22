<?php
/**
 * One email to the shop's admin when many requests were refused in a day.
 *
 * Refusing must stay quick, so the email is queued and sent by the background job.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

defined( 'ABSPATH' ) || exit;

final class Alert {

	const HOOK = 'pagapress_guard_alert';

	/** The day the last email was queued: at most one a day. */
	const OPTION = 'pagapress_guard_mailed';

	/** Refused requests in a day from which the owner hears about it (the Overview warns at the same number). */
	const THRESHOLD = 20;

	/** Is it time to write? Pure. */
	public static function due( int $refused_today, string $today, string $last ): bool {
		return $refused_today >= self::THRESHOLD && $today !== $last;
	}

	public static function queue( int $refused_today ): void {
		$today = wp_date( 'Y-m-d' );
		if ( ! self::due( $refused_today, $today, (string) get_option( self::OPTION, '' ) ) ) {
			return;
		}
		update_option( self::OPTION, $today, false );
		$id = function_exists( 'as_enqueue_async_action' ) ? as_enqueue_async_action( self::HOOK, array( $refused_today ), 'pagapress' ) : 0;
		if ( ! $id ) {
			wp_schedule_single_event( time(), self::HOOK, array( $refused_today ) );
		}
	}

	/**
	 * Paragraphs of the email. Pure apart from translation.
	 *
	 * @param int  $count  Refused requests.
	 * @param bool $strict Whether the strict check is on already.
	 * @return string[] what happened, that nothing is needed, then the two things to try.
	 */
	public static function lines( int $count, bool $strict ): array {
		return array(
			/* translators: %d: number of refused order attempts */
			sprintf( __( 'Today Paga refused %d or more order attempts on your shop. This often means a bot is trying stolen cards.', 'paga' ), $count ),
			__( 'You do not need to do anything: the attempts were stopped before an order or a payment was made.', 'paga' ),
			__( 'If a real customer says they cannot order, find them under "Latest refused requests" and press "Let this visitor in".', 'paga' ),
			$strict
				? __( 'If it goes on, allow fewer order attempts per visitor in the protection settings.', 'paga' )
				: __( 'If it goes on, open "Bots and other apps" in the protection settings and switch on "Only accept orders from a browser that opened a shop page".', 'paga' ),
		);
	}

	/**
	 * Background job.
	 *
	 * @param mixed $count  Refused requests when the email was queued.
	 * @param bool  $strict Whether the strict check is on.
	 */
	public static function send( $count, bool $strict ): void {
		$to = (string) get_option( 'admin_email' );
		if ( ! is_email( $to ) || ! function_exists( 'WC' ) ) {
			return;
		}
		$log      = Module::read_log();
		$today    = wp_date( 'Y-m-d' );
		$count    = max( (int) $count, Log::totals( $log, $today, $today )['blocked'] );
		$switched = function_exists( 'switch_to_locale' ) && switch_to_locale( get_locale() );
		$lines    = self::lines( $count, $strict );
		$body     = '<p>' . esc_html( $lines[0] ) . '</p><p>' . esc_html( $lines[1] ) . '</p><ul><li>' . esc_html( $lines[2] ) . '</li><li>' . esc_html( $lines[3] ) . '</li></ul>'
			. '<p><a href="' . esc_url( admin_url( 'admin.php?page=pagapress-guard' ) ) . '">' . esc_html__( 'Open Checkout protection', 'paga' ) . '</a></p>';
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Many order attempts were refused today', 'paga' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		$mailer  = WC()->mailer();
		$html    = $mailer->wrap_message( __( 'Checkout protection', 'paga' ), $body );
		if ( class_exists( '\WC_Email' ) ) {
			$html = ( new \WC_Email() )->style_inline( $html );
		}
		$mailer->send( $to, $subject, $html );
		if ( $switched ) {
			restore_previous_locale();
		}
	}
}
