<?php
/**
 * Cart status state machine (pure, no WordPress calls).
 *
 *   anonymous ──(email)──> active ──(inactive N min)──> abandoned ──(link click + order)──> recovered
 *        │                   │  ^                          │  │
 *        │                   │  └────(new cart activity)───┘  ├──(order without click)──> converted
 *        │                   └──(order)──> converted / recovered (if re-activated by a link click)          ├──(sequence over + N days)──> lost
 *        └──> blocked (bot shield, any non-terminal state)    └──(unsubscribe)──> unsubscribed
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Status {

	const ACTIVE       = 'active';
	const ABANDONED    = 'abandoned';
	const CONVERTED    = 'converted';
	const RECOVERED    = 'recovered';
	const LOST         = 'lost';
	const UNSUBSCRIBED = 'unsubscribed';
	const ANONYMOUS    = 'anonymous';
	const BLOCKED      = 'blocked';

	/** Allowed transitions: from => [to, ...]. */
	const TRANSITIONS = array(
		self::ANONYMOUS    => array( self::ACTIVE, self::CONVERTED, self::BLOCKED ),
		self::ACTIVE       => array( self::ABANDONED, self::CONVERTED, self::RECOVERED, self::BLOCKED, self::UNSUBSCRIBED ),
		self::ABANDONED    => array( self::ACTIVE, self::RECOVERED, self::CONVERTED, self::LOST, self::UNSUBSCRIBED, self::BLOCKED ),
		self::LOST         => array( self::RECOVERED, self::CONVERTED, self::UNSUBSCRIBED ),
		self::UNSUBSCRIBED => array( self::CONVERTED ),
		self::CONVERTED    => array(),
		self::RECOVERED    => array(),
		self::BLOCKED      => array(),
	);

	/** @return string[] */
	public static function all(): array {
		return array_keys( self::TRANSITIONS );
	}

	public static function is_valid( string $status ): bool {
		return isset( self::TRANSITIONS[ $status ] );
	}

	public static function can( string $from, string $to ): bool {
		return isset( self::TRANSITIONS[ $from ] ) && in_array( $to, self::TRANSITIONS[ $from ], true );
	}

	/** Terminal: the cart row will never change again; new shopping creates a new row. */
	public static function is_terminal( string $status ): bool {
		return in_array( $status, array( self::CONVERTED, self::RECOVERED, self::BLOCKED ), true );
	}

	/** Open: still tracking the shopper's cart (capture may update it). */
	public static function is_open( string $status ): bool {
		return in_array( $status, array( self::ANONYMOUS, self::ACTIVE, self::ABANDONED, self::LOST ), true );
	}

	/** Only abandoned carts receive messages. */
	public static function is_sendable( string $status ): bool {
		return self::ABANDONED === $status;
	}

	/** Statuses that can still be converted by an order (an order closes them). */
	public static function convertible(): array {
		return array( self::ANONYMOUS, self::ACTIVE, self::ABANDONED, self::LOST, self::UNSUBSCRIBED );
	}

	/** Statuses counted in KPIs (anonymous and blocked are noise, never counted). */
	public static function counts_in_kpi( string $status ): bool {
		return ! in_array( $status, array( self::ANONYMOUS, self::BLOCKED ), true );
	}

	/**
	 * Resolve the status a conversion should produce.
	 *
	 * @param string $from    Current status.
	 * @param bool   $clicked Shopper clicked a recovery link within the attribution window.
	 * @return string|null Target status or null when the transition is not allowed.
	 */
	public static function conversion_target( string $from, bool $clicked ): ?string {
		$target = $clicked ? self::RECOVERED : self::CONVERTED;
		if ( self::can( $from, $target ) ) {
			return $target;
		}
		return self::can( $from, self::CONVERTED ) ? self::CONVERTED : null;
	}

	/** Human labels. */
	public static function labels(): array {
		return array(
			self::ACTIVE       => __( 'Active', 'pagapress' ),
			self::ABANDONED    => __( 'Abandoned', 'pagapress' ),
			self::RECOVERED    => __( 'Recovered', 'pagapress' ),
			self::CONVERTED    => __( 'Converted', 'pagapress' ),
			self::LOST         => __( 'Lost', 'pagapress' ),
			self::UNSUBSCRIBED => __( 'Unsubscribed', 'pagapress' ),
			self::ANONYMOUS    => __( 'Anonymous', 'pagapress' ),
			self::BLOCKED      => __( 'Blocked', 'pagapress' ),
		);
	}
}
