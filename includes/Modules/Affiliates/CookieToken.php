<?php
/**
 * HMAC-signed attribution cookie value (pure, no WordPress calls).
 *
 * Format: "{affiliate_id}.{visit_id}.{issued_ts}.{sig}", sig = first 32 hex chars of
 * HMAC-SHA256(secret, "aff|{affiliate_id}|{visit_id}|{issued_ts}").
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class CookieToken {

	public static function sign( int $affiliate_id, int $visit_id, int $ts, string $secret ): string {
		return $affiliate_id . '.' . $visit_id . '.' . $ts . '.' . self::sig( $affiliate_id, $visit_id, $ts, $secret );
	}

	/**
	 * @return array{affiliate_id:int, visit_id:int, ts:int}|null Null when malformed, forged or expired.
	 */
	public static function verify( string $value, string $secret, int $now, int $ttl_seconds ): ?array {
		if ( '' === $secret || ! preg_match( '/^(\d{1,20})\.(\d{1,20})\.(\d{1,12})\.([a-f0-9]{32})$/', $value, $m ) ) {
			return null;
		}
		$aff = (int) $m[1];
		$vid = (int) $m[2];
		$ts  = (int) $m[3];
		if ( $aff <= 0 || ! hash_equals( self::sig( $aff, $vid, $ts, $secret ), $m[4] ) ) {
			return null;
		}
		if ( $ts > $now + 300 || ( $ttl_seconds > 0 && $ts + $ttl_seconds < $now ) ) {
			return null;
		}
		return array(
			'affiliate_id' => $aff,
			'visit_id'     => $vid,
			'ts'           => $ts,
		);
	}

	private static function sig( int $aff, int $vid, int $ts, string $secret ): string {
		return substr( hash_hmac( 'sha256', 'aff|' . $aff . '|' . $vid . '|' . $ts, $secret ), 0, 32 );
	}
}
