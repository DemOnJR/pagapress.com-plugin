<?php
/**
 * Pure page token for the strict check: proof that an order request comes from a browser that loaded a shop page.
 *
 * The token is the same for every visitor and changes every 7 days; the current and the previous one are accepted,
 * so pages held by a page cache for up to a week keep working. It stops scripts that post straight to the checkout
 * endpoints without ever loading the shop. It is not a secret from a bot that reads the page first.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

defined( 'ABSPATH' ) || exit;

final class Token {

	const PERIOD = 604800; // 7 days.

	public static function period( int $now ): int {
		return (int) floor( $now / self::PERIOD );
	}

	public static function make( string $secret, int $period ): string {
		return substr( hash_hmac( 'sha256', 'pagapress-guard|' . $period, $secret ), 0, 24 );
	}

	public static function valid( string $token, string $secret, int $now ): bool {
		if ( 24 !== strlen( $token ) ) {
			return false;
		}
		$period = self::period( $now );
		return hash_equals( self::make( $secret, $period ), $token ) || hash_equals( self::make( $secret, $period - 1 ), $token );
	}
}
