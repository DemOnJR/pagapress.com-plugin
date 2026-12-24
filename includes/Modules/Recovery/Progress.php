<?php
/**
 * Where reminders stand, as sentences: the status line above the settings and each cart's line in the list (pure).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Progress {

	/** A length of time in words, the two largest units: "1 hour 15 minutes", "3 days". */
	public static function duration( int $minutes ): string {
		$minutes = max( 0, $minutes );
		$parts   = array();
		$days    = intdiv( $minutes, 1440 );
		$hours   = intdiv( $minutes % 1440, 60 );
		$rest    = $minutes % 60;
		if ( $days ) {
			/* translators: %d: number of days */
			$parts[] = sprintf( _n( '%d day', '%d days', $days, 'paga' ), $days );
		}
		if ( $hours ) {
			/* translators: %d: number of hours */
			$parts[] = sprintf( _n( '%d hour', '%d hours', $hours, 'paga' ), $hours );
		}
		if ( $rest || ! $parts ) {
			/* translators: %d: number of minutes */
			$parts[] = sprintf( _n( '%d minute', '%d minutes', $rest, 'paga' ), $rest );
		}
		return implode( ' ', array_slice( $parts, 0, 2 ) );
	}

	/**
	 * The status line of the module: one item.
	 *
	 * @param array $state enabled (emails switched on), stale (scheduler late), failed (last message failed),
	 *                     first_minutes (from leaving the cart to the first email).
	 * @param array $urls  health, sequence.
	 * @return array[] For Admin\Status::render().
	 */
	public static function status_items( array $state, array $urls ): array {
		if ( (int) ( $state['enabled'] ?? 0 ) < 1 ) {
			return array( array( 'warning', __( 'Every reminder email is switched off, so nothing is sent.', 'paga' ), (string) ( $urls['sequence'] ?? '' ), __( 'Email sequence', 'paga' ) ) );
		}
		if ( ! empty( $state['stale'] ) ) {
			return array( array( 'warning', __( 'Reminders are waiting: the scheduler that sends them has not run for more than 30 minutes.', 'paga' ), (string) ( $urls['health'] ?? '' ), __( 'Health', 'paga' ) ) );
		}
		if ( ! empty( $state['failed'] ) ) {
			return array( array( 'warning', __( 'The last reminder could not be sent.', 'paga' ), (string) ( $urls['health'] ?? '' ), __( 'See why in Health', 'paga' ) ) );
		}
		/* translators: %s: length of time, e.g. "1 hour 15 minutes" */
		$text = sprintf( __( 'Reminders go out. The first one is sent %s after a cart is left.', 'paga' ), self::duration( (int) ( $state['first_minutes'] ?? 0 ) ) );
		return array( array( 'on', $text, (string) ( $urls['sequence'] ?? '' ), __( 'Email sequence', 'paga' ), __( 'On', 'paga' ) ) );
	}

	/**
	 * The line under a cart's status in the list.
	 *
	 * @param array $cart status, sent, total (emails switched on), next_ts, now, paused, holdout, has_email, skipped (why
	 *                    the whole cart gets none, in words), stopped (meta code), failed (bool).
	 */
	public static function cart_line( array $cart ): string {
		$status = (string) ( $cart['status'] ?? '' );
		$sent   = (int) ( $cart['sent'] ?? 0 );
		$total  = max( $sent, (int) ( $cart['total'] ?? 0 ) );
		/* translators: 1: emails sent, 2: emails in the sequence */
		$of = $total ? sprintf( _n( '%1$d of %2$d email sent', '%1$d of %2$d emails sent', $total, 'paga' ), $sent, $total ) : '';

		if ( Status::ACTIVE === $status ) {
			return empty( $cart['has_email'] ) ? __( 'No email address, so no emails', 'paga' ) : ( $sent ? $of : __( 'Emails start if the cart is left', 'paga' ) );
		}
		if ( Status::BLOCKED === $status ) {
			return (string) ( $cart['skipped'] ?? '' );
		}
		if ( Status::ABANDONED !== $status ) {
			return $sent ? $of : '';
		}
		if ( '' !== (string) ( $cart['skipped'] ?? '' ) ) {
			/* translators: %s: reason */
			return sprintf( __( 'No emails: %s', 'paga' ), (string) $cart['skipped'] );
		}
		if ( ! empty( $cart['holdout'] ) ) {
			return __( 'Control group: gets no emails', 'paga' );
		}
		if ( empty( $cart['has_email'] ) ) {
			return __( 'No email address, so no emails', 'paga' );
		}
		if ( ! $total ) {
			return __( 'All emails are switched off', 'paga' );
		}
		$next = (int) ( $cart['next_ts'] ?? 0 );
		if ( ! empty( $cart['paused'] ) ) {
			/* translators: %s: "1 of 3 emails sent" */
			return sprintf( __( '%s, paused', 'paga' ), $of );
		}
		if ( 'delivery_failed' === ( $cart['stopped'] ?? '' ) ) {
			/* translators: %s: "1 of 3 emails sent" */
			return sprintf( __( '%s, stopped: an email could not be sent', 'paga' ), $of );
		}
		if ( 'newer_cart' === ( $cart['stopped'] ?? '' ) ) {
			/* translators: %s: "1 of 3 emails sent" */
			return sprintf( __( '%s, the rest goes to a newer cart of this shopper', 'paga' ), $of );
		}
		if ( 'too_late' === ( $cart['stopped'] ?? '' ) ) {
			/* translators: %s: "1 of 3 emails sent" */
			return sprintf( __( '%s, stopped: it was too late for the next one', 'paga' ), $of );
		}
		if ( 'cancelled_by_admin' === ( $cart['stopped'] ?? '' ) ) {
			/* translators: %s: "1 of 3 emails sent" */
			return sprintf( __( '%s, cancelled', 'paga' ), $of );
		}
		if ( ! $next ) {
			return $of;
		}
		$wait = (int) ceil( ( $next - (int) ( $cart['now'] ?? 0 ) ) / 60 );
		// The job that sends runs every 5 minutes, so anything closer than that is "soon".
		if ( $wait <= 5 ) {
			/* translators: %s: "1 of 3 emails sent" */
			$line = sprintf( __( '%s, next within minutes', 'paga' ), $of );
		} else {
			// Round to what a reader needs: whole hours after the first hour and a half, whole days after two.
			if ( $wait >= 2880 ) {
				$wait = 1440 * (int) round( $wait / 1440 );
			} elseif ( $wait >= 90 ) {
				$wait = 60 * (int) round( $wait / 60 );
			}
			/* translators: 1: "1 of 3 emails sent", 2: length of time */
			$line = sprintf( __( '%1$s, next in %2$s', 'paga' ), $of, self::duration( $wait ) );
		}
		if ( ! empty( $cart['failed'] ) ) {
			/* translators: %s: "0 of 3 emails sent, next in 15 minutes" */
			return sprintf( __( 'Could not send. %s', 'paga' ), $line );
		}
		return $line;
	}

	/** Why a cart was blocked by the spam protection, in words. */
	public static function blocked_label( string $reason ): string {
		$labels = array(
			BotShield::REASON_BLOCKED_EMAIL   => __( 'Address on your blocked list', 'paga' ),
			BotShield::REASON_BLOCKED_DOMAIN  => __( 'Domain on your blocked list', 'paga' ),
			BotShield::REASON_DISPOSABLE      => __( 'Throw-away email address', 'paga' ),
			BotShield::REASON_CRAWLER_EMAIL   => __( 'Test address of a crawler', 'paga' ),
			BotShield::REASON_BLOCKED_COUNTRY => __( 'Country on your blocked list', 'paga' ),
		);
		return $labels[ $reason ] ?? __( 'Looked like a bot', 'paga' );
	}

	/** A message's state in words. */
	public static function message_label( string $status ): string {
		$labels = array(
			'scheduled' => __( 'Waiting', 'paga' ),
			'sent'      => __( 'Sent', 'paga' ),
			'clicked'   => __( 'Clicked', 'paga' ),
			'opened'    => __( 'Opened', 'paga' ),
			'failed'    => __( 'Could not be sent', 'paga' ),
			'skipped'   => __( 'Not sent', 'paga' ),
		);
		return $labels[ $status ] ?? $status;
	}
}
