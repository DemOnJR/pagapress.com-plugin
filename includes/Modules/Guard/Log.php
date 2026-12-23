<?php
/**
 * Pure log of what the guard blocked: daily counts per reason (kept 90 days) and the latest events.
 *
 * Shape: ['days' => ['Y-m-d' => [reason => count]], 'recent' => [[time, reason, where, masked address, hashed visitor key], …]] (newest first).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

defined( 'ABSPATH' ) || exit;

final class Log {

	const KEEP_DAYS = 90;
	const RECENT    = 50;

	/** Reasons a request is counted under. `lock` is a lock being started, not a blocked request. */
	const REASONS = array( 'rate', 'locked', 'token', 'customer', 'lock' );

	/** @param mixed $log Stored log. */
	public static function clean( $log ): array {
		$log = is_array( $log ) ? $log : array();
		return array(
			'days'   => isset( $log['days'] ) && is_array( $log['days'] ) ? $log['days'] : array(),
			'recent' => isset( $log['recent'] ) && is_array( $log['recent'] ) ? array_values( $log['recent'] ) : array(),
		);
	}

	/**
	 * @param mixed  $log     Stored log.
	 * @param string $date    Local Y-m-d of the event.
	 * @param string $reason  One of REASONS.
	 * @param int    $time    Unix time.
	 * @param string $where   checkout | store_api | pay_page | payment_method.
	 * @param string $visitor Masked address.
	 * @param string $who     Hashed visitor key the limiter counts under, so that the visitor can be let in again.
	 */
	public static function add( $log, string $date, string $reason, int $time, string $where, string $visitor, string $who = '' ): array {
		$log = self::clean( $log );
		if ( ! in_array( $reason, self::REASONS, true ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return $log;
		}
		$log['days'][ $date ][ $reason ] = (int) ( $log['days'][ $date ][ $reason ] ?? 0 ) + 1;
		ksort( $log['days'] );
		if ( count( $log['days'] ) > self::KEEP_DAYS ) {
			$log['days'] = array_slice( $log['days'], -self::KEEP_DAYS, null, true );
		}
		array_unshift( $log['recent'], array( $time, $reason, $where, $visitor, $who ) );
		$log['recent'] = array_slice( $log['recent'], 0, self::RECENT );
		return $log;
	}

	/**
	 * Counts per reason between two local dates (inclusive), plus `blocked` = every refused request.
	 *
	 * @return array<string,int>
	 */
	public static function totals( array $log, string $from, string $to ): array {
		$out = array_fill_keys( self::REASONS, 0 );
		foreach ( (array) ( $log['days'] ?? array() ) as $date => $row ) {
			if ( (string) $date < $from || (string) $date > $to || ! is_array( $row ) ) {
				continue;
			}
			foreach ( self::REASONS as $reason ) {
				$out[ $reason ] += (int) ( $row[ $reason ] ?? 0 );
			}
		}
		$out['blocked'] = $out['rate'] + $out['locked'] + $out['token'] + $out['customer'];
		return $out;
	}
}
