<?php
/**
 * Recovery-link tokens and signatures (pure, no WordPress calls).
 *
 * Tokens are random, URL-safe and never stored: only an HMAC-SHA256 hash keyed with a site secret
 * is persisted, so a database leak does not expose working recovery links.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Token {

	/** Random URL-safe token (32 chars, 192 bits). */
	public static function generate( int $bytes = 24 ): string {
		return rtrim( strtr( base64_encode( random_bytes( max( 16, $bytes ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public static function is_well_formed( string $token ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9_-]{20,128}$/', $token );
	}

	public static function hash( string $token, string $secret ): string {
		return hash_hmac( 'sha256', $token, $secret );
	}

	public static function verify( string $token, string $hash, string $secret ): bool {
		if ( '' === $token || '' === $hash || '' === $secret || ! self::is_well_formed( $token ) ) {
			return false;
		}
		return hash_equals( $hash, self::hash( $token, $secret ) );
	}

	public static function is_expired( int $expires_ts, int $now ): bool {
		return $expires_ts <= 0 || $now >= $expires_ts;
	}

	/** Short signature for stateless links (unsubscribe). */
	public static function sign( string $payload, string $secret, int $length = 32 ): string {
		return substr( hash_hmac( 'sha256', $payload, $secret ), 0, max( 16, min( 64, $length ) ) );
	}

	public static function verify_signature( string $payload, string $signature, string $secret ): bool {
		if ( '' === $signature || '' === $secret ) {
			return false;
		}
		return hash_equals( self::sign( $payload, $secret, strlen( $signature ) ), $signature );
	}

	/**
	 * A link the owner copies by hand: it carries its own cart and expiry, signed, so it is stored nowhere and making
	 * one never breaks a link that was emailed before.
	 */
	public static function manual( int $cart_id, int $expires, string $created, string $secret ): string {
		return 'm_' . $cart_id . '_' . $expires . '_' . self::sign( 'manual|' . $cart_id . '|' . $expires . '|' . $created, $secret );
	}

	/** @return array{cart_id:int,expires:int}|null The parts of a copied link's token; not yet verified. */
	public static function parse_manual( string $token ): ?array {
		return preg_match( '/^m_(\d{1,19})_(\d{9,11})_[a-f0-9]{32}$/', $token, $m ) ? array(
			'cart_id' => (int) $m[1],
			'expires' => (int) $m[2],
		) : null;
	}

	public static function verify_manual( string $token, string $created, string $secret ): bool {
		$parts = self::parse_manual( $token );
		return $parts && '' !== $secret && hash_equals( self::manual( $parts['cart_id'], $parts['expires'], $created, $secret ), $token );
	}

	/** Payload signed for the unsubscribe link of a cart. */
	public static function unsubscribe_payload( int $cart_id, string $email ): string {
		return 'unsub|' . $cart_id . '|' . strtolower( trim( $email ) );
	}

	/** Stable hash of an email/phone for suppression lookups (lowercased, trimmed; phones digits-only). */
	public static function contact_hash( string $value, string $type, string $secret ): string {
		$value = strtolower( trim( $value ) );
		if ( 'phone' === $type ) {
			$value = preg_replace( '/[^0-9]/', '', $value );
		}
		return hash_hmac( 'sha256', $type . ':' . $value, $secret );
	}

	/** Salted IP hash (raw IPs are never stored). */
	public static function ip_hash( string $ip, string $secret ): string {
		return '' === $ip ? '' : hash_hmac( 'sha256', 'ip:' . $ip, $secret );
	}
}
