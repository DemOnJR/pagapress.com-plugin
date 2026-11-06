<?php
/**
 * Fraud baseline helpers (pure, no WordPress calls): self-referral detection, normalised hashes, rate limits.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class Fraud {

	const SELF_USER    = 'self_user';
	const SELF_EMAIL   = 'self_email';
	const SELF_ADDRESS = 'self_address';
	const OWN_COUPON   = 'own_coupon';
	const NO_VISIT     = 'coupon_no_visit';

	/** Lowercase; drop "+tag"; Gmail ignores dots. */
	public static function normalize_email( string $email ): string {
		$email = strtolower( trim( $email ) );
		if ( false === strpos( $email, '@' ) ) {
			return $email;
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		$local                  = preg_replace( '/\+.*$/', '', $local );
		if ( in_array( $domain, array( 'gmail.com', 'googlemail.com' ), true ) ) {
			$local  = str_replace( '.', '', $local );
			$domain = 'gmail.com';
		}
		return $local . '@' . $domain;
	}

	/**
	 * Hash of a normalised postal address (address_1 + postcode + country). '' when too incomplete to compare.
	 *
	 * @param array $a {address_1, postcode, country}
	 */
	public static function address_hash( array $a, string $secret ): string {
		$line = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $a['address_1'] ?? '' ) ) );
		$post = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $a['postcode'] ?? '' ) ) );
		$cc   = strtoupper( substr( (string) ( $a['country'] ?? '' ), 0, 2 ) );
		if ( strlen( $line ) < 3 || '' === $post ) {
			return '';
		}
		return hash_hmac( 'sha256', 'addr|' . $line . '|' . $post . '|' . $cc, $secret );
	}

	/** Keyed hash of an IP (never stored raw). */
	public static function ip_hash( string $ip, string $secret ): string {
		return '' === $ip ? '' : hash_hmac( 'sha256', 'ip|' . $ip, $secret );
	}

	/**
	 * Self-referral flags.
	 *
	 * @param array $customer  {user_id, email, address_hash}
	 * @param array $affiliate {user_id, emails: string[], address_hashes: string[]}
	 * @return string[]
	 */
	public static function self_referral( array $customer, array $affiliate ): array {
		$flags = array();
		$cuid  = (int) ( $customer['user_id'] ?? 0 );
		if ( $cuid > 0 && $cuid === (int) ( $affiliate['user_id'] ?? 0 ) ) {
			$flags[] = self::SELF_USER;
		}
		$email = self::normalize_email( (string) ( $customer['email'] ?? '' ) );
		if ( '' !== $email ) {
			foreach ( (array) ( $affiliate['emails'] ?? array() ) as $e ) {
				if ( '' !== (string) $e && self::normalize_email( (string) $e ) === $email ) {
					$flags[] = self::SELF_EMAIL;
					break;
				}
			}
		}
		$hash = (string) ( $customer['address_hash'] ?? '' );
		if ( '' !== $hash && in_array( $hash, array_filter( (array) ( $affiliate['address_hashes'] ?? array() ) ), true ) ) {
			$flags[] = self::SELF_ADDRESS;
		}
		return $flags;
	}

	/** Fixed-window rate limit: is the Nth hit (including this one) still allowed? 0 limit = off. */
	public static function within_limit( int $hits_including_this, int $limit ): bool {
		return $limit <= 0 || $hits_including_this <= $limit;
	}

	/** Parse/normalise a flags list. */
	public static function flags( $flags ): array {
		if ( is_string( $flags ) ) {
			$flags = explode( ',', $flags );
		}
		return array_values( array_unique( array_filter( array_map( static function ( $f ) { return preg_replace( '/[^a-z0-9_]/', '', strtolower( trim( (string) $f ) ) ); }, (array) $flags ) ) ) );
	}
}
