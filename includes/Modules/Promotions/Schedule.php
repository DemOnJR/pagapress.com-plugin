<?php
/**
 * Pure schedule checks in the store timezone: date window ('Y-m-d H:i' local), ISO weekdays (1 = Monday)
 * and a daily hour window (supports overnight windows such as 22:00–02:00).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class Schedule {

	/**
	 * Status of a schedule at a moment.
	 *
	 * @param array  $s   Normalized schedule.
	 * @param int    $now Unix timestamp.
	 * @param string $tz  Timezone string ('Europe/Paris', '+02:00', 'UTC').
	 * @return string 'active' | 'scheduled' (not started) | 'expired' | 'off_day' | 'off_hours'
	 */
	public static function status( array $s, int $now, string $tz ): string {
		$zone  = self::zone( $tz );
		$local = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );

		if ( ! empty( $s['start'] ) && $now < self::ts( $s['start'], $zone ) ) {
			return 'scheduled';
		}
		if ( ! empty( $s['end'] ) && $now >= self::ts( $s['end'], $zone ) ) {
			return 'expired';
		}
		// Overnight hour windows (22:00–02:00) belong to the day they started on.
		$day_ok = empty( $s['days'] ) || in_array( (int) $local->format( 'N' ), array_map( 'intval', $s['days'] ), true ) || self::in_overnight_tail( $s, $local );
		if ( ! $day_ok ) {
			return 'off_day';
		}
		if ( ( ! empty( $s['from'] ) || ! empty( $s['to'] ) ) && ! self::in_hours( $s, $local ) ) {
			return 'off_hours';
		}
		return 'active';
	}

	public static function is_active( array $s, int $now, string $tz ): bool {
		return 'active' === self::status( $s, $now, $tz );
	}

	/** End timestamp (UTC) or 0. */
	public static function end_ts( array $s, string $tz ): int {
		return empty( $s['end'] ) ? 0 : self::ts( $s['end'], self::zone( $tz ) );
	}

	public static function start_ts( array $s, string $tz ): int {
		return empty( $s['start'] ) ? 0 : self::ts( $s['start'], self::zone( $tz ) );
	}

	/** Minutes since midnight for 'HH:MM'. */
	private static function minutes( string $hhmm, int $fallback ): int {
		if ( ! preg_match( '/^(\d{2}):(\d{2})$/', $hhmm, $m ) ) {
			return $fallback;
		}
		return (int) $m[1] * 60 + (int) $m[2];
	}

	private static function in_hours( array $s, \DateTimeImmutable $local ): bool {
		$from = self::minutes( (string) ( $s['from'] ?? '' ), 0 );
		$to   = self::minutes( (string) ( $s['to'] ?? '' ), 24 * 60 );
		$now  = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		if ( $from === $to ) {
			return true;
		}
		if ( $from < $to ) {
			return $now >= $from && $now < $to;
		}
		return $now >= $from || $now < $to; // Overnight.
	}

	/** True when we are in the after-midnight part of an overnight window that started on an allowed day. */
	private static function in_overnight_tail( array $s, \DateTimeImmutable $local ): bool {
		$from = self::minutes( (string) ( $s['from'] ?? '' ), 0 );
		$to   = self::minutes( (string) ( $s['to'] ?? '' ), 24 * 60 );
		if ( $from <= $to || empty( $s['days'] ) ) {
			return false;
		}
		$now = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		if ( $now >= $to ) {
			return false;
		}
		$yesterday = (int) $local->modify( '-1 day' )->format( 'N' );
		return in_array( $yesterday, array_map( 'intval', $s['days'] ), true );
	}

	private static function ts( string $local, \DateTimeZone $zone ): int {
		$dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $local, $zone );
		return $dt ? $dt->getTimestamp() : 0;
	}

	public static function zone( string $tz ): \DateTimeZone {
		try {
			if ( preg_match( '/^[+-]\d{1,2}(:?\d{2})?$/', $tz ) ) {
				return new \DateTimeZone( $tz );
			}
			return new \DateTimeZone( '' !== $tz ? $tz : 'UTC' );
		} catch ( \Exception $e ) {
			return new \DateTimeZone( 'UTC' );
		}
	}
}
