<?php
/**
 * What happened, in plain words: why an order was credited to nobody, what was taken back from a commission, whether a
 * test visit arrived. The decisions are pure, so they are unit tested.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class Explain {

	/** Longest text of "How should we pay you?". */
	const DETAILS_MAX = 500;

	/** Days an application may wait before the status line asks for a look. */
	const WAIT_DAYS = 7;

	/**
	 * Why nobody was credited, as one short code. The most concrete cause wins.
	 *
	 * @param array $f own (bool), coupon_inactive (bool), cookie ('none'|'ok'|'expired'), cookie_inactive (bool),
	 *                 consent_missing (bool), coupon_used (bool).
	 * @return string own | inactive | expired | consent | coupon | none
	 */
	public static function reason( array $f ): string {
		$cookie = (string) ( $f['cookie'] ?? 'none' );
		if ( ! empty( $f['own'] ) ) {
			return 'own';
		}
		if ( ! empty( $f['coupon_inactive'] ) || ( 'ok' === $cookie && ! empty( $f['cookie_inactive'] ) ) ) {
			return 'inactive';
		}
		if ( 'expired' === $cookie ) {
			return 'expired';
		}
		if ( 'none' === $cookie && ! empty( $f['consent_missing'] ) ) {
			return 'consent';
		}
		return ! empty( $f['coupon_used'] ) ? 'coupon' : 'none';
	}

	/** The sentence shown in the order's Affiliate box; '' for a code this version does not know. */
	public static function reason_text( string $code ): string {
		$texts = array(
			'own'      => __( 'This was the affiliate\'s own purchase.', 'paga' ),
			'inactive' => __( 'The affiliate whose link or coupon was used is not active.', 'paga' ),
			'expired'  => __( 'The visit through an affiliate link was too long ago.', 'paga' ),
			'consent'  => __( 'The shopper had not accepted cookies, so a visit through an affiliate link could not be remembered, and no affiliate coupon was used.', 'paga' ),
			'coupon'   => __( 'No affiliate link was used, and the coupon on this order belongs to no affiliate.', 'paga' ),
			'none'     => __( 'No affiliate link or affiliate coupon was used.', 'paga' ),
		);
		return $texts[ $code ] ?? '';
	}

	/** Warning signs of a commission, in plain words. */
	public static function flag_text( string $flag ): string {
		$texts = array(
			Fraud::SELF_USER    => __( 'same customer account as the affiliate', 'paga' ),
			Fraud::SELF_EMAIL   => __( 'same email address as the affiliate', 'paga' ),
			Fraud::SELF_ADDRESS => __( 'same address as the affiliate', 'paga' ),
			Fraud::OWN_COUPON   => __( 'the affiliate used their own coupon', 'paga' ),
			Fraud::NO_VISIT     => __( 'coupon used without a visit through the link', 'paga' ),
			'manual'            => __( 'flagged by the shop', 'paga' ),
		);
		return $texts[ $flag ] ?? $flag;
	}

	/** What an order was credited through. */
	public static function medium_label( string $medium, string $coupon = '' ): string {
		$texts = array(
			'link'    => __( 'Link', 'paga' ),
			'coupon'  => __( 'Coupon', 'paga' ),
			'manual'  => __( 'By hand', 'paga' ),
			'renewal' => __( 'Renewal', 'paga' ),
		);
		return ( $texts[ $medium ] ?? $medium ) . ( '' !== $coupon ? ' ' . strtoupper( $coupon ) : '' );
	}

	/** Ways to pay affiliates; $long says what happens, for the choice. */
	public static function method_label( string $method, bool $long = false ): string {
		$texts = array(
			'paypal'       => $long ? __( 'PayPal (a file for PayPal Payouts)', 'paga' ) : 'PayPal',
			'manual'       => $long ? __( 'Bank transfer or other (a file with the amounts)', 'paga' ) : __( 'Bank transfer or other', 'paga' ),
			'store_credit' => $long ? __( 'Store credit (a coupon, sent at once)', 'paga' ) : __( 'Store credit', 'paga' ),
		);
		return $texts[ $method ] ?? $method;
	}

	/** Status of a payout list. */
	public static function batch_label( string $status ): string {
		$texts = array(
			'draft'      => __( 'New', 'paga' ),
			'processing' => __( 'File downloaded', 'paga' ),
			'partial'    => __( 'Partly paid', 'paga' ),
			'completed'  => __( 'Paid', 'paga' ),
			'failed'     => __( 'Did not go through', 'paga' ),
		);
		return $texts[ $status ] ?? $status;
	}

	/** Status of one payout, for the shop. */
	public static function payout_label( string $status ): string {
		$texts = array(
			'queued'   => __( 'To pay', 'paga' ),
			'sent'     => __( 'To pay', 'paga' ),
			'paid'     => __( 'Paid', 'paga' ),
			'failed'   => __( 'Did not go through', 'paga' ),
			'returned' => __( 'Sent back', 'paga' ),
		);
		return $texts[ $status ] ?? $status;
	}

	/**
	 * Names of the entries in the adjustments ledger.
	 *
	 * @param string $type   Type.
	 * @param float  $amount Its amount: a paid commission that was taken back can also be given back.
	 */
	public static function adjustment_label( string $type, float $amount = 0.0 ): string {
		if ( 'clawback' === $type && $amount > 0 ) {
			$type = 'restore';
		}
		$texts = array(
			'refund'         => __( 'Refund', 'paga' ),
			'partial_refund' => __( 'Partial refund', 'paga' ),
			'void'           => __( 'Order cancelled or failed', 'paga' ),
			'restore'        => __( 'Given back', 'paga' ),
			'clawback'       => __( 'Taken back after payout', 'paga' ),
			'bonus'          => __( 'Bonus', 'paga' ),
			'manual'         => __( 'Correction', 'paga' ),
		);
		return $texts[ $type ] ?? $type;
	}

	/**
	 * What was taken back from one commission, and why.
	 *
	 * @param array[] $adjustments  Ledger rows of the commission: type, amount (negative when taken), payout_id, wc_refund_id.
	 * @param string  $order_status Status of the order now.
	 * @return array{amount: float, why: string, next: float} next: the part that still has to come out of a payout.
	 */
	public static function taken_back( array $adjustments, string $order_status ): array {
		$sum      = 0.0;
		$refunded = false;
		$next     = 0.0;
		foreach ( $adjustments as $a ) {
			$type = (string) ( $a['type'] ?? '' );
			if ( ! in_array( $type, array( 'refund', 'partial_refund', 'void', 'restore', 'clawback' ), true ) ) {
				continue;
			}
			$sum -= (float) ( $a['amount'] ?? 0 );
			if ( ! empty( $a['wc_refund_id'] ) ) {
				$refunded = true;
			}
			if ( 'clawback' === $type && empty( $a['payout_id'] ) ) {
				$next -= (float) ( $a['amount'] ?? 0 );
			}
		}
		$amount = round( $sum, 4 );
		if ( $amount <= 0 ) {
			return array(
				'amount' => 0.0,
				'why'    => '',
				'next'   => 0.0,
			);
		}
		if ( 'cancelled' === $order_status ) {
			$why = __( 'the order was cancelled', 'paga' );
		} elseif ( 'failed' === $order_status ) {
			$why = __( 'the payment failed', 'paga' );
		} elseif ( 'refunded' === $order_status ) {
			$why = __( 'the order was refunded', 'paga' );
		} elseif ( $refunded ) {
			$why = __( 'part of the order was refunded', 'paga' );
		} else {
			$why = __( 'the shop removed this commission', 'paga' );
		}
		return array(
			'amount' => $amount,
			'why'    => $why,
			'next'   => round( $next, 4 ),
		);
	}

	/** State of a commission as its affiliate reads it. A flagged one reads as waiting: the check is the shop's business. */
	public static function state_text( string $status, int $payout_id = 0 ): string {
		if ( ReferralStatus::APPROVED === $status && $payout_id > 0 ) {
			return __( 'Being paid', 'paga' );
		}
		$texts = array(
			ReferralStatus::PENDING  => __( 'Waiting', 'paga' ),
			ReferralStatus::FLAGGED  => __( 'Waiting', 'paga' ),
			ReferralStatus::APPROVED => __( 'Ready to be paid', 'paga' ),
			ReferralStatus::PAID     => __( 'Paid', 'paga' ),
			ReferralStatus::VOID     => __( 'Cancelled', 'paga' ),
			ReferralStatus::REJECTED => __( 'Not approved', 'paga' ),
		);
		return $texts[ $status ] ?? $status;
	}

	/**
	 * Did the test visit arrive?
	 *
	 * @param int|null $age     Seconds since the last visit of this computer through the link; null when there is none.
	 * @param int      $elapsed Seconds since "Test my link" was clicked.
	 * @return string new | earlier | none
	 */
	public static function test_result( ?int $age, int $elapsed ): string {
		if ( null === $age ) {
			return 'none';
		}
		if ( $age <= max( 0, $elapsed ) + 5 ) {
			return 'new';
		}
		// A second visit is not stored for a while, so a recent one still stands for it.
		return $age < Tracking::DEDUPE_SECONDS ? 'earlier' : 'none';
	}

	/** What the affiliate typed, safe to keep: plain text, several lines, at most DETAILS_MAX characters. */
	public static function clean_details( $text ): string {
		$text = is_string( $text ) ? str_replace( array( "\r\n", "\r" ), "\n", $text ) : '';
		return trim( mb_substr( trim( sanitize_textarea_field( $text ) ), 0, self::DETAILS_MAX ) );
	}

	/**
	 * Status of a payout list after some of its payouts were settled.
	 *
	 * @param string[] $statuses Statuses of its payouts.
	 */
	public static function batch_status( array $statuses, string $before = 'draft' ): string {
		$paid = in_array( 'paid', $statuses, true );
		if ( array_intersect( array( 'queued', 'sent' ), $statuses ) ) {
			return $paid ? 'partial' : $before;
		}
		return $paid ? 'completed' : 'failed';
	}
}
