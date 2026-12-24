<?php
/**
 * The visitor's own address on a site behind a CDN or proxy.
 *
 * Every hop adds the address it was called from to the end of X-Forwarded-For, so only the end of that list can be
 * trusted: whatever a visitor sends themself stands at the start. Pure, no WordPress calls.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class ClientIp {

	/** Addresses Cloudflare connects from (cloudflare.com/ips). */
	const CLOUDFLARE = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/** Part of those ranges, but visitors come from it: Cloudflare's own VPN. */
	const CLOUDFLARE_VISITORS = '104.28.0.0/16';

	/**
	 * @param array    $server  $_SERVER.
	 * @param string[] $trusted More proxies of this site (addresses or ranges), for a chain of public ones.
	 */
	public static function behind_proxy( array $server, array $trusted = array() ): string {
		$remote = self::clean( $server['REMOTE_ADDR'] ?? '' );
		$chain  = array_values( array_filter( array_map( array( __CLASS__, 'clean' ), explode( ',', (string) ( $server['HTTP_X_FORWARDED_FOR'] ?? '' ) ) ) ) );
		if ( ! $chain ) {
			$real = self::clean( $server['HTTP_X_REAL_IP'] ?? '' );
			return '' !== $real ? $real : $remote;
		}
		// What connects to the server is the site's proxy, whatever its address.
		$hop = $remote;
		while ( $chain ) {
			$next = array_pop( $chain );
			if ( self::is_cloudflare( $hop ) ) {
				// Cloudflare names the visitor itself; what it added to the list is the same address.
				$named = self::clean( $server['HTTP_CF_CONNECTING_IP'] ?? '' );
				return '' !== $named ? $named : $next;
			}
			$hop = $next;
			if ( ! self::is_private( $hop ) && ! self::is_cloudflare( $hop ) && ! self::in_any( $hop, $trusted ) ) {
				return $hop;
			}
		}
		return $hop;
	}

	/** A valid address, without a port, or ''. */
	private static function clean( $value ): string {
		$ip = trim( (string) $value, " \t\"" );
		if ( preg_match( '/^\[([0-9a-f:.]+)\](:\d+)?$/i', $ip, $m ) || preg_match( '/^(\d+\.\d+\.\d+\.\d+):\d+$/', $ip, $m ) ) {
			$ip = $m[1];
		}
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	private static function is_private( string $ip ): bool {
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	public static function is_cloudflare( string $ip ): bool {
		return self::in_any( $ip, self::CLOUDFLARE ) && ! self::in_range( $ip, self::CLOUDFLARE_VISITORS );
	}

	private static function in_any( string $ip, array $ranges ): bool {
		foreach ( $ranges as $range ) {
			if ( self::in_range( $ip, (string) $range ) ) {
				return true;
			}
		}
		return false;
	}

	/** Is an address in a range ("10.0.0.0/8", "2400:cb00::/32") or the same address? */
	public static function in_range( string $ip, string $range ): bool {
		$parts = explode( '/', trim( $range ), 2 );
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) || false === filter_var( $parts[0], FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$a = inet_pton( $ip );
		$b = inet_pton( $parts[0] );
		if ( strlen( $a ) !== strlen( $b ) ) {
			return false;
		}
		$bits  = isset( $parts[1] ) ? min( 8 * strlen( $a ), max( 0, (int) $parts[1] ) ) : 8 * strlen( $a );
		$whole = intdiv( $bits, 8 );
		if ( $whole && substr( $a, 0, $whole ) !== substr( $b, 0, $whole ) ) {
			return false;
		}
		$rest = $bits % 8;
		$mask = 0xff & ( 0xff << ( 8 - $rest ) );
		return 0 === $rest || ( ord( $a[ $whole ] ) & $mask ) === ( ord( $b[ $whole ] ) & $mask );
	}
}
