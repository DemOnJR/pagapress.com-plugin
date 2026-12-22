<?php
/**
 * Commission (referral) state machine + hold-period rules (pure, no WordPress calls).
 *
 *   pending ──(paid + hold over, not flagged)──> approved ──(payout batch)──> paid
 *      │  ^                                       │
 *      │  └──────(admin: unflag / restore)────────┤
 *      ├──(fraud check / admin)──> flagged ──(admin only)──> approved
 *      ├──(full refund, cancel, fail)──> void      (approved/flagged too; paid commissions get a clawback instead)
 *      └──(admin)──> rejected
 *
 *   void ──(the failed / cancelled order is paid after all)──> pending or flagged, see Ledger::revive()
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class ReferralStatus {

	const PENDING  = 'pending';
	const FLAGGED  = 'flagged';
	const APPROVED = 'approved';
	const PAID     = 'paid';
	const VOID     = 'void';
	const REJECTED = 'rejected';

	const ACTOR_SYSTEM = 'system';
	const ACTOR_ADMIN  = 'admin';

	/** from => [to => actors allowed]. */
	const TRANSITIONS = array(
		self::PENDING  => array(
			self::APPROVED => array( self::ACTOR_SYSTEM, self::ACTOR_ADMIN ),
			self::FLAGGED  => array( self::ACTOR_SYSTEM, self::ACTOR_ADMIN ),
			self::VOID     => array( self::ACTOR_SYSTEM, self::ACTOR_ADMIN ),
			self::REJECTED => array( self::ACTOR_ADMIN ),
		),
		self::FLAGGED  => array(
			self::APPROVED => array( self::ACTOR_ADMIN ),
			self::PENDING  => array( self::ACTOR_ADMIN ),
			self::VOID     => array( self::ACTOR_SYSTEM, self::ACTOR_ADMIN ),
			self::REJECTED => array( self::ACTOR_ADMIN ),
		),
		self::APPROVED => array(
			self::PAID     => array( self::ACTOR_SYSTEM, self::ACTOR_ADMIN ),
			self::PENDING  => array( self::ACTOR_ADMIN ),
			self::FLAGGED  => array( self::ACTOR_ADMIN ),
			self::VOID     => array( self::ACTOR_SYSTEM, self::ACTOR_ADMIN ),
			self::REJECTED => array( self::ACTOR_ADMIN ),
		),
		self::PAID     => array(),
		self::VOID     => array( self::PENDING => array( self::ACTOR_ADMIN ) ),
		self::REJECTED => array( self::PENDING => array( self::ACTOR_ADMIN ) ),
	);

	public static function all(): array {
		return array_keys( self::TRANSITIONS );
	}

	public static function can( string $from, string $to, string $actor = self::ACTOR_SYSTEM ): bool {
		return isset( self::TRANSITIONS[ $from ][ $to ] ) && in_array( $actor, self::TRANSITIONS[ $from ][ $to ], true );
	}

	/** Unpaid statuses that still carry money owed (or potentially owed) to the affiliate. */
	public static function is_open( string $status ): bool {
		return in_array( $status, array( self::PENDING, self::FLAGGED, self::APPROVED ), true );
	}

	/** Paid commissions are never mutated: reversals become clawback adjustments. */
	public static function needs_clawback( string $status ): bool {
		return self::PAID === $status;
	}

	/**
	 * Hold end timestamp: paid time + hold days (0 days = immediately eligible).
	 */
	public static function hold_until( int $paid_ts, int $hold_days ): int {
		return $paid_ts + max( 0, $hold_days ) * 86400;
	}

	/**
	 * Can the hourly job approve this commission now?
	 *
	 * @param array $ref {status, hold_until_ts (0 = order not paid yet), flags (string|array)}
	 * @param int   $now        Current timestamp.
	 * @param bool  $order_paid Order still in a paid status (processing/completed or filtered list).
	 */
	public static function auto_approvable( array $ref, int $now, bool $order_paid ): bool {
		if ( self::PENDING !== ( $ref['status'] ?? '' ) ) {
			return false;
		}
		$flags = $ref['flags'] ?? array();
		if ( is_string( $flags ) ) {
			$flags = array_filter( array_map( 'trim', explode( ',', $flags ) ) );
		}
		if ( ! empty( $flags ) ) {
			return false; // Flagged commissions never auto-approve.
		}
		$until = (int) ( $ref['hold_until_ts'] ?? 0 );
		return $order_paid && $until > 0 && $until <= $now;
	}

	/**
	 * Target status when the order changes status.
	 *
	 * @return string|null New referral status, 'clawback' for paid commissions, or null for no change.
	 */
	public static function on_order_status( string $referral_status, string $order_status ): ?string {
		if ( in_array( $order_status, array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			if ( self::needs_clawback( $referral_status ) ) {
				return 'clawback';
			}
			return self::is_open( $referral_status ) ? self::VOID : null;
		}
		return null;
	}

	public static function labels(): array {
		return array(
			self::PENDING  => __( 'Pending', 'pagapress' ),
			self::FLAGGED  => __( 'Flagged', 'pagapress' ),
			self::APPROVED => __( 'Approved', 'pagapress' ),
			self::PAID     => __( 'Paid', 'pagapress' ),
			self::VOID     => __( 'Void', 'pagapress' ),
			self::REJECTED => __( 'Rejected', 'pagapress' ),
		);
	}
}
