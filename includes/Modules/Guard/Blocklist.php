<?php
/**
 * Customers the shop owner blocked: an email address and a phone number, taken from one of their orders.
 *
 * The list stays in this site's database (option `pagapress_guard_blocked`, not autoloaded). The matching is pure.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

defined( 'ABSPATH' ) || exit;

final class Blocklist {

	const OPTION = 'pagapress_guard_blocked';

	/** Fewer digits than this are not a phone number that tells people apart. */
	const PHONE_DIGITS = 8;

	/** An email address as it is compared: lower case; for Gmail without dots and "+tag", which all reach one inbox. Pure. */
	public static function email_key( string $email ): string {
		$email = strtolower( trim( $email ) );
		$at    = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return '';
		}
		$name   = substr( $email, 0, $at );
		$domain = substr( $email, $at + 1 );
		if ( 'gmail.com' === $domain || 'googlemail.com' === $domain ) {
			$name   = str_replace( '.', '', explode( '+', $name, 2 )[0] );
			$domain = 'gmail.com';
		}
		return '' === $name || '' === $domain ? '' : $name . '@' . $domain;
	}

	/**
	 * A phone number as digits, and whether it was written with a country code ("+40…" or "0040…").
	 *
	 * @return array{0:string,1:bool} Digits without leading zeros ('' = too short to use), international.
	 */
	public static function phone_parts( string $phone ): array {
		$phone         = trim( $phone );
		$international = 0 === strpos( $phone, '+' ) || 0 === strpos( $phone, '00' );
		$digits        = ltrim( (string) preg_replace( '/\D+/', '', $phone ), '0' );
		if ( $international ) {
			// "+44 (0)20 …" and "+40 0722 …": the zero is not dialled after a country code.
			$local  = self::without_country( $digits );
			$digits = substr( $digits, 0, strlen( $digits ) - strlen( $local ) ) . ltrim( $local, '0' );
		}
		return array( strlen( $digits ) >= self::PHONE_DIGITS && ! self::made_up( $digits ) ? $digits : '', $international );
	}

	/** The digits after the country code (1 to 3 digits; no country code starts with another one). */
	private static function without_country( string $digits ): string {
		return (string) preg_replace( '/^(?:[17]|2[07]|3[0-469]|4[013-9]|5[1-8]|6[0-6]|8[1246]|9[0-58]|[2-9]\d\d)/', '', $digits );
	}

	/** "11111111" or "123456789": many shoppers type such a number, so blocking it would refuse strangers. */
	private static function made_up( string $digits ): bool {
		return 1 === count( array_unique( str_split( $digits ) ) ) || false !== strpos( '12345678901234567890', $digits ) || false !== strpos( '98765432109876543210', $digits );
	}

	/**
	 * The same number, with or without its country code. Pure.
	 */
	public static function same_phone( string $a, string $b ): bool {
		list( $x, $x_full ) = self::phone_parts( $a );
		list( $y, $y_full ) = self::phone_parts( $b );
		if ( '' === $x || '' === $y ) {
			return false;
		}
		if ( $x === $y ) {
			return true;
		}
		if ( strlen( $x ) < strlen( $y ) ) {
			list( $x, $x_full, $y, $y_full ) = array( $y, $y_full, $x, $x_full );
		}
		// $x is longer: it may carry the country code that $y was written without. Typed without "+", only a long number
		// can be told from a stranger's that happens to end the same.
		return ! $y_full && ( $x_full || strlen( $y ) > self::PHONE_DIGITS ) && ltrim( self::without_country( $x ), '0' ) === $y;
	}

	/** Does this list entry stand for the customer with this email or phone? Pure. */
	public static function matches( array $entry, string $email, string $phone ): bool {
		$key = self::email_key( $email );
		if ( '' !== $key && self::email_key( (string) ( $entry['email'] ?? '' ) ) === $key ) {
			return true;
		}
		return self::same_phone( (string) ( $entry['phone'] ?? '' ), $phone );
	}

	/**
	 * The first entry that matches, or null. Pure.
	 *
	 * @param array[] $entries List.
	 */
	public static function find( array $entries, string $email, string $phone ): ?array {
		foreach ( $entries as $entry ) {
			if ( self::matches( $entry, $email, $phone ) ) {
				return $entry;
			}
		}
		return null;
	}

	/** Can an entry be made from these? Pure. */
	public static function usable( string $email, string $phone ): bool {
		return '' !== self::email_key( $email ) || '' !== self::phone_parts( $phone )[0];
	}

	/** @return array[] Entries [ id, email, phone, order, time ], newest first. */
	public static function all(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : array();
	}

	/**
	 * Add a customer, unless an entry already stands for this email or phone.
	 *
	 * @return bool Whether something was added.
	 */
	public static function add( string $email, string $phone, int $order_id, int $time ): bool {
		$email = trim( $email );
		$phone = trim( $phone );
		if ( ! self::usable( $email, $phone ) || null !== self::find( self::all(), $email, $phone ) ) {
			return false;
		}
		$list = self::all();
		array_unshift(
			$list,
			array(
				'id'    => md5( $email . '|' . $phone . '|' . $order_id . '|' . $time ),
				'email' => $email,
				'phone' => $phone,
				'order' => $order_id,
				'time'  => $time,
			)
		);
		update_option( self::OPTION, $list, false );
		return true;
	}

	/**
	 * Remove entries.
	 *
	 * @param callable $gone Entry => whether to remove it.
	 * @return array[] The removed entries.
	 */
	private static function remove_where( callable $gone ): array {
		$keep    = array();
		$removed = array();
		foreach ( self::all() as $entry ) {
			if ( $gone( $entry ) ) {
				$removed[] = $entry;
			} else {
				$keep[] = $entry;
			}
		}
		if ( $removed ) {
			update_option( self::OPTION, $keep, false );
		}
		return $removed;
	}

	/** @return array[] Removed entries. */
	public static function remove( string $id ): array {
		return self::remove_where(
			static function ( $e ) use ( $id ) {
				return '' !== $id && (string) ( $e['id'] ?? '' ) === $id;
			}
		);
	}

	/** Everything that would block this email or phone. @return array[] Removed entries. */
	public static function unblock( string $email, string $phone ): array {
		return self::remove_where(
			static function ( $e ) use ( $email, $phone ) {
				return self::matches( $e, $email, $phone );
			}
		);
	}
}
