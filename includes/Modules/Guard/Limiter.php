<?php
/**
 * Pure rate limiting for one visitor: order attempts in a window, and a lock after repeated failed payments.
 *
 * State is a small array kept by the caller (a transient per visitor):
 * `attempts` and `failures` are lists of unix times, `locked_until` is a unix time (0 = not locked).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

defined( 'ABSPATH' ) || exit;

final class Limiter {

	const ATTEMPT = 'attempts';
	const FAILURE = 'failures';

	const REASON_RATE   = 'rate';
	const REASON_LOCKED = 'locked';

	public static function blank(): array {
		return array(
			self::ATTEMPT  => array(),
			self::FAILURE  => array(),
			'locked_until' => 0,
		);
	}

	/**
	 * Limits in seconds from module settings in minutes (0 for a limit = that check is off).
	 *
	 * @param array $opts attempts_limit, attempts_minutes, fail_limit, fail_minutes, lock_minutes.
	 */
	public static function config( array $opts ): array {
		return array(
			'attempts_limit'  => max( 0, (int) ( $opts['attempts_limit'] ?? 0 ) ),
			'attempts_window' => max( 60, (int) ( $opts['attempts_minutes'] ?? 10 ) * 60 ),
			'fail_limit'      => max( 0, (int) ( $opts['fail_limit'] ?? 0 ) ),
			'fail_window'     => max( 60, (int) ( $opts['fail_minutes'] ?? 30 ) * 60 ),
			'lock'            => max( 60, (int) ( $opts['lock_minutes'] ?? 60 ) * 60 ),
		);
	}

	/** How long the caller must keep the state. */
	public static function ttl( array $cfg ): int {
		return max( $cfg['attempts_window'], $cfg['fail_window'], $cfg['lock'] ) + 60;
	}

	/**
	 * Tolerate missing or damaged state and drop times that are outside their window.
	 *
	 * @param mixed $state Stored state.
	 */
	public static function prune( $state, array $cfg, int $now ): array {
		$state = is_array( $state ) ? $state : array();
		$out   = self::blank();
		foreach ( array( self::ATTEMPT => 'attempts_window', self::FAILURE => 'fail_window' ) as $list => $window ) {
			foreach ( (array) ( $state[ $list ] ?? array() ) as $t ) {
				$t = (int) $t;
				if ( $t > $now - $cfg[ $window ] && $t <= $now ) {
					$out[ $list ][] = $t;
				}
			}
			sort( $out[ $list ] );
			$out[ $list ] = array_slice( $out[ $list ], -200 );
		}
		$locked              = (int) ( $state['locked_until'] ?? 0 );
		$out['locked_until'] = $locked > $now ? $locked : 0;
		return $out;
	}

	/**
	 * May this visitor try to place an order now?
	 *
	 * @param array $state Pruned state.
	 * @return array{allow:bool,reason:string,retry:int} retry = seconds until the next try is allowed.
	 */
	public static function check( array $state, array $cfg, int $now ): array {
		if ( (int) $state['locked_until'] > $now ) {
			return array( 'allow' => false, 'reason' => self::REASON_LOCKED, 'retry' => (int) $state['locked_until'] - $now );
		}
		$limit = $cfg['attempts_limit'];
		if ( $limit > 0 && count( $state[ self::ATTEMPT ] ) >= $limit ) {
			// The next slot opens when the oldest attempt that still counts leaves the window.
			$oldest = $state[ self::ATTEMPT ][ count( $state[ self::ATTEMPT ] ) - $limit ];
			return array( 'allow' => false, 'reason' => self::REASON_RATE, 'retry' => max( 1, $oldest + $cfg['attempts_window'] - $now ) );
		}
		return array( 'allow' => true, 'reason' => '', 'retry' => 0 );
	}

	/**
	 * Record an order attempt or a failed payment. Enough failures in the window start a lock.
	 *
	 * @param array  $state Pruned state.
	 * @param string $what  self::ATTEMPT | self::FAILURE.
	 * @return array{0:array,1:bool} New state, and whether this hit started a lock.
	 */
	public static function hit( array $state, string $what, array $cfg, int $now ): array {
		if ( self::ATTEMPT !== $what && self::FAILURE !== $what ) {
			return array( $state, false );
		}
		$state[ $what ][] = $now;
		$locked           = false;
		if ( self::FAILURE === $what && $cfg['fail_limit'] > 0 && count( $state[ self::FAILURE ] ) >= $cfg['fail_limit'] && (int) $state['locked_until'] <= $now ) {
			$state['locked_until']  = $now + $cfg['lock'];
			$state[ self::FAILURE ] = array();
			$locked                 = true;
		}
		return array( $state, $locked );
	}

	/**
	 * What a visitor is counted by: the IPv4 address, or the /64 network of an IPv6 address
	 * (one device can use any address in its /64, so counting single IPv6 addresses is easy to dodge).
	 */
	public static function bucket( string $ip ): string {
		$ip = trim( $ip );
		if ( false !== strpos( $ip, ':' ) ) {
			$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input returns false.
			if ( false !== $bin && 16 === strlen( $bin ) ) {
				return bin2hex( substr( $bin, 0, 8 ) ) . '/64';
			}
		}
		return $ip;
	}

	/** An address safe to show in a log: last IPv4 octet or the IPv6 host part removed. */
	public static function mask( string $ip ): string {
		$ip = trim( $ip );
		if ( preg_match( '/^(\d{1,3}\.\d{1,3}\.\d{1,3})\.\d{1,3}$/', $ip, $m ) ) {
			return $m[1] . '.x';
		}
		if ( false !== strpos( $ip, ':' ) ) {
			$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input returns false.
			if ( false !== $bin && 16 === strlen( $bin ) ) {
				return implode( ':', str_split( bin2hex( substr( $bin, 0, 6 ) ), 4 ) ) . '::x';
			}
		}
		return '';
	}

	/**
	 * Does this request arrive through a CDN or proxy that the shop does not read? True when the address it forwards
	 * differs from the one that connected (a server that already restores the visitor's address shows them equal).
	 *
	 * @param array $server Request variables (`$_SERVER`).
	 */
	public static function looks_proxied( array $server ): bool {
		$remote = trim( (string) ( $server['REMOTE_ADDR'] ?? '' ) );
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $header ) {
			$first = trim( explode( ',', (string) ( $server[ $header ] ?? '' ) )[0] );
			if ( '' !== $first && '' !== $remote && false !== filter_var( $first, FILTER_VALIDATE_IP ) && self::bucket( $first ) !== self::bucket( $remote ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is the address on the merchant's allow list (one address per line or comma; exact match, or an IPv4 prefix ending in a dot)?
	 */
	public static function allowed( string $ip, string $list ): bool {
		$ip = trim( $ip );
		if ( '' === $ip ) {
			return false;
		}
		foreach ( preg_split( '/[\s,;]+/', $list ) as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( $entry === $ip || ( '.' === substr( $entry, -1 ) && 0 === strpos( $ip, $entry ) ) ) {
				return true;
			}
		}
		return false;
	}
}
